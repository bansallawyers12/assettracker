<?php

namespace App\Services;

use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Models\TransactionLine;
use App\Models\Vendor;
use App\Support\WorkingEntityScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ContactAmountOwedService
{
    public function __construct(
        private readonly WorkingEntityScope $workingEntity,
    ) {}

    /**
     * Operational entity IDs for the header choice, or every operational entity.
     *
     * @return list<int>
     */
    public function entityIds(?int $selectedEntityId = null): array
    {
        $selectedEntityId ??= $this->workingEntity->selectedId();

        return BusinessEntity::query()
            ->operationalEntities()
            ->when($selectedEntityId, fn (Builder $query) => $query->whereKey($selectedEntityId))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Remaining posted unpaid invoices, keyed by tenant ID.
     *
     * @param  list<int>  $entityIds
     * @param  list<int>  $tenantIds
     * @return array<int, float>
     */
    public function tenantRemainingByTenantId(array $entityIds, array $tenantIds): array
    {
        $tenantIds = array_values(array_unique(array_filter(array_map('intval', $tenantIds))));
        $entityIds = array_values(array_unique(array_filter(array_map('intval', $entityIds))));

        if ($tenantIds === [] || $entityIds === []) {
            return [];
        }

        $totals = [];

        Invoice::query()
            ->unpaidPosted()
            ->whereIn('business_entity_id', $entityIds)
            ->whereHas('lease', fn (Builder $query) => $query->whereIn('tenant_id', $tenantIds))
            ->with(['lease:id,tenant_id', 'paymentAllocations'])
            ->get()
            ->each(function (Invoice $invoice) use (&$totals): void {
                $tenantId = (int) ($invoice->lease?->tenant_id ?? 0);
                if ($tenantId < 1) {
                    return;
                }

                $remaining = $invoice->amountDue();
                if ($remaining <= 0.005) {
                    return;
                }

                $totals[$tenantId] = round(($totals[$tenantId] ?? 0) + $remaining, 2);
            });

        return $totals;
    }

    /**
     * Unpaid approved expense bills, keyed by vendor ID.
     *
     * @param  list<int>  $entityIds
     * @param  list<int>  $vendorIds
     * @return array<int, float>
     */
    public function vendorUnpaidByVendorId(array $entityIds, array $vendorIds): array
    {
        $vendorIds = array_values(array_unique(array_filter(array_map('intval', $vendorIds))));
        $entityIds = array_values(array_unique(array_filter(array_map('intval', $entityIds))));

        if ($vendorIds === [] || $entityIds === []) {
            return [];
        }

        $totals = [];

        Transaction::query()
            ->awaitingExpensePayment()
            ->whereIn('business_entity_id', $entityIds)
            ->where(function (Builder $query) use ($vendorIds): void {
                $query->whereIn('vendor_id', $vendorIds)
                    ->orWhereHas('lines', fn (Builder $lines) => $lines->whereIn('vendor_id', $vendorIds));
            })
            ->with(['vendor', 'lines.vendor'])
            ->get()
            ->each(function (Transaction $bill) use ($vendorIds, &$totals): void {
                foreach ($this->expensePortions($bill) as $portion) {
                    $vendorId = $portion['vendor_id'];
                    if ($vendorId === null || ! in_array($vendorId, $vendorIds, true)) {
                        continue;
                    }

                    $totals[$vendorId] = round(($totals[$vendorId] ?? 0) + $portion['amount'], 2);
                }
            });

        return $totals;
    }

    /**
     * Split a bill into the amount owed to each vendor.
     * A split bill stores the vendor on its lines, so each expense line counts on its own.
     *
     * @return list<array{vendor_id: ?int, vendor_name: string, amount: float}>
     */
    public function expensePortions(Transaction $bill): array
    {
        $bill->loadMissing(['vendor', 'lines.vendor']);

        if ($bill->lines->isEmpty()) {
            $amount = round((float) $bill->amount, 2);

            return $amount <= 0.005 ? [] : [[
                'vendor_id' => $bill->vendor_id ? (int) $bill->vendor_id : null,
                'vendor_name' => $this->portionVendorName($bill->vendor_id, $bill->vendor?->name ?? $bill->vendor_name),
                'amount' => $amount,
            ]];
        }

        $merged = [];

        foreach ($bill->lines as $line) {
            if ($line->direction !== 'expense') {
                continue;
            }

            $amount = round((float) $line->cashParts()['cash'], 2);
            if ($amount <= 0.005) {
                continue;
            }

            [$vendorId, $vendorName] = $this->lineVendor($bill, $line);
            $key = $vendorId !== null ? 'id:'.$vendorId : 'name:'.mb_strtolower($vendorName);

            if (! isset($merged[$key])) {
                $merged[$key] = [
                    'vendor_id' => $vendorId,
                    'vendor_name' => $vendorName,
                    'amount' => 0.0,
                ];
            }

            $merged[$key]['amount'] = round($merged[$key]['amount'] + $amount, 2);
        }

        return array_values($merged);
    }

    /**
     * @param  list<int>  $entityIds
     * @return Collection<int, Transaction>
     */
    public function unpaidBillsForVendor(Vendor $vendor, array $entityIds): Collection
    {
        return $this->billsForVendor(
            $this->vendorBillsQuery($vendor, $entityIds)
                ->awaitingExpensePayment()
                ->orderBy('due_date')
                ->orderBy('id')
                ->get(),
            $vendor,
        );
    }

    /**
     * @param  list<int>  $entityIds
     * @return Collection<int, Transaction>
     */
    public function paidBillsForVendor(Vendor $vendor, array $entityIds): Collection
    {
        return $this->billsForVendor(
            $this->vendorBillsQuery($vendor, $entityIds)
                ->expenseBill()
                ->where('payment_status', Transaction::PAYMENT_STATUS_PAID)
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->get(),
            $vendor,
        );
    }

    /**
     * @param  list<int>  $entityIds
     * @return Builder<Transaction>
     */
    private function vendorBillsQuery(Vendor $vendor, array $entityIds): Builder
    {
        $entityIds = array_values(array_unique(array_filter(array_map('intval', $entityIds))));

        return Transaction::query()
            ->with(['businessEntity', 'asset', 'vendor', 'lines.vendor'])
            ->where(function (Builder $query) use ($vendor): void {
                $query->where('vendor_id', $vendor->id)
                    ->orWhereHas('lines', fn (Builder $lines) => $lines->where('vendor_id', $vendor->id));
            })
            ->when(
                $entityIds === [],
                fn (Builder $query) => $query->whereRaw('1 = 0'),
                fn (Builder $query) => $query->whereIn('business_entity_id', $entityIds),
            );
    }

    /**
     * @param  Collection<int, Transaction>  $bills
     * @return Collection<int, Transaction>
     */
    private function billsForVendor(Collection $bills, Vendor $vendor): Collection
    {
        return $bills
            ->map(function (Transaction $bill) use ($vendor): ?Transaction {
                $amount = 0.0;

                foreach ($this->expensePortions($bill) as $portion) {
                    if ($portion['vendor_id'] === (int) $vendor->id) {
                        $amount = round($amount + $portion['amount'], 2);
                    }
                }

                if ($amount <= 0.005) {
                    return null;
                }

                $bill->setAttribute('vendor_bill_amount', $amount);

                return $bill;
            })
            ->filter()
            ->values();
    }

    /**
     * @return array{0: ?int, 1: string}
     */
    private function lineVendor(Transaction $bill, TransactionLine $line): array
    {
        if ($line->vendor_id) {
            return [
                (int) $line->vendor_id,
                $this->portionVendorName($line->vendor_id, $line->vendor?->name ?? $line->vendor_name),
            ];
        }

        if (filled($line->vendor_name)) {
            return [null, $this->portionVendorName(null, $line->vendor_name)];
        }

        return [
            $bill->vendor_id ? (int) $bill->vendor_id : null,
            $this->portionVendorName($bill->vendor_id, $bill->vendor?->name ?? $bill->vendor_name),
        ];
    }

    private function portionVendorName(mixed $vendorId, mixed $name): string
    {
        $name = trim((string) $name);

        if ($name !== '') {
            return $name;
        }

        return $vendorId ? 'Unnamed vendor' : 'No vendor';
    }
}
