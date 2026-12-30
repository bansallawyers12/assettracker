@php
    use App\Support\AccountTransactionSourceUrl;
    use App\Support\ReportEntityScopeLabel;
    use App\Support\ReportScopeQuery;

    $entity = $report['business_entity'];
    $isConsolidated = $report['is_consolidated'] ?? false;
    $entityScopeLabel = ReportEntityScopeLabel::forConsolidatedReport($report, $businessEntities);
    $startDate = \Carbon\Carbon::parse($report['period']['start_date']);
    $endDate = \Carbon\Carbon::parse($report['period']['end_date']);
    $subtitle = $startDate->format('j M Y') . ' – ' . $endDate->format('j M Y');
    $formRoute = route('financial-reports.account-transactions');
    $reportQuery = function (array $merge = []) use ($report) {
        $accountIds = $report['filters']['account_ids'] ?? [];
        if ($accountIds !== [] && ! array_key_exists('account_ids', $merge)) {
            $merge['account_ids'] = $accountIds;
        }

        return ReportScopeQuery::build(
            $report['forms_scope'] ?? 'all',
            $report['forms_entity_ids'] ?? [],
            $merge
        );
    };
    $detailColumnCount = 5;
    // Date, reference, description, debit, credit, gross, GST, balance, plus the detail columns.
    $tableColumnCount = 8 + $detailColumnCount + ($isConsolidated ? 1 : 0);
@endphp

<x-report-shell
    title="Account Transactions"
    :subtitle="$subtitle"
    :entity="$entity"
    :entity-scope-label="$entityScopeLabel">

    {{-- ── Filter toolbar ────────────────────────────────────────────── --}}
    <x-slot:filters>
        <form method="GET" action="{{ $formRoute }}"
              class="flex flex-wrap items-end gap-3 relative">

            <x-report-entity-scope-picker
                :business-entities="$businessEntities"
                :report="$report"
            />

            {{-- Account dropdown with checkboxes (Xero-style) --}}
            @php
                $selectedIds   = $report['filters']['account_ids'];
                $selectedCount = count($selectedIds);
                $labelText     = $selectedCount === 0
                    ? 'All accounts'
                    : $selectedCount . ' account' . ($selectedCount === 1 ? '' : 's') . ' selected';
            @endphp
            <div class="flex flex-col gap-1"
                 x-data="{
                     open: false,
                     count: {{ $selectedCount }},
                     label() {
                         return this.count === 0
                             ? 'All accounts'
                             : this.count + (this.count === 1 ? ' account' : ' accounts') + ' selected';
                     },
                     sync() {
                         this.count = this.$el.querySelectorAll('input[name=\'account_ids[]\']:checked').length;
                     }
                 }">
                <label class="text-xs font-medium text-gray-600">Accounts</label>

                {{-- Trigger button --}}
                <button type="button"
                        @click="open = !open"
                        class="inline-flex items-center justify-between gap-2 border border-gray-300 rounded-sm bg-white text-sm px-3 py-1.5 min-w-[200px] text-left hover:border-blue-400 focus:outline-hidden focus:ring-2 focus:ring-blue-500">
                    <span class="text-gray-700 truncate" x-text="label()">{{ $labelText }}</span>
                    <x-lucide-chevron-down class="h-4 w-4 text-gray-400 shrink-0 transition-transform" x-bind:class="open ? 'rotate-180' : ''" />
                </button>

                {{-- Dropdown panel --}}
                <div x-show="open"
                     @click.outside="open = false"
                     x-transition:enter="transition ease-out duration-100"
                     x-transition:enter-start="opacity-0 scale-95"
                     x-transition:enter-end="opacity-100 scale-100"
                     x-transition:leave="transition ease-in duration-75"
                     x-transition:leave-start="opacity-100 scale-100"
                     x-transition:leave-end="opacity-0 scale-95"
                     class="absolute z-30 mt-1 bg-white border border-gray-200 rounded-md shadow-lg w-72 max-h-64 overflow-y-auto">

                    {{-- Select all / clear --}}
                    <div class="sticky top-0 bg-white border-b border-gray-100 px-3 py-2 flex items-center justify-between">
                        <span class="text-xs text-gray-500 font-medium">Select accounts</span>
                        <button type="button"
                                @click="$el.closest('[x-data]').querySelectorAll('input[name=\'account_ids[]\']').forEach(cb => cb.checked = false); sync()"
                                class="text-xs text-blue-600 hover:underline">Clear</button>
                    </div>

                    @foreach($allAccounts as $acc)
                        <label class="flex items-center gap-2.5 px-3 py-2 hover:bg-gray-50 cursor-pointer select-none">
                            <input type="checkbox"
                                   name="account_ids[]"
                                   value="{{ $acc->id }}"
                                   @change="sync()"
                                   {{ in_array($acc->id, $selectedIds) ? 'checked' : '' }}
                                   class="h-4 w-4 rounded-sm border-gray-300 text-blue-600 focus:ring-blue-500">
                            <span class="text-sm text-gray-700 leading-tight">
                                <span class="font-medium text-gray-500">{{ $acc->account_code }}</span>
                                {{ $acc->account_name }}
                            </span>
                        </label>
                    @endforeach
                </div>
            </div>

            {{-- Date range --}}
            <div class="flex flex-col gap-1">
                <label class="text-xs font-medium text-gray-600">Date range</label>
                <div class="flex items-center gap-2">
                    <x-date-input  name="start_date"
                           value="{{ $startDate->toDateString() }}"
                           class="border border-gray-300 rounded-sm text-sm px-2 py-1.5 bg-white focus:ring-blue-500 focus:border-blue-500" />
                    <span class="text-gray-400 text-sm">–</span>
                    <x-date-input  name="end_date"
                           value="{{ $endDate->toDateString() }}"
                           class="border border-gray-300 rounded-sm text-sm px-2 py-1.5 bg-white focus:ring-blue-500 focus:border-blue-500" />
                </div>
            </div>

            {{-- Quick period shortcuts --}}
            <div class="flex items-end gap-1.5 flex-wrap">
                @php
                    $today = \Carbon\Carbon::now();
                    $shortcuts = array_merge(
                        \App\Support\FinancialYear::monthShortcuts($today),
                        \App\Support\FinancialYear::periodShortcuts($today)
                    );
                @endphp
                @foreach($shortcuts as $label => [$s, $e])
                    <a href="{{ route('financial-reports.account-transactions', $reportQuery(['start_date' => $s, 'end_date' => $e])) }}"
                       class="text-xs border border-gray-300 rounded-sm px-2 py-1.5 text-gray-600 hover:bg-white hover:border-blue-400 hover:text-blue-600 transition-colors bg-transparent whitespace-nowrap">
                        {{ $label }}
                    </a>
                @endforeach
            </div>

            {{-- Actions --}}
            <div class="flex items-end gap-2 ml-auto">
                {{-- More dropdown --}}
                <div class="relative" x-data="{ open: false }">
                    <button type="button"
                            @click="open = !open"
                            class="inline-flex items-center gap-1.5 border border-gray-300 bg-white text-gray-700 text-sm font-medium rounded-sm px-3 py-1.5 hover:bg-gray-50 focus:outline-hidden focus:ring-2 focus:ring-blue-500">
                        <x-lucide-ellipsis-vertical class="h-4 w-4 text-gray-500" />
                        More
                    </button>
                    <div x-show="open" @click.outside="open = false" x-cloak
                         class="absolute right-0 mt-1 w-44 rounded-md shadow-lg bg-white border border-gray-200 z-20 text-sm">
                        <a href="javascript:window.print()"
                           class="block px-4 py-2 text-gray-700 hover:bg-gray-50">Print / PDF</a>
                        <a href="{{ route('financial-reports.account-transactions', $reportQuery(['start_date' => $startDate->toDateString(), 'end_date' => $endDate->toDateString(), 'format' => 'csv'])) }}"
                           class="block px-4 py-2 text-gray-700 hover:bg-gray-50">Export CSV</a>
                    </div>
                </div>

                {{-- Update --}}
                <button type="submit"
                        class="inline-flex items-center bg-blue-600 hover:bg-blue-700 text-white text-sm font-semibold rounded-sm px-4 py-1.5 focus:outline-hidden focus:ring-2 focus:ring-blue-500 focus:ring-offset-1">
                    Update
                </button>
            </div>
        </form>
    </x-slot:filters>

    @include('financial-reports.partials.consolidated-drill-down-banner', [
        'report' => $report,
        'entitySummaryUrl' => null,
        'reportType' => 'Account Transactions',
    ])

    {{-- ── Report body ─────────────────────────────────────────────── --}}
    @if(count($report['accounts']) === 0)
        <div class="px-6 py-16 text-center">
            <x-lucide-file-text class="mx-auto h-10 w-10 text-gray-300" />
            <p class="mt-3 text-sm font-medium text-gray-500">No transactions found for this period.</p>
            <p class="mt-1 text-xs text-gray-400">Adjust the date range or account filter and click Update.</p>
        </div>
    @else
        <div class="overflow-x-auto">
            @foreach($report['accounts'] as $accountGroup)
                @php
                    $acct = $accountGroup['account'];
                    $hasLines = count($accountGroup['lines']) > 0;
                @endphp

                {{-- Account header --}}
                <div class="px-6 py-2.5 bg-gray-50 border-t border-gray-200 flex flex-col gap-1 sm:flex-row sm:items-center sm:gap-3">
                    <div class="flex items-center gap-3">
                        <span class="text-xs font-semibold text-gray-500 uppercase tracking-wide">
                            {{ $acct->account_code }}
                        </span>
                        <span class="text-sm font-semibold text-gray-800">{{ $acct->account_name }}</span>
                    </div>
                    @if(! empty($accountGroup['is_director_entity_loan']))
                        <p class="text-[11px] text-amber-800 dark:text-amber-200 leading-snug sm:ml-auto sm:max-w-xl" data-director-loan-rebuild-notice>
                            Reconstructed activity for cross-entity and director-funds story lines.
                            Closing here can differ from the Balance Sheet, which uses posted 2500 GL — trust the BS figure.
                            Bank-received income is never synthesised here as a 2500 receivable (even with another entity as paid by).
                        </p>
                    @endif                </div>

                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-100 text-xs font-medium text-gray-500 uppercase tracking-wide">
                            <th class="px-6 py-2 text-left w-28">Payment date</th>
                            @if($isConsolidated)
                                <th class="px-4 py-2 text-left min-w-28">Entity</th>
                            @endif
                            <th class="px-4 py-2 text-left w-32">Reference</th>
                            <th class="px-4 py-2 text-left min-w-40">Description</th>
                            <th class="px-4 py-2 text-left min-w-28">Paid by</th>
                            <th class="px-4 py-2 text-left min-w-28">Received by</th>
                            <th class="px-4 py-2 text-left min-w-32">Bank account</th>
                            <th class="px-4 py-2 text-left min-w-28">Type</th>
                            <th class="px-4 py-2 text-left min-w-24">Asset</th>
                            <th class="px-4 py-2 text-right w-28">Debit</th>
                            <th class="px-4 py-2 text-right w-28">Credit</th>
                            <th class="px-4 py-2 text-right w-28">Gross</th>
                            <th class="px-4 py-2 text-right w-28">GST</th>
                            <th class="px-4 py-2 text-right w-32">Balance</th>
                        </tr>
                    </thead>
                    <tbody>
                        {{-- Opening balance row (date = start of report period) --}}
                        <tr class="border-b border-gray-50 text-gray-500 italic text-xs">
                            <td class="px-6 py-2 text-left whitespace-nowrap">{{ $startDate->format('j M Y') }}</td>
                            @if($isConsolidated)
                                <td class="px-4 py-2 text-gray-400">—</td>
                            @endif
                            <td class="px-4 py-2 text-gray-400">—</td>
                            <td class="px-4 py-2 text-gray-400">—</td>
                            @for ($i = 0; $i < $detailColumnCount; $i++)
                                <td class="px-4 py-2 text-gray-400">—</td>
                            @endfor
                            <td class="px-4 py-2 text-right text-gray-300">—</td>
                            <td class="px-4 py-2 text-right text-gray-300">—</td>
                            <td class="px-4 py-2 text-right text-gray-300">—</td>
                            <td class="px-4 py-2 text-right text-gray-300">—</td>
                            <td class="px-4 py-2 text-right font-medium text-gray-700 not-italic">
                                {{ number_format($accountGroup['opening_balance'], 2) }}
                            </td>
                        </tr>

                        @if($hasLines)
                            @foreach($accountGroup['lines'] as $line)
                                @php
                                    $sourceUrl = AccountTransactionSourceUrl::forLine($line, $report);
                                    $referenceLabel = $line['reference'] ?? '–';
                                    $descriptionLabel = $line['description'] ?? '–';
                                @endphp
                                <tr class="border-b border-gray-50 hover:bg-gray-50 transition-colors">
                                    <td class="px-6 py-2 text-gray-600 whitespace-nowrap">
                                        {{ \Carbon\Carbon::parse($line['date'])->format('j M Y') }}
                                    </td>
                                    @if($isConsolidated)
                                        <td class="px-4 py-2 text-gray-600 text-xs truncate max-w-40" title="{{ $line['booking_entity_name'] ?? $line['entity_name'] ?? '' }}">
                                            {{ $line['booking_entity_name'] ?? $line['entity_name'] ?? '–' }}
                                        </td>
                                    @endif
                                    <td class="px-4 py-2 text-gray-600">
                                        @if($sourceUrl)
                                            <a href="{{ $sourceUrl }}"
                                               class="text-gray-600 hover:underline print:text-inherit print:no-underline"
                                               data-account-transaction-source-link>{{ $referenceLabel }}</a>
                                        @else
                                            {{ $referenceLabel }}
                                        @endif
                                    </td>
                                    <td class="px-4 py-2 text-gray-700">
                                        @if($sourceUrl)
                                            <a href="{{ $sourceUrl }}"
                                               class="text-gray-700 hover:underline print:text-inherit print:no-underline"
                                               data-account-transaction-source-link>{{ $descriptionLabel }}</a>
                                        @else
                                            {{ $descriptionLabel }}
                                        @endif
                                    </td>
                                    @include('financial-reports.partials.account-transaction-line-details', ['line' => $line])
                                    <td class="px-4 py-2 text-right text-gray-700">
                                        @if($line['debit'] !== null)
                                            {{ number_format($line['debit'], 2) }}
                                        @else
                                            <span class="text-gray-300">–</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-2 text-right text-gray-700">
                                        @if($line['credit'] !== null)
                                            {{ number_format($line['credit'], 2) }}
                                        @else
                                            <span class="text-gray-300">–</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-2 text-right text-gray-700">
                                        @if(($line['gross'] ?? null) !== null)
                                            {{ number_format($line['gross'], 2) }}
                                        @else
                                            <span class="text-gray-300">–</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-2 text-right text-gray-700">
                                        @if(($line['gst'] ?? null) !== null)
                                            {{ number_format($line['gst'], 2) }}
                                        @else
                                            <span class="text-gray-300">–</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-2 text-right font-medium
                                        {{ $line['running_balance'] < 0 ? 'text-red-600' : 'text-gray-800' }}">
                                        {{ number_format($line['running_balance'], 2) }}
                                    </td>
                                </tr>
                            @endforeach
                        @else
                            <tr class="border-b border-gray-50">
                                <td colspan="{{ $tableColumnCount - 1 }}" class="px-6 py-2 text-xs text-gray-400 italic">No transactions in this period</td>
                                <td class="px-4 py-2 text-right text-gray-400">—</td>
                            </tr>
                        @endif

                        {{-- Closing balance row --}}
                        <tr class="border-t border-gray-200 bg-gray-50 font-semibold">
                            <td class="px-6 py-2.5 text-gray-600 text-xs uppercase tracking-wide" colspan="{{ $tableColumnCount - 1 }}">
                                Closing Balance
                            </td>
                            <td class="px-4 py-2.5 text-right text-sm
                                {{ $accountGroup['closing_balance'] < 0 ? 'text-red-700' : 'text-gray-900' }}">
                                {{ number_format($accountGroup['closing_balance'], 2) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            @endforeach
        </div>
    @endif

</x-report-shell>
