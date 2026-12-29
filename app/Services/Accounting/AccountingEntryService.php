<?php

namespace App\Services\Accounting;

use App\Enums\EntryStatus;
use App\Enums\FiscalYearStatus;
use App\Exceptions\Accounting\AccountingDomainException;
use App\Exceptions\Accounting\DuplicateIdempotencyKeyException;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Entry;
use App\Models\EntryLine;
use App\Models\FiscalYear;
use App\Models\Journal;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class AccountingEntryService
{
    /**
     * Create a draft accounting entry and optional lines inside a transaction.
     *
     * @param  array{
     *     company_id: int,
     *     fiscal_year_id: int,
     *     journal_id: int,
     *     entry_date: string,
     *     description: string,
     *     reference?: ?string,
     *     idempotency_key?: ?string,
     *     reversal_of_entry_id?: ?int,
     *     created_by?: ?int,
     * }  $attributes
     * @param  array<int, array{
     *     account_id: int,
     *     debit: int,
     *     credit: int,
     *     description?: ?string,
     *     line_number?: int,
     * }>  $lines
     */
    public function createDraftEntry(array $attributes, array $lines = []): Entry
    {
        try {
            return DB::transaction(function () use ($attributes, $lines): Entry {
                $entry = Entry::query()->create([
                    'company_id' => $attributes['company_id'],
                    'fiscal_year_id' => $attributes['fiscal_year_id'],
                    'journal_id' => $attributes['journal_id'],
                    'reference' => $attributes['reference'] ?? null,
                    'entry_date' => $attributes['entry_date'],
                    'description' => $attributes['description'],
                    'idempotency_key' => $attributes['idempotency_key'] ?? null,
                    'reversal_of_entry_id' => $attributes['reversal_of_entry_id'] ?? null,
                    'created_by' => $attributes['created_by'] ?? null,
                ]);

                foreach ($lines as $index => $line) {
                    $debit = $this->assertValidXofInteger($line['debit'] ?? 0, 'debit');
                    $credit = $this->assertValidXofInteger($line['credit'] ?? 0, 'credit');

                    if (! (($debit > 0 && $credit === 0) || ($credit > 0 && $debit === 0))) {
                        throw new AccountingDomainException(
                            'Each entry line must have either a strictly positive debit or a strictly positive credit, never both.'
                        );
                    }

                    EntryLine::query()->create([
                        'entry_id' => $entry->id,
                        'account_id' => $line['account_id'],
                        'line_number' => $line['line_number'] ?? ($index + 1),
                        'description' => $line['description'] ?? null,
                        'debit' => $debit,
                        'credit' => $credit,
                    ]);
                }

                return $entry->load('lines');
            });
        } catch (QueryException $exception) {
            if ($this->isDuplicateIdempotencyKeyError($exception)) {
                throw new DuplicateIdempotencyKeyException(
                    'An accounting entry with this idempotency key already exists for this company.',
                    previous: $exception
                );
            }

            throw $exception;
        }
    }

    /**
     * Validate a draft accounting entry transactionally with row-level InnoDB locks.
     */
    public function validateEntry(Entry|int $entry, int $validatedByUserId): Entry
    {
        $entryId = $entry instanceof Entry ? $entry->id : $entry;

        return DB::transaction(function () use ($entryId, $validatedByUserId): Entry {
            /** @var Entry|null $lockedEntry */
            $lockedEntry = Entry::query()
                ->whereKey($entryId)
                ->lockForUpdate()
                ->first();

            if ($lockedEntry === null) {
                throw new AccountingDomainException("Accounting entry #{$entryId} does not exist.");
            }

            if ($lockedEntry->status !== EntryStatus::Draft) {
                throw new AccountingDomainException('Only draft accounting entries can be validated.');
            }

            $lockedLines = EntryLine::query()
                ->where('entry_id', $lockedEntry->id)
                ->orderBy('line_number')
                ->lockForUpdate()
                ->get();

            if ($lockedLines->count() < 2) {
                throw new AccountingDomainException('An accounting entry must contain at least two lines to be validated.');
            }

            $accountIds = $lockedLines->pluck('account_id')->unique()->values()->all();
            $accounts = Account::query()
                ->whereIn('id', $accountIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($lockedLines as $line) {
                /** @var Account|null $account */
                $account = $accounts->get($line->account_id);

                if ($account === null) {
                    throw new AccountingDomainException("Account #{$line->account_id} does not exist.");
                }

                if ($account->company_id !== $lockedEntry->company_id) {
                    throw new AccountingDomainException(
                        "Account #{$account->id} ({$account->code}) does not belong to company #{$lockedEntry->company_id}."
                    );
                }

                if (! $account->is_active || ! $account->is_postable) {
                    throw new AccountingDomainException(
                        "Account #{$account->id} ({$account->code}) is inactive or not postable."
                    );
                }
            }

            /** @var FiscalYear|null $fiscalYear */
            $fiscalYear = FiscalYear::query()
                ->whereKey($lockedEntry->fiscal_year_id)
                ->lockForUpdate()
                ->first();

            if ($fiscalYear === null || $fiscalYear->company_id !== $lockedEntry->company_id) {
                throw new AccountingDomainException('Fiscal year does not exist or does not belong to the entry company.');
            }

            if ($fiscalYear->status !== FiscalYearStatus::Open) {
                throw new AccountingDomainException('Cannot validate an accounting entry in a closed fiscal year.');
            }

            $entryDate = $lockedEntry->entry_date->format('Y-m-d');
            $startDate = $fiscalYear->start_date->format('Y-m-d');
            $endDate = $fiscalYear->end_date->format('Y-m-d');

            if ($entryDate < $startDate || $entryDate > $endDate) {
                throw new AccountingDomainException(
                    "Entry date {$entryDate} is outside fiscal year period [{$startDate}, {$endDate}]."
                );
            }

            /** @var Journal|null $journal */
            $journal = Journal::query()
                ->whereKey($lockedEntry->journal_id)
                ->lockForUpdate()
                ->first();

            if ($journal === null || $journal->company_id !== $lockedEntry->company_id || ! $journal->is_active) {
                throw new AccountingDomainException('Journal is missing, inactive, or does not belong to the entry company.');
            }

            /** @var object{line_count: int|string, total_debit: int|string, total_credit: int|string} $totals */
            $totals = DB::selectOne(
                'SELECT COUNT(*) AS line_count, CAST(COALESCE(SUM(`debit`), 0) AS UNSIGNED) AS total_debit, CAST(COALESCE(SUM(`credit`), 0) AS UNSIGNED) AS total_credit FROM `entry_lines` WHERE `entry_id` = ?',
                [$lockedEntry->id]
            );

            $lineCount = (int) $totals->line_count;
            $totalDebit = $this->parseUnsignedIntegerString((string) $totals->total_debit);
            $totalCredit = $this->parseUnsignedIntegerString((string) $totals->total_credit);

            if ($lineCount < 2) {
                throw new AccountingDomainException('An accounting entry must contain at least two lines to be validated.');
            }

            if ($totalDebit !== $totalCredit) {
                throw new AccountingDomainException(
                    "Accounting entry is unbalanced: total debit ({$totalDebit} XOF) != total credit ({$totalCredit} XOF)."
                );
            }

            if ($totalDebit === '0') {
                throw new AccountingDomainException('Accounting entry total must be strictly greater than zero.');
            }

            $validatedAt = CarbonImmutable::now();

            Entry::withinValidationService(function () use ($lockedEntry, $validatedAt, $validatedByUserId): void {
                $lockedEntry->status = EntryStatus::Validated;
                $lockedEntry->validated_at = $validatedAt;
                $lockedEntry->validated_by = $validatedByUserId;
                $lockedEntry->save();
            });

            AccountingAuditLog::query()->create([
                'company_id' => $lockedEntry->company_id,
                'entry_id' => $lockedEntry->id,
                'user_id' => $validatedByUserId,
                'action' => 'entry.validated',
                'payload' => [
                    'entry_id' => $lockedEntry->id,
                    'fiscal_year_id' => $lockedEntry->fiscal_year_id,
                    'journal_id' => $lockedEntry->journal_id,
                    'entry_date' => $entryDate,
                    'line_count' => $lineCount,
                    'total_debit_xof' => $this->toJsonSafeInteger($totalDebit),
                    'total_credit_xof' => $this->toJsonSafeInteger($totalCredit),
                    'validated_at' => $validatedAt->toIso8601String(),
                    'validated_by' => $validatedByUserId,
                ],
                'created_at' => $validatedAt,
            ]);

            return $lockedEntry->refresh()->load('lines');
        });
    }

    /**
     * Create a reversal (contre-passation) for a validated accounting entry without modifying the original entry.
     */
    public function reverseEntry(
        Entry|int $originalEntry,
        int $userId,
        ?string $reversalDate = null,
        ?string $description = null,
        ?string $idempotencyKey = null,
        bool $autoValidate = true,
    ): Entry {
        $originalEntryId = $originalEntry instanceof Entry ? $originalEntry->id : $originalEntry;

        try {
            return DB::transaction(function () use (
                $originalEntryId,
                $userId,
                $reversalDate,
                $description,
                $idempotencyKey,
                $autoValidate
            ): Entry {
                /** @var Entry|null $original */
                $original = Entry::query()
                    ->whereKey($originalEntryId)
                    ->lockForUpdate()
                    ->first();

                if ($original === null) {
                    throw new AccountingDomainException("Accounting entry #{$originalEntryId} does not exist.");
                }

                if ($original->status !== EntryStatus::Validated) {
                    throw new AccountingDomainException('Only validated accounting entries can be reversed.');
                }

                $targetDate = $reversalDate ?? $original->entry_date->format('Y-m-d');

                /** @var FiscalYear|null $targetFiscalYear */
                $targetFiscalYear = FiscalYear::query()
                    ->where('company_id', $original->company_id)
                    ->where('status', FiscalYearStatus::Open->value)
                    ->whereDate('start_date', '<=', $targetDate)
                    ->whereDate('end_date', '>=', $targetDate)
                    ->lockForUpdate()
                    ->first();

                if ($targetFiscalYear === null) {
                    throw new AccountingDomainException(
                        "No open fiscal year found for company #{$original->company_id} on date {$targetDate}."
                    );
                }

                $originalLines = EntryLine::query()
                    ->where('entry_id', $original->id)
                    ->orderBy('line_number')
                    ->get();

                $reversal = Entry::query()->create([
                    'company_id' => $original->company_id,
                    'fiscal_year_id' => $targetFiscalYear->id,
                    'journal_id' => $original->journal_id,
                    'reference' => $original->reference !== null ? 'REV-'.$original->reference : null,
                    'entry_date' => $targetDate,
                    'description' => $description ?? "Contre-passation de l'écriture #{$original->id}",
                    'idempotency_key' => $idempotencyKey,
                    'reversal_of_entry_id' => $original->id,
                    'created_by' => $userId,
                ]);

                foreach ($originalLines as $line) {
                    EntryLine::query()->create([
                        'entry_id' => $reversal->id,
                        'account_id' => $line->account_id,
                        'line_number' => $line->line_number,
                        'description' => $line->description,
                        'debit' => (int) $line->credit,
                        'credit' => (int) $line->debit,
                    ]);
                }

                if ($autoValidate) {
                    $reversal = $this->validateEntry($reversal, $userId);
                }

                AccountingAuditLog::query()->create([
                    'company_id' => $original->company_id,
                    'entry_id' => $reversal->id,
                    'user_id' => $userId,
                    'action' => 'entry.reversed',
                    'payload' => [
                        'original_entry_id' => $original->id,
                        'reversal_entry_id' => $reversal->id,
                        'reversal_date' => $targetDate,
                        'auto_validated' => $autoValidate,
                    ],
                    'created_at' => CarbonImmutable::now(),
                ]);

                return $reversal->refresh()->load('lines');
            });
        } catch (QueryException $exception) {
            if ($this->isDuplicateIdempotencyKeyError($exception)) {
                throw new DuplicateIdempotencyKeyException(
                    'A reversal entry with this idempotency key already exists for this company.',
                    previous: $exception
                );
            }

            throw $exception;
        }
    }

    private function assertValidXofInteger(mixed $amount, string $field): int
    {
        if (! is_int($amount)) {
            throw new AccountingDomainException("Amount for {$field} must be a 64-bit integer in XOF.");
        }

        if ($amount < 0) {
            throw new AccountingDomainException("Amount for {$field} must be greater than or equal to zero.");
        }

        return $amount;
    }

    private function parseUnsignedIntegerString(string $value): string
    {
        if (! preg_match('/^\d+$/', $value)) {
            throw new AccountingDomainException("Unexpected non-integer SQL aggregate value: {$value}");
        }

        $trimmed = ltrim($value, '0');

        return $trimmed === '' ? '0' : $trimmed;
    }

    private function toJsonSafeInteger(string $unsignedInteger): int|string
    {
        $maxSigned = (string) PHP_INT_MAX;

        if (
            strlen($unsignedInteger) < strlen($maxSigned)
            || (strlen($unsignedInteger) === strlen($maxSigned) && strcmp($unsignedInteger, $maxSigned) <= 0)
        ) {
            return (int) $unsignedInteger;
        }

        return $unsignedInteger;
    }

    private function isDuplicateIdempotencyKeyError(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? null;
        $driverCode = $exception->errorInfo[1] ?? null;
        $message = $exception->getMessage();

        return $sqlState === '23000'
            && (int) $driverCode === 1062
            && str_contains($message, 'uq_entries_company_idempotency');
    }
}
