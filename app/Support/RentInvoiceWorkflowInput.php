<?php

namespace App\Support;

use App\Models\Lease;
use App\Models\RentInvoiceWorkflow;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class RentInvoiceWorkflowInput
{
    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'workflow_is_active' => ['nullable', 'boolean'],
            'workflow_auto_post' => ['nullable', 'boolean'],
            'workflow_amount' => ['nullable', 'numeric', 'min:0'],
            'workflow_issue_day' => ['nullable', 'integer', 'min:1', 'max:31'],
            'workflow_due_day' => ['nullable', 'integer', 'min:1', 'max:31'],
            'workflow_send_day' => ['nullable', 'integer', 'min:1', 'max:31'],
            'workflow_commission_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'workflow_agent_name' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function validated(Request $request, Lease $lease): array
    {
        $data = $request->validate(self::rules());

        $defaults = RentInvoiceWorkflow::defaults();
        $issueDay = (int) ($data['workflow_issue_day'] ?? $defaults['issue_day']);
        $dueDay = (int) ($data['workflow_due_day'] ?? $defaults['due_day']);
        $sendDay = (int) ($data['workflow_send_day'] ?? $defaults['send_day']);
        $isActive = $request->boolean('workflow_is_active');

        if ($isActive && ! $lease->isMonthly()) {
            throw ValidationException::withMessages([
                'workflow_is_active' => 'This job runs for monthly leases only.',
            ]);
        }

        if (RentInvoiceWorkflowDates::sendFallsAfterDue($lease, $issueDay, $dueDay, $sendDay)) {
            throw ValidationException::withMessages([
                'workflow_send_day' => 'Send day must be on or before the due date of that cycle.',
            ]);
        }

        $amount = $data['workflow_amount'] ?? null;
        $amount = ($amount === null || $amount === '') ? null : round((float) $amount, 2);

        $percent = $data['workflow_commission_percent'] ?? null;
        $percent = ($percent === null || $percent === '' || (float) $percent <= 0)
            ? null
            : round((float) $percent, 2);

        $agentName = trim((string) ($data['workflow_agent_name'] ?? ''));

        return [
            'is_active' => $isActive,
            'auto_post' => $request->has('workflow_auto_post')
                ? $request->boolean('workflow_auto_post')
                : true,
            'amount' => $amount !== null && $amount > 0 ? $amount : null,
            'issue_day' => $issueDay,
            'due_day' => $dueDay,
            'send_day' => $sendDay,
            'commission_percent' => $percent,
            'agent_name' => $agentName !== '' ? $agentName : null,
        ];
    }

    public static function save(Lease $lease, array $attributes): RentInvoiceWorkflow
    {
        return $lease->rentInvoiceWorkflow()->updateOrCreate(
            ['lease_id' => $lease->id],
            $attributes,
        );
    }
}
