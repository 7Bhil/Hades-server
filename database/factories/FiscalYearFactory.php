<?php

namespace Database\Factories;

use App\Enums\FiscalYearStatus;
use App\Models\Company;
use App\Models\FiscalYear;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FiscalYear>
 */
class FiscalYearFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'FY-2026',
            'label' => 'Exercice 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => FiscalYearStatus::Open,
            'closed_at' => null,
            'closed_by' => null,
        ];
    }

    public function closed(int $closedBy): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => FiscalYearStatus::Closed,
            'closed_at' => now(),
            'closed_by' => $closedBy,
        ]);
    }
}
