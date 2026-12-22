<?php

use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Lease;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function invoiceListEntity(string $name = 'Invoice List Trust'): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => $name,
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'invoice-list@example.test',
        'phone_number' => '0400000000',
    ]);
}

function invoiceListInvoice(BusinessEntity $entity, array $overrides = []): Invoice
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

it('includes partial invoices in unpaid invoices and excludes paid and draft invoices', function () {
    $user = User::factory()->create();
    $entity = invoiceListEntity();

    $draft = invoiceListInvoice($entity, [
        'invoice_number' => 'INV-DRAFT',
        'customer_name' => 'Draft Customer',
        'status' => 'draft',
        'is_posted' => false,
    ]);
    $approved = invoiceListInvoice($entity, [
        'invoice_number' => 'INV-APPROVED',
        'customer_name' => 'Approved Customer',
    ]);
    $partial = invoiceListInvoice($entity, [
        'invoice_number' => 'INV-PARTIAL',
        'customer_name' => 'Partial Customer',
        'status' => 'partial',
    ]);
    $paid = invoiceListInvoice($entity, [
        'invoice_number' => 'INV-PAID',
        'customer_name' => 'Paid Customer',
        'status' => 'paid',
        'paid_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.index', [$entity, 'receivable' => 1]))
        ->assertSuccessful()
        ->assertSee($approved->invoice_number, false)
        ->assertSee($partial->invoice_number, false)
        ->assertDontSee($draft->invoice_number, false)
        ->assertDontSee($paid->invoice_number, false)
        ->assertSee('Showing unpaid invoices (approved or partial, remaining balance).', false)
        ->assertSee('2 unpaid', false);
});

it('filters overdue unpaid invoices and shows header counts', function () {
    Carbon::setTestNow('2026-12-22');
    $user = User::factory()->create();
    $entity = invoiceListEntity();

    $overdue = invoiceListInvoice($entity, [
        'invoice_number' => 'INV-OVERDUE',
        'due_date' => '2026-12-01',
    ]);
    $current = invoiceListInvoice($entity, [
        'invoice_number' => 'INV-CURRENT',
        'due_date' => '2026-12-30',
    ]);

    $this->actingAs($user)
        ->get(route('invoices.index'))
        ->assertSuccessful()
        ->assertSee('Unpaid Invoices', false)
        ->assertSee('2 unpaid', false)
        ->assertSee('1 overdue', false);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.index', [$entity, 'overdue' => 1]))
        ->assertSuccessful()
        ->assertSee($overdue->invoice_number, false)
        ->assertDontSee($current->invoice_number, false);

    Carbon::setTestNow();
});

it('searches the portfolio invoice list and filters by entity', function () {
    $user = User::factory()->create();
    $alpha = invoiceListEntity('Alpha Holdings');
    $beta = invoiceListEntity('Beta Holdings');

    $alphaInvoice = invoiceListInvoice($alpha, [
        'invoice_number' => 'INV-ALPHA-1',
        'customer_name' => 'Alpha Tenant',
    ]);
    $betaInvoice = invoiceListInvoice($beta, [
        'invoice_number' => 'INV-BETA-1',
        'customer_name' => 'Beta Tenant',
    ]);

    $this->actingAs($user)
        ->get(route('invoices.index', ['q' => 'INV-ALPHA-1']))
        ->assertSuccessful()
        ->assertSee($alphaInvoice->invoice_number, false)
        ->assertDontSee($betaInvoice->invoice_number, false);

    $this->actingAs($user)
        ->get(route('invoices.index', ['entity_id' => $beta->id]))
        ->assertSuccessful()
        ->assertSee($betaInvoice->invoice_number, false)
        ->assertDontSee($alphaInvoice->invoice_number, false);
});

it('returns from invoice show to the portfolio list with the same filters', function () {
    $user = User::factory()->create();
    $entity = invoiceListEntity();
    $invoice = invoiceListInvoice($entity, [
        'invoice_number' => 'INV-RETURN-1',
    ]);

    $this->actingAs($user)
        ->get(route('invoices.index', ['receivable' => 1]))
        ->assertSuccessful()
        ->assertSee('return_to=portfolio', false)
        ->assertSee('receivable=1', false);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.show', [
            $entity,
            $invoice,
            'return_to' => 'portfolio',
            'receivable' => 1,
        ]))
        ->assertSuccessful()
        ->assertSee(route('invoices.index', ['receivable' => 1]), false);
});

it('lists a mixed current-month invoice that billed rent without Rent in the reference', function () {
    Carbon::setTestNow('2026-12-15');
    $user = User::factory()->create();
    $entity = invoiceListEntity();
    $asset = Asset::create([
        'business_entity_id' => $entity->id,
        'asset_type' => 'House Rented',
        'name' => '12 Example Street',
        'acquisition_date' => '2025-01-01',
        'acquisition_cost' => 500000,
        'current_value' => 520000,
        'status' => 'Active',
    ]);
    $tenant = Tenant::create([
        'asset_id' => $asset->id,
        'name' => 'Lease Tenant',
        'email' => 'tenant@example.test',
    ]);
    $lease = Lease::create([
        'asset_id' => $asset->id,
        'tenant_id' => $tenant->id,
        'rental_amount' => 308,
        'payment_frequency' => 'Monthly',
        'start_date' => '2026-01-01',
    ]);
    $invoice = invoiceListInvoice($entity, [
        'invoice_number' => 'INV47-202612002',
        'asset_id' => $asset->id,
        'lease_id' => $lease->id,
        'reference' => 'December charges',
        'customer_name' => 'Lease Tenant',
        'issue_date' => '2026-12-01',
        'total_amount' => 500,
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 308,
        'line_total' => 308,
        'gst_rate' => 0,
        'account_code' => '4100',
    ]);

    $this->actingAs($user)
        ->get(route('business-entities.rent-invoices.index', $entity))
        ->assertSuccessful()
        ->assertSee('INV47-202612002', false)
        ->assertSee(route('business-entities.rent-invoices.preview', [$entity, $lease]), false);

    Carbon::setTestNow();
});

it('links to the lease when the tenant has no email', function () {
    $user = User::factory()->create();
    $entity = invoiceListEntity();
    $asset = Asset::create([
        'business_entity_id' => $entity->id,
        'asset_type' => 'House Rented',
        'name' => '12 Example Street',
        'acquisition_date' => '2025-01-01',
        'acquisition_cost' => 500000,
        'current_value' => 520000,
        'status' => 'Active',
    ]);
    $tenant = Tenant::create([
        'asset_id' => $asset->id,
        'name' => 'Lease Tenant',
        'email' => null,
    ]);
    $lease = Lease::create([
        'asset_id' => $asset->id,
        'tenant_id' => $tenant->id,
        'rental_amount' => 500,
        'payment_frequency' => 'Monthly',
        'start_date' => '2026-01-01',
    ]);
    $invoice = invoiceListInvoice($entity, [
        'asset_id' => $asset->id,
        'lease_id' => $lease->id,
        'customer_name' => 'Lease Tenant',
        'due_date' => now()->subDay()->toDateString(),
    ]);

    $leaseEditUrl = route('business-entities.assets.leases.edit', [$entity, $asset, $lease]);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.email', [$entity, $invoice]))
        ->assertSuccessful()
        ->assertSee('This tenant has no email on file.', false)
        ->assertSee($leaseEditUrl, false);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.show', [$entity, $invoice]))
        ->assertSuccessful()
        ->assertSee('Edit Lease', false)
        ->assertSee($leaseEditUrl, false);
});

it('lets the portfolio new invoice action pick an entity first', function () {
    $user = User::factory()->create();
    $entity = invoiceListEntity('Picker Trust');

    $this->actingAs($user)
        ->get(route('invoices.index'))
        ->assertSuccessful()
        ->assertSee(route('invoices.create'), false);

    $this->actingAs($user)
        ->get(route('invoices.create'))
        ->assertSuccessful()
        ->assertSee('Picker Trust', false)
        ->assertSee(route('business-entities.invoices.create', $entity), false);
});

it('uses remaining unpaid balance for asset outstanding totals', function () {
    $user = User::factory()->create();
    $entity = invoiceListEntity();
    $asset = Asset::create([
        'business_entity_id' => $entity->id,
        'asset_type' => 'House Rented',
        'name' => '12 Example Street',
        'acquisition_date' => '2025-01-01',
        'acquisition_cost' => 500000,
        'current_value' => 520000,
        'status' => 'Active',
    ]);
    invoiceListInvoice($entity, [
        'asset_id' => $asset->id,
        'status' => 'partial',
        'total_amount' => 220,
    ]);

    $this->actingAs($user)
        ->get(route('business-entities.assets.show', [$entity, $asset]))
        ->assertSuccessful()
        ->assertSee('Approved or partial, remaining balance', false)
        ->assertSee('$220.00', false);
});
