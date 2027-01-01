<?php

use App\Models\BusinessEntity;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @return array{User, BusinessEntity, Vendor}
 */
function vendorActivityFixture(): array
{
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Vendor Activity Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'vendor-activity@example.test',
        'phone_number' => '0400000199',
        'user_id' => $user->id,
    ]);
    $vendor = Vendor::factory()->create(['name' => 'City West Water']);

    return [$user, $entity, $vendor];
}

function vendorActivityBill(BusinessEntity $entity, Vendor $vendor, array $overrides = []): Transaction
{
    return Transaction::create(array_merge([
        'business_entity_id' => $entity->id,
        'vendor_id' => $vendor->id,
        'vendor_name' => $vendor->name,
        'date' => '2026-12-01',
        'amount' => 110,
        'description' => 'Water bill',
        'transaction_type' => 'other_expenses',
        'payment_status' => 'unpaid',
        'due_date' => '2026-12-15',
        'invoice_number' => 'WATER-1',
    ], $overrides));
}

it('shows unpaid bills paid bills and you owe on the vendor page', function () {
    [$user, $entity, $vendor] = vendorActivityFixture();
    vendorActivityBill($entity, $vendor, [
        'invoice_number' => 'UNPAID-1',
        'amount' => 240,
        'payment_status' => 'unpaid',
    ]);
    vendorActivityBill($entity, $vendor, [
        'invoice_number' => 'PAID-1',
        'amount' => 80,
        'payment_status' => 'paid',
        'paid_at' => '2026-12-10',
        'description' => 'Paid water bill',
    ]);
    vendorActivityBill($entity, $vendor, [
        'invoice_number' => 'DRAFT-1',
        'amount' => 50,
        'payment_status' => 'draft',
        'description' => 'Draft water bill',
    ]);

    $this->actingAs($user)
        ->get(route('vendors.show', $vendor))
        ->assertOk()
        ->assertSee('City West Water')
        ->assertSee('You owe')
        ->assertSee('$240.00')
        ->assertSee('UNPAID-1')
        ->assertSee('PAID-1')
        ->assertDontSee('DRAFT-1')
        ->assertSee('Aged payables')
        ->assertSee('vendor_id='.$vendor->id, false);
});

it('shows you owe on the vendor list', function () {
    [$user, $entity, $vendor] = vendorActivityFixture();
    vendorActivityBill($entity, $vendor, ['amount' => 175]);

    $this->actingAs($user)
        ->get(route('vendors.index'))
        ->assertOk()
        ->assertSee('You owe')
        ->assertSee('$175.00')
        ->assertSee(route('vendors.show', $vendor), false);
});

it('filters aged payables to one vendor', function () {
    [$user, $entity, $vendor] = vendorActivityFixture();
    $other = Vendor::factory()->create(['name' => 'Other Supplier']);

    vendorActivityBill($entity, $vendor, [
        'invoice_number' => 'KEEP-1',
        'amount' => 90,
    ]);
    vendorActivityBill($entity, $other, [
        'invoice_number' => 'SKIP-1',
        'amount' => 40,
        'vendor_name' => $other->name,
    ]);

    $this->actingAs($user)
        ->get(route('financial-reports.aged-payables', ['vendor_id' => $vendor->id]))
        ->assertOk()
        ->assertSee('City West Water')
        ->assertSee('KEEP-1')
        ->assertDontSee('Other Supplier')
        ->assertDontSee('SKIP-1');
});
