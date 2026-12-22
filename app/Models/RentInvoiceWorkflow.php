<?php

namespace App\Models;

use App\Support\RentInvoiceWorkflowDates;
use Database\Factories\RentInvoiceWorkflowFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RentInvoiceWorkflow extends Model
{
    /** @use HasFactory<RentInvoiceWorkflowFactory> */
    use HasFactory;

    protected $fillable = [
        'lease_id',
        'is_active',
        'auto_post',
        'amount',
        'issue_day',
        'due_day',
        'send_day',
        'commission_percent',
        'agent_name',
        'last_run_at',
        'last_error',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'auto_post' => 'boolean',
        'amount' => 'decimal:2',
        'issue_day' => 'integer',
        'due_day' => 'integer',
        'send_day' => 'integer',
        'commission_percent' => 'decimal:2',
        'last_run_at' => 'datetime',
    ];

    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }

    /**
     * @return array{
     *     is_active: bool,
     *     auto_post: bool,
     *     amount: null,
     *     issue_day: int,
     *     due_day: int,
     *     send_day: int,
     *     commission_percent: null,
     *     agent_name: null
     * }
     */
    public static function defaults(): array
    {
        return [
            'is_active' => false,
            'auto_post' => true,
            'amount' => null,
            'issue_day' => RentInvoiceWorkflowDates::DEFAULT_ISSUE_DAY,
            'due_day' => RentInvoiceWorkflowDates::DEFAULT_DUE_DAY,
            'send_day' => RentInvoiceWorkflowDates::DEFAULT_SEND_DAY,
            'commission_percent' => null,
            'agent_name' => null,
        ];
    }
}
