<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center gap-4">
            <div>
                <h2 class="text-2xl font-bold text-gray-900 dark:text-white">
                    All Transactions
                </h2>
                @if (! empty($reportEntityScope))
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400" data-global-transactions-scope-hint data-report-entity-scope>
                        Income and expenses for {{ $reportEntityScopeLabel }}. The entity in the top bar is unchanged. Open a row for the full details.
                    </p>
                @elseif (! empty($workingEntityName))
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400" data-global-transactions-scope-hint data-working-entity-hint="{{ $workingEntityId }}">
                        Income and expenses for {{ $workingEntityName }}. Open a row for the full details.
                    </p>
                @else
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400" data-global-transactions-scope-hint>
                        Portfolio-wide income and expenses. Open a row for the full details.
                    </p>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <a href="{{ route('dashboard', array_filter([
                        'open_add_transaction' => 1,
                        'business_entity_id' => $filters['entity_id'] ?? null,
                    ])) }}"
                   class="inline-flex items-center px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-medium shadow-xs transition-colors"
                   data-global-transactions-add>
                    Add transaction
                </a>
                <a href="{{ route('dashboard') }}" class="inline-flex items-center px-4 py-2 bg-gray-200 hover:bg-gray-300 dark:bg-gray-700 dark:hover:bg-gray-600 text-gray-800 dark:text-gray-100 rounded-lg text-sm font-medium shadow-xs transition-colors">
                    Back to Dashboard
                </a>
            </div>
        </div>
    </x-slot>

    <div class="py-8 w-full px-4 sm:px-6 lg:px-8" data-global-transactions>
        @if (session('success'))
            <div class="mb-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-800 dark:bg-green-900/30 dark:text-green-200">
                {{ session('success') }}
            </div>
        @endif

        @php
            $formFilters = $formFilters ?? $filters;
        @endphp

        <form method="GET" action="{{ route('transactions.index') }}" class="mb-3" data-global-transactions-search>
            @foreach (\App\Support\TransactionListFilters::queryParams($formFilters, array_filter([
                'sort' => $tableSort->column,
                'order' => $tableSort->order,
                'all_dates' => ! empty($allDates) ? 1 : null,
            ]), false) as $hiddenName => $hiddenValue)
                @if ($hiddenName !== 'q' && is_array($hiddenValue))
                    @foreach ($hiddenValue as $hiddenItem)
                        <input type="hidden" name="{{ $hiddenName }}[]" value="{{ $hiddenItem }}">
                    @endforeach
                @elseif ($hiddenName !== 'q')
                    <input type="hidden" name="{{ $hiddenName }}" value="{{ $hiddenValue }}">
                @endif
            @endforeach
            <label for="global_tx_visible_search" class="sr-only">Search</label>
            <div class="flex flex-col gap-2 sm:flex-row">
                <input
                    id="global_tx_visible_search"
                    type="search"
                    name="q"
                    value="{{ $filters['q'] ?? '' }}"
                    placeholder="Search description, vendor, invoice #"
                    class="block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                >
                <button type="submit" class="inline-flex items-center justify-center rounded-md bg-indigo-600 px-3 py-2 text-xs font-semibold text-white hover:bg-indigo-500">
                    Search
                </button>
            </div>
        </form>

        @if (! empty($defaultedFinancialYear))
            <p class="mb-3 text-xs text-gray-600 dark:text-gray-300" data-tx-fy-default-notice>
                Showing the current financial year
                ({{ \Carbon\Carbon::parse($filters['date_from'])->format('d/m/Y') }}
                –
                {{ \Carbon\Carbon::parse($filters['date_to'])->format('d/m/Y') }}).
                <a href="{{ route('transactions.index', $showAllDatesQuery ?? ['all_dates' => 1]) }}" class="font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400">Show all dates</a>
            </p>
        @endif

        <div class="mb-6">
            @include('transactions.partials.collapsible-filters', [
                'filters' => $formFilters,
                'filtersActive' => $filtersActive,
                'idPrefix' => 'global_tx',
                'bodyId' => 'global-tx-filters-body',
                'storageKey' => 'global-tx-filters-expanded',
                'mode' => 'page',
                'wideGrid' => true,
                'showEntityFilter' => false,
                'entities' => $businessEntities,
                'showVendorFilter' => true,
                'vendors' => $vendors ?? collect(),
                'formAction' => route('transactions.index'),
                'clearUrl' => route('transactions.index', $showAllDatesQuery ?? ['all_dates' => 1]),
                'transactionTypeGroups' => \App\Models\Transaction::typeSelectGroups(),
                'hideSearchField' => true,
                'hiddenInputs' => [
                    'sort' => $tableSort->column,
                    'order' => $tableSort->order,
                    'q' => $filters['q'] ?? null,
                    'all_dates' => ! empty($allDates) ? 1 : null,
                    'scope' => $filters['scope'] ?? null,
                    'entity_ids' => $filters['entity_ids'] ?? [],
                ],
            ])
        </div>

        @php
            $gstActivityList = ! empty($filters['gst_activity']);
            $gstCreditList = ($filters['gst_component'] ?? null) === 'credits';
            $gstExpenseList = ($filters['gst_component'] ?? null) === 'expenses';
            $gstDirection = $gstExpenseList ? 'expense' : ($filters['direction'] ?? null);
            $pageSalesExGst = $gstActivityList
                ? $transactions->sum(fn ($t) => (float) ($t->gst_worksheet_figures['sales_ex_gst'] ?? 0))
                : 0.0;
            $pagePurchasesExGst = $gstActivityList
                ? $transactions->sum(fn ($t) => (float) ($t->gst_worksheet_figures['purchases_ex_gst'] ?? 0))
                : 0.0;
            $pageGstCollected = $gstActivityList
                ? $transactions->sum(fn ($t) => (float) ($t->gst_worksheet_figures['collected'] ?? 0))
                : 0.0;
            $pageGstCredits = $gstActivityList
                ? $transactions->sum(fn ($t) => (float) ($t->gst_worksheet_figures['credits'] ?? 0))
                : 0.0;
            $filteredIncomeSum = (float) ($filteredIncomeSum ?? 0);
            $filteredExpenseSum = (float) ($filteredExpenseSum ?? 0);
            $listReturnParams = [
                'return_to' => 'transactions-list',
                'return_query' => $listReturnQuery ?? '',
            ];
            $tableColspan = $gstActivityList ? 10 : 7;
            $listIsFiltered = (bool) ($listIsFiltered ?? $filtersActive);
        @endphp

        <div class="bg-white dark:bg-gray-900 rounded-xl shadow-lg border border-gray-100 dark:border-gray-800 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm" data-global-transactions-table>
                    <thead class="bg-gray-50 dark:bg-gray-800/80 border-b border-gray-200 dark:border-gray-700">
                        <tr>
                            <x-sortable-table-header :label="__('Date')" column="date" :sort="$tableSort->column" :order="$tableSort->order" route="transactions.index" :query="$sortQuery" class="px-3 py-3 text-left text-sm font-medium text-gray-600 dark:text-gray-300 whitespace-nowrap" />
                            <x-sortable-table-header :label="__('Description')" column="description" :sort="$tableSort->column" :order="$tableSort->order" route="transactions.index" :query="$sortQuery" class="min-w-[14rem] px-3 py-3 text-left text-sm font-medium text-gray-600 dark:text-gray-300" />
                            <x-sortable-table-header :label="__('Entity')" column="entity" :sort="$tableSort->column" :order="$tableSort->order" route="transactions.index" :query="$sortQuery" class="min-w-[10rem] px-3 py-3 text-left text-sm font-medium text-gray-600 dark:text-gray-300" />
                            @if($gstActivityList)
                                <th class="min-w-[7.5rem] px-4 py-3 text-right font-medium text-gray-600 dark:text-gray-300 whitespace-nowrap">{{ __('Gross Amount') }}</th>
                            @endif
                            <x-sortable-table-header :label="__('Amount')" column="amount" :sort="$tableSort->column" :order="$tableSort->order" route="transactions.index" :query="$sortQuery" align="right" class="min-w-[7.5rem] px-3 py-3 text-right text-sm font-medium text-gray-600 dark:text-gray-300 whitespace-nowrap" />
                            @if($gstActivityList)
                                <th class="min-w-[7rem] px-4 py-3 text-right font-medium text-gray-600 dark:text-gray-300 whitespace-nowrap">{{ __('Ex GST') }}</th>
                                <th class="min-w-[6.5rem] px-4 py-3 text-right font-medium text-gray-600 dark:text-gray-300 whitespace-nowrap">{{ __('GST') }}</th>
                            @endif
                            <x-sortable-table-header :label="__('Payment')" column="payment" :sort="$tableSort->column" :order="$tableSort->order" route="transactions.index" :query="$sortQuery" class="px-3 py-3 text-left text-sm font-medium text-gray-600 dark:text-gray-300" />
                            <th class="px-3 py-3 text-left font-medium text-gray-600 dark:text-gray-300">{{ __('Matched') }}</th>
                            <th class="px-3 py-3 text-left font-medium text-gray-600 dark:text-gray-300">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                        @forelse ($transactions as $tx)
                            @php
                                $txDirection = $tx->gst_list_direction ?? $tx->direction;
                            @endphp
                            <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/40">
                                <td class="px-3 py-3 whitespace-nowrap text-gray-700 dark:text-gray-300">
                                    {{ $tx->date?->format('d/m/Y') ?? '—' }}
                                </td>
                                <td class="min-w-[14rem] px-3 py-3 text-gray-900 dark:text-gray-100" title="{{ $tx->description }}">
                                    {{ $tx->description ?? '—' }}
                                </td>
                                <td class="px-3 py-3 truncate text-gray-700 dark:text-gray-300" title="{{ $tx->businessEntity->legal_name ?? '' }}">
                                    {{ $tx->businessEntity->legal_name ?? '—' }}
                                </td>
                                @if($gstActivityList)
                                    @php
                                        $figures = $tx->gst_worksheet_figures ?? ['sales_ex_gst' => 0, 'purchases_ex_gst' => 0, 'collected' => 0, 'credits' => 0];
                                        $exGst = match (true) {
                                            $gstCreditList => (float) $figures['purchases_ex_gst'],
                                            $gstDirection === 'income' => (float) $figures['sales_ex_gst'],
                                            $gstDirection === 'expense' => (float) $figures['purchases_ex_gst'],
                                            default => (float) $figures['sales_ex_gst'] - (float) $figures['purchases_ex_gst'],
                                        };
                                        $gstAmount = match (true) {
                                            $gstCreditList => (float) $figures['credits'],
                                            $gstDirection === 'income' => (float) $figures['collected'],
                                            $gstDirection === 'expense' => (float) $figures['credits'],
                                            default => (float) $figures['collected'] - (float) $figures['credits'],
                                        };
                                        $grossAmount = round($exGst + $gstAmount, 2);
                                        if ($gstDirection === 'income' && ! $gstCreditList && $tx->gst_income_line_gross !== null) {
                                            $grossAmount = round((float) $tx->gst_income_line_gross, 2);
                                        }
                                    @endphp
                                    <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap text-gray-800 dark:text-gray-200" data-tx-gst-gross="{{ number_format($grossAmount, 2, '.', '') }}">
                                        {{ number_format($grossAmount, 2) }}
                                    </td>
                                @endif
                                <td class="px-3 py-3 text-right font-medium whitespace-nowrap" data-global-tx-amount>
                                    @if ($txDirection === 'income')
                                        <span class="text-green-700 dark:text-green-400">+${{ number_format((float) $tx->amount, 2) }}</span>
                                    @else
                                        <span class="text-red-700 dark:text-red-400">−${{ number_format((float) $tx->amount, 2) }}</span>
                                    @endif
                                </td>
                                @if($gstActivityList)
                                    <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap text-gray-800 dark:text-gray-200" data-tx-gst-ex-gst>
                                        {{ number_format($exGst, 2) }}
                                    </td>
                                    <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap text-gray-800 dark:text-gray-200" data-tx-gst-amount>
                                        {{ number_format($gstAmount, 2) }}
                                    </td>
                                @endif
                                <td class="px-3 py-3">
                                    @if (($tx->payment_status ?? 'paid') === 'draft')
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-slate-100 text-slate-800 dark:bg-slate-800 dark:text-slate-200">Draft</span>
                                    @elseif (($tx->payment_status ?? 'paid') === 'unpaid')
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200">Unpaid</span>
                                    @else
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200">Paid</span>
                                    @endif
                                </td>
                                <td class="px-3 py-3">
                                    @if ($tx->bankStatementEntries->count() > 0)
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200">
                                            Matched
                                        </span>
                                    @else
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-orange-100 text-orange-800 dark:bg-orange-900 dark:text-orange-200">
                                            Unmatched
                                        </span>
                                    @endif
                                </td>
                                <td class="px-3 py-3">
                                    <div class="inline-flex gap-2">
                                        @if ($tx->businessEntity)
                                            <a href="{{ route('transactions.show', array_merge(['transaction' => $tx], $listReturnParams)) }}"
                                               class="inline-flex items-center px-2 py-1 bg-purple-100 hover:bg-purple-200 text-purple-700 dark:bg-purple-900 dark:hover:bg-purple-800 dark:text-purple-200 rounded-sm text-xs font-medium transition-colors">
                                                View
                                            </a>
                                            <a href="{{ route('business-entities.transactions.edit', array_merge([$tx->businessEntity, $tx], $listReturnParams)) }}"
                                               class="inline-flex items-center px-2 py-1 bg-indigo-100 hover:bg-indigo-200 text-indigo-700 dark:bg-indigo-900 dark:hover:bg-indigo-800 dark:text-indigo-200 rounded-sm text-xs font-medium transition-colors">
                                                Edit
                                            </a>
                                        @else
                                            <span class="text-gray-400">—</span>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $tableColspan }}" class="px-4 py-10 text-center text-gray-500 dark:text-gray-400">
                                    @if ($listIsFiltered)
                                        No transactions match these filters.
                                    @elseif (! empty($reportEntityScope))
                                        No transactions found for {{ $reportEntityScopeLabel }}.
                                    @elseif (! empty($workingEntityName))
                                        No transactions found for {{ $workingEntityName }}.
                                    @else
                                        No transactions found.
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($transactions->total() > 0)
                <div class="px-4 py-3 border-t border-gray-200 dark:border-gray-700 text-xs text-gray-500 dark:text-gray-400 space-y-1" data-global-tx-filtered-totals>
                    <div>
                        Showing {{ $transactions->firstItem() }}–{{ $transactions->lastItem() }}
                        of {{ $transactions->total() }}
                        {{ Str::plural('transaction', $transactions->total()) }}
                        {{ $listIsFiltered ? 'matching filters' : '' }}
                    </div>
                    <div>{{ $listIsFiltered ? 'Filtered total' : 'Total' }} — Income: <span class="font-medium text-green-700 dark:text-green-400">${{ number_format($filteredIncomeSum, 2) }}</span></div>
                    <div>{{ $listIsFiltered ? 'Filtered total' : 'Total' }} — Expense: <span class="font-medium text-red-700 dark:text-red-400">${{ number_format($filteredExpenseSum, 2) }}</span></div>
                    <div>{{ $listIsFiltered ? 'Filtered total' : 'Total' }} — Net: <span class="font-medium text-gray-800 dark:text-gray-200">${{ number_format($filteredIncomeSum - $filteredExpenseSum, 2) }}</span></div>
                    @if($gstActivityList)
                        <div data-tx-gst-page-totals>
                            @if($gstCreditList)
                                This page — GST credits: <span class="font-medium text-gray-800 dark:text-gray-200">${{ number_format($pageGstCredits, 2) }}</span>
                            @elseif($gstDirection === 'expense')
                                This page — Expenses (ex GST): <span class="font-medium text-gray-800 dark:text-gray-200">${{ number_format($pagePurchasesExGst, 2) }}</span>
                                · GST credits: <span class="font-medium text-gray-800 dark:text-gray-200">${{ number_format($pageGstCredits, 2) }}</span>
                            @elseif($gstDirection === 'income')
                                This page — Sales (ex GST): <span class="font-medium text-gray-800 dark:text-gray-200">${{ number_format($pageSalesExGst, 2) }}</span>
                                · GST collected: <span class="font-medium text-gray-800 dark:text-gray-200">${{ number_format($pageGstCollected, 2) }}</span>
                            @else
                                This page — Sales (ex GST): <span class="font-medium text-gray-800 dark:text-gray-200">${{ number_format($pageSalesExGst, 2) }}</span>
                                · Expenses (ex GST): <span class="font-medium text-gray-800 dark:text-gray-200">${{ number_format($pagePurchasesExGst, 2) }}</span>
                                · Net GST: <span class="font-medium text-gray-800 dark:text-gray-200">${{ number_format($pageGstCollected - $pageGstCredits, 2) }}</span>
                            @endif
                        </div>
                    @endif
                </div>
            @endif

            @if ($transactions->hasPages())
                <div class="px-4 py-3 border-t border-gray-200 dark:border-gray-700">
                    {{ $transactions->links() }}
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
