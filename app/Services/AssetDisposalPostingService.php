<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

class AssetDisposalPostingService
{
    public function __construct(
        private ManualJournalEntryService $manualJournalService,
        private LedgerLockService $ledgerLock,
        private DepreciationPostingService $depreciationPosting,
    ) {}

    public function sync(Asset $asset): void
    {
        $asset->refresh();

        if (! $asset->business_entity_id) {
            return;
        }

        $businessEntity = BusinessEntity::query()->find($asset->business_entity_id);
        if (! $businessEntity) {
            return;
        }

        if ($asset->shouldPostDisposalJournal()) {
            $this->postDisposal($asset, $businessEntity);

            return;
        }

        $this->reverseActiveDisposal($asset, $businessEntity);
    }

    private function postDisposal(Asset $asset, BusinessEntity $businessEntity): void
    {
        $disposalDate = $asset->disposal_date?->toDateString();
        if ($disposalDate === null) {
            return;
        }

        $this->ledgerLock->assertJournalDateOpen($businessEntity, $disposalDate);
        $this->catchUpDepreciation($asset, $disposalDate);
        $asset->refresh();

        $cost = round((float) ($asset->acquisition_cost ?? 0), 2);
        $accumulated = round((float) ($asset->accumulated_depreciation ?? 0), 2);
        $proceeds = round((float) ($asset->disposal_amount ?? 0), 2);
        $bookValue = round($cost - $accumulated, 2);
        $gainOrLoss = round($proceeds - $bookValue, 2);

        $existing = $this->activeDisposalJournal($asset);
        if ($existing && $this->journalMatchesDisposal($existing, $disposalDate, $cost, $accumulated, $proceeds, $gainOrLoss)) {
            $asset->book_value = 0;
            $asset->save();

            return;
        }

        DB::transaction(function () use (
            $asset,
            $businessEntity,
            $disposalDate,
            $cost,
            $accumulated,
            $proceeds,
            $gainOrLoss,
            $existing
        ) {
            if ($existing) {
                $this->reverseJournal($existing, $disposalDate);
            }

            $lines = $this->disposalLines($asset, $cost, $accumulated, $proceeds, $gainOrLoss);
            if ($lines === []) {
                $asset->book_value = 0;
                $asset->save();

                return;
            }

            $entry = $this->manualJournalService->post(
                $businessEntity,
                $disposalDate,
                'Disposal — '.$asset->name,
                $lines,
                $this->nextDisposalReference($asset)
            );

            $entry->source_type = Asset::class;
            $entry->source_id = $asset->id;
            $entry->save();

            $asset->accumulated_depreciation = $accumulated;
            $asset->book_value = 0;
            $asset->save();
        });
    }

    private function reverseActiveDisposal(Asset $asset, BusinessEntity $businessEntity): void
    {
        $existing = $this->activeDisposalJournal($asset);
        if (! $existing) {
            return;
        }

        $reverseDate = $asset->disposal_date?->toDateString()
            ?? $existing->entry_date?->toDateString()
            ?? now()->toDateString();

        $this->ledgerLock->assertJournalDateOpen($businessEntity, $existing->entry_date);
        $this->ledgerLock->assertJournalDateOpen($businessEntity, $reverseDate);

        $this->reverseJournal($existing, $reverseDate);

        $asset->refresh();
        $cost = round((float) ($asset->acquisition_cost ?? 0), 2);
        $accumulated = round((float) ($asset->accumulated_depreciation ?? 0), 2);
        $asset->book_value = max(0, round($cost - $accumulated, 2));
        $asset->save();
    }

    /**
     * @return list<array{chart_of_account_id: int, debit: float, credit: float, description: string}>
     */
    private function disposalLines(
        Asset $asset,
        float $cost,
        float $accumulated,
        float $proceeds,
        float $gainOrLoss
    ): array {
        $assetAccount = $this->ensureAccount(
            '1500',
            'Property & Assets (Capital)',
            'asset',
            'fixed_asset',
            'Investment properties and capital assets held by the entity'
        );
        $accumulatedAccount = $this->ensureAccount(
            (string) config('financial.report_accounts.accumulated_depreciation', '1590'),
            'Accumulated Depreciation',
            'asset',
            'fixed_asset',
            'Contra-asset — accumulated depreciation on capital assets'
        );
        $gainAccount = $this->ensureAccount(
            (string) config('financial.report_accounts.gain_on_disposal', '4910'),
            'Gain on Disposal of Assets',
            'income',
            'other_income',
            'Gain when a depreciable asset is sold for more than its book value'
        );
        $lossAccount = $this->ensureAccount(
            (string) config('financial.report_accounts.loss_on_disposal', '5910'),
            'Loss on Disposal of Assets',
            'expense',
            'other_expense',
            'Loss when a depreciable asset is sold for less than its book value'
        );

        $lines = [];

        if ($accumulated >= 0.01) {
            $lines[] = [
                'chart_of_account_id' => $accumulatedAccount->id,
                'debit' => $accumulated,
                'credit' => 0.0,
                'description' => 'Clear accumulated depreciation',
            ];
        }

        foreach ($this->proceedsReclassLines($asset, $proceeds) as $proceedsLine) {
            $lines[] = $proceedsLine;
        }

        if ($gainOrLoss <= -0.01) {
            $lines[] = [
                'chart_of_account_id' => $lossAccount->id,
                'debit' => abs($gainOrLoss),
                'credit' => 0.0,
                'description' => 'Loss on disposal',
            ];
        }

        if ($cost >= 0.01) {
            $lines[] = [
                'chart_of_account_id' => $assetAccount->id,
                'debit' => 0.0,
                'credit' => $cost,
                'description' => 'Clear asset cost',
            ];
        }

        if ($gainOrLoss >= 0.01) {
            $lines[] = [
                'chart_of_account_id' => $gainAccount->id,
                'debit' => 0.0,
                'credit' => $gainOrLoss,
                'description' => 'Gain on disposal',
            ];
        }

        return $lines;
    }

    /**
     * Reclass sale proceeds already credited by a bank transaction or invoice.
     * Cash and receivables stay on those source documents.
     *
     * @return list<array{chart_of_account_id: int, debit: float, credit: float, description: string}>
     */
    private function proceedsReclassLines(Asset $asset, float $proceeds): array
    {
        if ($proceeds < 0.01) {
            return [];
        }

        $byAccount = $this->linkedProceedsByAccount($asset);
        $linkedTotal = round(array_sum($byAccount), 2);
        $defaultAccount = $this->assetSalesAccount();

        if ($linkedTotal < 0.01) {
            return [[
                'chart_of_account_id' => $defaultAccount->id,
                'debit' => $proceeds,
                'credit' => 0.0,
                'description' => 'Sale proceeds',
            ]];
        }

        $lines = [];
        foreach ($byAccount as $accountId => $amount) {
            $amount = round((float) $amount, 2);
            if ($amount < 0.01) {
                continue;
            }

            $lines[] = [
                'chart_of_account_id' => (int) $accountId,
                'debit' => $amount,
                'credit' => 0.0,
                'description' => 'Sale proceeds',
            ];
        }

        $difference = round($proceeds - $linkedTotal, 2);
        if ($difference >= 0.01) {
            $lines[] = [
                'chart_of_account_id' => $defaultAccount->id,
                'debit' => $difference,
                'credit' => 0.0,
                'description' => 'Sale proceeds',
            ];
        } elseif ($difference <= -0.01) {
            $lines[] = [
                'chart_of_account_id' => $defaultAccount->id,
                'debit' => 0.0,
                'credit' => abs($difference),
                'description' => 'Sale proceeds',
            ];
        }

        return $lines;
    }

    /**
     * @return array<int, float>
     */
    private function linkedProceedsByAccount(Asset $asset): array
    {
        $byAccount = [];

        $transactions = Transaction::query()
            ->where('asset_id', $asset->id)
            ->where('business_entity_id', $asset->business_entity_id)
            ->where('transaction_type', 'asset_sales')
            ->where('payment_status', Transaction::PAYMENT_STATUS_PAID)
            ->get();

        foreach ($transactions as $transaction) {
            $entry = JournalEntry::query()
                ->where('source_type', Transaction::class)
                ->where('source_id', $transaction->id)
                ->where('business_entity_id', $asset->business_entity_id)
                ->where('is_posted', true)
                ->with('journalLines.chartOfAccount')
                ->first();

            if (! $entry) {
                $net = round((float) $transaction->cashParts()['net'], 2);
                $accountId = $this->assetSalesAccount()->id;
                $byAccount[$accountId] = round(($byAccount[$accountId] ?? 0) + $net, 2);

                continue;
            }

            foreach ($entry->journalLines as $line) {
                $account = $line->chartOfAccount;
                if (! $account || $account->account_type !== 'income') {
                    continue;
                }

                $credit = round((float) $line->credit_amount - (float) $line->debit_amount, 2);
                if (abs($credit) < 0.01) {
                    continue;
                }

                $byAccount[$account->id] = round(($byAccount[$account->id] ?? 0) + $credit, 2);
            }
        }

        $invoices = Invoice::query()
            ->where('asset_id', $asset->id)
            ->where('business_entity_id', $asset->business_entity_id)
            ->where('is_posted', true)
            ->whereNull('lease_id')
            ->with('lines')
            ->get();

        foreach ($invoices as $invoice) {
            foreach ($invoice->lines as $line) {
                $account = ChartOfAccount::query()
                    ->where('account_code', $line->account_code)
                    ->first();

                if (! $account || $account->account_type !== 'income') {
                    continue;
                }

                $net = round((float) $line->line_total / (1 + (float) $line->gst_rate), 2);
                if (abs($net) < 0.01) {
                    continue;
                }

                $byAccount[$account->id] = round(($byAccount[$account->id] ?? 0) + $net, 2);
            }
        }

        return $byAccount;
    }

    private function catchUpDepreciation(Asset $asset, string $disposalDate): void
    {
        if (! $asset->is_depreciable || ! $asset->useful_life_years) {
            return;
        }

        $this->depreciationPosting->postCatchUpForAsset($asset, $disposalDate);
    }

    private function journalMatchesDisposal(
        JournalEntry $entry,
        string $disposalDate,
        float $cost,
        float $accumulated,
        float $proceeds,
        float $gainOrLoss
    ): bool {
        if ($entry->entry_date?->toDateString() !== $disposalDate) {
            return false;
        }

        $entry->loadMissing('journalLines.chartOfAccount');

        $costCredit = 0.0;
        $accumDebit = 0.0;
        $gainCredit = 0.0;
        $lossDebit = 0.0;
        $cashOrReceivable = 0.0;
        $incomeNetDebit = 0.0;

        foreach ($entry->journalLines as $line) {
            $code = (string) ($line->chartOfAccount?->account_code ?? '');
            $debit = (float) $line->debit_amount;
            $credit = (float) $line->credit_amount;

            if (in_array($code, ['1100', '1130'], true)) {
                $cashOrReceivable += $debit + $credit;
            }
            if (($line->chartOfAccount?->account_type ?? '') === 'income'
                && $code !== (string) config('financial.report_accounts.gain_on_disposal', '4910')) {
                $incomeNetDebit += $debit - $credit;
            }
            if ($code === '1500') {
                $costCredit += $credit - $debit;
            }
            if ($code === (string) config('financial.report_accounts.accumulated_depreciation', '1590')) {
                $accumDebit += $debit - $credit;
            }
            if ($code === (string) config('financial.report_accounts.gain_on_disposal', '4910')) {
                $gainCredit += $credit - $debit;
            }
            if ($code === (string) config('financial.report_accounts.loss_on_disposal', '5910')) {
                $lossDebit += $debit - $credit;
            }
        }

        $expectedGain = $gainOrLoss >= 0.01 ? $gainOrLoss : 0.0;
        $expectedLoss = $gainOrLoss <= -0.01 ? abs($gainOrLoss) : 0.0;

        return $cashOrReceivable < 0.01
            && abs($costCredit - $cost) < 0.01
            && abs($accumDebit - $accumulated) < 0.01
            && abs($gainCredit - $expectedGain) < 0.01
            && abs($lossDebit - $expectedLoss) < 0.01
            && abs($incomeNetDebit - $proceeds) < 0.01
            && abs((float) $entry->total_debit - (float) $entry->total_credit) < 0.01;
    }

    private function activeDisposalJournal(Asset $asset): ?JournalEntry
    {
        return JournalEntry::query()
            ->where('source_type', Asset::class)
            ->where('source_id', $asset->id)
            ->where('reference_number', 'like', 'DISP-'.$asset->id.'%')
            ->whereNull('reverses_journal_entry_id')
            ->whereDoesntHave('reversedBy')
            ->orderByDesc('id')
            ->first();
    }

    private function reverseJournal(JournalEntry $entry, string $entryDate): void
    {
        $entry->loadMissing(['journalLines', 'businessEntity']);

        $lines = [];
        foreach ($entry->journalLines as $line) {
            $lines[] = [
                'chart_of_account_id' => (int) $line->chart_of_account_id,
                'debit' => (float) $line->credit_amount,
                'credit' => (float) $line->debit_amount,
                'description' => $line->description,
            ];
        }

        $businessEntity = $entry->businessEntity;
        if (! $businessEntity) {
            throw new \DomainException('Journal is missing its entity.');
        }

        $reversal = $this->manualJournalService->post(
            $businessEntity,
            $entryDate,
            'Reversal of '.$entry->reference_number,
            $lines,
            'REV-'.$entry->reference_number,
            (int) $entry->id
        );

        $reversal->source_type = Asset::class;
        $reversal->source_id = $entry->source_id;
        $reversal->save();
    }

    private function nextDisposalReference(Asset $asset): string
    {
        $base = 'DISP-'.$asset->id;
        if (! JournalEntry::query()->where('reference_number', $base)->exists()) {
            return $base;
        }

        $suffix = 2;
        while (JournalEntry::query()->where('reference_number', $base.'-'.$suffix)->exists()) {
            $suffix++;
        }

        return $base.'-'.$suffix;
    }

    private function assetSalesAccount(): ChartOfAccount
    {
        return ChartOfAccount::query()->where('account_name', 'Asset Sales')->where('is_active', true)->first()
            ?? ChartOfAccount::query()->where('account_name', 'Asset Sales')->first()
            ?? $this->ensureAccount(
                '4900',
                'Other Income',
                'income',
                'other_income',
                'Miscellaneous income not classified elsewhere'
            );
    }

    private function ensureAccount(
        string $code,
        string $name,
        string $type,
        string $category,
        string $description
    ): ChartOfAccount {
        $account = ChartOfAccount::query()->where('account_code', $code)->first();
        if ($account) {
            if (! $account->is_active) {
                $account->is_active = true;
                $account->save();
            }

            return $account;
        }

        return ChartOfAccount::query()->create([
            'account_code' => $code,
            'account_name' => $name,
            'account_type' => $type,
            'account_category' => $category,
            'description' => $description,
            'is_active' => true,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);
    }
}
