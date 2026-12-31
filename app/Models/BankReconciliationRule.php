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

    public const TYPE_CODING = 'coding';

    public const TYPE_TRANSFER = 'transfer';

    public const DIRECTION_ANY = 'any';

    public const DIRECTION_OUT = 'out';

    public const DIRECTION_IN = 'in';

    public const MATCH_ALL = 'all';

    public const MATCH_ANY = 'any';

    protected $fillable = [
        'business_entity_id',
        'bank_account_id',
        'counterpart_bank_account_id',
        'name',
        'rule_type',
        'match_text',
        'direction',
        'payee_match_text',
        'reference_match_text',
        'match_mode',
        'amount_equals',
        'amount_min',
        'amount_max',
        'transaction_type',
        'chart_account_id',
        'asset_id',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'amount_equals' => 'decimal:2',
        'amount_min' => 'decimal:2',
        'amount_max' => 'decimal:2',
        'sort_order' => 'integer',
    ];

    public function businessEntity(): BelongsTo
    {
        return $this->belongsTo(BusinessEntity::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function counterpartBankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'counterpart_bank_account_id');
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

    public function isTransfer(): bool
    {
        return $this->rule_type === self::TYPE_TRANSFER;
    }

    public function matchesDescription(?string $description): bool
    {
        return $this->containsNormalized($description, $this->match_text);
    }

    public function matchesEntry(BankStatementEntry $entry): bool
    {
        if (! $this->matchesDirection((float) $entry->amount) || ! $this->matchesAmount((float) $entry->amount)) {
            return false;
        }

        $textResults = [];

        if ($this->normalizedNeedle($this->match_text) !== '') {
            $textResults[] = $this->matchesDescription($entry->description);
        }

        if ($this->normalizedNeedle($this->payee_match_text) !== '') {
            $textResults[] = $this->containsNormalized(
                $this->entryMetaText($entry, 'payee'),
                $this->payee_match_text
            );
        }

        if ($this->normalizedNeedle($this->reference_match_text) !== '') {
            $textResults[] = $this->containsNormalized(
                $this->entryMetaText($entry, 'reference'),
                $this->reference_match_text
            );
        }

        if ($textResults === []) {
            return false;
        }

        if ($this->match_mode === self::MATCH_ANY) {
            return in_array(true, $textResults, true);
        }

        return ! in_array(false, $textResults, true);
    }

    public function matchesDirection(float $amount): bool
    {
        return match ($this->direction ?: self::DIRECTION_ANY) {
            self::DIRECTION_OUT => $amount < 0,
            self::DIRECTION_IN => $amount > 0,
            default => true,
        };
    }

    public function matchesAmount(float $amount): bool
    {
        $absolute = round(abs($amount), 2);

        if ($this->amount_equals !== null && $this->amount_equals !== '') {
            return abs($absolute - round((float) $this->amount_equals, 2)) < 0.001;
        }

        if ($this->amount_min !== null && $this->amount_min !== '' && $absolute + 0.001 < (float) $this->amount_min) {
            return false;
        }

        if ($this->amount_max !== null && $this->amount_max !== '' && $absolute - 0.001 > (float) $this->amount_max) {
            return false;
        }

        return true;
    }

    public function conditionsSummary(): string
    {
        $parts = [];

        if ($this->normalizedNeedle($this->match_text) !== '') {
            $parts[] = 'Description contains '.$this->match_text;
        }

        if ($this->normalizedNeedle($this->payee_match_text) !== '') {
            $parts[] = 'Payee contains '.$this->payee_match_text;
        }

        if ($this->normalizedNeedle($this->reference_match_text) !== '') {
            $parts[] = 'Reference contains '.$this->reference_match_text;
        }

        $joiner = $this->match_mode === self::MATCH_ANY ? ' or ' : ' and ';
        $summary = implode($joiner, $parts);

        $filters = [];
        if ($this->direction === self::DIRECTION_OUT) {
            $filters[] = 'Money out';
        } elseif ($this->direction === self::DIRECTION_IN) {
            $filters[] = 'Money in';
        }

        if ($this->amount_equals !== null && $this->amount_equals !== '') {
            $filters[] = 'Amount $'.number_format((float) $this->amount_equals, 2);
        } else {
            if ($this->amount_min !== null && $this->amount_min !== '') {
                $filters[] = 'From $'.number_format((float) $this->amount_min, 2);
            }
            if ($this->amount_max !== null && $this->amount_max !== '') {
                $filters[] = 'To $'.number_format((float) $this->amount_max, 2);
            }
        }

        if ($filters !== []) {
            $summary .= ($summary !== '' ? ' · ' : '').implode(' · ', $filters);
        }

        return $summary !== '' ? $summary : '—';
    }

    private function containsNormalized(?string $haystack, mixed $needle): bool
    {
        $normalizedHaystack = $this->normalizedNeedle($haystack);
        $normalizedNeedle = $this->normalizedNeedle($needle);

        return $normalizedNeedle !== '' && $normalizedHaystack !== '' && str_contains($normalizedHaystack, $normalizedNeedle);
    }

    private function normalizedNeedle(mixed $value): string
    {
        return strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $value)));
    }

    private function entryMetaText(BankStatementEntry $entry, string $key): string
    {
        $value = $entry->metaValue($key);

        return is_string($value) ? $value : (is_numeric($value) ? (string) $value : '');
    }
}
