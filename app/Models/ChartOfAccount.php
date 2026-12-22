<?php

namespace App\Models;

use App\Support\FinancialYear;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChartOfAccount extends Model
{
    protected $fillable = [
        'business_entity_id',
        'account_code',
        'account_name',
        'account_type',
        'account_category',
        'parent_account_id',
        'is_active',
        'description',
        'opening_balance',
        'current_balance',
    ];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'current_balance' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    /**
     * Firm/shared accounts only (business_entity_id null).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeFirmWide(Builder $query): Builder
    {
        return $query->whereNull('business_entity_id');
    }

    /**
     * Firm/shared accounts plus optional entity-owned accounts.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAvailableForEntity(Builder $query, ?int $businessEntityId): Builder
    {
        if ($businessEntityId === null || $businessEntityId <= 0) {
            return $query->firmWide();
        }

        return $query->availableForEntities([$businessEntityId]);
    }

    /**
     * Firm/shared accounts plus accounts owned by any of the given entities.
     *
     * @param  Builder<self>  $query
     * @param  list<int>  $businessEntityIds
     * @return Builder<self>
     */
    public function scopeAvailableForEntities(Builder $query, array $businessEntityIds): Builder
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $businessEntityIds),
            fn (int $id): bool => $id > 0
        )));

        if ($ids === []) {
            return $query->firmWide();
        }

        return $query->where(function (Builder $inner) use ($ids): void {
            $inner->whereNull('business_entity_id')
                ->orWhereIn('business_entity_id', $ids);
        });
    }

    public function isFirmWide(): bool
    {
        return $this->business_entity_id === null;
    }

    public function businessEntity(): BelongsTo
    {
        return $this->belongsTo(BusinessEntity::class);
    }

    /**
     * Active accounts for reconciliation / journal / invoice pickers.
     * Defaults to firm/shared only so entity-private accounts do not leak into firm pickers.
     *
     * @return Collection<int, self>
     */
    public static function activeForSelect(?int $businessEntityId = null): Collection
    {
        return static::query()
            ->availableForEntity($businessEntityId)
            ->where('is_active', true)
            ->orderBy('account_code')
            ->get(['id', 'account_code', 'account_name', 'account_type', 'account_category', 'business_entity_id']);
    }

    /**
     * Accounts offered when coding a statement line.
     * Loan ledgers omit Bank/Cash and Long Term Loans: those are the statement’s own side.
     *
     * @return Collection<int, self>
     */
    public static function activeForStatementCreate(bool $loanLedger, ?int $businessEntityId = null): Collection
    {
        $accounts = static::activeForSelect($businessEntityId);

        if (! $loanLedger) {
            return $accounts;
        }

        $excluded = self::loanStatementExcludedCodes();

        return $accounts
            ->reject(fn (self $account): bool => in_array(trim((string) $account->account_code), $excluded, true))
            ->values();
    }

    /**
     * @return list<string>
     */
    public static function loanStatementExcludedCodes(): array
    {
        return [
            (string) config('financial.report_accounts.bank_cash', '1100'),
            (string) config('financial.report_accounts.long_term_loans', '4000'),
        ];
    }

    /**
     * Active chart accounts for dashboard allocation pickers (full active chart).
     *
     * @return Collection<int, self>
     */
    public static function activePnlForSelect(): Collection
    {
        return static::activeForSelect();
    }

    /**
     * Active income accounts (legacy helper; invoice lines use activeForSelect).
     *
     * @return Collection<int, self>
     */
    public static function activeIncomeForSelect(?int $businessEntityId = null): Collection
    {
        return static::query()
            ->availableForEntity($businessEntityId)
            ->where('is_active', true)
            ->where('account_type', 'income')
            ->orderBy('account_code')
            ->get(['id', 'account_code', 'account_name']);
    }

    public static $accountTypes = [
        'asset' => 'Asset',
        'liability' => 'Liability',
        'equity' => 'Equity',
        'income' => 'Income',
        'expense' => 'Expense',
    ];

    public static $accountCategories = [
        'current_asset' => 'Current Asset',
        'fixed_asset' => 'Fixed Asset',
        'intangible_asset' => 'Intangible Asset',
        'current_liability' => 'Current Liability',
        'long_term_liability' => 'Long Term Liability',
        'equity' => 'Equity',
        'operating_income' => 'Operating Income',
        'other_income' => 'Other Income',
        'operating_expense' => 'Operating Expense',
        'other_expense' => 'Other Expense',
    ];

    /**
     * @return array<string, list<string>>
     */
    public static function categoryKeysByType(): array
    {
        return [
            'asset' => ['current_asset', 'fixed_asset', 'intangible_asset'],
            'liability' => ['current_liability', 'long_term_liability'],
            'equity' => ['equity'],
            'income' => ['operating_income', 'other_income'],
            'expense' => ['operating_expense', 'other_expense'],
        ];
    }

    /**
     * @return list<string>
     */
    public static function categoriesForType(?string $type): array
    {
        if ($type === null || $type === '') {
            return [];
        }

        return self::categoryKeysByType()[$type] ?? [];
    }

    public static function categoryMatchesType(?string $type, ?string $category): bool
    {
        if ($type === null || $category === null || $type === '' || $category === '') {
            return false;
        }

        return in_array($category, self::categoriesForType($type), true);
    }

    /**
     * Codes whose code / type / category must not change (posting / report lookups).
     * Always includes report_accounts plus any explicit system_account_codes extras.
     *
     * @return list<string>
     */
    public static function systemAccountCodes(): array
    {
        $codes = array_merge(
            array_values(config('financial.report_accounts', [])),
            config('financial.system_account_codes', [])
        );

        $normalized = array_map(
            static fn (mixed $code): string => trim((string) $code),
            $codes
        );

        return array_values(array_unique(array_filter(
            $normalized,
            static fn (string $code): bool => $code !== ''
        )));
    }

    public function isSystemAccount(): bool
    {
        if (! $this->isFirmWide()) {
            return false;
        }

        return in_array(trim((string) $this->account_code), self::systemAccountCodes(), true);
    }

    public function isDepositsPaidAccount(): bool
    {
        return $this->isFirmWide() && trim((string) $this->account_code) === '1150';
    }

    public function isProtectedFromDeletion(): bool
    {
        return $this->isSystemAccount();
    }

    public function mustRemainActive(): bool
    {
        return $this->isDepositsPaidAccount();
    }

    /**
     * Active firm accounts, plus this entity’s own accounts when an entity is given.
     *
     * @return list<array{id: int, account_code: string, account_name: string, business_entity_id: int|null}>
     */
    public static function parentOptionsForEntity(?int $businessEntityId): array
    {
        return static::query()
            ->availableForEntity($businessEntityId)
            ->where('is_active', true)
            ->orderBy('account_code')
            ->get(['id', 'account_code', 'account_name', 'business_entity_id'])
            ->map(fn (self $account) => [
                'id' => $account->id,
                'account_code' => $account->account_code,
                'account_name' => $account->account_name,
                'business_entity_id' => $account->business_entity_id !== null ? (int) $account->business_entity_id : null,
            ])
            ->values()
            ->all();
    }

    /**
     * Date range that can cover every posted journal line shown in the chart counts.
     *
     * @return array{start: string, end: string}
     */
    public static function ledgerDateRange(?int $businessEntityId = null): array
    {
        $query = JournalEntry::query();
        if ($businessEntityId !== null && $businessEntityId > 0) {
            $query->where('business_entity_id', $businessEntityId);
        }

        $start = $query->min('entry_date');
        $latest = $query->max('entry_date');
        $today = now()->toDateString();

        if (! $start) {
            $year = FinancialYear::forDate();

            return [
                'start' => $year['start']->toDateString(),
                'end' => $year['end']->toDateString(),
            ];
        }

        $end = $today;
        if (is_string($latest) && $latest > $end) {
            $end = $latest;
        } elseif ($latest instanceof \DateTimeInterface && $latest->format('Y-m-d') > $end) {
            $end = $latest->format('Y-m-d');
        }

        return [
            'start' => is_string($start) ? $start : $start->format('Y-m-d'),
            'end' => $end,
        ];
    }

    /**
     * Short UI hint for where an account lands on P&L or the balance sheet.
     *
     * @return array<string, string>
     */
    public static function reportPlacementHints(): array
    {
        return [
            'current_asset' => 'Appears on Balance Sheet → Current assets',
            'fixed_asset' => 'Appears on Balance Sheet → Fixed assets',
            'intangible_asset' => 'Appears on Balance Sheet → Non-current assets',
            'current_liability' => 'Appears on Balance Sheet → Current liabilities',
            'long_term_liability' => 'Appears on Balance Sheet → Long-term liabilities',
            'equity' => 'Appears on Balance Sheet → Equity',
            'operating_income' => 'Appears on Profit & Loss → Operating income',
            'other_income' => 'Appears on Profit & Loss → Other income',
            'operating_expense' => 'Appears on Profit & Loss → Operating expenses',
            'other_expense' => 'Appears on Profit & Loss → Other expenses',
        ];
    }

    public static function reportPlacementHint(?string $category): ?string
    {
        if ($category === null || $category === '') {
            return null;
        }

        return self::reportPlacementHints()[$category] ?? null;
    }

    public function parentAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'parent_account_id');
    }

    public function childAccounts()
    {
        return $this->hasMany(ChartOfAccount::class, 'parent_account_id');
    }

    public function journalLines()
    {
        return $this->hasMany(JournalLine::class);
    }

    public function assetsAsDepreciationAccount()
    {
        return $this->hasMany(Asset::class, 'depreciation_account_id');
    }

    /**
     * SPA row payload. Display count may be entity-scoped; delete safety always uses firm-wide usage.
     *
     * @return array{
     *     id: int,
     *     business_entity_id: int|null,
     *     account_code: string,
     *     account_name: string,
     *     account_type: string,
     *     account_category: string,
     *     parent_account_id: int|null,
     *     description: string|null,
     *     is_active: bool,
     *     is_system_account: bool,
     *     must_remain_active: bool,
     *     scope: string,
     *     parent_account_code: string|null,
     *     parent_account_name: string|null,
     *     journal_lines_count: int,
     *     can_delete: bool,
     *     update_url: string,
     *     destroy_url: string
     * }
     */
    public function toSpaPayload(?int $journalLinesCount = null, ?int $firmJournalLinesForDelete = null): array
    {
        $displayJournalLines = $journalLinesCount ?? (int) ($this->journal_lines_count ?? 0);
        $deleteJournalLines = $firmJournalLinesForDelete ?? $displayJournalLines;
        $children = (int) ($this->child_accounts_count ?? 0);
        $depreciation = (int) ($this->assets_as_depreciation_account_count ?? 0);
        $parent = $this->relationLoaded('parentAccount') ? $this->parentAccount : null;

        return [
            'id' => $this->id,
            'business_entity_id' => $this->business_entity_id !== null ? (int) $this->business_entity_id : null,
            'account_code' => $this->account_code,
            'account_name' => $this->account_name,
            'account_type' => $this->account_type,
            'account_category' => $this->account_category,
            'parent_account_id' => $this->parent_account_id,
            'parent_account_code' => $parent?->account_code,
            'parent_account_name' => $parent?->account_name,
            'description' => $this->description,
            'is_active' => (bool) $this->is_active,
            'is_system_account' => $this->isSystemAccount(),
            'must_remain_active' => $this->mustRemainActive(),
            'scope' => $this->isFirmWide() ? 'firm' : 'entity',
            'journal_lines_count' => $displayJournalLines,
            'can_delete' => ! $this->isProtectedFromDeletion()
                && $deleteJournalLines === 0
                && $children === 0
                && $depreciation === 0,
            'update_url' => route('chart-of-accounts.update', $this),
            'destroy_url' => route('chart-of-accounts.destroy', $this),
        ];
    }
}
