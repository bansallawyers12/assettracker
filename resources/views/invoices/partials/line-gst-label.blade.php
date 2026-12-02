@if ((float) $line->gst_rate > 0)
    {{ $line->gstBucket() === 'expense' ? 'GST 10% On Expense' : 'GST 10% On Income' }}
@elseif ($invoice->gst_basis === 'manual')
    GST Free
@else
    0%
@endif
