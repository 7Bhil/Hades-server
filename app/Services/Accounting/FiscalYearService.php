<?php

namespace App\Services\Accounting;

use App\Enums\FiscalYearStatus;
use App\Exceptions\Accounting\AccountingDomainException;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Models\FiscalYear;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class FiscalYearService
{
    /**
     * Create a fiscal year while locking the parent company row to prevent concurrent overlap races.
     *
     * @param  array{
     *     code: string,
     *     label: string,
     *     start_date: string,
     *     end_date: string,
     * }  $attributes
     */
    public function createFiscalYear(Company|int $company, array $attributes): FiscalYear
    {
        $companyId = $company instanceof Company ? $company->id : $company;

        return DB::transaction(function () use ($companyId, $attributes): FiscalYear {
            /** @var Company|null $lockedCompany */
            $lockedCompany = Company::query()
                ->whereKey($companyId)
                ->lockForUpdate()
                ->first();

            if ($lockedCompany === null) {
                throw new AccountingDomainException("Company #{$companyId} does not exist.");
            }

            if ($attributes['start_date'] > $attributes['end_date']) {
                throw new AccountingDomainException('Fiscal year start_date must be less than or equal to end_date.');
            }

            $overlapExists = FiscalYear::query()
                ->where('company_id', $lockedCompany->id)
                ->whereDate('start_date', '<=', $attributes['end_date'])
                ->whereDate('end_date', '>=', $attributes['start_date'])
                ->lockForUpdate()
                ->exists();

            if ($overlapExists) {
                throw new AccountingDomainException('Fiscal year dates overlap with an existing fiscal year for this company.');
            }

            return FiscalYear::query()->create([
                'company_id' => $lockedCompany->id,
                'code' => $attributes['code'],
                'label' => $attributes['label'],
                'start_date' => $attributes['start_date'],
                'end_date' => $attributes['end_date'],
                'status' => FiscalYearStatus::Open,
            ]);
        });
    }

    /**
     * Close an open fiscal year inside a transaction.
     */
    public function closeFiscalYear(FiscalYear|int $fiscalYear, int $closedByUserId): FiscalYear
    {
        $fiscalYearId = $fiscalYear instanceof FiscalYear ? $fiscalYear->id : $fiscalYear;

        return DB::transaction(function () use ($fiscalYearId, $closedByUserId): FiscalYear {
            /** @var FiscalYear|null $lockedFiscalYear */
            $lockedFiscalYear = FiscalYear::query()
                ->whereKey($fiscalYearId)
                ->lockForUpdate()
                ->first();

            if ($lockedFiscalYear === null) {
                throw new AccountingDomainException("Fiscal year #{$fiscalYearId} does not exist.");
            }

            if ($lockedFiscalYear->status === FiscalYearStatus::Closed) {
                throw new AccountingDomainException('Fiscal year is already closed.');
            }

            $closedAt = CarbonImmutable::now();

            $lockedFiscalYear->status = FiscalYearStatus::Closed;
            $lockedFiscalYear->closed_at = $closedAt;
            $lockedFiscalYear->closed_by = $closedByUserId;
            $lockedFiscalYear->save();

            AccountingAuditLog::query()->create([
                'company_id' => $lockedFiscalYear->company_id,
                'entry_id' => null,
                'user_id' => $closedByUserId,
                'action' => 'fiscal_year.closed',
                'payload' => [
                    'fiscal_year_id' => $lockedFiscalYear->id,
                    'code' => $lockedFiscalYear->code,
                    'closed_at' => $closedAt->toIso8601String(),
                    'closed_by' => $closedByUserId,
                ],
                'created_at' => $closedAt,
            ]);

            return $lockedFiscalYear->refresh();
        });
    }
}
