<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\BankAccountStatement;
use App\Models\BankStatementEntry;
use Carbon\Carbon;

class BankAccountsOverviewService
{
    public function __construct(private BankAccountBalanceSnapshotService $balanceSnapshots) {}

    /**
     * @return array{
     *     holderGroups: list<array{key: string, label: string, type: string, accounts: list<array<string, mixed>>}>,
     *     holderOptions: list<array{key: string, label: string, type: string}>,
     *     selectedHolder: string,
     *     needsAttention: list<array<string, mixed>>
     * }
     */
    public function overview(?string $selectedHolder = null, bool $keepHolderWithoutAccounts = false): array
    {
        $accounts = BankAccount::query()
            ->visibleInPortfolio()
            ->with([
                'holderEntity',
                'holderPerson',
                'transactions.bankStatementEntries',
                'transactions.lines',
                'bankStatementEntries',
                'statements',
            ])
            ->orderBy('account_name')
            ->get();

        $workingEntityId = $this->workingEntityIdFromHolder($selectedHolder);

        $holderGroups = [];
        foreach (BankAccount::groupedByHolder($accounts) as $group) {
            $holderGroups[] = [
                'key' => $group['key'],
                'label' => $group['label'],
                'type' => BankAccount::holderTypeLabel((string) $group['type']),
                'accounts' => $group['accounts']
                    ->map(fn (BankAccount $account): array => $this->accountCard($account, $workingEntityId))
                    ->values()
                    ->all(),
            ];
        }

        $holderOptions = array_map(
            fn (array $group): array => [
                'key' => $group['key'],
                'label' => $group['label'],
                'type' => $group['type'],
            ],
            $holderGroups
        );

        $selectedHolder = (string) $selectedHolder;
        $holderKeys = array_column($holderGroups, 'key');
        if ($selectedHolder !== '' && ! $keepHolderWithoutAccounts && ! in_array($selectedHolder, $holderKeys, true)) {
            $selectedHolder = '';
        }

        $visibleGroups = $selectedHolder === ''
            ? $holderGroups
            : array_values(array_filter(
                $holderGroups,
                fn (array $group): bool => $group['key'] === $selectedHolder
            ));

        return [
            'holderGroups' => $visibleGroups,
            'holderOptions' => $holderOptions,
            'selectedHolder' => $selectedHolder,
            'needsAttention' => $this->needsAttention($visibleGroups),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function accountCard(BankAccount $account, ?int $workingEntityId = null): array
    {
        $snapshot = $this->balanceSnapshots->snapshot($account);
        $unmatched = $account->unmatchedStatementEntryCount();
        $hasStatement = $snapshot['statement'] !== null;
        $difference = $snapshot['difference'];
        $isReconciled = $difference !== null && abs($difference) < 0.005 && $unmatched === 0;
        $lastEntry = $this->lastEntryDate($account);
        $entriesStale = $lastEntry !== null && $lastEntry->lt(now()->subMonths(3)->startOfDay());
        $entityQuery = $workingEntityId !== null
            && $account->eligibleTransactionEntities()->contains('id', $workingEntityId)
                ? ['business_entity_id' => $workingEntityId]
                : [];
        $transactionsUrl = route('bank-accounts.transactions.page', $account);
        $unmatchedUrl = route('bank-accounts.unmatched-lines.page', array_merge(
            ['bankAccount' => $account],
            $entityQuery
        ));

        return [
            'id' => (int) $account->id,
            'name' => $account->account_name ?: BankAccount::purposeLabel((string) $account->account_purpose),
            'bank' => $account->bank_name,
            'bsb' => BankAccount::formatBsb($account->bsb) ?: $account->bsb,
            'masked_number' => $account->maskedAccountNumber() ?: '—',
            'purpose' => BankAccount::purposeLabel((string) $account->account_purpose),
            'is_loan' => $account->isLoanLedgerAccount(),
            'statement' => $snapshot['statement'],
            'statement_as_of' => $this->statementAsOfLabel($snapshot['statement_as_of']),
            'last_entry_date' => $lastEntry?->toDateString(),
            'last_entry_label' => $lastEntry?->format('j M Y'),
            'entries_stale' => $entriesStale,
            'books' => $snapshot['books'],
            'difference' => $difference,
            'unmatched' => $unmatched,
            'has_statement' => $hasStatement,
            'is_reconciled' => $isReconciled,
            'transactions_url' => $transactionsUrl,
            'unmatched_url' => $unmatchedUrl,
        ];
    }

    private function lastEntryDate(BankAccount $account): ?Carbon
    {
        $dates = collect();

        if ($account->relationLoaded('bankStatementEntries')) {
            $dates = $dates->merge(
                $account->bankStatementEntries
                    ->map(fn (BankStatementEntry $entry) => $entry->date?->toDateString())
            );
        }

        if ($account->relationLoaded('statements')) {
            $dates = $dates->merge(
                $account->statements
                    ->map(fn (BankAccountStatement $statement) => $statement->statement_period_end?->toDateString())
            );
        }

        $latest = $dates->filter()->max();

        return $latest !== null ? Carbon::parse($latest)->startOfDay() : null;
    }

    private function workingEntityIdFromHolder(?string $selectedHolder): ?int
    {
        if (! is_string($selectedHolder) || preg_match('/^entity:(\d+)$/', $selectedHolder, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    private function statementAsOfLabel(?string $asOf): ?string
    {
        if ($asOf === null || $asOf === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('d/m/Y', $asOf)->format('j M');
        } catch (\Throwable) {
            return $asOf;
        }
    }

    /**
     * @param  list<array{label: string, type: string, accounts: list<array<string, mixed>>}>  $holderGroups
     * @return list<array<string, mixed>>
     */
    private function needsAttention(array $holderGroups): array
    {
        $items = [];

        foreach ($holderGroups as $group) {
            foreach ($group['accounts'] as $account) {
                $needsWork = ($account['unmatched'] ?? 0) > 0
                    || ($account['has_statement'] && ! $account['is_reconciled'])
                    || ! $account['has_statement']
                    || ($account['entries_stale'] ?? false);

                if ($needsWork) {
                    $items[] = $account + ['holder' => $group['label']];
                }
            }
        }

        return $items;
    }
}
