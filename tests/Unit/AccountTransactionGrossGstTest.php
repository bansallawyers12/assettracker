<?php

use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Transaction;
use App\Models\TransactionLine;
use App\Support\AccountTransactionGrossGst;
use Illuminate\Support\Collection;
use Tests\TestCase;

uses(TestCase::class);

function grossGstLine(
    string $description,
    float $debit,
    float $credit,
    Invoice|Transaction|null $source,
    ?ChartOfAccount $account = null,
): JournalLine {
    $entry = new JournalEntry;
    $entry->setRelation('source', $source);

    $line = new JournalLine([
        'description' => $description,
        'debit_amount' => $debit,
        'credit_amount' => $credit,
        'chart_of_account_id' => $account?->id,
    ]);
    $line->setRelation('journalEntry', $entry);
    $line->setRelation('chartOfAccount', $account);

    return $line;
}

function grossGstAccount(int $id, string $code): ChartOfAccount
{
    $account = new ChartOfAccount([
        'account_code' => $code,
        'account_name' => $code,
    ]);
    $account->id = $id;

    return $account;
}

it('shows invoice gross and gst beside the posted net', function () {
    $account = grossGstAccount(41, '4100');
    $invoiceLine = new InvoiceLine([
        'line_total' => 22696.72,
        'gst_rate' => 0.10,
        'account_code' => '4100',
    ]);
    $invoiceLine->id = 1;
    $invoice = new Invoice([
        'total_amount' => 22696.72,
        'gst_amount' => 2063.34,
    ]);
    $invoice->setRelation('lines', new Collection([$invoiceLine]));

    $tax = (new AccountTransactionGrossGst)->forJournalLine(
        grossGstLine('Revenue', 0, 20633.38, $invoice, $account)
    );

    expect($tax['gross'])->toBe(22696.72)
        ->and($tax['gst'])->toBe(2063.34);
});

it('keeps a one-cent posting nudge on the source invoice gross and gst', function () {
    $account = grossGstAccount(41, '4100');
    $invoiceLine = new InvoiceLine([
        'line_total' => 1100,
        'gst_rate' => 0.10,
        'account_code' => '4100',
    ]);
    $invoiceLine->id = 1;
    $invoice = new Invoice([
        'total_amount' => 1100,
        'gst_amount' => 100,
    ]);
    $invoice->setRelation('lines', new Collection([$invoiceLine]));

    $tax = (new AccountTransactionGrossGst)->forJournalLine(
        grossGstLine('Revenue', 0, 1000.02, $invoice, $account)
    );

    expect($tax['gross'])->toBe(1100.0)
        ->and($tax['gst'])->toBe(100.0);
});

it('matches each invoice line on the same account separately', function () {
    $account = grossGstAccount(41, '4100');
    $rent = new InvoiceLine(['line_total' => 1100, 'gst_rate' => 0.10, 'account_code' => '4100']);
    $rent->id = 1;
    $extra = new InvoiceLine(['line_total' => 550, 'gst_rate' => 0.10, 'account_code' => '4100']);
    $extra->id = 2;
    $invoice = new Invoice(['total_amount' => 1650, 'gst_amount' => 150]);
    $invoice->setRelation('lines', new Collection([$rent, $extra]));

    $resolver = new AccountTransactionGrossGst;

    expect($resolver->forJournalLine(grossGstLine('Revenue', 0, 1000, $invoice, $account)))
        ->toBe(['gross' => 1100.0, 'gst' => 100.0])
        ->and($resolver->forJournalLine(grossGstLine('Revenue', 0, 500, $invoice, $account)))
        ->toBe(['gross' => 550.0, 'gst' => 50.0]);
});

it('shows the invoice total gross and gst on the receivable line and on the gst line', function () {
    $rent = new InvoiceLine(['line_total' => 1100, 'gst_rate' => 0.10, 'account_code' => '4100']);
    $rent->id = 1;
    $invoice = new Invoice(['total_amount' => 1100, 'gst_amount' => 100]);
    $invoice->setRelation('lines', new Collection([$rent]));
    $resolver = new AccountTransactionGrossGst;

    expect($resolver->forJournalLine(grossGstLine('Invoice total', 1100, 0, $invoice)))
        ->toBe(['gross' => 1100.0, 'gst' => 100.0])
        ->and($resolver->forJournalLine(grossGstLine('GST Payable', 0, 100, $invoice)))
        ->toBe(['gross' => 1100.0, 'gst' => 100.0]);
});

it('shows zero gst when the invoice line has no tax', function () {
    $account = grossGstAccount(42, '4200');
    $invoiceLine = new InvoiceLine([
        'line_total' => 500,
        'gst_rate' => 0,
        'account_code' => '4200',
    ]);
    $invoiceLine->id = 1;
    $invoice = new Invoice(['total_amount' => 500, 'gst_amount' => 0]);
    $invoice->setRelation('lines', new Collection([$invoiceLine]));

    expect((new AccountTransactionGrossGst)->forJournalLine(
        grossGstLine('Revenue', 0, 500, $invoice, $account)
    ))->toBe(['gross' => 500.0, 'gst' => 0.0]);
});

it('shows inclusive transaction gross and gst on the net, cash, and gst lines', function () {
    $transaction = new Transaction([
        'transaction_type' => 'rental_income',
        'amount' => 1100,
        'gst_amount' => 100,
        'gst_basis' => 'inclusive',
    ]);
    $resolver = new AccountTransactionGrossGst;

    expect($resolver->forJournalLine(grossGstLine('Income', 0, 1000, $transaction)))
        ->toBe(['gross' => 1100.0, 'gst' => 100.0])
        ->and($resolver->forJournalLine(grossGstLine('Cash received', 1100, 0, $transaction)))
        ->toBe(['gross' => 1100.0, 'gst' => 100.0])
        ->and($resolver->forJournalLine(grossGstLine('GST Payable', 0, 100, $transaction)))
        ->toBe(['gross' => 1100.0, 'gst' => 100.0]);
});

it('shows exclusive transaction gst on top of the net amount', function () {
    $transaction = new Transaction([
        'transaction_type' => 'other_expenses',
        'amount' => 1000,
        'gst_amount' => 100,
        'gst_basis' => 'exclusive',
    ]);

    expect((new AccountTransactionGrossGst)->forJournalLine(
        grossGstLine('Expense/Asset', 1000, 0, $transaction)
    ))->toBe(['gross' => 1100.0, 'gst' => 100.0]);
});

it('shows a split line its own gross and gst', function () {
    $rentAccount = grossGstAccount(41, '4100');
    $feeAccount = grossGstAccount(51, '5110');
    $rent = new TransactionLine([
        'transaction_type' => 'rental_income',
        'chart_of_account_id' => 41,
        'amount' => 1100,
        'gst_amount' => 100,
        'gst_basis' => 'inclusive',
        'description' => 'Rent',
    ]);
    $rent->id = 1;
    $fee = new TransactionLine([
        'transaction_type' => 'management_fees',
        'chart_of_account_id' => 51,
        'amount' => 550,
        'gst_amount' => 50,
        'gst_basis' => 'inclusive',
        'description' => 'Fee',
    ]);
    $fee->id = 2;
    $transaction = new Transaction([
        'transaction_type' => Transaction::TYPE_SPLIT,
        'amount' => 1650,
        'gst_amount' => 150,
        'gst_basis' => 'inclusive',
    ]);
    $transaction->setRelation('lines', new Collection([$rent, $fee]));
    $resolver = new AccountTransactionGrossGst;

    expect($resolver->forJournalLine(grossGstLine('Income: Rent', 0, 1000, $transaction, $rentAccount)))
        ->toBe(['gross' => 1100.0, 'gst' => 100.0])
        ->and($resolver->forJournalLine(grossGstLine('Expense: Fee', 500, 0, $transaction, $feeAccount)))
        ->toBe(['gross' => 550.0, 'gst' => 50.0])
        ->and($resolver->forJournalLine(grossGstLine('Cash received', 1650, 0, $transaction)))
        ->toBe(['gross' => 1650.0, 'gst' => 150.0])
        ->and($resolver->forJournalLine(grossGstLine('GST Payable', 0, 100, $transaction)))
        ->toBe(['gross' => 1100.0, 'gst' => 100.0]);
});

it('leaves manual journals blank', function () {
    expect((new AccountTransactionGrossGst)->forJournalLine(
        grossGstLine('Opening balance', 500, 0, null)
    ))->toBe(['gross' => null, 'gst' => null]);
});
