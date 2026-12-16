<?php

namespace App\Support;

use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JournalLine;
use App\Models\Transaction;
use App\Models\TransactionLine;

/**
 * Display-only gross and GST for an account-transactions row.
 * Debit, credit, and the running balance stay on the posted journal amounts.
 */
class AccountTransactionGrossGst
{
    /** @var array<string, true> */
    private array $used = [];

    /**
     * @return array{gross: float|null, gst: float|null}
     */
    public function forJournalLine(JournalLine $line): array
    {
        $source = $line->journalEntry?->source;

        if ($source instanceof Invoice) {
            return $this->fromInvoice($line, $source);
        }

        if ($source instanceof Transaction) {
            return $this->fromTransaction($line, $source);
        }

        return ['gross' => null, 'gst' => null];
    }

    /**
     * @return array{gross: float|null, gst: float|null}
     */
    private function fromInvoice(JournalLine $line, Invoice $invoice): array
    {
        $invoice->loadMissing('lines');
        $description = $this->description($line);
        $amount = $this->postedAmount($line);

        if ($description === 'invoice total') {
            return $this->present((float) $invoice->total_amount, (float) $invoice->gst_amount);
        }

        if ($this->isGstDescription($description)) {
            $match = $this->takeClosest($invoice, 'gst', $invoice->lines, function (InvoiceLine $invoiceLine) use ($amount): ?float {
                return $this->distance(abs($this->invoiceLineParts($invoiceLine)['gst']), $amount, 0.02);
            });

            if ($match instanceof InvoiceLine) {
                $parts = $this->invoiceLineParts($match);

                return $this->present($parts['gross'], $parts['gst']);
            }

            return ['gross' => null, 'gst' => null];
        }

        $accountCode = $line->relationLoaded('chartOfAccount')
            ? (string) ($line->chartOfAccount?->account_code ?? '')
            : '';

        $match = $this->matchInvoiceNet($invoice, $amount, $accountCode);
        if (! $match instanceof InvoiceLine && $accountCode !== '') {
            $match = $this->matchInvoiceNet($invoice, $amount, '');
        }

        if ($match instanceof InvoiceLine) {
            $parts = $this->invoiceLineParts($match);

            return $this->present($parts['gross'], $parts['gst']);
        }

        return ['gross' => null, 'gst' => null];
    }

    private function matchInvoiceNet(Invoice $invoice, float $amount, string $accountCode): ?InvoiceLine
    {
        $match = $this->takeClosest($invoice, 'net', $invoice->lines, function (InvoiceLine $invoiceLine) use ($amount, $accountCode): ?float {
            if ($accountCode !== '' && (string) $invoiceLine->account_code !== $accountCode) {
                return null;
            }

            return $this->distance(abs($this->invoiceLineParts($invoiceLine)['net']), $amount, 0.05);
        });

        return $match instanceof InvoiceLine ? $match : null;
    }

    /**
     * @return array{gross: float|null, gst: float|null}
     */
    private function fromTransaction(JournalLine $line, Transaction $transaction): array
    {
        if ($transaction->isSplit()) {
            return $this->fromSplit($line, $transaction);
        }

        $parts = $transaction->cashParts();
        $description = $this->description($line);
        $amount = $this->postedAmount($line);

        if ($this->isGstDescription($description) || $this->isFundingDescription($description)) {
            return $this->present($parts['cash'], $parts['gst']);
        }

        if ($this->isNetDescription($description) || $this->amountsClose($amount, abs($parts['net']), 0.05)) {
            return $this->present($parts['cash'], $parts['gst']);
        }

        if ($parts['gst'] < 0.005) {
            return $this->present($parts['cash'], 0);
        }

        return ['gross' => null, 'gst' => null];
    }

    /**
     * @return array{gross: float|null, gst: float|null}
     */
    private function fromSplit(JournalLine $line, Transaction $transaction): array
    {
        $transaction->loadMissing('lines');
        $description = $this->description($line);
        $amount = $this->postedAmount($line);
        $headerCash = round(abs((float) $transaction->amount), 2);
        $gstTotal = round((float) $transaction->lines->sum(
            fn (TransactionLine $allocation): float => $allocation->cashParts()['gst']
        ), 2);

        if ($this->isGstDescription($description)) {
            $match = $this->takeClosest($transaction, 'gst', $transaction->lines, function (TransactionLine $allocation) use ($amount): ?float {
                return $this->distance($allocation->cashParts()['gst'], $amount, 0.02);
            });

            if ($match instanceof TransactionLine) {
                $parts = $match->cashParts();

                return $this->present($parts['cash'], $parts['gst']);
            }

            return ['gross' => null, 'gst' => null];
        }

        if ($this->isFundingDescription($description)) {
            return $this->present($headerCash, $gstTotal);
        }

        $accountId = (int) ($line->chart_of_account_id ?? 0);
        $match = $this->matchSplitNet($transaction, $amount, $accountId);
        if (! $match instanceof TransactionLine && $accountId > 0) {
            $match = $this->matchSplitNet($transaction, $amount, 0);
        }

        if ($match instanceof TransactionLine) {
            $parts = $match->cashParts();

            return $this->present($parts['cash'], $parts['gst']);
        }

        if ($gstTotal < 0.005) {
            return $this->present($headerCash, 0);
        }

        return ['gross' => null, 'gst' => null];
    }

    private function matchSplitNet(Transaction $transaction, float $amount, int $accountId): ?TransactionLine
    {
        $match = $this->takeClosest($transaction, 'net', $transaction->lines, function (TransactionLine $allocation) use ($amount, $accountId): ?float {
            if ($accountId > 0 && (int) $allocation->chart_of_account_id !== $accountId) {
                return null;
            }

            return $this->distance(abs($allocation->cashParts()['net']), $amount, 0.05);
        });

        return $match instanceof TransactionLine ? $match : null;
    }

    /**
     * @return array{gross: float, net: float, gst: float}
     */
    private function invoiceLineParts(InvoiceLine $line): array
    {
        $gross = round((float) $line->line_total, 2);
        $rate = (float) $line->gst_rate;
        if ($rate <= 0) {
            return ['gross' => $gross, 'net' => $gross, 'gst' => 0.0];
        }

        $net = round($gross / (1 + $rate), 2);

        return [
            'gross' => $gross,
            'net' => $net,
            'gst' => round($gross - $net, 2),
        ];
    }

    /**
     * @return array{gross: float, gst: float}
     */
    private function present(float $gross, float $gst): array
    {
        return [
            'gross' => round(abs($gross), 2),
            'gst' => round(abs($gst), 2),
        ];
    }

    private function postedAmount(JournalLine $line): float
    {
        return round(max((float) $line->debit_amount, (float) $line->credit_amount), 2);
    }

    private function description(JournalLine $line): string
    {
        return strtolower(trim((string) $line->description));
    }

    private function isGstDescription(string $description): bool
    {
        return in_array($description, ['gst payable', 'gst receivable', 'gst'], true);
    }

    private function isFundingDescription(string $description): bool
    {
        return in_array($description, [
            'cash received',
            'cash paid',
            'cash received (cross-entity)',
            'cash paid (cross-entity)',
            'intercompany receivable',
            'intercompany payable',
            'director funds receivable',
            'director funds payable',
            'director funds (no bank movement)',
            'loan liability reduced',
            'loan liability increased',
            'capitalised to loan',
            'due to related entity',
            'due from related entity',
            'receivable from related entity',
            'loan repayment from offset',
            'cash paid to loan',
            'cash received from loan',
            'loan redraw to offset',
        ], true);
    }

    private function isNetDescription(string $description): bool
    {
        if (in_array($description, [
            'income',
            'expense/asset',
            'clear accounts receivable',
            'director / entity loan',
        ], true)) {
            return true;
        }

        return str_starts_with($description, 'income: ')
            || str_starts_with($description, 'expense: ')
            || str_starts_with($description, 'director / entity loan: ');
    }

    private function distance(float $expected, float $actual, float $tolerance): ?float
    {
        $diff = abs(round($expected, 2) - round($actual, 2));

        return $diff <= $tolerance ? $diff : null;
    }

    private function amountsClose(float $left, float $right, float $tolerance): bool
    {
        return $this->distance($left, $right, $tolerance) !== null;
    }

    /**
     * @param  iterable<int, InvoiceLine|TransactionLine>  $rows
     */
    private function takeClosest(object $source, string $role, iterable $rows, callable $score): InvoiceLine|TransactionLine|null
    {
        $sourceKey = spl_object_id($source);
        $best = null;
        $bestScore = null;
        $bestKey = null;

        foreach ($rows as $index => $row) {
            $key = $sourceKey.':'.$role.':'.($row->getKey() ?: 'i'.$index);
            if (isset($this->used[$key])) {
                continue;
            }

            $scoreValue = $score($row);
            if ($scoreValue === null) {
                continue;
            }

            if ($bestScore === null || $scoreValue < $bestScore) {
                $best = $row;
                $bestScore = $scoreValue;
                $bestKey = $key;
            }
        }

        if ($bestKey !== null) {
            $this->used[$bestKey] = true;
        }

        return $best;
    }
}
