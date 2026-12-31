<?php

use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\InvoicePaymentAllocation;
use App\Models\Lease;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AgedReceivablesReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function agedReceivablesEntity(string $name = 'Aged Receivables Trust'): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => $name,
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => strtolower(str_replace(' ', '-', $name)).'@example.test',
        'phone_number' => '0400000000',
    ]);
}

function agedReceivablesInvoice(BusinessEntity $entity, array $overrides = []): Invoice
{
    return Invoice::create(array_merge([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV'.$entity->id.'-'.fake()->unique()->numerify('202612###'),
        'issue_date' => '2026-12-01',
        'due_date' => '2026-12-08',
        'customer_name' => 'List Customer',
        'currency' => 'AUD',
        'status' => 'approved',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 200,
        'gst_amount' => 20,
        'total_amount' => 220,
    ], $overrides));
}

function agedReceivablesLease(BusinessEntity $entity, string $tenantName): Lease
{
    $asset = Asset::create([
        'business_entity_id' => $entity->id,
        'asset_type' => 'House Rented',
        'name' => $tenantName.' House',
        'acquisition_date' => '2025-01-01',
        'acquisition_cost' => 400000,
        'current_value' => 420000,
        'status' => 'Active',
    ]);
    $tenant = Tenant::create([
        'asset_id' => $asset->id,
        'name' => $tenantName,
        'email' => strtolower(str_replace(' ', '.', $tenantName)).'@example.test',
    ]);

    return Lease::create([
        'asset_id' => $asset->id,
        'tenant_id' => $tenant->id,
        'rental_amount' => 1100,
        'payment_frequency' => 'Monthly',
        'start_date' => '2026-01-01',
    ]);
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-31 10:00:00', 'Australia/Melbourne'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('groups unpaid invoices by tenant and ages remaining balances by due date', function () {
    $entity = agedReceivablesEntity();
    $lease = agedReceivablesLease($entity, 'Sam Tenant');

    agedReceivablesInvoice($entity, [
        'invoice_number' => 'INV-CURRENT',
        'lease_id' => $lease->id,
        'asset_id' => $lease->asset_id,
        'customer_name' => 'Sam Tenant',
        'due_date' => '2026-12-31',
        'total_amount' => 100,
        'subtotal' => 100,
        'gst_amount' => 0,
    ]);
    agedReceivablesInvoice($entity, [
        'invoice_number' => 'INV-LATE',
        'lease_id' => $lease->id,
        'asset_id' => $lease->asset_id,
        'customer_name' => 'Sam Tenant',
        'due_date' => '2026-12-01',
        'total_amount' => 50,
        'subtotal' => 50,
        'gst_amount' => 0,
    ]);
    agedReceivablesInvoice($entity, [
        'invoice_number' => 'INV-OLDER',
        'customer_name' => 'Walk-in Customer',
        'due_date' => '2026-09-01',
        'total_amount' => 80,
        'subtotal' => 80,
        'gst_amount' => 0,
    ]);
    agedReceivablesInvoice($entity, [
        'invoice_number' => 'INV-DRAFT',
        'status' => 'draft',
        'is_posted' => false,
        'customer_name' => 'Draft Customer',
    ]);
    agedReceivablesInvoice($entity, [
        'invoice_number' => 'INV-PAID',
        'status' => 'paid',
        'paid_at' => now(),
        'customer_name' => 'Paid Customer',
    ]);

    $report = app(AgedReceivablesReportService::class)->report([(int) $entity->id]);

    expect($report['rows'])->toHaveCount(2)
        ->and($report['totals']['current'])->toBe(100.0)
        ->and($report['totals']['days_1_30'])->toBe(50.0)
        ->and($report['totals']['older'])->toBe(80.0)
        ->and($report['totals']['total'])->toBe(230.0)
        ->and(collect($report['rows'])->pluck('name')->all())->toBe(['Sam Tenant', 'Walk-in Customer']);

    $tenantRow = collect($report['rows'])->firstWhere('name', 'Sam Tenant');
    expect($tenantRow['invoice_count'])->toBe(2)
        ->and($tenantRow['current'])->toBe(100.0)
        ->and($tenantRow['days_1_30'])->toBe(50.0);
});

it('uses the remaining balance after a partial payment', function () {
    $entity = agedReceivablesEntity();
    $invoice = agedReceivablesInvoice($entity, [
        'invoice_number' => 'INV-PARTIAL',
        'status' => 'partial',
        'customer_name' => 'Partial Customer',
        'due_date' => '2026-11-15',
        'total_amount' => 220,
    ]);
    $payment = Transaction::create([
        'business_entity_id' => $entity->id,
        'date' => '2026-12-10',
        'paid_at' => '2026-12-10',
        'amount' => 70,
        'gst_amount' => 0,
        'description' => 'Part payment',
        'transaction_type' => 'invoice_payment',
        'payment_status' => 'paid',
    ]);
    InvoicePaymentAllocation::create([
        'transaction_id' => $payment->id,
        'invoice_id' => $invoice->id,
        'amount' => 70,
    ]);

    $report = app(AgedReceivablesReportService::class)->report([(int) $entity->id]);

    expect($report['totals']['total'])->toBe(150.0)
        ->and($report['totals']['days_31_60'])->toBe(150.0)
        ->and($report['rows'][0]['name'])->toBe('Partial Customer');
});

it('shows the aged receivables report and csv for the selected entity', function () {
    $user = User::factory()->create();
    $kept = agedReceivablesEntity('Kept Receivables Trust');
    $other = agedReceivablesEntity('Other Receivables Trust');

    agedReceivablesInvoice($kept, [
        'invoice_number' => 'INV-KEPT',
        'customer_name' => 'Kept Customer',
        'due_date' => '2026-12-20',
        'total_amount' => 110,
        'subtotal' => 110,
        'gst_amount' => 0,
    ]);
    agedReceivablesInvoice($other, [
        'invoice_number' => 'INV-OTHER',
        'customer_name' => 'Other Customer',
        'due_date' => '2026-12-20',
        'total_amount' => 90,
        'subtotal' => 90,
        'gst_amount' => 0,
    ]);

    $this->actingAs($user)
        ->get(route('financial-reports.aged-receivables', [
            'scope' => 'selected',
            'entity_ids' => [$kept->id],
        ]))
        ->assertSuccessful()
        ->assertSee('Aged receivables', false)
        ->assertSee('Kept Customer', false)
        ->assertSee('INV-KEPT', false)
        ->assertDontSee('Other Customer', false)
        ->assertSee('Export CSV', false);

    $csv = $this->actingAs($user)
        ->get(route('financial-reports.aged-receivables', [
            'scope' => 'selected',
            'entity_ids' => [$kept->id],
            'format' => 'csv',
        ]));

    $csv->assertSuccessful()
        ->assertHeader('content-type', 'text/csv; charset=UTF-8');

    expect($csv->streamedContent())
        ->toContain('Aged receivables')
        ->toContain('Kept Customer')
        ->not->toContain('Other Customer');
});

it('links to aged receivables from invoices, reports, and the dashboard', function () {
    $user = User::factory()->create();
    $entity = agedReceivablesEntity();

    $this->actingAs($user)
        ->get(route('invoices.index'))
        ->assertSuccessful()
        ->assertSee('Aged receivables', false)
        ->assertSee('/financial-reports/aged-receivables', false);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.index', $entity))
        ->assertSuccessful()
        ->assertSee('/financial-reports/aged-receivables', false)
        ->assertSee('entity_ids', false);

    $this->actingAs($user)
        ->get(route('financial-reports.index'))
        ->assertSuccessful()
        ->assertSee('Aged receivables', false);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSee('Aged receivables', false);
});
