<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\BankStatementEntry;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Support\ChartAccountTransactionTypeMapper;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BankStatementApplyService
{
    public function __construct(
        private TransactionPostingService $postingService,
        private InvoicePaymentService $invoicePaymentService,
        private BankStatementCodingMemory $codingMemory,
        private DocumentUploadService $documentUploadService,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $matches
     * @return array{matchedExisting: int, transactionsCreated: int, invoicesMatched: int, skipped: int}
     */
    public function apply(BankAccount $bankAccount, BusinessEntity $businessEntity, array $matches): array
    {
        return DB::transaction(function () use ($bankAccount, $businessEntity, $matches) {
            $matchedExisting = 0;
            $created = 0;
            $invoicesMatched = 0;
            $skipped = 0;
            $claimedTransactionIds = [];

            foreach ($matches as $match) {
                $transactionId = ! empty($match['transaction_id']) ? (int) $match['transaction_id'] : null;
                $invoiceId = ! empty($match['invoice_id']) ? (int) $match['invoice_id'] : null;
                $allocations = $this->normalizeMatchAllocations($match['allocations'] ?? null);
                $hasInvoiceMatch = $invoiceId !== null || $allocations !== [];
                $chartAccountId = ! empty($match['chart_account_id']) ? (int) $match['chart_account_id'] : null;
                $transactionType = ! empty($match['transaction_type']) ? (string) $match['transaction_type'] : null;
                $assetId = ! empty($match['asset_id']) ? (int) $match['asset_id'] : null;
                $action = ! empty($match['action']) ? (string) $match['action'] : null;

                if ($transactionId === null && ! $hasInvoiceMatch && $chartAccountId === null && $transactionType === null) {
                    $skipped++;

                    continue;
                }

                if ($transactionId !== null && ($hasInvoiceMatch || $chartAccountId !== null || $transactionType !== null)) {
                    throw ValidationException::withMessages([
                        'matches' => 'Choose either an existing transaction, an invoice, or a create action for each line, not more than one.',
                    ]);
                }

                if ($hasInvoiceMatch && ($chartAccountId !== null || $transactionType !== null)) {
                    throw ValidationException::withMessages([
                        'matches' => 'Choose either an invoice or a create action for each line, not both.',
                    ]);
                }

                if ($action === 'match_transaction' && $transactionId === null) {
                    throw ValidationException::withMessages([
                        'matches' => 'Match action requires a transaction id.',
                    ]);
                }

                if ($action === 'match_invoice' && ! $hasInvoiceMatch) {
                    throw ValidationException::withMessages([
                        'matches' => 'Invoice match requires an invoice id or allocations.',
                    ]);
                }

                if ($transactionType !== null && ! array_key_exists($transactionType, Transaction::allTypes())) {
                    throw ValidationException::withMessages([
                        'matches' => "Unknown transaction type [{$transactionType}].",
                    ]);
                }

                $chartAccount = null;
                if ($chartAccountId !== null) {
                    $chartAccount = ChartOfAccount::query()->find($chartAccountId);
                    if ($chartAccount === null || ! $chartAccount->is_active) {
                        throw ValidationException::withMessages([
                            'matches' => 'Select an active chart account.',
                        ]);
                    }

                    if ($bankAccount->isLoanLedgerAccount()) {
                        $this->assertLoanStatementChartAccount($chartAccount);
                    }
                }

                if ($transactionType !== null
                    && ! Transaction::isAllowedOnBankAccount($bankAccount, $transactionType)) {
                    throw ValidationException::withMessages([
                        'matches' => Transaction::bankAccountTypeRestrictionMessage($bankAccount),
                    ]);
                }

                if ($transactionId !== null && isset($claimedTransactionIds[$transactionId])) {
                    throw ValidationException::withMessages([
                        'matches' => "Transaction #{$transactionId} is selected for more than one statement line.",
                    ]);
                }

                $entryId = (int) $match['bank_entry_id'];
                $bankEntry = BankStatementEntry::query()
                    ->where('id', $entryId)
                    ->lockForUpdate()
                    ->first();

                if (! $bankEntry || (int) $bankEntry->bank_account_id !== (int) $bankAccount->id) {
                    throw ValidationException::withMessages([
                        'matches' => "Statement line #{$entryId} is not available on this account.",
                    ]);
                }

                if ($bankEntry->transaction_id !== null) {
                    throw ValidationException::withMessages([
                        'matches' => "Statement line #{$entryId} is already matched.",
                    ]);
                }

                $this->persistStatementLineNotes($bankEntry, $match);

                if ($transactionId !== null) {
                    $this->matchExisting(
                        $bankEntry,
                        $bankAccount,
                        $businessEntity,
                        $transactionId
                    );
                    $this->copyStatementNotesToLinkedTransaction($bankEntry);
                    $this->attachPendingStatementDocuments($bankEntry);
                    $claimedTransactionIds[$transactionId] = true;
                    $matchedExisting++;

                    continue;
                }

                if ($hasInvoiceMatch) {
                    $this->matchInvoice(
                        $bankEntry,
                        $bankAccount,
                        $businessEntity,
                        $invoiceId,
                        $allocations
                    );
                    $this->copyStatementNotesToLinkedTransaction($bankEntry);
                    $this->attachPendingStatementDocuments($bankEntry);
                    $invoicesMatched++;

                    continue;
                }

                $resolvedType = $transactionType;
                if ($chartAccount !== null) {
                    if ($resolvedType === null) {
                        $resolvedType = $this->mapTransactionType(
                            $chartAccount,
                            (float) $bankEntry->amount
                        );
                    } elseif (! $bankAccount->isLoanLedgerAccount()
                        && ! Transaction::isInternalTransfer($resolvedType)) {
                        // A cash coding line can carry a keyword type with a different account chosen.
                        $dedicated = ChartAccountTransactionTypeMapper::statementDedicatedType(
                            $chartAccount,
                            (float) $bankEntry->amount
                        );
                        if ($dedicated !== null
                            && Transaction::directionFromType($dedicated) === Transaction::directionFromType($resolvedType)) {
                            $resolvedType = $dedicated;
                        }
                    }
                }

                if ($resolvedType === null) {
                    throw ValidationException::withMessages([
                        'matches' => "Statement line #{$entryId} has no create type.",
                    ]);
                }

                app(LoanOffsetTransactionGuard::class)->assertAllowed(
                    $bankAccount,
                    $resolvedType,
                    $businessEntity,
                    ! empty($match['counterpart_bank_account_id'])
                        ? (int) $match['counterpart_bank_account_id']
                        : null,
                    requireCounterpart: false,
                    assetId: $assetId
                );

                $counterpartId = null;
                $transferGroupId = null;
                if ($resolvedType === Transaction::TYPE_INTERNAL_TRANSFER) {
                    $guard = app(LoanOffsetTransactionGuard::class);
                    $counterpartId = ! empty($match['counterpart_bank_account_id'])
                        ? (int) $match['counterpart_bank_account_id']
                        : $guard->suggestCounterpartBankAccountId($bankAccount, $businessEntity, $assetId);
                    $transferGroupId = $this->existingTransferGroupId(
                        $businessEntity,
                        $counterpartId,
                        (float) $bankEntry->amount,
                        $bankEntry->date
                    ) ?? (string) Str::uuid();
                }

                $comments = filled($bankEntry->notes) ? (string) $bankEntry->notes : null;

                $transaction = Transaction::create([
                    'business_entity_id' => $businessEntity->id,
                    'bank_account_id' => $bankAccount->id,
                    'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
                    'counterpart_bank_account_id' => $counterpartId,
                    'transfer_group_id' => $transferGroupId,
                    'chart_of_account_id' => $chartAccountId,
                    'asset_id' => $assetId,
                    'date' => $bankEntry->date,
                    'amount' => abs((float) $bankEntry->amount),
                    'description' => $bankEntry->description,
                    'transaction_type' => $resolvedType,
                    'payment_status' => 'paid',
                    'paid_at' => $bankEntry->date,
                    'gst_amount' => null,
                    'gst_status' => 'gst_free',
                    'gst_basis' => null,
                    'subject_to_bas' => (bool) ($match['subject_to_bas'] ?? false),
                    'is_flagged' => (bool) ($match['is_flagged'] ?? false) || (bool) $bankEntry->discuss_with_accountant,
                    'comments' => $comments,
                ]);

                $bankEntry->update(['transaction_id' => $transaction->id]);
                $this->copyStatementNotesToLinkedTransaction($bankEntry);
                $this->attachPendingStatementDocuments($bankEntry);
                $this->postAfterStatementLinked($transaction);
                $this->codingMemory->remember($bankAccount, $businessEntity, $bankEntry, $transaction);
                if (! empty($match['save_as_rule'])) {
                    $this->codingMemory->saveRuleFromCreate($bankAccount, $businessEntity, $bankEntry, $transaction);
                }
                $created++;
            }

            if ($matchedExisting === 0 && $created === 0 && $invoicesMatched === 0) {
                throw ValidationException::withMessages([
                    'matches' => 'No matches were applied. Choose an existing transaction, invoice, or create type for at least one line.',
                ]);
            }

            return [
                'matchedExisting' => $matchedExisting,
                'transactionsCreated' => $created,
                'invoicesMatched' => $invoicesMatched,
                'skipped' => $skipped,
            ];
        });
    }

    private function matchExisting(
        BankStatementEntry $bankEntry,
        BankAccount $bankAccount,
        BusinessEntity $businessEntity,
        int $transactionId
    ): void {
        $transaction = Transaction::query()
            ->whereKey($transactionId)
            ->lockForUpdate()
            ->first();

        if (! $transaction || (int) $transaction->business_entity_id !== (int) $businessEntity->id) {
            throw ValidationException::withMessages([
                'matches' => 'Selected transaction does not belong to the booking entity.',
            ]);
        }

        if ($transaction->bank_account_id !== null
            && (int) $transaction->bank_account_id !== (int) $bankAccount->id) {
            throw ValidationException::withMessages([
                'matches' => 'Selected transaction belongs to a different bank account.',
            ]);
        }

        if ($transaction->bankStatementEntries()->exists()) {
            throw ValidationException::withMessages([
                'matches' => 'Selected transaction is already matched to a statement line.',
            ]);
        }

        $this->assertEntryMatchesTransaction($bankEntry, $transaction);

        $updates = [];
        if ($transaction->bank_account_id === null) {
            $updates['bank_account_id'] = $bankAccount->id;
            $updates['payment_channel'] = Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT;
        }
        if (! $transaction->postsToLedger()) {
            $updates['payment_status'] = Transaction::PAYMENT_STATUS_PAID;
            $updates['paid_at'] = $bankEntry->date;
        }

        if ($updates !== []) {
            $transaction->update($updates);
        }

        $bankEntry->update(['transaction_id' => $transaction->id]);
        $this->postAfterStatementLinked($transaction);
    }

    /**
     * @param  list<array{invoice_id: int, amount: float}>  $allocations
     */
    private function matchInvoice(
        BankStatementEntry $bankEntry,
        BankAccount $bankAccount,
        BusinessEntity $businessEntity,
        ?int $invoiceId,
        array $allocations = []
    ): void {
        if ($bankAccount->isLoanLedgerAccount()) {
            throw ValidationException::withMessages([
                'matches' => 'Invoice matching is not available on loan activity accounts.',
            ]);
        }

        if ($allocations === []) {
            if ($invoiceId === null) {
                throw ValidationException::withMessages([
                    'matches' => 'Invoice match requires an invoice id or allocations.',
                ]);
            }

            $invoice = Invoice::query()
                ->whereKey($invoiceId)
                ->lockForUpdate()
                ->first();

            if (! $invoice || (int) $invoice->business_entity_id !== (int) $businessEntity->id) {
                throw ValidationException::withMessages([
                    'matches' => 'Selected invoice does not belong to the booking entity.',
                ]);
            }

            $this->invoicePaymentService->recordFromStatementEntry(
                $businessEntity,
                $invoice,
                $bankAccount,
                $bankEntry
            );

            return;
        }

        if ($invoiceId !== null
            && ! collect($allocations)->contains(fn (array $row) => (int) $row['invoice_id'] === $invoiceId)) {
            throw ValidationException::withMessages([
                'matches' => 'Invoice id must be included in the allocation split.',
            ]);
        }

        $this->invoicePaymentService->recordAllocatedFromStatementEntry(
            $businessEntity,
            $bankAccount,
            $bankEntry,
            $allocations
        );
    }

    /**
     * @return list<array{invoice_id: int, amount: float}>
     */
    private function normalizeMatchAllocations(mixed $allocations): array
    {
        if (! is_array($allocations) || $allocations === []) {
            return [];
        }

        $normalized = [];
        foreach ($allocations as $row) {
            if (! is_array($row)) {
                continue;
            }

            $invoiceId = (int) ($row['invoice_id'] ?? 0);
            $amount = round((float) ($row['amount'] ?? 0), 2);
            if ($invoiceId <= 0 || $amount <= 0) {
                continue;
            }

            $normalized[] = [
                'invoice_id' => $invoiceId,
                'amount' => $amount,
            ];
        }

        return $normalized;
    }

    private function postAfterStatementLinked(Transaction $transaction): void
    {
        $transaction->unsetRelation('bankStatementEntries');
        $this->postingService->post($transaction);
    }

    public function assertEntryMatchesTransaction(BankStatementEntry $bankEntry, Transaction $transaction): void
    {
        $entryAmount = abs((float) $bankEntry->amount);
        $transactionAmount = abs((float) $transaction->amount);

        if (abs($entryAmount - $transactionAmount) > BankStatementMatchSuggester::AMOUNT_TOLERANCE) {
            throw ValidationException::withMessages([
                'matches' => 'Statement line amount does not match the selected transaction.',
            ]);
        }

        $entryIsIncome = (float) $bankEntry->amount >= 0;

        if (Transaction::isInternalTransfer((string) $transaction->transaction_type)) {
            // Direction follows the statement line for transfers.
            return;
        }

        $transactionIsIncome = Transaction::directionFromType((string) $transaction->transaction_type) === 'income';

        if ($entryIsIncome !== $transactionIsIncome) {
            throw ValidationException::withMessages([
                'matches' => 'Statement line direction does not match the selected transaction.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $match
     */
    private function persistStatementLineNotes(BankStatementEntry $bankEntry, array $match): void
    {
        $note = isset($match['comments']) ? trim((string) $match['comments']) : '';
        if ($note !== '') {
            $bankEntry->notes = $note;
        }

        if (! empty($match['is_flagged'])) {
            $bankEntry->discuss_with_accountant = true;
        }

        if ($bankEntry->isDirty(['notes', 'discuss_with_accountant'])) {
            $bankEntry->save();
        }
    }

    private function attachPendingStatementDocuments(BankStatementEntry $bankEntry): void
    {
        $bankEntry->refresh();
        if ($bankEntry->transaction_id === null) {
            return;
        }

        $transaction = Transaction::query()->find($bankEntry->transaction_id);
        if ($transaction === null) {
            return;
        }

        $this->documentUploadService->transferStatementEntryDocumentsToTransaction($bankEntry, $transaction);
    }

    private function copyStatementNotesToLinkedTransaction(BankStatementEntry $bankEntry): void
    {
        $bankEntry->refresh();
        if ($bankEntry->transaction_id === null) {
            return;
        }

        $transaction = Transaction::query()->find($bankEntry->transaction_id);
        if ($transaction === null) {
            return;
        }

        $updates = [];
        if (filled($bankEntry->notes) && blank($transaction->comments)) {
            $updates['comments'] = (string) $bankEntry->notes;
        }
        if ($bankEntry->discuss_with_accountant && ! $transaction->is_flagged) {
            $updates['is_flagged'] = true;
        }

        if ($updates !== []) {
            $transaction->update($updates);
        }
    }

    private function existingTransferGroupId(
        BusinessEntity $businessEntity,
        ?int $counterpartId,
        float $statementAmount,
        mixed $date
    ): ?string {
        if ($counterpartId === null) {
            return null;
        }

        $entryDate = $date instanceof \DateTimeInterface
            ? Carbon::instance(\DateTimeImmutable::createFromInterface($date))
            : (is_string($date) && $date !== '' ? Carbon::parse($date) : null);

        $query = Transaction::query()
            ->where('business_entity_id', $businessEntity->id)
            ->where('bank_account_id', $counterpartId)
            ->where('transaction_type', Transaction::TYPE_INTERNAL_TRANSFER)
            ->where('payment_status', 'paid')
            ->whereNotNull('transfer_group_id')
            ->with('bankStatementEntries');

        if ($entryDate !== null) {
            $query->whereRaw(
                'COALESCE(paid_at, date) between ? and ?',
                [
                    $entryDate->copy()->subDays(7)->toDateString(),
                    $entryDate->copy()->addDays(7)->toDateString(),
                ]
            );
        }

        foreach ($query->orderBy('id')->get() as $candidate) {
            if (abs(abs((float) $candidate->amount) - abs($statementAmount)) > 0.01) {
                continue;
            }

            $signed = $candidate->bankAccountSignedAmount();
            $opposite = ($statementAmount < 0 && $signed > 0) || ($statementAmount > 0 && $signed < 0);
            if ($opposite) {
                return (string) $candidate->transfer_group_id;
            }
        }

        return null;
    }

    /**
     * Bank/Cash and the loan liability are the statement account, not the coded other side.
     */
    private function assertLoanStatementChartAccount(ChartOfAccount $chartAccount): void
    {
        if (in_array(trim((string) $chartAccount->account_code), ChartOfAccount::loanStatementExcludedCodes(), true)) {
            throw ValidationException::withMessages([
                'matches' => 'Bank/Cash and the loan liability are this statement’s own side. Choose the other chart account, or use Loan Repayment and an offset Internal transfer when cash moved.',
            ]);
        }
    }

    public function mapTransactionType(ChartOfAccount $chartAccount, float $amount): string
    {
        $isIncome = $amount >= 0;
        if ((string) $chartAccount->account_code === '2500') {
            return $isIncome ? 'director_loan_in' : 'director_loan_out';
        }

        if (ChartAccountTransactionTypeMapper::isGstClearingAccount($chartAccount)) {
            return ChartAccountTransactionTypeMapper::typeFor($chartAccount, $isIncome ? 'income' : 'expense');
        }

        if (trim((string) $chartAccount->account_code) === '0510') {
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
            default => $isIncome ? 'sales_revenue' : 'cogs',
        };
    }
}
