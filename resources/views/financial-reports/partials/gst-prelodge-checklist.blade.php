<div class="mt-4 space-y-3" data-gst-checklist="{{ $entityId }}">
    <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500">Pre-lodge checklist</h3>
    <p class="text-xs text-gray-500">
        These items can still change the BAS after the quarter looks finished.
        Unmatched statement lines, draft invoices, and draft or unpaid bills are listed for each period.
    </p>
    @foreach($lodgePeriods as $period)
        @php
            $checklist = $checklistByPeriod[$period['key']] ?? null;
        @endphp
        @if($checklist)
            <div class="rounded-sm border border-gray-200 px-3 py-2" data-gst-checklist-period="{{ $period['key'] }}" data-gst-checklist-ready="{{ $checklist['ready'] ? '1' : '0' }}">
                <p class="text-xs font-medium text-gray-800">{{ $periodHeading($period) }}</p>
                @if($checklist['ready'])
                    <p class="mt-1 text-xs text-emerald-800" data-gst-checklist-ready-label>Ready to lodge for this period.</p>
                @else
                    <ul class="mt-1 space-y-1 text-xs text-gray-700">
                        @foreach([
                            'unmatched_statement_lines' => 'Unmatched statement lines',
                            'draft_invoices' => 'Draft invoices',
                            'draft_bills' => 'Draft bills',
                            'unpaid_bills' => 'Unpaid bills',
                        ] as $key => $label)
                            @php
                                $item = $checklist[$key];
                                $count = (int) ($item['count'] ?? 0);
                            @endphp
                            @if($count > 0)
                                <li data-gst-checklist-item="{{ $key }}" data-gst-checklist-count="{{ $count }}">
                                    @if(! empty($item['url']))
                                        <a href="{{ $item['url'] }}" class="text-blue-600 hover:underline">{{ $label }}: {{ $count }}</a>
                                    @else
                                        {{ $label }}: {{ $count }}
                                    @endif
                                </li>
                            @endif
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif
    @endforeach
</div>
