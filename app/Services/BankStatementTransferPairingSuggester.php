<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\BankStatementEntry;
use App\Models\BusinessEntityBankAccount;
use App\Models\Transaction;
use Carbon\Carbon;

/**
 * Suggests the missing side of a transfer after the other account is booked,
 * or when the counterpart statement line is already imported. Never posts.
 */
class BankStatementTransferPairingSuggester
{
    public const WINDOW_DAYS = 7;

    public function __construct(
        private LoanOffsetTransactionGuard $loanOffsetGuard,
    ) {}

    /**
     * @param  array<int, true>  $claimedKeys  Pair keys already used in this suggestMany batch.
     * @return array<string, mixed>|null
     */
    public function suggestionFor(
        BankStatementEntry $entry,
        BankAccount $bankAccount,
        int $businessEntityId,
        ?int $defaultAssetId = null,
        array $claimedKeys = []
    ): ?array {
        if ($this->looksLikeLoanCharge($entry) && $bankAccount->isLoanLedgerAccount()) {
            return null;
        }

        $booked = $this->bookedCounterpart($entry, $bankAccount, $businessEntityId, $claimedKeys);
        if ($booked !== null) {
            return $this->suggestionFromBooked($entry, $bankAccount, $booked, $defaultAssetId);
        }

        $unmatched = $this->unmatchedCounterpartLine($entry, $bankAccount, $businessEntityId, $claimedKeys);
        if ($unmatched === null) {
            return null;
        }

        return $this->suggestionFromUnmatchedLine($entry, $bankAccount, $unmatched, $defaultAssetId);
    }

    public function pairKeyForSuggestion(array $suggestion): ?string
    {
        if (! empty($suggestion['paired_transaction_id'])) {
            return 'tx:'.(int) $suggestion['paired_transaction_id'];
        }

        if (! empty($suggestion['paired_statement_entry_id'])) {
            return 'entry:'.(int) $suggestion['paired_statement_entry_id'];
        }

        return null;
    }

    /**
     * @param  array<int, true>  $claimedKeys
     */
    private function bookedCounterpart(
        BankStatementEntry $entry,
        BankAccount $bankAccount,
        int $businessEntityId,
        array $claimedKeys
    ): ?Transaction {
        $amount = abs((float) $entry->amount);
        $entryDate = $this->asDate($entry->date);
        $accountIds = $this->entityAccountIds($businessEntityId, (int) $bankAccount->id);

        if ($accountIds === []) {
            return null;
        }

        $query = Transaction::query()
            ->where('business_entity_id', $businessEntityId)
            ->where('payment_status', 'paid')
            ->whereIn('bank_account_id', $accountIds)
            ->with(['bankAccount', 'bankStatementEntries']);

        if ($entryDate !== null) {
            $query->whereRaw(
                'COALESCE(paid_at, date) between ? and ?',
                [
                    $entryDate->copy()->subDays(self::WINDOW_DAYS)->toDateString(),
                    $entryDate->copy()->addDays(self::WINDOW_DAYS)->toDateString(),
                ]
            );
        }

        $candidates = $query->orderBy('id')->get()
            ->filter(fn (Transaction $transaction) => $this->amountsMatch($amount, (float) $transaction->amount));

        foreach ($candidates as $transaction) {
            $key = 'tx:'.(int) $transaction->id;
            if (isset($claimedKeys[$key])) {
                continue;
            }

            if ($this->bookedMatchesEntry($entry, $bankAccount, $transaction, $businessEntityId)) {
                return $transaction;
            }
        }

        return null;
    }

    private function bookedMatchesEntry(
        BankStatementEntry $entry,
        BankAccount $bankAccount,
        Transaction $transaction,
        int $businessEntityId
    ): bool {
        $otherAccount = $transaction->bankAccount;
        if ($otherAccount === null || (int) $otherAccount->id === (int) $bankAccount->id) {
            return false;
        }

        if ($bankAccount->isLoanLedgerAccount()) {
            if (! Transaction::isInternalTransfer((string) $transaction->transaction_type)) {
                return false;
            }

            if ($otherAccount->isLoanLedgerAccount()) {
                return false;
            }

            $loanId = $this->resolvedLoanCounterpartId($transaction, $businessEntityId);

            return $loanId === (int) $bankAccount->id
                && $this->cashLinePaysLoan($transaction);
        }

        if ($otherAccount->isLoanLedgerAccount()) {
            return $transaction->transaction_type === 'loan_repayments'
                && $transaction->isLoanLedgerMemoRepayment()
                && (float) $entry->amount < 0
                && $this->cashAccountPaysLoan($bankAccount, $otherAccount, $businessEntityId, $transaction);
        }

        if (! Transaction::isInternalTransfer((string) $transaction->transaction_type)) {
            return false;
        }

        $entryAmount = (float) $entry->amount;
        $otherSigned = $transaction->bankAccountSignedAmount();

        return ($entryAmount < 0 && $otherSigned > 0) || ($entryAmount > 0 && $otherSigned < 0);
    }

    /**
     * @param  array<int, true>  $claimedKeys
     */
    private function unmatchedCounterpartLine(
        BankStatementEntry $entry,
        BankAccount $bankAccount,
        int $businessEntityId,
        array $claimedKeys
    ): ?BankStatementEntry {
        $amount = abs((float) $entry->amount);
        $entryDate = $this->asDate($entry->date);
        $accountIds = $this->entityAccountIds($businessEntityId, (int) $bankAccount->id);

        if ($accountIds === []) {
            return null;
        }

        $query = BankStatementEntry::query()
            ->whereIn('bank_account_id', $accountIds)
            ->whereNull('transaction_id')
            ->with('bankAccount');

        if ($entryDate !== null) {
            $query->whereBetween('date', [
                $entryDate->copy()->subDays(self::WINDOW_DAYS)->toDateString(),
                $entryDate->copy()->addDays(self::WINDOW_DAYS)->toDateString(),
            ]);
        }

        foreach ($query->orderBy('id')->get() as $other) {
            if (! $this->amountsMatch($amount, (float) $other->amount)) {
                continue;
            }

            $key = 'entry:'.(int) $other->id;
            if (isset($claimedKeys[$key])) {
                continue;
            }

            if ($this->unmatchedLinesPair($entry, $bankAccount, $other, $businessEntityId)) {
                return $other;
            }
        }

        return null;
    }

    private function unmatchedLinesPair(
        BankStatementEntry $entry,
        BankAccount $bankAccount,
        BankStatementEntry $other,
        int $businessEntityId
    ): bool {
        $otherAccount = $other->bankAccount;
        if ($otherAccount === null || (int) $otherAccount->id === (int) $bankAccount->id) {
            return false;
        }

        if ($this->looksLikeLoanCharge($entry) || $this->looksLikeLoanCharge($other)) {
            return false;
        }

        if ($bankAccount->isLoanLedgerAccount() || $otherAccount->isLoanLedgerAccount()) {
            $loanAccount = $bankAccount->isLoanLedgerAccount() ? $bankAccount : $otherAccount;
            $cashAccount = $bankAccount->isLoanLedgerAccount() ? $otherAccount : $bankAccount;
            $cashEntry = $bankAccount->isLoanLedgerAccount() ? $other : $entry;
            $loanEntry = $bankAccount->isLoanLedgerAccount() ? $entry : $other;

            if (! $cashAccount->isLoanLedgerAccount()
                && (float) $cashEntry->amount < 0
                && (float) $loanEntry->amount < 0
                && $this->cashAccountPaysLoan($cashAccount, $loanAccount, $businessEntityId, null)
                && ($this->looksLikeTransfer($cashEntry) || $this->looksLikeTransfer($loanEntry) || $cashAccount->isOffsetCashAccount())) {
                return true;
            }

            return false;
        }

        $entryAmount = (float) $entry->amount;
        $otherAmount = (float) $other->amount;

        if (! (($entryAmount < 0 && $otherAmount > 0) || ($entryAmount > 0 && $otherAmount < 0))) {
            return false;
        }

        return $this->looksLikeTransfer($entry) || $this->looksLikeTransfer($other);
    }

    /**
     * @return array<string, mixed>
     */
    private function suggestionFromBooked(
        BankStatementEntry $entry,
        BankAccount $bankAccount,
        Transaction $transaction,
        ?int $defaultAssetId
    ): array {
        $otherAccount = $transaction->bankAccount;
        $label = $otherAccount?->displayLabel() ?: 'the other account';

        if ($bankAccount->isLoanLedgerAccount()) {
            return $this->createSuggestion(
                'loan_repayments',
                'high',
                'Paired with Internal transfer on '.$label,
                $defaultAssetId,
                (int) $transaction->bank_account_id,
                (int) $transaction->id,
                null
            );
        }

        return $this->createSuggestion(
            Transaction::TYPE_INTERNAL_TRANSFER,
            'high',
            'Paired with '.$this->bookedPairLabel($transaction).' on '.$label,
            $defaultAssetId ?? ($transaction->asset_id ? (int) $transaction->asset_id : null),
            (int) $transaction->bank_account_id,
            (int) $transaction->id,
            null
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function suggestionFromUnmatchedLine(
        BankStatementEntry $entry,
        BankAccount $bankAccount,
        BankStatementEntry $other,
        ?int $defaultAssetId
    ): array {
        $otherAccount = $other->bankAccount;
        $label = $otherAccount?->displayLabel() ?: 'the other account';
        $type = $bankAccount->isLoanLedgerAccount()
            ? 'loan_repayments'
            : Transaction::TYPE_INTERNAL_TRANSFER;

        return $this->createSuggestion(
            $type,
            'medium',
            'Matching line on '.$label.' — accept each side separately',
            $defaultAssetId,
            $otherAccount ? (int) $otherAccount->id : null,
            null,
            (int) $other->id
        );
    }

    private function bookedPairLabel(Transaction $transaction): string
    {
        if ($transaction->transaction_type === 'loan_repayments') {
            return 'Loan repayment';
        }

        return 'Internal transfer';
    }

    /**
     * @return array<string, mixed>
     */
    private function createSuggestion(
        string $type,
        string $confidence,
        string $reason,
        ?int $assetId,
        ?int $counterpartBankAccountId,
        ?int $pairedTransactionId,
        ?int $pairedStatementEntryId
    ): array {
        return [
            'action' => 'create_transaction',
            'confidence' => $confidence,
            'reason' => $reason,
            'transaction_id' => null,
            'transaction_type' => $type,
            'chart_account_id' => null,
            'asset_id' => $assetId,
            'invoice_id' => null,
            'invoice_number' => null,
            'allocations' => [],
            'alternates' => [],
            'counterpart_bank_account_id' => $counterpartBankAccountId,
            'paired_transaction_id' => $pairedTransactionId,
            'paired_statement_entry_id' => $pairedStatementEntryId,
        ];
    }

    /**
     * @return list<int>
     */
    private function entityAccountIds(int $businessEntityId, int $excludeAccountId): array
    {
        $linked = BusinessEntityBankAccount::query()
            ->where('business_entity_id', $businessEntityId)
            ->pluck('bank_account_id');

        return BankAccount::query()
            ->where('id', '!=', $excludeAccountId)
            ->where(function ($query) use ($businessEntityId, $linked): void {
                $query->where('business_entity_id', $businessEntityId)
                    ->orWhereIn('id', $linked);
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function cashAccountPaysLoan(
        BankAccount $cashAccount,
        BankAccount $loanAccount,
        int $businessEntityId,
        ?Transaction $loanRepayment
    ): bool {
        if ($cashAccount->isLoanLedgerAccount()) {
            return false;
        }

        if ($loanRepayment !== null && (int) $loanRepayment->bank_account_id === (int) $loanAccount->id) {
            $suggested = $this->loanOffsetGuard->suggestCounterpartBankAccountId(
                $cashAccount,
                $loanRepayment->businessEntity,
                $loanRepayment->asset_id !== null ? (int) $loanRepayment->asset_id : null
            );

            if ($suggested === (int) $loanAccount->id) {
                return true;
            }
        }

        $suggested = $this->loanOffsetGuard->suggestCounterpartBankAccountId(
            $cashAccount,
            $cashAccount->businessEntity ?? $loanAccount->businessEntity,
            null
        );

        if ($suggested === (int) $loanAccount->id) {
            return true;
        }

        return $cashAccount->isOffsetCashAccount()
            || $cashAccount->account_purpose === BankAccount::PURPOSE_GENERAL
            || $cashAccount->account_purpose === BankAccount::PURPOSE_LOAN_REPAYMENT_PAYING;
    }

    private function resolvedLoanCounterpartId(Transaction $transfer, int $businessEntityId): ?int
    {
        if ($transfer->counterpart_bank_account_id !== null) {
            return (int) $transfer->counterpart_bank_account_id;
        }

        if ($transfer->bankAccount === null) {
            return null;
        }

        $entity = $transfer->businessEntity;
        if ($entity === null && $businessEntityId > 0) {
            $transfer->loadMissing('businessEntity');
            $entity = $transfer->businessEntity;
        }

        return $this->loanOffsetGuard->suggestCounterpartBankAccountId(
            $transfer->bankAccount,
            $entity,
            $transfer->asset_id !== null ? (int) $transfer->asset_id : null
        );
    }

    private function cashLinePaysLoan(Transaction $transfer): bool
    {
        return $transfer->bankAccountSignedAmount() < -0.005;
    }

    private function looksLikeLoanCharge(BankStatementEntry $entry): bool
    {
        $description = strtolower((string) ($entry->description ?? ''));

        return (bool) preg_match('/\b(interest|fee|package fee|other fees)\b/', $description);
    }

    private function looksLikeTransfer(BankStatementEntry $entry): bool
    {
        $description = strtolower((string) ($entry->description ?? ''));

        return (bool) preg_match('/\b(transfer|loan repayment|redraw|to loan|from loan|mortgage|tfr|xfer)\b/', $description);
    }

    private function amountsMatch(float $left, float $right): bool
    {
        return abs(abs($left) - abs($right)) <= 0.01;
    }

    private function asDate(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (is_string($value) && $value !== '') {
            try {
                return Carbon::parse($value);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }
}
