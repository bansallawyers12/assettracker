<?php

use App\Models\BusinessEntity;
use App\Models\Transaction;
use App\Models\TransactionLine;
use App\Models\User;
use App\Models\Vendor;
use App\Services\VendorSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @return array{User, BusinessEntity}
 */
function vendorExperienceFixture(): array
{
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Vendor Experience Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'vendor-experience@example.test',
        'phone_number' => '0400000199',
        'user_id' => $user->id,
    ]);

    return [$user, $entity];
}

function vendorExperienceTransaction(BusinessEntity $entity, array $overrides = []): Transaction
{
    return Transaction::create(array_merge([
        'business_entity_id' => $entity->id,
        'date' => '2026-08-15',
        'amount' => 110,
        'description' => 'ASIC Review Fee',
        'transaction_type' => 'other_expenses',
        'payment_status' => 'paid',
        'paid_at' => '2026-08-15',
    ], $overrides));
}

it('searches vendors by name and keeps the query on workspace refresh', function () {
    [$user] = vendorExperienceFixture();
    Vendor::factory()->create(['name' => 'ASIC']);
    Vendor::factory()->create(['name' => 'South East Water']);

    $this->actingAs($user)
        ->get(route('vendors.index', ['q' => 'ASIC']))
        ->assertOk()
        ->assertSee('ASIC')
        ->assertDontSee('South East Water')
        ->assertSee('data-vendors-search', false)
        ->assertSee('Refresh linked names');

    $workspace = $this->actingAs($user)
        ->getJson(route('vendors.workspace', ['q' => 'ASIC']));

    $workspace->assertOk();
    expect($workspace->json('list_html'))->toContain('ASIC')
        ->and($workspace->json('list_html'))->not->toContain('South East Water');
});

it('counts line-only vendor usage and links the count to all-dates transactions', function () {
    [$user, $entity] = vendorExperienceFixture();
    $vendor = Vendor::factory()->create(['name' => 'Split Supplier']);
    $transaction = vendorExperienceTransaction($entity, [
        'description' => 'Split purchase',
        'transaction_type' => Transaction::TYPE_SPLIT,
        'vendor_id' => null,
        'vendor_name' => null,
    ]);
    TransactionLine::create([
        'transaction_id' => $transaction->id,
        'sort_order' => 1,
        'transaction_type' => 'other_expenses',
        'amount' => 110,
        'vendor_id' => $vendor->id,
        'vendor_name' => $vendor->name,
        'description' => 'Split purchase',
    ]);

    expect(app(VendorSyncService::class)->linkedTransactionCount($vendor))->toBe(1);

    $this->actingAs($user)
        ->get(route('vendors.index'))
        ->assertOk()
        ->assertSee('vendor_id='.$vendor->id, false)
        ->assertSee('all_dates=1', false);
});

it('filters the transactions list by vendor id including line vendors', function () {
    $this->travelTo('2026-12-22');
    [$user, $entity] = vendorExperienceFixture();
    $vendor = Vendor::factory()->create(['name' => 'Line Vendor']);
    $other = Vendor::factory()->create(['name' => 'Other Vendor']);

    vendorExperienceTransaction($entity, [
        'description' => 'Header vendor row',
        'vendor_id' => $vendor->id,
        'vendor_name' => $vendor->name,
    ]);
    $split = vendorExperienceTransaction($entity, [
        'description' => 'Line vendor row',
        'transaction_type' => Transaction::TYPE_SPLIT,
    ]);
    TransactionLine::create([
        'transaction_id' => $split->id,
        'sort_order' => 1,
        'transaction_type' => 'other_expenses',
        'amount' => 40,
        'vendor_id' => $vendor->id,
        'vendor_name' => $vendor->name,
    ]);
    vendorExperienceTransaction($entity, [
        'description' => 'Unrelated vendor row',
        'vendor_id' => $other->id,
        'vendor_name' => $other->name,
    ]);

    $this->actingAs($user)
        ->get(route('transactions.index', ['vendor_id' => $vendor->id, 'all_dates' => 1]))
        ->assertOk()
        ->assertSee('Header vendor row')
        ->assertSee('Line vendor row')
        ->assertDontSee('Unrelated vendor row')
        ->assertSee('name="vendor_id"', false);
});

it('blocks deleting a vendor that still has linked transactions', function () {
    [$user, $entity] = vendorExperienceFixture();
    $vendor = Vendor::factory()->create(['name' => 'Used Vendor']);
    vendorExperienceTransaction($entity, [
        'vendor_id' => $vendor->id,
        'vendor_name' => $vendor->name,
    ]);

    $this->actingAs($user)
        ->deleteJson(route('vendors.destroy', $vendor))
        ->assertStatus(422);

    expect(Vendor::query()->whereKey($vendor->id)->exists())->toBeTrue();

    $unused = Vendor::factory()->create(['name' => 'Unused Vendor']);

    $this->actingAs($user)
        ->deleteJson(route('vendors.destroy', $unused))
        ->assertOk();

    expect(Vendor::query()->whereKey($unused->id)->exists())->toBeFalse();
});

it('syncs renamed vendor names onto transactions and lines', function () {
    [$user, $entity] = vendorExperienceFixture();
    $vendor = Vendor::factory()->create(['name' => 'Old Name']);
    $transaction = vendorExperienceTransaction($entity, [
        'vendor_id' => $vendor->id,
        'vendor_name' => 'Old Name',
        'transaction_type' => Transaction::TYPE_SPLIT,
    ]);
    $line = TransactionLine::create([
        'transaction_id' => $transaction->id,
        'sort_order' => 1,
        'transaction_type' => 'other_expenses',
        'amount' => 110,
        'vendor_id' => $vendor->id,
        'vendor_name' => 'Old Name',
    ]);

    $this->actingAs($user)
        ->putJson(route('vendors.update', $vendor), [
            'name' => 'New Name',
        ])
        ->assertOk();

    expect($transaction->fresh()->vendor_name)->toBe('New Name')
        ->and($line->fresh()->vendor_name)->toBe('New Name');
});

it('stores a valid abn as digits and rejects an invalid abn', function () {
    [$user] = vendorExperienceFixture();

    $this->actingAs($user)
        ->postJson(route('vendors.store'), [
            'name' => 'Cardinia',
            'abn' => '32 210 906 807',
        ])
        ->assertOk();

    expect(Vendor::query()->where('name', 'Cardinia')->value('abn'))->toBe('32210906807');

    $this->actingAs($user)
        ->postJson(route('vendors.store'), [
            'name' => 'Bad ABN Co',
            'abn' => '123',
        ])
        ->assertStatus(422);
});

it('merges one vendor into another and moves linked records', function () {
    [$user, $entity] = vendorExperienceFixture();
    $source = Vendor::factory()->create(['name' => 'State Revenue Office VIC']);
    $target = Vendor::factory()->create(['name' => 'State Revenue Office Victoria']);
    $transaction = vendorExperienceTransaction($entity, [
        'vendor_id' => $source->id,
        'vendor_name' => $source->name,
        'description' => 'Land tax',
    ]);

    $this->actingAs($user)
        ->postJson(route('vendors.merge', $source), [
            'target_vendor_id' => $target->id,
        ])
        ->assertOk();

    expect(Vendor::query()->whereKey($source->id)->exists())->toBeFalse()
        ->and($transaction->fresh()->vendor_id)->toBe($target->id)
        ->and($transaction->fresh()->vendor_name)->toBe('State Revenue Office Victoria');
});

it('prevents viewers from mutating vendors', function () {
    $viewer = User::factory()->viewer()->create();
    $vendor = Vendor::factory()->create(['name' => 'Viewer Vendor']);

    $this->actingAs($viewer)
        ->get(route('vendors.index'))
        ->assertOk();

    $this->actingAs($viewer)
        ->postJson(route('vendors.store'), ['name' => 'Nope'])
        ->assertForbidden();

    $this->actingAs($viewer)
        ->deleteJson(route('vendors.destroy', $vendor))
        ->assertForbidden();
});
