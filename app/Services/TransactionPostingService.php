<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Transaction;
use App\Models\TransactionLine;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Posts transaction journals for entity P&L/BS.
 *
 * Same-entity pay with bank_account channel (or person paid_by): one booking
 * journal on the booker (TXN-########) using cash ↔ income/expense.
 *
 * Same-entity pay with director_funds or cash channel: funding side is
 * director/entity loan (2500) ↔ income/expense (not company bank cash).
 *
 * Cross-entity pay (paid_by = be:{other}): two journals —
 *   1) Booking entity: income/expense ↔ director/entity loan (2500), not cash
 *   2) Payer entity: cash ↔ director/entity loan (TXN-########-PAY)
 *
 * Loan ledger accounts are not cash. Operating journals on a loan account, including
 * chart-account creates, fund from long-term loans (4000), never Bank/Cash.
 * loan_interest/loan_fees capitalise to 4000; asset_purchase debits property (1500).
 * loan_repayments on the loan account do not post when no other chart account is chosen
 * (cash left via offset). A different chart account on that type posts against 4000.
 * director_loan_in/out on the loan account post 4000 ↔ 2500 (not 1100).
 * Offset↔loan internal_transfer posts on the cash/offset side only (1100 ↔ 4000).
 * Cash↔cash internal transfers remain a wash (no journal).
 *
 * Unpaid transactions are unposted (obligation only; no cash movement yet).
 * Property reports still filter transactions by asset_id separately.
 *
 * Cash (1100), director loan (2500), long-term loans (4000), and the GST accounts are created
 * when missing so a journal never posts short of a line, and an unbalanced set of lines is
 * never saved — reports read balanced journals only, so it would vanish from both statements.
 */
class TransactionPostingService
{
    public function __construct(
        private LoanOffsetTransactionGuard $loanOffsetGuard,
        private LedgerLockService $ledgerLock,
    ) {}

    public function post(Transaction $transaction): ?JournalEntry
    {
        // Draft and unpaid transactions represent obligations only — no cash movement to post yet.
        if (! $transaction->postsToLedger()) {
            $this->unpost($transaction);

            return null;
        }

        $this->ledgerLock->assertTransactionPostingAllowed($transaction);

        $transaction->loadMissing(['bankAccount', 'counterpartBankAccount', 'lines', 'businessEntity']);

        // Imports attach the statement after Transaction::create; always reload for transfer direction.
        if (Transaction::isInternalTransfer((string) $transaction->transaction_type)) {
            $transaction->unsetRelation('bankStatementEntries');
            $transaction->load('bankStatementEntries');
        } else {
            $transaction->loadMissing('bankStatementEntries');
        }

        // Loan-account repayments are loan activity only — Bank/Cash moves on the offset transfer.
        if ($this->isLoanLedgerRepayment($transaction)) {
            $this->unpost($transaction);

            return null;
        }

        return DB::transaction(function () use ($transaction) {
            $bookerEntry = $this->postBookingEntityJournal($transaction);

            // Never leave a payer cash journal without a matching booking entry.
            if ($bookerEntry === null) {
                $this->deletePayerJournalIfExists($transaction);

                return null;
            }

            $this->postPayerEntityBankJournal($transaction);

            return $bookerEntry;
        });
    }

    public function unpost(Transaction $transaction): void
    {
        $this->ledgerLock->assertTransactionUnpostAllowed($transaction);

        DB::transaction(function () use ($transaction) {
            $entries = JournalEntry::query()
                ->where('source_type', Transaction::class)
                ->where('source_id', $transaction->id)
                ->get();

            foreach ($entries as $existing) {
                $existing->journalLines()->delete();
                $existing->delete();
            }

            $this->deletePayerJournalIfExists($transaction);
        });
    }

    /**
     * Offset/cash → loan: Dr 4000 / Cr 1100 (or reverse on redraw). Loan side and cash↔cash: no journal.
     *
     * @return list<array{account_id: int, debit: float, credit: float, description: ?string}>
     */
    private function buildLoanOffsetTransferLines(Transaction $transaction): array
    {
        $bank = $transaction->bankAccount;
        if ($bank === null || $bank->isLoanLedgerAccount()) {
            return [];
        }

        $loanCounterpart = $this->resolvedLoanCounterpart($transaction);
        $isOffset = $this->loanOffsetGuard->isOffsetAccount($bank, $transaction->businessEntity);

        // Offset internal transfers are cash↔loan even when import omitted counterpart.
        if ($loanCounterpart === null && ! $isOffset) {
            return [];
        }

        $accounts = $this->resolveGlAccounts();
        $amount = round(abs((float) $transaction->amount), 2);
        if ($amount <= 0) {
            return [];
        }

        if ($this->internalTransferLeavesCashAccount($transaction)) {
            return [
                $this->line($accounts['long_term_loans']->id, $amount, 0, 'Loan repayment from offset'),
                $this->line($accounts['cash']->id, 0, $amount, 'Cash paid to loan'),
            ];
        }

        return [
            $this->line($accounts['cash']->id, $amount, 0, 'Cash received from loan'),
            $this->line($accounts['long_term_loans']->id, 0, $amount, 'Loan redraw to offset'),
        ];
    }

    private function resolvedLoanCounterpart(Transaction $transaction): ?BankAccount
    {
        $counterpart = $transaction->counterpartBankAccount;
        if ($counterpart === null && $transaction->counterpart_bank_account_id) {
            $counterpart = BankAccount::query()->find($transaction->counterpart_bank_account_id);
        }

        if ($counterpart?->isLoanLedgerAccount()) {
            return $counterpart;
        }

        $bank = $transaction->bankAccount;
        if ($bank === null) {
            return null;
        }

        $suggestedId = $this->loanOffsetGuard->suggestCounterpartBankAccountId(
            $bank,
            $transaction->businessEntity,
            $transaction->asset_id !== null ? (int) $transaction->asset_id : null
        );

        if ($suggestedId === null) {
            return null;
        }

        $suggested = BankAccount::query()->find($suggestedId);

        return $suggested?->isLoanLedgerAccount() ? $suggested : null;
    }

    private function internalTransferLeavesCashAccount(Transaction $transaction): bool
    {
        // Imports store abs(amount). Linked statement sign wins; otherwise type defaults to leaving cash.
        return $transaction->bankAccountSignedAmount() < 0;
    }

    /**
     * Memo repayment on the loan ledger: no journal here, the offset transfer posts cash.
     */
    private function isLoanLedgerRepayment(Transaction $transaction): bool
    {
        return $transaction->isLoanLedgerMemoRepayment();
    }

    private function deletePayerJournalIfExists(Transaction $transaction): void
    {
        $orphan = JournalEntry::query()
            ->where('reference_number', $this->payerJournalReference($transaction))
            ->first();

        if ($orphan) {
            $orphan->journalLines()->delete();
            $orphan->delete();
        }
    }

    private function postBookingEntityJournal(Transaction $transaction): ?JournalEntry
    {
        $existing = JournalEntry::query()
            ->where('source_type', Transaction::class)
            ->where('source_id', $transaction->id)
            ->where('business_entity_id', $transaction->business_entity_id)
            ->first();

        if ($existing) {
            $existing->journalLines()->delete();
        } else {
            $existing = new JournalEntry;
        }

        $entry = $existing;
        $entry->business_entity_id = $transaction->business_entity_id;
        $entry->entry_date = $this->journalEntryDateFor($transaction);
        $entry->reference_number = $entry->reference_number ?: $this->bookingJournalReference($transaction);
        $entry->description = $transaction->description ?? 'Auto-posted from Transaction #'.$transaction->id;
        $entry->is_posted = true;
        $entry->created_by = $transaction->businessEntity?->user_id ?? Auth::id();
        $entry->source_type = Transaction::class;
        $entry->source_id = $transaction->id;

        $lines = $this->buildBookingEntityLines($transaction);

        if (empty($lines)) {
            if ($entry->exists) {
                $entry->delete();
            }

            return null;
        }

        if (! $this->persistJournalEntry($entry, $lines, $transaction)) {
            return null;
        }

        return $entry;
    }

    private function postPayerEntityBankJournal(Transaction $transaction): ?JournalEntry
    {
        $payerEntityId = $this->payerEntityIdFromPaidBy($transaction);
        $ref = $this->payerJournalReference($transaction);

        if ($payerEntityId === null) {
            $this->deletePayerJournalIfExists($transaction);

            return null;
        }

        $existing = JournalEntry::query()->where('reference_number', $ref)->first();
        if ($existing) {
            $existing->journalLines()->delete();
        } else {
            $existing = new JournalEntry;
        }

        $lines = $this->buildPayerEntityBankLines($transaction);
        if (empty($lines)) {
            if ($existing->exists) {
                $existing->delete();
            }

            return null;
        }

        $entry = $existing;
        $entry->business_entity_id = $payerEntityId;
        $entry->entry_date = $this->journalEntryDateFor($transaction);
        $entry->reference_number = $ref;
        $entry->description = ($transaction->description ?? 'Cross-entity cash movement')
            .' (Transaction #'.$transaction->id.')';
        $entry->is_posted = true;
        $entry->created_by = $transaction->businessEntity?->user_id ?? Auth::id();
        $entry->source_type = Transaction::class;
        $entry->source_id = $transaction->id;

        if (! $this->persistJournalEntry($entry, $lines, $transaction)) {
            return null;
        }

        return $entry;
    }

    /**
     * Reports only read balanced, posted journals, so an out-of-balance entry would silently
     * disappear from the P&L and balance sheet. Refuse it instead and leave no partial row.
     *
     * @param  list<array{account_id: int, debit: float, credit: float, description: ?string}>  $lines
     */
    private function persistJournalEntry(JournalEntry $entry, array $lines, Transaction $transaction): bool
    {
        $totalDebit = 0.0;
        $totalCredit = 0.0;
        foreach ($lines as $line) {
            $totalDebit += $line['debit'];
            $totalCredit += $line['credit'];
        }

        if (abs($totalDebit - $totalCredit) > 0.005) {
            Log::error('TransactionPostingService: refusing to persist an unbalanced journal', [
                'transaction_id' => $transaction->id,
                'transaction_type' => $transaction->transaction_type,
                'business_entity' => $entry->business_entity_id,
                'total_debit' => round($totalDebit, 2),
                'total_credit' => round($totalCredit, 2),
            ]);

            if ($entry->exists) {
                $entry->journalLines()->delete();
                $entry->delete();
            }

            return false;
        }

        $entry->total_debit = $totalDebit;
        $entry->total_credit = $totalCredit;
        $entry->save();

        foreach ($lines as $line) {
            JournalLine::create([
                'journal_entry_id' => $entry->id,
                'chart_of_account_id' => $line['account_id'],
                'debit_amount' => $line['debit'],
                'credit_amount' => $line['credit'],
                'description' => $line['description'] ?? null,
                'reference' => 'TXN:'.$transaction->id,
                'tracking_category_id' => $transaction->tracking_category_id,
                'tracking_sub_category_id' => $transaction->tracking_sub_category_id,
            ]);
        }

        return true;
    }

    private function journalEntryDateFor(Transaction $transaction): \DateTimeInterface|string|null
    {
        return $transaction->paid_at ?? $transaction->date;
    }

    private function bookingJournalReference(Transaction $transaction): string
    {
        return 'TXN-'.Str::padLeft((string) $transaction->id, 8, '0');
    }

    private function payerJournalReference(Transaction $transaction): string
    {
        return $this->bookingJournalReference($transaction).'-PAY';
    }

    private function payerEntityIdFromPaidBy(Transaction $transaction): ?int
    {
        if (! preg_match('/^be:(\d+)$/', (string) $transaction->paid_by, $m)) {
            return null;
        }

        $payerId = (int) $m[1];
        $bookerId = (int) $transaction->business_entity_id;

        return $payerId !== $bookerId ? $payerId : null;
    }

    /**
     * Funding / cash-movement side for operating (non-director-loan-type) journals.
     *
     * Priority: cross-entity paid_by → director loan; director_funds/cash channel →
     * director loan; any operating line on a loan ledger → long-term loans (no cash),
     * which covers interest, fees, asset purchase, and chart-account creates;
     * loan_repayments on a loan ledger with no other chart account → none
     * (offset internal_transfer posts 1100↔4000);
     * otherwise bank cash.
     *
     * @param  array{cash: ChartOfAccount, director_loan: ChartOfAccount, long_term_loans: ChartOfAccount, gst_payable: ChartOfAccount, gst_receivable: ChartOfAccount}  $accounts
     * @param  'income'|'expense'  $direction
     * @return array{account_id: int, debit: float, credit: float, description: ?string}|null
     */
    private function fundingSideLine(
        Transaction $transaction,
        array $accounts,
        float $amountGross,
        string $direction
    ): ?array {
        if ($this->isLoanLedgerRepayment($transaction)) {
            return null;
        }

        $useIntercompany = $this->payerEntityIdFromPaidBy($transaction) !== null;
        $useDirectorFunds = ! $useIntercompany
            && $this->shouldFundOperatingSideViaDirectorLoan($transaction);
        $useLoanLiability = ! $useIntercompany
            && ! $useDirectorFunds
            && $transaction->bankAccount?->isLoanLedgerAccount();

        if ($direction === 'income') {
            if ($useIntercompany) {
                return $this->line($accounts['director_loan']->id, $amountGross, 0, 'Intercompany receivable');
            }
            if ($useDirectorFunds) {
                return $this->line($accounts['director_loan']->id, $amountGross, 0, 'Director funds receivable');
            }
            if ($useLoanLiability) {
                return $this->line($accounts['long_term_loans']->id, $amountGross, 0, 'Loan liability reduced');
            }

            return $this->line($accounts['cash']->id, $amountGross, 0, 'Cash received');
        }

        if ($useIntercompany) {
            return $this->line($accounts['director_loan']->id, 0, $amountGross, 'Intercompany payable');
        }
        if ($useDirectorFunds) {
            return $this->line($accounts['director_loan']->id, 0, $amountGross, 'Director funds payable');
        }
        if ($useLoanLiability) {
            return $this->line($accounts['long_term_loans']->id, 0, $amountGross, 'Capitalised to loan');
        }

        return $this->line($accounts['cash']->id, 0, $amountGross, 'Cash paid');
    }

    /**
     * Operating P&L funding via director loan (2500) instead of company cash GL.
     * director_funds/cash channels, plus paid rows with no bank still marked bank_account
     * (inconsistent legacy). external_third_party left on cash until product defines it.
     */
    private function shouldFundOperatingSideViaDirectorLoan(Transaction $transaction): bool
    {
        if (Transaction::usesDirectorLoanFundingChannel($transaction->payment_channel)) {
            return true;
        }

        return $transaction->bank_account_id === null
            && $transaction->payment_channel === Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT;
    }

    private function buildBookingEntityLines(Transaction $transaction): array
    {
        if (Transaction::isInternalTransfer((string) $transaction->transaction_type)) {
            return $this->buildLoanOffsetTransferLines($transaction);
        }

        if ($transaction->isSplit()) {
            return $this->buildSplitBookingEntityLines($transaction);
        }

        return $this->buildSingleBookingEntityLines($transaction);
    }

    private function buildSingleBookingEntityLines(Transaction $transaction): array
    {
        $parts = $transaction->cashParts();
        $amountGross = $parts['cash'];
        $gstAmount = $parts['gst'];
        $amountNet = $parts['net'];

        $accounts = $this->resolveGlAccounts();

        if ($this->shouldUseDirectorLoanBookingLines($transaction)) {
            return $this->buildDirectorLoanBookingLines($transaction, $accounts, $amountGross);
        }

        $mapping = $this->counterAccountMapping();
        $counterAccount = $mapping[$transaction->transaction_type] ?? null;

        if ($transaction->chart_of_account_id) {
            $override = ChartOfAccount::query()->find($transaction->chart_of_account_id);
            if ($override && $this->chartOverrideCompatibleWithMappedAccount($counterAccount, $override)) {
                $counterAccount = $override;
            } elseif ($override) {
                Log::warning('TransactionPostingService: ignoring chart_of_account_id override that flips P&L/BS class', [
                    'transaction_id' => $transaction->id,
                    'transaction_type' => $transaction->transaction_type,
                    'mapped_account_id' => $counterAccount?->id,
                    'mapped_account_type' => $counterAccount?->account_type,
                    'override_account_id' => $override->id,
                    'override_account_type' => $override->account_type,
                ]);
            }
        }

        if (! $counterAccount) {
            Log::warning('TransactionPostingService: required GL accounts not found for transaction', [
                'transaction_id' => $transaction->id,
                'transaction_type' => $transaction->transaction_type,
                'business_entity' => $transaction->business_entity_id,
                'missing_counter' => true,
            ]);

            return [];
        }

        $incomeTypes = array_keys(Transaction::$incomeTypes);
        $lines = [];

        if (in_array($transaction->transaction_type, $incomeTypes, true)) {
            $funding = $this->fundingSideLine($transaction, $accounts, $amountGross, 'income');
            if ($funding === null) {
                return [];
            }
            $lines[] = $funding;
            $counterLabel = $transaction->transaction_type === Transaction::TYPE_INVOICE_PAYMENT
                ? 'Clear accounts receivable'
                : 'Income';
            $lines[] = $this->line($counterAccount->id, 0, $amountNet, $counterLabel);
            if ($gstAmount > 0) {
                $lines[] = $this->line($accounts['gst_payable']->id, 0, $gstAmount, 'GST Payable');
            }
        } else {
            $funding = $this->fundingSideLine($transaction, $accounts, $amountGross, 'expense');
            if ($funding === null) {
                return [];
            }
            $lines[] = $funding;
            $lines[] = $this->line($counterAccount->id, $amountNet, 0, 'Expense/Asset');
            if ($gstAmount > 0) {
                $lines[] = $this->expenseGstLine($transaction, $accounts, $gstAmount);
            }
        }

        return $lines;
    }

    private function buildSplitBookingEntityLines(Transaction $transaction): array
    {
        $transaction->loadMissing('lines');
        $allocationLines = $transaction->lines;
        if ($allocationLines->isEmpty()) {
            return [];
        }

        $accounts = $this->resolveGlAccounts();
        $mapping = $this->counterAccountMapping();
        $incomeTypes = array_keys(Transaction::$incomeTypes);

        $headerCash = round(abs((float) $transaction->amount), 2);
        $netDirection = $transaction->splitNetDirection();

        $lines = [];

        // Funding once from header net remittance (cash, director funds, or intercompany).
        $funding = $this->fundingSideLine($transaction, $accounts, $headerCash, $netDirection);
        if ($funding === null) {
            return [];
        }
        $lines[] = $funding;

        foreach ($allocationLines as $allocation) {
            /** @var TransactionLine $allocation */
            $type = (string) $allocation->transaction_type;
            $parts = $allocation->cashParts();
            $gstAmount = $parts['gst'];
            $amountNet = $parts['net'];
            $label = $allocation->description ?: ($type);

            if ($this->isDirectorLoanTransactionType($type)) {
                $directorLoan = $accounts['director_loan'];
                if (in_array($type, $incomeTypes, true)) {
                    $lines[] = $this->line($directorLoan->id, 0, $amountNet, 'Director / entity loan: '.$label);
                } else {
                    $lines[] = $this->line($directorLoan->id, $amountNet, 0, 'Director / entity loan: '.$label);
                }

                continue;
            }

            $counterAccount = $mapping[$type] ?? null;

            if ($allocation->chart_of_account_id) {
                $override = ChartOfAccount::query()->find($allocation->chart_of_account_id);
                if ($override && $this->chartOverrideCompatibleWithMappedAccount($counterAccount, $override)) {
                    $counterAccount = $override;
                } elseif ($override) {
                    Log::warning('TransactionPostingService: ignoring split line chart_of_account_id override that flips P&L/BS class', [
                        'transaction_id' => $transaction->id,
                        'transaction_line_id' => $allocation->id,
                        'transaction_type' => $type,
                        'mapped_account_id' => $counterAccount?->id,
                        'mapped_account_type' => $counterAccount?->account_type,
                        'override_account_id' => $override->id,
                        'override_account_type' => $override->account_type,
                    ]);
                }
            }

            if (! $counterAccount) {
                Log::warning('TransactionPostingService: required GL accounts not found for split line', [
                    'transaction_id' => $transaction->id,
                    'transaction_line_id' => $allocation->id,
                    'transaction_type' => $type,
                    'business_entity' => $transaction->business_entity_id,
                    'missing_counter' => true,
                ]);

                // Never skip a line after posting header cash — that unbalances the journal.
                return [];
            }

            if (in_array($type, $incomeTypes, true)) {
                $lines[] = $this->line($counterAccount->id, 0, $amountNet, 'Income: '.$label);
                if ($gstAmount > 0) {
                    $lines[] = $this->line($accounts['gst_payable']->id, 0, $gstAmount, 'GST Payable');
                }
            } else {
                $lines[] = $this->line($counterAccount->id, $amountNet, 0, 'Expense: '.$label);
                if ($gstAmount > 0) {
                    $lines[] = $this->expenseGstLine($transaction, $accounts, $gstAmount);
                }
            }
        }

        return $lines;
    }

    /**
     * Director / entity loan movements: cash, loan ledger (4000), or AR ↔ account 2500.
     *
     * @param  array{cash: ChartOfAccount, director_loan: ChartOfAccount, long_term_loans: ChartOfAccount, gst_payable: ChartOfAccount, gst_receivable: ChartOfAccount}  $accounts
     * @return list<array{account_id: int, debit: float, credit: float, description: ?string}>
     */
    private function buildDirectorLoanBookingLines(Transaction $transaction, array $accounts, float $amountGross): array
    {
        $directorLoan = $accounts['director_loan'];
        $receivable = $this->ensureAccountsReceivable();
        $useIntercompany = $this->payerEntityIdFromPaidBy($transaction) !== null;
        $incomeTypes = array_keys(Transaction::$incomeTypes);
        $isIncome = in_array($transaction->transaction_type, $incomeTypes, true);
        $lines = [];

        // Funded outside the company bank (director funds / cash / no bank chosen): both legs are
        // 2500, so the entry is recorded without moving cash and nets to nil on the loan account.
        // Money on a loan-purpose account is the bank loan (4000), not cash or AR, even when
        // paid_by is another entity — the statement already moved the facility, not a receivable.
        [$fundingAccount, $fundingLabel] = match (true) {
            $this->shouldFundOperatingSideViaDirectorLoan($transaction) => [$directorLoan, 'Director funds (no bank movement)'],
            $transaction->bankAccount?->isLoanLedgerAccount() => [
                $accounts['long_term_loans'],
                $isIncome ? 'Loan liability reduced' : 'Loan liability increased',
            ],
            $useIntercompany => [$receivable, 'Receivable from related entity'],
            default => [$accounts['cash'], $isIncome ? 'Cash received' : 'Cash paid'],
        };

        if ($isIncome) {
            $lines[] = $this->line($fundingAccount->id, $amountGross, 0, $fundingLabel);
            $lines[] = $this->line($directorLoan->id, 0, $amountGross, 'Director / entity loan');
        } else {
            $lines[] = $this->line($directorLoan->id, $amountGross, 0, 'Director / entity loan');
            $lines[] = $this->line($fundingAccount->id, 0, $amountGross, $fundingLabel);
        }

        return $lines;
    }

    private function buildPayerEntityBankLines(Transaction $transaction): array
    {
        $payerEntityId = $this->payerEntityIdFromPaidBy($transaction);
        if ($payerEntityId === null) {
            return [];
        }

        $cashAccount = $this->ensureCashAccount();
        $directorLoanAccount = $this->ensureDirectorLoanAccount();

        $amountGross = round(abs((float) $transaction->amount), 2);
        if (! $transaction->isSplit()) {
            $amountGross = $transaction->cashParts()['cash'];
        }
        $isIncome = $transaction->direction === 'income';

        $lines = [];

        if ($isIncome) {
            $lines[] = $this->line($cashAccount->id, $amountGross, 0, 'Cash received (cross-entity)');
            $lines[] = $this->line($directorLoanAccount->id, 0, $amountGross, 'Due to related entity');
        } else {
            $lines[] = $this->line($cashAccount->id, 0, $amountGross, 'Cash paid (cross-entity)');
            $lines[] = $this->line($directorLoanAccount->id, $amountGross, 0, 'Due from related entity');
        }

        return $lines;
    }

    /**
     * @return array{cash: ChartOfAccount, director_loan: ChartOfAccount, long_term_loans: ChartOfAccount, gst_payable: ChartOfAccount, gst_receivable: ChartOfAccount}
     */
    private function resolveGlAccounts(): array
    {
        return [
            'cash' => $this->ensureCashAccount(),
            'director_loan' => $this->ensureDirectorLoanAccount(),
            'long_term_loans' => $this->ensureLongTermLoansAccount(),
            'gst_payable' => $this->ensureGstPayableAccount(),
            'gst_receivable' => $this->ensureGstReceivableAccount(),
        ];
    }

    private function line(int $accountId, float $debit, float $credit, ?string $description = null): array
    {
        return [
            'account_id' => $accountId,
            'debit' => round($debit, 2),
            'credit' => round($credit, 2),
            'description' => $description,
        ];
    }

    private function findDirectorLoanAccount(): ?ChartOfAccount
    {
        return $this->findAccount('2500');
    }

    /**
     * Long-term borrowings (4000). Created when absent so capitalised loan charges and
     * offset↔loan transfers always post instead of silently writing no journal.
     */
    private function ensureLongTermLoansAccount(): ChartOfAccount
    {
        $code = (string) config('financial.report_accounts.long_term_loans', '4000');

        return $this->findByName('Long Term Loans')
            ?? $this->findAccount($code)
            ?? ChartOfAccount::firstOrCreate(
                ['account_code' => $code],
                [
                    'account_name' => 'Long Term Loans',
                    'account_type' => 'liability',
                    'account_category' => 'long_term_liability',
                    'is_active' => true,
                    'description' => 'Mortgage and other long-term borrowings',
                    'opening_balance' => 0,
                    'current_balance' => 0,
                ]
            );
    }

    private function findAccount(string $code): ?ChartOfAccount
    {
        return ChartOfAccount::where('account_code', $code)->where('is_active', true)->first()
            ?? ChartOfAccount::where('account_code', $code)->first();
    }

    private function findByName(string $name): ?ChartOfAccount
    {
        return ChartOfAccount::where('account_name', $name)->where('is_active', true)->first()
            ?? ChartOfAccount::where('account_name', $name)->first();
    }

    private function ensureCashAccount(): ChartOfAccount
    {
        return $this->findAccount('1100')
            ?? $this->findAccount('1000')
            ?? ChartOfAccount::firstOrCreate(
                ['account_code' => '1100'],
                [
                    'account_name' => 'Bank / Cash Account',
                    'account_type' => 'asset',
                    'account_category' => 'current_asset',
                    'is_active' => true,
                    'description' => 'Operating bank and cash accounts',
                    'opening_balance' => 0,
                    'current_balance' => 0,
                ]
            );
    }

    private function ensureDirectorLoanAccount(): ChartOfAccount
    {
        return $this->findDirectorLoanAccount()
            ?? ChartOfAccount::firstOrCreate(
                ['account_code' => '2500'],
                [
                    'account_name' => 'Director / Entity Loan',
                    'account_type' => 'liability',
                    'account_category' => 'long_term_liability',
                    'is_active' => true,
                    'description' => 'Loans from directors or related entities',
                    'opening_balance' => 0,
                    'current_balance' => 0,
                ]
            );
    }

    /**
     * GST collected on sales (2100). Created when absent so a GST amount is never dropped
     * from an income journal, which would leave debits and credits out of balance.
     */
    private function ensureGstPayableAccount(): ChartOfAccount
    {
        return $this->findByName('GST Payable')
            ?? $this->findByName('GST Clearing')
            ?? $this->findAccount('2100')
            ?? ChartOfAccount::firstOrCreate(
                ['account_code' => '2100'],
                [
                    'account_name' => 'GST Clearing',
                    'account_type' => 'liability',
                    'account_category' => 'current_liability',
                    'is_active' => true,
                    'description' => 'Net GST payable or refundable — cleared each BAS period',
                    'opening_balance' => 0,
                    'current_balance' => 0,
                ]
            );
    }

    /**
     * Purchase GST for a transaction created after the cutover debits 2100.
     * Older transactions keep debiting 1140, including when they are edited or reposted.
     *
     * @param  array{cash: ChartOfAccount, director_loan: ChartOfAccount, long_term_loans: ChartOfAccount, gst_payable: ChartOfAccount, gst_receivable: ChartOfAccount}  $accounts
     * @return array{account_id: int, debit: float, credit: float, description: ?string}
     */
    private function expenseGstLine(Transaction $transaction, array $accounts, float $gstAmount): array
    {
        if ($transaction->postsExpenseGstToClearing()) {
            return $this->line($accounts['gst_payable']->id, $gstAmount, 0, 'GST');
        }

        return $this->line($accounts['gst_receivable']->id, $gstAmount, 0, 'GST Receivable');
    }

    /**
     * GST credits on purchases for transactions created before the 2100 cutover.
     * Created when absent for the same balancing reason as ensureGstPayableAccount().
     */
    private function ensureGstReceivableAccount(): ChartOfAccount
    {
        $code = (string) config('financial.report_accounts.gst_receivable', '1140');

        return $this->findByName('GST Receivable')
            ?? $this->findAccount($code)
            ?? ChartOfAccount::firstOrCreate(
                ['account_code' => $code],
                [
                    'account_name' => 'GST Receivable',
                    'account_type' => 'asset',
                    'account_category' => 'current_asset',
                    'is_active' => true,
                    'description' => 'GST credits on purchases awaiting BAS refund or offset',
                    'opening_balance' => 0,
                    'current_balance' => 0,
                ]
            );
    }

    private function ensureAccountsReceivable(): ChartOfAccount
    {
        return ChartOfAccount::firstOrCreate(
            ['account_code' => '1130'],
            [
                'account_name' => 'Accounts Receivable',
                'account_type' => 'asset',
                'account_category' => 'current_asset',
                'is_active' => true,
                'opening_balance' => 0,
                'current_balance' => 0,
            ]
        );
    }

    /**
     * @return array<string, ?ChartOfAccount>
     */
    private function counterAccountMapping(): array
    {
        return [
            'sales_revenue' => $this->findByName('Other Income') ?? $this->findAccount('4900'),
            'rental_income' => $this->findByName('Rental Income') ?? $this->findAccount('4100'),
            'invoice_payment' => $this->findByName('Accounts Receivable')
                ?? $this->findAccount('1130')
                ?? $this->ensureAccountsReceivable(),
            'reimbursement_of_expenses' => $this->findByName('Reimbursement of Expenses') ?? $this->findByName('Other Income') ?? $this->findAccount('4900'),
            'interest_income' => $this->findByName('Interest Income') ?? $this->findAccount('4200'),
            'other_income' => $this->findByName('Other Income') ?? $this->findAccount('4900'),
            'asset_sales' => $this->findByName('Asset Sales') ?? $this->findAccount('4900'),
            'grants_subsidies' => $this->findByName('Other Income') ?? $this->findAccount('4900'),
            'sales_to_related_party' => $this->findByName('Other Income') ?? $this->findAccount('4900'),
            'loan_drawdown' => $this->ensureLongTermLoansAccount(),
            'equity_contribution' => $this->findByName('Share Capital / Contributed Equity') ?? $this->findAccount('3200'),
            'directors_loans_to_company' => $this->ensureDirectorLoanAccount(),
            'director_loan_in' => $this->ensureDirectorLoanAccount(),
            'director_loan_out' => $this->ensureDirectorLoanAccount(),
            'director_loan_repayment' => $this->ensureDirectorLoanAccount(),
            'repayment_directors_loans' => $this->ensureDirectorLoanAccount(),
            'company_loans_to_directors' => $this->ensureDirectorLoanAccount(),
            'water_service_expenses' => $this->findByName('Water Service Expenses') ?? $this->findByName('Utilities Expense') ?? $this->findAccount('5100'),
            'management_fees' => $this->findByName('Management Fees') ?? $this->findByName('Other Expenses') ?? $this->findByName('Other Expense') ?? $this->findAccount('5110'),
            'legal_expenses' => $this->findByName('Legal Expenses') ?? $this->findByName('Legal & Professional') ?? $this->findAccount('5120') ?? $this->findByName('Other Expenses') ?? $this->findAccount('5900'),
            'land_tax' => $this->findByName('Land Tax') ?? $this->findAccount('5130'),
            'valuation_and_rates' => $this->findByName('Valuation & Rates') ?? $this->findByName('Rates Expense') ?? $this->findAccount('5140'),
            'oc_fees' => $this->findByName('OC Fees') ?? $this->findAccount('5150'),
            'repairs_maintenance' => $this->findByName('Repairs & Maintenance') ?? $this->findAccount('5160'),
            'wages_salaries' => $this->findByName('Wages & Salaries') ?? $this->findAccount('5170'),
            'wages_superannuation' => $this->findByName('Wages & Salaries') ?? $this->findAccount('5170'),
            'superannuation' => $this->findByName('Superannuation') ?? $this->findAccount('5180'),
            'payg_payment' => $this->findByName('PAYG Payable') ?? $this->findAccount('2120'),
            'bas_payments' => $this->findByName('GST Clearing') ?? $this->findAccount('2100'),
            'income_tax_payment' => $this->findAccount('0510'),
            'income_tax_refund' => $this->findAccount('0510'),
            'asic_payment' => $this->findByName('ASIC Fees')
                ?? $this->findAccount('5125')
                ?? $this->findByName('Other Expenses')
                ?? $this->findByName('Other Expense')
                ?? $this->findAccount('5900'),
            'other_expenses' => $this->findByName('Other Expenses') ?? $this->findByName('Other Expense') ?? $this->findAccount('5900'),
            'asset_purchase' => $this->findByName('Property & Assets (Capital)') ?? $this->findByName('Property & Equipment') ?? $this->findAccount('1500'),
            'capital_expenditure' => $this->findByName('Property & Assets (Capital)') ?? $this->findAccount('1500'),
            'cogs' => $this->findByName('Cost of Goods Sold')
                ?? $this->findAccount('5230')
                ?? $this->findByName('Other Expenses')
                ?? $this->findAccount('5900'),
            'rent_utilities' => $this->findByName('Rent & Office Utilities')
                ?? $this->findAccount('5220')
                ?? $this->findByName('Other Expenses')
                ?? $this->findAccount('5900'),
            'marketing_advertising' => $this->findByName('Marketing & Advertising')
                ?? $this->findAccount('5200')
                ?? $this->findByName('Other Expenses')
                ?? $this->findAccount('5900'),
            'travel_expenses' => $this->findByName('Travel Expenses')
                ?? $this->findAccount('5210')
                ?? $this->findByName('Other Expenses')
                ?? $this->findAccount('5900'),
            'loan_repayments' => $this->ensureLongTermLoansAccount(),
            'loan_interest' => $this->findByName('Interest Expense')
                ?? $this->findAccount((string) config('financial.report_accounts.interest_expense', '7500'))
                ?? $this->findByName('Other Expenses')
                ?? $this->findAccount('5900'),
            'loan_fees' => $this->findByName('Loan Fees')
                ?? $this->findAccount('7510')
                ?? $this->findByName('Other Expenses')
                ?? $this->findByName('Other Expense')
                ?? $this->findAccount('5900'),
            'directors_fees' => $this->findByName('Owner Drawings (Personal)')
                ?? $this->findAccount((string) config('financial.report_accounts.owner_drawings', '3100'))
                ?? $this->findByName('Other Expenses')
                ?? $this->findAccount('5900'),
            'rent_to_related_party' => $this->findByName('Related Party Expenses')
                ?? $this->findAccount('5240')
                ?? $this->findByName('Other Expenses')
                ?? $this->findAccount('5900'),
            'purchases_from_related_party' => $this->findByName('Related Party Expenses')
                ?? $this->findAccount('5240')
                ?? $this->findByName('Other Expenses')
                ?? $this->findAccount('5900'),
            'other_personal_expenses' => $this->findByName('Owner Drawings (Personal)')
                ?? $this->findAccount((string) config('financial.report_accounts.owner_drawings', '3100'))
                ?? $this->findByName('Other Expenses')
                ?? $this->findAccount('5900'),
        ];
    }

    /**
     * @return list<string>
     */
    public function directorLoanTransactionTypes(): array
    {
        return [
            'director_loan_in',
            'director_loan_out',
            'director_loan_repayment',
            'directors_loans_to_company',
            'repayment_directors_loans',
            'company_loans_to_directors',
        ];
    }

    private function isDirectorLoanTransactionType(string $type): bool
    {
        return in_array($type, $this->directorLoanTransactionTypes(), true);
    }

    /**
     * Explicit director-loan transaction types always belong to the Director / Entity Loan
     * account. A stale chart-account selection must not silently reclassify them as another loan.
     */
    private function shouldUseDirectorLoanBookingLines(Transaction $transaction): bool
    {
        return $this->isDirectorLoanTransactionType($transaction->transaction_type);
    }

    /**
     * chart_of_account_id may refine the mapped counter account, but must not flip a P&L
     * type onto a balance-sheet account (or the reverse). Same-class refinements stay allowed.
     */
    private function chartOverrideCompatibleWithMappedAccount(?ChartOfAccount $mapped, ChartOfAccount $override): bool
    {
        if ($mapped === null) {
            return true;
        }

        $pnlTypes = ['income', 'expense'];
        $mappedIsPnl = in_array((string) $mapped->account_type, $pnlTypes, true);
        $overrideIsPnl = in_array((string) $override->account_type, $pnlTypes, true);

        return $mappedIsPnl === $overrideIsPnl;
    }
}
