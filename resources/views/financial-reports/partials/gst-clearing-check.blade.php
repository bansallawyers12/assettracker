<div class="mt-4 space-y-3" data-gst-clearing-check="{{ $entityId }}">
    <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500">GST account check</h3>
    <p class="text-xs text-gray-500">
        Worksheet 1A minus 1B is compared with the GST clearing movement on account 2100.
        Invoice GST posts on the issue date, BAS payments settle 2100, and older purchase GST can still sit on 1140.
        A leftover difference usually means a journal or payment hit 2100 by mistake.
    </p>
    @foreach($lodgePeriods as $period)
        @php
            $check = $clearingByPeriod[$period['key']] ?? null;
        @endphp
        @if($check)
            <div class="rounded-sm border px-3 py-2 {{ $check['matches'] ? 'border-gray-200' : 'border-amber-300 bg-amber-50/70' }}"
                 data-gst-clearing-period="{{ $period['key'] }}"
                 data-gst-clearing-matches="{{ $check['matches'] ? '1' : '0' }}">
                <p class="text-xs font-medium text-gray-800">{{ $periodHeading($period) }}</p>
                <dl class="mt-1 grid grid-cols-1 gap-1 text-xs text-gray-700 sm:grid-cols-2">
                    <div>Worksheet 1A − 1B: <span class="tabular-nums font-medium" data-gst-clearing-worksheet>{{ number_format((float) $check['worksheet_net'], 2) }}</span></div>
                    <div>
                        GST clearing (2100):
                        @if(! empty($check['account_url']))
                            <a href="{{ $check['account_url'] }}" class="tabular-nums font-medium text-blue-600 hover:underline" data-gst-clearing-movement>{{ number_format((float) $check['clearing_movement'], 2) }}</a>
                        @else
                            <span class="tabular-nums font-medium" data-gst-clearing-movement>{{ number_format((float) $check['clearing_movement'], 2) }}</span>
                        @endif
                    </div>
                    <div>Difference: <span class="tabular-nums" data-gst-clearing-difference>{{ number_format((float) $check['difference'], 2) }}</span></div>
                    <div>After timing items: <span class="tabular-nums" data-gst-clearing-unexplained>{{ number_format((float) $check['unexplained_difference'], 2) }}</span></div>
                </dl>
                <p class="mt-1 text-xs text-gray-500">
                    Invoice GST {{ number_format((float) $check['invoice_gst'], 2) }},
                    cash GST {{ number_format((float) $check['cash_gst'], 2) }},
                    BAS payments {{ number_format((float) $check['bas_payments'], 2) }},
                    manual journals {{ number_format((float) $check['manual_journals'], 2) }},
                    other {{ number_format((float) $check['other'], 2) }},
                    GST receivable (1140) {{ number_format((float) $check['receivable_movement'], 2) }}.
                </p>
                @if($check['matches'])
                    <p class="mt-1 text-xs text-emerald-800" data-gst-clearing-ok>The worksheet and GST clearing agree after those timing items.</p>
                @else
                    <p class="mt-1 text-xs font-medium text-amber-900" data-gst-clearing-warning>
                        A difference remains after BAS payments, invoice timing, and 1140. Check journals and payments coded to 2100.
                    </p>
                @endif
            </div>
        @endif
    @endforeach
</div>
