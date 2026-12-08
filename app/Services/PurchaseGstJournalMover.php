<?php

namespace App\Services;

use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Moves purchase-GST journal lines that a transaction posted to 1140 onto 2100.
 * Manual journals and any other source stay on 1140. Amounts are not rebuilt.
 */
class PurchaseGstJournalMover
{
    /**
     * @return array{moved_lines: int, transactions_marked: int}
     */
    public function move(): array
    {
        $receivableIds = $this->receivableAccountIds();
        $clearing = $this->clearingAccount();

        if ($receivableIds->isEmpty() || $clearing === null) {
            return ['moved_lines' => 0, 'transactions_marked' => 0];
        }

        $receivableIds = $receivableIds->reject(fn (int $id): bool => $id === (int) $clearing->id)->values();
        if ($receivableIds->isEmpty()) {
            return ['moved_lines' => 0, 'transactions_marked' => 0];
        }

        $lineIds = $this->transactionGstLineIds($receivableIds);
        if ($lineIds->isEmpty()) {
            return ['moved_lines' => 0, 'transactions_marked' => 0];
        }

        $transactionIds = $this->transactionIdsForLines($receivableIds);

        $movedLines = 0;
        $transactionsMarked = 0;

        DB::transaction(function () use ($lineIds, $transactionIds, $clearing, &$movedLines, &$transactionsMarked): void {
            $lineIds->chunk(500)->each(function (Collection $ids) use ($clearing, &$movedLines): void {
                $movedLines += JournalLine::query()
                    ->whereIn('id', $ids->all())
                    ->update(['chart_of_account_id' => $clearing->id]);

                JournalLine::query()
                    ->whereIn('id', $ids->all())
                    ->where('description', 'GST Receivable')
                    ->update(['description' => 'GST']);
            });

            $transactionIds->chunk(500)->each(function (Collection $ids) use (&$transactionsMarked): void {
                $transactionsMarked += Transaction::query()
                    ->whereIn('id', $ids->all())
                    ->where('expense_gst_on_clearing', false)
                    ->update(['expense_gst_on_clearing' => true]);
            });
        });

        return [
            'moved_lines' => $movedLines,
            'transactions_marked' => $transactionsMarked,
        ];
    }

    /**
     * @return array{lines: int, transactions: int}
     */
    public function preview(): array
    {
        $receivableIds = $this->receivableAccountIds();
        $clearing = $this->clearingAccount();

        if ($receivableIds->isEmpty() || $clearing === null) {
            return ['lines' => 0, 'transactions' => 0];
        }

        $receivableIds = $receivableIds->reject(fn (int $id): bool => $id === (int) $clearing->id)->values();
        if ($receivableIds->isEmpty()) {
            return ['lines' => 0, 'transactions' => 0];
        }

        return [
            'lines' => $this->transactionGstLineIds($receivableIds)->count(),
            'transactions' => $this->transactionIdsForLines($receivableIds)->count(),
        ];
    }

    /**
     * @return Collection<int, int>
     */
    private function receivableAccountIds(): Collection
    {
        $code = (string) config('financial.report_accounts.gst_receivable', '1140');

        return ChartOfAccount::query()
            ->where(function ($query) use ($code): void {
                $query->where('account_code', $code)
                    ->orWhere('account_name', 'GST Receivable');
            })
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();
    }

    private function clearingAccount(): ?ChartOfAccount
    {
        $code = (string) config('financial.report_accounts.gst_clearing', '2100');

        return ChartOfAccount::query()->where('account_code', $code)->first()
            ?? ChartOfAccount::query()->where('account_name', 'GST Payable')->first()
            ?? ChartOfAccount::query()->where('account_name', 'GST Clearing')->first();
    }

    /**
     * @param  Collection<int, int>  $receivableIds
     * @return Collection<int, int>
     */
    private function transactionGstLineIds(Collection $receivableIds): Collection
    {
        return JournalLine::query()
            ->whereIn('chart_of_account_id', $receivableIds->all())
            ->whereHas('journalEntry', function ($query): void {
                $query->where('source_type', Transaction::class)
                    ->whereNotNull('source_id');
            })
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values();
    }

    /**
     * @param  Collection<int, int>  $receivableIds
     * @return Collection<int, int>
     */
    private function transactionIdsForLines(Collection $receivableIds): Collection
    {
        return JournalEntry::query()
            ->where('source_type', Transaction::class)
            ->whereNotNull('source_id')
            ->whereHas('journalLines', function ($query) use ($receivableIds): void {
                $query->whereIn('chart_of_account_id', $receivableIds->all());
            })
            ->pluck('source_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();
    }
}
