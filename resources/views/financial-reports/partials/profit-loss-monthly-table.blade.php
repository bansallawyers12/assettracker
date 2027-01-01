@php
    $monthColumns = $report['month_columns'] ?? [];
    $colCount = count($monthColumns) + 2;
    $monthAmountUrl = function (int $accountId, string $periodStart, string $periodEnd) use ($accountTransactionsUrl) {
        return $accountTransactionsUrl($accountId, $periodStart, $periodEnd);
    };
    $formatIncome = fn (float $balance): string => number_format(abs($balance), 2);
    $formatExpense = fn (float $balance): string => number_format($balance, 2);
    $netProfit = (float) ($report['net_profit'] ?? 0);
    $isProfit = $netProfit >= 0;
@endphp

<table class="w-full text-sm" style="min-width: {{ max(42, 12 + (count($monthColumns) * 7)) }}rem">
    <thead>
        <tr class="border-b border-gray-200 bg-gray-50 text-[11px] font-semibold uppercase tracking-wide text-gray-500">
            <th class="px-6 py-2 text-left font-semibold normal-case tracking-normal text-gray-600">Account</th>
            @foreach($monthColumns as $column)
                <th class="px-3 py-2 text-right tabular-nums font-semibold normal-case tracking-normal whitespace-nowrap">{{ $column['label'] }}</th>
            @endforeach
            <th class="px-6 py-2 text-right tabular-nums font-semibold normal-case tracking-normal">Total</th>
        </tr>
    </thead>
    <tbody>
        <tr class="border-t border-gray-100">
            <td colspan="{{ $colCount }}" class="px-6 pt-5 pb-2 text-xs font-bold uppercase tracking-widest text-gray-400">
                Income
            </td>
        </tr>

        @foreach($report['income']['by_category'] as $catGroup)
            <tr class="border-t border-gray-100">
                <td colspan="{{ $colCount }}" class="px-6 py-1.5 text-xs font-semibold text-gray-500 bg-gray-50">
                    {{ $catGroup['label'] }}
                </td>
            </tr>
            @foreach($catGroup['accounts'] as $row)
                @php $accountId = (int) $row['account']->id; @endphp
                <tr class="hover:bg-gray-50 transition-colors">
                    <td class="px-8 py-1.5 text-gray-700">
                        <a href="{{ $accountTransactionsUrl($accountId) }}"
                           class="text-blue-600 hover:underline"
                           title="View account transactions (current period)">
                            {{ $row['account']->account_code }}
                            &nbsp;{{ $row['account']->account_name }}
                        </a>
                    </td>
                    @foreach($monthColumns as $column)
                        @php
                            $monthBalance = (float) ($row['month_balances'][$column['key']] ?? 0);
                            $monthUrl = $monthAmountUrl($accountId, $column['start_date'], $column['end_date']);
                        @endphp
                        <td class="px-3 py-1.5 text-right text-gray-800 tabular-nums">
                            <a href="{{ $monthUrl }}"
                               class="hover:underline"
                               data-report-account-amount-link
                               title="View account transactions ({{ $column['label'] }})">
                                {{ $formatIncome($monthBalance) }}
                            </a>
                        </td>
                    @endforeach
                    <td class="px-6 py-1.5 text-right text-gray-800 tabular-nums font-medium">
                        <a href="{{ $accountTransactionsUrl($accountId) }}"
                           class="hover:underline"
                           data-report-account-amount-link
                           title="View account transactions (current period)">
                            {{ $formatIncome((float) $row['balance']) }}
                        </a>
                    </td>
                </tr>
            @endforeach
            <tr class="border-t border-gray-100">
                <td class="px-8 py-1.5 text-xs font-semibold text-gray-500 italic">
                    Total {{ $catGroup['label'] }}
                </td>
                @foreach($monthColumns as $column)
                    <td class="px-3 py-1.5 text-right font-semibold text-gray-700 tabular-nums border-t border-gray-200">
                        {{ $formatIncome((float) ($catGroup['month_subtotals'][$column['key']] ?? 0)) }}
                    </td>
                @endforeach
                <td class="px-6 py-1.5 text-right font-semibold text-gray-700 tabular-nums border-t border-gray-200">
                    {{ $formatIncome((float) $catGroup['subtotal']) }}
                </td>
            </tr>
        @endforeach

        @if(empty($report['income']['by_category']))
            <tr>
                <td colspan="{{ $colCount }}" class="px-8 py-2 text-xs text-gray-400 italic">No income accounts found</td>
            </tr>
        @endif

        <tr class="border-t-2 border-gray-200">
            <td class="px-6 py-2.5 text-sm font-bold text-gray-800">Total Income</td>
            @foreach($monthColumns as $column)
                <td class="px-3 py-2.5 text-right text-sm font-bold text-gray-900 tabular-nums">
                    {{ $formatIncome((float) ($report['income']['month_totals'][$column['key']] ?? 0)) }}
                </td>
            @endforeach
            <td class="px-6 py-2.5 text-right text-sm font-bold text-gray-900 tabular-nums">
                {{ $formatIncome((float) $report['income']['total']) }}
            </td>
        </tr>

        <tr><td colspan="{{ $colCount }}" class="py-3"></td></tr>

        <tr class="border-t border-gray-100">
            <td colspan="{{ $colCount }}" class="px-6 pt-2 pb-2 text-xs font-bold uppercase tracking-widest text-gray-400">
                Less: Expenses
            </td>
        </tr>

        @foreach($report['expenses']['by_category'] as $catGroup)
            <tr class="border-t border-gray-100">
                <td colspan="{{ $colCount }}" class="px-6 py-1.5 text-xs font-semibold text-gray-500 bg-gray-50">
                    {{ $catGroup['label'] }}
                </td>
            </tr>
            @foreach($catGroup['accounts'] as $row)
                @php $accountId = (int) $row['account']->id; @endphp
                <tr class="hover:bg-gray-50 transition-colors">
                    <td class="px-8 py-1.5 text-gray-700">
                        <a href="{{ $accountTransactionsUrl($accountId) }}"
                           class="text-blue-600 hover:underline"
                           title="View account transactions (current period)">
                            {{ $row['account']->account_code }}
                            &nbsp;{{ $row['account']->account_name }}
                        </a>
                    </td>
                    @foreach($monthColumns as $column)
                        @php
                            $monthBalance = (float) ($row['month_balances'][$column['key']] ?? 0);
                            $monthUrl = $monthAmountUrl($accountId, $column['start_date'], $column['end_date']);
                        @endphp
                        <td class="px-3 py-1.5 text-right text-gray-800 tabular-nums">
                            <a href="{{ $monthUrl }}"
                               class="hover:underline"
                               data-report-account-amount-link
                               title="View account transactions ({{ $column['label'] }})">
                                {{ $formatExpense($monthBalance) }}
                            </a>
                        </td>
                    @endforeach
                    <td class="px-6 py-1.5 text-right text-gray-800 tabular-nums font-medium">
                        <a href="{{ $accountTransactionsUrl($accountId) }}"
                           class="hover:underline"
                           data-report-account-amount-link
                           title="View account transactions (current period)">
                            {{ $formatExpense((float) $row['balance']) }}
                        </a>
                    </td>
                </tr>
            @endforeach
            <tr class="border-t border-gray-100">
                <td class="px-8 py-1.5 text-xs font-semibold text-gray-500 italic">
                    Total {{ $catGroup['label'] }}
                </td>
                @foreach($monthColumns as $column)
                    <td class="px-3 py-1.5 text-right font-semibold text-gray-700 tabular-nums border-t border-gray-200">
                        {{ $formatExpense((float) ($catGroup['month_subtotals'][$column['key']] ?? 0)) }}
                    </td>
                @endforeach
                <td class="px-6 py-1.5 text-right font-semibold text-gray-700 tabular-nums border-t border-gray-200">
                    {{ $formatExpense((float) $catGroup['subtotal']) }}
                </td>
            </tr>
        @endforeach

        @if(empty($report['expenses']['by_category']))
            <tr>
                <td colspan="{{ $colCount }}" class="px-8 py-2 text-xs text-gray-400 italic">No expense accounts found</td>
            </tr>
        @endif

        <tr class="border-t-2 border-gray-200">
            <td class="px-6 py-2.5 text-sm font-bold text-gray-800">Total Expenses</td>
            @foreach($monthColumns as $column)
                <td class="px-3 py-2.5 text-right text-sm font-bold text-gray-900 tabular-nums">
                    {{ $formatExpense((float) ($report['expenses']['month_totals'][$column['key']] ?? 0)) }}
                </td>
            @endforeach
            <td class="px-6 py-2.5 text-right text-sm font-bold text-gray-900 tabular-nums">
                {{ $formatExpense((float) $report['expenses']['total']) }}
            </td>
        </tr>

        <tr><td colspan="{{ $colCount }}" class="py-3"></td></tr>

        <tr class="{{ $isProfit ? 'bg-green-50 border-t-2 border-green-200' : 'bg-red-50 border-t-2 border-red-200' }}">
            <td class="px-6 py-4 text-sm font-bold {{ $isProfit ? 'text-green-800' : 'text-red-800' }}">
                {{ $isProfit ? 'Net Profit' : 'Net Loss' }}
            </td>
            @foreach($monthColumns as $column)
                @php
                    $monthNet = (float) ($report['month_net_profits'][$column['key']] ?? 0);
                    $monthIsProfit = $monthNet >= 0;
                @endphp
                <td class="px-3 py-4 text-right text-sm font-bold {{ $monthIsProfit ? 'text-green-800' : 'text-red-800' }} tabular-nums">
                    {{ $monthIsProfit ? '' : '(' }}{{ number_format(abs($monthNet), 2) }}{{ $monthIsProfit ? '' : ')' }}
                </td>
            @endforeach
            <td class="px-6 py-4 text-right text-sm font-bold {{ $isProfit ? 'text-green-800' : 'text-red-800' }} tabular-nums">
                {{ $isProfit ? '' : '(' }}{{ number_format(abs($netProfit), 2) }}{{ $isProfit ? '' : ')' }}
            </td>
        </tr>
    </tbody>
</table>
