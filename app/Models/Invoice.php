<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class Invoice extends Model
{
    public const PAYMENT_TERMS_DAYS = 7;

    public const EMAIL_DAYS_BEFORE_DUE = 2;

    protected $fillable = [
        'business_entity_id',
        'lease_id',
        'asset_id',
        'invoice_number',
        'issue_date',
        'due_date',
        'email_on',
        'customer_name',
        'reference',
        'subtotal',
        'gst_amount',
        'gst_basis',
        'total_amount',
        'notes',
        'currency',
        'status',
        'is_posted',
        'paid_at',
        'payment_method',
        'payment_reference',
        'payment_transaction_id',
        'last_reminder_sent_at',
        'reminder_count',
        'last_invoice_emailed_at',
        'document_id',
    ];

    protected $casts = [
        'issue_date' => 'date',
        'due_date' => 'date',
        'email_on' => 'date',
        'subtotal' => 'decimal:2',
        'gst_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'is_posted' => 'boolean',
        'paid_at' => 'datetime',
        'last_reminder_sent_at' => 'datetime',
        'last_invoice_emailed_at' => 'datetime',
        'reminder_count' => 'integer',
    ];

    public function businessEntity(): BelongsTo
    {
        return $this->belongsTo(BusinessEntity::class);
    }

    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function paymentTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'payment_transaction_id');
    }

    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(InvoicePaymentAllocation::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function attachmentDocuments(): BelongsToMany
    {
        return $this->belongsToMany(Document::class, 'invoice_document')->withTimestamps();
    }

    public function hasFileAttachments(): bool
    {
        if ($this->relationLoaded('attachmentDocuments')) {
            return $this->attachmentDocuments->contains(fn (Document $document) => $document->hasFile());
        }

        return $this->attachmentDocuments()->whereNotNull('path')->exists();
    }

    public function amountPaid(): float
    {
        if ($this->relationLoaded('paymentAllocations')) {
            return round((float) $this->paymentAllocations->sum('amount'), 2);
        }

        return round((float) $this->paymentAllocations()->sum('amount'), 2);
    }

    public function amountDue(): float
    {
        return round(max(0, (float) $this->total_amount - $this->amountPaid()), 2);
    }

    /**
     * Remaining invoice balance in SQL, matching amountDue().
     */
    public static function remainingBalanceSql(): string
    {
        return '(invoices.total_amount - COALESCE((SELECT SUM(invoice_payment_allocations.amount) FROM invoice_payment_allocations WHERE invoice_payment_allocations.invoice_id = invoices.id), 0))';
    }

    /**
     * Amount still owed for display in lists. Paid and void invoices owe nothing,
     * even when no payment allocation is recorded against them.
     */
    public function outstandingAmount(): float
    {
        return in_array($this->status, ['paid', 'void'], true) ? 0.0 : $this->amountDue();
    }

    /**
     * Outstanding amount in SQL, matching outstandingAmount().
     */
    public static function outstandingAmountSql(): string
    {
        $remaining = static::remainingBalanceSql();

        return "(CASE WHEN invoices.status IN ('paid', 'void') OR {$remaining} < 0 THEN 0 ELSE {$remaining} END)";
    }

    /**
     * Posted invoices that still have a remaining balance.
     */
    public function scopeUnpaidPosted(Builder $query): Builder
    {
        return $query
            ->where('invoices.is_posted', true)
            ->whereIn('invoices.status', ['approved', 'partial'])
            ->whereRaw(static::remainingBalanceSql().' > 0.005');
    }

    /**
     * Unpaid posted invoices whose due date is before today.
     */
    public function scopeOverdueUnpaid(Builder $query): Builder
    {
        return $query
            ->unpaidPosted()
            ->whereNotNull('invoices.due_date')
            ->whereDate('invoices.due_date', '<', now()->toDateString());
    }

    /**
     * @return array{count: int, overdue_count: int, total: float}
     */
    public static function unpaidPostedSummary(Builder $query): array
    {
        $unpaid = (clone $query)->unpaidPosted();

        return [
            'count' => (clone $unpaid)->count(),
            'overdue_count' => (clone $query)->overdueUnpaid()->count(),
            'total' => round((float) (clone $unpaid)->selectRaw('COALESCE(SUM('.static::remainingBalanceSql().'), 0) as remaining_total')->value('remaining_total'), 2),
        ];
    }

    /**
     * Display split of the stored GST total. A mixed-rate line uses its saved
     * income or expense choice. Every other line follows the account type.
     * The two figures always sum to gst_amount. This does not change posting.
     *
     * @return array{income: float, expense: float}
     */
    public function gstDisplaySplit(): array
    {
        $lines = $this->relationLoaded('lines') ? $this->lines : $this->lines()->get();
        if ($lines->isNotEmpty() && ! $lines->first()->relationLoaded('chartOfAccount')) {
            $lines->load('chartOfAccount');
        }

        $income = 0.0;
        $expense = 0.0;

        foreach ($lines as $line) {
            $gst = $this->lineGstAmount($line);
            if ($line->gstBucket() === 'expense') {
                $expense += $gst;
            } else {
                $income += $gst;
            }
        }

        $income = round($income, 2);
        $expense = round($expense, 2);
        $remainder = round((float) $this->gst_amount - ($income + $expense), 2);

        if (abs($remainder) >= 0.005) {
            if ($income === 0.0 && $expense !== 0.0) {
                $expense = round($expense + $remainder, 2);
            } else {
                $income = round($income + $remainder, 2);
            }
        }

        return [
            'income' => $income,
            'expense' => $expense,
        ];
    }

    private function lineGstAmount(InvoiceLine $line): float
    {
        $rate = (float) $line->gst_rate;
        if ($rate <= 0) {
            return 0.0;
        }

        $lineTotal = (float) $line->line_total;
        $net = round($lineTotal / (1 + $rate), 2);

        return round($lineTotal - $net, 2);
    }

    public function isFullyPaid(): bool
    {
        return $this->amountDue() <= 0.0001;
    }

    public function hasPaymentAllocations(): bool
    {
        if ($this->relationLoaded('paymentAllocations')) {
            return $this->paymentAllocations->isNotEmpty();
        }

        return $this->paymentAllocations()->exists();
    }

    /**
     * Refresh status / paid_at / last payment FK from current allocations.
     */
    public function syncPaymentStateFromAllocations(?string $paidAt = null, ?string $paymentMethod = null, ?string $paymentReference = null): void
    {
        // Always re-query allocations; callers may have just inserted/deleted rows.
        $this->unsetRelation('paymentAllocations');

        $paid = $this->amountPaid();
        $due = round(max(0, (float) $this->total_amount - $paid), 2);
        $lastAllocation = $this->paymentAllocations()
            ->orderByDesc('id')
            ->first();

        $updates = [
            'payment_transaction_id' => $lastAllocation?->transaction_id,
        ];

        if ($due <= 0.0001 && $paid > 0) {
            $updates['status'] = 'paid';
            $updates['paid_at'] = $paidAt ?? $this->paid_at ?? now();
            if ($paymentMethod !== null) {
                $updates['payment_method'] = $paymentMethod;
            }
            if ($paymentReference !== null) {
                $updates['payment_reference'] = $paymentReference;
            }
        } elseif ($paid > 0) {
            $updates['status'] = 'partial';
            $updates['paid_at'] = null;
            if ($paymentMethod !== null) {
                $updates['payment_method'] = $paymentMethod;
            }
            if ($paymentReference !== null) {
                $updates['payment_reference'] = $paymentReference;
            }
        } else {
            $updates['status'] = 'approved';
            $updates['paid_at'] = null;
            $updates['payment_method'] = null;
            $updates['payment_reference'] = null;
            $updates['payment_transaction_id'] = null;
        }

        $this->update($updates);
    }

    /**
     * Posted invoices that still sit on AR and can be matched to a bank credit.
     *
     * @param  list<int>  $businessEntityIds
     * @return Collection<int, self>
     */
    public static function unpaidPostedForMatching(array $businessEntityIds): Collection
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $businessEntityIds))));
        if ($ids === []) {
            return collect();
        }

        $paidSub = DB::table('invoice_payment_allocations')
            ->select('invoice_id', DB::raw('COALESCE(SUM(amount), 0) as amount_paid'))
            ->groupBy('invoice_id');

        return static::query()
            ->whereIn('business_entity_id', $ids)
            ->where('is_posted', true)
            ->whereIn('status', ['approved', 'partial'])
            ->leftJoinSub($paidSub, 'alloc_totals', function ($join) {
                $join->on('invoices.id', '=', 'alloc_totals.invoice_id');
            })
            ->whereRaw('(invoices.total_amount - COALESCE(alloc_totals.amount_paid, 0)) > 0.005')
            ->select('invoices.*')
            ->with('paymentAllocations')
            ->orderByDesc('invoices.issue_date')
            ->orderByDesc('invoices.id')
            ->limit(200)
            ->get();
    }

    /**
     * Suggest the next manual invoice number for an entity/month: INV{entityId}-YYYYMM###.
     */
    public static function suggestNumber(BusinessEntity $businessEntity, CarbonInterface|string|null $date = null): string
    {
        $issueDate = $date instanceof CarbonInterface
            ? Carbon::instance($date)->startOfDay()
            : Carbon::parse($date ?? now())->startOfDay();

        $prefix = 'INV'.$businessEntity->id.'-'.$issueDate->format('Ym');

        $lastInvoiceNumber = static::query()
            ->where('business_entity_id', $businessEntity->id)
            ->where('invoice_number', 'like', $prefix.'%')
            ->orderByDesc('invoice_number')
            ->value('invoice_number');

        $sequence = 1;
        if (is_string($lastInvoiceNumber) && preg_match('/(\d{3})$/', $lastInvoiceNumber, $matches) === 1) {
            $sequence = ((int) $matches[1]) + 1;
        }

        return $prefix.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT);
    }

    public static $statuses = [
        'draft' => 'Draft',
        'approved' => 'Approved',
        'partial' => 'Partially paid',
        'paid' => 'Paid',
        'void' => 'Void',
    ];
}
