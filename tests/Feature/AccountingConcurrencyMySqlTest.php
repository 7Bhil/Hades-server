<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\EntryStatus;
use App\Enums\FiscalYearStatus;
use App\Enums\JournalType;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\Journal;
use App\Models\User;
use App\Services\Accounting\AccountingEntryService;
use Illuminate\Support\Facades\DB;
use PDO;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AccountingConcurrencyMySqlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->artisan('migrate:fresh')->assertSuccessful();
    }

    public function test_14_concurrent_validations_are_serialized_and_only_one_succeeds(): void
    {
        $service = app(AccountingEntryService::class);

        $user = User::factory()->create();
        $company = Company::factory()->create(['code' => 'CONC-01']);
        $fiscalYear = FiscalYear::factory()->create([
            'company_id' => $company->id,
            'code' => 'FY-2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => FiscalYearStatus::Open,
        ]);
        $journal = Journal::factory()->create([
            'company_id' => $company->id,
            'code' => 'OD',
            'type' => JournalType::General,
        ]);
        $debitAccount = Account::factory()->create([
            'company_id' => $company->id,
            'code' => '512000',
            'type' => AccountType::Asset,
        ]);
        $creditAccount = Account::factory()->create([
            'company_id' => $company->id,
            'code' => '706000',
            'type' => AccountType::Revenue,
        ]);

        $entry = $service->createDraftEntry([
            'company_id' => $company->id,
            'fiscal_year_id' => $fiscalYear->id,
            'journal_id' => $journal->id,
            'entry_date' => '2026-07-01',
            'description' => 'Test concurrence InnoDB',
            'created_by' => $user->id,
        ], [
            ['account_id' => $debitAccount->id, 'debit' => 500000, 'credit' => 0],
            ['account_id' => $creditAccount->id, 'debit' => 0, 'credit' => 500000],
        ]);

        // Hold an explicit InnoDB FOR UPDATE lock on a separate connection so both workers truly contend simultaneously
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            config('database.connections.mysql.host'),
            config('database.connections.mysql.port'),
            config('database.connections.mysql.database')
        );
        $locker = new PDO(
            $dsn,
            (string) config('database.connections.mysql.username'),
            (string) config('database.connections.mysql.password'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $locker->beginTransaction();
        $stmt = $locker->prepare('SELECT id FROM entries WHERE id = ? FOR UPDATE');
        $stmt->execute([$entry->id]);
        $stmt->fetch();

        $workerCode = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
try {
    app(App\Services\Accounting\AccountingEntryService::class)->validateEntry((int) $argv[1], (int) $argv[2]);
    echo 'VALIDATED';
    exit(0);
} catch (Throwable $e) {
    echo 'REJECTED:' . $e->getMessage();
    exit(1);
}
PHP;

        $env = array_merge($_ENV, [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) config('database.connections.mysql.host'),
            'DB_PORT' => (string) config('database.connections.mysql.port'),
            'DB_DATABASE' => (string) config('database.connections.mysql.database'),
            'DB_USERNAME' => (string) config('database.connections.mysql.username'),
            'DB_PASSWORD' => (string) config('database.connections.mysql.password'),
        ]);

        $processA = new Process([PHP_BINARY, '-r', $workerCode, (string) $entry->id, (string) $user->id], base_path(), $env);
        $processB = new Process([PHP_BINARY, '-r', $workerCode, (string) $entry->id, (string) $user->id], base_path(), $env);

        $processA->start();
        $processB->start();

        // Give both workers time to hit the InnoDB row lock on entries.id
        usleep(400_000);
        $locker->commit();

        $processA->wait();
        $processB->wait();

        $outputs = [trim($processA->getOutput()), trim($processB->getOutput())];
        $successCount = count(array_filter($outputs, fn (string $out): bool => $out === 'VALIDATED'));
        $rejectedCount = count(array_filter($outputs, fn (string $out): bool => str_starts_with($out, 'REJECTED:')));

        $this->assertSame(1, $successCount, 'Exactly one concurrent validation must succeed. Outputs: '.implode(' | ', $outputs));
        $this->assertSame(1, $rejectedCount, 'Exactly one concurrent validation must be rejected. Outputs: '.implode(' | ', $outputs));

        $entry->refresh();
        $this->assertSame(EntryStatus::Validated, $entry->status);
        $this->assertSame(1, AccountingAuditLog::query()->where('entry_id', $entry->id)->where('action', 'entry.validated')->count());
    }
}
