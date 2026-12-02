@if ((float) $line->gst_rate > 0)
    {{ $line->chartOfAccount?->account_type === 'expense' ? 'GST on Expenses' : 'GST on Income' }}
@elseif ($invoice->gst_basis === 'manual')
    GST Free
@else
    0%
@endif
