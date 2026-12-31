<?php

namespace Database\Factories;

use App\Models\BankReconciliationRule;
use App\Models\BusinessEntity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BankReconciliationRule>
 */
class BankReconciliationRuleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'business_entity_id' => BusinessEntity::query()->value('id'),
            'bank_account_id' => null,
            'counterpart_bank_account_id' => null,
            'name' => 'Water',
            'rule_type' => BankReconciliationRule::TYPE_CODING,
            'match_text' => 'SOUTH EAST WATER',
            'direction' => BankReconciliationRule::DIRECTION_ANY,
            'payee_match_text' => null,
            'reference_match_text' => null,
            'match_mode' => BankReconciliationRule::MATCH_ALL,
            'amount_equals' => null,
            'amount_min' => null,
            'amount_max' => null,
            'transaction_type' => 'water_service_expenses',
            'chart_account_id' => null,
            'asset_id' => null,
            'is_active' => true,
            'sort_order' => 1,
        ];
    }
}
