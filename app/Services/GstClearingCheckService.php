<?php

namespace App\Services;

use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\JournalLine;
use App\Models\Transaction;
use Illuminate\Support\Collection;

class GstClearingCheckService
{
    public function __construct(private FinancialReportService $financialReportService) {}

    /**
     * Compare worksheet 1A minus 1B with GST clearing for the period.
     *
     * Invoice GST posts on the issue date, the worksheet is cash basis, and BAS
     * payments settle 2100. Those timing items are listed so a leftover
     * difference points at a journal or payment that hit 2100 by mistake.
     *
     * @param  array<string, float|null>  $figures
     * @return array<string, mixed>|null
     */
    public function forEntityPeriod(BusinessEntity $entity, string $start, string $end, array $figures): ?array
    {
        if (! $entity->isGstRegistered() || $figures['net_gst'] === null) {
            return null;
        }

        $worksheetNet = round((float) $figures['net_gst'], 2);
        $clearingLines = $this->periodLines($entity, (string) config('financial.report_accounts.gst_clearing'), $start, $end);
        $receivableLines = $this->periodLines($entity, (string) config('financial.report_accounts.gst_receivable'), $start, $end);

        $split = $this->splitClearingLines($clearingLines);
        $clearingMovement = $this->payableMovement($clearingLines);
        $receivableMovement = $this->receivableMovement($receivableLines);
        $worksheetInvoiceNet = $this->worksheetInvoiceGstNet((int) $entity->id, $start, $end);

        $adjustedClearing = round(
            $clearingMovement
            - $split['bas_payments']
            - $split['invoice_gst']
            + $worksheetInvoiceNet
            - $receivableMovement,
            2
        );
        $unexplained = round($worksheetNet - $adjustedClearing, 2);

        $clearingAccount = $this->firmAccount((string) config('financial.report_accounts.gst_clearing'));

        return [
            'worksheet_net' => $worksheetNet,
            'clearing_movement' => $clearingMovement,
            'difference' => round($worksheetNet - $clearingMovement, 2),
            'invoice_gst' => $split['invoice_gst'],
            'cash_gst' => $split['cash_gst'],
            'bas_payments' => $split['bas_payments'],
            'manual_journals' => $split['manual_journals'],
            'other' => $split['other'],
            'receivable_movement' => $receivableMovement,
            'worksheet_invoice_gst' => $worksheetInvoiceNet,
            'adjusted_clearing' => $adjustedClearing,
            'unexplained_difference' => $unexplained,
            'matches' => abs($unexplained) < 0.01,
            'account_url' => $clearingAccount
                ? route('financial-reports.account-transactions', [
                    'scope' => 'selected',
                    'entity_ids' => [$entity->id],
                    'start_date' => $start,
                    'end_date' => $end,
                    'account_ids' => [$clearingAccount->id],
                ])
                : null,
        ];
    }

    /**
     * @return Collection<int, JournalLine>
     */
    private function periodLines(BusinessEntity $entity, string $accountCode, string $start, string $end): Collection
    {
        $account = $this->firmAccount($accountCode);
        if ($account === null) {
            return collect();
        }

        return JournalLine::query()
            ->where('chart_of_account_id', $account->id)
            ->whereHas('journalEntry', function ($query) use ($entity, $start, $end): void {
                $query->where('business_entity_id', $entity->id)
                    ->whereDate('entry_date', '>=', $start)
                    ->whereDate('entry_date', '<=', $end)
                    ->where('is_posted', true)
                    ->whereColumn('total_debit', 'total_credit');
            })
            ->with('journalEntry')
            ->get();
    }

    /**
     * @param  Collection<int, JournalLine>  $lines
     * @return array{invoice_gst: float, cash_gst: float, bas_payments: float, manual_journals: float, other: float}
     */
    private function splitClearingLines(Collection $lines): array
    {
        $split = [
            'invoice_gst' => 0.0,
            'cash_gst' => 0.0,
            'bas_payments' => 0.0,
            'manual_journals' => 0.0,
            'other' => 0.0,
        ];

        $transactionIds = $lines
            ->map(fn (JournalLine $line) => $line->journalEntry)
            ->filter(fn ($entry) => $entry && $entry->source_type === Transaction::class)
            ->pluck('source_id')
            ->unique()
            ->all();

        $transactions = $transactionIds === []
            ? collect()
            : Transaction::query()->whereIn('id', $transactionIds)->get()->keyBy('id');

        foreach ($lines as $line) {
            $amount = round((float) $line->credit_amount - (float) $line->debit_amount, 2);
            $entry = $line->journalEntry;
            $bucket = 'other';

            if ($entry === null || $entry->source_type === null) {
                $bucket = 'manual_journals';
            } elseif ($entry->source_type === Invoice::class) {
                $bucket = 'invoice_gst';
            } elseif ($entry->source_type === Transaction::class) {
                $transaction = $transactions->get((int) $entry->source_id);
                $bucket = $transaction && in_array($transaction->transaction_type, Transaction::gstRemittanceTypes(), true)
                    ? 'bas_payments'
                    : 'cash_gst';
            }

            $split[$bucket] = round($split[$bucket] + $amount, 2);
        }

        return $split;
    }

    /**
     * @param  Collection<int, JournalLine>  $lines
     */
    private function payableMovement(Collection $lines): float
    {
        return round((float) $lines->sum(fn (JournalLine $line) => (float) $line->credit_amount - (float) $line->debit_amount), 2);
    }

    /**
     * @param  Collection<int, JournalLine>  $lines
     */
    private function receivableMovement(Collection $lines): float
    {
        return round((float) $lines->sum(fn (JournalLine $line) => (float) $line->debit_amount - (float) $line->credit_amount), 2);
    }

    private function worksheetInvoiceGstNet(int $entityId, string $start, string $end): float
    {
        $label = Transaction::allTypes()[Transaction::TYPE_INVOICE_PAYMENT] ?? Transaction::TYPE_INVOICE_PAYMENT;
        $net = 0.0;

        foreach ($this->financialReportService->paidTransactionGstLines($entityId, $start, $end) as $line) {
            if (($line['type'] ?? '') !== $label) {
                continue;
            }

            $net += (float) $line['gst_collected'] - (float) $line['gst_credits'];
        }

        return round($net, 2);
    }

    private function firmAccount(string $accountCode): ?ChartOfAccount
    {
        return ChartOfAccount::query()
            ->firmWide()
            ->where('account_code', $accountCode)
            ->first();
    }
}
