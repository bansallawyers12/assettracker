@php
    $tile = $entity['tile'];
    $worstStatus = $tile['worst_status'];
    $borderClass = match ($worstStatus) {
        \App\Services\ComplianceReportService::STATUS_OVERDUE => 'border-l-rose-500',
        \App\Services\ComplianceReportService::STATUS_DUE_SOON => 'border-l-sky-500',
        \App\Services\ComplianceReportService::STATUS_LODGED_UNPAID => 'border-l-orange-500',
        \App\Services\ComplianceReportService::STATUS_MISSING => 'border-l-red-500',
        \App\Services\ComplianceReportService::STATUS_UPLOADED => 'border-l-amber-500',
        \App\Services\ComplianceReportService::STATUS_COMPLETE => 'border-l-green-500',
        default => 'border-l-gray-300',
    };
    $yearLabel = $tile['year_count'].' '.\Illuminate\Support\Str::plural('year', $tile['year_count']);
    $subtitle = $tile['outstanding_count'] > 0
        ? $tile['outstanding_count'].' outstanding · '.$yearLabel
        : 'Up to date · '.$yearLabel;
@endphp

<article class="flex h-full flex-col overflow-hidden rounded-xl border border-gray-200 border-l-4 bg-white shadow-xs has-[:open]:md:col-span-2 has-[:open]:xl:col-span-3 {{ $borderClass }}"
         data-lodgement-entity="{{ $entity['entity_id'] }}"
         data-lodgement-tile>
    <details class="group flex h-full flex-col">
        <summary class="flex cursor-pointer list-none flex-col gap-3 px-4 py-4 hover:bg-gray-50/80 [&::-webkit-details-marker]:hidden">
            <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="truncate font-semibold text-gray-900">{{ $entity['entity_name'] }}</p>
                    <p class="mt-0.5 text-xs text-gray-500">{{ $subtitle }}</p>
                </div>
                <span class="inline-flex shrink-0 items-center rounded-full px-2 py-0.5 text-xs font-medium {{ $statusBadgeClass($worstStatus) }}">
                    {{ $tile['worst_status_label'] }}
                </span>
            </div>

            <dl class="space-y-1.5">
                @foreach($tile['families'] as $family)
                    <div class="flex items-center justify-between gap-3 text-sm">
                        <dt class="font-medium text-gray-600">{{ $family['label'] }}</dt>
                        <dd class="{{ $family['complete'] ? 'text-green-700' : $statusChipClass($family['status']) }}">
                            @if($family['complete'])
                                Complete
                            @else
                                {{ $family['count'] }} {{ strtolower($family['status_label']) }}
                            @endif
                        </dd>
                    </div>
                @endforeach
            </dl>

            <div class="mt-auto flex items-center justify-between gap-3 pt-1 text-xs text-gray-500">
                <span>
                    @if($tile['next_due'])
                        Next due {{ $tile['next_due'] }}
                    @else
                        No outstanding due date
                    @endif
                </span>
                <span class="font-medium text-indigo-600 group-open:hidden">Details</span>
                <span class="hidden font-medium text-indigo-600 group-open:inline">Hide details</span>
            </div>
        </summary>

        <div class="border-t border-gray-100 bg-gray-50/50 px-3 py-3">
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                        <tr>
                            <th class="px-2 py-2">Financial year</th>
                            <th class="px-2 py-2">Obligation</th>
                            <th class="px-2 py-2">Due date</th>
                            <th class="px-2 py-2">Status</th>
                            <th class="px-2 py-2">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($entity['rows'] as $row)
                            <tr>
                                <td class="px-2 py-2 whitespace-nowrap text-gray-600">{{ $row['fy_label'] }}</td>
                                <td class="px-2 py-2 text-gray-800">{{ $row['obligation_label'] }}</td>
                                <td class="px-2 py-2 whitespace-nowrap text-gray-600">{{ $row['due_date'] ?? '—' }}</td>
                                <td class="px-2 py-2">
                                    <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium {{ $statusBadgeClass($row['status']) }}">
                                        {{ $row['status_label'] }}
                                    </span>
                                </td>
                                <td class="px-2 py-2">
                                    <a href="{{ $row['compliance_url'] }}" class="font-medium text-indigo-600 hover:underline">
                                        Open workspace
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </details>

    @if(! empty($entity['workspace_url']))
        <div class="mt-auto border-t border-gray-100 px-4 py-3">
            <a href="{{ $entity['workspace_url'] }}"
               class="text-sm font-medium text-indigo-600 hover:underline">
                Open workspace
            </a>
        </div>
    @endif
</article>
