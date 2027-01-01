<?php

use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Transaction;
use App\Models\User;
use App\Services\FinancialReportService;
use App\Services\InvoicePostingService;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @return array{0: User, 1: BusinessEntity, 2: BankAccount}
 */
function cashFlowReportFixture(): array
{
    test()->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Cash Flow Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'cash-flow@example.test',
        'phone_number' => '0400000000',
        'user_id' => $user->id,
        'gst_registered' => true,
    ]);
    $bank = BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '99887766',
        'account_name' => 'Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ]);

    return [$user, $entity, $bank];
}

function cashFlowPostedRentInvoice(BusinessEntity $entity, string $issueDate = '2026-09-03', float $total = 1100, string $accountCode = '4100'): Invoice
{
    $gst = round($total / 11, 2);
    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV'.$entity->id.'-'.$issueDate.'-'.$accountCode,
        'issue_date' => $issueDate,
        'due_date' => '2026-09-10',
        'customer_name' => 'Rent Tenant',
        'currency' => 'AUD',
        'status' => 'draft',
        'is_posted' => false,
        'gst_basis' => 'inclusive',
        'subtotal' => round($total - $gst, 2),
        'gst_amount' => $gst,
        'total_amount' => $total,
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => $accountCode === '4150' ? 'Expense reimbursement' : 'September rent',
        'quantity' => 1,
        'unit_price' => $total,
        'line_total' => $total,
        'gst_rate' => 0.10,
        'account_code' => $accountCode,
    ]);
    app(InvoicePostingService::class)->post($invoice->fresh(['lines']));

    return $invoice->fresh();
}

function cashFlowAccountBalance(array $accounts, string $code): float
{
    foreach ($accounts as $row) {
        if ($row['account']->account_code === $code) {
            return (float) $row['balance'];
        }
    }

    return 0.0;
}

it('keeps unpaid rent invoices off cash flow rental income', function () {
    [, $entity] = cashFlowReportFixture();
    cashFlowPostedRentInvoice($entity);

    $service = app(FinancialReportService::class);
    $cashFlow = $service->generateCashFlow($entity->id, '2026-09-01', '2026-09-30');
    $profitLoss = $service->generateProfitLoss($entity->id, '2026-09-01', '2026-09-30', false);

    $pnlRent = 0.0;
    foreach ($profitLoss['income']['by_category'] as $category) {
        foreach ($category['accounts'] as $row) {
            if ($row['account']->account_code === '4100') {
                $pnlRent = (float) $row['balance'];
            }
        }
    }

    expect(cashFlowAccountBalance($cashFlow['operating_activities']['income']['accounts'], '4100'))->toBe(0.0)
        ->and($pnlRent)->toBe(-1000.0);
});

it('shows invoice rent on cash flow when the payment is received', function () {
    [$user, $entity, $bank] = cashFlowReportFixture();
    $invoice = cashFlowPostedRentInvoice($entity);

    $this->actingAs($user)
        ->post(route('business-entities.invoices.record-payment', [$entity, $invoice]), [
            'paid_at' => '2026-09-20',
            'amount' => 1100,
            'bank_account_id' => $bank->id,
        ])
        ->assertRedirect();

    $cashFlow = app(FinancialReportService::class)->generateCashFlow($entity->id, '2026-09-01', '2026-09-30');

    expect(cashFlowAccountBalance($cashFlow['operating_activities']['income']['accounts'], '4100'))->toBe(-1000.0);
});

it('shows only the received share of a partial rent invoice payment', function () {
    [$user, $entity, $bank] = cashFlowReportFixture();
    $invoice = cashFlowPostedRentInvoice($entity);

    $this->actingAs($user)
        ->post(route('business-entities.invoices.record-payment', [$entity, $invoice]), [
            'paid_at' => '2026-09-20',
            'amount' => 550,
            'bank_account_id' => $bank->id,
        ])
        ->assertRedirect();

    $cashFlow = app(FinancialReportService::class)->generateCashFlow($entity->id, '2026-09-01', '2026-09-30');

    expect(cashFlowAccountBalance($cashFlow['operating_activities']['income']['accounts'], '4100'))->toBe(-500.0);
});

it('counts invoice rent in the payment period rather than the issue period', function () {
    [$user, $entity, $bank] = cashFlowReportFixture();
    $invoice = cashFlowPostedRentInvoice($entity, '2026-08-15');

    $this->actingAs($user)
        ->post(route('business-entities.invoices.record-payment', [$entity, $invoice]), [
            'paid_at' => '2026-09-20',
            'amount' => 1100,
            'bank_account_id' => $bank->id,
        ])
        ->assertRedirect();

    $service = app(FinancialReportService::class);
    $august = $service->generateCashFlow($entity->id, '2026-08-01', '2026-08-31');
    $september = $service->generateCashFlow($entity->id, '2026-09-01', '2026-09-30');

    expect(cashFlowAccountBalance($august['operating_activities']['income']['accounts'], '4100'))->toBe(0.0)
        ->and(cashFlowAccountBalance($september['operating_activities']['income']['accounts'], '4100'))->toBe(-1000.0);
});

it('still shows paid bank rental income on cash flow', function () {
    [, $entity, $bank] = cashFlowReportFixture();

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-09-12',
        'paid_at' => '2026-09-12',
        'amount' => 550,
        'gst_amount' => 50,
        'gst_basis' => 'inclusive',
        'description' => 'Bank rent receipt',
        'transaction_type' => 'rental_income',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
    ]);

    $cashFlow = app(FinancialReportService::class)->generateCashFlow($entity->id, '2026-09-01', '2026-09-30');

    expect(cashFlowAccountBalance($cashFlow['operating_activities']['income']['accounts'], '4100'))->toBe(-500.0);
});

it('keeps unpaid reimbursement invoices off cash flow income', function () {
    [, $entity] = cashFlowReportFixture();
    cashFlowPostedRentInvoice($entity, '2026-09-03', 1100, '4150');

    $service = app(FinancialReportService::class);
    $cashFlow = $service->generateCashFlow($entity->id, '2026-09-01', '2026-09-30');
    $profitLoss = $service->generateProfitLoss($entity->id, '2026-09-01', '2026-09-30', false);

    $pnlReimbursement = 0.0;
    foreach ($profitLoss['income']['by_category'] as $category) {
        foreach ($category['accounts'] as $row) {
            if ($row['account']->account_code === '4150') {
                $pnlReimbursement = (float) $row['balance'];
            }
        }
    }

    expect(cashFlowAccountBalance($cashFlow['operating_activities']['income']['accounts'], '4150'))->toBe(0.0)
        ->and($pnlReimbursement)->toBe(-1000.0);
});

it('shows reimbursement invoice income on cash flow when the payment is received', function () {
    [$user, $entity, $bank] = cashFlowReportFixture();
    $invoice = cashFlowPostedRentInvoice($entity, '2026-09-03', 1100, '4150');

    $this->actingAs($user)
        ->post(route('business-entities.invoices.record-payment', [$entity, $invoice]), [
            'paid_at' => '2026-09-20',
            'amount' => 1100,
            'bank_account_id' => $bank->id,
        ])
        ->assertRedirect();

    $cashFlow = app(FinancialReportService::class)->generateCashFlow($entity->id, '2026-09-01', '2026-09-30');

    expect(cashFlowAccountBalance($cashFlow['operating_activities']['income']['accounts'], '4150'))->toBe(-1000.0);
});

it('classifies gst and income tax payments under operating activities', function () {
    [, $entity, $bank] = cashFlowReportFixture();

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-09-18',
        'paid_at' => '2026-09-18',
        'amount' => 170.24,
        'description' => 'BAS payment',
        'transaction_type' => 'bas_payments',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_basis' => 'none',
    ]);
    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-09-19',
        'paid_at' => '2026-09-19',
        'amount' => 250,
        'description' => 'Income tax payment',
        'transaction_type' => 'income_tax_payment',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_basis' => 'none',
        'chart_of_account_id' => ChartOfAccount::query()->where('account_code', '0510')->value('id'),
    ]);

    $cashFlow = app(FinancialReportService::class)->generateCashFlow($entity->id, '2026-09-01', '2026-09-30');

    expect(cashFlowAccountBalance($cashFlow['operating_activities']['expenses']['accounts'], '2100'))->toBe(170.24)
        ->and(cashFlowAccountBalance($cashFlow['operating_activities']['expenses']['accounts'], '0510'))->toBe(250.0)
        ->and(cashFlowAccountBalance($cashFlow['financing_activities']['liabilities']['accounts'], '2100'))->toBe(0.0)
        ->and(cashFlowAccountBalance($cashFlow['financing_activities']['liabilities']['accounts'], '0510'))->toBe(0.0);
});

it('classifies payg payments under operating activities', function () {
    [, $entity, $bank] = cashFlowReportFixture();

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-09-21',
        'paid_at' => '2026-09-21',
        'amount' => 80,
        'description' => 'PAYG payment',
        'transaction_type' => 'payg_payment',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_basis' => 'none',
    ]);

    $cashFlow = app(FinancialReportService::class)->generateCashFlow($entity->id, '2026-09-01', '2026-09-30');

    expect(cashFlowAccountBalance($cashFlow['operating_activities']['expenses']['accounts'], '2120'))->toBe(80.0)
        ->and(cashFlowAccountBalance($cashFlow['financing_activities']['liabilities']['accounts'], '2120'))->toBe(0.0);
});
