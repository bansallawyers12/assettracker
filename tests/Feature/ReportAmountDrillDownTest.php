<?php

use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Models\User;
use App\Support\ComparativeFinancialReport;
use App\Support\FinancialYear;
use App\Support\ReportScopeQuery;
use Carbon\Carbon;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @return array{0: User, 1: BusinessEntity, 2: BankAccount}
 */
function reportAmountDrillDownFixture(): array
{
    test()->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Amount Drill Down Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'amount-drill-down@example.test',
        'phone_number' => '0400000000',
        'user_id' => $user->id,
    ]);
    $bank = BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '11112222',
        'account_name' => 'Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ]);

    test()->actingAs($user)->post(route('business-entities.invoices.store', $entity), [
        'invoice_number' => 'INV'.$entity->id.'-202609301',
        'issue_date' => '2026-09-03',
        'due_date' => '2026-09-10',
        'customer_name' => 'Alex Tenant',
        'currency' => 'AUD',
        'gst_basis' => 'inclusive',
        'gst_percent' => 10,
        'save_and_post' => 1,
        'lines' => [
            [
                'description' => 'September rent',
                'quantity' => 1,
                'unit_price' => 1100,
                'account_code' => '4100',
            ],
        ],
    ])->assertRedirect();

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-09-08',
        'paid_at' => '2026-09-08',
        'amount' => 220,
        'gst_amount' => 20,
        'gst_basis' => 'inclusive',
        'description' => 'Water rates',
        'transaction_type' => 'water_service_expenses',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
    ]);

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-09-12',
        'paid_at' => '2026-09-12',
        'amount' => 550,
        'gst_amount' => 50,
        'gst_basis' => 'inclusive',
        'description' => 'Bank rent receipt',
        'transaction_type' => 'rental_income',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
    ]);

    expect(Invoice::query()->where('business_entity_id', $entity->id)->where('is_posted', true)->exists())->toBeTrue();

    return [$user, $entity, $bank];
}

function reportAmountAccountUrl(BusinessEntity $entity, int $accountId, string $start, string $end, bool $comparing = false): string
{
    $query = [
        'start_date' => $start,
        'end_date' => $end,
        'account_ids' => [$accountId],
    ];

    if ($comparing) {
        $query['compare'] = ComparativeFinancialReport::COMPARE_PRIOR_YEAR;
    }

    return route('financial-reports.account-transactions', ReportScopeQuery::build('selected', [$entity->id], $query));
}

it('links profit and loss account amounts to the current and prior periods', function () {
    config(['security.headers.force_https' => false]);
    [$user, $entity] = reportAmountDrillDownFixture();
    $rent = ChartOfAccount::query()->where('account_code', '4100')->firstOrFail();
    $currentUrl = reportAmountAccountUrl($entity, $rent->id, '2026-09-01', '2026-09-30');
    [$priorStart, $priorEnd] = ComparativeFinancialReport::priorYearPeriod('2026-09-01', '2026-09-30');

    $this->actingAs($user)
        ->get(route('financial-reports.profit-loss', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'start_date' => '2026-09-01',
            'end_date' => '2026-09-30',
        ]))
        ->assertOk()
        ->assertSee('data-report-account-amount-link', false)
        ->assertSee($currentUrl);

    $this->actingAs($user)
        ->get(route('financial-reports.profit-loss', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'start_date' => '2026-09-01',
            'end_date' => '2026-09-30',
            'compare' => ComparativeFinancialReport::COMPARE_PRIOR_YEAR,
        ]))
        ->assertOk()
        ->assertSee(reportAmountAccountUrl($entity, $rent->id, '2026-09-01', '2026-09-30', true))
        ->assertSee(reportAmountAccountUrl($entity, $rent->id, $priorStart, $priorEnd, true));
});

it('links balance sheet account amounts and leaves computed and memo rows unlinked', function () {
    config(['security.headers.force_https' => false]);
    [$user, $entity] = reportAmountDrillDownFixture();
    $bankCash = ChartOfAccount::query()->where('account_code', '1100')->firstOrFail();
    $fyStart = FinancialYear::forDate(Carbon::parse('2026-09-30'))['start']->toDateString();
    $currentUrl = reportAmountAccountUrl($entity, $bankCash->id, $fyStart, '2026-09-30');
    $priorAsOf = ComparativeFinancialReport::priorYearAsOf('2026-09-30');
    $priorFyStart = FinancialYear::forDate(Carbon::parse($priorAsOf))['start']->toDateString();

    $plain = $this->actingAs($user)
        ->get(route('financial-reports.balance-sheet', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'as_of_date' => '2026-09-30',
        ]));

    $plain->assertOk()
        ->assertSee('data-report-account-amount-link', false)
        ->assertSee($currentUrl)
        ->assertSee('data-bs-director-loan-gl-hint', false);

    $html = $plain->getContent();
    expect($html)->toContain('Accumulated Earnings (computed)')
        ->and(substr_count($html, 'data-report-account-amount-link'))->toBeGreaterThan(0);

    preg_match('/Accumulated Earnings.*?<\\/tr>/s', $html, $earningsRow);
    expect($earningsRow[0] ?? '')->not->toContain('data-report-account-amount-link');

    if (str_contains($html, 'Unallocated / reconciliation difference')) {
        preg_match('/Unallocated \\/ reconciliation difference.*?<\\/tr>/s', $html, $memoRow);
        expect($memoRow[0] ?? '')->not->toContain('data-report-account-amount-link');
    }

    $this->actingAs($user)
        ->get(route('financial-reports.balance-sheet', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'as_of_date' => '2026-09-30',
            'compare' => ComparativeFinancialReport::COMPARE_PRIOR_YEAR,
        ]))
        ->assertOk()
        ->assertSee(reportAmountAccountUrl($entity, $bankCash->id, $fyStart, '2026-09-30', true))
        ->assertSee(reportAmountAccountUrl($entity, $bankCash->id, $priorFyStart, $priorAsOf, true));
});

it('links cash flow account names and amounts to account transactions', function () {
    config(['security.headers.force_https' => false]);
    [$user, $entity] = reportAmountDrillDownFixture();
    $rent = ChartOfAccount::query()->where('account_code', '4100')->firstOrFail();
    $url = reportAmountAccountUrl($entity, $rent->id, '2026-09-01', '2026-09-30');

    $this->actingAs($user)
        ->get(route('financial-reports.cash-flow', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'start_date' => '2026-09-01',
            'end_date' => '2026-09-30',
        ]))
        ->assertOk()
        ->assertSee('data-report-account-amount-link', false)
        ->assertSee($url)
        ->assertSee('4100', false);
});
