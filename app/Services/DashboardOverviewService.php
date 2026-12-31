<?php

namespace App\Services;

use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\InvoicePaymentAllocation;
use App\Models\Transaction;
use App\Support\FinancialYear;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class DashboardOverviewService
{
    public function __construct(
        private BankAccountsOverviewService $bankOverview,
        private FinancialReportService $reports,
        private AtoDueDateService $atoDueDates,
    ) {}

    /**
     * @param  Collection<int, BusinessEntity>  $entities
     * @return array<string, mixed>
     */
    public function build(Collection $entities, ?int $selectedEntityId, string $period): array
    {
        $period = in_array($period, ['month', 'quarter', 'year'], true) ? $period : 'month';
        $selectedEntity = $selectedEntityId !== null
            ? $entities->firstWhere('id', $selectedEntityId)
            : null;

        if ($selectedEntityId !== null && $selectedEntity === null) {
            $selectedEntityId = null;
        }

        $scopedEntities = $selectedEntity !== null
            ? collect([$selectedEntity])
            : $entities;
        $entityIds = $scopedEntities->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $holderKey = $selectedEntity !== null ? 'entity:'.$selectedEntity->id : null;
        $bankOverview = $this->bankOverview->overview($holderKey);
        $holderMatched = $holderKey === null || ($bankOverview['selectedHolder'] ?? '') === $holderKey;
        $banks = $holderMatched
            ? collect($bankOverview['holderGroups'])
                ->flatMap(fn (array $group): array => $group['accounts'])
                ->values()
            : collect();
        $needsAttention = $holderMatched ? $bankOverview['needsAttention'] : [];

        $cash = round((float) $banks
            ->reject(fn (array $account): bool => (bool) $account['is_loan'])
            ->sum(fn (array $account): float => (float) $account['books']), 2);

        $invoices = $this->invoiceSummary($entityIds);
        $bills = $this->billSummary($entityIds);
        $monthPnl = $this->profitLoss($entityIds, 'month');
        $pnl = $period === 'month' ? $monthPnl : $this->profitLoss($entityIds, $period);
        $bas = $this->basRows($scopedEntities);
        $nextBas = collect($bas)->sortBy('due_sort')->first();

        return [
            'selectedEntityId' => $selectedEntityId,
            'period' => $period,
            'scopeLabel' => $selectedEntity?->legal_name ?? 'All entities',
            'kpis' => [
                'cash' => $cash,
                'invoices_owed' => $invoices['owed'],
                'invoices_overdue' => $invoices['overdue'],
                'bills_to_pay' => $bills['owed'],
                'bills_overdue' => $bills['overdue'],
                'profit' => $monthPnl['profit'],
                'bas_due' => $nextBas['due'] ?? '—',
                'bas_period' => $nextBas['period'] ?? 'No BAS due date',
            ],
            'banks' => $banks->all(),
            'needsAttention' => $needsAttention,
            'tasks' => $this->tasks($needsAttention, $invoices, $bills, $scopedEntities),
            'invoices' => $invoices,
            'bills' => $bills,
            'pnl' => $pnl,
            'cashFlow' => $this->cashFlow($entityIds),
            'watchlist' => $this->watchlist($entityIds),
            'bas' => array_slice($bas, 0, 8),
            'basTotal' => count($bas),
            'recentPayments' => $this->recentPayments($entityIds),
        ];
    }

    /**
     * @param  list<int>  $entityIds
     * @return array{owed: float, due: float, overdue: float, overdue_count: int, items: list<array<string, mixed>>}
     */
    private function invoiceSummary(array $entityIds): array
    {
        if ($entityIds === []) {
            return ['owed' => 0.0, 'due' => 0.0, 'overdue' => 0.0, 'overdue_count' => 0, 'items' => []];
        }

        $invoices = Invoice::query()
            ->unpaidPosted()
            ->whereIn('business_entity_id', $entityIds)
            ->with(['businessEntity', 'paymentAllocations'])
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();

        $owed = 0.0;
        $overdue = 0.0;
        $overdueCount = 0;
        $items = [];

        foreach ($invoices as $invoice) {
            $amount = $invoice->amountDue();
            $isOverdue = $invoice->due_date !== null && $invoice->due_date->lt(now()->startOfDay());
            $owed += $amount;
            if ($isOverdue) {
                $overdue += $amount;
                $overdueCount++;
            }

            if (count($items) < 8) {
                $items[] = [
                    'name' => $invoice->invoice_number ?: ($invoice->customer_name ?: 'Invoice'),
                    'entity' => $invoice->businessEntity?->legal_name ?? 'Unknown entity',
                    'amount' => $amount,
                    'status' => $isOverdue ? 'Overdue' : 'Due',
                    'due' => $invoice->due_date?->format('d M Y') ?? 'No due date',
                    'url' => route('business-entities.invoices.show', [$invoice->business_entity_id, $invoice]),
                ];
            }
        }

        $owed = round($owed, 2);
        $overdue = round($overdue, 2);

        return [
            'owed' => $owed,
            'due' => round($owed - $overdue, 2),
            'overdue' => $overdue,
            'overdue_count' => $overdueCount,
            'items' => $items,
        ];
    }

    /**
     * @param  list<int>  $entityIds
     * @return array{owed: float, due: float, overdue: float, items: list<array<string, mixed>>}
     */
    private function billSummary(array $entityIds): array
    {
        if ($entityIds === []) {
            return ['owed' => 0.0, 'due' => 0.0, 'overdue' => 0.0, 'items' => []];
        }

        $bills = Transaction::query()
            ->whereIn('business_entity_id', $entityIds)
            ->where('payment_status', 'unpaid')
            ->with(['businessEntity', 'vendor'])
            ->orderBy('due_date')
            ->orderBy('id')
            ->get()
            ->filter(fn (Transaction $transaction): bool => $transaction->direction === 'expense');

        $owed = 0.0;
        $overdue = 0.0;
        $items = [];

        foreach ($bills as $bill) {
            $amount = round((float) $bill->amount, 2);
            $isOverdue = $bill->due_date !== null && $bill->due_date->lt(now()->startOfDay());
            $owed += $amount;
            if ($isOverdue) {
                $overdue += $amount;
            }

            if (count($items) < 8) {
                $items[] = [
                    'name' => $bill->vendor_display ?: ($bill->description ?: 'Unpaid bill'),
                    'entity' => $bill->businessEntity?->legal_name ?? 'Unknown entity',
                    'amount' => $amount,
                    'status' => $isOverdue ? 'Overdue' : 'Due',
                    'due' => $bill->due_date?->format('d M Y') ?? 'No due date',
                    'url' => route('business-entities.show', [$bill->business_entity_id, 'transaction_id' => $bill->id]).'#tab_transactions',
                ];
            }
        }

        $owed = round($owed, 2);
        $overdue = round($overdue, 2);

        return [
            'owed' => $owed,
            'due' => round($owed - $overdue, 2),
            'overdue' => $overdue,
            'items' => $items,
        ];
    }

    /**
     * @param  list<int>  $entityIds
     * @return array{income: float, expenses: float, profit: float, label: string}
     */
    private function profitLoss(array $entityIds, string $period): array
    {
        [$start, $end, $label] = $this->periodBounds($period);

        if ($entityIds === []) {
            return ['income' => 0.0, 'expenses' => 0.0, 'profit' => 0.0, 'label' => $label];
        }

        $report = $this->reports->generateProfitLoss($entityIds, $start->toDateString(), $end->toDateString());

        return [
            'income' => round(abs((float) $report['income']['total']), 2),
            'expenses' => round(abs((float) $report['expenses']['total']), 2),
            'profit' => round((float) $report['net_profit'], 2),
            'label' => $label,
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    private function periodBounds(string $period): array
    {
        $today = now()->startOfDay();

        return match ($period) {
            'quarter' => [$today->copy()->firstOfQuarter(), $today->copy()->lastOfQuarter(), 'This quarter'],
            'year' => [FinancialYear::currentStart($today), FinancialYear::currentEnd($today), 'This financial year'],
            default => [$today->copy()->startOfMonth(), $today->copy()->endOfMonth(), 'This month'],
        };
    }

    /**
     * @param  list<int>  $entityIds
     * @return list<array{month: string, in: float, out: float}>
     */
    private function cashFlow(array $entityIds): array
    {
        $rows = [];
        $start = now()->startOfMonth()->subMonths(5);

        for ($i = 0; $i < 6; $i++) {
            $monthStart = $start->copy()->addMonths($i);
            $rows[] = [
                'month' => $monthStart->format('M'),
                'in' => 0.0,
                'out' => 0.0,
                'key' => $monthStart->format('Y-m'),
            ];
        }

        if ($entityIds === []) {
            return array_map(fn (array $row): array => [
                'month' => $row['month'],
                'in' => $row['in'],
                'out' => $row['out'],
            ], $rows);
        }

        $transactions = Transaction::query()
            ->whereIn('business_entity_id', $entityIds)
            ->where('payment_status', 'paid')
            ->whereDate('date', '>=', $start->toDateString())
            ->where('transaction_type', '!=', Transaction::TYPE_INTERNAL_TRANSFER)
            ->get(['id', 'date', 'amount', 'transaction_type', 'payment_status']);

        $indexed = [];
        foreach ($rows as $index => $row) {
            $indexed[$row['key']] = $index;
        }

        foreach ($transactions as $transaction) {
            $key = $transaction->date?->format('Y-m');
            if ($key === null || ! isset($indexed[$key])) {
                continue;
            }

            $amount = abs((float) $transaction->amount);
            if ($transaction->direction === 'income') {
                $rows[$indexed[$key]]['in'] += $amount;
            } else {
                $rows[$indexed[$key]]['out'] += $amount;
            }
        }

        return array_map(fn (array $row): array => [
            'month' => $row['month'],
            'in' => round($row['in'], 2),
            'out' => round($row['out'], 2),
        ], $rows);
    }

    /**
     * @param  list<int>  $entityIds
     * @return list<array{name: string, month: float, ytd: float}>
     */
    private function watchlist(array $entityIds): array
    {
        if ($entityIds === []) {
            return [];
        }

        $today = now()->toDateString();
        $monthStart = now()->startOfMonth()->toDateString();
        $yearStart = FinancialYear::currentStart()->toDateString();
        $balanceSheet = $this->reports->generateBalanceSheet($entityIds, $today, false);
        $monthPnl = $this->reports->generateProfitLoss($entityIds, $monthStart, $today, false);
        $yearPnl = $this->reports->generateProfitLoss($entityIds, $yearStart, $today, false);

        return [
            [
                'name' => 'GST clearing',
                'month' => $this->accountBalanceFromReport($balanceSheet['liabilities'] ?? [], '2100'),
                'ytd' => $this->accountBalanceFromReport($balanceSheet['liabilities'] ?? [], '2100'),
            ],
            [
                'name' => 'Director / entity loan',
                'month' => $this->accountBalanceFromReport($balanceSheet['liabilities'] ?? [], '2500'),
                'ytd' => $this->accountBalanceFromReport($balanceSheet['liabilities'] ?? [], '2500'),
            ],
            [
                'name' => 'Rental income',
                'month' => abs($this->accountBalanceFromReport($monthPnl['income'] ?? [], '4100')),
                'ytd' => abs($this->accountBalanceFromReport($yearPnl['income'] ?? [], '4100')),
            ],
            [
                'name' => 'Interest expense',
                'month' => abs($this->accountBalanceFromReport($monthPnl['expenses'] ?? [], '7500')),
                'ytd' => abs($this->accountBalanceFromReport($yearPnl['expenses'] ?? [], '7500')),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $grouped
     */
    private function accountBalanceFromReport(array $grouped, string $code): float
    {
        foreach ($grouped['by_category'] ?? [] as $category) {
            foreach ($category['accounts'] ?? [] as $row) {
                $account = $row['account'] ?? null;
                if ($account instanceof ChartOfAccount && (string) $account->account_code === $code) {
                    return round((float) $row['balance'], 2);
                }
            }
        }

        return 0.0;
    }

    /**
     * @param  Collection<int, BusinessEntity>  $entities
     * @return list<array{entity: string, period: string, due: string, due_sort: string, status: string}>
     */
    private function basRows(Collection $entities): array
    {
        $rows = [];

        foreach ($entities as $entity) {
            if (! $entity->isGstRegistered()) {
                continue;
            }

            $next = $this->nextBasDue($entity);
            if ($next === null) {
                continue;
            }

            $rows[] = [
                'entity' => $entity->legal_name,
                'period' => $next['period'],
                'due' => $next['due']->format('d M Y'),
                'due_sort' => $next['due']->toDateString(),
                'status' => $next['due']->lt(now()->startOfDay()) ? 'Overdue' : 'Upcoming',
            ];
        }

        usort($rows, fn (array $a, array $b): int => $a['due_sort'] <=> $b['due_sort']);

        return $rows;
    }

    /**
     * @return array{period: string, due: Carbon}|null
     */
    private function nextBasDue(BusinessEntity $entity): ?array
    {
        $today = now()->startOfDay();
        $candidates = [];

        foreach ([0, 1] as $yearOffset) {
            $fy = FinancialYear::forDate($today->copy()->addYears($yearOffset === 0 ? 0 : 1));
            $codes = $entity->effectiveBasReportingFrequency() === 'annual'
                ? ['bas_annual' => 'Annual BAS']
                : [
                    'bas_q1' => 'Jul–Sep',
                    'bas_q2' => 'Oct–Dec',
                    'bas_q3' => 'Jan–Mar',
                    'bas_q4' => 'Apr–Jun',
                ];

            foreach ($codes as $code => $label) {
                $due = $this->atoDueDates->estimate($code, $fy['start'], $fy['end'], $entity);
                if ($due !== null) {
                    $candidates[] = ['period' => $label, 'due' => $due->copy()->startOfDay()];
                }
            }
        }

        $upcoming = collect($candidates)
            ->filter(fn (array $row): bool => $row['due']->gte($today->copy()->subDays(14)))
            ->sortBy(fn (array $row): string => $row['due']->toDateString())
            ->first();

        return $upcoming;
    }

    /**
     * @param  list<int>  $entityIds
     * @return list<array{name: string, amount: float, date: string}>
     */
    private function recentPayments(array $entityIds): array
    {
        if ($entityIds === []) {
            return [];
        }

        return InvoicePaymentAllocation::query()
            ->whereHas('invoice', fn ($query) => $query->whereIn('business_entity_id', $entityIds))
            ->with(['invoice', 'transaction'])
            ->latest('id')
            ->limit(6)
            ->get()
            ->map(fn (InvoicePaymentAllocation $allocation): array => [
                'name' => $allocation->invoice?->invoice_number ?: ($allocation->invoice?->customer_name ?: 'Invoice payment'),
                'amount' => round((float) $allocation->amount, 2),
                'date' => $allocation->transaction?->date?->format('d M Y')
                    ?? $allocation->created_at?->format('d M Y')
                    ?? '—',
            ])
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $needsAttention
     * @param  array{owed: float, due: float, overdue: float, overdue_count: int, items: list<array<string, mixed>>}  $invoices
     * @param  array{owed: float, due: float, overdue: float, items: list<array<string, mixed>>}  $bills
     * @param  Collection<int, BusinessEntity>  $entities
     * @return list<array{label: string, detail: string, tone: string, url: string|null}>
     */
    private function tasks(array $needsAttention, array $invoices, array $bills, Collection $entities): array
    {
        $tasks = [];
        $unmatched = collect($needsAttention)->sum(fn (array $account): int => (int) $account['unmatched']);

        if ($unmatched > 0) {
            $tasks[] = [
                'label' => $unmatched.' bank '.($unmatched === 1 ? 'line' : 'lines').' to reconcile',
                'detail' => collect($needsAttention)->pluck('name')->take(3)->implode(', '),
                'tone' => 'amber',
                'url' => route('bank-accounts.overview'),
            ];
        }

        $overdueInvoices = $invoices['overdue_count'];
        if ($invoices['overdue'] > 0) {
            $tasks[] = [
                'label' => $overdueInvoices.' overdue '.($overdueInvoices === 1 ? 'invoice' : 'invoices'),
                'detail' => '$'.number_format($invoices['overdue'], 2).' overdue',
                'tone' => 'red',
                'url' => route('invoices.index'),
            ];
        }

        if ($bills['overdue'] > 0) {
            $tasks[] = [
                'label' => 'Overdue bills to pay',
                'detail' => '$'.number_format($bills['overdue'], 2).' overdue',
                'tone' => 'red',
                'url' => route('bills-tasks.index', ['tab' => 'unpaid']),
            ];
        }

        $asicRows = BusinessEntity::upcomingAsicRenewalRows(15)
            ->filter(fn (object $row): bool => $entities->contains('id', $row->entity->id));

        foreach ($asicRows as $asicRow) {
            $tasks[] = [
                'label' => 'ASIC annual review',
                'detail' => $asicRow->entity->legal_name.' · due '.$asicRow->due_date->format('d M Y'),
                'tone' => 'blue',
                'url' => route('business-entities.show', $asicRow->entity),
            ];
        }

        return $tasks;
    }
}
