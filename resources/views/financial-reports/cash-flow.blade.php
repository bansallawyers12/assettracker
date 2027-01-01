@php
    use App\Support\ReportEntityScopeLabel;
    use App\Support\ReportScopeQuery;

    $entity = $report['business_entity'];
    $entityScopeLabel = ReportEntityScopeLabel::forConsolidatedReport($report, $businessEntities);
    $startDate = \Carbon\Carbon::parse($report['period']['start_date']);
    $endDate = \Carbon\Carbon::parse($report['period']['end_date']);
    $subtitle = $startDate->format('j M Y') . ' – ' . $endDate->format('j M Y');
    $formRoute = route('financial-reports.cash-flow');
    $reportQuery = function (array $merge = []) use ($report) {
        return ReportScopeQuery::build(
            $report['forms_scope'] ?? 'all',
            $report['forms_entity_ids'] ?? [],
            $merge
        );
    };
    $accountTransactionsUrl = function (int $accountId) use ($reportQuery, $startDate, $endDate) {
        return route('financial-reports.account-transactions', $reportQuery([
            'start_date' => $startDate->toDateString(),
            'end_date' => $endDate->toDateString(),
            'account_ids' => [$accountId],
        ]));
    };
    $today = \Carbon\Carbon::now();
    $shortcuts = array_merge(
        ['This month' => \App\Support\FinancialYear::monthShortcuts($today)['This month']],
        \App\Support\FinancialYear::periodShortcuts($today)
    );
@endphp

<x-report-shell
    title="Cash Flow"
    :subtitle="$subtitle"
    :entity="$entity"
    :entity-scope-label="$entityScopeLabel">

    <x-slot:filters>
        <form method="GET" action="{{ $formRoute }}" class="flex flex-wrap items-end gap-3">
            <x-report-entity-scope-picker
                :business-entities="$businessEntities"
                :report="$report"
            />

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

            <div class="flex items-end gap-1.5 flex-wrap">
                @foreach($shortcuts as $label => [$s, $e])
                    <a href="{{ route('financial-reports.cash-flow', $reportQuery(['start_date' => $s, 'end_date' => $e])) }}"
                       class="text-xs border border-gray-300 rounded-sm px-2 py-1.5 text-gray-600 hover:bg-white hover:border-blue-400 hover:text-blue-600 transition-colors bg-transparent whitespace-nowrap">
                        {{ $label }}
                    </a>
                @endforeach
            </div>

            <div class="flex items-end gap-2 ml-auto">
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
        'reportType' => 'Cash Flow',
    ])

    <div class="px-6 pt-4 text-xs text-gray-600 leading-relaxed border-b border-gray-100 space-y-1.5">
        <p>
            This statement is <strong>derived from posted journal movements by account category</strong>
            (operating income/expense, fixed assets, current and long-term liabilities) — not a bank statement cash roll-forward.
            Invoice income, including <strong>Rental Income</strong> and <strong>Reimbursement of Expenses</strong>, is counted only when it is actually received, including invoice payments. Unpaid invoices stay off those lines.
            GST Clearing, PAYG Payable, and Income Tax Payable appear under operating activities.
        </p>
        <p class="text-amber-800 dark:text-amber-200" data-cash-flow-capitalisation-notice>
            <strong>Loan interest and fees</strong> on a loan-purpose account capitalise (Dr expense / Cr Long Term Loans 4000) with
            <em>no</em> Bank/Cash 1100 movement. They can appear under both operating and financing sections even though no cash left the bank.
            Record cash repayments as an offset/general <strong>internal transfer</strong> to the loan; loan-ledger <code class="text-[11px]">loan_repayments</code> alone do not move 1100.
        </p>
        <p class="text-amber-800 dark:text-amber-200" data-cash-flow-offset-notice>
            <strong>Offset ↔ loan</strong> transfers post 1100↔4000 on the cash/offset side. Cash↔cash transfers between accounts that share GL 1100 are a wash and do not appear here.
        </p>
    </div>

    <div class="pb-6 px-6 space-y-10 text-sm">
        <section>
            <h2 class="text-xs font-bold uppercase tracking-widest text-gray-400 mb-3">Operating activities</h2>
            <table class="w-full">
                <tbody>
                    @foreach($report['operating_activities']['income']['accounts'] as $row)
                        @if(abs($row['balance']) > 0.00001)
                            <tr class="border-t border-gray-100">
                                <td class="py-1.5 text-gray-700">
                                    <a href="{{ $accountTransactionsUrl((int) $row['account']->id) }}"
                                       class="text-blue-600 hover:underline"
                                       title="View account transactions">
                                        {{ $row['account']->account_code }} {{ $row['account']->account_name }}
                                    </a>
                                </td>
                                <td class="py-1.5 text-right tabular-nums w-36">
                                    <a href="{{ $accountTransactionsUrl((int) $row['account']->id) }}"
                                       class="hover:underline"
                                       data-report-account-amount-link
                                       title="View account transactions">
                                        {{ number_format($row['balance'], 2) }}
                                    </a>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                    @foreach($report['operating_activities']['expenses']['accounts'] as $row)
                        @if(abs($row['balance']) > 0.00001)
                            <tr class="border-t border-gray-100">
                                <td class="py-1.5 text-gray-700">
                                    <a href="{{ $accountTransactionsUrl((int) $row['account']->id) }}"
                                       class="text-blue-600 hover:underline"
                                       title="View account transactions">
                                        {{ $row['account']->account_code }} {{ $row['account']->account_name }}
                                    </a>
                                </td>
                                <td class="py-1.5 text-right tabular-nums w-36">
                                    <a href="{{ $accountTransactionsUrl((int) $row['account']->id) }}"
                                       class="hover:underline"
                                       data-report-account-amount-link
                                       title="View account transactions">
                                        {{ number_format($row['balance'], 2) }}
                                    </a>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                    <tr class="border-t-2 border-gray-200 font-semibold">
                        <td class="py-2 text-gray-900">Net operating cash flow</td>
                        <td class="py-2 text-right tabular-nums">{{ number_format($report['operating_activities']['net_cash_flow'], 2) }}</td>
                    </tr>
                </tbody>
            </table>
        </section>

        <section>
            <h2 class="text-xs font-bold uppercase tracking-widest text-gray-400 mb-3">Investing activities</h2>
            <table class="w-full">
                <tbody>
                    @foreach($report['investing_activities']['fixed_assets']['accounts'] as $row)
                        @if(abs($row['balance']) > 0.00001)
                            <tr class="border-t border-gray-100">
                                <td class="py-1.5 text-gray-700">
                                    <a href="{{ $accountTransactionsUrl((int) $row['account']->id) }}"
                                       class="text-blue-600 hover:underline"
                                       title="View account transactions">
                                        {{ $row['account']->account_code }} {{ $row['account']->account_name }}
                                    </a>
                                </td>
                                <td class="py-1.5 text-right tabular-nums w-36">
                                    <a href="{{ $accountTransactionsUrl((int) $row['account']->id) }}"
                                       class="hover:underline"
                                       data-report-account-amount-link
                                       title="View account transactions">
                                        {{ number_format($row['balance'], 2) }}
                                    </a>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                    <tr class="border-t-2 border-gray-200 font-semibold">
                        <td class="py-2 text-gray-900">Net investing cash flow</td>
                        <td class="py-2 text-right tabular-nums">{{ number_format($report['investing_activities']['net_cash_flow'], 2) }}</td>
                    </tr>
                </tbody>
            </table>
        </section>

        <section>
            <h2 class="text-xs font-bold uppercase tracking-widest text-gray-400 mb-3">Financing activities</h2>
            <table class="w-full">
                <tbody>
                    @foreach($report['financing_activities']['liabilities']['accounts'] as $row)
                        @if(abs($row['balance']) > 0.00001)
                            <tr class="border-t border-gray-100">
                                <td class="py-1.5 text-gray-700">
                                    <a href="{{ $accountTransactionsUrl((int) $row['account']->id) }}"
                                       class="text-blue-600 hover:underline"
                                       title="View account transactions">
                                        {{ $row['account']->account_code }} {{ $row['account']->account_name }}
                                    </a>
                                </td>
                                <td class="py-1.5 text-right tabular-nums w-36">
                                    <a href="{{ $accountTransactionsUrl((int) $row['account']->id) }}"
                                       class="hover:underline"
                                       data-report-account-amount-link
                                       title="View account transactions">
                                        {{ number_format($row['balance'], 2) }}
                                    </a>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                    @foreach($report['financing_activities']['long_term_liabilities']['accounts'] as $row)
                        @if(abs($row['balance']) > 0.00001)
                            <tr class="border-t border-gray-100">
                                <td class="py-1.5 text-gray-700">
                                    <a href="{{ $accountTransactionsUrl((int) $row['account']->id) }}"
                                       class="text-blue-600 hover:underline"
                                       title="View account transactions">
                                        {{ $row['account']->account_code }} {{ $row['account']->account_name }}
                                    </a>
                                </td>
                                <td class="py-1.5 text-right tabular-nums w-36">
                                    <a href="{{ $accountTransactionsUrl((int) $row['account']->id) }}"
                                       class="hover:underline"
                                       data-report-account-amount-link
                                       title="View account transactions">
                                        {{ number_format($row['balance'], 2) }}
                                    </a>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                    <tr class="border-t-2 border-gray-200 font-semibold">
                        <td class="py-2 text-gray-900">Net financing cash flow</td>
                        <td class="py-2 text-right tabular-nums">{{ number_format($report['financing_activities']['net_cash_flow'], 2) }}</td>
                    </tr>
                </tbody>
            </table>
        </section>
    </div>
</x-report-shell>
