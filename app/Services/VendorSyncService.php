<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\TransactionLine;
use App\Models\Vendor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class VendorSyncService
{
    /**
     * Tables/areas that reference vendors (for display in the admin UI).
     *
     * @return list<string>
     */
    public function referenceAreas(): array
    {
        return [
            'Transactions (vendor_id + vendor_name)',
            'Transaction lines (vendor_id + vendor_name)',
        ];
    }

    /**
     * @return array{
     *     linked_transactions: int,
     *     unlinked_matching_transactions: int,
     *     unlinked_by_previous_name: int,
     *     total_affected: int
     * }
     */
    public function usageFor(Vendor $vendor, ?string $previousName = null): array
    {
        $linked = $this->linkedTransactionCount($vendor);
        $unlinkedMatching = $this->unlinkedMatchCount($vendor->name);
        $unlinkedPrevious = 0;

        if ($previousName !== null && strcasecmp(trim($previousName), trim($vendor->name)) !== 0) {
            $unlinkedPrevious = $this->unlinkedMatchCount($previousName);
        }

        return [
            'linked_transactions' => $linked,
            'unlinked_matching_transactions' => $unlinkedMatching,
            'unlinked_by_previous_name' => $unlinkedPrevious,
            'total_affected' => $linked + $unlinkedMatching,
        ];
    }

    public function linkedTransactionCount(Vendor $vendor): int
    {
        return $this->linkedTransactionsQuery($vendor)->count();
    }

    /**
     * @return Builder<Transaction>
     */
    public function linkedTransactionsQuery(Vendor $vendor): Builder
    {
        return Transaction::query()->where(function (Builder $query) use ($vendor) {
            $query->where('vendor_id', $vendor->id)
                ->orWhereHas('lines', fn (Builder $lines) => $lines->where('vendor_id', $vendor->id));
        });
    }

    /**
     * Copy the canonical vendor name onto every transaction and line linked by vendor_id.
     */
    public function syncLinkedTransactionNames(Vendor $vendor): int
    {
        $transactionsUpdated = Transaction::query()
            ->where('vendor_id', $vendor->id)
            ->update(['vendor_name' => $vendor->name]);

        $linesUpdated = TransactionLine::query()
            ->where('vendor_id', $vendor->id)
            ->update(['vendor_name' => $vendor->name]);

        return $transactionsUpdated + $linesUpdated;
    }

    /**
     * Link transactions and lines that only have vendor_name text when the name matches.
     */
    public function linkTransactionsMatchingName(Vendor $vendor, ?string $matchName = null): int
    {
        $label = trim((string) ($matchName ?? $vendor->name));
        if ($label === '') {
            return 0;
        }

        $transactionsLinked = $this->unlinkedTransactionsMatchingName($label)
            ->update([
                'vendor_id' => $vendor->id,
                'vendor_name' => $vendor->name,
            ]);

        $linesLinked = $this->unlinkedLinesMatchingName($label)
            ->update([
                'vendor_id' => $vendor->id,
                'vendor_name' => $vendor->name,
            ]);

        return $transactionsLinked + $linesLinked;
    }

    /**
     * Link one unlinked vendor_name group to a chosen vendor record.
     */
    public function resolveUnlinkedGroupToVendor(Vendor $vendor, string $unlinkedLabel): int
    {
        $label = trim($unlinkedLabel);
        if ($label === '') {
            return 0;
        }

        return $this->linkTransactionsMatchingName($vendor, $label);
    }

    /**
     * Auto-link unlinked transactions by vendor name. Links to an existing vendor when the
     * name matches (case-insensitive), or creates a vendor record first when none exists.
     *
     * @return array{linked: int, vendors_touched: int, vendors_created: int}
     */
    public function autoLinkAllExactMatches(): array
    {
        $linked = 0;
        $vendorsTouched = 0;
        $vendorsCreated = 0;

        foreach ($this->unlinkedVendorNameGroups() as $group) {
            $label = trim((string) $group->label);
            if ($label === '') {
                continue;
            }

            $vendor = $this->findVendorByNameCaseInsensitive($label);

            if ($vendor === null) {
                $vendor = Vendor::create(['name' => $label]);
                $vendorsCreated++;
            }

            $count = $this->linkTransactionsMatchingName($vendor, $label);
            if ($count > 0) {
                $linked += $count;
                $vendorsTouched++;
            }
        }

        return [
            'linked' => $linked,
            'vendors_touched' => $vendorsTouched,
            'vendors_created' => $vendorsCreated,
        ];
    }

    /**
     * Re-sync vendor_name on all transactions and lines that have a vendor_id.
     *
     * @return array{transactions_updated: int, vendors_processed: int}
     */
    public function syncAllLinkedTransactionNames(): array
    {
        $transactionsUpdated = 0;
        $vendorsProcessed = 0;

        $vendors = Vendor::query()
            ->where(function (Builder $query) {
                $query->has('transactions')->orHas('transactionLines');
            })
            ->orderBy('name')
            ->get();

        foreach ($vendors as $vendor) {
            $count = $this->syncLinkedTransactionNames($vendor);
            if ($count > 0) {
                $transactionsUpdated += $count;
                $vendorsProcessed++;
            }
        }

        return [
            'transactions_updated' => $transactionsUpdated,
            'vendors_processed' => $vendorsProcessed,
        ];
    }

    /**
     * Distinct vendor_name values on transactions or lines with no vendor_id.
     *
     * @return Collection<int, object{label: string, transaction_count: int}>
     */
    public function unlinkedVendorNameGroups(): Collection
    {
        $idsByLabel = [];

        $headerRows = Transaction::query()
            ->whereNull('vendor_id')
            ->whereNotNull('vendor_name')
            ->whereRaw("TRIM(vendor_name) <> ''")
            ->get(['id', 'vendor_name']);

        foreach ($headerRows as $row) {
            $label = trim((string) $row->vendor_name);
            $key = mb_strtolower($label);
            $idsByLabel[$key]['label'] ??= $label;
            $idsByLabel[$key]['ids'][$row->id] = true;
        }

        $lineRows = TransactionLine::query()
            ->whereNull('vendor_id')
            ->whereNotNull('vendor_name')
            ->whereRaw("TRIM(vendor_name) <> ''")
            ->get(['transaction_id', 'vendor_name']);

        foreach ($lineRows as $row) {
            $label = trim((string) $row->vendor_name);
            $key = mb_strtolower($label);
            $idsByLabel[$key]['label'] ??= $label;
            $idsByLabel[$key]['ids'][$row->transaction_id] = true;
        }

        return collect($idsByLabel)
            ->map(fn (array $group) => (object) [
                'label' => $group['label'],
                'transaction_count' => count($group['ids']),
            ])
            ->sortBy(fn ($group) => mb_strtolower($group->label), SORT_NATURAL)
            ->values();
    }

    /**
     * Move linked transactions and lines from $source onto $target, fill blank target fields, then delete $source.
     */
    public function mergeInto(Vendor $source, Vendor $target): int
    {
        return (int) DB::transaction(function () use ($source, $target) {
            $moved = Transaction::query()
                ->where('vendor_id', $source->id)
                ->update([
                    'vendor_id' => $target->id,
                    'vendor_name' => $target->name,
                ]);

            TransactionLine::query()
                ->where('vendor_id', $source->id)
                ->update([
                    'vendor_id' => $target->id,
                    'vendor_name' => $target->name,
                ]);

            foreach (['contact_name', 'email', 'phone', 'abn', 'notes'] as $field) {
                if (! filled($target->{$field}) && filled($source->{$field})) {
                    $target->{$field} = $source->{$field};
                }
            }

            $target->save();
            $source->delete();

            $this->syncLinkedTransactionNames($target);

            return $moved;
        });
    }

    private function unlinkedMatchCount(string $name): int
    {
        $ids = $this->unlinkedTransactionsMatchingName($name)->pluck('id');
        $lineIds = $this->unlinkedLinesMatchingName($name)->pluck('transaction_id');

        return $ids->merge($lineIds)->unique()->count();
    }

    private function findVendorByNameCaseInsensitive(string $name): ?Vendor
    {
        return Vendor::query()
            ->whereRaw('LOWER(TRIM(name)) = LOWER(TRIM(?))', [trim($name)])
            ->first();
    }

    /**
     * @return Builder<Transaction>
     */
    private function unlinkedTransactionsMatchingName(string $name): Builder
    {
        return Transaction::query()
            ->whereNull('vendor_id')
            ->whereNotNull('vendor_name')
            ->whereRaw('LOWER(TRIM(vendor_name)) = LOWER(TRIM(?))', [trim($name)]);
    }

    /**
     * @return Builder<TransactionLine>
     */
    private function unlinkedLinesMatchingName(string $name): Builder
    {
        return TransactionLine::query()
            ->whereNull('vendor_id')
            ->whereNotNull('vendor_name')
            ->whereRaw('LOWER(TRIM(vendor_name)) = LOWER(TRIM(?))', [trim($name)]);
    }
}
