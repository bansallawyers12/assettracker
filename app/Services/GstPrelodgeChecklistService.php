<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\BankStatementEntry;
use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\Transaction;
use Illuminate\Support\Collection;

class GstPrelodgeChecklistService
{
    /**
     * Open items that can still change a cash-basis BAS for one entity and period.
     *
     * @return array{
     *     unmatched_statement_lines: array{count: int, url: string|null},
     *     draft_invoices: array{count: int, url: string},
     *     draft_bills: array{count: int, url: string},
     *     unpaid_bills: array{count: int, url: string},
     *     ready: bool
     * }
     */
    public function forEntityPeriod(BusinessEntity $entity, string $start, string $end): array
    {
        $unmatched = $this->unmatchedStatementLines($entity, $start, $end);
        $draftInvoices = Invoice::query()
            ->where('business_entity_id', $entity->id)
            ->where('status', 'draft')
            ->whereBetween('issue_date', [$start, $end])
            ->count();
        $draftBills = Transaction::query()
            ->where('business_entity_id', $entity->id)
            ->draft()
            ->whereBetween('date', [$start, $end])
            ->count();
        $unpaidBills = Transaction::query()
            ->where('business_entity_id', $entity->id)
            ->awaitingExpensePayment()
            ->where(function ($query) use ($start, $end): void {
                $query->whereBetween('date', [$start, $end])
                    ->orWhereBetween('due_date', [$start, $end]);
            })
            ->count();

        return [
            'unmatched_statement_lines' => $unmatched,
            'draft_invoices' => [
                'count' => $draftInvoices,
                'url' => route('invoices.index', [
                    'entity_id' => $entity->id,
                    'status' => 'draft',
                ]),
            ],
            'draft_bills' => [
                'count' => $draftBills,
                'url' => route('bills-tasks.index', [
                    'tab' => 'drafts',
                    'entity_id' => $entity->id,
                ]),
            ],
            'unpaid_bills' => [
                'count' => $unpaidBills,
                'url' => route('bills-tasks.index', [
                    'tab' => 'unpaid',
                    'entity_id' => $entity->id,
                ]),
            ],
            'ready' => $unmatched['count'] === 0
                && $draftInvoices === 0
                && $draftBills === 0
                && $unpaidBills === 0,
        ];
    }

    /**
     * @return array{count: int, url: string|null}
     */
    private function unmatchedStatementLines(BusinessEntity $entity, string $start, string $end): array
    {
        $accountIds = $this->operatingBankAccountIds($entity);
        if ($accountIds === []) {
            return ['count' => 0, 'url' => null];
        }

        $entries = BankStatementEntry::query()
            ->whereIn('bank_account_id', $accountIds)
            ->whereNull('transaction_id')
            ->whereBetween('date', [$start, $end])
            ->orderBy('bank_account_id')
            ->get(['id', 'bank_account_id']);

        $firstAccountId = $entries->first()?->bank_account_id;

        return [
            'count' => $entries->count(),
            'url' => $firstAccountId
                ? route('bank-accounts.unmatched-lines.page', [
                    'bankAccount' => $firstAccountId,
                    'business_entity_id' => $entity->id,
                ])
                : null,
        ];
    }

    /**
     * @return list<int>
     */
    private function operatingBankAccountIds(BusinessEntity $entity): array
    {
        $linked = $entity->linkedBankAccounts()->get();
        $owned = $entity->bankAccounts()->get();

        /** @var Collection<int, BankAccount> $accounts */
        $accounts = $linked->concat($owned)->unique('id')->values();

        return $accounts
            ->reject(fn (BankAccount $account) => $account->isLoanLedgerAccount())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
