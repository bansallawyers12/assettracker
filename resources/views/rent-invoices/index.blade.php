<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 lg:flex-row lg:flex-wrap lg:items-start lg:justify-between">
            <div class="min-w-0">
                <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                    {{ $businessEntity->legal_name }}
                </p>
                <h2 class="mt-1 text-2xl font-bold text-gray-900 dark:text-white">Rent Invoices</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                    Taxable leases: GST-inclusive at 10%. GST-not-applicable leases: no GST on the rent amount. One invoice per lease per calendar month. Management commission is a separate unpaid bill, not a deduction from the tenant invoice.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" onclick="document.getElementById('generate-all-modal').classList.remove('hidden')"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3.5 py-2 text-sm font-semibold text-white shadow-xs hover:bg-indigo-500">
                    Generate All Invoices
                </button>
                <a href="{{ route('business-entities.invoices.index', $businessEntity) }}"
                   class="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3.5 py-2 text-sm font-medium text-gray-700 shadow-xs hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">
                    All Invoices
                </a>
                <a href="{{ route('business-entities.show', $businessEntity) }}"
                   class="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3.5 py-2 text-sm font-medium text-gray-700 shadow-xs hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">
                    Back to Entity
                </a>
            </div>
        </div>
    </x-slot>

    <div class="py-8 w-full px-4 sm:px-6 lg:px-8">
        @if (session('success'))
            <div class="mb-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-800 dark:bg-green-900/30 dark:text-green-200">{{ session('success') }}</div>
        @endif

        @if (session('error'))
            <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-800 dark:bg-red-900/30 dark:text-red-200">{{ session('error') }}</div>
        @endif

        <div class="mb-6 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xs dark:border-gray-800 dark:bg-gray-900">
            <div class="border-b border-gray-200 px-4 py-3 dark:border-gray-800">
                <h3 class="text-sm font-semibold text-gray-900 dark:text-white">Properties & Leases</h3>
            </div>
            <div class="px-4 py-5">
                @if ($leaseableAssets->count() > 0)
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                        @foreach ($leaseableAssets as $asset)
                            <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                                <h4 class="font-medium text-gray-900 dark:text-white">{{ $asset->name }}</h4>
                                <p class="text-sm text-gray-500 dark:text-gray-400">{{ $asset->address }}</p>

                                @if ($asset->leases->count() > 0)
                                    @foreach ($asset->leases as $lease)
                                        <div class="mt-3 rounded-lg bg-gray-50 p-3 dark:bg-gray-800/60">
                                            <div class="flex flex-wrap items-start justify-between gap-2">
                                                <div>
                                                    <p class="text-sm font-medium text-gray-900 dark:text-white">
                                                        {{ $lease->tenant ? $lease->tenant->name : 'No Tenant' }}
                                                    </p>
                                                    <p class="text-sm text-gray-500 dark:text-gray-400">
                                                        ${{ number_format($lease->rental_amount, 2) }} {{ $lease->payment_frequency }}
                                                        · {{ $lease->gst_applicable ? 'GST 10% inc' : 'GST n/a' }}
                                                    </p>
                                                    <p class="text-xs text-gray-400">
                                                        {{ \Carbon\Carbon::parse($lease->start_date)->format('M j, Y') }} -
                                                        {{ $lease->end_date ? \Carbon\Carbon::parse($lease->end_date)->format('M j, Y') : 'Ongoing' }}
                                                    </p>
                                                    @php $card = $workflowCards[$lease->id] ?? null; @endphp
                                                    @if ($card)
                                                        <p class="mt-2 text-xs text-gray-600 dark:text-gray-300">
                                                            {{ $card['is_active'] ? 'Workflow on' : 'Workflow paused' }}
                                                            · issue {{ $card['issue_day'] }}
                                                            · due {{ $card['due_day'] }}
                                                            · send {{ $card['send_day'] }}
                                                        </p>
                                                        <p class="text-xs text-gray-500 dark:text-gray-400">
                                                            Next issue {{ $card['next_issue']->format('j M Y') }}
                                                            · next due {{ $card['next_due']->format('j M Y') }}
                                                            · next send {{ $card['next_send']->format('j M Y') }}
                                                        </p>
                                                        @if ($card['skip_reason'])
                                                            <p class="mt-1 text-xs text-amber-700 dark:text-amber-300">{{ $card['skip_reason'] }}</p>
                                                        @endif
                                                    @endif
                                                </div>
                                                <div class="flex flex-wrap gap-2">
                                                    <a href="{{ route('business-entities.rent-invoices.preview', [$businessEntity, $lease]) }}"
                                                       class="text-sm font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400">
                                                        Preview
                                                    </a>
                                                    <a href="{{ route('business-entities.rent-invoices.preview', [$businessEntity, $lease]) }}"
                                                       class="text-sm font-medium text-emerald-700 hover:text-emerald-600 dark:text-emerald-400">
                                                        Generate
                                                    </a>
                                                    @unless ($businessEntity->isClosed())
                                                        <button type="button"
                                                                class="text-sm font-medium text-gray-700 hover:text-gray-900 dark:text-gray-200"
                                                                onclick="document.getElementById('workflow-modal-{{ $lease->id }}').classList.remove('hidden')">
                                                            Edit
                                                        </button>
                                                    @endunless
                                                </div>
                                            </div>
                                        </div>
                                        @php $card = $workflowCards[$lease->id] ?? null; @endphp
                                        @if ($card)
                                            @php
                                                $openWorkflow = (string) old('workflow_lease_id') === (string) $lease->id
                                                    && $errors->hasAny(['workflow_is_active', 'workflow_auto_post', 'workflow_amount', 'workflow_issue_day', 'workflow_due_day', 'workflow_send_day', 'workflow_commission_percent', 'workflow_agent_name']);
                                            @endphp
                                            <div id="workflow-modal-{{ $lease->id }}" class="fixed inset-0 z-50 h-full w-full overflow-y-auto bg-gray-600/50 {{ $openWorkflow ? '' : 'hidden' }}">
                                                <div class="relative top-16 mx-auto w-full max-w-lg rounded-md border border-gray-200 bg-white p-5 shadow-lg dark:border-gray-700 dark:bg-gray-900">
                                                    <h3 class="mb-1 text-lg font-medium text-gray-900 dark:text-white">Rent workflow</h3>
                                                    <p class="mb-4 text-sm text-gray-500 dark:text-gray-400">{{ $asset->name }} · {{ $lease->tenant?->name ?? 'No Tenant' }}</p>
                                                    <form method="POST" action="{{ route('business-entities.rent-invoices.workflow.update', [$businessEntity, $lease]) }}">
                                                        @csrf
                                                        @method('PUT')
                                                        <input type="hidden" name="workflow_lease_id" value="{{ $lease->id }}">
                                                        @include('assets.partials.leases.workflow-fields', ['lease' => $lease, 'scopeOldToLease' => true])
                                                        <div class="mt-4 flex justify-end gap-3">
                                                            <button type="button"
                                                                    onclick="document.getElementById('workflow-modal-{{ $lease->id }}').classList.add('hidden')"
                                                                    class="rounded-lg border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200">
                                                                Cancel
                                                            </button>
                                                            <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500">
                                                                Save
                                                            </button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                        @endif
                                    @endforeach
                                @else
                                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">No Active Leases</p>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @else
                    <div class="py-8 text-center">
                        <div class="mx-auto h-12 w-12 text-gray-400">
                            <x-lucide-building-2 />
                        </div>
                        <h3 class="mt-2 text-sm font-medium text-gray-900 dark:text-white">No Leasable Properties</h3>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Add a house, office, suite, or other leased asset with an active lease to generate rent invoices.</p>
                    </div>
                @endif
            </div>
        </div>

        @if ($existingInvoices->count() > 0)
            <div class="mb-6 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xs dark:border-gray-800 dark:bg-gray-900">
                <div class="border-b border-gray-200 px-4 py-3 dark:border-gray-800">
                    <h3 class="text-sm font-semibold text-gray-900 dark:text-white">
                        Current Month Invoices ({{ \Carbon\Carbon::now()->format('F Y') }})
                    </h3>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50/90 dark:bg-gray-800/60">
                            <tr class="border-b border-gray-200 dark:border-gray-800">
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Invoice #</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Customer</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Reference</th>
                                <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Amount</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Status</th>
                                <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($existingInvoices as $invoice)
                                <tr>
                                    <td class="whitespace-nowrap px-4 py-3.5 font-mono text-xs font-semibold text-gray-900 dark:text-white">
                                        {{ $invoice->invoice_number }}
                                    </td>
                                    <td class="px-4 py-3.5 text-gray-900 dark:text-gray-100">{{ $invoice->customer_name }}</td>
                                    <td class="px-4 py-3.5 text-gray-500 dark:text-gray-400">{{ $invoice->reference }}</td>
                                    <td class="whitespace-nowrap px-4 py-3.5 text-right tabular-nums text-gray-900 dark:text-white">${{ number_format($invoice->total_amount, 2) }}</td>
                                    <td class="px-4 py-3.5">
                                        <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium
                                            @if ($invoice->status === 'paid') bg-green-100 text-green-800
                                            @elseif ($invoice->status === 'partial') bg-amber-100 text-amber-800
                                            @elseif ($invoice->status === 'approved') bg-blue-100 text-blue-800
                                            @else bg-yellow-100 text-yellow-800 @endif">
                                            {{ \App\Models\Invoice::$statuses[$invoice->status] ?? ucfirst($invoice->status) }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3.5 text-right">
                                        <a href="{{ route('business-entities.invoices.show', [$businessEntity, $invoice]) }}"
                                           class="text-sm font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400">View</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if (count($upcomingInvoices) > 0)
            <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xs dark:border-gray-800 dark:bg-gray-900">
                <div class="border-b border-gray-200 px-4 py-3 dark:border-gray-800">
                    <h3 class="text-sm font-semibold text-gray-900 dark:text-white">Upcoming Rent Invoices (Next 6 Months)</h3>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50/90 dark:bg-gray-800/60">
                            <tr class="border-b border-gray-200 dark:border-gray-800">
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Property</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Tenant</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Invoice Date</th>
                                <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Amount</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($upcomingInvoices as $upcoming)
                                <tr>
                                    <td class="whitespace-nowrap px-4 py-3.5 font-medium text-gray-900 dark:text-white">{{ $upcoming['asset']->name }}</td>
                                    <td class="whitespace-nowrap px-4 py-3.5 text-gray-900 dark:text-gray-100">{{ $upcoming['tenant'] ? $upcoming['tenant']->name : 'No Tenant' }}</td>
                                    <td class="whitespace-nowrap px-4 py-3.5 text-gray-500 dark:text-gray-400">{{ $upcoming['invoice_date']->format('M j, Y') }}</td>
                                    <td class="whitespace-nowrap px-4 py-3.5 text-right tabular-nums text-gray-900 dark:text-white">${{ number_format($upcoming['rent_amount'], 2) }}</td>
                                    <td class="whitespace-nowrap px-4 py-3.5">
                                        <span class="inline-flex items-center rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-medium text-gray-800 dark:bg-gray-800 dark:text-gray-200">
                                            {{ ucfirst($upcoming['status']) }}
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>

    @php
        $openGenerate = $errors->hasAny(['from_month', 'to_month', 'asset_id', 'commission_percent', 'agent_name']);
    @endphp
    <div id="generate-all-modal" class="fixed inset-0 z-50 h-full w-full overflow-y-auto bg-gray-600/50 {{ $openGenerate ? '' : 'hidden' }}">
        <div class="relative top-16 mx-auto w-full max-w-lg rounded-md border border-gray-200 bg-white p-5 shadow-lg dark:border-gray-700 dark:bg-gray-900">
            <div class="mt-3">
                <h3 class="mb-1 text-lg font-medium text-gray-900 dark:text-white">Generate Rent Invoices</h3>
                <p class="mb-4 text-sm text-gray-500 dark:text-gray-400">One draft per lease for each month in the range. Months that already have an invoice are skipped. Commission, if entered, is a separate unpaid management-fee bill (account 5110, GST inclusive) and does not reduce the rent.</p>
                <form action="{{ route('business-entities.rent-invoices.preview-bulk', $businessEntity) }}" method="POST">
                    @csrf
                    <div class="mb-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label for="from_month" class="block text-sm font-medium text-gray-700 dark:text-gray-300">From Month</label>
                            <input type="month" name="from_month" id="from_month" required
                                   value="{{ old('from_month', now()->format('Y-m')) }}"
                                   class="mt-1 block w-full rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-white" />
                            @error('from_month')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                        <div>
                            <label for="to_month" class="block text-sm font-medium text-gray-700 dark:text-gray-300">To Month</label>
                            <input type="month" name="to_month" id="to_month" required
                                   value="{{ old('to_month', now()->format('Y-m')) }}"
                                   class="mt-1 block w-full rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-white" />
                            @error('to_month')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                    <div class="mb-4">
                        <label for="asset_id" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Property</label>
                        <select name="asset_id" id="asset_id"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-white">
                            <option value="">All Leased Properties</option>
                            @foreach ($leaseableAssets as $asset)
                                <option value="{{ $asset->id }}" @selected((string) old('asset_id') === (string) $asset->id)>{{ $asset->name }}</option>
                            @endforeach
                        </select>
                        @error('asset_id')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                    <div class="mb-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label for="commission_percent" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Management Commission %</label>
                            <input type="number" name="commission_percent" id="commission_percent" min="0" max="100" step="0.01"
                                   value="{{ old('commission_percent') }}"
                                   placeholder="Leave blank for rent only"
                                   class="mt-1 block w-full rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-white" />
                            @error('commission_percent')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                        <div>
                            <label for="agent_name" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Agent Name</label>
                            <input type="text" name="agent_name" id="agent_name" maxlength="255"
                                   value="{{ old('agent_name') }}"
                                   placeholder="Optional"
                                   class="mt-1 block w-full rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-white" />
                            @error('agent_name')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                    <div class="flex justify-end gap-3">
                        <button type="button"
                                onclick="document.getElementById('generate-all-modal').classList.add('hidden')"
                                class="rounded-lg border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200">
                            Cancel
                        </button>
                        <button type="submit"
                                class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500">
                            Preview
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
