<?php

use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Services\FinancialReportService;
use App\Support\ProfitLossMonthColumns;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function profitLossByMonthEntity(): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => 'Monthly Profit Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'monthly-pl@example.test',
        'phone_number' => '0400000000',
    ]);
}

function profitLossByMonthBank(BusinessEntity $entity): BankAccount
{
    return BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '12345678',
        'account_name' => 'Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ]);
}

it('splits a period into clipped calendar months', function () {
    $columns = ProfitLossMonthColumns::forPeriod('2026-07-15', '2026-08-10');

    expect($columns)->toHaveCount(2)
        ->and($columns[0]['key'])->toBe('2026-07')
        ->and($columns[0]['start_date'])->toBe('2026-07-15')
        ->and($columns[0]['end_date'])->toBe('2026-07-31')
        ->and($columns[1]['key'])->toBe('2026-08')
        ->and($columns[1]['start_date'])->toBe('2026-08-01')
        ->and($columns[1]['end_date'])->toBe('2026-08-10')
        ->and(ProfitLossMonthColumns::exceedsLimit(ProfitLossMonthColumns::forPeriod('2025-07-01', '2026-07-31')))->toBeTrue();
});

it('shows profit and loss amounts by month plus a total', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = profitLossByMonthEntity();
    $bank = profitLossByMonthBank($entity);

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-07-10',
        'paid_at' => '2026-07-10',
        'amount' => 1000,
        'description' => 'July rent',
        'transaction_type' => 'rental_income',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_status' => 'gst_free',
    ]);
    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-08-12',
        'paid_at' => '2026-08-12',
        'amount' => 400,
        'description' => 'August rent',
        'transaction_type' => 'rental_income',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_status' => 'gst_free',
    ]);
    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-08-20',
        'paid_at' => '2026-08-20',
        'amount' => 50,
        'description' => 'August water',
        'transaction_type' => 'water_service_expenses',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_status' => 'gst_free',
    ]);

    $monthColumns = ProfitLossMonthColumns::forPeriod('2026-07-01', '2026-08-31');
    $report = app(FinancialReportService::class)->generateProfitLossByMonth(
        $entity->id,
        '2026-07-01',
        '2026-08-31',
        $monthColumns
    );

    $rent = collect($report['income']['by_category'])->flatMap(fn ($group) => $group['accounts'])
        ->first(fn ($row) => $row['account']->account_code === '4100');
    $water = collect($report['expenses']['by_category'])->flatMap(fn ($group) => $group['accounts'])
        ->first(fn ($row) => $row['account']->account_code === '5100');

    expect($rent)->not->toBeNull()
        ->and($rent['month_balances']['2026-07'])->toEqual(-1000.0)
        ->and($rent['month_balances']['2026-08'])->toEqual(-400.0)
        ->and($rent['balance'])->toEqual(-1400.0)
        ->and($water['month_balances']['2026-07'])->toEqual(0.0)
        ->and($water['month_balances']['2026-08'])->toEqual(50.0)
        ->and($report['month_net_profits']['2026-07'])->toEqual(1000.0)
        ->and($report['month_net_profits']['2026-08'])->toEqual(350.0)
        ->and($report['net_profit'])->toEqual(1350.0);

    $rentAccount = ChartOfAccount::query()->where('account_code', '4100')->firstOrFail();

    $this->actingAs($user)
        ->get(route('financial-reports.profit-loss', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'start_date' => '2026-07-01',
            'end_date' => '2026-08-31',
            'columns' => 'month',
        ]))
        ->assertOk()
        ->assertSee('By month')
        ->assertSee('Jul 2026')
        ->assertSee('Aug 2026')
        ->assertSee('1,000.00')
        ->assertSee('400.00')
        ->assertSee('1,400.00')
        ->assertSee('account_ids%5B0%5D='.$rentAccount->id, false)
        ->assertSee('start_date=2026-07-01', false)
        ->assertSee('end_date=2026-07-31', false);

    $csv = $this->actingAs($user)
        ->get(route('financial-reports.profit-loss', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'start_date' => '2026-07-01',
            'end_date' => '2026-08-31',
            'columns' => 'month',
            'format' => 'csv',
        ]));

    $csv->assertOk();
    expect($csv->streamedContent())
        ->toContain('By month')
        ->toContain('Jul 2026')
        ->toContain('Aug 2026')
        ->toContain('Total');
});

it('includes month-end journals in the matching month column', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $entity = profitLossByMonthEntity();
    $bank = profitLossByMonthBank($entity);

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-08-31',
        'paid_at' => '2026-08-31',
        'amount' => 75,
        'description' => 'Month-end water',
        'transaction_type' => 'water_service_expenses',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_status' => 'gst_free',
    ]);

    $monthColumns = ProfitLossMonthColumns::forPeriod('2026-07-01', '2026-08-31');
    $report = app(FinancialReportService::class)->generateProfitLossByMonth(
        $entity->id,
        '2026-07-01',
        '2026-08-31',
        $monthColumns
    );

    $water = collect($report['expenses']['by_category'])->flatMap(fn ($group) => $group['accounts'])
        ->first(fn ($row) => $row['account']->account_code === '5100');

    expect($water)->not->toBeNull()
        ->and($water['month_balances']['2026-08'])->toEqual(75.0)
        ->and($water['balance'])->toEqual(75.0)
        ->and($report['month_net_profits']['2026-08'])->toEqual(-75.0);
});

it('keeps the period total when the range is longer than 12 months', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = profitLossByMonthEntity();

    $this->actingAs($user)
        ->get(route('financial-reports.profit-loss', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'start_date' => '2025-07-01',
            'end_date' => '2026-07-31',
            'columns' => 'month',
        ]))
        ->assertOk()
        ->assertSee('Month columns are available for ranges of up to 12 months')
        ->assertDontSee('>Jul 2025</th>', false);
});
