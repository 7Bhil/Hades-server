<?php

namespace Database\Factories;

use App\Enums\JournalType;
use App\Models\Company;
use App\Models\Journal;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Journal>
 */
class JournalFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => strtoupper(fake()->unique()->lexify('J??')),
            'name' => 'Journal '.fake()->word(),
            'type' => JournalType::General,
            'is_active' => true,
        ];
    }
}
