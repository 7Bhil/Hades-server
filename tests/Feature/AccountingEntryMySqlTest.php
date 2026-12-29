<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\EntryStatus;
use App\Enums\FiscalYearStatus;
use App\Enums\JournalType;
use App\Exceptions\Accounting\AccountingDomainException;
use App\Exceptions\Accounting\DuplicateIdempotencyKeyException;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Models\Entry;
use App\Models\FiscalYear;
use App\Models\Journal;
use App\Models\User;
use App\Services\Accounting\AccountingEntryService;
use App\Services\Accounting\FiscalYearService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccountingEntryMySqlTest extends TestCase
{
    use RefreshDatabase;

    private AccountingEntryService $entryService;

    private FiscalYearService $fiscalYearService;

    private User $user;

    private Company $company;

    private FiscalYear $fiscalYear;

    private Journal $journal;

    private Account $cashAccount;

    private Account $revenueAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('mysql', DB::getDefaultConnection());

        $this->entryService = app(AccountingEntryService::class);
        $this->fiscalYearService = app(FiscalYearService::class);

        $this->user = User::factory()->create();
        $this->company = Company::factory()->create(['code' => 'HADES-CI', 'currency' => 'XOF']);
        $this->fiscalYear = FiscalYear::factory()->create([
            'company_id' => $this->company->id,
            'code' => 'FY-2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => FiscalYearStatus::Open,
        ]);
        $this->journal = Journal::factory()->create([
            'company_id' => $this->company->id,
            'code' => 'VTE',
            'type' => JournalType::Sales,
        ]);
        $this->cashAccount = Account::factory()->create([
            'company_id' => $this->company->id,
            'code' => '571000',
            'name' => 'Caisse',
            'type' => AccountType::Asset,
        ]);
        $this->revenueAccount = Account::factory()->create([
            'company_id' => $this->company->id,
            'code' => '701000',
            'name' => 'Ventes de marchandises',
            'type' => AccountType::Revenue,
        ]);
    }

    public function test_accounting_tables_use_innodb_and_bigint_unsigned_for_xof_amounts(): void
    {
        $accountingTables = [
            'companies',
            'fiscal_years',
            'accounts',
            'journals',
            'entries',
            'entry_lines',
            'accounting_audit_logs',
        ];

        $database = DB::getDatabaseName();

        foreach ($accountingTables as $table) {
            $status = DB::selectOne(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [$database, $table]
            );

            $this->assertNotNull($status, "Table {$table} should exist.");
            $this->assertSame('InnoDB', $status->ENGINE, "Table {$table} must use InnoDB.");
        }

        $columns = DB::select(
            "SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'entry_lines' AND COLUMN_NAME IN ('debit', 'credit')",
            [$database]
        );

        $this->assertCount(2, $columns);
        foreach ($columns as $column) {
            $this->assertStringContainsString('bigint', strtolower($column->COLUMN_TYPE));
            $this->assertStringContainsString('unsigned', strtolower($column->COLUMN_TYPE));
        }
    }

    public function test_1_balanced_entry_is_accepted_and_audited(): void
    {
        $largeXofAmount = 5_000_000_000_000;

        $entry = $this->entryService->createDraftEntry([
            'company_id' => $this->company->id,
            'fiscal_year_id' => $this->fiscalYear->id,
            'journal_id' => $this->journal->id,
            'entry_date' => '2026-03-15',
            'description' => 'Vente comptant XOF',
            'idempotency_key' => 'idem-balanced-001',
            'created_by' => $this->user->id,
        ], [
            ['account_id' => $this->cashAccount->id, 'debit' => $largeXofAmount, 'credit' => 0],
            ['account_id' => $this->revenueAccount->id, 'debit' => 0, 'credit' => $largeXofAmount],
        ]);

        $validated = $this->entryService->validateEntry($entry, $this->user->id);

        $this->assertSame(EntryStatus::Validated, $validated->status);
        $this->assertNotNull($validated->validated_at);
        $this->assertSame($this->user->id, $validated->validated_by);

        $audit = AccountingAuditLog::query()
            ->where('entry_id', $validated->id)
            ->where('action', 'entry.validated')
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame($largeXofAmount, $audit->payload['total_debit_xof']);
        $this->assertSame($largeXofAmount, $audit->payload['total_credit_xof']);
    }

    public function test_2_unbalanced_entry_is_rejected(): void
    {
        $entry = $this->entryService->createDraftEntry([
            'company_id' => $this->company->id,
            'fiscal_year_id' => $this->fiscalYear->id,
            'journal_id' => $this->journal->id,
            'entry_date' => '2026-03-15',
            'description' => 'Ecriture desequilibree',
        ], [
            ['account_id' => $this->cashAccount->id, 'debit' => 150000, 'credit' => 0],
            ['account_id' => $this->revenueAccount->id, 'debit' => 0, 'credit' => 100000],
        ]);

        $this->expectException(AccountingDomainException::class);
        $this->expectExceptionMessage('unbalanced');

        try {
            $this->entryService->validateEntry($entry, $this->user->id);
        } finally {
            $entry->refresh();
            $this->assertSame(EntryStatus::Draft, $entry->status);
            $this->assertNull($entry->validated_at);
            $this->assertSame(0, AccountingAuditLog::query()->where('entry_id', $entry->id)->count());
        }
    }

    public function test_3_entry_without_lines_is_rejected(): void
    {
        $entry = $this->entryService->createDraftEntry([
            'company_id' => $this->company->id,
            'fiscal_year_id' => $this->fiscalYear->id,
            'journal_id' => $this->journal->id,
            'entry_date' => '2026-03-15',
            'description' => 'Ecriture sans lignes',
        ]);

        $this->expectException(AccountingDomainException::class);
        $this->expectExceptionMessage('at least two lines');

        $this->entryService->validateEntry($entry, $this->user->id);
    }

    public function test_4_validated_entry_cannot_be_modified_via_eloquent_or_raw_sql(): void
    {
        $validated = $this->createAndValidateBalancedEntry();

        try {
            $validated->description = 'Tentative Eloquent';
            $validated->save();
            $this->fail('Expected Eloquent modification of validated entry to fail.');
        } catch (AccountingDomainException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        try {
            DB::update('UPDATE `entries` SET `description` = ? WHERE `id` = ?', ['Tentative SQL', $validated->id]);
            $this->fail('Expected raw SQL UPDATE on validated entry to be blocked by MySQL trigger.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        try {
            DB::update("UPDATE `entries` SET `status` = 'draft', `validated_at` = NULL, `validated_by` = NULL WHERE `id` = ?", [$validated->id]);
            $this->fail('Expected raw SQL status downgrade on validated entry to be blocked by MySQL trigger.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }
    }

    public function test_5_validated_entry_cannot_be_deleted_via_eloquent_or_raw_sql(): void
    {
        $validated = $this->createAndValidateBalancedEntry();

        try {
            $validated->delete();
            $this->fail('Expected Eloquent deletion of validated entry to fail.');
        } catch (AccountingDomainException $e) {
            $this->assertStringContainsString('cannot be deleted', $e->getMessage());
        }

        try {
            DB::delete('DELETE FROM `entries` WHERE `id` = ?', [$validated->id]);
            $this->fail('Expected raw SQL DELETE on validated entry to be blocked by MySQL trigger.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('cannot be deleted', $e->getMessage());
        }
    }

    public function test_6_validated_entry_line_cannot_be_modified(): void
    {
        $validated = $this->createAndValidateBalancedEntry();
        $line = $validated->lines->first();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Cannot modify lines of a validated accounting entry');

        DB::update('UPDATE `entry_lines` SET `debit` = 999999 WHERE `id` = ?', [$line->id]);
    }

    public function test_7_validated_entry_line_cannot_be_deleted(): void
    {
        $validated = $this->createAndValidateBalancedEntry();
        $line = $validated->lines->first();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Cannot delete lines of a validated accounting entry');

        DB::delete('DELETE FROM `entry_lines` WHERE `id` = ?', [$line->id]);
    }

    public function test_8_adding_line_to_validated_entry_is_rejected(): void
    {
        $validated = $this->createAndValidateBalancedEntry();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Cannot add lines to a validated accounting entry');

        DB::insert(
            'INSERT INTO `entry_lines` (`entry_id`, `account_id`, `line_number`, `debit`, `credit`, `created_at`, `updated_at`) VALUES (?, ?, 3, 5000, 0, NOW(), NOW())',
            [$validated->id, $this->cashAccount->id]
        );
    }

    public function test_9_duplicate_idempotency_key_is_rejected_per_company(): void
    {
        $this->entryService->createDraftEntry([
            'company_id' => $this->company->id,
            'fiscal_year_id' => $this->fiscalYear->id,
            'journal_id' => $this->journal->id,
            'entry_date' => '2026-04-01',
            'description' => 'Premiere ecriture',
            'idempotency_key' => 'sync-key-xyz',
        ]);

        // Same idempotency key on another company is allowed
        $otherCompany = Company::factory()->create(['code' => 'OTHER-CI']);
        $otherFy = FiscalYear::factory()->create(['company_id' => $otherCompany->id, 'code' => 'FY-2026']);
        $otherJournal = Journal::factory()->create(['company_id' => $otherCompany->id, 'code' => 'OD']);

        $otherEntry = $this->entryService->createDraftEntry([
            'company_id' => $otherCompany->id,
            'fiscal_year_id' => $otherFy->id,
            'journal_id' => $otherJournal->id,
            'entry_date' => '2026-04-01',
            'description' => 'Autre entreprise meme cle',
            'idempotency_key' => 'sync-key-xyz',
        ]);

        $this->assertNotNull($otherEntry->id);

        // Duplicate on same company must fail
        $this->expectException(DuplicateIdempotencyKeyException::class);

        $this->entryService->createDraftEntry([
            'company_id' => $this->company->id,
            'fiscal_year_id' => $this->fiscalYear->id,
            'journal_id' => $this->journal->id,
            'entry_date' => '2026-04-02',
            'description' => 'Doublon idempotence',
            'idempotency_key' => 'sync-key-xyz',
        ]);
    }

    public function test_10_validation_in_closed_fiscal_year_is_rejected(): void
    {
        $entry = $this->entryService->createDraftEntry([
            'company_id' => $this->company->id,
            'fiscal_year_id' => $this->fiscalYear->id,
            'journal_id' => $this->journal->id,
            'entry_date' => '2026-05-10',
            'description' => 'Ecriture sur exercice clos',
        ], [
            ['account_id' => $this->cashAccount->id, 'debit' => 25000, 'credit' => 0],
            ['account_id' => $this->revenueAccount->id, 'debit' => 0, 'credit' => 25000],
        ]);

        $this->fiscalYearService->closeFiscalYear($this->fiscalYear, $this->user->id);

        $this->expectException(AccountingDomainException::class);
        $this->expectExceptionMessage('closed fiscal year');

        $this->entryService->validateEntry($entry, $this->user->id);
    }

    public function test_11_entry_date_outside_fiscal_year_is_rejected(): void
    {
        $entry = $this->entryService->createDraftEntry([
            'company_id' => $this->company->id,
            'fiscal_year_id' => $this->fiscalYear->id,
            'journal_id' => $this->journal->id,
            'entry_date' => '2027-01-05',
            'description' => 'Date hors exercice 2026',
        ], [
            ['account_id' => $this->cashAccount->id, 'debit' => 50000, 'credit' => 0],
            ['account_id' => $this->revenueAccount->id, 'debit' => 0, 'credit' => 50000],
        ]);

        $this->expectException(AccountingDomainException::class);
        $this->expectExceptionMessage('outside fiscal year period');

        $this->entryService->validateEntry($entry, $this->user->id);
    }

    public function test_12_account_belonging_to_another_company_is_rejected(): void
    {
        $otherCompany = Company::factory()->create(['code' => 'FOREIGN-01']);
        $foreignAccount = Account::factory()->create([
            'company_id' => $otherCompany->id,
            'code' => '701000',
            'type' => AccountType::Revenue,
        ]);

        $entry = $this->entryService->createDraftEntry([
            'company_id' => $this->company->id,
            'fiscal_year_id' => $this->fiscalYear->id,
            'journal_id' => $this->journal->id,
            'entry_date' => '2026-06-15',
            'description' => 'Compte etranger',
        ], [
            ['account_id' => $this->cashAccount->id, 'debit' => 75000, 'credit' => 0],
            ['account_id' => $foreignAccount->id, 'debit' => 0, 'credit' => 75000],
        ]);

        $this->expectException(AccountingDomainException::class);
        $this->expectExceptionMessage('does not belong to company');

        $this->entryService->validateEntry($entry, $this->user->id);
    }

    public function test_13_reversal_is_allowed_without_modifying_original_entry(): void
    {
        $original = $this->createAndValidateBalancedEntry(120000);
        $originalUpdatedAt = $original->updated_at?->toIso8601String();
        $originalDescription = $original->description;

        $reversal = $this->entryService->reverseEntry(
            originalEntry: $original,
            userId: $this->user->id,
            reversalDate: '2026-06-20',
            description: 'Contre-passation erreur saisie',
            idempotencyKey: 'rev-001',
        );

        $original->refresh();

        $this->assertSame($original->id, $reversal->reversal_of_entry_id);
        $this->assertSame(EntryStatus::Validated, $reversal->status);
        $this->assertSame($originalDescription, $original->description);
        $this->assertSame($originalUpdatedAt, $original->updated_at?->toIso8601String());

        $this->assertSame(0, $reversal->lines[0]->debit);
        $this->assertSame(120000, $reversal->lines[0]->credit);
        $this->assertSame(120000, $reversal->lines[1]->debit);
        $this->assertSame(0, $reversal->lines[1]->credit);
    }

    public function test_direct_eloquent_validation_and_raw_sql_unbalanced_validation_are_blocked(): void
    {
        $entry = $this->entryService->createDraftEntry([
            'company_id' => $this->company->id,
            'fiscal_year_id' => $this->fiscalYear->id,
            'journal_id' => $this->journal->id,
            'entry_date' => '2026-06-15',
            'description' => 'Bypass test',
        ], [
            ['account_id' => $this->cashAccount->id, 'debit' => 10000, 'credit' => 0],
            ['account_id' => $this->revenueAccount->id, 'debit' => 0, 'credit' => 5000],
        ]);

        try {
            $entry->status = EntryStatus::Validated;
            $entry->validated_at = now();
            $entry->validated_by = $this->user->id;
            $entry->save();
            $this->fail('Direct Eloquent validation must be blocked.');
        } catch (AccountingDomainException $e) {
            $this->assertStringContainsString('Direct validation via Eloquent is forbidden', $e->getMessage());
        }

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('balanced');

        DB::update(
            "UPDATE `entries` SET `status` = 'validated', `validated_at` = NOW(), `validated_by` = ? WHERE `id` = ?",
            [$this->user->id, $entry->id]
        );
    }

    public function test_check_constraints_and_triggers_enforce_line_amounts_and_fiscal_year_overlap(): void
    {
        $entry = $this->entryService->createDraftEntry([
            'company_id' => $this->company->id,
            'fiscal_year_id' => $this->fiscalYear->id,
            'journal_id' => $this->journal->id,
            'entry_date' => '2026-06-15',
            'description' => 'Check test',
        ]);

        // Both debit and credit positive must fail at DB level
        try {
            DB::insert(
                'INSERT INTO `entry_lines` (`entry_id`, `account_id`, `line_number`, `debit`, `credit`) VALUES (?, ?, 1, 100, 100)',
                [$entry->id, $this->cashAccount->id]
            );
            $this->fail('Inserting line with both debit and credit > 0 must fail.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        // Overlapping fiscal year must fail
        try {
            $this->fiscalYearService->createFiscalYear($this->company, [
                'code' => 'FY-2026-B',
                'label' => 'Chevauchement',
                'start_date' => '2026-06-01',
                'end_date' => '2027-05-31',
            ]);
            $this->fail('Overlapping fiscal year must fail.');
        } catch (AccountingDomainException $e) {
            $this->assertStringContainsString('overlap', $e->getMessage());
        }
    }

    public function test_indirect_modifications_to_accounts_journals_and_audit_logs_are_blocked(): void
    {
        $validated = $this->createAndValidateBalancedEntry();

        try {
            DB::update('UPDATE `accounts` SET `code` = ? WHERE `id` = ?', ['999999', $this->cashAccount->id]);
            $this->fail('Changing account code used in validated entry must fail.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Cannot modify', $e->getMessage());
        }

        try {
            DB::update('UPDATE `journals` SET `code` = ? WHERE `id` = ?', ['XXX', $this->journal->id]);
            $this->fail('Changing journal code used in validated entry must fail.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Cannot modify', $e->getMessage());
        }

        $audit = AccountingAuditLog::query()->where('entry_id', $validated->id)->firstOrFail();

        try {
            DB::delete('DELETE FROM `accounting_audit_logs` WHERE `id` = ?', [$audit->id]);
            $this->fail('Deleting audit log must fail.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
    }

    private function createAndValidateBalancedEntry(int $amount = 100000): Entry
    {
        $entry = $this->entryService->createDraftEntry([
            'company_id' => $this->company->id,
            'fiscal_year_id' => $this->fiscalYear->id,
            'journal_id' => $this->journal->id,
            'entry_date' => '2026-06-15',
            'description' => 'Ecriture equilibree standard',
            'created_by' => $this->user->id,
        ], [
            ['account_id' => $this->cashAccount->id, 'debit' => $amount, 'credit' => 0],
            ['account_id' => $this->revenueAccount->id, 'debit' => 0, 'credit' => $amount],
        ]);

        return $this->entryService->validateEntry($entry, $this->user->id);
    }
}
