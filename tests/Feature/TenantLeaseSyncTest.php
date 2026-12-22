<?php

use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\Lease;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantLeaseSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function tenantLeaseSyncFixture(array $tenantOverrides = []): array
{
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Tenant Lease Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Rent Street',
        'registered_email' => 'rent@example.test',
        'phone_number' => '0400000001',
    ]);
    $asset = Asset::create([
        'business_entity_id' => $entity->id,
        'asset_type' => 'House Rented',
        'name' => '1 bald Hill',
        'acquisition_date' => '2025-01-01',
        'acquisition_cost' => 400000,
        'current_value' => 420000,
        'status' => 'Active',
    ]);
    $tenant = Tenant::create(array_merge([
        'asset_id' => $asset->id,
        'name' => 'Tenant 1',
        'email' => 'tenant@example.test',
        'rent_amount' => 2000,
        'rent_frequency' => 'Monthly',
        'move_in_date' => '2026-03-19',
        'lease_expiry_date' => '2027-03-19',
    ], $tenantOverrides));

    return compact('user', 'entity', 'asset', 'tenant');
}

it('creates a lease from a tenant with rent and a move-in date', function () {
    ['asset' => $asset, 'tenant' => $tenant] = tenantLeaseSyncFixture();

    $lease = app(TenantLeaseSync::class)->sync($asset, $tenant);

    expect($lease)->not->toBeNull()
        ->and($lease->tenant_id)->toBe($tenant->id)
        ->and((float) $lease->rental_amount)->toBe(2000.0)
        ->and($lease->payment_frequency)->toBe('Monthly')
        ->and($lease->start_date->toDateString())->toBe('2026-03-19')
        ->and($lease->end_date->toDateString())->toBe('2027-03-19')
        ->and($lease->gst_applicable)->toBeFalse();
});

it('does not create a lease when the tenant has no rent amount or no move-in date', function () {
    ['asset' => $asset, 'tenant' => $noRent] = tenantLeaseSyncFixture(['rent_amount' => null]);
    $noMoveIn = Tenant::create([
        'asset_id' => $asset->id,
        'name' => 'No Move In',
        'rent_amount' => 1500,
        'rent_frequency' => 'Monthly',
        'move_in_date' => null,
    ]);

    $sync = app(TenantLeaseSync::class);

    expect($sync->sync($asset, $noRent))->toBeNull()
        ->and($sync->sync($asset, $noMoveIn))->toBeNull()
        ->and(Lease::query()->count())->toBe(0);
});

it('updates an existing lease from the tenant without changing gst', function () {
    ['asset' => $asset, 'tenant' => $tenant] = tenantLeaseSyncFixture();
    $lease = Lease::create([
        'asset_id' => $asset->id,
        'tenant_id' => $tenant->id,
        'rental_amount' => 1100,
        'payment_frequency' => 'Weekly',
        'gst_applicable' => false,
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'terms' => 'Keep these terms',
    ]);

    $updated = app(TenantLeaseSync::class)->sync($asset, $tenant->fresh());

    expect($updated->id)->toBe($lease->id)
        ->and((float) $updated->rental_amount)->toBe(2000.0)
        ->and($updated->payment_frequency)->toBe('Monthly')
        ->and($updated->start_date->toDateString())->toBe('2026-03-19')
        ->and($updated->end_date->toDateString())->toBe('2027-03-19')
        ->and($updated->gst_applicable)->toBeFalse()
        ->and($updated->terms)->toBe('Keep these terms');
});

it('creates a lease when a tenant is saved', function () {
    ['user' => $user, 'entity' => $entity, 'asset' => $asset] = tenantLeaseSyncFixture([
        'rent_amount' => null,
        'move_in_date' => null,
        'lease_expiry_date' => null,
    ]);

    $this->actingAs($user)
        ->post(route('business-entities.assets.tenants.store', [$entity, $asset]), [
            'name' => 'New Tenant',
            'email' => 'new@example.test',
            'rent_amount' => 1800,
            'rent_frequency' => 'Weekly',
            'move_in_date' => '2026-04-01',
            'lease_duration_value' => 12,
            'lease_duration_unit' => 'months',
        ])
        ->assertRedirect();

    $tenant = Tenant::query()->where('name', 'New Tenant')->first();
    $lease = Lease::query()->where('tenant_id', $tenant->id)->first();

    expect($lease)->not->toBeNull()
        ->and((float) $lease->rental_amount)->toBe(1800.0)
        ->and($lease->payment_frequency)->toBe('Weekly')
        ->and($lease->start_date->toDateString())->toBe('2026-04-01')
        ->and($lease->end_date->toDateString())->toBe('2027-04-01');
});

it('updates the lease when the tenant rent is changed', function () {
    ['user' => $user, 'entity' => $entity, 'asset' => $asset, 'tenant' => $tenant] = tenantLeaseSyncFixture();
    app(TenantLeaseSync::class)->sync($asset, $tenant);

    $this->actingAs($user)
        ->patch(route('business-entities.assets.tenants.update', [$entity, $asset, $tenant]), [
            'name' => 'Tenant 1',
            'email' => 'tenant@example.test',
            'rent_amount' => 2200,
            'rent_frequency' => 'Monthly',
            'move_in_date' => '2026-03-19',
            'lease_duration_value' => 12,
            'lease_duration_unit' => 'months',
        ])
        ->assertRedirect();

    $lease = Lease::query()->where('tenant_id', $tenant->id)->first();

    expect((float) $lease->rental_amount)->toBe(2200.0)
        ->and($lease->end_date->toDateString())->toBe('2027-03-19');
});

it('backfills a missing lease from an existing tenant', function () {
    tenantLeaseSyncFixture();

    $this->artisan('leases:sync-from-tenants')
        ->expectsOutput('Created 1 lease(s), updated 0, skipped 0.')
        ->assertSuccessful();

    expect(Lease::query()->count())->toBe(1)
        ->and((float) Lease::query()->first()->rental_amount)->toBe(2000.0);
});
