<?php

namespace App\Models;

use Database\Factories\BankReconciliationRuleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankReconciliationRule extends Model
{
    /** @use HasFactory<BankReconciliationRuleFactory> */
    use HasFactory;

    protected $fillable = [
        'business_entity_id',
        'bank_account_id',
        'name',
        'match_text',
        'transaction_type',
        'chart_account_id',
        'asset_id',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function businessEntity(): BelongsTo
    {
        return $this->belongsTo(BusinessEntity::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function chartAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'chart_account_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function matchesDescription(?string $description): bool
    {
        $haystack = strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $description)));
        $needle = strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $this->match_text)));

        return $needle !== '' && str_contains($haystack, $needle);
    }
}
