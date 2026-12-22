<?php

namespace App\Http\Controllers\Dev;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BankAccountsOverviewSampleController extends Controller
{
    public function show(Request $request): View
    {
        $allHolderGroups = $this->sampleHolderGroups();
        $selectedHolder = (string) $request->query('holder', '');
        $holderKeys = array_column($allHolderGroups, 'key');

        if ($selectedHolder !== '' && ! in_array($selectedHolder, $holderKeys, true)) {
            $selectedHolder = '';
        }

        $holderGroups = $selectedHolder === ''
            ? $allHolderGroups
            : array_values(array_filter(
                $allHolderGroups,
                fn (array $group): bool => $group['key'] === $selectedHolder
            ));

        return view('dev.bank-accounts-overview-sample', [
            'holderGroups' => $holderGroups,
            'holderOptions' => $allHolderGroups,
            'selectedHolder' => $selectedHolder,
            'needsAttention' => $this->needsAttention($holderGroups),
        ]);
    }

    /**
     * @return list<array{
     *     key: string,
     *     label: string,
     *     type: string,
     *     accounts: list<array<string, mixed>>
     * }>
     */
    private function sampleHolderGroups(): array
    {
        $currentEntryDate = now()->subDay()->toDateString();
        $staleEntryDate = now()->subMonths(4)->toDateString();

        return [
            [
                'key' => 'maanya-street',
                'label' => 'Maanya Street Pty Ltd',
                'type' => 'Entity',
                'accounts' => [
                    $this->account(
                        name: 'ANZ Operating',
                        bank: 'ANZ',
                        bsb: '013-664',
                        maskedNumber: '****4733',
                        purpose: 'General',
                        statement: 406.37,
                        lastEntryDate: $currentEntryDate,
                        books: 1.55,
                        unmatched: 8,
                    ),
                    $this->account(
                        name: 'Westpac Business One',
                        bank: 'Westpac',
                        bsb: '033-002',
                        maskedNumber: '****1820',
                        purpose: 'General',
                        statement: 16436.37,
                        lastEntryDate: $currentEntryDate,
                        books: -551471.20,
                        unmatched: 8,
                    ),
                    $this->account(
                        name: '219 South GHC',
                        bank: 'Westpac',
                        bsb: '033-048',
                        maskedNumber: '****6961',
                        purpose: 'Rent receiving',
                        statement: 22214.43,
                        lastEntryDate: $currentEntryDate,
                        books: 157998.09,
                        unmatched: 14,
                    ),
                    $this->account(
                        name: '219 South GHC Offset',
                        bank: 'Westpac',
                        bsb: '033-048',
                        maskedNumber: '****7044',
                        purpose: 'Offset',
                        statement: 84210.00,
                        lastEntryDate: $currentEntryDate,
                        books: 84210.00,
                        unmatched: 0,
                    ),
                    $this->account(
                        name: '219 South GHC Loan',
                        bank: 'Westpac',
                        bsb: '033-048',
                        maskedNumber: '****7798',
                        purpose: 'Loan',
                        statement: -1972416.59,
                        lastEntryDate: $currentEntryDate,
                        books: -1972416.59,
                        unmatched: 0,
                        isLoan: true,
                    ),
                    $this->account(
                        name: 'Investment Property Loan',
                        bank: 'Westpac',
                        bsb: '033-636',
                        maskedNumber: '****6553',
                        purpose: 'Loan',
                        statement: -90.71,
                        lastEntryDate: $currentEntryDate,
                        books: -53.39,
                        unmatched: 2,
                        isLoan: true,
                    ),
                    $this->account(
                        name: 'Macquarie Saver',
                        bank: 'Macquarie',
                        bsb: '182-182',
                        maskedNumber: '****9012',
                        purpose: 'General',
                        statement: null,
                        lastEntryDate: null,
                        books: 12500.00,
                        unmatched: 0,
                    ),
                    $this->account(
                        name: 'Westpac Reserve',
                        bank: 'Westpac',
                        bsb: '033-002',
                        maskedNumber: '****4410',
                        purpose: 'General',
                        statement: 5000.00,
                        lastEntryDate: $currentEntryDate,
                        books: 4800.00,
                        unmatched: 0,
                    ),
                ],
            ],
            [
                'key' => 'ajay-bansal',
                'label' => 'Ajay Bansal',
                'type' => 'Person',
                'accounts' => [
                    $this->account(
                        name: 'Personal Everyday',
                        bank: 'CBA',
                        bsb: '062-000',
                        maskedNumber: '****3341',
                        purpose: 'General',
                        statement: 2184.60,
                        lastEntryDate: $staleEntryDate,
                        books: 2184.60,
                        unmatched: 0,
                    ),
                ],
            ],
        ];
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

    /**
     * @return array<string, mixed>
     */
    private function account(
        string $name,
        string $bank,
        string $bsb,
        string $maskedNumber,
        string $purpose,
        ?float $statement,
        ?string $lastEntryDate,
        float $books,
        int $unmatched,
        bool $isLoan = false,
    ): array {
        $hasStatement = $statement !== null;
        $difference = $hasStatement ? round($statement - $books, 2) : null;
        $isReconciled = $difference !== null && abs($difference) < 0.005 && $unmatched === 0;
        $lastEntry = $lastEntryDate !== null ? Carbon::parse($lastEntryDate)->startOfDay() : null;
        $entriesStale = $lastEntry !== null && $lastEntry->lt(now()->subMonths(3)->startOfDay());

        return [
            'name' => $name,
            'bank' => $bank,
            'bsb' => $bsb,
            'masked_number' => $maskedNumber,
            'purpose' => $purpose,
            'is_loan' => $isLoan,
            'statement' => $statement,
            'statement_as_of' => $lastEntry?->format('j M'),
            'last_entry_date' => $lastEntry?->toDateString(),
            'last_entry_label' => $lastEntry?->format('j M Y'),
            'entries_stale' => $entriesStale,
            'books' => $books,
            'difference' => $difference,
            'unmatched' => $unmatched,
            'has_statement' => $hasStatement,
            'is_reconciled' => $isReconciled,
        ];
    }
}
