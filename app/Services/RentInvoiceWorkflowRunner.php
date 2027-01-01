<?php

namespace App\Services;

use App\Exceptions\LedgerLockedException;
use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\RentInvoiceWorkflow;
use App\Support\RentInvoiceWorkflowDates;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RentInvoiceWorkflowRunner
{
    public function __construct(
        private RentInvoiceService $rentInvoices,
        private InvoicePostingService $posting,
        private UpcomingRentInvoiceMailer $mailer,
    ) {}

    /**
     * @return array{created: int, posted: int, sent: int, skipped: int}
     */
    public function run(?Carbon $today = null): array
    {
        $today = RentInvoiceWorkflowDates::day($today ?? Carbon::now('Australia/Melbourne'));
        $created = 0;
        $posted = 0;
        $sent = 0;
        $skipped = 0;
        $todayString = $today->toDateString();

        $workflows = RentInvoiceWorkflow::query()
            ->where(function ($query) use ($todayString) {
                $query->where('is_active', true)
                    ->orWhereHas('lease.invoices', function ($invoices) use ($todayString) {
                        $invoices->whereNotNull('email_on')
                            ->whereNull('last_invoice_emailed_at')
                            ->whereDate('email_on', '<=', $todayString)
                            ->whereDate('due_date', '>=', $todayString)
                            ->whereIn('status', ['approved', 'partial']);
                    });
            })
            ->with(['lease.asset.businessEntity', 'lease.tenant'])
            ->orderBy('id')
            ->get();

        foreach ($workflows as $workflow) {
            $result = $this->runWorkflow($workflow, $today);
            $created += $result['created'];
            $posted += $result['posted'];
            $sent += $result['sent'];
            $skipped += $result['skipped'];
        }

        return compact('created', 'posted', 'sent', 'skipped');
    }

    /**
     * @return array{created: int, posted: int, sent: int, skipped: int}
     */
    public function runWorkflow(RentInvoiceWorkflow $workflow, Carbon $today): array
    {
        $created = 0;
        $posted = 0;
        $sent = 0;
        $skipped = 0;
        $error = null;

        try {
            $lease = $workflow->lease;
            if ($lease === null) {
                $skipped++;
                $error = 'Lease is missing.';
            } elseif (! $lease->isMonthly()) {
                $skipped++;
                $error = 'This job runs for monthly leases only.';
            } elseif (! $this->entityCanBill($lease->asset?->businessEntity)) {
                $skipped++;
                $error = 'This entity cannot run rent invoice workflows.';
            } else {
                if ($workflow->is_active) {
                    $cycles = RentInvoiceWorkflowDates::openCycles(
                        $lease,
                        (int) $workflow->issue_day,
                        (int) $workflow->due_day,
                        (int) $workflow->send_day,
                        $today,
                    );

                    if ($cycles === []) {
                        $skipped++;
                    }

                    foreach ($cycles as $cycle) {
                        $cycleResult = $this->runCycle($workflow, $lease, $cycle, $today);
                        $created += $cycleResult['created'];
                        $posted += $cycleResult['posted'];
                        $sent += $cycleResult['sent'];
                        $skipped += $cycleResult['skipped'];
                        if ($cycleResult['error'] !== null) {
                            $error = $cycleResult['error'];
                        }
                    }
                }

                $emailResult = $this->emailDueWorkflowInvoices($lease, $today);
                $sent += $emailResult['sent'];
                $skipped += $emailResult['skipped'];
                if ($emailResult['error'] !== null) {
                    $error = $emailResult['error'];
                }
            }
        } catch (\Throwable $e) {
            Log::error('Rent invoice workflow failed for workflow '.$workflow->id.': '.$e->getMessage());
            $error = $e->getMessage();
            $skipped++;
        }

        $workflow->update([
            'last_run_at' => now(),
            'last_error' => $error,
        ]);

        return compact('created', 'posted', 'sent', 'skipped');
    }

    /**
     * @param  array{month: Carbon, issue_date: Carbon, due_date: Carbon, send_date: Carbon, email_on: Carbon}  $cycle
     * @return array{created: int, posted: int, sent: int, skipped: int, error: ?string}
     */
    private function runCycle(RentInvoiceWorkflow $workflow, Lease $lease, array $cycle, Carbon $today): array
    {
        $created = 0;
        $posted = 0;
        $skipped = 0;
        $error = null;

        $lease->loadMissing(['asset.businessEntity', 'tenant']);

        if (! $this->leaseCanBill($lease, $cycle['month'])) {
            return [
                'created' => 0,
                'posted' => 0,
                'sent' => 0,
                'skipped' => 1,
                'error' => 'Lease is not billable this month.',
            ];
        }

        $invoice = DB::transaction(function () use ($workflow, $lease, $cycle, &$created) {
            Lease::query()->whereKey($lease->id)->lockForUpdate()->first();

            $existing = $this->rentInvoices->getExistingInvoice($lease, $cycle['month']);
            if ($existing !== null) {
                $this->createMissingCommission($workflow, $lease, $existing);

                return $existing;
            }

            $amount = $workflow->amount !== null && (float) $workflow->amount > 0
                ? round((float) $workflow->amount, 2)
                : $this->rentInvoices->calculateRentAmount($lease, $cycle['month']);

            $createdInvoice = $this->rentInvoices->createRentInvoice(
                $lease,
                $cycle['issue_date'],
                $amount,
                $cycle['due_date'],
                $cycle['email_on'],
            );

            if ($createdInvoice === null) {
                return null;
            }

            $created = 1;
            $this->createMissingCommission($workflow, $lease, $createdInvoice);

            return $createdInvoice;
        });

        if ($invoice === null) {
            return [
                'created' => 0,
                'posted' => 0,
                'sent' => 0,
                'skipped' => 1,
                'error' => 'Rent amount is zero.',
            ];
        }

        $invoice->refresh();

        if ($invoice->is_posted) {
            // Posted invoices are never rewritten.
        } elseif ($workflow->auto_post && $invoice->status === 'draft') {
            $invoice->load('lines');
            try {
                $this->posting->post($invoice);
                $invoice->refresh();
                $posted++;
            } catch (LedgerLockedException $e) {
                $skipped++;
                $error = $e->getMessage();
            }
        }

        if ($invoice->email_on === null) {
            return [
                'created' => $created,
                'posted' => $posted,
                'sent' => 0,
                'skipped' => $skipped,
                'error' => $error,
            ];
        }

        if ($invoice->status === 'draft' || ! $invoice->is_posted) {
            $emailOn = RentInvoiceWorkflowDates::day($invoice->email_on);
            if ($today->gte($emailOn)) {
                $skipped++;
                $error ??= 'Invoice is still a draft.';
            }
        }

        return [
            'created' => $created,
            'posted' => $posted,
            'sent' => 0,
            'skipped' => $skipped,
            'error' => $error,
        ];
    }

    /**
     * @return array{sent: int, skipped: int, error: ?string}
     */
    private function emailDueWorkflowInvoices(Lease $lease, Carbon $today): array
    {
        $sent = 0;
        $skipped = 0;
        $error = null;

        $invoices = Invoice::query()
            ->where('lease_id', $lease->id)
            ->whereNotNull('email_on')
            ->whereNull('last_invoice_emailed_at')
            ->whereIn('status', ['approved', 'partial'])
            ->where('is_posted', true)
            ->orderBy('id')
            ->get();

        foreach ($invoices as $invoice) {
            if ($invoice->due_date === null) {
                continue;
            }

            $emailOn = RentInvoiceWorkflowDates::day($invoice->email_on);
            $dueDate = RentInvoiceWorkflowDates::day($invoice->due_date);

            if ($today->lt($emailOn) || $today->gt($dueDate)) {
                continue;
            }

            if ($invoice->amountDue() <= 0) {
                $skipped++;

                continue;
            }

            $email = trim((string) ($lease->tenant?->email ?? ''));
            if ($email === '') {
                $skipped++;
                $error = 'Tenant email is missing.';

                continue;
            }

            if ($this->mailer->sendInvoice($invoice->fresh(['lease.tenant', 'businessEntity', 'lines.chartOfAccount', 'asset']))) {
                $sent++;
            } else {
                $skipped++;
                $error = 'Invoice email was not sent.';
            }
        }

        return compact('sent', 'skipped', 'error');
    }

    private function createMissingCommission(RentInvoiceWorkflow $workflow, Lease $lease, Invoice $invoice): void
    {
        $percent = $workflow->commission_percent !== null ? (float) $workflow->commission_percent : 0.0;
        if ($percent <= 0) {
            return;
        }

        $amount = round((float) $invoice->total_amount * $percent / 100, 2);
        $this->rentInvoices->createManagementFee(
            $lease,
            Carbon::parse($invoice->issue_date),
            $amount,
            $workflow->agent_name,
        );
    }

    private function entityCanBill(?BusinessEntity $entity): bool
    {
        if ($entity === null) {
            return false;
        }

        return ! $entity->isClosed()
            && ! $entity->isInactive()
            && ! $entity->isTenancyContactOnly();
    }

    private function leaseCanBill(Lease $lease, Carbon $month): bool
    {
        $asset = $lease->asset;
        if ($asset === null) {
            return false;
        }

        if (! in_array($asset->asset_type, Asset::LEASABLE_ASSET_TYPES, true) || $asset->status !== 'Active') {
            return false;
        }

        $monthStart = RentInvoiceWorkflowDates::day($month)->startOfMonth();
        if (RentInvoiceWorkflowDates::day($lease->start_date)->startOfMonth()->gt($monthStart)) {
            return false;
        }

        if ($lease->end_date !== null && RentInvoiceWorkflowDates::day($lease->end_date)->endOfMonth()->lt($monthStart)) {
            return false;
        }

        return true;
    }

    public function skipReason(Lease $lease, ?RentInvoiceWorkflow $workflow, ?Invoice $invoice = null): ?string
    {
        if (! $lease->isMonthly()) {
            return 'Manual billing: this job runs for monthly leases only.';
        }

        $email = trim((string) ($lease->tenant?->email ?? ''));
        if ($email === '') {
            return 'Tenant email is missing.';
        }

        if ($invoice !== null && $invoice->status === 'draft') {
            return 'Invoice is still a draft.';
        }

        if ($workflow === null || ! $workflow->is_active) {
            if ($this->invoiceAwaitsWorkflowEmail($invoice)) {
                return null;
            }

            return 'Workflow is paused.';
        }

        return null;
    }

    private function invoiceAwaitsWorkflowEmail(?Invoice $invoice): bool
    {
        return $invoice !== null
            && $invoice->email_on !== null
            && $invoice->last_invoice_emailed_at === null
            && $invoice->is_posted
            && in_array($invoice->status, ['approved', 'partial'], true);
    }
}
