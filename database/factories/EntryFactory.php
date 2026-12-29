<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Entry;
use App\Models\FiscalYear;
use App\Models\Journal;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Entry>
 */
class EntryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'fiscal_year_id' => FiscalYear::factory(),
            'journal_id' => Journal::factory(),
            'reference' => 'REF-'.fake()->unique()->numerify('######'),
            'entry_date' => '2026-06-15',
            'description' => fake()->sentence(4),
            'idempotency_key' => null,
            'reversal_of_entry_id' => null,
            'created_by' => null,
        ];
    }
}
