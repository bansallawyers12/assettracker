<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\BankReconciliationRule;
use App\Models\BankStatementEntry;
use App\Models\BankStatementLastCoding;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Transaction;
use App\Support\BankStatementDescriptionKey;
use App\Support\ChartAccountTransactionTypeMapper;
use Illuminate\Database\Eloquent\Collection;

class BankStatementCodingMemory
{
    /**
     * Saved rule first, then last coding. Never posts.
     *
     * @return array<string, mixed>|null
     */
    public function suggestionFor(
        BankStatementEntry $entry,
        BankAccount $bankAccount,
        int $businessEntityId,
        ?int $defaultAssetId = null
    ): ?array {
        return $this->ruleSuggestionFor($entry, $bankAccount, $businessEntityId, $defaultAssetId)
            ?? $this->lastCodingSuggestionFor($entry, $bankAccount, $businessEntityId, $defaultAssetId);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function ruleSuggestionFor(
        BankStatementEntry $entry,
        BankAccount $bankAccount,
        int $businessEntityId,
        ?int $defaultAssetId = null
    ): ?array {
        foreach ($this->matchingRules($entry, $bankAccount, $businessEntityId) as $rule) {
            $suggestion = $rule->isTransfer()
                ? $this->transferSuggestionFromRule($rule, $bankAccount, $entry, $defaultAssetId)
                : $this->createSuggestionFromCoding(
                    $bankAccount,
                    $entry,
                    $rule->transaction_type,
                    $rule->chart_account_id ? (int) $rule->chart_account_id : null,
                    $rule->asset_id ? (int) $rule->asset_id : $defaultAssetId,
                    'high',
                    'Bank rule: '.$rule->name
                );

            // A rule this account cannot use must not block the next rule in the list.
            if ($suggestion !== null) {
                return $suggestion;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lastCodingSuggestionFor(
        BankStatementEntry $entry,
        BankAccount $bankAccount,
        int $businessEntityId,
        ?int $defaultAssetId = null
    ): ?array {
        $descriptionKey = BankStatementDescriptionKey::from($entry->description);
        if ($descriptionKey === '') {
            return null;
        }

        $lastCoding = BankStatementLastCoding::query()
            ->where('business_entity_id', $businessEntityId)
            ->where('bank_account_id', $bankAccount->id)
            ->where('description_key', $descriptionKey)
            ->first();

        if ($lastCoding === null) {
            return null;
        }

        return $this->createSuggestionFromCoding(
            $bankAccount,
            $entry,
            $lastCoding->transaction_type,
            $lastCoding->chart_account_id ? (int) $lastCoding->chart_account_id : null,
            $lastCoding->asset_id ? (int) $lastCoding->asset_id : $defaultAssetId,
            'medium',
            'Last coding'
        );
    }

    public function remember(
        BankAccount $bankAccount,
        BusinessEntity $businessEntity,
        BankStatementEntry $entry,
        Transaction $transaction
    ): void {
        $descriptionKey = BankStatementDescriptionKey::from($entry->description);
        if ($descriptionKey === '') {
            return;
        }

        BankStatementLastCoding::query()->updateOrCreate(
            [
                'business_entity_id' => $businessEntity->id,
                'bank_account_id' => $bankAccount->id,
                'description_key' => $descriptionKey,
            ],
            [
                'transaction_type' => $transaction->transaction_type,
                'chart_account_id' => $transaction->chart_of_account_id,
                'asset_id' => $transaction->asset_id,
            ]
        );
    }

    public function saveRuleFromCreate(
        BankAccount $bankAccount,
        BusinessEntity $businessEntity,
        BankStatementEntry $entry,
        Transaction $transaction
    ): void {
        $matchText = BankStatementDescriptionKey::from($entry->description);
        if ($matchText === '') {
            return;
        }

        $direction = (float) $entry->amount < 0
            ? BankReconciliationRule::DIRECTION_OUT
            : ((float) $entry->amount > 0 ? BankReconciliationRule::DIRECTION_IN : BankReconciliationRule::DIRECTION_ANY);

        $existing = BankReconciliationRule::query()
            ->where('business_entity_id', $businessEntity->id)
            ->where('bank_account_id', $bankAccount->id)
            ->where('match_text', $matchText)
            ->first();

        // A transfer rule with no other account never suggests, so keep those as coding rules.
        $isTransfer = $transaction->counterpart_bank_account_id !== null
            && (Transaction::isInternalTransfer((string) $transaction->transaction_type)
                || $transaction->transaction_type === 'loan_repayments');

        $payload = [
            'name' => $matchText,
            'rule_type' => $isTransfer ? BankReconciliationRule::TYPE_TRANSFER : BankReconciliationRule::TYPE_CODING,
            'direction' => $direction,
            'transaction_type' => $isTransfer ? null : $transaction->transaction_type,
            'chart_account_id' => $isTransfer ? null : $transaction->chart_of_account_id,
            'asset_id' => $transaction->asset_id,
            'counterpart_bank_account_id' => $isTransfer ? $transaction->counterpart_bank_account_id : null,
            'is_active' => true,
        ];

        if ($existing !== null) {
            $existing->update($payload);

            return;
        }

        BankReconciliationRule::query()->create(array_merge($payload, [
            'business_entity_id' => $businessEntity->id,
            'bank_account_id' => $bankAccount->id,
            'match_text' => $matchText,
            'match_mode' => BankReconciliationRule::MATCH_ALL,
            'sort_order' => $this->nextSortOrder((int) $businessEntity->id),
        ]));
    }

    public function nextSortOrder(int $businessEntityId): int
    {
        return ((int) BankReconciliationRule::query()
            ->where('business_entity_id', $businessEntityId)
            ->max('sort_order')) + 1;
    }

    /**
     * @return Collection<int, BankReconciliationRule>
     */
    private function matchingRules(
        BankStatementEntry $entry,
        BankAccount $bankAccount,
        int $businessEntityId
    ): Collection {
        return BankReconciliationRule::query()
            ->active()
            ->where('business_entity_id', $businessEntityId)
            ->where(function ($query) use ($bankAccount): void {
                $query->whereNull('bank_account_id')
                    ->orWhere('bank_account_id', $bankAccount->id);
            })
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->filter(fn (BankReconciliationRule $rule): bool => $rule->matchesEntry($entry))
            ->values();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function transferSuggestionFromRule(
        BankReconciliationRule $rule,
        BankAccount $bankAccount,
        BankStatementEntry $entry,
        ?int $defaultAssetId
    ): ?array {
        $counterpartId = $rule->counterpart_bank_account_id ? (int) $rule->counterpart_bank_account_id : null;
        if ($counterpartId === null || $counterpartId === (int) $bankAccount->id) {
            return null;
        }

        $resolvedType = $bankAccount->isLoanLedgerAccount()
            ? 'loan_repayments'
            : Transaction::TYPE_INTERNAL_TRANSFER;

        if (! Transaction::isAllowedOnBankAccount($bankAccount, $resolvedType)) {
            return null;
        }

        if ($bankAccount->account_purpose === BankAccount::PURPOSE_OFFSET
            && in_array($resolvedType, LoanOffsetTransactionGuard::LOAN_ECONOMIC_TYPES, true)) {
            $resolvedType = Transaction::TYPE_INTERNAL_TRANSFER;
        }

        return [
            'action' => 'create_transaction',
            'confidence' => 'high',
            'reason' => 'Bank rule: '.$rule->name,
            'transaction_id' => null,
            'transaction_type' => $resolvedType,
            'chart_account_id' => null,
            'asset_id' => $rule->asset_id ? (int) $rule->asset_id : $defaultAssetId,
            'invoice_id' => null,
            'invoice_number' => null,
            'allocations' => [],
            'alternates' => [],
            'counterpart_bank_account_id' => $counterpartId,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function createSuggestionFromCoding(
        BankAccount $bankAccount,
        BankStatementEntry $entry,
        ?string $transactionType,
        ?int $chartAccountId,
        ?int $assetId,
        string $confidence,
        string $reason
    ): ?array {
        $chartAccount = $chartAccountId !== null
            ? ChartOfAccount::query()->find($chartAccountId)
            : null;

        if ($chartAccount !== null && (! $chartAccount->is_active
            || ($bankAccount->isLoanLedgerAccount()
                && in_array(trim((string) $chartAccount->account_code), ChartOfAccount::loanStatementExcludedCodes(), true)))) {
            $chartAccount = null;
            $chartAccountId = null;
        }

        $resolvedType = $transactionType;
        if ($chartAccount !== null) {
            $resolvedType = $this->mapChartAccountType($chartAccount, (float) $entry->amount);
        }

        if ($resolvedType === null || $resolvedType === '') {
            return null;
        }

        if (! Transaction::isAllowedOnBankAccount($bankAccount, $resolvedType)) {
            return null;
        }

        if ($bankAccount->account_purpose === BankAccount::PURPOSE_OFFSET
            && in_array($resolvedType, LoanOffsetTransactionGuard::LOAN_ECONOMIC_TYPES, true)) {
            return [
                'action' => 'create_transaction',
                'confidence' => 'medium',
                'reason' => 'Offset account: use internal transfer instead of '.$resolvedType,
                'transaction_id' => null,
                'transaction_type' => Transaction::TYPE_INTERNAL_TRANSFER,
                'chart_account_id' => null,
                'asset_id' => $assetId,
                'invoice_id' => null,
                'invoice_number' => null,
                'allocations' => [],
                'alternates' => [],
                'counterpart_bank_account_id' => null,
            ];
        }

        return [
            'action' => 'create_transaction',
            'confidence' => $confidence,
            'reason' => $reason,
            'transaction_id' => null,
            'transaction_type' => $resolvedType,
            'chart_account_id' => $chartAccountId,
            'asset_id' => $assetId,
            'invoice_id' => null,
            'invoice_number' => null,
            'allocations' => [],
            'alternates' => [],
            'counterpart_bank_account_id' => null,
        ];
    }

    private function mapChartAccountType(ChartOfAccount $chartAccount, float $amount): string
    {
        $isIncome = $amount >= 0;
        if ((string) $chartAccount->account_code === '2500') {
            return $isIncome ? 'director_loan_in' : 'director_loan_out';
        }

        if (ChartAccountTransactionTypeMapper::isGstClearingAccount($chartAccount)
            || trim((string) $chartAccount->account_code) === '0510') {
            return ChartAccountTransactionTypeMapper::typeFor($chartAccount, $isIncome ? 'income' : 'expense');
        }

        $dedicated = ChartAccountTransactionTypeMapper::statementDedicatedType($chartAccount, $amount);
        if ($dedicated !== null) {
            return $dedicated;
        }

        return match ($chartAccount->account_type) {
            'income' => $isIncome ? 'sales_revenue' : 'cogs',
            'expense' => $isIncome ? 'sales_revenue' : 'cogs',
            'asset' => $isIncome ? 'capital_expenditure' : 'asset_purchase',
            'liability' => $isIncome ? 'loan_drawdown' : 'loan_repayments',
            'equity' => $isIncome ? 'equity_contribution' : 'directors_fees',
            default => $isIncome ? 'other_income' : 'other_expenses',
        };
    }
}
