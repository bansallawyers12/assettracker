<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Lease extends Model
{
    protected $fillable = [
        'asset_id', 'tenant_id', 'rental_amount', 'payment_frequency', 'gst_applicable',
        'start_date', 'end_date', 'terms',
    ];

    protected $casts = [
        'rental_amount' => 'decimal:2',
        'gst_applicable' => 'boolean',
        'start_date' => 'datetime',
        'end_date' => 'datetime',
    ];

    public function asset()
    {
        return $this->belongsTo(Asset::class);
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class);
    }

    public function rentInvoiceWorkflow(): HasOne
    {
        return $this->hasOne(RentInvoiceWorkflow::class);
    }

    public function isMonthly(): bool
    {
        return strtolower(trim((string) $this->payment_frequency)) === 'monthly';
    }
}
