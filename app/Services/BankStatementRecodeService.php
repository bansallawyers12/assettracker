<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Transaction;
use App\Support\TransactionGstResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BankStatementRecodeService
{
    public function __construct(
        private BankStatementApplyService $applyService,
        private TransactionPostingService $postingService,
    ) {}

    /**
     * @param  array{chart_of_account_id?: int|null, gst_basis?: string|null, gst_amount?: mixed}  $input
     */
    public function recode(
        BankAccount $bankAccount,
        BusinessEntity $businessEntity,
        Transaction $transaction,
        array $input
    ): Transaction {
        return DB::transaction(function () use ($bankAccount, $businessEntity, $transaction, $input) {
            $locked = Transaction::query()->whereKey($transaction->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing(['bankStatementEntries', 'lines', 'bankAccount']);

            if ((int) $locked->business_entity_id !== (int) $businessEntity->id
                || (int) $locked->bank_account_id !== (int) $bankAccount->id) {
                throw ValidationException::withMessages([
                    'transaction_id' => 'Transaction is not on this bank account.',
                ]);
            }

            if (! $locked->isLinkedToBankStatement()) {
                throw ValidationException::withMessages([
                    'transaction_id' => 'Only a reconciled statement line can be recoded here.',
                ]);
            }

            if ($locked->transaction_type === Transaction::TYPE_INVOICE_PAYMENT) {
                throw ValidationException::withMessages([
                    'transaction_id' => 'Invoice payments keep the invoice GST. Open the invoice to change it.',
                ]);
            }

            if ($locked->isSplit()) {
                throw ValidationException::withMessages([
                    'transaction_id' => 'Split remittances stay on Edit so each allocation can be recoded.',
                ]);
            }

            if (Transaction::isInternalTransfer((string) $locked->transaction_type)
                || $locked->isLoanLedgerMemoRepayment()) {
                throw ValidationException::withMessages([
                    'transaction_id' => 'Transfers and loan repayments keep their type. Use Unmatch to change them.',
                ]);
            }

            $chartAccountId = array_key_exists('chart_of_account_id', $input) && $input['chart_of_account_id'] !== null
                ? (int) $input['chart_of_account_id']
                : ($locked->chart_of_account_id !== null ? (int) $locked->chart_of_account_id : null);

            $chartAccount = null;
            if ($chartAccountId !== null) {
                $chartAccount = ChartOfAccount::query()->find($chartAccountId);
                if ($chartAccount === null || ! $chartAccount->is_active) {
                    throw ValidationException::withMessages([
                        'chart_of_account_id' => 'Select an active chart account.',
                    ]);
                }

                if ($bankAccount->isLoanLedgerAccount()
                    && in_array(trim((string) $chartAccount->account_code), ChartOfAccount::loanStatementExcludedCodes(), true)) {
                    throw ValidationException::withMessages([
                        'chart_of_account_id' => 'Bank/Cash and the loan liability are this statement’s own side.',
                    ]);
                }
            }

            $gstBasis = array_key_exists('gst_basis', $input)
                ? ($input['gst_basis'] !== '' ? $input['gst_basis'] : null)
                : $locked->gst_basis;

            if ($gstBasis === 'exclusive') {
                throw ValidationException::withMessages([
                    'gst_basis' => 'GST exclusive cannot be used while this line is matched to a bank statement. Use Inclusive or Manual (GST included in the bank amount), or Unmatch to change cash.',
                ]);
            }

            $signedAmount = (float) ($locked->bankStatementEntries->first()?->amount ?? $locked->amount);
            $resolvedType = (string) $locked->transaction_type;
            if ($chartAccount !== null && ! $bankAccount->isLoanLedgerAccount()) {
                $resolvedType = $this->applyService->mapTransactionType($chartAccount, $signedAmount);
            } elseif ($chartAccount !== null && $bankAccount->isLoanLedgerAccount()
                && ! in_array($resolvedType, Transaction::loanEconomicTypes(), true)) {
                $resolvedType = $this->applyService->mapTransactionType($chartAccount, $signedAmount);
            }

            if (! Transaction::isAllowedOnBankAccount($bankAccount, $resolvedType, $locked->transaction_type)) {
                throw ValidationException::withMessages([
                    'chart_of_account_id' => Transaction::bankAccountTypeRestrictionMessage($bankAccount),
                ]);
            }

            $direction = Transaction::directionFromType($resolvedType, $signedAmount);
            $gstResolved = TransactionGstResolver::resolve(
                abs((float) $locked->amount),
                is_string($gstBasis) ? $gstBasis : null,
                $input['gst_amount'] ?? $locked->gst_amount,
                $direction
            );

            $locked->fill([
                'chart_of_account_id' => $chartAccountId,
                'transaction_type' => $resolvedType,
                'gst_amount' => $gstResolved['gst_amount'],
                'gst_basis' => $gstResolved['gst_basis'],
                'gst_status' => $gstResolved['gst_status'],
            ]);
            $locked->save();

            $this->postingService->post($locked->fresh(['lines', 'bankStatementEntries']));

            return $locked->fresh(['lines', 'bankStatementEntries']);
        });
    }
}
