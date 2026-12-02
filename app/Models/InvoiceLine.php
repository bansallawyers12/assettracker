<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceLine extends Model
{
    protected $fillable = [
        'invoice_id',
        'description',
        'quantity',
        'unit_price',
        'line_total',
        'gst_rate',
        'gst_treatment',
        'account_code',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'unit_price' => 'decimal:4',
        'line_total' => 'decimal:2',
        'gst_rate' => 'decimal:4',
    ];

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function chartOfAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'account_code', 'account_code');
    }

    /**
     * Income or expense GST bucket. An explicit mixed-rate choice wins.
     * Older lines with no choice follow the account type.
     */
    public function gstBucket(): string
    {
        if (in_array($this->gst_treatment, ['income', 'expense'], true)) {
            return $this->gst_treatment;
        }

        return $this->chartOfAccount?->account_type === 'expense' ? 'expense' : 'income';
    }
}
