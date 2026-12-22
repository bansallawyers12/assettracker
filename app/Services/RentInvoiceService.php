<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Lease;
use App\Models\Transaction;
use App\Support\InvoiceDocument;
use App\Support\TransactionGstResolver;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RentInvoiceService
{
    protected $invoicePostingService;

    public function __construct(InvoicePostingService $invoicePostingService)
    {
        $this->invoicePostingService = $invoicePostingService;
    }

    /**
     * Generate rent invoices for all active leases
     */
    public function generateRentInvoices($businessEntityId = null, $date = null)
    {
        $date = $date ? Carbon::parse($date) : Carbon::now();
        $invoicesGenerated = 0;

        try {
            DB::beginTransaction();

            // Get all active leases on leasable property types
            $query = Lease::with(['asset', 'tenant'])
                ->whereHas('asset', function ($q) use ($businessEntityId) {
                    $q->whereIn('asset_type', Asset::LEASABLE_ASSET_TYPES)
                        ->where('status', 'Active');
                    if ($businessEntityId) {
                        $q->where('business_entity_id', $businessEntityId);
                    }
                })
                ->where('start_date', '<=', $date)
                ->where(function ($q) use ($date) {
                    $q->whereNull('end_date')
                        ->orWhere('end_date', '>=', $date);
                });

            $leases = $query->get();

            foreach ($leases as $lease) {
                // Check if invoice already exists for this period
                $existingInvoice = $this->getExistingInvoice($lease, $date);

                if (! $existingInvoice) {
                    $invoice = $this->createRentInvoice($lease, $date);
                    if ($invoice) {
                        $invoicesGenerated++;
                    }
                }
            }

            DB::commit();

            return [
                'success' => true,
                'invoices_generated' => $invoicesGenerated,
                'message' => "Generated {$invoicesGenerated} rent invoices for {$date->format('F Y')}",
            ];

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Rent invoice generation failed: '.$e->getMessage());

            return [
                'success' => false,
                'invoices_generated' => 0,
                'message' => 'Failed to generate rent invoices: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Generate rent invoice for a specific lease
     */
    public function generateRentInvoiceForLease(Lease $lease, $date = null)
    {
        $date = $date ? Carbon::parse($date) : Carbon::now();

        try {
            DB::beginTransaction();

            // Check if invoice already exists
            $existingInvoice = $this->getExistingInvoice($lease, $date);
            if ($existingInvoice) {
                DB::rollBack();

                return [
                    'success' => false,
                    'message' => 'Invoice already exists for this period',
                ];
            }

            $invoice = $this->createRentInvoice($lease, $date);

            if ($invoice) {
                DB::commit();

                return [
                    'success' => true,
                    'invoice' => $invoice,
                    'message' => 'Rent invoice generated successfully',
                ];
            } else {
                DB::rollBack();

                return [
                    'success' => false,
                    'message' => 'Failed to create rent invoice',
                ];
            }

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Rent invoice generation failed for lease '.$lease->id.': '.$e->getMessage());

            return [
                'success' => false,
                'message' => 'Failed to generate rent invoice: '.$e->getMessage(),
            ];
        }
    }

    /**
     * One row per lease per calendar month in the range.
     * Commission is a separate unpaid management-fee bill, not a line on the rent invoice.
     *
     * @return list<array{
     *     lease: Lease,
     *     asset_name: string,
     *     tenant_name: string,
     *     invoice_date: Carbon,
     *     month_label: string,
     *     rent_amount: float,
     *     commission_amount: float,
     *     invoice_exists: bool,
     *     commission_exists: bool,
     *     will_create_invoice: bool,
     *     will_create_commission: bool
     * }>
     */
    public function buildRentInvoiceBatch(
        int $businessEntityId,
        Carbon $fromMonth,
        Carbon $toMonth,
        ?int $assetId = null,
        ?float $commissionPercent = null,
    ): array {
        $fromMonth = $fromMonth->copy()->startOfMonth();
        $toMonth = $toMonth->copy()->startOfMonth();
        $percent = $commissionPercent !== null && $commissionPercent > 0
            ? round($commissionPercent, 2)
            : null;

        $leases = $this->leasesForRentGeneration($businessEntityId, $assetId);
        $rows = [];
        $cursor = $fromMonth->copy();

        while ($cursor->lte($toMonth)) {
            foreach ($leases as $lease) {
                if (! $this->leaseCoversMonth($lease, $cursor)) {
                    continue;
                }

                $rentAmount = $this->calculateRentAmount($lease, $cursor);
                if ($rentAmount <= 0) {
                    continue;
                }

                $invoiceExists = $this->getExistingInvoice($lease, $cursor) !== null;
                $commissionAmount = $percent === null
                    ? 0.0
                    : round($rentAmount * $percent / 100, 2);
                $commissionExists = $commissionAmount > 0
                    && $this->existingManagementFee($lease, $cursor) !== null;

                $rows[] = [
                    'lease' => $lease,
                    'asset_name' => $lease->asset->name,
                    'tenant_name' => $lease->tenant?->name ?? 'Unknown Tenant',
                    'invoice_date' => $this->invoiceDateForMonth($lease, $cursor),
                    'month_label' => $cursor->format('F Y'),
                    'rent_amount' => $rentAmount,
                    'commission_amount' => $commissionAmount,
                    'invoice_exists' => $invoiceExists,
                    'commission_exists' => $commissionExists,
                    'will_create_invoice' => ! $invoiceExists,
                    'will_create_commission' => $commissionAmount > 0 && ! $commissionExists,
                ];
            }

            $cursor->addMonth();
        }

        return $rows;
    }

    /**
     * Create missing rent drafts and optional management-fee bills for a month range.
     *
     * @return array{success: bool, invoices_generated: int, fees_generated: int, message: string}
     */
    public function generateRentInvoiceBatch(
        int $businessEntityId,
        Carbon $fromMonth,
        Carbon $toMonth,
        ?int $assetId = null,
        ?float $commissionPercent = null,
        ?string $agentName = null,
    ): array {
        $rows = $this->buildRentInvoiceBatch($businessEntityId, $fromMonth, $toMonth, $assetId, $commissionPercent);
        $invoicesGenerated = 0;
        $feesGenerated = 0;
        $period = $fromMonth->copy()->startOfMonth()->format('F Y').' – '.$toMonth->copy()->startOfMonth()->format('F Y');

        try {
            DB::beginTransaction();

            foreach ($rows as $row) {
                if ($row['will_create_invoice']) {
                    $invoice = $this->createRentInvoice($row['lease'], $row['invoice_date']);
                    if ($invoice) {
                        $invoicesGenerated++;
                    }
                }

                if ($row['will_create_commission']) {
                    $fee = $this->createManagementFee($row['lease'], $row['invoice_date'], $row['commission_amount'], $agentName);
                    if ($fee) {
                        $feesGenerated++;
                    }
                }
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Rent invoice batch failed: '.$e->getMessage());

            return [
                'success' => false,
                'invoices_generated' => 0,
                'fees_generated' => 0,
                'message' => 'Failed to generate rent invoices: '.$e->getMessage(),
            ];
        }

        if ($invoicesGenerated === 0 && $feesGenerated === 0) {
            $message = "Nothing new to create for {$period}. Existing months were left as they are.";
        } elseif ($feesGenerated > 0) {
            $message = "Created {$invoicesGenerated} rent invoices and {$feesGenerated} management-fee bills for {$period}. Existing months were skipped.";
        } else {
            $message = "Created {$invoicesGenerated} rent invoices for {$period}. Existing months were skipped.";
        }

        return [
            'success' => true,
            'invoices_generated' => $invoicesGenerated,
            'fees_generated' => $feesGenerated,
            'message' => $message,
        ];
    }

    /**
     * Create a rent invoice for a lease.
     *
     * Manual generation keeps due date at issue plus 7 days. Workflow runs pass
     * the lease amount override, due date, and send date.
     */
    public function createRentInvoice(
        Lease $lease,
        Carbon $date,
        ?float $amount = null,
        ?Carbon $dueDate = null,
        ?Carbon $emailOn = null,
    ): ?Invoice {
        $asset = $lease->asset;
        $tenant = $lease->tenant;
        $businessEntity = $asset->businessEntity;

        // Generate invoice number
        $invoiceNumber = $this->generateInvoiceNumber($businessEntity, $date);

        // Calculate rent amount based on frequency
        $rentAmount = $amount !== null ? round($amount, 2) : $this->calculateRentAmount($lease, $date);

        if ($rentAmount <= 0) {
            return null;
        }

        // Create invoice
        $gstApplicable = (bool) ($lease->gst_applicable ?? $asset->defaultLeaseGstApplicable());
        $gstRate = $gstApplicable ? 0.10 : 0.0;
        $gstBasis = $gstApplicable ? 'inclusive' : 'none';
        $due = $dueDate ?? $date->copy()->addDays(Invoice::PAYMENT_TERMS_DAYS);
        $propertyLabel = trim((string) ($asset->address ?: $asset->name));
        $periodLabel = InvoiceDocument::rentalPeriodFor($date, $lease);
        $rentDescription = "Rent for {$propertyLabel} — {$periodLabel}";

        $invoice = Invoice::create([
            'business_entity_id' => $businessEntity->id,
            'lease_id' => $lease->id,
            'asset_id' => $asset->id,
            'invoice_number' => $invoiceNumber,
            'issue_date' => $date->format('Y-m-d'),
            'due_date' => $due->format('Y-m-d'),
            'email_on' => $emailOn?->format('Y-m-d'),
            'customer_name' => $tenant ? $tenant->name : 'Unknown Tenant',
            'reference' => $rentDescription,
            'currency' => 'AUD',
            'status' => 'draft',
            'is_posted' => false,
            'gst_basis' => $gstBasis,
            'notes' => $rentDescription,
        ]);

        InvoiceLine::create([
            'invoice_id' => $invoice->id,
            'description' => $rentDescription,
            'quantity' => 1,
            'unit_price' => $rentAmount,
            'line_total' => $rentAmount,
            'gst_rate' => $gstRate,
            'account_code' => $this->getRentalIncomeAccountCode(),
        ]);

        if ($gstApplicable) {
            $net = round($rentAmount / 1.10, 2);
            $gstAmount = round($rentAmount - $net, 2);
        } else {
            $net = round($rentAmount, 2);
            $gstAmount = 0.0;
        }

        $invoice->update([
            'gst_basis' => $gstBasis,
            'subtotal' => $net,
            'gst_amount' => $gstAmount,
            'total_amount' => $rentAmount,
        ]);

        return $invoice;
    }

    /**
     * Rent-bearing invoices issued in the given calendar month, including mixed invoices.
     *
     * @return Collection<int, Invoice>
     */
    public function currentMonthRentInvoices(int $businessEntityId, Carbon $month): Collection
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();

        $leases = Lease::query()
            ->whereHas('asset', fn ($query) => $query->where('business_entity_id', $businessEntityId))
            ->with(['asset', 'tenant'])
            ->get();

        $ids = [];
        foreach ($leases as $lease) {
            $existing = $this->getExistingInvoice($lease, $month);
            if ($existing) {
                $ids[] = $existing->id;
            }
        }

        $mixedIds = Invoice::query()
            ->where('business_entity_id', $businessEntityId)
            ->whereBetween('issue_date', [$start->toDateString(), $end->toDateString()])
            ->where(function ($query) {
                $query->where('reference', 'like', '%Rent%')
                    ->orWhereHas('lines', fn ($lines) => $lines->where('description', 'like', '%Rent%'));
            })
            ->pluck('id')
            ->all();

        $ids = array_values(array_unique(array_merge($ids, $mixedIds)));
        if ($ids === []) {
            return collect();
        }

        return Invoice::query()
            ->whereIn('id', $ids)
            ->with(['lines', 'asset'])
            ->orderBy('invoice_number')
            ->get();
    }

    /**
     * Check if invoice already exists for this lease and calendar month of $date.
     */
    public function getExistingInvoice(Lease $lease, Carbon $date)
    {
        $startOfMonth = $date->copy()->startOfMonth();
        $endOfMonth = $date->copy()->endOfMonth();

        $byLease = Invoice::query()
            ->where('lease_id', $lease->id)
            ->whereBetween('issue_date', [$startOfMonth->toDateString(), $endOfMonth->toDateString()])
            ->first();

        if ($byLease) {
            return $byLease;
        }

        // Legacy rows created before lease_id was stored
        return Invoice::where('business_entity_id', $lease->asset->business_entity_id)
            ->whereNull('lease_id')
            ->where('customer_name', $lease->tenant ? $lease->tenant->name : 'Unknown Tenant')
            ->where('reference', 'like', "%{$lease->asset->name}%")
            ->where('reference', 'like', '%Rent%')
            ->whereBetween('issue_date', [$startOfMonth, $endOfMonth])
            ->first();
    }

    /**
     * Generate unique invoice number
     */
    protected function generateInvoiceNumber(BusinessEntity $businessEntity, Carbon $date)
    {
        $prefix = 'RENT';
        $year = $date->format('Y');
        $month = $date->format('m');

        // Get the last invoice number for this business entity with lock
        $lastInvoice = Invoice::where('business_entity_id', $businessEntity->id)
            ->where('invoice_number', 'like', "{$prefix}{$year}{$month}%")
            ->orderBy('invoice_number', 'desc')
            ->lockForUpdate()
            ->first();

        if ($lastInvoice) {
            $lastNumber = (int) substr($lastInvoice->invoice_number, -3);
            $newNumber = $lastNumber + 1;
        } else {
            $newNumber = 1;
        }

        return $prefix.$year.$month.str_pad($newNumber, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Calculate rent amount for one invoice period (calendar month) from lease frequency.
     *
     * Lease stores rental_amount + payment_frequency (Weekly|Fortnightly|Monthly|Quarterly|Yearly).
     * Result is the GST-inclusive amount to invoice for the calendar month of $date.
     */
    public function calculateRentAmount(Lease $lease, Carbon $date): float
    {
        $rent = (float) $lease->rental_amount;
        if ($rent <= 0) {
            return 0.0;
        }

        $frequency = strtolower(trim((string) $lease->payment_frequency));

        return match ($frequency) {
            'weekly' => round(($rent * 52) / 12, 2),
            'fortnightly' => round(($rent * 26) / 12, 2),
            'quarterly' => round($rent / 3, 2),
            'yearly', 'annually', 'annual' => round($rent / 12, 2),
            default => round($rent, 2), // Monthly (and unknown) — treat as monthly amount
        };
    }

    /**
     * Get rental income account code
     */
    protected function getRentalIncomeAccountCode()
    {
        return '4100'; // Default Rental Income account
    }

    /**
     * Get upcoming rent invoices for a business entity
     */
    public function getUpcomingRentInvoices($businessEntityId, $months = 3)
    {
        $startDate = Carbon::now()->startOfMonth();
        $endDate = Carbon::now()->addMonths($months)->endOfMonth();

        $leases = Lease::with(['asset', 'tenant'])
            ->whereHas('asset', function ($q) use ($businessEntityId) {
                $q->whereIn('asset_type', Asset::LEASABLE_ASSET_TYPES)
                    ->where('status', 'Active')
                    ->where('business_entity_id', $businessEntityId);
            })
            ->where('start_date', '<=', $endDate)
            ->where(function ($q) use ($startDate) {
                $q->whereNull('end_date')
                    ->orWhere('end_date', '>=', $startDate);
            })
            ->get();

        $upcomingInvoices = [];

        foreach ($leases as $lease) {
            for ($i = 0; $i < $months; $i++) {
                $invoiceDate = $startDate->copy()->addMonths($i);

                if ($invoiceDate->lt($lease->start_date->copy()->startOfMonth())) {
                    continue;
                }

                if ($lease->end_date !== null && $invoiceDate->gt($lease->end_date->copy()->endOfMonth())) {
                    continue;
                }

                // Check if invoice already exists
                $existingInvoice = $this->getExistingInvoice($lease, $invoiceDate);

                if (! $existingInvoice) {
                    $rentAmount = $this->calculateRentAmount($lease, $invoiceDate);

                    $upcomingInvoices[] = [
                        'lease' => $lease,
                        'asset' => $lease->asset,
                        'tenant' => $lease->tenant,
                        'invoice_date' => $invoiceDate,
                        'rent_amount' => $rentAmount,
                        'status' => 'pending',
                    ];
                }
            }
        }

        return $upcomingInvoices;
    }

    /**
     * Active leases on leasable assets for this entity, optionally one property.
     *
     * @return Collection<int, Lease>
     */
    protected function leasesForRentGeneration(int $businessEntityId, ?int $assetId = null)
    {
        return Lease::with(['asset.businessEntity', 'tenant'])
            ->whereHas('asset', function ($q) use ($businessEntityId, $assetId) {
                $q->whereIn('asset_type', Asset::LEASABLE_ASSET_TYPES)
                    ->where('status', 'Active')
                    ->where('business_entity_id', $businessEntityId);
                if ($assetId) {
                    $q->where('id', $assetId);
                }
            })
            ->orderBy('id')
            ->get();
    }

    protected function leaseCoversMonth(Lease $lease, Carbon $month): bool
    {
        $monthStart = $month->copy()->startOfMonth();

        if ($lease->start_date->copy()->startOfMonth()->gt($monthStart)) {
            return false;
        }

        if ($lease->end_date !== null && $lease->end_date->copy()->endOfMonth()->lt($monthStart)) {
            return false;
        }

        return true;
    }

    /**
     * First of the month, or the lease start date when the lease begins later in that month.
     */
    protected function invoiceDateForMonth(Lease $lease, Carbon $month): Carbon
    {
        $issueDate = $month->copy()->startOfMonth();
        $start = $lease->start_date->copy()->startOfDay();

        if ($start->gt($issueDate) && $start->isSameMonth($issueDate)) {
            return $start;
        }

        return $issueDate;
    }

    public function managementFeeDescription(Lease $lease, Carbon $date): string
    {
        $tenant = $lease->tenant?->name ?? 'Unknown Tenant';

        return "Management fee for {$lease->asset->name} - {$tenant} (lease {$lease->id}) - {$date->format('F Y')}";
    }

    public function existingManagementFee(Lease $lease, Carbon $date): ?Transaction
    {
        $startOfMonth = $date->copy()->startOfMonth()->toDateString();
        $endOfMonth = $date->copy()->endOfMonth()->toDateString();
        $marker = '(lease '.$lease->id.') - '.$date->format('F Y');

        return Transaction::query()
            ->where('business_entity_id', $lease->asset->business_entity_id)
            ->where('asset_id', $lease->asset_id)
            ->where('transaction_type', 'management_fees')
            ->whereBetween('date', [$startOfMonth, $endOfMonth])
            ->where('description', 'like', '%'.addcslashes($marker, '%_\\'))
            ->first();
    }

    /**
     * Unpaid management-fee bill. GST on the fee is 10% inclusive and does not change the rent invoice.
     */
    public function createManagementFee(Lease $lease, Carbon $date, float $amount, ?string $agentName): ?Transaction
    {
        if ($amount <= 0) {
            return null;
        }

        if ($this->existingManagementFee($lease, $date)) {
            return null;
        }

        $gst = TransactionGstResolver::resolve($amount, 'inclusive', null, 'expense');

        return Transaction::create([
            'business_entity_id' => $lease->asset->business_entity_id,
            'asset_id' => $lease->asset_id,
            'date' => $date->copy()->startOfDay()->toDateString(),
            'due_date' => $date->copy()->startOfDay()->addDays(30)->toDateString(),
            'amount' => $amount,
            'description' => $this->managementFeeDescription($lease, $date),
            'vendor_name' => $agentName,
            'transaction_type' => 'management_fees',
            'gst_amount' => $gst['gst_amount'],
            'gst_status' => $gst['gst_status'],
            'gst_basis' => $gst['gst_basis'],
            'payment_status' => 'unpaid',
            'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        ]);
    }
}
