<?php

namespace Database\Factories;

use App\Models\Lease;
use App\Models\RentInvoiceWorkflow;
use App\Support\RentInvoiceWorkflowDates;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RentInvoiceWorkflow>
 */
class RentInvoiceWorkflowFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lease_id' => Lease::query()->value('id'),
            'is_active' => false,
            'auto_post' => true,
            'amount' => null,
            'issue_day' => RentInvoiceWorkflowDates::DEFAULT_ISSUE_DAY,
            'due_day' => RentInvoiceWorkflowDates::DEFAULT_DUE_DAY,
            'send_day' => RentInvoiceWorkflowDates::DEFAULT_SEND_DAY,
            'commission_percent' => null,
            'agent_name' => null,
        ];
    }

    public function active(): static
    {
        return $this->state(fn (): array => [
            'is_active' => true,
        ]);
    }
}
