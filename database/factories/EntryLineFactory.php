<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Entry;
use App\Models\EntryLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EntryLine>
 */
class EntryLineFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'entry_id' => Entry::factory(),
            'account_id' => Account::factory(),
            'line_number' => 1,
            'description' => fake()->sentence(3),
            'debit' => 10000,
            'credit' => 0,
        ];
    }
}
