<?php

namespace App\Services;

use App\Models\Asset;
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

        $workflows = RentInvoiceWorkflow::query()
            ->where('is_active', true)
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
            } else {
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
        $sent = 0;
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

        $invoice = $this->rentInvoices->getExistingInvoice($lease, $cycle['month']);

        if ($invoice === null) {
            $amount = $workflow->amount !== null && (float) $workflow->amount > 0
                ? round((float) $workflow->amount, 2)
                : $this->rentInvoices->calculateRentAmount($lease, $cycle['month']);

            $invoice = DB::transaction(function () use ($lease, $cycle, $amount, $workflow) {
                $createdInvoice = $this->rentInvoices->createRentInvoice(
                    $lease,
                    $cycle['issue_date'],
                    $amount,
                    $cycle['due_date'],
                    $cycle['email_on'],
                );

                $percent = $workflow->commission_percent !== null ? (float) $workflow->commission_percent : 0.0;
                if ($createdInvoice && $percent > 0) {
                    $this->rentInvoices->createManagementFee(
                        $lease,
                        $cycle['issue_date'],
                        round($amount * $percent / 100, 2),
                        $workflow->agent_name,
                    );
                }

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

            $created++;
        }

        $invoice->refresh();

        if ($invoice->is_posted) {
            // Posted invoices are never rewritten.
        } elseif ($workflow->auto_post && $invoice->status === 'draft') {
            $invoice->load('lines');
            $this->posting->post($invoice);
            $invoice->refresh();
            $posted++;
        }

        if ($today->lt($cycle['email_on'])) {
            return compact('created', 'posted', 'sent', 'skipped') + ['error' => $error];
        }

        if ($invoice->status === 'draft' || ! $invoice->is_posted) {
            $skipped++;
            $error = 'Invoice is still a draft.';

            return compact('created', 'posted', 'sent', 'skipped') + ['error' => $error];
        }

        if ($invoice->last_invoice_emailed_at !== null) {
            return compact('created', 'posted', 'sent', 'skipped') + ['error' => $error];
        }

        if ($invoice->amountDue() <= 0) {
            $skipped++;

            return compact('created', 'posted', 'sent', 'skipped') + ['error' => $error];
        }

        $email = trim((string) ($lease->tenant?->email ?? ''));
        if ($email === '') {
            $skipped++;
            $error = 'Tenant email is missing.';

            return compact('created', 'posted', 'sent', 'skipped') + ['error' => $error];
        }

        if ($this->mailer->sendInvoice($invoice->fresh(['lease.tenant', 'businessEntity', 'lines.chartOfAccount', 'asset']))) {
            $sent++;
        } else {
            $skipped++;
            $error = 'Invoice email was not sent.';
        }

        return compact('created', 'posted', 'sent', 'skipped') + ['error' => $error];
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

        if ($workflow === null || ! $workflow->is_active) {
            return 'Workflow is paused.';
        }

        if ($workflow->last_error) {
            return $workflow->last_error;
        }

        $email = trim((string) ($lease->tenant?->email ?? ''));
        if ($email === '') {
            return 'Tenant email is missing.';
        }

        if ($invoice !== null && $invoice->status === 'draft') {
            return 'Invoice is still a draft.';
        }

        return null;
    }
}
