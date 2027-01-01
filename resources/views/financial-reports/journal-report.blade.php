@php
    use App\Support\PostedJournalReport;
    use App\Support\ReportEntityScopeLabel;
    use App\Support\ReportScopeQuery;

    $entity = $report['business_entity'];
    $isConsolidated = $report['is_consolidated'] ?? false;
    $entityScopeLabel = ReportEntityScopeLabel::forConsolidatedReport($report, $businessEntities);
    $startDate = \Carbon\Carbon::parse($report['period']['start_date']);
    $endDate = \Carbon\Carbon::parse($report['period']['end_date']);
    $subtitle = $startDate->format('j M Y').' – '.$endDate->format('j M Y');
    $formRoute = route('financial-reports.journal-report');
    $sourceFilter = $report['source_filter'] ?? PostedJournalReport::SOURCE_ALL;
    $postedJournalReport = app(PostedJournalReport::class);
    $reportQuery = function (array $merge = []) use ($report, $startDate, $endDate, $sourceFilter) {
        return ReportScopeQuery::build(
            $report['forms_scope'] ?? 'all',
            $report['forms_entity_ids'] ?? [],
            array_merge([
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'source' => $sourceFilter,
            ], $merge)
        );
    };
    $manualJournalsUrl = ($entity && ! $isConsolidated)
        ? route('business-entities.financial-reports.journal-entries.index', $entity)
        : route('financial-reports.journal-entries.index', $reportQuery());
@endphp

<x-report-shell
    title="Journal report"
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
                    <x-date-input name="start_date" value="{{ $startDate->toDateString() }}"
                                  class="border border-gray-300 rounded-sm text-sm px-2 py-1.5 bg-white" />
                    <span class="text-gray-400 text-sm">–</span>
                    <x-date-input name="end_date" value="{{ $endDate->toDateString() }}"
                                  class="border border-gray-300 rounded-sm text-sm px-2 py-1.5 bg-white" />
                </div>
            </div>

            <div class="flex flex-col gap-1">
                <label for="source" class="text-xs font-medium text-gray-600">Source</label>
                <select name="source" id="source"
                        class="border border-gray-300 rounded-sm text-sm px-2 py-1.5 bg-white min-w-[11rem]">
                    @foreach(PostedJournalReport::sourceFilterOptions() as $value => $label)
                        <option value="{{ $value }}" @selected($sourceFilter === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div class="flex items-end gap-1.5 flex-wrap">
                @php
                    $today = \Carbon\Carbon::now();
                    $shortcuts = array_merge(
                        \App\Support\FinancialYear::monthShortcuts($today),
                        \App\Support\FinancialYear::periodShortcuts($today)
                    );
                @endphp
                @foreach($shortcuts as $label => [$s, $e])
                    <a href="{{ route('financial-reports.journal-report', $reportQuery(['start_date' => $s, 'end_date' => $e])) }}"
                       class="text-xs border border-gray-300 rounded-sm px-2 py-1.5 text-gray-600 hover:bg-white hover:border-blue-400 hover:text-blue-600 transition-colors bg-transparent whitespace-nowrap">
                        {{ $label }}
                    </a>
                @endforeach
            </div>

            <div class="flex items-end gap-2 ml-auto">
                <a href="{{ route('financial-reports.journal-report', $reportQuery(['format' => 'csv'])) }}"
                   class="inline-flex items-center border border-gray-300 bg-white text-gray-700 text-sm font-medium rounded-sm px-3 py-1.5 hover:bg-gray-50">
                    Export CSV
                </a>
                <button type="submit"
                        class="inline-flex items-center bg-blue-600 hover:bg-blue-700 text-white text-sm font-semibold rounded-sm px-4 py-1.5">
                    Update
                </button>
            </div>
        </form>
    </x-slot:filters>

    <div class="px-6 pt-4 text-xs text-gray-600 leading-relaxed border-b border-gray-100">
        Every <strong>posted journal</strong> in date order: invoices, transactions, depreciation, asset disposals, and manual journals.
        Open a row to see the debit and credit lines.
        To create or correct a manual journal, use
        <a href="{{ $manualJournalsUrl }}" class="text-blue-600 hover:underline">Journal entries</a>.
    </div>

    <div class="px-6 pt-4 pb-2 text-sm text-gray-600">
        <strong>{{ $report['entry_count'] }}</strong>
        {{ \Illuminate\Support\Str::plural('journal', $report['entry_count']) }}
        for the selected period.
    </div>

    <div class="px-6 py-4 overflow-x-auto">
        @if($report['entries']->isEmpty())
            <p class="text-sm text-gray-500 py-6 text-center">
                No posted journals in this period.
            </p>
        @else
            <table class="min-w-full text-sm">
                <thead>
                    <tr class="text-left text-xs uppercase text-gray-500 border-b border-gray-200">
                        <th class="pb-2 pr-3">Date</th>
                        <th class="pb-2 pr-3">Reference</th>
                        <th class="pb-2 pr-3">Description</th>
                        @if($isConsolidated)
                            <th class="pb-2 pr-3">Entity</th>
                        @endif
                        <th class="pb-2 pr-3">Source</th>
                        <th class="pb-2 pr-3 text-right">Total</th>
                        <th class="pb-2 pr-3 text-right">Lines</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($report['entries'] as $entry)
                        @php
                            $sourceUrl = $postedJournalReport->sourceUrl($entry, $report);
                            $sourceLabel = $postedJournalReport->sourceLabel($entry);
                        @endphp
                        <tr class="hover:bg-gray-50 align-top">
                            <td class="py-2 pr-3 whitespace-nowrap text-gray-700">
                                {{ $entry->entry_date->format('d/m/Y') }}
                            </td>
                            <td class="py-2 pr-3 font-mono text-xs text-gray-600">
                                {{ $entry->reference_number }}
                            </td>
                            <td class="py-2 pr-3 text-gray-800">
                                <details>
                                    <summary class="cursor-pointer text-gray-800 hover:text-blue-700">
                                        {{ $entry->description }}
                                    </summary>
                                    <table class="mt-2 mb-1 min-w-[24rem] text-xs">
                                        <thead>
                                            <tr class="text-left text-gray-400">
                                                <th class="pb-1 pr-3 font-medium">Account</th>
                                                <th class="pb-1 pr-3 font-medium text-right">Debit</th>
                                                <th class="pb-1 font-medium text-right">Credit</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach($entry->journalLines as $line)
                                                <tr>
                                                    <td class="py-0.5 pr-3 text-gray-600">
                                                        {{ $line->chartOfAccount?->account_code }}
                                                        {{ $line->chartOfAccount?->account_name }}
                                                    </td>
                                                    <td class="py-0.5 pr-3 text-right tabular-nums text-gray-700">
                                                        {{ (float) $line->debit_amount > 0 ? number_format((float) $line->debit_amount, 2) : '' }}
                                                    </td>
                                                    <td class="py-0.5 text-right tabular-nums text-gray-700">
                                                        {{ (float) $line->credit_amount > 0 ? number_format((float) $line->credit_amount, 2) : '' }}
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </details>
                            </td>
                            @if($isConsolidated)
                                <td class="py-2 pr-3 text-gray-700 whitespace-nowrap">
                                    {{ $entry->businessEntity?->legal_name }}
                                </td>
                            @endif
                            <td class="py-2 pr-3">
                                <div class="flex flex-wrap gap-1">
                                    <span class="inline-flex rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">{{ $sourceLabel }}</span>
                                    @if($entry->isVoided())
                                        <span class="inline-flex rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-800">Voided</span>
                                    @endif
                                    @if($entry->isReversal())
                                        <span class="inline-flex rounded-full bg-violet-100 px-2 py-0.5 text-xs font-medium text-violet-800">Reversal</span>
                                    @endif
                                </div>
                                @if($sourceUrl)
                                    <a href="{{ $sourceUrl }}" class="mt-1 inline-block text-xs text-indigo-600 hover:underline">Open source</a>
                                @endif
                            </td>
                            <td class="py-2 pr-3 text-right tabular-nums text-gray-800">
                                ${{ number_format((float) $entry->total_debit, 2) }}
                            </td>
                            <td class="py-2 pr-3 text-right tabular-nums text-gray-600">
                                {{ $entry->journal_lines_count }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            @if($report['entries']->hasPages())
                <div class="border-t border-gray-200 px-0 py-3">
                    {{ $report['entries']->links() }}
                </div>
            @endif
        @endif
    </div>
</x-report-shell>
