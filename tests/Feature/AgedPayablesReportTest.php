<?php

use App\Models\BusinessEntity;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Vendor;
use App\Services\AgedPayablesReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function agedPayablesEntity(string $name = 'Aged Payables Trust'): BusinessEntity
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

function agedPayablesBill(BusinessEntity $entity, array $overrides = []): Transaction
{
    return Transaction::create(array_merge([
        'business_entity_id' => $entity->id,
        'date' => '2026-12-01',
        'amount' => 100,
        'description' => 'Supplier bill',
        'transaction_type' => 'other_expenses',
        'payment_status' => 'unpaid',
        'due_date' => '2026-12-31',
        'vendor_name' => 'City West Water',
    ], $overrides));
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-31 10:00:00', 'Australia/Melbourne'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('groups unpaid bills by vendor and ages amounts by due date', function () {
    $entity = agedPayablesEntity();
    $water = Vendor::create(['name' => 'City West Water']);

    agedPayablesBill($entity, [
        'vendor_id' => $water->id,
        'vendor_name' => 'City West Water',
        'invoice_number' => 'WATER-1',
        'due_date' => '2026-12-31',
        'amount' => 240,
    ]);
    agedPayablesBill($entity, [
        'vendor_name' => 'ABC Insurance',
        'invoice_number' => 'INS-1',
        'due_date' => '2026-12-01',
        'amount' => 1850,
        'transaction_type' => 'other_expenses',
    ]);
    agedPayablesBill($entity, [
        'vendor_name' => 'Council rates',
        'invoice_number' => 'RATES-1',
        'due_date' => '2026-09-01',
        'amount' => 620,
        'transaction_type' => 'valuation_and_rates',
    ]);
    agedPayablesBill($entity, [
        'vendor_name' => 'Draft Vendor',
        'payment_status' => 'draft',
        'amount' => 99,
    ]);
    agedPayablesBill($entity, [
        'vendor_name' => 'Paid Vendor',
        'payment_status' => 'paid',
        'paid_at' => '2026-12-20',
        'amount' => 50,
    ]);
    agedPayablesBill($entity, [
        'vendor_name' => 'Unpaid Income',
        'transaction_type' => 'other_income',
        'amount' => 75,
    ]);

    $report = app(AgedPayablesReportService::class)->report([(int) $entity->id]);

    expect($report['rows'])->toHaveCount(3)
        ->and($report['totals']['current'])->toBe(240.0)
        ->and($report['totals']['days_1_30'])->toBe(1850.0)
        ->and($report['totals']['older'])->toBe(620.0)
        ->and($report['totals']['total'])->toBe(2710.0)
        ->and(collect($report['rows'])->pluck('name')->all())->toBe(['ABC Insurance', 'City West Water', 'Council rates']);

    $waterRow = collect($report['rows'])->firstWhere('name', 'City West Water');
    expect($waterRow['bill_count'])->toBe(1)
        ->and($waterRow['current'])->toBe(240.0);
});

it('shows the aged payables report and csv for the selected entity', function () {
    $user = User::factory()->create();
    $kept = agedPayablesEntity('Kept Payables Trust');
    $other = agedPayablesEntity('Other Payables Trust');

    agedPayablesBill($kept, [
        'vendor_name' => 'Kept Vendor',
        'invoice_number' => 'KEPT-1',
        'due_date' => '2026-12-20',
        'amount' => 110,
    ]);
    agedPayablesBill($other, [
        'vendor_name' => 'Other Vendor',
        'invoice_number' => 'OTHER-1',
        'due_date' => '2026-12-20',
        'amount' => 90,
    ]);

    $this->actingAs($user)
        ->get(route('financial-reports.aged-payables', [
            'scope' => 'selected',
            'entity_ids' => [$kept->id],
        ]))
        ->assertSuccessful()
        ->assertSee('Aged payables', false)
        ->assertSee('Kept Vendor', false)
        ->assertSee('KEPT-1', false)
        ->assertDontSee('Other Vendor', false)
        ->assertSee('Export CSV', false);

    $csv = $this->actingAs($user)
        ->get(route('financial-reports.aged-payables', [
            'scope' => 'selected',
            'entity_ids' => [$kept->id],
            'format' => 'csv',
        ]));

    $csv->assertSuccessful()
        ->assertHeader('content-type', 'text/csv; charset=UTF-8');

    expect($csv->streamedContent())
        ->toContain('Aged payables')
        ->toContain('Kept Vendor')
        ->not->toContain('Other Vendor');
});

it('links to aged payables from bills, reports, and the dashboard', function () {
    $user = User::factory()->create();
    agedPayablesEntity();

    $this->actingAs($user)
        ->get(route('bills-tasks.index'))
        ->assertSuccessful()
        ->assertSee('Aged payables', false)
        ->assertSee('/financial-reports/aged-payables', false);

    $this->actingAs($user)
        ->get(route('financial-reports.index'))
        ->assertSuccessful()
        ->assertSee('Aged payables', false);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSee('Aged payables', false);
});
