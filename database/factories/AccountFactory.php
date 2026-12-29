<?php

namespace Database\Factories;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Account>
 */
class AccountFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => (string) fake()->unique()->numberBetween(100000, 999999),
            'name' => fake()->words(3, true),
            'type' => AccountType::Asset,
            'is_active' => true,
            'is_postable' => true,
        ];
    }
}
