<?php

use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Transaction;
use App\Models\User;
use App\Services\GstClearingCheckService;
use App\Services\GstWorksheetService;
use App\Services\InvoicePostingService;
use App\Services\ManualJournalEntryService;
use Carbon\Carbon;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function gstClearingEntity(): array
{
    test()->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Clearing Check Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'clearing@example.test',
        'phone_number' => '0400000193',
        'gst_registered' => true,
        'bas_reporting_frequency' => 'quarterly',
        'user_id' => $user->id,
    ]);
    $bank = BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '55556666',
        'account_name' => 'Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ]);

    return [$user, $entity, $bank];
}

function gstClearingFigures(BusinessEntity $entity, string $start, string $end): array
{
    $report = app(GstWorksheetService::class)->generate(
        [$entity->id],
        Carbon::parse('2025-07-01'),
        false,
        'quarterly',
    );
    $key = $start === '2025-07-01' ? 'q1' : 'q2';

    return $report['entities'][0]['periods'][$key];
}

function gstClearingCheck(BusinessEntity $entity, string $start, string $end): array
{
    return app(GstClearingCheckService::class)->forEntityPeriod(
        $entity,
        $start,
        $end,
        gstClearingFigures($entity, $start, $end),
    );
}

it('matches a cash quarter to gst clearing', function () {
    [, $entity, $bank] = gstClearingEntity();

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2025-08-15',
        'paid_at' => '2025-08-15',
        'amount' => 1100,
        'gst_amount' => 100,
        'gst_basis' => 'inclusive',
        'description' => 'Rent',
        'transaction_type' => 'rental_income',
        'payment_status' => 'paid',
    ]);
    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2025-09-10',
        'paid_at' => '2025-09-10',
        'amount' => 220,
        'gst_amount' => 20,
        'gst_basis' => 'inclusive',
        'description' => 'Repair',
        'transaction_type' => 'repairs_maintenance',
        'payment_status' => 'paid',
    ]);

    $check = gstClearingCheck($entity, '2025-07-01', '2025-09-30');

    expect($check['worksheet_net'])->toBe(80.0)
        ->and($check['clearing_movement'])->toBe(80.0)
        ->and($check['cash_gst'])->toBe(80.0)
        ->and($check['matches'])->toBeTrue();
});

it('treats a bas payment in the same quarter as timing', function () {
    [, $entity, $bank] = gstClearingEntity();

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2025-08-15',
        'paid_at' => '2025-08-15',
        'amount' => 1100,
        'gst_amount' => 100,
        'gst_basis' => 'inclusive',
        'description' => 'Rent',
        'transaction_type' => 'rental_income',
        'payment_status' => 'paid',
    ]);
    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2025-09-28',
        'paid_at' => '2025-09-28',
        'amount' => 100,
        'gst_amount' => 0,
        'gst_basis' => 'none',
        'description' => 'BAS payment',
        'transaction_type' => 'bas_payments',
        'payment_status' => 'paid',
    ]);

    $check = gstClearingCheck($entity, '2025-07-01', '2025-09-30');

    expect($check['worksheet_net'])->toBe(100.0)
        ->and($check['clearing_movement'])->toBe(0.0)
        ->and($check['bas_payments'])->toBe(-100.0)
        ->and($check['unexplained_difference'])->toBe(0.0)
        ->and($check['matches'])->toBeTrue();
});

it('explains invoice gst posted on the issue date and collected when paid', function () {
    [$user, $entity, $bank] = gstClearingEntity();

    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-TIME',
        'issue_date' => '2025-08-01',
        'due_date' => '2025-08-08',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'draft',
        'gst_basis' => 'inclusive',
        'subtotal' => 1000,
        'gst_amount' => 100,
        'total_amount' => 1100,
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0.10,
        'account_code' => '4100',
    ]);
    app(InvoicePostingService::class)->post($invoice->fresh(['lines']));

    $issued = gstClearingCheck($entity, '2025-07-01', '2025-09-30');

    expect($issued['worksheet_net'])->toBe(0.0)
        ->and($issued['invoice_gst'])->toBe(100.0)
        ->and($issued['matches'])->toBeTrue();

    $this->actingAs($user)
        ->post(route('business-entities.invoices.record-payment', [$entity, $invoice->fresh()]), [
            'paid_at' => '2025-10-15',
            'amount' => 1100,
            'bank_account_id' => $bank->id,
        ])
        ->assertRedirect();

    $paid = gstClearingCheck($entity, '2025-10-01', '2025-12-31');

    expect($paid['worksheet_net'])->toBe(100.0)
        ->and($paid['clearing_movement'])->toBe(0.0)
        ->and($paid['worksheet_invoice_gst'])->toBe(100.0)
        ->and($paid['matches'])->toBeTrue();
});

it('includes month-end gst clearing journals in the quarter', function () {
    [, $entity, $bank] = gstClearingEntity();

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2025-09-30',
        'paid_at' => '2025-09-30',
        'amount' => 1100,
        'gst_amount' => 100,
        'gst_basis' => 'inclusive',
        'description' => 'Month-end rent',
        'transaction_type' => 'rental_income',
        'payment_status' => 'paid',
    ]);

    $check = gstClearingCheck($entity, '2025-07-01', '2025-09-30');

    expect($check['worksheet_net'])->toBe(100.0)
        ->and($check['clearing_movement'])->toBe(100.0)
        ->and($check['matches'])->toBeTrue();
});

it('warns when a manual journal hits gst clearing', function () {
    [$user, $entity] = gstClearingEntity();
    $clearing = ChartOfAccount::query()->where('account_code', '2100')->sole();
    $cash = ChartOfAccount::query()->where('account_code', '1100')->sole();

    app(ManualJournalEntryService::class)->post(
        $entity,
        '2025-08-20',
        'GST coded by hand',
        [
            ['chart_of_account_id' => $cash->id, 'debit' => 50.0, 'credit' => 0.0],
            ['chart_of_account_id' => $clearing->id, 'debit' => 0.0, 'credit' => 50.0],
        ],
    );

    $check = gstClearingCheck($entity, '2025-07-01', '2025-09-30');

    expect($check['manual_journals'])->toBe(50.0)
        ->and($check['unexplained_difference'])->toBe(-50.0)
        ->and($check['matches'])->toBeFalse();

    $page = $this->actingAs($user)->get(route('financial-reports.gst', [
        'fy' => '2025-07-01',
        'scope' => 'selected',
        'entity_ids' => [$entity->id],
        'layout' => 'quarterly',
    ]));
    $page->assertOk();
    $page->assertSee('data-gst-clearing-matches="0"', false);
    $page->assertSee('data-gst-clearing-warning', false);
});
