<?php

use App\Models\BusinessEntity;
use App\Models\Transaction;
use App\Models\TransactionLine;
use App\Models\User;
use App\Models\Vendor;
use App\Services\AgedPayablesReportService;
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
        ->assertDontSee('SKIP-1')
        ->assertSee('Show all vendors');

    $csv = $this->actingAs($user)
        ->get(route('financial-reports.aged-payables', ['vendor_id' => $vendor->id, 'format' => 'csv']))
        ->assertOk()
        ->streamedContent();

    expect($csv)->toContain('"Vendor filter","City West Water"')
        ->not->toContain('Other Supplier');

    $this->actingAs($user)
        ->get(route('financial-reports.aged-payables'))
        ->assertOk()
        ->assertSee('Other Supplier')
        ->assertDontSee('Show all vendors');
});

it('counts a split bill under each line vendor', function () {
    [$user, $entity, $vendor] = vendorActivityFixture();
    $other = Vendor::factory()->create(['name' => 'Council Rates']);

    $split = Transaction::create([
        'business_entity_id' => $entity->id,
        'date' => '2026-12-01',
        'amount' => 150,
        'description' => 'Split remittance',
        'transaction_type' => Transaction::TYPE_SPLIT,
        'payment_status' => 'unpaid',
        'due_date' => '2026-12-15',
        'invoice_number' => 'SPLIT-1',
    ]);
    TransactionLine::create([
        'transaction_id' => $split->id,
        'sort_order' => 1,
        'transaction_type' => 'other_expenses',
        'amount' => 90,
        'vendor_id' => $vendor->id,
        'vendor_name' => $vendor->name,
        'description' => 'Water',
    ]);
    TransactionLine::create([
        'transaction_id' => $split->id,
        'sort_order' => 2,
        'transaction_type' => 'other_expenses',
        'amount' => 60,
        'vendor_id' => $other->id,
        'vendor_name' => $other->name,
        'description' => 'Rates',
    ]);

    $this->actingAs($user)
        ->get(route('vendors.show', $vendor))
        ->assertOk()
        ->assertSee('$90.00')
        ->assertSee('SPLIT-1')
        ->assertDontSee('$150.00')
        ->assertDontSee('$60.00');

    $this->actingAs($user)
        ->get(route('vendors.index'))
        ->assertOk()
        ->assertSee('$90.00')
        ->assertSee('$60.00');

    $this->actingAs($user)
        ->get(route('financial-reports.aged-payables'))
        ->assertOk()
        ->assertSee('City West Water')
        ->assertSee('Council Rates')
        ->assertSee('$90.00')
        ->assertSee('$60.00')
        ->assertDontSee('No vendor');

    $this->actingAs($user)
        ->get(route('financial-reports.aged-payables', ['vendor_id' => $vendor->id]))
        ->assertOk()
        ->assertSee('SPLIT-1')
        ->assertSee('$90.00')
        ->assertDontSee('Council Rates')
        ->assertDontSee('$60.00');

    $report = app(AgedPayablesReportService::class)->report([$entity->id]);

    expect($report['totals']['total'])->toBe(150.0)
        ->and($report['totals']['bill_count'])->toBe(1)
        ->and(collect($report['rows'])->pluck('bill_count')->all())->toBe([1, 1]);
});
