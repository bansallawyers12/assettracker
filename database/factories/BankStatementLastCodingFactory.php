<?php

namespace Database\Factories;

use App\Models\BankAccount;
use App\Models\BankStatementLastCoding;
use App\Models\BusinessEntity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BankStatementLastCoding>
 */
class BankStatementLastCodingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'business_entity_id' => BusinessEntity::query()->value('id'),
            'bank_account_id' => BankAccount::query()->value('id'),
            'description_key' => 'SOUTH EAST WATER',
            'transaction_type' => 'water_service_expenses',
            'chart_account_id' => null,
            'asset_id' => null,
        ];
    }
}
