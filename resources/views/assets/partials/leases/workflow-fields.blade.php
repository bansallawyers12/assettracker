@php
    $workflow = $lease->rentInvoiceWorkflow ?? null;
    $defaults = \App\Models\RentInvoiceWorkflow::defaults();
    $scopeOldToLease = $scopeOldToLease ?? false;
    $useOld = ! $scopeOldToLease
        || old('workflow_lease_id') === null
        || (string) old('workflow_lease_id') === (string) ($lease->id ?? '');
    $oldWorkflow = function (string $key, mixed $default = null) use ($useOld) {
        return $useOld ? old($key, $default) : $default;
    };
@endphp
<div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
    <p class="text-sm font-medium text-gray-900 dark:text-white">Rent invoice workflow</p>
    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
        Monthly leases only. Days are 1–31; a shorter month uses its last day. GST stays on the lease. Turning this on lets the 7:00am job create, post, and email that month’s invoice.
    </p>

    <input type="hidden" name="workflow_is_active" value="0">
    <label class="mt-3 inline-flex items-center gap-2 text-sm text-gray-800 dark:text-gray-200">
        <input type="checkbox" name="workflow_is_active" value="1" class="rounded-sm border-gray-300"
               @checked(filter_var($oldWorkflow('workflow_is_active', $workflow?->is_active ?? $defaults['is_active']), FILTER_VALIDATE_BOOLEAN))>
        Active
    </label>
    @if ($useOld)
        @error('workflow_is_active')
            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
        @enderror
    @endif

    <input type="hidden" name="workflow_auto_post" value="0">
    <label class="mt-2 inline-flex items-center gap-2 text-sm text-gray-800 dark:text-gray-200">
        <input type="checkbox" name="workflow_auto_post" value="1" class="rounded-sm border-gray-300"
               @checked(filter_var($oldWorkflow('workflow_auto_post', $workflow?->auto_post ?? $defaults['auto_post']), FILTER_VALIDATE_BOOLEAN))>
        Auto-post (marks the invoice approved so it can be emailed)
    </label>

    <div class="mt-3">
        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Amount override</label>
        <input type="number" name="workflow_amount" step="0.01" min="0"
               value="{{ $oldWorkflow('workflow_amount', $workflow?->amount) }}"
               placeholder="Blank uses the lease rent"
               class="mt-1 block w-full rounded-lg border-gray-300 shadow-xs focus:ring-indigo-500 focus:border-indigo-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white text-sm">
        @if ($useOld)
            @error('workflow_amount')
                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
            @enderror
        @endif
    </div>

    <div class="mt-3 grid grid-cols-3 gap-3">
        <div>
            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Issue day</label>
            <input type="number" name="workflow_issue_day" min="1" max="31" required
                   value="{{ $oldWorkflow('workflow_issue_day', $workflow?->issue_day ?? $defaults['issue_day']) }}"
                   class="mt-1 block w-full rounded-lg border-gray-300 shadow-xs focus:ring-indigo-500 focus:border-indigo-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white text-sm">
            @if ($useOld)
                @error('workflow_issue_day')
                    <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                @enderror
            @endif
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Due day</label>
            <input type="number" name="workflow_due_day" min="1" max="31" required
                   value="{{ $oldWorkflow('workflow_due_day', $workflow?->due_day ?? $defaults['due_day']) }}"
                   class="mt-1 block w-full rounded-lg border-gray-300 shadow-xs focus:ring-indigo-500 focus:border-indigo-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white text-sm">
            @if ($useOld)
                @error('workflow_due_day')
                    <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                @enderror
            @endif
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Send day</label>
            <input type="number" name="workflow_send_day" min="1" max="31" required
                   value="{{ $oldWorkflow('workflow_send_day', $workflow?->send_day ?? $defaults['send_day']) }}"
                   class="mt-1 block w-full rounded-lg border-gray-300 shadow-xs focus:ring-indigo-500 focus:border-indigo-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white text-sm">
            @if ($useOld)
                @error('workflow_send_day')
                    <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                @enderror
            @endif
        </div>
    </div>

    <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div>
            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Commission %</label>
            <input type="number" name="workflow_commission_percent" min="0" max="100" step="0.01"
                   value="{{ $oldWorkflow('workflow_commission_percent', $workflow?->commission_percent) }}"
                   placeholder="Optional"
                   class="mt-1 block w-full rounded-lg border-gray-300 shadow-xs focus:ring-indigo-500 focus:border-indigo-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white text-sm">
            @if ($useOld)
                @error('workflow_commission_percent')
                    <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                @enderror
            @endif
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Agent name</label>
            <input type="text" name="workflow_agent_name" maxlength="255"
                   value="{{ $oldWorkflow('workflow_agent_name', $workflow?->agent_name) }}"
                   placeholder="Optional"
                   class="mt-1 block w-full rounded-lg border-gray-300 shadow-xs focus:ring-indigo-500 focus:border-indigo-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white text-sm">
            @if ($useOld)
                @error('workflow_agent_name')
                    <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                @enderror
            @endif
        </div>
    </div>
</div>
