@php
    use App\Support\ReportEntityScopeLabel;
    use App\Support\ReportScopeQuery;

    $entity = $report['business_entity'];
    $isConsolidated = $report['is_consolidated'] ?? false;
    $entityScopeLabel = ReportEntityScopeLabel::forConsolidatedReport($report, $businessEntities);
    $asOfDate = \Carbon\Carbon::parse($report['as_of_date']);
    $fyStart = \Carbon\Carbon::parse($report['financial_year_start']);
    $subtitle = 'As at ' . $asOfDate->format('j M Y');
    $formRoute = route('financial-reports.trial-balance');
    $showZeros = request()->boolean('show_zeros');
    $reportQuery = function (array $merge = []) use ($report, $showZeros) {
        if ($showZeros) {
            $merge['show_zeros'] = 1;
        }

        return ReportScopeQuery::build(
            $report['forms_scope'] ?? 'all',
            $report['forms_entity_ids'] ?? [],
            $merge
        );
    };
    $accountTransactionsUrl = function (?int $accountId, ?string $periodStart = null) use ($reportQuery, $asOfDate) {
        if ($accountId === null) {
            return null;
        }

        return route('financial-reports.account-transactions', $reportQuery([
            'start_date' => $periodStart ?? '1970-01-01',
            'end_date' => $asOfDate->toDateString(),
            'account_ids' => [$accountId],
        ]));
    };
@endphp

<x-report-shell
    title="Trial Balance"
    :subtitle="$subtitle"
    :entity="$entity"
    :entity-scope-label="$entityScopeLabel">

    <x-slot:filters>
        <form method="GET" action="{{ $formRoute }}"
              class="flex flex-wrap items-end gap-3">

            <x-report-entity-scope-picker
                :business-entities="$businessEntities"
                :report="$report"
            />

            <div class="flex flex-col gap-1">
                <label class="text-xs font-medium text-gray-600">Date</label>
                <x-date-input name="as_of_date"
                       value="{{ $asOfDate->toDateString() }}"
                       class="border border-gray-300 rounded-sm text-sm px-2 py-1.5 bg-white focus:ring-blue-500 focus:border-blue-500" />
            </div>

            <label class="inline-flex items-center gap-2 text-sm text-gray-700 pb-1.5">
                <input type="checkbox" name="show_zeros" value="1" @checked($showZeros)
                       class="rounded-sm border-gray-300 text-blue-600 focus:ring-blue-500">
                Show zeros
            </label>

            <div class="flex items-end gap-1.5 flex-wrap">
                @foreach(\App\Support\FinancialYear::asOfShortcuts() as $label => $date)
                    <a href="{{ route('financial-reports.trial-balance', $reportQuery(['as_of_date' => $date])) }}"
                       class="text-xs border border-gray-300 rounded-sm px-2 py-1.5 text-gray-600 hover:bg-white hover:border-blue-400 hover:text-blue-600 transition-colors bg-transparent whitespace-nowrap">
                        {{ $label }}
                    </a>
                @endforeach
            </div>

            <div class="flex items-end gap-2 ml-auto">
                <a href="{{ route('financial-reports.trial-balance', $reportQuery(['as_of_date' => $asOfDate->toDateString(), 'format' => 'csv'])) }}"
                   class="inline-flex items-center border border-gray-300 bg-white text-gray-700 text-sm font-medium rounded-sm px-3 py-1.5 hover:bg-gray-50 focus:outline-hidden focus:ring-2 focus:ring-blue-500">
                    Export CSV
                </a>
                <button type="submit"
                        class="inline-flex items-center bg-blue-600 hover:bg-blue-700 text-white text-sm font-semibold rounded-sm px-4 py-1.5 focus:outline-hidden focus:ring-2 focus:ring-blue-500 focus:ring-offset-1">
                    Update
                </button>
            </div>
        </form>
    </x-slot:filters>

    <div class="px-6 pt-4 text-xs text-gray-600 leading-relaxed border-b border-gray-100">
        Every account’s debit and credit from posted journals. Use this to check the ledger before BAS or year end.
        Income and expenses are for the current financial year from {{ $fyStart->format('j M Y') }}.
        Earlier years are in <strong>Prior years' earnings</strong>.
        <span class="block mt-1.5 text-amber-800 dark:text-amber-200" data-trial-balance-bank-notice>
            Bank/Cash is the raw ledger total. The balance sheet can differ after cross-entity payments.
        </span>
        @if(! ($report['balanced'] ?? true))
            <span class="block mt-1.5 font-semibold text-rose-700" data-trial-balance-out-of-balance>
                Out of balance by {{ number_format(abs(($report['total_debit'] ?? 0) - ($report['total_credit'] ?? 0)), 2) }}.
            </span>
        @endif
    </div>

    <div class="pb-6 overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b border-gray-200 text-left text-xs uppercase tracking-wide text-gray-500">
                    <th class="px-6 py-3 font-semibold">Code</th>
                    <th class="px-6 py-3 font-semibold">Account</th>
                    <th class="px-6 py-3 font-semibold text-right">Debit</th>
                    <th class="px-6 py-3 font-semibold text-right">Credit</th>
                </tr>
            </thead>
            <tbody>
                @forelse($report['rows'] as $row)
                    @php
                        $url = $accountTransactionsUrl($row['account_id'] ?? null, $row['period_start'] ?? null);
                    @endphp
                    <tr class="border-b border-gray-100">
                        <td class="px-6 py-2 text-gray-600">{{ $row['account_code'] }}</td>
                        <td class="px-6 py-2">
                            @if($url)
                                <a href="{{ $url }}" class="text-blue-700 hover:underline">{{ $row['account_name'] }}</a>
                            @else
                                {{ $row['account_name'] }}
                            @endif
                            @if(! ($row['is_active'] ?? true))
                                <span class="ml-2 text-xs text-gray-400">Inactive</span>
                            @endif
                        </td>
                        <td class="px-6 py-2 text-right tabular-nums">{{ ($row['debit'] ?? 0) > 0 ? number_format($row['debit'], 2) : '' }}</td>
                        <td class="px-6 py-2 text-right tabular-nums">{{ ($row['credit'] ?? 0) > 0 ? number_format($row['credit'], 2) : '' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="px-6 py-6 text-gray-500">No posted balances at this date.</td>
                    </tr>
                @endforelse
                <tr class="bg-gray-50 font-semibold">
                    <td class="px-6 py-3"></td>
                    <td class="px-6 py-3">Total</td>
                    <td class="px-6 py-3 text-right tabular-nums">{{ number_format($report['total_debit'], 2) }}</td>
                    <td class="px-6 py-3 text-right tabular-nums">{{ number_format($report['total_credit'], 2) }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</x-report-shell>
