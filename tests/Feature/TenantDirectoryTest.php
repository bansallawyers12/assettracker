<?php

use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Tenant;
use App\Models\User;
use App\Support\WorkingEntityScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @return array{User, BusinessEntity, Asset, Tenant, Lease}
 */
function tenantDirectoryFixture(string $tenantName = 'Alex Tenant', string $assetName = 'Harbour House'): array
{
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Tenant Directory Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'tenant-directory@example.test',
        'phone_number' => '0400000000',
        'user_id' => $user->id,
    ]);
    $asset = Asset::create([
        'business_entity_id' => $entity->id,
        'asset_type' => 'House Rented',
        'name' => $assetName,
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
    $lease = Lease::create([
        'asset_id' => $asset->id,
        'tenant_id' => $tenant->id,
        'rental_amount' => 1100,
        'payment_frequency' => 'Monthly',
        'start_date' => '2026-01-01',
    ]);

    return [$user, $entity, $asset, $tenant, $lease];
}

it('lists tenants across properties with search and remaining invoices', function () {
    [$user, $entity, $asset, $tenant, $lease] = tenantDirectoryFixture();
    Tenant::create([
        'asset_id' => $asset->id,
        'name' => 'Other Renter',
        'email' => 'other.renter@example.test',
    ]);

    Invoice::create([
        'business_entity_id' => $entity->id,
        'lease_id' => $lease->id,
        'asset_id' => $asset->id,
        'invoice_number' => 'INV-TENANT-1',
        'issue_date' => '2026-12-01',
        'due_date' => '2026-12-08',
        'customer_name' => $tenant->name,
        'currency' => 'AUD',
        'status' => 'approved',
        'is_posted' => true,
        'gst_basis' => 'none',
        'subtotal' => 220,
        'gst_amount' => 0,
        'total_amount' => 220,
    ]);

    $this->actingAs($user)
        ->get(route('tenants.index'))
        ->assertOk()
        ->assertSee('Alex Tenant')
        ->assertSee('Other Renter')
        ->assertSee('Harbour House')
        ->assertSee('They owe')
        ->assertSee('$220.00')
        ->assertSee('#tab_tenants', false);

    $this->actingAs($user)
        ->get(route('tenants.index', ['q' => 'Harbour']))
        ->assertOk()
        ->assertSee('Alex Tenant')
        ->assertSee('Other Renter');

    $this->actingAs($user)
        ->get(route('tenants.index', ['q' => 'Alex']))
        ->assertOk()
        ->assertSee('Alex Tenant')
        ->assertDontSee('Other Renter');
});

it('filters the tenant directory by the working entity', function () {
    [$user, $entity] = tenantDirectoryFixture('Alpha Tenant', 'Alpha House');

    $other = BusinessEntity::create([
        'legal_name' => 'Other Directory Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '2 Test Street',
        'registered_email' => 'other-directory@example.test',
        'phone_number' => '0400000001',
        'user_id' => $user->id,
    ]);
    $otherAsset = Asset::create([
        'business_entity_id' => $other->id,
        'asset_type' => 'House Rented',
        'name' => 'Beta House',
        'acquisition_date' => '2025-01-01',
        'acquisition_cost' => 300000,
        'current_value' => 310000,
        'status' => 'Active',
    ]);
    Tenant::create([
        'asset_id' => $otherAsset->id,
        'name' => 'Beta Tenant',
        'email' => 'beta.tenant@example.test',
    ]);

    $this->actingAs($user)
        ->withSession([WorkingEntityScope::SESSION_KEY => $entity->id])
        ->get(route('tenants.index'))
        ->assertOk()
        ->assertSee('Alpha Tenant')
        ->assertDontSee('Beta Tenant');
});

it('finds tenants by lease rent and lease terms', function (string $search) {
    [$user, , $asset, , $lease] = tenantDirectoryFixture();
    $lease->update(['terms' => 'Includes two parking bays']);
    Tenant::create(['asset_id' => $asset->id, 'name' => 'Other Renter']);

    $this->actingAs($user)
        ->get(route('tenants.index', ['q' => $search]))
        ->assertOk()
        ->assertSee('Alex Tenant')
        ->assertDontSee('Other Renter');
})->with(['1100', '$1,100.00', 'parking bays', 'monthly']);

it('labels a tenant as moved out only after the move out date', function () {
    [$user, , , $tenant] = tenantDirectoryFixture();

    $tenant->update(['move_out_date' => today()->addMonth()]);
    $this->actingAs($user)->get(route('tenants.index'))->assertOk()->assertDontSee('Moved out');

    $tenant->update(['move_out_date' => today()->subDay()]);
    $this->actingAs($user)->get(route('tenants.index'))->assertOk()->assertSee('Moved out');
});

it('shows the current lease rather than one that has not started', function () {
    [$user, , $asset, $tenant, $lease] = tenantDirectoryFixture();
    $lease->update(['start_date' => today()->subYear()]);
    Lease::create([
        'asset_id' => $asset->id,
        'tenant_id' => $tenant->id,
        'rental_amount' => 1350,
        'payment_frequency' => 'Monthly',
        'start_date' => today()->addMonth(),
    ]);

    $this->actingAs($user)
        ->get(route('tenants.index'))
        ->assertOk()
        ->assertSee('$1,100.00')
        ->assertDontSee('$1,350.00');
});

it('requires sign in for the tenant directory', function () {
    $this->get(route('tenants.index'))->assertRedirect(route('login'));
});
