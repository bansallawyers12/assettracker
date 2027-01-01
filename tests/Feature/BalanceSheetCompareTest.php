<?php

use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\Transaction;
use App\Models\User;
use App\Support\ComparativeFinancialReport;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('shifts a balance sheet as-of date back one month without overflowing', function () {
    expect(ComparativeFinancialReport::priorMonthAsOf('2026-03-31'))->toBe('2026-02-28')
        ->and(ComparativeFinancialReport::priorMonthAsOf('2026-08-12'))->toBe('2026-07-12')
        ->and(ComparativeFinancialReport::priorAsOf('2026-08-12', ComparativeFinancialReport::COMPARE_PRIOR_MONTH))->toBe('2026-07-12')
        ->and(ComparativeFinancialReport::isEnabled(ComparativeFinancialReport::COMPARE_PRIOR_MONTH))->toBeTrue();
});

it('compares the balance sheet with the prior month', function () {
    $this->seed(ChartOfAccountSeeder::class);
    config(['security.headers.force_https' => false]);

    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Balance Compare Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'bs-compare@example.test',
        'phone_number' => '0400000000',
    ]);
    $bank = BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '12345678',
        'account_name' => 'Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ]);

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-07-15',
        'paid_at' => '2026-07-15',
        'amount' => 200,
        'description' => 'July rent',
        'transaction_type' => 'rental_income',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_status' => 'gst_free',
    ]);
    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-08-15',
        'paid_at' => '2026-08-15',
        'amount' => 50,
        'description' => 'August water',
        'transaction_type' => 'water_service_expenses',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_status' => 'gst_free',
    ]);

    $this->actingAs($user)
        ->get(route('financial-reports.balance-sheet', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'as_of_date' => '2026-08-31',
        ]))
        ->assertOk()
        ->assertSee('Prior month')
        ->assertSee('Prior year');

    $compared = $this->actingAs($user)
        ->get(route('financial-reports.balance-sheet', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'as_of_date' => '2026-08-31',
            'compare' => ComparativeFinancialReport::COMPARE_PRIOR_MONTH,
        ]));

    $compared->assertOk()
        ->assertSee('Prior month')
        ->assertSee('As at 31 Aug 2026')
        ->assertSee('As at 31 Jul 2026')
        ->assertSee('Movement');

    $csv = $this->actingAs($user)
        ->get(route('financial-reports.balance-sheet', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'as_of_date' => '2026-08-31',
            'compare' => ComparativeFinancialReport::COMPARE_PRIOR_MONTH,
            'format' => 'csv',
        ]));

    $csv->assertOk();
    expect($csv->streamedContent())
        ->toContain('As at 31 Jul 2026')
        ->toContain('Movement');
});
