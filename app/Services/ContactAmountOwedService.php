<?php

namespace App\Services;

use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\Transaction;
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

        return Transaction::query()
            ->awaitingExpensePayment()
            ->whereIn('business_entity_id', $entityIds)
            ->whereIn('vendor_id', $vendorIds)
            ->selectRaw('vendor_id, SUM(amount) as owed')
            ->groupBy('vendor_id')
            ->pluck('owed', 'vendor_id')
            ->map(fn ($amount): float => round((float) $amount, 2))
            ->all();
    }

    /**
     * @param  list<int>  $entityIds
     * @return Collection<int, Transaction>
     */
    public function unpaidBillsForVendor(Vendor $vendor, array $entityIds): Collection
    {
        return $this->vendorBillsQuery($vendor, $entityIds)
            ->awaitingExpensePayment()
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  list<int>  $entityIds
     * @return Collection<int, Transaction>
     */
    public function paidBillsForVendor(Vendor $vendor, array $entityIds): Collection
    {
        return $this->vendorBillsQuery($vendor, $entityIds)
            ->expenseBill()
            ->where('payment_status', Transaction::PAYMENT_STATUS_PAID)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @param  list<int>  $entityIds
     * @return Builder<Transaction>
     */
    private function vendorBillsQuery(Vendor $vendor, array $entityIds): Builder
    {
        $entityIds = array_values(array_unique(array_filter(array_map('intval', $entityIds))));

        return Transaction::query()
            ->with(['businessEntity', 'asset'])
            ->where('vendor_id', $vendor->id)
            ->when(
                $entityIds === [],
                fn (Builder $query) => $query->whereRaw('1 = 0'),
                fn (Builder $query) => $query->whereIn('business_entity_id', $entityIds),
            );
    }
}
