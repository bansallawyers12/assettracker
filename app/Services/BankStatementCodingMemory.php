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
        $rule = $this->matchingRule($entry, $bankAccount, $businessEntityId);
        if ($rule !== null) {
            $suggestion = $this->createSuggestionFromCoding(
                $bankAccount,
                $entry,
                $rule->transaction_type,
                $rule->chart_account_id ? (int) $rule->chart_account_id : null,
                $rule->asset_id ? (int) $rule->asset_id : $defaultAssetId,
                'high',
                'Bank rule: '.$rule->name
            );
            if ($suggestion !== null) {
                return $suggestion;
            }
        }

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

        BankReconciliationRule::query()->updateOrCreate(
            [
                'business_entity_id' => $businessEntity->id,
                'bank_account_id' => $bankAccount->id,
                'match_text' => $matchText,
            ],
            [
                'name' => $matchText,
                'transaction_type' => $transaction->transaction_type,
                'chart_account_id' => $transaction->chart_of_account_id,
                'asset_id' => $transaction->asset_id,
                'is_active' => true,
            ]
        );
    }

    private function matchingRule(
        BankStatementEntry $entry,
        BankAccount $bankAccount,
        int $businessEntityId
    ): ?BankReconciliationRule {
        $rules = BankReconciliationRule::query()
            ->active()
            ->where('business_entity_id', $businessEntityId)
            ->where(function ($query) use ($bankAccount): void {
                $query->whereNull('bank_account_id')
                    ->orWhere('bank_account_id', $bankAccount->id);
            })
            ->orderByRaw('bank_account_id is null')
            ->orderByRaw('length(match_text) desc')
            ->orderBy('id')
            ->get();

        return $rules->first(
            fn (BankReconciliationRule $rule): bool => $rule->matchesDescription($entry->description)
        );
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

        $mapped = ChartAccountTransactionTypeMapper::codeTypeMap()[trim((string) $chartAccount->account_code)] ?? null;
        if ($mapped !== null) {
            return $mapped;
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
