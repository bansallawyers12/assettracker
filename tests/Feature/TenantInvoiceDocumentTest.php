<?php

use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\EntityPerson;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Lease;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RentInvoiceService;
use Carbon\Carbon;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @return array{0: User, 1: BusinessEntity, 2: Asset, 3: Lease, 4: Invoice}
 */
function tenantInvoiceDocumentFixture(array $entityOverrides = [], array $invoiceOverrides = [], array $assetOverrides = []): array
{
    $user = User::factory()->create();
    $entity = BusinessEntity::create(array_merge([
        'legal_name' => 'Stockmans Owner Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street, Pakenham VIC 3810',
        'registered_email' => 'owner@example.test',
        'phone_number' => '0400111222',
        'abn' => '51824753556',
        'gst_registered' => true,
    ], $entityOverrides));
    $asset = Asset::create(array_merge([
        'business_entity_id' => $entity->id,
        'asset_type' => 'House Rented',
        'name' => '40 Stockmans Circuit, Pakenham',
        'address' => '40 STOCKMANS CIRCUIT PAKENHAM VIC 3810',
        'acquisition_date' => '2025-01-01',
        'acquisition_cost' => 500000,
        'current_value' => 520000,
        'status' => 'Active',
    ], $assetOverrides));
    $tenant = Tenant::create([
        'asset_id' => $asset->id,
        'name' => 'Riley Tenant',
        'email' => 'riley@example.test',
    ]);
    $lease = Lease::create([
        'asset_id' => $asset->id,
        'tenant_id' => $tenant->id,
        'rental_amount' => 2740,
        'payment_frequency' => 'Monthly',
        'gst_applicable' => false,
        'start_date' => '2026-01-01',
    ]);
    $invoice = Invoice::create(array_merge([
        'business_entity_id' => $entity->id,
        'asset_id' => $asset->id,
        'lease_id' => $lease->id,
        'invoice_number' => 'INV'.$entity->id.'-202611001',
        'issue_date' => '2026-11-26',
        'due_date' => '2026-12-03',
        'customer_name' => 'Riley Tenant',
        'reference' => 'Rent for 40 Stockmans Circuit, Pakenham',
        'subtotal' => 2740,
        'gst_amount' => 0,
        'total_amount' => 2740,
        'currency' => 'AUD',
        'status' => 'approved',
        'is_posted' => true,
        'gst_basis' => 'none',
    ], $invoiceOverrides));
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Rent for 40 Stockmans Circuit, Pakenham — 01/11/2026 to 30/11/2026',
        'quantity' => 1,
        'unit_price' => 2740,
        'line_total' => 2740,
        'gst_rate' => 0,
        'account_code' => '4100',
    ]);

    return [$user, $entity, $asset, $lease, $invoice->fresh(['lines', 'lease', 'asset'])];
}

it('prints a residential rent invoice without tax-invoice internals', function () {
    [$user, $entity, , , $invoice] = tenantInvoiceDocumentFixture();

    $this->actingAs($user)
        ->get(route('business-entities.invoices.download', [$entity, $invoice]))
        ->assertSuccessful()
        ->assertSee('Rental invoice', false)
        ->assertDontSee('Tax invoice', false)
        ->assertSee('$2,740.00', false)
        ->assertSee('01/11/2026 to 30/11/2026', false)
        ->assertSee('40 Stockmans Cct, Pakenham, VIC 3810', false)
        ->assertDontSee('0400111222', false)
        ->assertDontSee('Printed', false)
        ->assertDontSee('Asset Tracker', false)
        ->assertDontSee('Assettracker', false)
        ->assertDontSee('4100', false)
        ->assertDontSee('Approved', false)
        ->assertDontSee('GST on Income', false)
        ->assertDontSee('GST on Expenses', false)
        ->assertDontSee('>GST</th>', false)
        ->assertDontSee('>Account</th>', false);
});

it('keeps tax invoice labelling when GST is charged', function () {
    [$user, $entity, , $lease, $invoice] = tenantInvoiceDocumentFixture([], [
        'subtotal' => 1000,
        'gst_amount' => 100,
        'total_amount' => 1100,
        'gst_basis' => 'inclusive',
    ]);
    $lease->update(['gst_applicable' => true]);
    $invoice->lines()->update([
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0.10,
    ]);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.download', [$entity, $invoice->fresh(['lines', 'lease', 'asset'])]))
        ->assertSuccessful()
        ->assertSee('Tax invoice', false)
        ->assertSee('GST', false)
        ->assertSee('10%', false)
        ->assertSee('Price (incl. GST)', false)
        ->assertSee('Amount (incl. GST)', false)
        ->assertSee('$1,100.00', false)
        ->assertDontSee('GST 10% On Income', false)
        ->assertDontSee('GST on Income', false);
});

it('prints the corporate trustee as the seller on a trust invoice', function () {
    [$user, $entity, , , $invoice] = tenantInvoiceDocumentFixture([
        'legal_name' => 'SK Bansal Family Trust',
        'entity_type' => 'Trust',
    ]);
    $trustee = BusinessEntity::create([
        'legal_name' => '278 Collins St Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '8/278 Collins Street, Melbourne',
        'registered_email' => 'trustee@example.test',
        'phone_number' => '0400111222',
        'user_id' => $user->id,
    ]);
    EntityPerson::create([
        'business_entity_id' => $entity->id,
        'entity_trustee_id' => $trustee->id,
        'role' => 'Trustee',
        'role_status' => 'Active',
        'appointment_date' => '2024-01-01',
    ]);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.download', [$entity, $invoice]))
        ->assertSuccessful()
        ->assertSee('278 Collins St Pty Ltd as trustee for SK Bansal Family Trust', false)
        ->assertDontSee('<h1>SK Bansal Family Trust</h1>', false);
});

it('labels exclusive GST prices as excluding GST', function () {
    [$user, $entity, , $lease, $invoice] = tenantInvoiceDocumentFixture([], [
        'subtotal' => 1000,
        'gst_amount' => 100,
        'total_amount' => 1100,
        'gst_basis' => 'exclusive',
    ]);
    $lease->update(['gst_applicable' => true]);
    $invoice->lines()->update([
        'unit_price' => 1000,
        'line_total' => 1100,
        'gst_rate' => 0.10,
    ]);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.download', [$entity, $invoice->fresh(['lines', 'lease', 'asset'])]))
        ->assertSuccessful()
        ->assertSee('Price (excl. GST)', false)
        ->assertSee('Amount (incl. GST)', false)
        ->assertSee('$1,000.00', false)
        ->assertSee('$1,100.00', false);
});

it('rejects landlord fee deductions on a lease invoice', function () {
    $this->seed(ChartOfAccountSeeder::class);
    [$user, $entity, $asset, $lease] = tenantInvoiceDocumentFixture();
    ChartOfAccount::query()->where('account_code', '4100')->firstOrFail();

    $this->actingAs($user)
        ->post(route('business-entities.invoices.store', $entity), [
            'invoice_number' => 'INV'.$entity->id.'-202611099',
            'issue_date' => '2026-11-26',
            'due_date' => '2026-12-03',
            'asset_id' => $asset->id,
            'lease_id' => $lease->id,
            'customer_name' => 'Riley Tenant',
            'gst_basis' => 'none',
            'gst_percent' => 0,
            'lines' => [
                [
                    'description' => 'Rent',
                    'quantity' => 1,
                    'unit_price' => 2740,
                    'account_code' => '4100',
                ],
                [
                    'description' => 'Management Fees',
                    'quantity' => 1,
                    'unit_price' => -120.55,
                    'account_code' => '5110',
                ],
            ],
        ])
        ->assertSessionHasErrors('lines.1.unit_price');

    expect(Invoice::query()->where('invoice_number', 'INV'.$entity->id.'-202611099')->exists())->toBeFalse();
});

it('generates a gst-free residential rent invoice for the full rent and period', function () {
    [, $entity, $asset, $lease] = tenantInvoiceDocumentFixture();
    Invoice::query()->where('lease_id', $lease->id)->delete();

    $result = app(RentInvoiceService::class)->generateRentInvoiceForLease($lease->fresh(['asset', 'tenant']), Carbon::parse('2026-11-01'));

    expect($result['success'])->toBeTrue();

    $invoice = Invoice::query()->where('lease_id', $lease->id)->first();

    expect($invoice)->not->toBeNull()
        ->and($invoice->gst_basis)->toBe('none')
        ->and((float) $invoice->total_amount)->toBe(2740.0)
        ->and((float) $invoice->gst_amount)->toBe(0.0)
        ->and($invoice->lines)->toHaveCount(1)
        ->and($invoice->lines->first()->description)->toContain('01/11/2026 to 30/11/2026')
        ->and($invoice->lines->first()->account_code)->toBe('4100')
        ->and($asset->defaultLeaseGstApplicable())->toBeFalse();
});
