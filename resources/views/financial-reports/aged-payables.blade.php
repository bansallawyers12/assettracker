@php
    use App\Support\ReportScopeQuery;

    $formRoute = route('financial-reports.aged-payables');
    $reportsHubUrl = ReportScopeQuery::hubUrl($formsScope, $formsEntityIds);
    $vendor = $vendor ?? null;
    $reportQuery = function (array $merge = []) use ($formsScope, $formsEntityIds, $vendor) {
        if ($vendor) {
            $merge['vendor_id'] = $vendor->id;
        }

        return ReportScopeQuery::build($formsScope, $formsEntityIds, $merge);
    };
    $money = fn (float $amount): string => '$'.number_format($amount, 2);
    $bucketLabel = [
        'current' => 'Current',
        'days_1_30' => '1–30',
        'days_31_60' => '31–60',
        'days_61_90' => '61–90',
        'older' => 'Older',
    ];
@endphp

<x-report-shell
    title="Aged payables"
    :subtitle="'Unpaid bills as of '.$report['as_of_label'].', aged by due date'.($vendor ? ' · '.$vendor->name : '')"
    :entity-scope-label="$entityScopeLabel">

    <x-slot:filters>
        <form method="GET" action="{{ $formRoute }}" class="flex flex-wrap items-end gap-3">
            @if ($vendor)
                <input type="hidden" name="vendor_id" value="{{ $vendor->id }}">
            @endif
            <x-report-entity-scope-picker
                :business-entities="$businessEntities"
                :forms-scope="$formsScope"
                :forms-entity-ids="$formsEntityIds"
            />

            <div class="flex items-end gap-2 ml-auto">
                @if ($vendor)
                    <a href="{{ route('financial-reports.aged-payables', ReportScopeQuery::build($formsScope, $formsEntityIds, [])) }}"
                       class="text-sm text-blue-600 hover:underline px-2 py-1.5">Show all vendors</a>
                @endif
                <a href="{{ route('financial-reports.aged-payables', $reportQuery(['format' => 'csv'])) }}"
                   class="inline-flex items-center border border-gray-300 bg-white text-gray-700 text-sm font-medium rounded-sm px-3 py-1.5 hover:bg-gray-50">
                    Export CSV
                </a>
                <a href="{{ $reportsHubUrl }}"
                   class="text-sm text-blue-600 hover:underline px-2 py-1.5">All reports</a>
                <button type="submit"
                        class="inline-flex items-center bg-blue-600 hover:bg-blue-700 text-white text-sm font-semibold rounded-sm px-4 py-1.5">
                    Update
                </button>
            </div>
        </form>
    </x-slot:filters>

    @if (session('error'))
        <div class="mx-6 mt-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            {{ session('error') }}
        </div>
    @endif

    <div class="px-6 py-4 border-b border-gray-100 bg-gray-50/70">
        <p class="text-sm text-gray-600">
            This report lists unpaid approved expense bills. Drafts, paid bills, and unpaid income are left out.
            Ageing uses the due date. Current includes amounts that are not yet due.
            Profit &amp; Loss and the Balance Sheet still wait until a bill is marked paid.
        </p>
    </div>

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 px-6 py-5 border-b border-gray-100">
        <div>
            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Outstanding</p>
            <p class="mt-1 text-2xl font-bold tabular-nums text-gray-900">{{ $money((float) $report['totals']['total']) }}</p>
        </div>
        <div>
            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Current</p>
            <p class="mt-1 text-2xl font-bold tabular-nums text-gray-900">{{ $money((float) $report['totals']['current']) }}</p>
        </div>
        <div>
            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Overdue</p>
            <p class="mt-1 text-2xl font-bold tabular-nums text-rose-700">{{ $money((float) $report['totals']['overdue']) }}</p>
        </div>
        <div>
            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Unpaid bills</p>
            <p class="mt-1 text-2xl font-bold tabular-nums text-gray-900">{{ number_format((int) $report['totals']['bill_count']) }}</p>
        </div>
    </div>

    <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
            <thead class="bg-gray-50">
                <tr class="border-b border-gray-200">
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Vendor</th>
                    @if ($report['is_consolidated'])
                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Entity</th>
                    @endif
                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-gray-500">Current</th>
                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-gray-500">1–30</th>
                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-gray-500">31–60</th>
                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-gray-500">61–90</th>
                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-gray-500">Older</th>
                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-gray-500">Total</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse ($report['rows'] as $row)
                    <tr class="align-top" x-data="{ open: false }">
                        <td class="px-4 py-3">
                            <button type="button" class="text-left font-medium text-indigo-700 hover:underline" @click="open = !open">
                                {{ $row['name'] }}
                            </button>
                            <p class="mt-0.5 text-xs text-gray-500">{{ $row['bill_count'] }} {{ \Illuminate\Support\Str::plural('bill', $row['bill_count']) }}</p>
                            <div class="mt-2 space-y-1" x-show="open" x-cloak>
                                @foreach ($row['bills'] as $bill)
                                    <a href="{{ $bill['url'] }}" class="flex items-center justify-between gap-3 rounded-md bg-gray-50 px-2 py-1.5 text-xs text-gray-700 hover:bg-indigo-50">
                                        <span>
                                            <span class="font-semibold text-indigo-700">{{ $bill['label'] }}</span>
                                            · due {{ $bill['due_label'] }}
                                            · {{ $bucketLabel[$bill['bucket']] ?? $bill['bucket'] }}
                                        </span>
                                        <span class="tabular-nums font-semibold">{{ $money((float) $bill['amount']) }}</span>
                                    </a>
                                @endforeach
                            </div>
                        </td>
                        @if ($report['is_consolidated'])
                            <td class="px-4 py-3 text-gray-700">{{ $row['entity_name'] }}</td>
                        @endif
                        <td class="px-4 py-3 text-right tabular-nums">{{ $money((float) $row['current']) }}</td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ $money((float) $row['days_1_30']) }}</td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ $money((float) $row['days_31_60']) }}</td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ $money((float) $row['days_61_90']) }}</td>
                        <td class="px-4 py-3 text-right tabular-nums {{ (float) $row['older'] > 0 ? 'font-semibold text-rose-700' : '' }}">{{ $money((float) $row['older']) }}</td>
                        <td class="px-4 py-3 text-right tabular-nums font-semibold">{{ $money((float) $row['total']) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $report['is_consolidated'] ? 8 : 7 }}" class="px-4 py-12 text-center text-sm text-gray-500">
                            No unpaid approved bills in this scope.
                        </td>
                    </tr>
                @endforelse
            </tbody>
            @if ($report['rows'] !== [])
                <tfoot class="bg-gray-50 border-t border-gray-200">
                    <tr>
                        <td class="px-4 py-3 font-semibold text-gray-900">Total</td>
                        @if ($report['is_consolidated'])
                            <td class="px-4 py-3"></td>
                        @endif
                        <td class="px-4 py-3 text-right tabular-nums font-semibold">{{ $money((float) $report['totals']['current']) }}</td>
                        <td class="px-4 py-3 text-right tabular-nums font-semibold">{{ $money((float) $report['totals']['days_1_30']) }}</td>
                        <td class="px-4 py-3 text-right tabular-nums font-semibold">{{ $money((float) $report['totals']['days_31_60']) }}</td>
                        <td class="px-4 py-3 text-right tabular-nums font-semibold">{{ $money((float) $report['totals']['days_61_90']) }}</td>
                        <td class="px-4 py-3 text-right tabular-nums font-semibold">{{ $money((float) $report['totals']['older']) }}</td>
                        <td class="px-4 py-3 text-right tabular-nums font-semibold">{{ $money((float) $report['totals']['total']) }}</td>
                    </tr>
                </tfoot>
            @endif
        </table>
    </div>
</x-report-shell>
