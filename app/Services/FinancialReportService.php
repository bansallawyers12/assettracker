<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePaymentAllocation;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\TrackingCategory;
use App\Models\Transaction;
use App\Models\TransactionLine;
use App\Support\AccountTransactionGrossGst;
use App\Support\FinancialYear;
use App\Support\TransactionPayerResolver;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

class FinancialReportService
{
    public function __construct(private BankAccountBalanceSnapshotService $bankBalanceSnapshots) {}

    /**
     * @param  int|array<int>  $businessEntityIdOrIds
     * @return array<int>
     */
    private function normalizeEntityIds(int|array $businessEntityIdOrIds): array
    {
        $ids = is_array($businessEntityIdOrIds) ? $businessEntityIdOrIds : [(int) $businessEntityIdOrIds];
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            fn (int $id) => $id > 0
        )));
        if ($ids === []) {
            throw new \InvalidArgumentException('At least one valid business entity id is required.');
        }

        return $ids;
    }

    /**
     * @param  array<int>  $ids
     */
    private function appendEntityScopeToReport(array $report, array $ids): array
    {
        $entities = BusinessEntity::whereIn('id', $ids)->orderBy('legal_name')->get();
        if ($entities->isEmpty()) {
            throw new \InvalidArgumentException('No business entities found for report.');
        }
        $report['business_entities'] = $entities;
        $report['is_consolidated'] = $entities->count() > 1;
        $report['business_entity'] = $entities->count() === 1 ? $entities->first() : null;

        return $report;
    }

    /**
     * @param  int|array<int>  $businessEntityIdOrIds
     */
    public function generateProfitLoss(int|array $businessEntityIdOrIds, string $startDate, string $endDate, bool $hideZeroBalances = true): array
    {
        $ids = $this->normalizeEntityIds($businessEntityIdOrIds);

        $categoryLabels = [
            'operating_income' => 'Operating Income',
            'other_income' => 'Other Income',
            'operating_expense' => 'Operating Expenses',
            'other_expense' => 'Other Expenses',
        ];

        $incomeAccounts = ChartOfAccount::query()
            ->availableForEntities($ids)
            ->where('account_type', 'income')
            ->where('is_active', true)
            ->orderBy('account_code')
            ->get();

        $expenseAccounts = ChartOfAccount::query()
            ->availableForEntities($ids)
            ->where('account_type', 'expense')
            ->where('is_active', true)
            ->orderBy('account_code')
            ->get();

        $accountIds = $incomeAccounts->pluck('id')
            ->merge($expenseAccounts->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->all();
        $balances = $this->accountBalancesGroupedByAccount($accountIds, $startDate, $endDate, $ids);

        $income = $this->calculateAccountBalancesGrouped($incomeAccounts, $balances, $categoryLabels, $hideZeroBalances);
        $expenses = $this->calculateAccountBalancesGrouped($expenseAccounts, $balances, $categoryLabels, $hideZeroBalances);

        return $this->appendEntityScopeToReport([
            'period' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'hide_zero_balances' => $hideZeroBalances,
            'columns' => 'total',
            'income' => $income,
            'expenses' => $expenses,
            'net_profit' => -$income['total'] - $expenses['total'],
        ], $ids);
    }

    /**
     * Period P&L totals without building the full account tree.
     *
     * @param  int|array<int>  $businessEntityIdOrIds
     * @return array{income: float, expenses: float, profit: float}
     */
    public function profitLossTotals(int|array $businessEntityIdOrIds, string $startDate, string $endDate): array
    {
        $ids = $this->normalizeEntityIds($businessEntityIdOrIds);

        $incomeAccounts = ChartOfAccount::query()
            ->availableForEntities($ids)
            ->where('account_type', 'income')
            ->where('is_active', true)
            ->get(['id']);

        $expenseAccounts = ChartOfAccount::query()
            ->availableForEntities($ids)
            ->where('account_type', 'expense')
            ->where('is_active', true)
            ->get(['id']);

        $accountIds = $incomeAccounts->pluck('id')
            ->merge($expenseAccounts->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->all();
        $balances = $this->accountBalancesGroupedByAccount($accountIds, $startDate, $endDate, $ids);

        $incomeTotal = 0.0;
        foreach ($incomeAccounts as $account) {
            $incomeTotal += (float) ($balances[(int) $account->id] ?? 0);
        }

        $expenseTotal = 0.0;
        foreach ($expenseAccounts as $account) {
            $expenseTotal += (float) ($balances[(int) $account->id] ?? 0);
        }

        return [
            'income' => $incomeTotal,
            'expenses' => $expenseTotal,
            'profit' => -$incomeTotal - $expenseTotal,
        ];
    }

    /**
     * Posted debit−credit balances for the given account codes in a period.
     *
     * @param  int|array<int>  $businessEntityIdOrIds
     * @param  list<string>  $accountCodes
     * @return array<string, float>
     */
    public function accountBalancesByCodeForPeriod(
        int|array $businessEntityIdOrIds,
        string $startDate,
        string $endDate,
        array $accountCodes
    ): array {
        return $this->accountBalancesByCode($businessEntityIdOrIds, $accountCodes, $startDate, $endDate, null);
    }

    /**
     * Posted debit−credit balances for the given account codes as at a date.
     *
     * @param  int|array<int>  $businessEntityIdOrIds
     * @param  list<string>  $accountCodes
     * @return array<string, float>
     */
    public function accountBalancesByCodeAsOf(
        int|array $businessEntityIdOrIds,
        string $asOfDate,
        array $accountCodes
    ): array {
        return $this->accountBalancesByCode($businessEntityIdOrIds, $accountCodes, null, null, $asOfDate);
    }

    /**
     * Profit and loss with one column per calendar month in the period, plus a total.
     *
     * @param  int|array<int>  $businessEntityIdOrIds
     * @param  list<array{key: string, label: string, start_date: string, end_date: string}>  $monthColumns
     */
    public function generateProfitLossByMonth(
        int|array $businessEntityIdOrIds,
        string $startDate,
        string $endDate,
        array $monthColumns,
        bool $hideZeroBalances = true
    ): array {
        $ids = $this->normalizeEntityIds($businessEntityIdOrIds);

        $categoryLabels = [
            'operating_income' => 'Operating Income',
            'other_income' => 'Other Income',
            'operating_expense' => 'Operating Expenses',
            'other_expense' => 'Other Expenses',
        ];

        $incomeAccounts = ChartOfAccount::query()
            ->availableForEntities($ids)
            ->where('account_type', 'income')
            ->where('is_active', true)
            ->orderBy('account_code')
            ->get();

        $expenseAccounts = ChartOfAccount::query()
            ->availableForEntities($ids)
            ->where('account_type', 'expense')
            ->where('is_active', true)
            ->orderBy('account_code')
            ->get();

        $accountIds = $incomeAccounts->pluck('id')
            ->merge($expenseAccounts->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->all();

        $monthBalances = [];
        foreach ($monthColumns as $column) {
            $monthBalances[$column['key']] = $this->accountBalancesGroupedByAccount(
                $accountIds,
                $column['start_date'],
                $column['end_date'],
                $ids
            );
        }

        $income = $this->calculateMonthlyAccountBalancesGrouped(
            $incomeAccounts,
            $monthColumns,
            $monthBalances,
            $categoryLabels,
            $hideZeroBalances
        );
        $expenses = $this->calculateMonthlyAccountBalancesGrouped(
            $expenseAccounts,
            $monthColumns,
            $monthBalances,
            $categoryLabels,
            $hideZeroBalances
        );

        $monthNetProfits = [];
        foreach ($monthColumns as $column) {
            $monthNetProfits[$column['key']] = -($income['month_totals'][$column['key']] ?? 0)
                - ($expenses['month_totals'][$column['key']] ?? 0);
        }

        return $this->appendEntityScopeToReport([
            'period' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'hide_zero_balances' => $hideZeroBalances,
            'columns' => 'month',
            'month_columns' => $monthColumns,
            'income' => $income,
            'expenses' => $expenses,
            'net_profit' => -$income['total'] - $expenses['total'],
            'month_net_profits' => $monthNetProfits,
        ], $ids);
    }

    /**
     * @param  int|array<int>  $businessEntityIdOrIds
     */
    public function generateBalanceSheet(
        int|array $businessEntityIdOrIds,
        string $asOfDate,
        bool $includeBankBreakdown = true
    ): array {
        $ids = $this->normalizeEntityIds($businessEntityIdOrIds);

        $categoryLabels = [
            'current_asset' => 'Current Assets',
            'fixed_asset' => 'Fixed Assets',
            'intangible_asset' => 'Intangible Assets',
            'current_liability' => 'Current Liabilities',
            'long_term_liability' => 'Long-term Liabilities',
            'equity' => 'Equity',
        ];

        $assetAccounts = $this->activeAccountsByType($ids, 'asset');
        $liabilityAccounts = $this->activeAccountsByType($ids, 'liability');
        $equityAccounts = $this->activeAccountsByType($ids, 'equity');

        $accountIds = $assetAccounts->pluck('id')
            ->merge($liabilityAccounts->pluck('id'))
            ->merge($equityAccounts->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->all();
        $balances = $this->accountBalancesGroupedByAccountAsOf($accountIds, $asOfDate, $ids);

        foreach ($assetAccounts as $account) {
            if ($this->isBankOrCashChartAccount($account)) {
                $balances[(int) $account->id] = $this->sumBankCashJournalBalanceAsOf($account, $asOfDate, $ids);
            }
        }

        $assets = $this->getAccountBalancesByTypeGrouped(
            $assetAccounts,
            'asset',
            $balances,
            $ids,
            $asOfDate,
            $categoryLabels,
            $includeBankBreakdown
        );
        $liabilities = $this->getAccountBalancesByTypeGrouped($liabilityAccounts, 'liability', $balances, $ids, $asOfDate, $categoryLabels);
        $equity = $this->getAccountBalancesByTypeGrouped($equityAccounts, 'equity', $balances, $ids, $asOfDate, $categoryLabels);
        $equity = $this->appendAccumulatedEarningsToEquity($equity, $ids, $asOfDate);

        return $this->appendEntityScopeToReport([
            'as_of_date' => $asOfDate,
            'assets' => $assets,
            'liabilities' => $liabilities,
            'equity' => $equity,
            'total_assets' => $assets['total'],
            'total_liabilities_equity' => -($liabilities['total'] + $equity['total']),
        ], $ids);
    }

    /**
     * Trial balance of posted journals as at a date.
     * Balance-sheet accounts are cumulative. Income and expenses are the current financial year only;
     * earlier years sit in one computed Prior years' earnings line because the app has no year-end close.
     *
     * @param  int|array<int>  $businessEntityIdOrIds
     */
    public function generateTrialBalance(int|array $businessEntityIdOrIds, string $asOfDate, bool $hideZeroBalances = true): array
    {
        $ids = $this->normalizeEntityIds($businessEntityIdOrIds);
        $fyStart = FinancialYear::forDate(Carbon::parse($asOfDate))['start']->toDateString();
        $priorEnd = Carbon::parse($fyStart)->subDay()->toDateString();

        $accounts = ChartOfAccount::query()
            ->availableForEntities($ids)
            ->orderBy('account_code')
            ->get();

        $profitAndLossAccountIds = [];
        $balanceSheetAccountIds = [];
        foreach ($accounts as $account) {
            if (in_array($account->account_type, ['income', 'expense'], true)) {
                $profitAndLossAccountIds[] = (int) $account->id;
            } else {
                $balanceSheetAccountIds[] = (int) $account->id;
            }
        }

        $periodBalances = $this->accountBalancesGroupedByAccount($profitAndLossAccountIds, $fyStart, $asOfDate, $ids);
        $asOfBalances = $this->accountBalancesGroupedByAccountAsOf($balanceSheetAccountIds, $asOfDate, $ids);
        $priorBalances = $this->accountBalancesGroupedByAccountAsOf($profitAndLossAccountIds, $priorEnd, $ids);

        $rows = [];
        $totalDebit = 0.0;
        $totalCredit = 0.0;

        foreach ($accounts as $account) {
            $isProfitAndLoss = in_array($account->account_type, ['income', 'expense'], true);
            $balance = $isProfitAndLoss
                ? (float) ($periodBalances[(int) $account->id] ?? 0)
                : (float) ($asOfBalances[(int) $account->id] ?? 0);

            if ($hideZeroBalances && abs($balance) < 0.00001) {
                continue;
            }

            if (! $account->is_active && abs($balance) < 0.00001) {
                continue;
            }

            $debit = $balance > 0 ? round($balance, 2) : 0.0;
            $credit = $balance < 0 ? round(abs($balance), 2) : 0.0;
            $totalDebit += $debit;
            $totalCredit += $credit;

            $rows[] = [
                'account' => $account,
                'account_id' => (int) $account->id,
                'account_code' => (string) $account->account_code,
                'account_name' => (string) $account->account_name,
                'account_type' => (string) $account->account_type,
                'is_active' => (bool) $account->is_active,
                'is_computed' => false,
                'balance' => $balance,
                'debit' => $debit,
                'credit' => $credit,
                'period_start' => $isProfitAndLoss ? $fyStart : null,
            ];
        }

        $priorEarnings = 0.0;
        foreach ($profitAndLossAccountIds as $accountId) {
            $priorEarnings += (float) ($priorBalances[$accountId] ?? 0);
        }

        if (! $hideZeroBalances || abs($priorEarnings) >= 0.00001) {
            $debit = $priorEarnings > 0 ? round($priorEarnings, 2) : 0.0;
            $credit = $priorEarnings < 0 ? round(abs($priorEarnings), 2) : 0.0;
            $totalDebit += $debit;
            $totalCredit += $credit;
            $rows[] = [
                'account' => null,
                'account_id' => null,
                'account_code' => '',
                'account_name' => "Prior years' earnings",
                'account_type' => 'equity',
                'is_active' => true,
                'is_computed' => true,
                'balance' => $priorEarnings,
                'debit' => $debit,
                'credit' => $credit,
                'period_start' => null,
            ];
        }

        $totalDebit = round($totalDebit, 2);
        $totalCredit = round($totalCredit, 2);

        return $this->appendEntityScopeToReport([
            'as_of_date' => $asOfDate,
            'financial_year_start' => $fyStart,
            'hide_zero_balances' => $hideZeroBalances,
            'rows' => $rows,
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'balanced' => abs($totalDebit - $totalCredit) < 0.01,
        ], $ids);
    }

    /**
     * @param  int|array<int>  $businessEntityIdOrIds
     */
    public function generateAccountTransactions(int|array $businessEntityIdOrIds, string $startDate, string $endDate, array $accountIds = []): array
    {
        $ids = $this->normalizeEntityIds($businessEntityIdOrIds);

        $start = Carbon::parse($startDate);
        $end = Carbon::parse($endDate);

        $accountQuery = ChartOfAccount::query()
            ->availableForEntities($ids)
            ->orderBy('account_code');

        if (! empty($accountIds)) {
            $accountQuery->whereIn('id', $accountIds);
        } else {
            $accountQuery->where('is_active', true);
        }

        $accounts = $accountQuery->get();
        $accountData = [];

        foreach ($accounts as $account) {
            if ($this->isDirectorEntityLoanAccount($account)) {
                $block = $this->buildDirectorEntityLoanAccountBlock(
                    $account,
                    $ids,
                    $startDate,
                    $endDate
                );
                if (count($block['lines']) === 0
                    && abs($block['opening_balance']) < 0.00001
                    && abs($block['closing_balance'] ?? 0) < 0.00001
                    && empty($accountIds)) {
                    continue;
                }
                $accountData[] = $block;

                continue;
            }

            $openingBalance = $this->getAccountBalanceAsOf(
                $account->id,
                $start->copy()->subDay()->toDateString(),
                $ids,
                $this->isBankOrCashChartAccount($account) ? $account : null
            );

            $lines = JournalLine::where('chart_of_account_id', $account->id)
                ->whereHas('journalEntry', function ($q) use ($ids, $start, $end) {
                    $q->whereIn('business_entity_id', $ids)
                        ->where('entry_date', '>=', $start->toDateString())
                        ->where('entry_date', '<=', $end->toDateString());
                    $this->applyBalancedPostedJournalConstraints($q);
                })
                ->with([
                    'chartOfAccount',
                    'journalEntry.businessEntity',
                    'journalEntry.source' => function ($morphTo) {
                        $morphTo->morphWith([
                            Transaction::class => ['businessEntity', 'bankAccount.businessEntity', 'asset', 'lines'],
                            Invoice::class => ['lines'],
                        ]);
                    },
                ])
                ->get()
                ->sortBy(function ($line) {
                    $entry = $line->journalEntry;
                    $d = $entry->entry_date;
                    $ds = $d instanceof \DateTimeInterface ? $d->format('Y-m-d') : (string) $d;

                    return $ds.'-'.str_pad((string) $entry->id, 10, '0', STR_PAD_LEFT);
                });

            if ($lines->isEmpty() && $openingBalance == 0 && empty($accountIds)) {
                continue;
            }

            $runningBalance = $openingBalance;
            $lineData = [];
            $grossGst = new AccountTransactionGrossGst;

            foreach ($lines as $line) {
                $entry = $line->journalEntry;

                if ($this->shouldOmitCrossEntityBankCashLine($account, $entry)) {
                    continue;
                }

                $debit = (float) ($line->debit_amount ?? 0);
                $credit = (float) ($line->credit_amount ?? 0);
                $runningBalance += $debit - $credit;

                $details = $this->accountTransactionLineDetails($entry);
                $tax = $grossGst->forJournalLine($line);

                $lineData[] = array_merge($details, [
                    'date' => $this->accountTransactionLineDate($account, $entry),
                    'reference' => $this->accountTransactionReference($entry),
                    'description' => $this->accountTransactionDescription($line),
                    'entity_name' => $details['booking_entity_name'],
                    'debit' => $debit > 0 ? $debit : null,
                    'credit' => $credit > 0 ? $credit : null,
                    'gross' => $tax['gross'],
                    'gst' => $tax['gst'],
                    'running_balance' => $runningBalance,
                ]);
            }

            if ($this->isBankOrCashChartAccount($account)) {
                foreach ($this->crossEntityPayerBankSyntheticLinesForPeriod($ids, $startDate, $endDate) as $syntheticLine) {
                    $debit = (float) ($syntheticLine['debit'] ?? 0);
                    $credit = (float) ($syntheticLine['credit'] ?? 0);
                    $runningBalance += $debit - $credit;
                    $syntheticLine['running_balance'] = $runningBalance;
                    $lineData[] = $syntheticLine;
                }

                usort($lineData, function (array $a, array $b) {
                    $da = $a['date'] instanceof \DateTimeInterface
                        ? $a['date']->format('Y-m-d')
                        : Carbon::parse($a['date'])->toDateString();
                    $db = $b['date'] instanceof \DateTimeInterface
                        ? $b['date']->format('Y-m-d')
                        : Carbon::parse($b['date'])->toDateString();
                    if ($da === $db) {
                        return strcmp((string) ($a['reference'] ?? ''), (string) ($b['reference'] ?? ''));
                    }

                    return $da <=> $db;
                });

                $runningBalance = $openingBalance;
                foreach ($lineData as &$sortedLine) {
                    $debit = (float) ($sortedLine['debit'] ?? 0);
                    $credit = (float) ($sortedLine['credit'] ?? 0);
                    $runningBalance += $debit - $credit;
                    $sortedLine['running_balance'] = $runningBalance;
                }
                unset($sortedLine);
            }

            if (count($lineData) === 0 && abs($openingBalance) < 0.00001 && empty($accountIds)) {
                continue;
            }

            $accountData[] = [
                'account' => $account,
                'opening_balance' => $openingBalance,
                'lines' => $lineData,
                'closing_balance' => $runningBalance,
            ];
        }

        return $this->appendEntityScopeToReport([
            'period' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'accounts' => $accountData,
            'filters' => [
                'account_ids' => $accountIds,
            ],
        ], $ids);
    }

    /**
     * First-column date: bank/cash (e.g. 1000, 1100) use payment/clearance; all other GL accounts use bill date.
     * Director / entity loan (2500) is built elsewhere and still uses effective payment date.
     */
    private function accountTransactionLineDate(ChartOfAccount $account, JournalEntry $entry): Carbon|\DateTimeInterface|string
    {
        if ($this->isBankOrCashChartAccount($account)) {
            return $this->accountTransactionPaymentDate($entry);
        }

        return $this->accountTransactionBillingDate($entry);
    }

    /**
     * Payment / clearance from the source (paid_at, then fallbacks) for bank & cash.
     */
    private function accountTransactionPaymentDate(JournalEntry $entry): Carbon|\DateTimeInterface|string
    {
        $source = $entry->relationLoaded('source') ? $entry->source : null;

        if ($source instanceof Transaction) {
            return $source->paid_at ?? $source->date ?? $entry->entry_date;
        }

        if ($source instanceof Invoice) {
            return $source->paid_at ?? $source->issue_date ?? $entry->entry_date;
        }

        return $entry->entry_date;
    }

    /**
     * Bill / accrual date: transaction date or invoice issue date.
     */
    private function accountTransactionBillingDate(JournalEntry $entry): Carbon|\DateTimeInterface|string
    {
        $source = $entry->relationLoaded('source') ? $entry->source : null;

        if ($source instanceof Transaction) {
            return $source->date ?? $entry->entry_date;
        }

        if ($source instanceof Invoice) {
            return $source->issue_date ?? $entry->entry_date;
        }

        return $entry->entry_date;
    }

    /**
     * Reference column: invoice number when the source provides one, else journal reference.
     */
    private function accountTransactionReference(JournalEntry $entry): ?string
    {
        $source = $entry->relationLoaded('source') ? $entry->source : null;

        if ($source instanceof Transaction || $source instanceof Invoice) {
            $num = $source->invoice_number ?? null;
            if ($num !== null && $num !== '') {
                return (string) $num;
            }
        }

        return $entry->reference_number;
    }

    /**
     * Description from the originating transaction (or journal), not the generic GL line label.
     */
    private function accountTransactionDescription(JournalLine $line): ?string
    {
        $entry = $line->journalEntry;
        $source = $entry->relationLoaded('source') ? $entry->source : null;

        if ($source instanceof Transaction) {
            return $source->description
                ?: $entry->description
                ?: $line->description;
        }

        if ($source instanceof Invoice) {
            return $entry->description ?: $line->description;
        }

        return $line->description ?: $entry->description;
    }

    /**
     * For bank/cash GL lines sourced from a bank Transaction, the consolidated "Entity" column
     * shows the resolved "Paid by" (or "Received by" encoded value); otherwise the reporting entity's legal name.
     */
    private function accountTransactionEntityName(ChartOfAccount $account, JournalEntry $entry): string
    {
        $legal = (string) ($entry->businessEntity->legal_name ?? '');
        $source = $entry->relationLoaded('source') ? $entry->source : null;

        if (! $this->isBankOrCashChartAccount($account)) {
            return $legal;
        }

        if ($source instanceof Transaction) {
            $label = TransactionPayerResolver::paidByLabel($source->paid_by);

            return $label !== '' ? $label : $legal;
        }

        return $legal;
    }

    /**
     * @return array{
     *   booking_entity_name: string,
     *   paid_by: string,
     *   received_by: string,
     *   bank_account: string,
     *   transaction_type: string,
     *   vendor_name: string,
     *   asset_name: string,
     *   source_type: 'transaction'|'invoice'|'journal'|'asset'|null,
     *   source_id: int|null,
     *   source_entity_id: int|null
     * }
     */
    private function accountTransactionLineDetails(JournalEntry $entry): array
    {
        $defaults = [
            'booking_entity_name' => (string) ($entry->businessEntity->legal_name ?? '—'),
            'paid_by' => '—',
            'received_by' => '—',
            'bank_account' => '—',
            'transaction_type' => '—',
            'vendor_name' => '—',
            'asset_name' => '—',
        ];

        $source = $entry->relationLoaded('source') ? $entry->source : null;
        $details = $source instanceof Transaction
            ? $this->accountTransactionDetailsFromTransaction(
                $source,
                (int) $entry->business_entity_id
            )
            : $defaults;

        return array_merge($details, $this->accountTransactionSourceFromJournal($entry));
    }

    /**
     * @return array{
     *   booking_entity_name: string,
     *   paid_by: string,
     *   received_by: string,
     *   bank_account: string,
     *   transaction_type: string,
     *   vendor_name: string,
     *   asset_name: string,
     *   source_type: 'transaction',
     *   source_id: int,
     *   source_entity_id: int|null
     * }
     */
    private function accountTransactionDetailsFromTransaction(
        Transaction $transaction,
        ?int $journalBusinessEntityId = null
    ): array {
        $direction = $transaction->direction;
        $counterparty = TransactionPayerResolver::paidByLabel($transaction->paid_by);
        $counterparty = $counterparty !== '' ? $counterparty : '—';
        $vendor = trim((string) ($transaction->vendor_display ?? ''));
        $vendor = $vendor !== '' ? $vendor : '—';

        $typeLabel = $transaction->transaction_type === Transaction::TYPE_SPLIT
            ? 'Split remittance'
            : (Transaction::allTypes()[(string) $transaction->transaction_type]
                ?? (string) $transaction->transaction_type);

        $sourceEntityId = (int) ($transaction->business_entity_id ?? 0);

        return [
            'booking_entity_name' => (string) ($transaction->businessEntity?->legal_name ?? '—'),
            'paid_by' => $direction === 'income' ? $vendor : $counterparty,
            'received_by' => $direction === 'income' ? $counterparty : $vendor,
            'bank_account' => $this->transactionBankAccountLabel($transaction, $journalBusinessEntityId),
            'transaction_type' => $typeLabel,
            'vendor_name' => $vendor,
            'asset_name' => (string) ($transaction->asset?->name ?? '—'),
            'source_type' => 'transaction',
            'source_id' => (int) $transaction->id,
            'source_entity_id' => $sourceEntityId > 0 ? $sourceEntityId : null,
        ];
    }

    /**
     * @return array{
     *   source_type: 'transaction'|'invoice'|'journal'|'asset'|null,
     *   source_id: int|null,
     *   source_entity_id: int|null
     * }
     */
    private function accountTransactionSourceFromJournal(JournalEntry $entry): array
    {
        $journalEntityId = (int) $entry->business_entity_id;
        $none = [
            'source_type' => null,
            'source_id' => null,
            'source_entity_id' => null,
        ];

        if ($entry->source_type === null) {
            return (int) $entry->id > 0
                ? [
                    'source_type' => 'journal',
                    'source_id' => (int) $entry->id,
                    'source_entity_id' => $journalEntityId > 0 ? $journalEntityId : null,
                ]
                : $none;
        }

        $type = match ($entry->source_type) {
            Transaction::class => 'transaction',
            Invoice::class => 'invoice',
            Asset::class => 'asset',
            default => null,
        };
        $sourceId = (int) ($entry->source_id ?? 0);

        if ($type === null || $sourceId < 1) {
            return $none;
        }

        // The invoice and asset pages 404 unless the URL entity owns the record, so prefer the
        // loaded source's entity, and give no link when the source row no longer exists.
        $sourceLoaded = $entry->relationLoaded('source');
        $source = $sourceLoaded ? $entry->source : null;
        if ($sourceLoaded && $source === null) {
            return $none;
        }

        $sourceEntityId = (int) ($source?->business_entity_id ?? $journalEntityId);

        return [
            'source_type' => $type,
            'source_id' => $sourceId,
            'source_entity_id' => $sourceEntityId > 0 ? $sourceEntityId : null,
        ];
    }

    private function transactionBankAccountLabel(Transaction $transaction, ?int $journalBusinessEntityId = null): string
    {
        $bookerId = (int) $transaction->business_entity_id;
        $counterpartyEntityId = $this->lenderEntityIdFromPaidBy($transaction);

        if ($counterpartyEntityId !== null && $counterpartyEntityId !== $bookerId) {
            $isBookingEntityJournal = $journalBusinessEntityId === null
                || $journalBusinessEntityId === $bookerId;

            if ($isBookingEntityJournal) {
                return '—';
            }
        }

        $bankAccount = $transaction->bankAccount;
        if ($bankAccount) {
            $bankEntityId = (int) ($bankAccount->business_entity_id ?? $bookerId);
            if ($journalBusinessEntityId !== null && $bankEntityId !== $journalBusinessEntityId) {
                return '—';
            }

            $label = (string) $bankAccount->bank_name;
            if ($bankAccount->account_name) {
                $label .= ' ('.$bankAccount->account_name.')';
            }
            $entityName = $bankAccount->businessEntity?->legal_name
                ?? $transaction->businessEntity?->legal_name;
            if ($entityName) {
                $label .= ' — '.$entityName;
            }

            return $label;
        }

        if ($counterpartyEntityId !== null
            && $journalBusinessEntityId !== null
            && $journalBusinessEntityId === $counterpartyEntityId) {
            $paidByLabel = TransactionPayerResolver::paidByLabel($transaction->paid_by);
            if ($paidByLabel !== '') {
                return $paidByLabel.' account';
            }
        }

        return '—';
    }

    /**
     * Cross-entity paid/received flows post cash to the booking entity's bank GL, but cash actually
     * moved through another entity's account — omit those bank/cash lines on the booker's report.
     */
    private function shouldOmitCrossEntityBankCashLine(ChartOfAccount $account, JournalEntry $entry): bool
    {
        if (! $this->isBankOrCashChartAccount($account)) {
            return false;
        }

        $source = $entry->relationLoaded('source') ? $entry->source : null;
        if (! $source instanceof Transaction || $source->payment_status !== 'paid') {
            return false;
        }

        $bookerId = (int) $source->business_entity_id;
        $counterpartyEntityId = $this->lenderEntityIdFromPaidBy($source);

        if ($counterpartyEntityId === null || $counterpartyEntityId === $bookerId) {
            return false;
        }

        return (int) $entry->business_entity_id === $bookerId;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function mergeDirectorLoanLineWithTransactionDetails(Transaction $transaction, array $line): array
    {
        $reportingEntityId = (int) ($line['reporting_business_entity_id'] ?? $transaction->business_entity_id);

        return array_merge(
            $this->accountTransactionDetailsFromTransaction($transaction, $reportingEntityId),
            $line
        );
    }

    /**
     * True for the standard cash at bank CoA and typical Bank/Cash current-asset names (matches Transaction posting targets).
     */
    private function isBankOrCashChartAccount(ChartOfAccount $account): bool
    {
        $code = trim((string) $account->account_code);
        if (in_array($code, ['1000', '1100'], true)) {
            return true;
        }

        if ($account->account_type !== 'asset' || $account->account_category !== 'current_asset') {
            return false;
        }

        $name = strtolower((string) $account->account_name);

        return str_contains($name, 'bank') || str_contains($name, 'cash');
    }

    /**
     * Director / intercompany entity loan (e.g. 2500) — match CoA or name.
     */
    private function isDirectorEntityLoanAccount(ChartOfAccount $account): bool
    {
        if (trim((string) $account->account_code) === '2500') {
            return true;
        }
        $n = strtolower((string) $account->account_name);

        return str_contains($n, 'director') && str_contains($n, 'loan');
    }

    /**
     * Director / entity loan (2500) activity for reports:
     * - Intercompany paid_by be:{other} (two mirrored lines)
     * - Same-entity director_funds / cash (and orphan bank_account with no bank) operating posts (one line)
     * Bank-received operating income (rent etc.) is never synthesised here, even when the bank
     * is owned by another entity — that cash is not a director loan.
     * Explicit director_loan_* types stay on the manual GL path (opening + in-period journal lines).
     *
     * @param  array<int>  $ids
     * @return array{account: ChartOfAccount, is_director_entity_loan: true, opening_balance: float, lines: list<array<string, mixed>>, closing_balance: float}
     */
    private function buildDirectorEntityLoanAccountBlock(
        ChartOfAccount $account,
        array $ids,
        string $startDate,
        string $endDate
    ): array {
        $startC = Carbon::parse($startDate);
        $asOfBefore = $startC->copy()->subDay()->toDateString();

        $incomeTypeKeys = array_keys(Transaction::$incomeTypes);
        // Explicit director-loan types use manual GL; synthetic lines cover operating funding via 2500.
        $excludeSyntheticDirectorLoan = $this->directorLoanExplicitTransactionTypes();

        // Include flows where the booking entity is in scope OR the paying entity (paid_by be:{id}) is in scope.
        $candidates = Transaction::query()
            ->where('payment_status', 'paid')
            ->whereNotNull('paid_by')
            ->where('paid_by', 'like', 'be:%')
            ->where(function ($q) use ($ids) {
                $q->whereIn('business_entity_id', $ids);
                foreach ($ids as $id) {
                    $q->orWhere('paid_by', 'be:'.(int) $id);
                }
                $q->orWhereIn('related_entity_id', $ids);
            })
            ->with(['businessEntity', 'bankAccount.businessEntity', 'asset', 'lines'])
            ->get();

        $crossEntity = $candidates
            ->filter(function (Transaction $t) use ($excludeSyntheticDirectorLoan) {
                if (in_array($t->transaction_type, $excludeSyntheticDirectorLoan, true)) {
                    return false;
                }
                if (! preg_match('/^be:(\d+)$/', (string) $t->paid_by, $m)) {
                    return false;
                }

                return (int) $m[1] !== (int) $t->business_entity_id;
            })
            ->values();

        // Same-entity director_funds / cash (and bank_account with null bank) that post Dr/Cr 2500.
        $directorFundsFunded = $this->directorFundsOperatingTransactionsForLoanReport($ids, $excludeSyntheticDirectorLoan);

        $throughEndPaidBy = $crossEntity->filter(function (Transaction $t) use ($endDate) {
            return $this->transactionEffectivePaymentAt($t)->toDateString() <= $endDate;
        })->values();

        $throughEndPaidByIds = $throughEndPaidBy->pluck('id')->all();

        $throughEndDirectorFunds = $directorFundsFunded->filter(function (Transaction $t) use ($endDate, $throughEndPaidByIds) {
            if (in_array($t->id, $throughEndPaidByIds, true)) {
                return false;
            }

            return $this->transactionEffectivePaymentAt($t)->toDateString() <= $endDate;
        })->values();

        $sortKey = function (Transaction $t): string {
            $d = $this->transactionEffectivePaymentAt($t);
            $ds = $d->format('Y-m-d');

            return $ds.'-'.str_pad((string) $t->id, 10, '0', STR_PAD_LEFT);
        };

        $throughEnd = $throughEndPaidBy
            ->merge($throughEndDirectorFunds)
            ->unique('id')
            ->sortBy($sortKey)
            ->values();

        $directorFundsIds = $throughEndDirectorFunds->pluck('id')->all();

        $lenderIds = [];
        foreach ($throughEnd as $t) {
            if (in_array($t->id, $directorFundsIds, true)) {
                continue;
            }
            if ($this->isBankReceivedOperatingIncomeForDirectorLoanReport(
                $t,
                $incomeTypeKeys,
                $excludeSyntheticDirectorLoan
            )) {
                continue;
            }
            $cid = $this->counterpartyBusinessEntityIdForDirectorLoanReport($t);
            if ($cid !== null) {
                $lenderIds[$cid] = true;
            }
        }
        $lendersById = $lenderIds === []
            ? collect()
            : BusinessEntity::query()->whereIn('id', array_keys($lenderIds))->get()->keyBy('id');

        $lineData = [];

        foreach ($throughEnd as $t) {
            $gross = $this->transactionGrossAmount($t);
            $borrowerEntity = $t->businessEntity;
            $borrowerName = (string) ($borrowerEntity?->legal_name ?? '');

            $at = $this->transactionEffectivePaymentAt($t);
            $isRepayment = $t->transaction_type === 'director_loan_repayment';

            $ref = $t->invoice_number;
            if ($ref === null || $ref === '') {
                $ref = 'TXN-'.str_pad((string) $t->id, 8, '0', STR_PAD_LEFT);
            }
            $desc = trim((string) ($t->description ?? ''));
            $isDirectorFundsLeg = in_array($t->id, $directorFundsIds, true);
            $baseDesc = $desc !== ''
                ? $desc
                : ($isDirectorFundsLeg ? 'Director funds movement' : 'Intercompany loan movement');

            $refStr = (string) $ref;
            $isOperatingIncome = $this->isOperatingIncomeForDirectorLoanReport(
                $t,
                $incomeTypeKeys,
                $excludeSyntheticDirectorLoan
            );

            // Same-entity director funds / cash: one 2500 leg on the booking entity (matches posting).
            if ($isDirectorFundsLeg) {
                $otherParty = TransactionPayerResolver::paidByLabel($t->paid_by);
                if ($otherParty === '') {
                    $otherParty = $t->nonBankFundingAccountLabel();
                }
                $lineData[] = $this->mergeDirectorLoanLineWithTransactionDetails($t, [
                    'date' => $at,
                    'reference' => $refStr,
                    'description' => $baseDesc,
                    'entity_name' => $borrowerName,
                    'reporting_business_entity_id' => (int) $t->business_entity_id,
                    'is_director_loan_line' => true,
                    'other_party' => $otherParty,
                    'debit' => $isOperatingIncome ? $gross : null,
                    'credit' => $isOperatingIncome ? null : $gross,
                ]);

                continue;
            }

            if ($this->isBankReceivedOperatingIncomeForDirectorLoanReport(
                $t,
                $incomeTypeKeys,
                $excludeSyntheticDirectorLoan
            )) {
                continue;
            }

            $lenderPayerId = $this->counterpartyBusinessEntityIdForDirectorLoanReport($t);
            if ($lenderPayerId === null) {
                continue;
            }
            $lenderEntity = $lendersById->get($lenderPayerId);
            $lenderName = $lenderEntity?->legal_name
                ?? TransactionPayerResolver::paidByLabel($t->paid_by);

            if ($isRepayment) {
                $lineData[] = $this->mergeDirectorLoanLineWithTransactionDetails($t, [
                    'date' => $at,
                    'reference' => $refStr,
                    'description' => $baseDesc,
                    'entity_name' => $borrowerName,
                    'reporting_business_entity_id' => (int) $t->business_entity_id,
                    'is_director_loan_line' => true,
                    'other_party' => $lenderName,
                    'debit' => $gross,
                    'credit' => null,
                ]);
                $lineData[] = $this->mergeDirectorLoanLineWithTransactionDetails($t, [
                    'date' => $at,
                    'reference' => $refStr,
                    'description' => $baseDesc,
                    'entity_name' => $lenderName,
                    'reporting_business_entity_id' => (int) $lenderPayerId,
                    'is_director_loan_line' => true,
                    'other_party' => $borrowerName,
                    'debit' => null,
                    'credit' => $gross,
                    'lender_leg' => true,
                ]);
            } elseif ($isOperatingIncome) {
                // Clearing entry: Dr earning entity, Cr entity whose bank received the cash (see cross-entity income journals).
                $lineData[] = $this->mergeDirectorLoanLineWithTransactionDetails($t, [
                    'date' => $at,
                    'reference' => $refStr,
                    'description' => $baseDesc,
                    'entity_name' => $borrowerName,
                    'reporting_business_entity_id' => (int) $t->business_entity_id,
                    'is_director_loan_line' => true,
                    'other_party' => $lenderName,
                    'debit' => $gross,
                    'credit' => null,
                ]);
                $lineData[] = $this->mergeDirectorLoanLineWithTransactionDetails($t, [
                    'date' => $at,
                    'reference' => $refStr,
                    'description' => $baseDesc,
                    'entity_name' => $lenderName,
                    'reporting_business_entity_id' => (int) $lenderPayerId,
                    'is_director_loan_line' => true,
                    'other_party' => $borrowerName,
                    'debit' => null,
                    'credit' => $gross,
                ]);
            } else {
                $lineData[] = $this->mergeDirectorLoanLineWithTransactionDetails($t, [
                    'date' => $at,
                    'reference' => $refStr,
                    'description' => $baseDesc,
                    'entity_name' => $borrowerName,
                    'reporting_business_entity_id' => (int) $t->business_entity_id,
                    'is_director_loan_line' => true,
                    'other_party' => $lenderName,
                    'debit' => null,
                    'credit' => $gross,
                ]);
                $lineData[] = $this->mergeDirectorLoanLineWithTransactionDetails($t, [
                    'date' => $at,
                    'reference' => $refStr,
                    'description' => $baseDesc,
                    'entity_name' => $lenderName,
                    'reporting_business_entity_id' => (int) $lenderPayerId,
                    'is_director_loan_line' => true,
                    'other_party' => $borrowerName,
                    'debit' => $gross,
                    'credit' => null,
                ]);
            }
        }

        $entitiesForScope = BusinessEntity::query()->whereIn('id', $ids)->get();

        $scopedLines = array_values(array_filter(
            $lineData,
            fn (array $ld) => $this->directorLoanSyntheticLineMatchesEntityScope($ld, $ids, $entitiesForScope)
        ));

        $syntheticBeforeStart = 0.0;
        $inPeriodLineData = [];
        foreach ($scopedLines as $ld) {
            $lineDate = $this->directorLoanLineDateString($ld);
            if ($lineDate < $startDate) {
                $syntheticBeforeStart += (float) ($ld['credit'] ?? 0) - (float) ($ld['debit'] ?? 0);

                continue;
            }
            if ($lineDate <= $endDate) {
                $inPeriodLineData[] = $ld;
            }
        }

        // Synthetics cover operating 2500 posts (director funds / cross-entity). Explicit
        // director_loan_* types and manual journals are real GL — include them in opening
        // (as-of day before start) and as in-period lines so closing is not stuck at 1970.
        $openingBalance = $this->liabilityOwedFromGl(
            $this->getDirectorLoanManualGlBalanceAsOf($account->id, $asOfBefore, $ids)
        ) + $syntheticBeforeStart;

        foreach ($this->directorLoanManualGlReportLines($account->id, $ids, $startDate, $endDate) as $glLine) {
            $inPeriodLineData[] = $glLine;
        }

        usort($inPeriodLineData, function (array $a, array $b): int {
            $dateCmp = $this->directorLoanLineDateString($a) <=> $this->directorLoanLineDateString($b);
            if ($dateCmp !== 0) {
                return $dateCmp;
            }

            return strcmp((string) ($a['reference'] ?? ''), (string) ($b['reference'] ?? ''));
        });

        $running = $openingBalance;
        foreach ($inPeriodLineData as &$ld) {
            if (! empty($ld['lender_leg']) && $ld['lender_leg'] === true) {
                $ld['running_balance'] = 0.0 - $running;
                $ld['lender_leg'] = false;

                continue;
            }
            $c = (float) ($ld['credit'] ?? 0);
            $d = (float) ($ld['debit'] ?? 0);
            $running += $c - $d;
            $ld['running_balance'] = $running;
        }
        unset($ld);

        $closingBalance = $running;
        if (count($inPeriodLineData) === 0) {
            $closingBalance = $openingBalance;
        }

        return [
            'account' => $account,
            'is_director_entity_loan' => true,
            'opening_balance' => $openingBalance,
            'lines' => $inPeriodLineData,
            'closing_balance' => $closingBalance,
        ];
    }

    private function directorLoanLineDateString(array $line): string
    {
        $date = $line['date'];
        if ($date instanceof \DateTimeInterface) {
            return $date->format('Y-m-d');
        }

        return Carbon::parse($date)->toDateString();
    }

    /**
     * GL stores net as debits minus credits. For 2500 (liability), “amount owed” = −(D − C).
     */
    private function liabilityOwedFromGl(float $debitLessCredit): float
    {
        return 0.0 - $debitLessCredit;
    }

    /**
     * Director/entity loan GL excluding auto-posted operating Transaction journals (those are
     * reported via synthetic lines in buildDirectorEntityLoanAccountBlock). Includes explicit
     * director_loan_* types and non-transaction / manual journals.
     *
     * @param  array<int>  $entityIds
     */
    private function getDirectorLoanManualGlBalanceAsOf(int $accountId, string $asOfDate, array $entityIds): float
    {
        $debits = (float) $this->directorLoanManualGlLinesQuery($accountId, $entityIds, asOfDate: $asOfDate)
            ->sum('debit_amount');
        $credits = (float) $this->directorLoanManualGlLinesQuery($accountId, $entityIds, asOfDate: $asOfDate)
            ->sum('credit_amount');

        return $debits - $credits;
    }

    /**
     * In-period 2500 journal lines for the director-loan report (owed convention: credit increases).
     *
     * @param  array<int>  $entityIds
     * @return list<array<string, mixed>>
     */
    private function directorLoanManualGlReportLines(int $accountId, array $entityIds, string $startDate, string $endDate): array
    {
        $lines = $this->directorLoanManualGlLinesQuery(
            $accountId,
            $entityIds,
            asOfDate: $endDate,
            fromDate: $startDate,
        )
            ->with([
                'chartOfAccount',
                'journalEntry.businessEntity',
                'journalEntry.source' => function ($morphTo) {
                    $morphTo->morphWith([
                        Transaction::class => ['businessEntity', 'bankAccount.businessEntity', 'asset', 'lines'],
                        Invoice::class => ['lines'],
                    ]);
                },
            ])
            ->get();

        $grossGst = new AccountTransactionGrossGst;
        $mapped = [];
        foreach ($lines as $line) {
            $entry = $line->journalEntry;
            if ($entry === null) {
                continue;
            }

            $debit = (float) ($line->debit_amount ?? 0);
            $credit = (float) ($line->credit_amount ?? 0);
            $tax = $grossGst->forJournalLine($line);
            $base = [
                'date' => $entry->entry_date,
                'reference' => $this->accountTransactionReference($entry),
                'description' => $this->accountTransactionDescription($line),
                'entity_name' => (string) ($entry->businessEntity?->legal_name ?? ''),
                'reporting_business_entity_id' => (int) $entry->business_entity_id,
                'is_director_loan_line' => true,
                'debit' => $debit > 0 ? $debit : null,
                'credit' => $credit > 0 ? $credit : null,
                'gross' => $tax['gross'],
                'gst' => $tax['gst'],
            ];

            $source = $entry->relationLoaded('source') ? $entry->source : null;
            if ($source instanceof Transaction) {
                $mapped[] = $this->mergeDirectorLoanLineWithTransactionDetails($source, $base);

                continue;
            }

            $mapped[] = array_merge($this->accountTransactionLineDetails($entry), $base);
        }

        return $mapped;
    }

    /**
     * @param  array<int>  $entityIds
     * @return Builder<JournalLine>
     */
    private function directorLoanManualGlLinesQuery(
        int $accountId,
        array $entityIds,
        ?string $asOfDate = null,
        ?string $fromDate = null
    ): Builder {
        $directorLoanTypes = $this->directorLoanExplicitTransactionTypes();

        return JournalLine::query()
            ->where('chart_of_account_id', $accountId)
            ->whereHas('journalEntry', function ($query) use ($entityIds, $directorLoanTypes, $asOfDate, $fromDate) {
                $query->whereIn('business_entity_id', $entityIds);
                if ($fromDate !== null) {
                    $query->where('entry_date', '>=', $fromDate);
                }
                if ($asOfDate !== null) {
                    $query->where('entry_date', '<=', $asOfDate);
                }
                $this->applyBalancedPostedJournalConstraints($query);
                $query->where(function ($q) use ($directorLoanTypes) {
                    $q->whereNull('source_type')
                        ->orWhere('source_type', '!=', Transaction::class)
                        ->orWhere(function ($q2) use ($directorLoanTypes) {
                            $q2->where('source_type', Transaction::class)
                                ->whereHasMorph('source', [Transaction::class], function ($tq) use ($directorLoanTypes) {
                                    $tq->whereIn('transaction_type', $directorLoanTypes);
                                });
                        });
                });
            });
    }

    /**
     * Explicit director-loan transaction types booked directly to 2500 (not via fundingSideLine).
     *
     * @return list<string>
     */
    private function directorLoanExplicitTransactionTypes(): array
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

    /**
     * Paid operating transactions funded by director_funds / cash (or orphan bank_account channel)
     * that post a same-entity 2500 journal — excludes cross-entity be:{other} (handled separately).
     *
     * @param  array<int>  $entityIds
     * @param  list<string>  $excludeTypes
     * @return Collection<int, Transaction>
     */
    private function directorFundsOperatingTransactionsForLoanReport(array $entityIds, array $excludeTypes): Collection
    {
        return Transaction::query()
            ->where('payment_status', 'paid')
            ->whereIn('business_entity_id', $entityIds)
            ->whereNotIn('transaction_type', $excludeTypes)
            ->where(function ($q) {
                $q->whereIn('payment_channel', [
                    Transaction::PAYMENT_CHANNEL_DIRECTOR_FUNDS,
                    Transaction::PAYMENT_CHANNEL_CASH,
                ])->orWhere(function ($q2) {
                    $q2->where('payment_channel', Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT)
                        ->whereNull('bank_account_id');
                });
            })
            ->with(['businessEntity', 'bankAccount.businessEntity', 'asset', 'lines'])
            ->get()
            ->filter(function (Transaction $t) {
                if (! preg_match('/^be:(\d+)$/', (string) $t->paid_by, $m)) {
                    return true;
                }

                // Cross-entity be:{other} already has mirrored synthetic lines.
                return (int) $m[1] === (int) $t->business_entity_id;
            })
            ->values();
    }

    private function lenderEntityIdFromPaidBy(Transaction $t): ?int
    {
        if (! preg_match('/^be:(\d+)$/', (string) $t->paid_by, $m)) {
            return null;
        }

        return (int) $m[1];
    }

    private function hasPayerEntityBankJournal(Transaction $transaction): bool
    {
        $payerId = $this->lenderEntityIdFromPaidBy($transaction);
        if ($payerId === null || $payerId === (int) $transaction->business_entity_id) {
            return false;
        }

        $ref = 'TXN-'.str_pad((string) $transaction->id, 8, '0', STR_PAD_LEFT).'-PAY';

        return JournalEntry::query()->where('reference_number', $ref)->exists();
    }

    /**
     * @param  array<int>  $entityIds
     */
    private function crossEntityPayerBankSyntheticNet(array $entityIds, string $asOfDate): float
    {
        $net = 0.0;

        foreach ($this->crossEntityPaidByTransactionsForScope($entityIds) as $transaction) {
            if ($this->hasPayerEntityBankJournal($transaction)) {
                continue;
            }

            if ($this->transactionEffectivePaymentAt($transaction)->toDateString() > $asOfDate) {
                continue;
            }

            $amounts = $this->crossEntityPayerBankLineAmounts($transaction);
            $net += $amounts['debit'] - $amounts['credit'];
        }

        return $net;
    }

    /**
     * @param  array<int>  $entityIds
     * @return list<array<string, mixed>>
     */
    private function crossEntityPayerBankSyntheticLinesForPeriod(
        array $entityIds,
        string $startDate,
        string $endDate
    ): array {
        $lines = [];

        foreach ($this->crossEntityPaidByTransactionsForScope($entityIds) as $transaction) {
            if ($this->hasPayerEntityBankJournal($transaction)) {
                continue;
            }

            $paymentDate = $this->transactionEffectivePaymentAt($transaction)->toDateString();
            if ($paymentDate < $startDate || $paymentDate > $endDate) {
                continue;
            }

            $payerId = $this->lenderEntityIdFromPaidBy($transaction);
            if ($payerId === null) {
                continue;
            }

            $amounts = $this->crossEntityPayerBankLineAmounts($transaction);
            $details = $this->accountTransactionDetailsFromTransaction($transaction, $payerId);
            $ref = $transaction->invoice_number;
            if ($ref === null || $ref === '') {
                $ref = 'TXN-'.str_pad((string) $transaction->id, 8, '0', STR_PAD_LEFT);
            }

            $lines[] = array_merge($details, [
                'date' => $this->transactionEffectivePaymentAt($transaction),
                'reference' => (string) $ref,
                'description' => (string) ($transaction->description ?? 'Cross-entity cash movement'),
                'entity_name' => $details['booking_entity_name'],
                'debit' => $amounts['debit'] > 0 ? $amounts['debit'] : null,
                'credit' => $amounts['credit'] > 0 ? $amounts['credit'] : null,
                'is_cross_entity_payer_bank_line' => true,
            ]);
        }

        return $lines;
    }

    /**
     * @return array{debit: float, credit: float}
     */
    private function crossEntityPayerBankLineAmounts(Transaction $transaction): array
    {
        $gross = $this->transactionGrossAmount($transaction);
        $isIncome = $transaction->direction === 'income';

        if ($isIncome) {
            return ['debit' => $gross, 'credit' => 0.0];
        }

        return ['debit' => 0.0, 'credit' => $gross];
    }

    /**
     * Paid / received-by entity flows where cash moved through another entity's bank.
     *
     * @param  array<int>  $entityIds
     * @return Collection<int, Transaction>
     */
    private function crossEntityPaidByTransactionsForScope(array $entityIds)
    {
        $excludeTypes = $this->directorLoanExplicitTransactionTypes();

        return Transaction::query()
            ->where('payment_status', 'paid')
            ->whereNotNull('paid_by')
            ->where('paid_by', 'like', 'be:%')
            ->where(function ($q) use ($entityIds) {
                foreach ($entityIds as $id) {
                    $q->orWhere('paid_by', 'be:'.(int) $id);
                }
            })
            ->whereNotIn('transaction_type', $excludeTypes)
            ->with(['businessEntity', 'bankAccount.businessEntity', 'asset', 'lines'])
            ->get()
            ->filter(function (Transaction $t) use ($entityIds) {
                $payerId = $this->lenderEntityIdFromPaidBy($t);

                return $payerId !== null
                    && $payerId !== (int) $t->business_entity_id
                    && in_array($payerId, $entityIds, true);
            })
            ->values();
    }

    /**
     * Counterparty for synthetic director / entity loan lines: paid_by be:{other} only.
     * Bank-account ownership is not a director-loan counterparty (shared offset / HO bank).
     */
    private function counterpartyBusinessEntityIdForDirectorLoanReport(Transaction $t): ?int
    {
        $fromBe = $this->lenderEntityIdFromPaidBy($t);
        if ($fromBe !== null && $fromBe !== (int) $t->business_entity_id) {
            return $fromBe;
        }

        return null;
    }

    /**
     * Rent and other operating income that already hit a bank is not a director-loan synthetic,
     * even when paid_by is another entity or payment_channel is third party.
     *
     * @param  list<string>  $incomeTypeKeys
     * @param  list<string>  $excludeTypes
     */
    private function isBankReceivedOperatingIncomeForDirectorLoanReport(
        Transaction $t,
        array $incomeTypeKeys,
        array $excludeTypes
    ): bool {
        if (! $this->isOperatingIncomeForDirectorLoanReport($t, $incomeTypeKeys, $excludeTypes)) {
            return false;
        }

        return $t->bank_account_id !== null
            && ! Transaction::usesDirectorLoanFundingChannel($t->payment_channel);
    }

    /**
     * @param  list<string>  $incomeTypeKeys
     * @param  list<string>  $excludeTypes
     */
    private function isOperatingIncomeForDirectorLoanReport(
        Transaction $t,
        array $incomeTypeKeys,
        array $excludeTypes
    ): bool {
        if ($t->transaction_type === Transaction::TYPE_SPLIT) {
            return $t->direction === 'income';
        }

        return in_array($t->transaction_type, $incomeTypeKeys, true)
            && ! in_array($t->transaction_type, $excludeTypes, true);
    }

    /**
     * Cash scale for synthetic director-loan lines — must match the cash amount
     * TransactionPostingService funds the journal with (`Transaction::cashParts()`).
     */
    private function transactionGrossAmount(Transaction $transaction): float
    {
        return $transaction->cashParts()['cash'];
    }

    private function transactionEffectivePaymentAt(Transaction $transaction): Carbon
    {
        if ($transaction->paid_at) {
            return Carbon::parse($transaction->paid_at);
        }

        return Carbon::parse($transaction->date);
    }

    /**
     * @param  list<int>|null  $businessEntityIds
     */
    public function getActiveChartOfAccounts(?array $businessEntityIds = null): EloquentCollection
    {
        return ChartOfAccount::query()
            ->availableForEntities($businessEntityIds ?? [])
            ->where('is_active', true)
            ->orderBy('account_code')
            ->get();
    }

    /**
     * @param  int|array<int>  $businessEntityIdOrIds
     */
    public function generateCashFlow(int|array $businessEntityIdOrIds, string $startDate, string $endDate): array
    {
        $ids = $this->normalizeEntityIds($businessEntityIdOrIds);

        $operatingIncome = $this->applyCashBasisInvoiceIncome(
            $this->getAccountBalancesByCategory($ids, 'operating_income', $startDate, $endDate),
            $ids,
            $startDate,
            $endDate
        );
        $operatingExpenses = $this->getAccountBalancesByCategory($ids, 'operating_expense', $startDate, $endDate);
        $fixedAssets = $this->getAccountBalancesByCategory($ids, 'fixed_asset', $startDate, $endDate);
        $liabilities = $this->getAccountBalancesByCategory($ids, 'current_liability', $startDate, $endDate);
        $longTermLiabilities = $this->getAccountBalancesByCategory($ids, 'long_term_liability', $startDate, $endDate);
        [$operatingTaxAccounts, $liabilities] = $this->extractCashFlowOperatingTaxAccounts($liabilities);
        $operatingExpenses = $this->mergeCashFlowAccountGroups($operatingExpenses, $operatingTaxAccounts);

        return $this->appendEntityScopeToReport([
            'period' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'operating_activities' => [
                'income' => $operatingIncome,
                'expenses' => $operatingExpenses,
                'net_cash_flow' => -$operatingIncome['total'] - $operatingExpenses['total'],
            ],
            'investing_activities' => [
                'fixed_assets' => $fixedAssets,
                'net_cash_flow' => -$fixedAssets['total'],
            ],
            'financing_activities' => [
                'liabilities' => $liabilities,
                'long_term_liabilities' => $longTermLiabilities,
                'net_cash_flow' => $liabilities['total'] + $longTermLiabilities['total'],
            ],
        ], $ids);
    }

    /**
     * Operating income on cash flow counts invoice amounts only when received.
     * Invoice issue still credits the line account on the accrual ledger; payment
     * later clears AR and does not touch that income account. Paid bank income
     * rows stay on the GL figure.
     *
     * @param  array{accounts: list<array{account: ChartOfAccount, balance: float}>, total: float}  $operatingIncome
     * @param  array<int>  $entityIds
     * @return array{accounts: list<array{account: ChartOfAccount, balance: float}>, total: float}
     */
    private function applyCashBasisInvoiceIncome(array $operatingIncome, array $entityIds, string $startDate, string $endDate): array
    {
        $total = 0.0;

        foreach ($operatingIncome['accounts'] as $index => $row) {
            $account = $row['account'];
            $balance = (float) $row['balance'];

            $invoiceMovement = $this->invoiceIssueMovementOnAccount(
                (int) $account->id,
                $startDate,
                $endDate,
                $entityIds
            );
            $receivedNet = $this->invoicePaymentIncomeReceived(
                $account,
                $entityIds,
                $startDate,
                $endDate
            );
            $balance = round($balance - $invoiceMovement - $receivedNet, 2);
            $operatingIncome['accounts'][$index]['balance'] = $balance;

            $total += $balance;
        }

        $operatingIncome['total'] = round($total, 2);

        return $operatingIncome;
    }

    /**
     * @param  array<int>  $entityIds
     */
    private function invoiceIssueMovementOnAccount(int $accountId, string $startDate, string $endDate, array $entityIds): float
    {
        $debits = JournalLine::query()
            ->where('chart_of_account_id', $accountId)
            ->whereHas('journalEntry', function ($query) use ($startDate, $endDate, $entityIds) {
                $query->whereIn('business_entity_id', $entityIds)
                    ->where('entry_date', '>=', $startDate)
                    ->where('entry_date', '<=', $endDate)
                    ->where('source_type', Invoice::class);
                $this->applyBalancedPostedJournalConstraints($query);
            })
            ->sum('debit_amount');

        $credits = JournalLine::query()
            ->where('chart_of_account_id', $accountId)
            ->whereHas('journalEntry', function ($query) use ($startDate, $endDate, $entityIds) {
                $query->whereIn('business_entity_id', $entityIds)
                    ->where('entry_date', '>=', $startDate)
                    ->where('entry_date', '<=', $endDate)
                    ->where('source_type', Invoice::class);
                $this->applyBalancedPostedJournalConstraints($query);
            })
            ->sum('credit_amount');

        return (float) $debits - (float) $credits;
    }

    /**
     * Net invoice income collected on receipts in the period for one account.
     *
     * @param  array<int>  $entityIds
     */
    private function invoicePaymentIncomeReceived(
        ChartOfAccount $incomeAccount,
        array $entityIds,
        string $startDate,
        string $endDate
    ): float {
        $allocations = InvoicePaymentAllocation::query()
            ->whereHas('invoice', function ($query) use ($entityIds) {
                $query->whereIn('business_entity_id', $entityIds)
                    ->where('is_posted', true);
            })
            ->whereHas('transaction', function ($query) use ($startDate, $endDate) {
                $query->where('payment_status', Transaction::PAYMENT_STATUS_PAID)
                    ->where(function ($dates) use ($startDate, $endDate) {
                        $dates->where(function ($paidAt) use ($startDate, $endDate) {
                            $paidAt->whereNotNull('paid_at')
                                ->whereDate('paid_at', '>=', $startDate)
                                ->whereDate('paid_at', '<=', $endDate);
                        })->orWhere(function ($fallback) use ($startDate, $endDate) {
                            $fallback->whereNull('paid_at')
                                ->whereDate('date', '>=', $startDate)
                                ->whereDate('date', '<=', $endDate);
                        });
                    });
            })
            ->with(['invoice.lines', 'invoice.paymentAllocations.transaction', 'transaction'])
            ->get();

        $received = 0.0;

        foreach ($allocations as $allocation) {
            $invoice = $allocation->invoice;
            if (! $invoice instanceof Invoice) {
                continue;
            }

            $incomeNet = $this->invoiceIncomeNet($invoice, $incomeAccount);
            $received += $this->invoiceAllocationBasisShare($allocation, $invoice, $incomeNet);
        }

        return round($received, 2);
    }

    private function invoiceIncomeNet(Invoice $invoice, ChartOfAccount $incomeAccount): float
    {
        $lines = $invoice->relationLoaded('lines') ? $invoice->lines : $invoice->lines()->get();
        $net = 0.0;

        foreach ($lines as $line) {
            if (! $this->invoiceLinePostsToIncomeAccount($line, $incomeAccount)) {
                continue;
            }

            $net += $this->invoiceLineNetAmount($line);
        }

        return round($net, 2);
    }

    private function invoiceLinePostsToIncomeAccount(InvoiceLine $line, ChartOfAccount $incomeAccount): bool
    {
        $code = trim((string) $line->account_code);

        if ($code === '') {
            $code = '4100';
        }

        return $code === (string) $incomeAccount->account_code;
    }

    private function invoiceLineNetAmount(InvoiceLine $line): float
    {
        $rate = (float) $line->gst_rate;
        $lineTotal = (float) $line->line_total;

        if ($rate <= 0) {
            return round($lineTotal, 2);
        }

        return round($lineTotal / (1 + $rate), 2);
    }

    /**
     * GST Clearing, PAYG Payable, and Income Tax Payable are operating tax settlements on cash flow.
     *
     * @param  array{accounts: list<array{account: ChartOfAccount, balance: float}>, total: float}  $liabilities
     * @return array{0: array{accounts: list<array{account: ChartOfAccount, balance: float}>, total: float}, 1: array{accounts: list<array{account: ChartOfAccount, balance: float}>, total: float}}
     */
    private function extractCashFlowOperatingTaxAccounts(array $liabilities): array
    {
        $operating = ['accounts' => [], 'total' => 0.0];
        $remaining = ['accounts' => [], 'total' => 0.0];

        foreach ($liabilities['accounts'] as $row) {
            $code = (string) $row['account']->account_code;
            $balance = (float) $row['balance'];

            if (in_array($code, ['2100', '0510', '2120'], true)) {
                $operating['accounts'][] = $row;
                $operating['total'] += $balance;

                continue;
            }

            $remaining['accounts'][] = $row;
            $remaining['total'] += $balance;
        }

        $operating['total'] = round($operating['total'], 2);
        $remaining['total'] = round($remaining['total'], 2);

        return [$operating, $remaining];
    }

    /**
     * @param  array{accounts: list<array{account: ChartOfAccount, balance: float}>, total: float}  $base
     * @param  array{accounts: list<array{account: ChartOfAccount, balance: float}>, total: float}  $extra
     * @return array{accounts: list<array{account: ChartOfAccount, balance: float}>, total: float}
     */
    private function mergeCashFlowAccountGroups(array $base, array $extra): array
    {
        return [
            'accounts' => array_values(array_merge($base['accounts'], $extra['accounts'])),
            'total' => round((float) $base['total'] + (float) $extra['total'], 2),
        ];
    }

    /**
     * @param  EloquentCollection<int, ChartOfAccount>  $accounts
     * @param  array<int, float>  $balancesByAccountId
     * @param  array<string, string>  $categoryLabels
     * @return array<string, mixed>
     */
    private function calculateAccountBalancesGrouped(
        EloquentCollection $accounts,
        array $balancesByAccountId,
        array $categoryLabels = [],
        bool $hideZeroBalances = false
    ): array {
        $byCategory = [];
        $total = 0;

        foreach ($accounts as $account) {
            $balance = (float) ($balancesByAccountId[(int) $account->id] ?? 0);

            if ($hideZeroBalances && abs($balance) < 0.00001) {
                continue;
            }

            $catKey = $account->account_category ?? 'general';
            $catLabel = $categoryLabels[$catKey] ?? ucwords(str_replace('_', ' ', $catKey));

            if (! isset($byCategory[$catKey])) {
                $byCategory[$catKey] = ['label' => $catLabel, 'accounts' => [], 'subtotal' => 0];
            }

            $byCategory[$catKey]['accounts'][] = ['account' => $account, 'balance' => $balance];
            $byCategory[$catKey]['subtotal'] += $balance;
            $total += $balance;
        }

        return ['by_category' => $byCategory, 'total' => $total];
    }

    /**
     * @param  EloquentCollection<int, ChartOfAccount>  $accounts
     * @param  list<array{key: string, label: string, start_date: string, end_date: string}>  $monthColumns
     * @param  array<string, array<int, float>>  $monthBalances
     * @param  array<string, string>  $categoryLabels
     * @return array<string, mixed>
     */
    private function calculateMonthlyAccountBalancesGrouped(
        EloquentCollection $accounts,
        array $monthColumns,
        array $monthBalances,
        array $categoryLabels,
        bool $hideZeroBalances
    ): array {
        $byCategory = [];
        $total = 0.0;
        $monthTotals = [];
        foreach ($monthColumns as $column) {
            $monthTotals[$column['key']] = 0.0;
        }

        foreach ($accounts as $account) {
            $accountMonthBalances = [];
            $balance = 0.0;
            $hasAmount = false;

            foreach ($monthColumns as $column) {
                $monthBalance = (float) ($monthBalances[$column['key']][(int) $account->id] ?? 0);
                $accountMonthBalances[$column['key']] = $monthBalance;
                $balance += $monthBalance;
                if (abs($monthBalance) >= 0.00001) {
                    $hasAmount = true;
                }
            }

            if ($hideZeroBalances && ! $hasAmount && abs($balance) < 0.00001) {
                continue;
            }

            $catKey = $account->account_category ?? 'general';
            $catLabel = $categoryLabels[$catKey] ?? ucwords(str_replace('_', ' ', $catKey));

            if (! isset($byCategory[$catKey])) {
                $monthSubtotals = [];
                foreach ($monthColumns as $column) {
                    $monthSubtotals[$column['key']] = 0.0;
                }
                $byCategory[$catKey] = [
                    'label' => $catLabel,
                    'accounts' => [],
                    'subtotal' => 0,
                    'month_subtotals' => $monthSubtotals,
                ];
            }

            $byCategory[$catKey]['accounts'][] = [
                'account' => $account,
                'balance' => $balance,
                'month_balances' => $accountMonthBalances,
            ];
            $byCategory[$catKey]['subtotal'] += $balance;
            foreach ($monthColumns as $column) {
                $byCategory[$catKey]['month_subtotals'][$column['key']] += $accountMonthBalances[$column['key']];
                $monthTotals[$column['key']] += $accountMonthBalances[$column['key']];
            }
            $total += $balance;
        }

        return [
            'by_category' => $byCategory,
            'total' => $total,
            'month_totals' => $monthTotals,
        ];
    }

    /**
     * @param  list<int>  $accountIds
     * @param  array<int>  $entityIds
     * @return array<int, float>
     */
    private function accountBalancesGroupedByAccount(
        array $accountIds,
        string $startDate,
        string $endDate,
        array $entityIds
    ): array {
        if ($accountIds === []) {
            return [];
        }

        $rows = JournalLine::query()
            ->select('chart_of_account_id')
            ->selectRaw('SUM(debit_amount) - SUM(credit_amount) as balance')
            ->whereIn('chart_of_account_id', $accountIds)
            ->whereHas('journalEntry', function ($query) use ($startDate, $endDate, $entityIds) {
                $query->whereIn('business_entity_id', $entityIds)
                    ->whereDate('entry_date', '>=', $startDate)
                    ->whereDate('entry_date', '<=', $endDate);
                $this->applyBalancedPostedJournalConstraints($query);
            })
            ->groupBy('chart_of_account_id')
            ->pluck('balance', 'chart_of_account_id');

        $balances = [];
        foreach ($accountIds as $accountId) {
            $balances[$accountId] = (float) ($rows[$accountId] ?? 0);
        }

        return $balances;
    }

    /**
     * @param  list<int>  $accountIds
     * @param  array<int>  $entityIds
     * @return array<int, float>
     */
    private function accountBalancesGroupedByAccountAsOf(
        array $accountIds,
        string $asOfDate,
        array $entityIds
    ): array {
        if ($accountIds === []) {
            return [];
        }

        $rows = JournalLine::query()
            ->select('chart_of_account_id')
            ->selectRaw('SUM(debit_amount) - SUM(credit_amount) as balance')
            ->whereIn('chart_of_account_id', $accountIds)
            ->whereHas('journalEntry', function ($query) use ($asOfDate, $entityIds) {
                $query->whereIn('business_entity_id', $entityIds)
                    ->whereDate('entry_date', '<=', $asOfDate);
                $this->applyBalancedPostedJournalConstraints($query);
            })
            ->groupBy('chart_of_account_id')
            ->pluck('balance', 'chart_of_account_id');

        $balances = [];
        foreach ($accountIds as $accountId) {
            $balances[$accountId] = (float) ($rows[$accountId] ?? 0);
        }

        return $balances;
    }

    /**
     * @param  array<int>  $entityIds
     * @return EloquentCollection<int, ChartOfAccount>
     */
    private function activeAccountsByType(array $entityIds, string $accountType): EloquentCollection
    {
        return ChartOfAccount::query()
            ->availableForEntities($entityIds)
            ->where('account_type', $accountType)
            ->where('is_active', true)
            ->orderBy('account_code')
            ->get();
    }

    /**
     * @param  EloquentCollection<int, ChartOfAccount>  $accounts
     * @param  array<int, float>  $balancesByAccountId
     * @param  array<int>  $entityIds
     * @param  array<string, string>  $categoryLabels
     * @return array<string, mixed>
     */
    private function getAccountBalancesByTypeGrouped(
        EloquentCollection $accounts,
        string $accountType,
        array $balancesByAccountId,
        array $entityIds,
        string $asOfDate,
        array $categoryLabels = [],
        bool $includeBankBreakdown = false
    ): array {
        $byCategory = [];
        $total = 0;

        foreach ($accounts as $account) {
            $excludeCrossEntityBankCash = $accountType === 'asset'
                && $this->isBankOrCashChartAccount($account);
            $balance = (float) ($balancesByAccountId[(int) $account->id] ?? 0);

            $breakdown = null;
            if ($includeBankBreakdown && $excludeCrossEntityBankCash) {
                $breakdown = $this->bankCashBreakdown($account, $entityIds, $asOfDate, $balance);
            }

            if ($excludeCrossEntityBankCash
                && abs($balance) < 0.00001
                && $breakdown === null) {
                continue;
            }

            $catKey = $account->account_category ?? $accountType;
            $catLabel = $categoryLabels[$catKey] ?? ucwords(str_replace('_', ' ', $catKey));

            if (! isset($byCategory[$catKey])) {
                $byCategory[$catKey] = ['label' => $catLabel, 'accounts' => [], 'subtotal' => 0];
            }

            $row = ['account' => $account, 'balance' => $balance];
            if ($breakdown !== null) {
                $row['bank_breakdown'] = $breakdown;
            }

            $byCategory[$catKey]['accounts'][] = $row;
            $byCategory[$catKey]['subtotal'] += $balance;
            $total += $balance;
        }

        return ['by_category' => $byCategory, 'total' => $total];
    }

    /**
     * Memo breakdown of the Bank/Cash GL total by bank account.
     *
     * Journal lines carry a chart account, not a bank account, so this cannot be derived from the
     * ledger. It reuses the same per-account book balances shown on the bank panel, and reports
     * whatever is left over as unattributed — money funded outside a bank account (director funds,
     * cross-entity payments) legitimately belongs to no bank.
     *
     * @param  array<int>  $entityIds
     * @return array{accounts: list<array{account_id: int, label: string, purpose: string, balance: float}>, unattributed: float}|null
     */
    private function bankCashBreakdown(
        ChartOfAccount $account,
        array $entityIds,
        string $asOfDate,
        float $glBalance
    ): ?array {
        if ((string) $account->account_code !== (string) config('financial.report_accounts.bank_cash', '1100')) {
            return null;
        }

        $accounts = $this->bankBalanceSnapshots->entityBankBalancesAsOf($entityIds, $asOfDate);
        if ($accounts === []) {
            return null;
        }

        $attributed = array_sum(array_column($accounts, 'balance'));

        return [
            'accounts' => $accounts,
            'unattributed' => round($glBalance - $attributed, 2),
        ];
    }

    /**
     * Income and expense accounts are excluded from the balance sheet GL sections; their cumulative
     * net effect is injected here as a computed accumulated earnings line (QuickBooks-style).
     *
     * @param  array<string, mixed>  $equity
     * @param  array<int>  $entityIds
     * @return array<string, mixed>
     */
    private function appendAccumulatedEarningsToEquity(array $equity, array $entityIds, string $asOfDate): array
    {
        $incomeTotal = $this->sumAccountTypeBalancesAsOf($entityIds, 'income', $asOfDate);
        $expenseTotal = $this->sumAccountTypeBalancesAsOf($entityIds, 'expense', $asOfDate);

        // GL debit − credit: profit is a credit equity balance (negative).
        $balance = $incomeTotal + $expenseTotal;

        if (abs($balance) < 0.00001) {
            return $equity;
        }

        $equity['by_category']['accumulated_earnings'] = [
            'label' => 'Accumulated Earnings',
            'accounts' => [
                [
                    'is_computed' => true,
                    'label' => 'Accumulated Earnings (computed)',
                    'balance' => $balance,
                ],
            ],
            'subtotal' => $balance,
        ];
        $equity['total'] += $balance;

        return $equity;
    }

    /**
     * @param  array<int>  $entityIds
     */
    private function sumAccountTypeBalancesAsOf(array $entityIds, string $accountType, string $asOfDate): float
    {
        $accountIds = ChartOfAccount::query()
            ->availableForEntities($entityIds)
            ->where('account_type', $accountType)
            ->where('is_active', true)
            ->pluck('id');

        if ($accountIds->isEmpty()) {
            return 0.0;
        }

        $debits = JournalLine::query()
            ->whereIn('chart_of_account_id', $accountIds)
            ->whereHas('journalEntry', function ($query) use ($asOfDate, $entityIds) {
                $query->whereIn('business_entity_id', $entityIds)
                    ->where('entry_date', '<=', $asOfDate);
                $this->applyBalancedPostedJournalConstraints($query);
            })
            ->sum('debit_amount');

        $credits = JournalLine::query()
            ->whereIn('chart_of_account_id', $accountIds)
            ->whereHas('journalEntry', function ($query) use ($asOfDate, $entityIds) {
                $query->whereIn('business_entity_id', $entityIds)
                    ->where('entry_date', '<=', $asOfDate);
                $this->applyBalancedPostedJournalConstraints($query);
            })
            ->sum('credit_amount');

        return (float) $debits - (float) $credits;
    }

    /**
     * Exclude journal entries whose line totals do not balance (corrupt imports / partial posts).
     */
    private function applyBalancedPostedJournalConstraints(Builder $query): void
    {
        $query->where('is_posted', true)
            ->whereColumn('total_debit', 'total_credit');
    }

    /**
     * @param  array<int>  $entityIds
     * @param  EloquentCollection<int, BusinessEntity>  $entitiesForNameFallback
     */
    private function directorLoanSyntheticLineMatchesEntityScope(array $line, array $entityIds, EloquentCollection $entitiesForNameFallback): bool
    {
        if ($entityIds === []) {
            return false;
        }

        $lineEntityId = isset($line['reporting_business_entity_id']) ? (int) $line['reporting_business_entity_id'] : null;
        if ($lineEntityId !== null && $lineEntityId > 0) {
            return in_array($lineEntityId, $entityIds, true);
        }

        foreach ($entitiesForNameFallback as $entity) {
            if ($this->directorLoanLineMatchesEntityByName($line, $entity)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fallback when legacy lines lack reporting_business_entity_id (match legal or trading name).
     */
    private function directorLoanLineMatchesEntityByName(array $line, BusinessEntity $entity): bool
    {
        $lineLabel = strtolower(trim((string) ($line['entity_name'] ?? '')));
        if ($lineLabel === '') {
            return false;
        }
        $legal = strtolower(trim((string) $entity->legal_name));
        $trading = strtolower(trim((string) ($entity->trading_name ?? '')));

        return $lineLabel === $legal
            || ($trading !== '' && $lineLabel === $trading);
    }

    private function getAccountBalancesByCategory(array $entityIds, string $accountCategory, string $startDate, string $endDate): array
    {
        $accounts = ChartOfAccount::query()
            ->availableForEntities($entityIds)
            ->where('account_category', $accountCategory)
            ->where('is_active', true)
            ->get();

        $accountIds = $accounts->pluck('id')->map(fn ($id) => (int) $id)->all();
        $balances = $this->accountBalancesGroupedByAccount($accountIds, $startDate, $endDate, $entityIds);

        $results = [];
        $total = 0;

        foreach ($accounts as $account) {
            $balance = (float) ($balances[(int) $account->id] ?? 0);
            $results[] = [
                'account' => $account,
                'balance' => $balance,
            ];
            $total += $balance;
        }

        return [
            'accounts' => $results,
            'total' => $total,
        ];
    }

    private function getAccountBalanceAsOf(
        int $accountId,
        string $asOfDate,
        array $entityIds,
        ?ChartOfAccount $bankCashAccount = null
    ): float {
        if ($bankCashAccount !== null && $this->isBankOrCashChartAccount($bankCashAccount)) {
            return $this->sumBankCashJournalBalanceAsOf($bankCashAccount, $asOfDate, $entityIds);
        }

        $debits = JournalLine::where('chart_of_account_id', $accountId)
            ->whereHas('journalEntry', function ($query) use ($asOfDate, $entityIds) {
                $query->whereIn('business_entity_id', $entityIds)
                    ->where('entry_date', '<=', $asOfDate);
                $this->applyBalancedPostedJournalConstraints($query);
            })
            ->sum('debit_amount');

        $credits = JournalLine::where('chart_of_account_id', $accountId)
            ->whereHas('journalEntry', function ($query) use ($asOfDate, $entityIds) {
                $query->whereIn('business_entity_id', $entityIds)
                    ->where('entry_date', '<=', $asOfDate);
                $this->applyBalancedPostedJournalConstraints($query);
            })
            ->sum('credit_amount');

        return (float) $debits - (float) $credits;
    }

    /**
     * Bank/cash balance excluding cross-entity flows posted on the booking entity's journal
     * when cash actually moved through another entity's account.
     *
     * @param  array<int>  $entityIds
     */
    private function sumBankCashJournalBalanceAsOf(ChartOfAccount $account, string $asOfDate, array $entityIds): float
    {
        $lines = JournalLine::query()
            ->where('chart_of_account_id', $account->id)
            ->whereHas('journalEntry', function ($query) use ($asOfDate, $entityIds) {
                $query->whereIn('business_entity_id', $entityIds)
                    ->where('entry_date', '<=', $asOfDate);
                $this->applyBalancedPostedJournalConstraints($query);
            })
            ->with([
                'journalEntry.source' => function ($morphTo) {
                    $morphTo->morphWith([
                        Transaction::class => ['businessEntity'],
                    ]);
                },
            ])
            ->get(['id', 'journal_entry_id', 'debit_amount', 'credit_amount']);

        $net = 0.0;
        foreach ($lines as $line) {
            $entry = $line->journalEntry;
            if ($this->shouldOmitCrossEntityBankCashLine($account, $entry)) {
                continue;
            }
            $net += (float) ($line->debit_amount ?? 0) - (float) ($line->credit_amount ?? 0);
        }

        $net += $this->crossEntityPayerBankSyntheticNet($entityIds, $asOfDate);

        return $net;
    }

    /**
     * @param  int|array<int>  $businessEntityIdOrIds
     */
    public function generateTrackingCategoryReport(int|array $businessEntityIdOrIds, string $startDate, string $endDate, ?int $trackingCategoryId = null, ?int $trackingSubCategoryId = null): array
    {
        $ids = $this->normalizeEntityIds($businessEntityIdOrIds);

        $query = JournalLine::whereHas('journalEntry', function ($q) use ($ids, $startDate, $endDate) {
            $q->whereIn('business_entity_id', $ids)
                ->where('entry_date', '>=', $startDate)
                ->where('entry_date', '<=', $endDate);
            $this->applyBalancedPostedJournalConstraints($q);
        });

        if ($trackingCategoryId) {
            $query->where('tracking_category_id', $trackingCategoryId);
        }

        if ($trackingSubCategoryId) {
            $query->where('tracking_sub_category_id', $trackingSubCategoryId);
        }

        $journalLines = $query->with(['chartOfAccount', 'trackingCategory', 'trackingSubCategory'])->get();

        $trackingData = [];
        $totalIncome = 0;
        $totalExpenses = 0;

        foreach ($journalLines as $line) {
            $categoryName = $line->trackingCategory ? $line->trackingCategory->name : 'Uncategorized';
            $subCategoryName = $line->trackingSubCategory ? $line->trackingSubCategory->name : 'No Sub-category';

            if (! isset($trackingData[$categoryName])) {
                $trackingData[$categoryName] = [
                    'name' => $categoryName,
                    'sub_categories' => [],
                    'total_income' => 0,
                    'total_expenses' => 0,
                    'net_amount' => 0,
                ];
            }

            if (! isset($trackingData[$categoryName]['sub_categories'][$subCategoryName])) {
                $trackingData[$categoryName]['sub_categories'][$subCategoryName] = [
                    'name' => $subCategoryName,
                    'income' => 0,
                    'expenses' => 0,
                    'net_amount' => 0,
                ];
            }

            $amount = $line->debit_amount - $line->credit_amount;

            $coa = $line->chartOfAccount;
            if (! $coa) {
                continue;
            }

            if ($coa->account_type === 'income') {
                $trackingData[$categoryName]['sub_categories'][$subCategoryName]['income'] += $amount;
                $trackingData[$categoryName]['total_income'] += $amount;
                $totalIncome += $amount;
            } elseif ($coa->account_type === 'expense') {
                $trackingData[$categoryName]['sub_categories'][$subCategoryName]['expenses'] += abs($amount);
                $trackingData[$categoryName]['total_expenses'] += abs($amount);
                $totalExpenses += abs($amount);
            }

            $trackingData[$categoryName]['sub_categories'][$subCategoryName]['net_amount'] =
                $trackingData[$categoryName]['sub_categories'][$subCategoryName]['income'] -
                $trackingData[$categoryName]['sub_categories'][$subCategoryName]['expenses'];
        }

        foreach ($trackingData as $categoryName => $categoryData) {
            $trackingData[$categoryName]['net_amount'] = $categoryData['total_income'] - $categoryData['total_expenses'];
        }

        return $this->appendEntityScopeToReport([
            'period' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'tracking_categories' => $trackingData,
            'totals' => [
                'total_income' => $totalIncome,
                'total_expenses' => $totalExpenses,
                'net_amount' => $totalIncome - $totalExpenses,
            ],
            'filters' => [
                'tracking_category_id' => $trackingCategoryId,
                'tracking_sub_category_id' => $trackingSubCategoryId,
            ],
        ], $ids);
    }

    /**
     * @param  int|array<int>  $businessEntityIdOrIds
     */
    public function getTrackingCategories(int|array $businessEntityIdOrIds): EloquentCollection
    {
        $ids = $this->normalizeEntityIds($businessEntityIdOrIds);

        return TrackingCategory::whereIn('business_entity_id', $ids)
            ->where('is_active', true)
            ->with(['activeSubCategories', 'businessEntity'])
            ->ordered()
            ->get();
    }

    /**
     * Cross-entity summary matrix (spreadsheet-style): one column per reporting entity.
     *
     * @param  array<int>  $entityIds
     */
    public function generateEntitySummary(
        array $entityIds,
        string $periodStart,
        string $periodEnd,
        string $fyStart,
        string $fyEnd
    ): array {
        $entities = BusinessEntity::whereIn('id', $entityIds)->orderBy('legal_name')->get();
        $columns = [];

        foreach ($entities as $entity) {
            $columns[$entity->id] = array_merge(
                ['entity' => $entity],
                $this->entitySummaryMetrics((int) $entity->id, $periodStart, $periodEnd, $fyStart, $fyEnd)
            );
        }

        return [
            'period' => [
                'start_date' => $periodStart,
                'end_date' => $periodEnd,
            ],
            'financial_year' => [
                'start_date' => $fyStart,
                'end_date' => $fyEnd,
                'label' => FinancialYear::label(Carbon::parse($fyEnd)),
            ],
            'columns' => $columns,
            'business_entities' => $entities,
        ];
    }

    /**
     * @return array<string, float|null>
     */
    private function entitySummaryMetrics(
        int $entityId,
        string $periodStart,
        string $periodEnd,
        string $fyStart,
        string $fyEnd
    ): array {
        $today = Carbon::now()->toDateString();

        $totalSales = $this->cumulativeIncomeTotal([$entityId], $today);
        $periodPl = $this->generateProfitLoss($entityId, $periodStart, $periodEnd);
        $fyPl = $this->generateProfitLoss($entityId, $fyStart, $fyEnd);

        $periodSales = abs((float) $periodPl['income']['total']);
        $fyProfit = (float) $fyPl['net_profit'];
        $fySales = abs((float) $fyPl['income']['total']);
        $profitPct = $fySales > 0 ? round(($fyProfit / $fySales) * 100, 2) : null;

        $gstPeriod = $this->netGstFromTransactions($entityId, $periodStart, $periodEnd);
        $gstFy = $this->netGstFromTransactions($entityId, $fyStart, $fyEnd);

        $directorLoans = $this->directorLoanSummaryForEntity($entityId, $periodEnd);

        return [
            'total_sales' => $totalSales,
            'period_sales' => $periodSales,
            'gst_period' => $gstPeriod,
            'gst_fy' => $gstFy,
            'total_bas_period' => $gstPeriod,
            'total_bas_fy' => $gstFy,
            'profit_fy' => $fyProfit,
            'profit_pct' => $profitPct,
            'director_loan_asset' => $directorLoans['asset'],
            'director_loan_liability' => $directorLoans['liability'],
            'director_loan_net' => $directorLoans['net'],
            'super_paid' => $this->sumPaidTransactionAmounts($entityId, Transaction::superPaymentTypes(), $fyStart, $fyEnd),
            'super_payable' => $this->liabilityBalanceByConfigCode('super_payable', [$entityId], $periodEnd),
            'balance' => $this->assetBalanceByConfigCode('bank_cash', [$entityId], $periodEnd),
        ];
    }

    /**
     * @param  array<int>  $entityIds
     */
    private function cumulativeIncomeTotal(array $entityIds, string $asOfDate): float
    {
        $accounts = ChartOfAccount::query()
            ->availableForEntities($entityIds)
            ->where('account_type', 'income')
            ->where('is_active', true)
            ->get(['id']);

        $accountIds = $accounts->pluck('id')->map(fn ($id) => (int) $id)->all();
        $balances = $this->accountBalancesGroupedByAccountAsOf($accountIds, $asOfDate, $entityIds);

        $total = 0.0;
        foreach ($accountIds as $accountId) {
            $total += -((float) ($balances[$accountId] ?? 0));
        }

        return round($total, 2);
    }

    /**
     * @param  int|array<int>  $businessEntityIdOrIds
     * @param  list<string>  $accountCodes
     * @return array<string, float>
     */
    private function accountBalancesByCode(
        int|array $businessEntityIdOrIds,
        array $accountCodes,
        ?string $startDate,
        ?string $endDate,
        ?string $asOfDate
    ): array {
        $ids = $this->normalizeEntityIds($businessEntityIdOrIds);
        $codes = array_values(array_unique(array_filter(
            array_map(fn ($code): string => trim((string) $code), $accountCodes),
            fn (string $code): bool => $code !== ''
        )));

        $balancesByCode = [];
        foreach ($codes as $code) {
            $balancesByCode[$code] = 0.0;
        }

        if ($codes === []) {
            return $balancesByCode;
        }

        $accounts = ChartOfAccount::query()
            ->availableForEntities($ids)
            ->whereIn('account_code', $codes)
            ->where('is_active', true)
            ->get();

        $accountIds = $accounts->pluck('id')->map(fn ($id) => (int) $id)->all();
        $balancesById = $asOfDate !== null
            ? $this->accountBalancesGroupedByAccountAsOf($accountIds, $asOfDate, $ids)
            : $this->accountBalancesGroupedByAccount($accountIds, (string) $startDate, (string) $endDate, $ids);

        foreach ($accounts as $account) {
            $balance = (float) ($balancesById[(int) $account->id] ?? 0);
            if ($asOfDate !== null && $this->isBankOrCashChartAccount($account)) {
                $balance = $this->sumBankCashJournalBalanceAsOf($account, $asOfDate, $ids);
            }
            $balancesByCode[(string) $account->account_code] = $balance;
        }

        return $balancesByCode;
    }

    /**
     * Cash-basis GST split for paid transactions.
     * Collected is GST on sales. Credits are GST on purchases.
     * Director loans, equity, loan drawdowns, loan principal, loan interest
     * and fees, and internal transfers are omitted. PAYG and GST remittances
     * stay off the sheet. An invoice receipt with no GST of its own takes a
     * proportional share of the invoice GST. Positive GST on income lines stays
     * in GST collected and positive GST on expense lines goes to GST credits.
     * Negative GST on the same invoice is not netted off collected; its size
     * is added to GST credits. The ex-GST sales figure is still that cash
     * minus the net invoice GST share.
     *
     * Purchases include paid expense rows and the expense lines deducted on a
     * paid invoice. Those invoice lines add to the Expenses row only; their GST
     * stays in GST credits on the invoice receipt.
     *
     * @return array{collected: float, credits: float, purchase_credits: float, sales_ex_gst: float, purchases_ex_gst: float}
     */
    public function paidTransactionGstActivity(int $entityId, string $start, string $end): array
    {
        $collected = 0.0;
        $credits = 0.0;
        $purchaseCredits = 0.0;
        $sales = 0.0;
        $purchases = 0.0;

        foreach ($this->paidTransactionGstLines($entityId, $start, $end) as $line) {
            $collected += $line['gst_collected'];
            $credits += $line['gst_credits'];
            $purchaseCredits += $line['purchase_gst_credits'];
            $sales += $line['sales_ex_gst'];
            $purchases += $line['purchases_ex_gst'];
        }

        return [
            'collected' => round($collected, 2),
            'credits' => round($credits, 2),
            'purchase_credits' => round($purchaseCredits, 2),
            'sales_ex_gst' => round($sales, 2),
            'purchases_ex_gst' => round($purchases, 2),
        ];
    }

    /**
     * Keep only paid rows whose worksheet GST credits are not zero.
     * Invoice receipts stay in the list when a negative GST line, or expense GST
     * on the invoice, is what the credits row adds.
     *
     * @param  Builder<Transaction>  $query
     */
    public function restrictQueryToGstCredits(Builder $query): void
    {
        $ids = [];

        (clone $query)
            ->reorder()
            ->with([
                'lines',
                'invoicePaymentAllocations.invoice.lines.chartOfAccount',
                'invoicePaymentAllocations.invoice.paymentAllocations.transaction',
            ])
            ->chunkById(200, function ($transactions) use (&$ids): void {
                foreach ($transactions as $transaction) {
                    $figures = $this->gstActivityForTransaction($transaction);
                    if (abs($figures['credits']) >= 0.005) {
                        $ids[] = (int) $transaction->id;
                    }
                }
            });

        if ($ids === []) {
            $query->whereRaw('0 = 1');

            return;
        }

        $query->whereIn('transactions.id', $ids);
    }

    /**
     * Keep paid expense rows, and invoice receipts that deducted an expense line.
     *
     * @param  Builder<Transaction>  $query
     */
    public function restrictQueryToGstExpenses(Builder $query): void
    {
        $ids = [];

        (clone $query)
            ->reorder()
            ->with([
                'lines',
                'invoicePaymentAllocations.invoice.lines.chartOfAccount',
                'invoicePaymentAllocations.invoice.paymentAllocations.transaction',
            ])
            ->chunkById(200, function ($transactions) use (&$ids): void {
                foreach ($transactions as $transaction) {
                    if ($this->invoiceReceiptExpenseLines($transaction) !== []) {
                        $ids[] = (int) $transaction->id;

                        continue;
                    }

                    if ($transaction->transaction_type === Transaction::TYPE_INVOICE_PAYMENT) {
                        continue;
                    }

                    $figures = $this->gstActivityForTransaction($transaction);
                    if (abs($figures['purchases_ex_gst']) >= 0.005 || abs($figures['credits']) >= 0.005) {
                        $ids[] = (int) $transaction->id;
                    }
                }
            });

        if ($ids === []) {
            $query->whereRaw('0 = 1');

            return;
        }

        $query->whereIn('transactions.id', $ids);
    }

    /**
     * Expense lines deducted on a paid invoice receipt, shared by this payment.
     * A receipt that already stores its own GST is left unchanged.
     *
     * @return list<array{description: string, type: string, gross: float, ex_gst: float, gst: float}>
     */
    public function invoiceReceiptExpenseLines(Transaction $transaction): array
    {
        if ($transaction->transaction_type !== Transaction::TYPE_INVOICE_PAYMENT) {
            return [];
        }

        if ((float) ($transaction->gst_amount ?? 0) > 0) {
            return [];
        }

        $allocations = $transaction->relationLoaded('invoicePaymentAllocations')
            ? $transaction->invoicePaymentAllocations
            : $transaction->invoicePaymentAllocations()->with([
                'invoice.lines.chartOfAccount',
                'invoice.paymentAllocations.transaction',
            ])->get();

        $rows = [];

        foreach ($allocations as $allocation) {
            $invoice = $allocation->invoice;
            if (! $invoice instanceof Invoice) {
                continue;
            }

            $lines = $invoice->relationLoaded('lines') ? $invoice->lines : $invoice->lines()->with('chartOfAccount')->get();
            if ($lines->isNotEmpty() && ! $lines->first()->relationLoaded('chartOfAccount')) {
                $lines->load('chartOfAccount');
            }

            foreach ($lines as $line) {
                if ($line->gstBucket() !== 'expense') {
                    continue;
                }

                $gross = round(abs((float) $line->line_total), 2);
                if ($gross < 0.005) {
                    continue;
                }

                $gst = round(abs($this->invoiceLineGstAmount($line)), 2);
                $shareGross = $this->invoiceAllocationBasisShare($allocation, $invoice, $gross);
                $shareGst = $gst >= 0.005
                    ? $this->invoiceAllocationBasisShare($allocation, $invoice, $gst)
                    : 0.0;
                $shareGross = round($shareGross, 2);
                $shareGst = round($shareGst, 2);

                if ($shareGross < 0.005 && $shareGst < 0.005) {
                    continue;
                }

                $accountName = trim((string) ($line->chartOfAccount?->account_name ?? ''));

                $rows[] = [
                    'description' => trim((string) $line->description),
                    'type' => $accountName !== '' ? $accountName : 'Invoice expense',
                    'gross' => $shareGross,
                    'ex_gst' => round($shareGross - $shareGst, 2),
                    'gst' => $shareGst,
                ];
            }
        }

        return $rows;
    }

    /**
     * Worksheet figures for one transaction, using the same rules as
     * {@see paidTransactionGstActivity()}. Split headers sum their included lines.
     *
     * @return array{collected: float, credits: float, sales_ex_gst: float, purchases_ex_gst: float}
     */
    public function gstActivityForTransaction(Transaction $transaction): array
    {
        $collected = 0.0;
        $credits = 0.0;
        $sales = 0.0;
        $purchases = 0.0;

        foreach ($this->gstSourceRows($transaction) as $source) {
            $classified = $this->classifyPaidGstActivity(
                $source['type'],
                $source['gst'],
                $source['net'],
                $source['gst_credits'] ?? null,
                $source['gst_collected'] ?? null,
            );
            if ($classified === null) {
                continue;
            }

            $collected += $classified['gst_collected'];
            $credits += $classified['gst_credits'];
            $sales += $classified['sales_ex_gst'];
            $purchases += $classified['purchases_ex_gst'];
        }

        return [
            'collected' => round($collected, 2),
            'credits' => round($credits, 2),
            'sales_ex_gst' => round($sales, 2),
            'purchases_ex_gst' => round($purchases, 2),
        ];
    }

    /**
     * Income-list Gross Amount when Ex GST plus GST collected is not the
     * invoice line gross. Null keeps that sum. Worksheet figures are not
     * changed.
     *
     * A negative GST line uses this payment's share of the positive income
     * line gross. A receipt whose GST is the whole bank amount uses the
     * positive income line with that GST.
     */
    public function gstActivityIncomeGross(Transaction $transaction): ?float
    {
        if ($transaction->transaction_type !== Transaction::TYPE_INVOICE_PAYMENT) {
            return null;
        }

        $allocations = $transaction->relationLoaded('invoicePaymentAllocations')
            ? $transaction->invoicePaymentAllocations
            : $transaction->invoicePaymentAllocations()->with('invoice.lines.chartOfAccount')->get();

        if ($allocations->isEmpty()) {
            return null;
        }

        if ((float) ($transaction->gst_amount ?? 0) > 0) {
            return $this->incomeGrossForReceiptThatIsAllGst($transaction, $allocations);
        }

        $gross = 0.0;
        $adjusted = false;

        foreach ($allocations as $allocation) {
            $invoice = $allocation->invoice;
            if (! $invoice instanceof Invoice) {
                $gross += round((float) $allocation->amount, 2);

                continue;
            }

            $positiveGross = $this->positiveIncomeLineGross($invoice);
            $sides = $this->invoiceGstLineSides($invoice);

            if ($sides['negative_abs'] >= 0.005 && $positiveGross >= 0.005) {
                $adjusted = true;
                $gross += $this->invoiceAllocationBasisShare($allocation, $invoice, $positiveGross);

                continue;
            }

            $parts = $this->invoiceAllocationGstParts($allocation, $invoice);
            $paid = round((float) $allocation->amount, 2);
            $gross += round(($paid - $parts['gst']) + $parts['collected'], 2);
        }

        if (! $adjusted) {
            return $this->incomeGrossWhenInvoiceGstFillsTheReceipt($allocations);
        }

        return round($gross, 2);
    }

    /**
     * The receipt already stores GST equal to the bank amount, so Ex GST is
     * zero. Show the one positive income line whose GST is that amount.
     *
     * @param  Collection<int, InvoicePaymentAllocation>  $allocations
     */
    private function incomeGrossForReceiptThatIsAllGst(Transaction $transaction, Collection $allocations): ?float
    {
        $cash = round(abs((float) $transaction->amount), 2);
        $gst = round((float) $transaction->gst_amount, 2);

        if ($gst < 0.005 || abs($cash - $gst) >= 0.005 || $allocations->count() !== 1) {
            return null;
        }

        $invoice = $allocations->first()->invoice;
        if (! $invoice instanceof Invoice) {
            return null;
        }

        return $this->positiveIncomeGrossMatchingGst($invoice, $gst);
    }

    /**
     * The invoice GST share is the whole receipt and there is no negative line.
     * Show the positive income line that carries that GST.
     *
     * @param  Collection<int, InvoicePaymentAllocation>  $allocations
     */
    private function incomeGrossWhenInvoiceGstFillsTheReceipt(Collection $allocations): ?float
    {
        if ($allocations->count() !== 1) {
            return null;
        }

        $allocation = $allocations->first();
        $invoice = $allocation->invoice;
        if (! $invoice instanceof Invoice) {
            return null;
        }

        $paid = round((float) $allocation->amount, 2);
        $parts = $this->invoiceAllocationGstParts($allocation, $invoice);
        if ($paid < 0.005 || abs($paid - (float) $parts['collected']) >= 0.005 || (float) $parts['credits'] >= 0.005) {
            return null;
        }

        return $this->positiveIncomeGrossMatchingGst($invoice, (float) $parts['collected']);
    }

    /**
     * Gross of the positive income line whose GST matches $gst.
     * Several income lines match when their GST adds up to $gst and no single line does.
     */
    private function positiveIncomeGrossMatchingGst(Invoice $invoice, float $gst): ?float
    {
        $gst = round($gst, 2);
        if ($gst < 0.005) {
            return null;
        }

        $lines = $invoice->relationLoaded('lines') ? $invoice->lines : $invoice->lines()->get();
        if ($lines->isNotEmpty() && ! $lines->first()->relationLoaded('chartOfAccount')) {
            $lines->load('chartOfAccount');
        }

        $candidates = [];

        foreach ($lines as $line) {
            if ((float) $line->line_total <= 0 || $line->gstBucket() === 'expense') {
                continue;
            }

            $lineGst = round($this->invoiceLineGstAmount($line), 2);
            if ($lineGst < 0.005) {
                continue;
            }

            $candidates[] = [
                'gross' => round((float) $line->line_total, 2),
                'gst' => $lineGst,
            ];
        }

        $bestGross = null;
        $bestDiff = null;

        foreach ($candidates as $candidate) {
            $diff = abs($candidate['gst'] - $gst);
            if ($diff > 0.02) {
                continue;
            }

            if ($bestDiff === null || $diff < $bestDiff) {
                $bestGross = $candidate['gross'];
                $bestDiff = $diff;
            }
        }

        if ($bestGross !== null) {
            return $bestGross;
        }

        $sumGst = round(array_sum(array_column($candidates, 'gst')), 2);
        if ($candidates !== [] && abs($sumGst - $gst) <= 0.02) {
            return round(array_sum(array_column($candidates, 'gross')), 2);
        }

        return null;
    }

    /**
     * Paid cash-basis rows behind {@see paidTransactionGstActivity()}.
     * A split contributes one row per line. PAYG payments and GST remittances are omitted.
     *
     * @return list<array{
     *     payment_date: string,
     *     transaction_date: string,
     *     reference: string,
     *     description: string,
     *     bank_account: string,
     *     type: string,
     *     amount: float,
     *     gst: float,
     *     sales_ex_gst: float,
     *     purchases_ex_gst: float,
     *     gst_collected: float,
     *     gst_credits: float,
     *     purchase_gst_credits: float,
     *     gross: float
     * }>
     */
    public function paidTransactionGstLines(int $entityId, string $start, string $end): array
    {
        $rows = [];

        foreach ($this->paidGstSources($entityId, $start, $end) as $source) {
            $classified = $this->classifyPaidGstActivity(
                $source['type'],
                $source['gst'],
                $source['net'],
                $source['gst_credits'] ?? null,
                $source['gst_collected'] ?? null,
            );
            if ($classified === null) {
                continue;
            }

            $rows[] = [
                'payment_date' => $source['payment_date'],
                'transaction_date' => $source['transaction_date'],
                'reference' => $source['reference'],
                'description' => $source['description'],
                'bank_account' => $source['bank_account'],
                'type' => Transaction::allTypes()[$source['type']] ?? $source['type'],
                'amount' => $source['amount'],
                'gst' => $source['gst'] > 0 ? $source['gst'] : 0.0,
                'sales_ex_gst' => $classified['sales_ex_gst'],
                'purchases_ex_gst' => $classified['purchases_ex_gst'],
                'gst_collected' => $classified['gst_collected'],
                'gst_credits' => $classified['gst_credits'],
                'purchase_gst_credits' => $this->purchaseGstCreditsForSource($source['type'], $classified),
                'gross' => $this->gstSupportingLineGross($source, $classified),
            ];

            $transaction = $source['transaction'] ?? null;
            if (! $transaction instanceof Transaction || $transaction->isSplit()) {
                continue;
            }

            foreach ($this->invoiceReceiptExpenseLines($transaction) as $expenseLine) {
                $rows[] = [
                    'payment_date' => $source['payment_date'],
                    'transaction_date' => $source['transaction_date'],
                    'reference' => $source['reference'] !== '' ? $source['reference'] : trim((string) ($transaction->invoice_number ?? '')),
                    'description' => $expenseLine['description'],
                    'bank_account' => $source['bank_account'],
                    'type' => $expenseLine['type'],
                    'amount' => $expenseLine['gross'],
                    'gst' => $expenseLine['gst'],
                    'sales_ex_gst' => 0.0,
                    'purchases_ex_gst' => $expenseLine['ex_gst'],
                    'gst_collected' => 0.0,
                    'gst_credits' => 0.0,
                    'purchase_gst_credits' => $expenseLine['gst'],
                    'gross' => $expenseLine['gross'],
                ];
            }
        }

        return $rows;
    }

    /**
     * GST credits that belong on the Expenses row.
     * Invoice-receipt credits stay in GST credits (1B). Invoice expense lines
     * add their own GST on the supporting expense rows.
     *
     * @param  array{sales_ex_gst: float, purchases_ex_gst: float, gst_collected: float, gst_credits: float}  $classified
     */
    private function purchaseGstCreditsForSource(string $type, array $classified): float
    {
        if (array_key_exists($type, Transaction::$incomeTypes)) {
            return 0.0;
        }

        return round((float) $classified['gst_credits'], 2);
    }

    /**
     * Gross Amount for one GST worksheet supporting row.
     * Same figure as the transactions list: Ex GST plus the GST on that side,
     * or the income-line gross when that list replaces the sum.
     *
     * @param  array{type: string, transaction?: Transaction}  $source
     * @param  array{sales_ex_gst: float, purchases_ex_gst: float, gst_collected: float, gst_credits: float}  $classified
     */
    private function gstSupportingLineGross(array $source, array $classified): float
    {
        $transaction = $source['transaction'] ?? null;
        if ($transaction instanceof Transaction && ! $transaction->isSplit()) {
            $incomeGross = $this->gstActivityIncomeGross($transaction);
            if ($incomeGross !== null) {
                return $incomeGross;
            }
        }

        if (array_key_exists($source['type'], Transaction::$incomeTypes)) {
            return round($classified['sales_ex_gst'] + $classified['gst_collected'], 2);
        }

        return round($classified['purchases_ex_gst'] + $classified['gst_credits'], 2);
    }

    /**
     * @return \Generator<int, array{
     *     type: string,
     *     gst: float,
     *     net: float,
     *     amount: float,
     *     payment_date: string,
     *     transaction_date: string,
     *     reference: string,
     *     description: string,
     *     bank_account: string
     * }>
     */
    private function paidGstSources(int $entityId, string $start, string $end): \Generator
    {
        $transactions = Transaction::query()
            ->with([
                'lines',
                'bankAccount',
                'invoicePaymentAllocations.invoice.paymentAllocations.transaction',
                'invoicePaymentAllocations.invoice.lines.chartOfAccount',
            ])
            ->where('business_entity_id', $entityId)
            ->where('payment_status', 'paid')
            ->where(function ($q) use ($start, $end) {
                $q->where(function ($q2) use ($start, $end) {
                    $q2->whereNotNull('paid_at')
                        ->whereDate('paid_at', '>=', $start)
                        ->whereDate('paid_at', '<=', $end);
                })->orWhere(function ($q2) use ($start, $end) {
                    $q2->whereNull('paid_at')
                        ->whereDate('date', '>=', $start)
                        ->whereDate('date', '<=', $end);
                });
            })
            ->orderByRaw('COALESCE(paid_at, date)')
            ->orderBy('id')
            ->get();

        foreach ($transactions as $transaction) {
            foreach ($this->gstSourceRows($transaction) as $source) {
                $source['transaction'] = $transaction;
                yield $source;
            }
        }
    }

    /**
     * @return list<array{
     *     type: string,
     *     gst: float,
     *     net: float,
     *     amount: float,
     *     payment_date: string,
     *     transaction_date: string,
     *     reference: string,
     *     description: string,
     *     bank_account: string
     * }>
     */
    private function gstSourceRows(Transaction $transaction): array
    {
        $paymentDate = ($transaction->paid_at ?? $transaction->date)?->toDateString() ?? '';
        $transactionDate = $transaction->date?->toDateString() ?? '';
        $bankAccount = $this->gstSourceBankLabel($transaction);
        $parts = $transaction->isSplit()
            ? $transaction->lines
            : collect([null]);
        $rows = [];

        foreach ($parts as $line) {
            if ($line === null) {
                $cash = $transaction->cashParts();
                $receipt = $this->invoiceReceiptGstParts($transaction);
                $rows[] = [
                    'type' => (string) $transaction->transaction_type,
                    'gst' => $receipt['gst'] ?? (float) ($transaction->gst_amount ?? 0),
                    'gst_credits' => $receipt['gst_credits'] ?? null,
                    'gst_collected' => $receipt['gst_collected'] ?? null,
                    'net' => $receipt['net'] ?? $cash['net'],
                    'amount' => $receipt['amount'] ?? $cash['cash'],
                    'payment_date' => $paymentDate,
                    'transaction_date' => $transactionDate,
                    'reference' => trim((string) ($transaction->invoice_number ?? '')),
                    'description' => trim((string) ($transaction->description ?? '')),
                    'bank_account' => $bankAccount,
                ];

                continue;
            }

            $lineCash = $line->cashParts();
            $rows[] = [
                'type' => (string) $line->transaction_type,
                'gst' => (float) ($line->gst_amount ?? 0),
                'gst_credits' => null,
                'gst_collected' => null,
                'net' => $lineCash['net'],
                'amount' => $lineCash['cash'],
                'payment_date' => $paymentDate,
                'transaction_date' => $transactionDate,
                'reference' => trim((string) ($line->invoice_number ?: $transaction->invoice_number)),
                'description' => trim((string) ($line->description ?: $transaction->description)),
                'bank_account' => $bankAccount,
            ];
        }

        return $rows;
    }

    /**
     * GST on an invoice receipt is stored on the invoice, not the payment.
     * A payment that already has its own GST amount is left unchanged.
     * The share is the allocation over the invoice cash total.
     *
     * @return array{gst: float, gst_credits: float, gst_collected: float, net: float, amount: float}|null
     */
    private function invoiceReceiptGstParts(Transaction $transaction): ?array
    {
        if ($transaction->transaction_type !== Transaction::TYPE_INVOICE_PAYMENT) {
            return null;
        }

        if ((float) ($transaction->gst_amount ?? 0) > 0) {
            return null;
        }

        $allocations = $transaction->relationLoaded('invoicePaymentAllocations')
            ? $transaction->invoicePaymentAllocations
            : $transaction->invoicePaymentAllocations()->with('invoice')->get();

        if ($allocations->isEmpty()) {
            return null;
        }

        $gst = 0.0;
        $credits = 0.0;
        $collected = 0.0;
        $cash = 0.0;

        foreach ($allocations as $allocation) {
            $invoice = $allocation->invoice;
            $paid = round((float) $allocation->amount, 2);
            $cash += $paid;

            if ($invoice === null) {
                continue;
            }

            $parts = $this->invoiceAllocationGstParts($allocation, $invoice);
            $gst += $parts['gst'];
            $credits += $parts['credits'];
            $collected += $parts['collected'];
        }

        $gst = round($gst, 2);
        $credits = round($credits, 2);
        $collected = round($collected, 2);
        $cash = round($cash, 2);

        return [
            'gst' => $gst,
            'gst_credits' => $credits,
            'gst_collected' => $collected,
            'net' => round($cash - $gst, 2),
            'amount' => $cash,
        ];
    }

    /**
     * The receipt's share of invoice GST, split into collected and credits.
     * With no negative GST line, the two parts add back to the net share, so a
     * receipt with no expense GST stays entirely in GST collected. A negative
     * line is kept out of that net: its GST stays in collected when the line is
     * positive income, and the negative amount is added to credits.
     *
     * @return array{gst: float, credits: float, collected: float}
     */
    private function invoiceAllocationGstParts(InvoicePaymentAllocation $allocation, Invoice $invoice): array
    {
        $share = $this->invoiceAllocationGstShare($allocation, $invoice);
        $sides = $this->invoiceGstLineSides($invoice);

        if ($sides['negative_abs'] >= 0.005 && ($sides['positive_income'] >= 0.005 || $sides['positive_expense'] >= 0.005)) {
            $incomeShare = $this->invoiceAllocationGstShare($allocation, $invoice, $sides['positive_income']);
            $expenseShare = $this->invoiceAllocationGstShare($allocation, $invoice, $sides['positive_expense']);
            $debitShare = $this->invoiceAllocationGstShare($allocation, $invoice, $sides['negative_abs']);

            return [
                'gst' => $share,
                'credits' => round($expenseShare + $debitShare, 2),
                'collected' => round($incomeShare, 2),
            ];
        }

        $split = $invoice->gstDisplaySplit();
        $income = (float) $split['income'];
        $expense = (float) $split['expense'];
        $total = round($income + $expense, 2);

        if ($share == 0.0 || $total == 0.0 || abs($expense) < 0.005) {
            return ['gst' => $share, 'credits' => 0.0, 'collected' => round($share, 2)];
        }

        if (abs($income) < 0.005) {
            return ['gst' => $share, 'credits' => $share, 'collected' => 0.0];
        }

        $credits = round($share * ($expense / $total), 2);
        if ($share > 0) {
            $credits = min($share, max(0.0, $credits));
        }

        return [
            'gst' => $share,
            'credits' => $credits,
            'collected' => round($share - $credits, 2),
        ];
    }

    /**
     * Positive income GST, positive expense GST, and the size of negative GST.
     * A stored header difference is kept with the income side, or with the
     * negative side when the header is smaller than the lines.
     *
     * @return array{positive_income: float, positive_expense: float, negative_abs: float}
     */
    private function invoiceGstLineSides(Invoice $invoice): array
    {
        $lines = $invoice->relationLoaded('lines') ? $invoice->lines : $invoice->lines()->get();
        if ($lines->isNotEmpty() && ! $lines->first()->relationLoaded('chartOfAccount')) {
            $lines->load('chartOfAccount');
        }

        $positiveIncome = 0.0;
        $positiveExpense = 0.0;
        $negativeAbs = 0.0;

        foreach ($lines as $line) {
            $gst = $this->invoiceLineGstAmount($line);
            if ($gst > 0) {
                if ($line->gstBucket() === 'expense') {
                    $positiveExpense += $gst;
                } else {
                    $positiveIncome += $gst;
                }
            } elseif ($gst < 0) {
                $negativeAbs += abs($gst);
            }
        }

        $positiveIncome = round($positiveIncome, 2);
        $positiveExpense = round($positiveExpense, 2);
        $negativeAbs = round($negativeAbs, 2);
        $remainder = round((float) ($invoice->gst_amount ?? 0) - ($positiveIncome + $positiveExpense - $negativeAbs), 2);

        if ($remainder >= 0.005) {
            $positiveIncome = round($positiveIncome + $remainder, 2);
        } elseif ($remainder <= -0.005) {
            $negativeAbs = round($negativeAbs + abs($remainder), 2);
        }

        return [
            'positive_income' => $positiveIncome,
            'positive_expense' => $positiveExpense,
            'negative_abs' => $negativeAbs,
        ];
    }

    /**
     * Gross of income lines that are not negative. Expense lines stay out,
     * so a fee on the same invoice is not added to the income Gross Amount.
     */
    private function positiveIncomeLineGross(Invoice $invoice): float
    {
        $lines = $invoice->relationLoaded('lines') ? $invoice->lines : $invoice->lines()->get();
        if ($lines->isNotEmpty() && ! $lines->first()->relationLoaded('chartOfAccount')) {
            $lines->load('chartOfAccount');
        }

        $gross = 0.0;

        foreach ($lines as $line) {
            if ((float) $line->line_total <= 0) {
                continue;
            }

            if ($line->gstBucket() === 'expense') {
                continue;
            }

            $gross += (float) $line->line_total;
        }

        return round($gross, 2);
    }

    /**
     * This payment's share of an invoice amount that can be larger than the cash paid.
     * Same fraction and last-receipt rounding as the GST share, without capping at the cash.
     */
    private function invoiceAllocationBasisShare(InvoicePaymentAllocation $allocation, Invoice $invoice, float $basis): float
    {
        $total = round((float) $invoice->total_amount, 2);
        $basis = round($basis, 2);
        $paid = round((float) $allocation->amount, 2);

        if ($total <= 0 || $basis == 0.0 || $paid == 0.0) {
            return 0.0;
        }

        $rows = $this->paidInvoiceAllocationRows($invoice);
        if ($rows === []) {
            return round($paid * $basis / $total, 2);
        }

        $shares = [];
        $paidTotal = 0.0;

        foreach ($rows as $row) {
            $rowPaid = $row['amount'];
            $paidTotal += $rowPaid;
            $shares[$row['id']] = round($rowPaid * $basis / $total, 2);
        }

        $paidTotal = round($paidTotal, 2);
        $last = $rows[array_key_last($rows)];

        if (abs($paidTotal - $total) <= 0.02) {
            $drift = round($basis - array_sum($shares), 2);
            if (abs($drift) >= 0.01) {
                $shares[$last['id']] = round($shares[$last['id']] + $drift, 2);
            }
        }

        return $shares[$allocation->id] ?? round($paid * $basis / $total, 2);
    }

    private function invoiceLineGstAmount(InvoiceLine $line): float
    {
        $rate = (float) $line->gst_rate;
        if ($rate <= 0) {
            return 0.0;
        }

        $lineTotal = (float) $line->line_total;
        $net = round($lineTotal / (1 + $rate), 2);

        return round($lineTotal - $net, 2);
    }

    /**
     * This payment's share of the invoice GST.
     * Each allocation is rounded on its own. Once the invoice is fully paid,
     * the last receipt absorbs the rounding difference so the shares add up
     * to the invoice GST. Pass $basis to share one side (positive income,
     * positive expense, or the negative GST) with the same fraction.
     */
    private function invoiceAllocationGstShare(InvoicePaymentAllocation $allocation, Invoice $invoice, ?float $basis = null): float
    {
        $total = round((float) $invoice->total_amount, 2);
        $invoiceGst = $basis === null
            ? round((float) ($invoice->gst_amount ?? 0), 2)
            : round($basis, 2);
        $paid = round((float) $allocation->amount, 2);

        if ($total <= 0 || $invoiceGst == 0.0 || $paid == 0.0) {
            return 0.0;
        }

        $rows = $this->paidInvoiceAllocationRows($invoice);
        if ($rows === []) {
            return $this->cappedGstShare($paid, $total, $invoiceGst);
        }

        $shares = [];
        $paidTotal = 0.0;

        foreach ($rows as $row) {
            $rowPaid = $row['amount'];
            $paidTotal += $rowPaid;
            $shares[$row['id']] = $this->cappedGstShare($rowPaid, $total, $invoiceGst);
        }

        $paidTotal = round($paidTotal, 2);
        $last = $rows[array_key_last($rows)];

        if (abs($paidTotal - $total) <= 0.02) {
            $drift = round($invoiceGst - array_sum($shares), 2);
            if (abs($drift) >= 0.01) {
                $adjusted = round($shares[$last['id']] + $drift, 2);
                if ($invoiceGst > 0) {
                    $adjusted = min($last['amount'], max(0.0, $adjusted));
                }
                $shares[$last['id']] = $adjusted;
            }
        }

        return $shares[$allocation->id] ?? $this->cappedGstShare($paid, $total, $invoiceGst);
    }

    private function cappedGstShare(float $paid, float $total, float $invoiceGst): float
    {
        $share = round($paid * $invoiceGst / $total, 2);

        if ($invoiceGst > 0) {
            return min($paid, max(0.0, $share));
        }

        return $share;
    }

    /**
     * Paid allocations on an invoice, earliest receipt first.
     *
     * @return list<array{id: int, amount: float}>
     */
    private function paidInvoiceAllocationRows(Invoice $invoice): array
    {
        $allocations = $invoice->relationLoaded('paymentAllocations')
            ? $invoice->paymentAllocations
            : $invoice->paymentAllocations()->with('transaction')->get();

        return $allocations
            ->filter(function (InvoicePaymentAllocation $row): bool {
                $status = $row->transaction?->payment_status;

                return $status === null || $status === 'paid';
            })
            ->sortBy(function (InvoicePaymentAllocation $row): string {
                $date = $row->transaction?->paid_at ?? $row->transaction?->date;

                return ($date?->toDateString() ?? '9999-12-31').'-'.str_pad((string) $row->id, 10, '0', STR_PAD_LEFT);
            })
            ->values()
            ->map(fn (InvoicePaymentAllocation $row): array => [
                'id' => (int) $row->id,
                'amount' => round((float) $row->amount, 2),
            ])
            ->all();
    }

    private function gstSourceBankLabel(Transaction $transaction): string
    {
        $bankAccount = $transaction->bankAccount;
        if ($bankAccount === null) {
            return '';
        }

        $label = trim((string) $bankAccount->bank_name);
        $accountName = trim((string) ($bankAccount->account_name ?? ''));
        if ($accountName !== '') {
            $label = $label === '' ? $accountName : $label.' ('.$accountName.')';
        }

        return $label;
    }

    /**
     * @return array{sales_ex_gst: float, purchases_ex_gst: float, gst_collected: float, gst_credits: float}|null
     */
    private function classifyPaidGstActivity(string $type, float $gst, float $net, ?float $invoiceGstCredits = null, ?float $invoiceGstCollected = null): ?array
    {
        $excluded = array_values(array_unique(array_merge(
            Transaction::paygPaymentTypes(),
            Transaction::gstRemittanceTypes(),
            Transaction::gstWorksheetExcludedTypes(),
        )));

        if (in_array($type, $excluded, true)) {
            return null;
        }

        $isIncome = array_key_exists($type, Transaction::$incomeTypes);

        if ($invoiceGstCollected !== null && $isIncome) {
            return [
                'sales_ex_gst' => $net,
                'purchases_ex_gst' => 0.0,
                'gst_collected' => round(max(0.0, $invoiceGstCollected), 2),
                'gst_credits' => round(max(0.0, (float) ($invoiceGstCredits ?? 0)), 2),
            ];
        }

        $countsGst = $gst > 0;
        $credits = $countsGst && ! $isIncome ? $gst : 0.0;
        $collected = $countsGst && $isIncome ? $gst : 0.0;

        if ($invoiceGstCredits !== null && $isIncome && $countsGst) {
            $credits = round($invoiceGstCredits, 2);
            if ($gst > 0) {
                $credits = min($gst, max(0.0, $credits));
            }
            $collected = round($gst - $credits, 2);
        }

        return [
            'sales_ex_gst' => $isIncome ? $net : 0.0,
            'purchases_ex_gst' => $isIncome ? 0.0 : $net,
            'gst_collected' => $collected,
            'gst_credits' => $credits,
        ];
    }

    private function netGstFromTransactions(int $entityId, string $start, string $end): float
    {
        $activity = $this->paidTransactionGstActivity($entityId, $start, $end);

        return round($activity['collected'] - $activity['credits'], 2);
    }

    private function sumPaidTransactionAmounts(int $entityId, array $types, string $start, string $end): float
    {
        if ($types === []) {
            return 0.0;
        }

        $period = function ($q) use ($start, $end) {
            $q->where(function ($q2) use ($start, $end) {
                $q2->whereNotNull('paid_at')
                    ->whereDate('paid_at', '>=', $start)
                    ->whereDate('paid_at', '<=', $end);
            })->orWhere(function ($q2) use ($start, $end) {
                $q2->whereNull('paid_at')
                    ->whereDate('date', '>=', $start)
                    ->whereDate('date', '<=', $end);
            });
        };

        $direct = (float) Transaction::query()
            ->where('business_entity_id', $entityId)
            ->where('payment_status', 'paid')
            ->whereIn('transaction_type', $types)
            ->where($period)
            ->sum('amount');

        $fromLines = (float) TransactionLine::query()
            ->whereIn('transaction_type', $types)
            ->whereHas('transaction', function ($q) use ($entityId, $period) {
                $q->where('business_entity_id', $entityId)
                    ->where('payment_status', 'paid')
                    ->where($period);
            })
            ->sum('amount');

        return round($direct + $fromLines, 2);
    }

    /**
     * @return array{asset: float, liability: float, net: float}
     */
    private function directorLoanSummaryForEntity(int $entityId, string $asOfDate): array
    {
        $account = ChartOfAccount::query()
            ->availableForEntity($entityId)
            ->where('is_active', true)
            ->orderBy('account_code')
            ->get()
            ->first(fn (ChartOfAccount $a) => $this->isDirectorEntityLoanAccount($a));

        if (! $account) {
            return ['asset' => 0.0, 'liability' => 0.0, 'net' => 0.0];
        }

        $balanceDc = $this->getAccountBalanceAsOf($account->id, $asOfDate, [$entityId]);
        $owed = $this->liabilityOwedFromGl($balanceDc);

        // owed > 0 = entity owes (liability); owed < 0 = entity is owed (asset).
        // Net sign convention: positive = net asset position (director owes entity).
        return [
            'asset' => round(max(0.0, -$owed), 2),
            'liability' => round(max(0.0, $owed), 2),
            'net' => round(-$owed, 2),
        ];
    }

    /**
     * @param  array<int>  $entityIds
     */
    private function liabilityBalanceByConfigCode(string $configKey, array $entityIds, string $asOfDate): ?float
    {
        $code = config("financial.report_accounts.{$configKey}");
        if (! $code) {
            return null;
        }

        $account = ChartOfAccount::query()
            ->firmWide()
            ->where('account_code', $code)
            ->where('is_active', true)
            ->first()
            ?? ChartOfAccount::query()->firmWide()->where('account_code', $code)->first();

        if (! $account) {
            return null;
        }

        return round($this->liabilityOwedFromGl(
            $this->getAccountBalanceAsOf($account->id, $asOfDate, $entityIds)
        ), 2);
    }

    /**
     * @param  array<int>  $entityIds
     */
    private function assetBalanceByConfigCode(string $configKey, array $entityIds, string $asOfDate): ?float
    {
        $code = config("financial.report_accounts.{$configKey}");
        if (! $code) {
            return null;
        }

        $account = ChartOfAccount::query()
            ->firmWide()
            ->where('account_code', $code)
            ->where('is_active', true)
            ->first()
            ?? ChartOfAccount::query()->firmWide()->where('account_code', $code)->first();

        if (! $account) {
            return null;
        }

        return round($this->getAccountBalanceAsOf($account->id, $asOfDate, $entityIds), 2);
    }

    /**
     * Per-entity P&L columns for consolidated drill-down.
     *
     * @param  array<int>  $entityIds
     * @return array{
     *   entities: EloquentCollection<int, BusinessEntity>,
     *   columns: array<int, array{
     *     entity: BusinessEntity,
     *     income: float,
     *     expenses: float,
     *     net_profit: float
     *   }>
     * }
     */
    public function generateProfitLossEntityBreakdown(array $entityIds, string $startDate, string $endDate): array
    {
        $entities = BusinessEntity::query()
            ->whereIn('id', $entityIds)
            ->orderBy('legal_name')
            ->get();

        $columns = [];

        foreach ($entities as $entity) {
            $pl = $this->generateProfitLoss((int) $entity->id, $startDate, $endDate, true);
            $columns[$entity->id] = [
                'entity' => $entity,
                'income' => round(abs((float) $pl['income']['total']), 2),
                'expenses' => round((float) $pl['expenses']['total'], 2),
                'net_profit' => round((float) $pl['net_profit'], 2),
            ];
        }

        return [
            'entities' => $entities,
            'columns' => $columns,
        ];
    }

    /**
     * Per-entity balance sheet columns for consolidated drill-down.
     *
     * @param  array<int>  $entityIds
     * @return array{
     *   entities: EloquentCollection<int, BusinessEntity>,
     *   bank_cash_account_id: int|null,
     *   columns: array<int, array{
     *     entity: BusinessEntity,
     *     bank_cash: float|null,
     *     total_assets: float,
     *     total_liabilities_equity: float,
     *     out_of_balance: float
     *   }>
     * }
     */
    public function generateBalanceSheetEntityBreakdown(array $entityIds, string $asOfDate): array
    {
        $entities = BusinessEntity::query()
            ->whereIn('id', $entityIds)
            ->orderBy('legal_name')
            ->get();

        $bankCashCode = config('financial.report_accounts.bank_cash');
        $bankCashAccount = $bankCashCode
            ? (ChartOfAccount::query()
                ->firmWide()
                ->where('account_code', $bankCashCode)
                ->where('is_active', true)
                ->first()
                ?? ChartOfAccount::query()->firmWide()->where('account_code', $bankCashCode)->first())
            : null;

        $columns = [];

        foreach ($entities as $entity) {
            $sheet = $this->generateBalanceSheet(
                (int) $entity->id,
                $asOfDate,
                includeBankBreakdown: false
            );
            $totalAssets = (float) $sheet['total_assets'];
            $totalLe = (float) $sheet['total_liabilities_equity'];
            $columns[$entity->id] = [
                'entity' => $entity,
                'bank_cash' => $this->assetBalanceByConfigCode('bank_cash', [(int) $entity->id], $asOfDate),
                'total_assets' => round($totalAssets, 2),
                'total_liabilities_equity' => round($totalLe, 2),
                'out_of_balance' => round($totalAssets - $totalLe, 2),
            ];
        }

        return [
            'entities' => $entities,
            'bank_cash_account_id' => $bankCashAccount?->id,
            'columns' => $columns,
        ];
    }
}
