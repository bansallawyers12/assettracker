<?php

use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Services\DashboardOverviewService;
use App\Services\FinancialReportService;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function groupedBalancesEntity(): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => 'Grouped Balances Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'grouped-balances@example.test',
        'phone_number' => '0400000000',
    ]);
}

function groupedBalancesBank(BusinessEntity $entity): BankAccount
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

function groupedBalancesPaidRent(BusinessEntity $entity, BankAccount $bank, string $date, float $amount): void
{
    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => $date,
        'paid_at' => $date,
        'amount' => $amount,
        'description' => 'Grouped rent',
        'transaction_type' => 'rental_income',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_status' => 'gst_free',
    ]);
}

function journalLineQueryCount(callable $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $count = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains(strtolower($query['query']), 'journal_lines'))
        ->count();
    DB::disableQueryLog();

    return $count;
}

it('keeps profit and loss journal queries constant as accounts are added', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $entity = groupedBalancesEntity();
    $bank = groupedBalancesBank($entity);
    groupedBalancesPaidRent($entity, $bank, '2026-09-10', 1000);

    $service = app(FinancialReportService::class);
    $baseline = journalLineQueryCount(
        fn () => $service->generateProfitLoss($entity->id, '2026-09-01', '2026-09-30', false)
    );

    foreach (range(1, 8) as $index) {
        ChartOfAccount::create([
            'account_code' => (string) (6100 + $index),
            'account_name' => 'Extra expense '.$index,
            'account_type' => 'expense',
            'account_category' => 'operating_expense',
            'is_active' => true,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);
    }

    $withExtraAccounts = journalLineQueryCount(
        fn () => $service->generateProfitLoss($entity->id, '2026-09-01', '2026-09-30', false)
    );

    $report = $service->generateProfitLoss($entity->id, '2026-09-01', '2026-09-30', false);
    $totals = $service->profitLossTotals($entity->id, '2026-09-01', '2026-09-30');

    expect($baseline)->toBe($withExtraAccounts)
        ->and($baseline)->toBeLessThan(5)
        ->and($report['income']['total'])->toEqual(-1000.0)
        ->and($totals['income'])->toEqual($report['income']['total'])
        ->and($totals['expenses'])->toEqual($report['expenses']['total'])
        ->and($totals['profit'])->toEqual($report['net_profit']);
});

it('keeps balance sheet journal queries constant as accounts are added', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $entity = groupedBalancesEntity();
    $bank = groupedBalancesBank($entity);
    groupedBalancesPaidRent($entity, $bank, '2026-09-10', 1000);

    $service = app(FinancialReportService::class);
    $baseline = journalLineQueryCount(
        fn () => $service->generateBalanceSheet($entity->id, '2026-09-30', false)
    );

    foreach (range(1, 6) as $index) {
        ChartOfAccount::create([
            'account_code' => (string) (2600 + $index),
            'account_name' => 'Extra liability '.$index,
            'account_type' => 'liability',
            'account_category' => 'current_liability',
            'is_active' => true,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);
    }

    $withExtraAccounts = journalLineQueryCount(
        fn () => $service->generateBalanceSheet($entity->id, '2026-09-30', false)
    );

    $sheet = $service->generateBalanceSheet($entity->id, '2026-09-30', false);
    $asOf = $service->accountBalancesByCodeAsOf($entity->id, '2026-09-30', ['1100', '2100']);

    $bankCash = collect($sheet['assets']['by_category'] ?? [])
        ->flatMap(fn (array $category) => $category['accounts'] ?? [])
        ->first(fn (array $row) => ($row['account']->account_code ?? null) === '1100');

    expect($baseline)->toBe($withExtraAccounts)
        ->and($bankCash)->not->toBeNull()
        ->and($asOf['1100'])->toEqual((float) $bankCash['balance']);
});

it('feeds dashboard profit and watchlist from grouped account totals', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = groupedBalancesEntity();
    $bank = groupedBalancesBank($entity);
    $today = now()->toDateString();
    groupedBalancesPaidRent($entity, $bank, $today, 1250);

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => $today,
        'paid_at' => $today,
        'amount' => 80,
        'description' => 'Loan interest',
        'transaction_type' => 'loan_interest',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_status' => 'gst_free',
    ]);

    $overview = app(DashboardOverviewService::class)->build(collect([$entity]), $entity->id, 'month');
    $watchlist = collect($overview['watchlist'])->keyBy('name');

    expect($overview['kpis']['profit'])->toEqual(1170.0)
        ->and($overview['pnl']['income'])->toEqual(1250.0)
        ->and($overview['pnl']['expenses'])->toEqual(80.0)
        ->and($watchlist['Rental income']['month'])->toEqual(1250.0)
        ->and($watchlist['Interest expense']['month'])->toEqual(80.0);

    $this->actingAs($user)
        ->get(route('dashboard', ['entity' => $entity->id]))
        ->assertOk()
        ->assertSee('$1,170.00')
        ->assertSee('Rental income')
        ->assertSee('$1,250.00')
        ->assertSee('Interest expense')
        ->assertSee('$80.00');
});

it('stops the dashboard from regenerating full profit and loss and balance sheet reports', function () {
    $source = file_get_contents(app_path('Services/DashboardOverviewService.php'));

    expect($source)->toContain('profitLossTotals')
        ->and($source)->toContain('accountBalancesByCodeAsOf')
        ->and($source)->toContain('accountBalancesByCodeForPeriod')
        ->and($source)->not->toContain('generateProfitLoss')
        ->and($source)->not->toContain('generateBalanceSheet');
});
