<?php

use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePaymentAllocation;
use App\Models\Transaction;
use App\Models\User;
use App\Services\GstWorksheetService;
use App\Support\ReportScopeQuery;
use Carbon\Carbon;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['security.headers.force_https' => false]);
});

function gstWorksheetEntity(string $name, array $extra = []): BusinessEntity
{
    return BusinessEntity::create(array_merge([
        'legal_name' => $name,
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => strtolower(str_replace(' ', '-', $name)).'@example.test',
        'phone_number' => '0400000191',
        'gst_registered' => true,
        'bas_reporting_frequency' => 'quarterly',
    ], $extra));
}

function gstWorksheetPaid(
    BusinessEntity $entity,
    string $type,
    float $amount,
    float $gst,
    string $date,
    ?string $paidAt = null,
    string $status = 'paid',
): Transaction {
    return Transaction::create([
        'business_entity_id' => $entity->id,
        'date' => $date,
        'paid_at' => $paidAt,
        'amount' => $amount,
        'gst_amount' => $gst,
        'gst_basis' => 'inclusive',
        'description' => $type,
        'transaction_type' => $type,
        'payment_status' => $status,
    ]);
}

function gstWorksheetReport(array $ids, bool $includeUnregistered = false, ?string $layout = null): array
{
    return app(GstWorksheetService::class)->generate(
        $ids,
        Carbon::parse('2025-07-01'),
        $includeUnregistered,
        $layout,
    );
}

it('includes month-end paid transactions in the quarter', function () {
    $entity = gstWorksheetEntity('Month End Gst Pty Ltd');

    gstWorksheetPaid($entity, 'rental_income', 1100, 100, '2025-09-30', '2025-09-30');

    $report = gstWorksheetReport([$entity->id]);
    $q1 = $report['entities'][0]['periods']['q1'];

    expect($q1['gst_collected'])->toBe(100.0)
        ->and($q1['g1'])->toBe(1100.0)
        ->and($q1['net_gst'])->toBe(100.0);
});

it('adds quarterly gst columns that sum to the financial year', function () {
    $entity = gstWorksheetEntity('Quarter Sum Pty Ltd');

    gstWorksheetPaid($entity, 'rental_income', 1100, 100, '2025-08-15', '2025-08-15');
    gstWorksheetPaid($entity, 'repairs_maintenance', 220, 20, '2025-09-10', '2025-09-10');
    gstWorksheetPaid($entity, 'rental_income', 550, 50, '2025-11-02', '2025-11-02');
    gstWorksheetPaid($entity, 'sales_revenue', 110, 10, '2026-05-01', '2026-05-01');
    gstWorksheetPaid($entity, 'bas_payments', 110, 0, '2025-09-28', '2025-09-28');
    gstWorksheetPaid($entity, 'payg_payment', 80, 0, '2025-08-20', '2025-08-20');
    gstWorksheetPaid($entity, 'rental_income', 330, 30, '2025-07-20', null);
    gstWorksheetPaid($entity, 'rental_income', 440, 40, '2025-07-01', '2025-10-05');
    gstWorksheetPaid($entity, 'rental_income', 999, 99, '2025-08-01', '2025-08-01', 'unpaid');

    $report = gstWorksheetReport([$entity->id]);
    $periods = $report['entities'][0]['periods'];

    expect($periods['q1']['gst_collected'])->toBe(130.0)
        ->and($periods['q1']['gst_credits'])->toBe(20.0)
        ->and($periods['q1']['sales_ex_gst'])->toBe(1300.0)
        ->and($periods['q1']['g1'])->toBe(1430.0)
        ->and($periods['q1']['purchases_ex_gst'])->toBe(200.0)
        ->and($periods['q2']['gst_collected'])->toBe(90.0)
        ->and($periods['q4']['gst_collected'])->toBe(10.0)
        ->and($periods['q3']['gst_collected'])->toBe(0.0);

    foreach (['sales_ex_gst', 'g1', 'purchases_ex_gst', 'gst_collected', 'gst_credits', 'net_gst', 'total_bas'] as $row) {
        $quarterSum = round(
            $periods['q1'][$row] + $periods['q2'][$row] + $periods['q3'][$row] + $periods['q4'][$row],
            2
        );

        expect($quarterSum)->toBe($periods['fy'][$row]);
    }

    expect($periods['q1']['net_gst'])->toBe(110.0)
        ->and($periods['q1']['purchases_ex_gst'])->toBe(200.0)
        ->and($periods['q1']['total_bas'])->toBe(110.0)
        ->and($periods['q1'])->not->toHaveKey('payg_paid');
});

it('leaves a gst payment to the ato off the worksheet payg row', function () {
    $entity = gstWorksheetEntity('Gst Payment Only Pty Ltd');

    gstWorksheetPaid($entity, 'rental_income', 11000, 1000, '2026-08-15', '2026-08-15');
    gstWorksheetPaid($entity, 'repairs_maintenance', 3300, 300, '2026-08-20', '2026-08-20');
    gstWorksheetPaid($entity, 'bas_payments', 700, 70, '2026-09-21', '2026-09-21');

    $report = app(GstWorksheetService::class)->generate(
        [$entity->id],
        Carbon::parse('2026-07-01'),
        false,
        'quarterly',
    );
    $periods = $report['entities'][0]['periods'];
    $labels = collect($report['rows'])->pluck('label')->all();

    expect($labels)->not->toContain('PAYG paid')
        ->and($periods['q1']['sales_ex_gst'])->toBe(10000.0)
        ->and($periods['q1']['purchases_ex_gst'])->toBe(3000.0)
        ->and($periods['q1']['gst_collected'])->toBe(1000.0)
        ->and($periods['q1']['gst_credits'])->toBe(300.0)
        ->and($periods['q1']['net_gst'])->toBe(700.0)
        ->and($periods['q1']['total_bas'])->toBe(700.0);
});

it('omits an unregistered entity until included, then keeps its gst out of the bas figures', function () {
    $registered = gstWorksheetEntity('Registered Gst Pty Ltd');
    $unregistered = gstWorksheetEntity('No Gst Pty Ltd', [
        'gst_registered' => false,
        'bas_reporting_frequency' => 'annual',
    ]);

    gstWorksheetPaid($registered, 'rental_income', 1100, 100, '2025-08-15', '2025-08-15');
    gstWorksheetPaid($unregistered, 'rental_income', 110, 10, '2025-08-16', '2025-08-16');

    $hidden = gstWorksheetReport([$registered->id, $unregistered->id]);

    expect(collect($hidden['entities'])->pluck('entity.id')->all())->toBe([$registered->id])
        ->and($hidden['entities'][0]['periods']['q1']['gst_collected'])->toBe(100.0);

    $shown = gstWorksheetReport([$registered->id, $unregistered->id], true);
    $unregisteredRow = collect($shown['entities'])->first(fn (array $row) => $row['entity']->id === $unregistered->id);

    expect($unregisteredRow['gst_registered'])->toBeFalse()
        ->and($unregisteredRow['periods']['q1']['sales_ex_gst'])->toBe(100.0)
        ->and($unregisteredRow['periods']['q1']['g1'])->toBe(100.0)
        ->and($unregisteredRow['periods']['q1']['gst_collected'])->toBeNull()
        ->and($unregisteredRow['periods']['q1']['gst_credits'])->toBeNull()
        ->and($unregisteredRow['periods']['q1']['net_gst'])->toBeNull()
        ->and($unregisteredRow['periods']['q1']['total_bas'])->toBeNull()
        ->and($unregisteredRow['periods']['q1']['gst_recorded_warning'])->toBe(10.0)
        ->and($shown['portfolio']['periods']['q1']['gst_collected'])->toBe(100.0)
        ->and($shown['portfolio']['periods']['q1']['gst_recorded_warning'])->toBe(10.0)
        ->and($shown['portfolio']['periods']['q1']['sales_ex_gst'])->toBe(1100.0)
        ->and($shown['portfolio']['periods']['q1']['g1'])->toBe(1200.0);
});

it('opens mixed lodgement cycles on quarterly columns and honours layout=annual', function () {
    $quarterly = gstWorksheetEntity('Quarterly Lodger Pty Ltd', [
        'bas_reporting_frequency' => 'quarterly',
    ]);
    $annual = gstWorksheetEntity('Annual Lodger Pty Ltd', [
        'bas_reporting_frequency' => 'annual',
    ]);
    $monthly = gstWorksheetEntity('Monthly Lodger Pty Ltd', [
        'bas_reporting_frequency' => 'monthly',
    ]);

    $mixed = gstWorksheetReport([$quarterly->id, $annual->id]);
    expect($mixed['layout'])->toBe('quarterly')
        ->and($mixed['visible_period_keys'])->toBe(['q1', 'q2', 'q3', 'q4', 'fy'])
        ->and(collect($mixed['entities'])->pluck('lodgement_label')->all())
        ->toContain('Lodges quarterly')
        ->toContain('Lodges annually');

    $forced = gstWorksheetReport([$quarterly->id, $annual->id], false, 'annual');
    expect($forced['layout'])->toBe('annual')
        ->and($forced['visible_period_keys'])->toBe(['fy'])
        ->and(collect($forced['entities'])->pluck('lodgement_label')->all())
        ->toContain('Lodges quarterly')
        ->toContain('Lodges annually');

    $onlyAnnual = gstWorksheetReport([$annual->id]);
    expect($onlyAnnual['layout'])->toBe('annual');

    $onlyMonthly = gstWorksheetReport([$monthly->id]);
    expect($onlyMonthly['layout'])->toBe('quarterly')
        ->and($onlyMonthly['entities'][0]['lodgement_label'])->toBe('Lodges quarterly');
});

it('opens quarter links on the payment date rather than the transaction date', function () {
    $user = User::factory()->create();
    $entity = gstWorksheetEntity('Cash Date Pty Ltd');
    gstWorksheetPaid($entity, 'rental_income', 110, 10, '2025-07-01', '2025-10-05');
    Transaction::query()->where('business_entity_id', $entity->id)->update([
        'description' => 'October paid July dated',
    ]);

    $byPaymentDate = $this->actingAs($user)->get(route('transactions.index', [
        'entity_id' => $entity->id,
        'date_from' => '2025-10-01',
        'date_to' => '2025-12-31',
        'payment_status' => 'paid',
        'cash_dated' => 1,
    ]));
    $byPaymentDate->assertOk();
    $byPaymentDate->assertSee('October paid July dated');
    $byPaymentDate->assertSee('data-tx-cash-dated-notice', false);

    $byTransactionDate = $this->actingAs($user)->get(route('transactions.index', [
        'entity_id' => $entity->id,
        'date_from' => '2025-10-01',
        'date_to' => '2025-12-31',
        'payment_status' => 'paid',
    ]));
    $byTransactionDate->assertOk();
    $byTransactionDate->assertDontSee('October paid July dated');
});

it('shows the gst worksheet with quarter links, em dashes, and the reports index entry', function () {
    $user = User::factory()->create();
    $quarterly = gstWorksheetEntity('Screen Quarterly Pty Ltd', [
        'bas_reporting_frequency' => 'quarterly',
    ]);
    $annual = gstWorksheetEntity('Screen Annual Pty Ltd', [
        'bas_reporting_frequency' => 'annual',
    ]);
    $unregistered = gstWorksheetEntity('Screen Unregistered Pty Ltd', [
        'gst_registered' => false,
    ]);

    gstWorksheetPaid($quarterly, 'rental_income', 1100, 100, '2025-08-15', '2025-08-15');
    gstWorksheetPaid($quarterly, 'repairs_maintenance', 220, 20, '2025-09-10', '2025-09-10');
    gstWorksheetPaid($unregistered, 'rental_income', 110, 10, '2025-08-16', '2025-08-16');

    $query = [
        'fy' => '2025-07-01',
        'scope' => 'selected',
        'entity_ids' => [$quarterly->id, $annual->id, $unregistered->id],
    ];

    $default = $this->actingAs($user)->get(route('financial-reports.gst', $query));
    $default->assertOk();
    $default->assertSee('data-gst-layout="quarterly"', false);
    $default->assertSee('Q1 Jul–Sep', false);
    $default->assertSee('Lodges quarterly');
    $default->assertSee('Lodges annually');
    $default->assertSee('data-gst-cash-basis-notice', false);
    $default->assertDontSee('data-gst-entity="'.$unregistered->id.'"', false);
    $default->assertDontSee('Not GST registered');
    $default->assertSee('data-gst-entity="'.$quarterly->id.'"', false);
    $default->assertSee('data-gst-cell="gst_collected" data-period="q1" data-entity="'.$quarterly->id.'"', false);
    $default->assertSee('date_from=2025-07-01', false);
    $default->assertSee('date_to=2025-09-30', false);
    $default->assertSee('payment_status=paid', false);
    $default->assertSee('cash_dated=1', false);
    $default->assertSee('gst_activity=1', false);
    $default->assertSee('direction=income', false);
    $default->assertDontSee('PAYG paid');
    $default->assertDontSee('Sales (ex GST)');
    $default->assertDontSee('Purchases (ex GST)');
    $default->assertDontSee('Expenses (ex GST)');
    $default->assertSee('>G1 Total sales</td>', false);
    $default->assertSee('>Expenses</td>', false);
    $default->assertSee('data-gst-cell="g1" data-period="q1" data-entity="'.$quarterly->id.'"', false);
    $default->assertSee('Pre-lodge checklist');
    $default->assertSee('GST account check');
    $default->assertSee('gst_component=expenses', false);
    $default->assertSee('1,100.00');
    $default->assertSee('220.00');
    $default->assertSee('100.00');
    $default->assertSee('20.00');

    $annualLayout = $this->actingAs($user)->get(route('financial-reports.gst', array_merge($query, [
        'layout' => 'annual',
    ])));
    $annualLayout->assertOk();
    $annualLayout->assertSee('data-gst-layout="annual"', false);
    $annualLayout->assertDontSee('Q1 Jul–Sep', false);
    $annualLayout->assertSee('Lodges quarterly');
    $annualLayout->assertSee('Lodges annually');
    $annualLayout->assertSee('FY 2025-2026', false);

    $included = $this->actingAs($user)->get(route('financial-reports.gst', array_merge($query, [
        'include_unregistered' => 1,
    ])));
    $included->assertOk();
    $included->assertSee('Screen Unregistered Pty Ltd');
    $included->assertSee('Not GST registered');
    $included->assertSee('GST recorded on transactions');
    $included->assertSee(
        'data-gst-cell="gst_collected" data-period="q1" data-entity="'.$unregistered->id.'" class="text-gray-400">—',
        false
    );
    $included->assertSee(
        'data-gst-cell="gst_recorded_warning" data-period="q1" data-entity="'.$unregistered->id.'"',
        false
    );
    $included->assertSee(
        'data-gst-cell="gst_collected" data-period="q1" data-gst-portfolio-cell="1"',
        false
    );
    $included->assertSee('>10.00<', false);
    $included->assertDontSee('>110.00<', false);

    $csv = $this->actingAs($user)->get(route('financial-reports.gst', array_merge($query, [
        'include_unregistered' => 1,
        'format' => 'csv',
    ])));
    $csv->assertOk();
    $csvBody = $csv->streamedContent();
    expect($csvBody)->toContain('GST worksheet')
        ->and($csvBody)->toContain('SECTION,Worksheet')
        ->and($csvBody)->toContain('Q1 Jul–Sep')
        ->and($csvBody)->toContain('G1 Total sales')
        ->and($csvBody)->toContain('Expenses')
        ->and($csvBody)->toContain('Pre-lodge checklist')
        ->and($csvBody)->toContain('GST account check')
        ->and($csvBody)->not->toContain('Sales (ex GST)')
        ->and($csvBody)->not->toContain('Purchases (ex GST)')
        ->and($csvBody)->not->toContain('Expenses (ex GST)')
        ->and($csvBody)->toContain('GST recorded on transactions')
        ->and($csvBody)->toContain('Not GST registered')
        ->and($csvBody)->toContain('—')
        ->and($csvBody)->toContain('Supporting transactions')
        ->and($csvBody)->toContain('Each quarter is listed once')
        ->and($csvBody)->toContain('Rental Income')
        ->and($csvBody)->toContain('1100.00')
        ->and($csvBody)->toContain('Repairs')
        ->and($csvBody)->toContain('220.00')
        ->and($csvBody)->toContain('100.00')
        ->and($csvBody)->toContain('GST recorded')
        ->and(substr_count($csvBody, 'rental_income'))->toBe(2);

    $summary = $this->actingAs($user)->get(route('financial-reports.entity-summary', [
        'scope' => 'selected',
        'entity_ids' => [$quarterly->id],
        'fy_from' => '2025-07-01',
        'fy_to' => '2025-07-01',
        'period_end_date' => '2025-09-30',
    ]));
    $summary->assertOk();
    $summary->assertSee('data-entity-summary-gst-link', false);
    $summary->assertSee('/financial-reports/gst', false);

    $summaryHtml = $summary->getContent();
    $entityScope = ReportScopeQuery::build('selected', [$quarterly->id]);
    $periodSalesUrl = route('financial-reports.profit-loss', array_merge($entityScope, [
        'start_date' => '2025-07-01',
        'end_date' => '2025-09-30',
    ]));
    $fyProfitUrl = route('financial-reports.profit-loss', array_merge($entityScope, [
        'start_date' => '2025-07-01',
        'end_date' => '2026-06-30',
    ]));
    $balanceSheetUrl = route('financial-reports.balance-sheet', array_merge($entityScope, [
        'as_of_date' => '2025-09-30',
    ]));

    $summary->assertSee('data-entity-summary-report-link', false)
        ->assertSee($periodSalesUrl)
        ->assertSee($fyProfitUrl)
        ->assertSee($balanceSheetUrl);

    $this->actingAs($user)->get($periodSalesUrl)->assertOk();
    $this->actingAs($user)->get($fyProfitUrl)->assertOk();
    $this->actingAs($user)->get($balanceSheetUrl)->assertOk();

    expect(substr_count($summaryHtml, 'data-entity-summary-report-link'))->toBe(12);

    preg_match_all('/<tr[^>]*>.*?<\/tr>/s', $summaryHtml, $tableRows);
    foreach (['Total sales (cumulative)', 'Profit %', 'Super paid (FY)'] as $unlinkedLabel) {
        $unlinkedRow = collect($tableRows[0])->first(fn (string $row) => str_contains($row, $unlinkedLabel));
        expect($unlinkedRow)->not->toBeNull()
            ->and($unlinkedRow)->not->toContain('data-entity-summary-report-link')
            ->and($unlinkedRow)->not->toContain('data-entity-summary-gst-link');
    }

    $annualCsv = $this->actingAs($user)->get(route('financial-reports.gst', array_merge($query, [
        'layout' => 'annual',
        'format' => 'csv',
    ])));
    $annualCsv->assertOk();
    $annualBody = $annualCsv->streamedContent();
    expect($annualBody)->toContain('Supporting transactions')
        ->and($annualBody)->toContain('The financial year is listed once')
        ->and($annualBody)->toContain('FY 2025-2026')
        ->and($annualBody)->not->toContain('Q1 Jul')
        ->and(substr_count($annualBody, 'rental_income'))->toBe(1);

    $hub = file_get_contents(resource_path('views/financial-reports/index.blade.php'));
    $profitLoss = strpos($hub, "'route' => 'financial-reports.profit-loss'");
    $gst = strpos($hub, "'route' => 'financial-reports.gst'");
    expect($profitLoss)->not->toBeFalse()
        ->and($gst)->toBeGreaterThan($profitLoss);
});

it('keeps a loss red on the entity summary profit link', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = gstWorksheetEntity('Screen Loss Pty Ltd', ['user_id' => $user->id]);
    $bank = BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '33334444',
        'account_name' => 'Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ]);
    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2025-09-10',
        'paid_at' => '2025-09-10',
        'amount' => 220,
        'gst_amount' => 20,
        'gst_basis' => 'inclusive',
        'description' => 'Water rates',
        'transaction_type' => 'water_service_expenses',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
    ]);

    $html = $this->actingAs($user)->get(route('financial-reports.entity-summary', [
        'scope' => 'selected',
        'entity_ids' => [$entity->id],
        'fy_from' => '2025-07-01',
        'fy_to' => '2025-07-01',
        'period_end_date' => '2025-09-30',
    ]))->assertOk()->getContent();

    preg_match_all('/<tr[^>]*>.*?<\/tr>/s', $html, $rows);
    $profitRow = collect($rows[0])->first(fn (string $row) => str_contains($row, 'Profit FY'));
    $salesRow = collect($rows[0])->first(fn (string $row) => str_contains($row, 'Sales —'));
    preg_match('/<a[^>]*data-entity-summary-report-link[^>]*>/s', (string) $profitRow, $profitLink);
    preg_match('/<a[^>]*data-entity-summary-report-link[^>]*>/s', (string) $salesRow, $salesLink);

    expect($profitRow)->toContain('-200.00')
        ->and($profitLink[0] ?? '')->toContain('entity-summary-money--negative')
        ->and($profitLink[0] ?? '')->not->toContain('text-blue-600')
        ->and($salesLink[0] ?? '')->toContain('text-blue-600');
});

it('lists only the paid transactions that make up each gst worksheet figure', function () {
    $user = User::factory()->create();
    $entity = gstWorksheetEntity('Export Lines Pty Ltd');

    gstWorksheetPaid($entity, 'rental_income', 1100, 100, '2025-08-15', '2025-08-15')
        ->update(['description' => 'August rent', 'invoice_number' => 'INV-AUG']);
    gstWorksheetPaid($entity, 'repairs_maintenance', 220, 20, '2025-09-10', '2025-09-10')
        ->update(['description' => 'September repair']);
    gstWorksheetPaid($entity, 'rental_income', 440, 40, '2025-07-01', '2025-10-05')
        ->update(['description' => 'October paid July dated']);
    gstWorksheetPaid($entity, 'payg_payment', 80, 0, '2025-08-20', '2025-08-20')
        ->update(['description' => 'PAYG instalment']);
    gstWorksheetPaid($entity, 'bas_payments', 110, 0, '2025-09-28', '2025-09-28')
        ->update(['description' => 'ATO gst payment']);
    gstWorksheetPaid($entity, 'rental_income', 999, 99, '2025-08-01', '2025-08-01', 'unpaid')
        ->update(['description' => 'Unpaid rent']);

    $split = gstWorksheetPaid($entity, 'split', 1320, 0, '2025-08-01', '2025-08-01');
    $split->update(['description' => 'Split parent']);
    $split->lines()->create([
        'sort_order' => 1,
        'transaction_type' => 'rental_income',
        'amount' => 1100,
        'gst_amount' => 100,
        'gst_basis' => 'inclusive',
        'description' => 'Split rent',
        'invoice_number' => 'INV-SPLIT',
    ]);
    $split->lines()->create([
        'sort_order' => 2,
        'transaction_type' => 'repairs_maintenance',
        'amount' => 220,
        'gst_amount' => 20,
        'gst_basis' => 'inclusive',
        'description' => 'Split repair',
    ]);

    $csv = $this->actingAs($user)->get(route('financial-reports.gst', [
        'fy' => '2025-07-01',
        'scope' => 'selected',
        'entity_ids' => [$entity->id],
        'layout' => 'quarterly',
        'format' => 'csv',
    ]));
    $csv->assertOk();

    $rows = array_map(fn (string $line): array => str_getcsv($line, escape: ''), preg_split('/\r\n|\n|\r/', trim($csv->streamedContent())) ?: []);
    $supporting = [];
    $inSupporting = false;
    foreach ($rows as $row) {
        if (($row[0] ?? '') === 'SECTION' && ($row[1] ?? '') === 'Supporting transactions') {
            $inSupporting = true;

            continue;
        }
        if (! $inSupporting || ($row[0] ?? '') === 'Note' || ($row[0] ?? '') === 'Entity') {
            continue;
        }
        $supporting[] = $row;
    }

    $descriptions = array_column($supporting, 5);

    expect($descriptions)->toContain('August rent')
        ->and($descriptions)->toContain('September repair')
        ->and($descriptions)->toContain('October paid July dated')
        ->and($descriptions)->toContain('Split rent')
        ->and($descriptions)->toContain('Split repair')
        ->and($descriptions)->toContain('Total')
        ->and($descriptions)->not->toContain('PAYG instalment')
        ->and($descriptions)->not->toContain('ATO gst payment')
        ->and($descriptions)->not->toContain('Unpaid rent')
        ->and($descriptions)->not->toContain('Split parent');

    $august = collect($supporting)->first(fn (array $row) => ($row[5] ?? '') === 'August rent');
    $october = collect($supporting)->first(fn (array $row) => ($row[5] ?? '') === 'October paid July dated');
    $splitRent = collect($supporting)->first(fn (array $row) => ($row[5] ?? '') === 'Split rent');
    $q1Total = collect($supporting)->first(
        fn (array $row) => ($row[1] ?? '') === 'Q1 Jul–Sep' && ($row[5] ?? '') === 'Total'
    );
    $q2Total = collect($supporting)->first(
        fn (array $row) => ($row[1] ?? '') === 'Q2 Oct–Dec' && ($row[5] ?? '') === 'Total'
    );

    expect($csv->streamedContent())->toContain('Type,"Gross Amount",Amount,GST')
        ->and($august[1])->toBe('Q1 Jul–Sep')
        ->and($august[2])->toBe('2025-08-15')
        ->and($august[4])->toBe('INV-AUG')
        ->and($august[7])->toBe('Rental Income')
        ->and($august[8])->toBe('1100.00')
        ->and($august[9])->toBe('1100.00')
        ->and($august[11])->toBe('1100.00')
        ->and($august[13])->toBe('100.00')
        ->and($october[1])->toBe('Q2 Oct–Dec')
        ->and($october[2])->toBe('2025-10-05')
        ->and($october[3])->toBe('2025-07-01')
        ->and($splitRent[4])->toBe('INV-SPLIT')
        ->and($splitRent[8])->toBe('1100.00')
        ->and($splitRent[11])->toBe('1100.00')
        ->and($q1Total[8])->toBe('')
        ->and($q1Total[11])->toBe('2200.00')
        ->and($q1Total[12])->toBe('440.00')
        ->and($q1Total[13])->toBe('200.00')
        ->and($q1Total[14])->toBe('40.00')
        ->and($q2Total[11])->toBe('440.00')
        ->and($q2Total[13])->toBe('40.00');
});

it('leaves funding movements off the worksheet and takes gst from the invoice', function () {
    $entity = gstWorksheetEntity('Invoice Gst Pty Ltd');

    gstWorksheetPaid($entity, 'loan_drawdown', 5000, 0, '2025-08-01', '2025-08-01');
    gstWorksheetPaid($entity, 'equity_contribution', 2000, 0, '2025-08-02', '2025-08-02');
    gstWorksheetPaid($entity, 'director_loan_in', 300, 0, '2025-08-03', '2025-08-03');
    gstWorksheetPaid($entity, 'internal_transfer', 800, 0, '2025-08-04', '2025-08-04');
    gstWorksheetPaid($entity, 'loan_repayments', 400, 0, '2025-08-05', '2025-08-05');
    gstWorksheetPaid($entity, 'loan_interest', 50, 0, '2025-08-06', '2025-08-06');
    gstWorksheetPaid($entity, 'loan_fees', 25, 0, '2025-08-06', '2025-08-06');
    gstWorksheetPaid($entity, 'director_loan_out', 120, 0, '2025-08-07', '2025-08-07');
    gstWorksheetPaid($entity, 'asset_purchase', 1100, 100, '2025-08-08', '2025-08-08');

    $taxed = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-TAXED',
        'issue_date' => '2025-08-01',
        'due_date' => '2025-08-08',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'approved',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 1000,
        'gst_amount' => 100,
        'total_amount' => 1100,
    ]);
    $full = gstWorksheetPaid($entity, 'invoice_payment', 1100, 0, '2025-08-15', '2025-08-15');
    InvoicePaymentAllocation::create([
        'transaction_id' => $full->id,
        'invoice_id' => $taxed->id,
        'amount' => 1100,
    ]);

    $partialInvoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-PART',
        'issue_date' => '2025-08-01',
        'due_date' => '2025-08-08',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'partial',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 2000,
        'gst_amount' => 200,
        'total_amount' => 2200,
    ]);
    $partial = gstWorksheetPaid($entity, 'invoice_payment', 1100, 0, '2025-08-20', '2025-08-20');
    InvoicePaymentAllocation::create([
        'transaction_id' => $partial->id,
        'invoice_id' => $partialInvoice->id,
        'amount' => 1100,
    ]);

    $overriddenInvoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-OVER',
        'issue_date' => '2025-08-01',
        'due_date' => '2025-08-08',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'approved',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 1000,
        'gst_amount' => 100,
        'total_amount' => 1100,
    ]);
    $overridden = gstWorksheetPaid($entity, 'invoice_payment', 1100, 40, '2025-08-21', '2025-08-21');
    InvoicePaymentAllocation::create([
        'transaction_id' => $overridden->id,
        'invoice_id' => $overriddenInvoice->id,
        'amount' => 1100,
    ]);

    $free = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-FREE',
        'issue_date' => '2025-08-01',
        'due_date' => '2025-08-08',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'approved',
        'is_posted' => true,
        'gst_basis' => 'none',
        'subtotal' => 500,
        'gst_amount' => 0,
        'total_amount' => 500,
    ]);
    $freePayment = gstWorksheetPaid($entity, 'invoice_payment', 500, 0, '2025-08-22', '2025-08-22');
    InvoicePaymentAllocation::create([
        'transaction_id' => $freePayment->id,
        'invoice_id' => $free->id,
        'amount' => 500,
    ]);

    $periods = gstWorksheetReport([$entity->id])['entities'][0]['periods'];

    expect($periods['q1']['sales_ex_gst'])->toBe(3560.0)
        ->and($periods['q1']['gst_collected'])->toBe(240.0)
        ->and($periods['q1']['purchases_ex_gst'])->toBe(1000.0)
        ->and($periods['q1']['gst_credits'])->toBe(100.0)
        ->and($periods['q1']['net_gst'])->toBe(140.0);
});

it('opens gst worksheet links on the transactions that make up the cell', function () {
    $user = User::factory()->create();
    $entity = gstWorksheetEntity('Link Scope Pty Ltd');

    gstWorksheetPaid($entity, 'rental_income', 1100, 100, '2025-08-15', '2025-08-15')
        ->update(['description' => 'August rent']);
    gstWorksheetPaid($entity, 'loan_drawdown', 5000, 0, '2025-08-16', '2025-08-16')
        ->update(['description' => 'Loan drawn']);
    gstWorksheetPaid($entity, 'internal_transfer', 800, 0, '2025-08-17', '2025-08-17')
        ->update(['description' => 'Offset transfer']);
    gstWorksheetPaid($entity, 'payg_payment', 80, 0, '2025-08-20', '2025-08-20')
        ->update(['description' => 'PAYG instalment']);
    gstWorksheetPaid($entity, 'repairs_maintenance', 220, 20, '2025-09-10', '2025-09-10')
        ->update(['description' => 'September repair']);

    $sales = $this->actingAs($user)->get(route('transactions.index', [
        'entity_id' => $entity->id,
        'date_from' => '2025-07-01',
        'date_to' => '2025-09-30',
        'payment_status' => 'paid',
        'cash_dated' => 1,
        'gst_activity' => 1,
        'direction' => 'income',
    ]));

    $sales->assertOk();
    $sales->assertSee('August rent');
    $sales->assertSee('data-tx-gst-activity-notice', false);
    $sales->assertSee('Gross Amount', false);
    $sales->assertSee('data-tx-gst-gross="1100.00"', false);
    $sales->assertSee('data-tx-gst-ex-gst', false);
    $sales->assertSee('1,000.00');
    $sales->assertSee('100.00');
    $sales->assertSee('+$1,100.00', false);
    $sales->assertDontSee('Loan drawn');
    $sales->assertDontSee('Offset transfer');
    $sales->assertDontSee('September repair');
    $sales->assertDontSee('PAYG instalment');

    $this->actingAs($user)->get(route('transactions.index', [
        'entity_id' => $entity->id,
    ]))->assertOk()
        ->assertDontSee('Gross Amount', false)
        ->assertDontSee('data-tx-gst-gross', false);

    $purchases = $this->actingAs($user)->get(route('transactions.index', [
        'entity_id' => $entity->id,
        'date_from' => '2025-07-01',
        'date_to' => '2025-09-30',
        'payment_status' => 'paid',
        'cash_dated' => 1,
        'gst_activity' => 1,
        'direction' => 'expense',
    ]));

    $purchases->assertOk();
    $purchases->assertSee('September repair');
    $purchases->assertSee('data-tx-gst-gross="220.00"', false);
    $purchases->assertSee('200.00');
    $purchases->assertSee('20.00');
    $purchases->assertDontSee('PAYG instalment');
    $purchases->assertDontSee('Offset transfer');
    $purchases->assertDontSee('August rent');
    $purchases->assertDontSee('Loan drawn');
});

it('gives the final invoice receipt the rounding cent', function () {
    $entity = gstWorksheetEntity('Rounding Cent Pty Ltd');
    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-ROUND',
        'issue_date' => '2025-08-01',
        'due_date' => '2025-08-08',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'paid',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 90.91,
        'gst_amount' => 9.09,
        'total_amount' => 100,
    ]);

    foreach (range(1, 10) as $day) {
        $payment = gstWorksheetPaid($entity, 'invoice_payment', 10, 0, '2025-08-'.str_pad((string) $day, 2, '0', STR_PAD_LEFT), '2025-08-'.str_pad((string) $day, 2, '0', STR_PAD_LEFT));
        InvoicePaymentAllocation::create([
            'transaction_id' => $payment->id,
            'invoice_id' => $invoice->id,
            'amount' => 10,
        ]);
    }

    $periods = gstWorksheetReport([$entity->id])['entities'][0]['periods'];

    expect($periods['q1']['gst_collected'])->toBe(9.09)
        ->and($periods['q1']['sales_ex_gst'])->toBe(90.91);
});

it('keeps a split off the sales link when only its transfer line looks like income', function () {
    $user = User::factory()->create();
    $entity = gstWorksheetEntity('Split Link Pty Ltd');
    $split = gstWorksheetPaid($entity, 'split', 800, 0, '2025-08-17', '2025-08-17');
    $split->update(['description' => 'Transfer and repair']);
    $split->lines()->create([
        'sort_order' => 1,
        'transaction_type' => 'internal_transfer',
        'amount' => 500,
        'gst_amount' => 0,
        'gst_basis' => 'inclusive',
        'description' => 'Offset leg',
    ]);
    $split->lines()->create([
        'sort_order' => 2,
        'transaction_type' => 'repairs_maintenance',
        'amount' => 220,
        'gst_amount' => 20,
        'gst_basis' => 'inclusive',
        'description' => 'Repair leg',
    ]);

    $sales = $this->actingAs($user)->get(route('transactions.index', [
        'entity_id' => $entity->id,
        'date_from' => '2025-07-01',
        'date_to' => '2025-09-30',
        'payment_status' => 'paid',
        'cash_dated' => 1,
        'gst_activity' => 1,
        'direction' => 'income',
    ]));
    $sales->assertOk();
    $sales->assertDontSee('Transfer and repair');

    $purchases = $this->actingAs($user)->get(route('transactions.index', [
        'entity_id' => $entity->id,
        'date_from' => '2025-07-01',
        'date_to' => '2025-09-30',
        'payment_status' => 'paid',
        'cash_dated' => 1,
        'gst_activity' => 1,
        'direction' => 'expense',
    ]));
    $purchases->assertOk();
    $purchases->assertSee('Transfer and repair');
    $purchases->assertSee('data-tx-gst-gross="220.00"', false);
    $purchases->assertSee('200.00');

    $periods = gstWorksheetReport([$entity->id])['entities'][0]['periods'];
    expect($periods['q1']['purchases_ex_gst'])->toBe(200.0)
        ->and($periods['q1']['gst_credits'])->toBe(20.0)
        ->and($periods['q1']['sales_ex_gst'])->toBe(0.0);
});

it('splits paid invoice gst into collected and credits for new and existing lines', function () {
    $entity = gstWorksheetEntity('Invoice Bucket Pty Ltd');

    ChartOfAccount::create([
        'account_code' => '4100',
        'account_name' => 'Rental Income',
        'account_type' => 'income',
        'account_category' => 'operating_income',
        'is_active' => true,
    ]);
    ChartOfAccount::create([
        'account_code' => '5110',
        'account_name' => 'Management Fees',
        'account_type' => 'expense',
        'account_category' => 'operating_expense',
        'is_active' => true,
    ]);

    $chosen = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-CHOSEN',
        'issue_date' => '2025-08-01',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'partial',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 1100,
        'gst_amount' => 110,
        'total_amount' => 1210,
    ]);
    InvoiceLine::create([
        'invoice_id' => $chosen->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    InvoiceLine::create([
        'invoice_id' => $chosen->id,
        'description' => 'Management Fee',
        'quantity' => 1,
        'unit_price' => 110,
        'line_total' => 110,
        'gst_rate' => 0.1,
        'gst_treatment' => 'expense',
        'account_code' => '4100',
    ]);
    $chosenPayment = gstWorksheetPaid($entity, 'invoice_payment', 605, 0, '2025-08-15', '2025-08-15');
    InvoicePaymentAllocation::create([
        'transaction_id' => $chosenPayment->id,
        'invoice_id' => $chosen->id,
        'amount' => 605,
    ]);

    $existing = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-EXISTING',
        'issue_date' => '2025-08-02',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'paid',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 1100,
        'gst_amount' => 110,
        'total_amount' => 1210,
    ]);
    InvoiceLine::create([
        'invoice_id' => $existing->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0.1,
        'account_code' => '4100',
    ]);
    InvoiceLine::create([
        'invoice_id' => $existing->id,
        'description' => 'Management Fee',
        'quantity' => 1,
        'unit_price' => 110,
        'line_total' => 110,
        'gst_rate' => 0.1,
        'account_code' => '5110',
    ]);
    $existingPayment = gstWorksheetPaid($entity, 'invoice_payment', 1210, 0, '2025-08-16', '2025-08-16');
    InvoicePaymentAllocation::create([
        'transaction_id' => $existingPayment->id,
        'invoice_id' => $existing->id,
        'amount' => 1210,
    ]);

    $periods = gstWorksheetReport([$entity->id])['entities'][0]['periods'];

    expect($periods['q1']['gst_collected'])->toBe(150.0)
        ->and($periods['q1']['gst_credits'])->toBe(15.0)
        ->and($periods['q1']['sales_ex_gst'])->toBe(1650.0)
        ->and($periods['q1']['purchases_ex_gst'])->toBe(150.0)
        ->and($periods['q1']['purchase_gst_credits'])->toBe(15.0)
        ->and($periods['q1']['net_gst'])->toBe(135.0);
});

it('adds paid invoice expense lines to expenses and keeps their gst in credits', function () {
    $user = User::factory()->create();
    $entity = gstWorksheetEntity('Purchase Match Pty Ltd');

    ChartOfAccount::create([
        'account_code' => '4100',
        'account_name' => 'Rental Income',
        'account_type' => 'income',
        'account_category' => 'operating_income',
        'is_active' => true,
    ]);
    ChartOfAccount::create([
        'account_code' => '5110',
        'account_name' => 'Management Fees',
        'account_type' => 'expense',
        'account_category' => 'operating_expense',
        'is_active' => true,
    ]);

    gstWorksheetPaid($entity, 'repairs_maintenance', 220, 20, '2025-09-10', '2025-09-10')
        ->update(['description' => 'September repair']);

    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-PURCHASE',
        'issue_date' => '2025-08-01',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'paid',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 1100,
        'gst_amount' => 110,
        'total_amount' => 1210,
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Management Fee',
        'quantity' => 1,
        'unit_price' => 110,
        'line_total' => 110,
        'gst_rate' => 0.1,
        'gst_treatment' => 'expense',
        'account_code' => '5110',
    ]);
    $payment = gstWorksheetPaid($entity, 'invoice_payment', 1210, 0, '2025-08-16', '2025-08-16');
    $payment->update(['description' => 'Invoice with fee gst']);
    InvoicePaymentAllocation::create([
        'transaction_id' => $payment->id,
        'invoice_id' => $invoice->id,
        'amount' => 1210,
    ]);

    $periods = gstWorksheetReport([$entity->id])['entities'][0]['periods'];

    expect($periods['q1']['purchases_ex_gst'])->toBe(300.0)
        ->and($periods['q1']['gst_credits'])->toBe(30.0)
        ->and($periods['q1']['purchase_gst_credits'])->toBe(30.0)
        ->and($periods['q1']['gst_collected'])->toBe(100.0)
        ->and($periods['q1']['sales_ex_gst'])->toBe(1100.0);

    $page = $this->actingAs($user)->get(route('financial-reports.gst', [
        'fy' => '2025-07-01',
        'scope' => 'selected',
        'entity_ids' => [$entity->id],
        'layout' => 'quarterly',
    ]));
    $page->assertOk();
    $page->assertSee('data-gst-cell="purchases_ex_gst" data-period="q1" data-entity="'.$entity->id.'"', false);
    $page->assertSee('>Expenses</td>', false);
    $page->assertSee('>330.00</a>', false);
    $page->assertSee('>30.00</a>', false);

    $params = [
        'entity_id' => $entity->id,
        'date_from' => '2025-07-01',
        'date_to' => '2025-09-30',
        'payment_status' => 'paid',
        'cash_dated' => 1,
        'gst_activity' => 1,
    ];

    $purchases = $this->actingAs($user)->get(route('transactions.index', array_merge($params, [
        'gst_component' => 'expenses',
    ])));
    $purchases->assertOk();
    $purchases->assertSee('September repair');
    $purchases->assertSee('Management Fee');
    $purchases->assertSee('data-tx-gst-gross="220.00"', false);
    $purchases->assertSee('data-tx-gst-gross="110.00"', false);
    $purchases->assertDontSee('Invoice with fee gst');

    $credits = $this->actingAs($user)->get(route('transactions.index', array_merge($params, [
        'gst_component' => 'credits',
    ])));
    $credits->assertOk();
    $credits->assertSee('September repair');
    $credits->assertSee('Invoice with fee gst');

    $csv = $this->actingAs($user)->get(route('financial-reports.gst', [
        'fy' => '2025-07-01',
        'scope' => 'selected',
        'entity_ids' => [$entity->id],
        'layout' => 'quarterly',
        'format' => 'csv',
    ]));
    $csv->assertOk();
    $rows = array_map(fn (string $line): array => str_getcsv($line, escape: ''), preg_split('/\r\n|\n|\r/', trim($csv->streamedContent())) ?: []);
    $purchaseSummary = collect($rows)->first(fn (array $row) => ($row[3] ?? '') === 'Expenses');
    $repair = collect($rows)->first(fn (array $row) => ($row[5] ?? '') === 'September repair');
    $invoiceRow = collect($rows)->first(fn (array $row) => ($row[5] ?? '') === 'Invoice with fee gst');
    $feeRow = collect($rows)->first(fn (array $row) => ($row[5] ?? '') === 'Management Fee');

    expect($purchaseSummary[4])->toBe('330.00')
        ->and($repair[12])->toBe('220.00')
        ->and($invoiceRow[12])->toBe('')
        ->and($invoiceRow[14])->toBe('10.00')
        ->and($feeRow[12])->toBe('110.00')
        ->and($feeRow[14])->toBe('');
});

it('adds gst-free water and management fees deducted on a paid rent invoice to expenses', function () {
    $user = User::factory()->create();
    $entity = gstWorksheetEntity('Invoice Deduction Pty Ltd');

    ChartOfAccount::create([
        'account_code' => '4100',
        'account_name' => 'Rental Income',
        'account_type' => 'income',
        'account_category' => 'operating_income',
        'is_active' => true,
    ]);
    ChartOfAccount::create([
        'account_code' => '5100',
        'account_name' => 'Water Service Expenses',
        'account_type' => 'expense',
        'account_category' => 'operating_expense',
        'is_active' => true,
    ]);
    ChartOfAccount::create([
        'account_code' => '5110',
        'account_name' => 'Management Fees',
        'account_type' => 'expense',
        'account_category' => 'operating_expense',
        'is_active' => true,
    ]);

    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-DEDUCT',
        'issue_date' => '2025-08-01',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'paid',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 812,
        'gst_amount' => 90,
        'total_amount' => 902,
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Management Fee',
        'quantity' => 1,
        'unit_price' => -110,
        'line_total' => -110,
        'gst_rate' => 0.1,
        'gst_treatment' => 'expense',
        'account_code' => '5110',
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Water usage paid',
        'quantity' => 1,
        'unit_price' => -88,
        'line_total' => -88,
        'gst_rate' => 0,
        'account_code' => '5100',
    ]);
    $payment = gstWorksheetPaid($entity, 'invoice_payment', 902, 0, '2025-08-16', '2025-08-16');
    $payment->update(['description' => 'Rent receipt with deductions', 'invoice_number' => 'INV-DEDUCT']);
    InvoicePaymentAllocation::create([
        'transaction_id' => $payment->id,
        'invoice_id' => $invoice->id,
        'amount' => 902,
    ]);

    $periods = gstWorksheetReport([$entity->id])['entities'][0]['periods'];

    expect($periods['q1']['sales_ex_gst'])->toBe(812.0)
        ->and($periods['q1']['gst_collected'])->toBe(100.0)
        ->and($periods['q1']['gst_credits'])->toBe(10.0)
        ->and($periods['q1']['purchases_ex_gst'])->toBe(188.0)
        ->and($periods['q1']['purchase_gst_credits'])->toBe(10.0);

    $page = $this->actingAs($user)->get(route('financial-reports.gst', [
        'fy' => '2025-07-01',
        'scope' => 'selected',
        'entity_ids' => [$entity->id],
        'layout' => 'quarterly',
    ]));
    $page->assertOk();
    $page->assertSee('>198.00</a>', false);
    $page->assertSee('>10.00</a>', false);

    $expenses = $this->actingAs($user)->get(route('transactions.index', [
        'entity_id' => $entity->id,
        'date_from' => '2025-07-01',
        'date_to' => '2025-09-30',
        'payment_status' => 'paid',
        'cash_dated' => 1,
        'gst_activity' => 1,
        'gst_component' => 'expenses',
    ]));
    $expenses->assertOk();
    $expenses->assertSee('Management Fee');
    $expenses->assertSee('Water usage paid');
    $expenses->assertSee('data-tx-gst-gross="110.00"', false);
    $expenses->assertSee('data-tx-gst-gross="88.00"', false);
    $expenses->assertDontSee('Rent receipt with deductions');
});

it('puts negative invoice gst in credits and keeps the positive gst in collected', function () {
    $entity = gstWorksheetEntity('Negative Gst Line Pty Ltd');

    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-NEG',
        'issue_date' => '2025-08-01',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'paid',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 980,
        'gst_amount' => 98,
        'total_amount' => 1078,
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Fee',
        'quantity' => 1,
        'unit_price' => -22,
        'line_total' => -22,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    $payment = gstWorksheetPaid($entity, 'invoice_payment', 1078, 0, '2025-08-15', '2025-08-15');
    InvoicePaymentAllocation::create([
        'transaction_id' => $payment->id,
        'invoice_id' => $invoice->id,
        'amount' => 1078,
    ]);

    $periods = gstWorksheetReport([$entity->id])['entities'][0]['periods'];

    expect($periods['q1']['gst_collected'])->toBe(100.0)
        ->and($periods['q1']['gst_credits'])->toBe(2.0)
        ->and($periods['q1']['sales_ex_gst'])->toBe(980.0)
        ->and($periods['q1']['purchases_ex_gst'])->toBe(0.0)
        ->and($periods['q1']['net_gst'])->toBe(98.0);
});

it('shares a negative invoice gst line across a part payment', function () {
    $entity = gstWorksheetEntity('Partial Negative Gst Pty Ltd');

    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-NEG-PART',
        'issue_date' => '2025-08-01',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'partial',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 980,
        'gst_amount' => 98,
        'total_amount' => 1078,
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Fee',
        'quantity' => 1,
        'unit_price' => -22,
        'line_total' => -22,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    $payment = gstWorksheetPaid($entity, 'invoice_payment', 539, 0, '2025-08-15', '2025-08-15');
    InvoicePaymentAllocation::create([
        'transaction_id' => $payment->id,
        'invoice_id' => $invoice->id,
        'amount' => 539,
    ]);

    $periods = gstWorksheetReport([$entity->id])['entities'][0]['periods'];

    expect($periods['q1']['gst_collected'])->toBe(50.0)
        ->and($periods['q1']['gst_credits'])->toBe(1.0)
        ->and($periods['q1']['sales_ex_gst'])->toBe(490.0)
        ->and($periods['q1']['net_gst'])->toBe(49.0);
});

it('keeps positive expense gst in credits when a negative line is also present', function () {
    $entity = gstWorksheetEntity('Mixed Negative Gst Pty Ltd');

    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-MIX-NEG',
        'issue_date' => '2025-08-01',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'paid',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 1080,
        'gst_amount' => 108,
        'total_amount' => 1188,
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Management Fee',
        'quantity' => 1,
        'unit_price' => 110,
        'line_total' => 110,
        'gst_rate' => 0.1,
        'gst_treatment' => 'expense',
        'account_code' => '4100',
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Fee',
        'quantity' => 1,
        'unit_price' => -22,
        'line_total' => -22,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    $payment = gstWorksheetPaid($entity, 'invoice_payment', 1188, 0, '2025-08-16', '2025-08-16');
    InvoicePaymentAllocation::create([
        'transaction_id' => $payment->id,
        'invoice_id' => $invoice->id,
        'amount' => 1188,
    ]);

    $periods = gstWorksheetReport([$entity->id])['entities'][0]['periods'];

    expect($periods['q1']['gst_collected'])->toBe(100.0)
        ->and($periods['q1']['gst_credits'])->toBe(12.0)
        ->and($periods['q1']['sales_ex_gst'])->toBe(1080.0)
        ->and($periods['q1']['purchases_ex_gst'])->toBe(100.0)
        ->and($periods['q1']['purchase_gst_credits'])->toBe(10.0)
        ->and($periods['q1']['net_gst'])->toBe(88.0);
});

it('opens gst credits on invoice receipts and purchases that hold a credit', function () {
    $user = User::factory()->create();
    $entity = gstWorksheetEntity('Credit Link Pty Ltd');

    gstWorksheetPaid($entity, 'rental_income', 1100, 100, '2025-08-15', '2025-08-15')
        ->update(['description' => 'August rent']);
    gstWorksheetPaid($entity, 'other_expenses', 42, 0, '2025-08-16', '2025-08-16')
        ->update(['description' => 'Fee with no gst']);
    gstWorksheetPaid($entity, 'repairs_maintenance', 220, 20, '2025-09-10', '2025-09-10')
        ->update(['description' => 'September repair']);

    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-CREDIT-LINK',
        'issue_date' => '2025-08-01',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'paid',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 980,
        'gst_amount' => 98,
        'total_amount' => 1078,
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Fee',
        'quantity' => 1,
        'unit_price' => -22,
        'line_total' => -22,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    $payment = gstWorksheetPaid($entity, 'invoice_payment', 1078, 0, '2025-08-18', '2025-08-18');
    $payment->update(['description' => 'Invoice with negative gst']);
    InvoicePaymentAllocation::create([
        'transaction_id' => $payment->id,
        'invoice_id' => $invoice->id,
        'amount' => 1078,
    ]);

    config(['security.headers.force_https' => false]);

    $params = [
        'entity_id' => $entity->id,
        'date_from' => '2025-07-01',
        'date_to' => '2025-09-30',
        'payment_status' => 'paid',
        'cash_dated' => 1,
        'gst_activity' => 1,
    ];

    $credits = $this->actingAs($user)->get(route('transactions.index', array_merge($params, [
        'gst_component' => 'credits',
    ])));

    $credits->assertOk();
    $credits->assertSee('Invoice with negative gst');
    $credits->assertSee('September repair');
    $credits->assertSee('2.00');
    $credits->assertSee('20.00');
    $credits->assertDontSee('August rent');
    $credits->assertDontSee('Fee with no gst');

    $purchases = $this->actingAs($user)->get(route('transactions.index', array_merge($params, [
        'gst_component' => 'expenses',
    ])));

    $purchases->assertOk();
    $purchases->assertSee('Fee with no gst');
    $purchases->assertSee('September repair');
    $purchases->assertDontSee('Invoice with negative gst');
});

it('shows the positive income line gross when an invoice has a negative gst line', function () {
    $user = User::factory()->create();
    $entity = gstWorksheetEntity('Income Gross Pty Ltd');

    $negative = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-NEG-GROSS',
        'issue_date' => '2025-08-01',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'paid',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 980,
        'gst_amount' => 98,
        'total_amount' => 1078,
    ]);
    InvoiceLine::create([
        'invoice_id' => $negative->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    InvoiceLine::create([
        'invoice_id' => $negative->id,
        'description' => 'Fee',
        'quantity' => 1,
        'unit_price' => -22,
        'line_total' => -22,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    $full = gstWorksheetPaid($entity, 'invoice_payment', 1078, 0, '2025-08-15', '2025-08-15');
    $full->update(['description' => 'Full negative receipt']);
    InvoicePaymentAllocation::create([
        'transaction_id' => $full->id,
        'invoice_id' => $negative->id,
        'amount' => 1078,
    ]);

    $partialInvoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-NEG-GROSS-PART',
        'issue_date' => '2025-08-02',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'partial',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 980,
        'gst_amount' => 98,
        'total_amount' => 1078,
    ]);
    InvoiceLine::create([
        'invoice_id' => $partialInvoice->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    InvoiceLine::create([
        'invoice_id' => $partialInvoice->id,
        'description' => 'Fee',
        'quantity' => 1,
        'unit_price' => -22,
        'line_total' => -22,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    $partial = gstWorksheetPaid($entity, 'invoice_payment', 539, 0, '2025-08-16', '2025-08-16');
    $partial->update(['description' => 'Half negative receipt']);
    InvoicePaymentAllocation::create([
        'transaction_id' => $partial->id,
        'invoice_id' => $partialInvoice->id,
        'amount' => 539,
    ]);

    $plain = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-PLAIN-GROSS',
        'issue_date' => '2025-08-03',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'paid',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 1100,
        'gst_amount' => 110,
        'total_amount' => 1210,
    ]);
    InvoiceLine::create([
        'invoice_id' => $plain->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    InvoiceLine::create([
        'invoice_id' => $plain->id,
        'description' => 'Management Fee',
        'quantity' => 1,
        'unit_price' => 110,
        'line_total' => 110,
        'gst_rate' => 0.1,
        'gst_treatment' => 'expense',
        'account_code' => '5110',
    ]);
    $plainPayment = gstWorksheetPaid($entity, 'invoice_payment', 1210, 0, '2025-08-17', '2025-08-17');
    $plainPayment->update(['description' => 'Plain receipt']);
    InvoicePaymentAllocation::create([
        'transaction_id' => $plainPayment->id,
        'invoice_id' => $plain->id,
        'amount' => 1210,
    ]);

    $income = $this->actingAs($user)->get(route('transactions.index', [
        'entity_id' => $entity->id,
        'date_from' => '2025-07-01',
        'date_to' => '2025-09-30',
        'payment_status' => 'paid',
        'cash_dated' => 1,
        'gst_activity' => 1,
        'direction' => 'income',
    ]));

    $income->assertOk();
    $income->assertSee('data-tx-gst-gross="1100.00"', false);
    $income->assertSee('data-tx-gst-gross="550.00"', false);
    $income->assertSee('data-tx-gst-gross="1200.00"', false);
    $income->assertDontSee('data-tx-gst-gross="1080.00"', false);
    $income->assertSee('980.00');
    $income->assertSee('100.00');
    $income->assertSee('490.00');
    $income->assertSee('50.00');
    $income->assertSee('+$1,078.00', false);

    $periods = gstWorksheetReport([$entity->id])['entities'][0]['periods'];

    expect($periods['q1']['gst_collected'])->toBe(250.0)
        ->and($periods['q1']['gst_credits'])->toBe(13.0)
        ->and($periods['q1']['sales_ex_gst'])->toBe(2570.0);

    $csv = $this->actingAs($user)->get(route('financial-reports.gst', [
        'fy' => '2025-07-01',
        'scope' => 'selected',
        'entity_ids' => [$entity->id],
        'layout' => 'quarterly',
        'format' => 'csv',
    ]));
    $csv->assertOk();
    $rows = array_map(fn (string $line): array => str_getcsv($line, escape: ''), preg_split('/\r\n|\n|\r/', trim($csv->streamedContent())) ?: []);
    $full = collect($rows)->first(fn (array $row) => ($row[5] ?? '') === 'Full negative receipt');
    $half = collect($rows)->first(fn (array $row) => ($row[5] ?? '') === 'Half negative receipt');
    $plain = collect($rows)->first(fn (array $row) => ($row[5] ?? '') === 'Plain receipt');

    expect($full[8])->toBe('1100.00')
        ->and($full[9])->toBe('1078.00')
        ->and($half[8])->toBe('550.00')
        ->and($half[9])->toBe('539.00')
        ->and($plain[8])->toBe('1200.00')
        ->and($plain[9])->toBe('1210.00');
});

it('shows the invoice line gross when the receipt gst is the whole bank amount', function () {
    $user = User::factory()->create();
    $entity = gstWorksheetEntity('Gst Only Gross Pty Ltd');

    $stored = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-GST-STORED',
        'issue_date' => '2025-08-01',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'partial',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 3533.75,
        'gst_amount' => 353.37,
        'total_amount' => 3887.12,
    ]);
    InvoiceLine::create([
        'invoice_id' => $stored->id,
        'description' => 'Stored gst receipt',
        'quantity' => 1,
        'unit_price' => 3887.12,
        'line_total' => 3887.12,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    $storedPayment = gstWorksheetPaid($entity, 'invoice_payment', 353.37, 353.37, '2025-08-15', '2025-08-15');
    $storedPayment->update(['description' => 'Stored gst receipt', 'invoice_number' => 'INV-GST-STORED']);
    InvoicePaymentAllocation::create([
        'transaction_id' => $storedPayment->id,
        'invoice_id' => $stored->id,
        'amount' => 353.37,
    ]);

    $header = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-GST-HEADER',
        'issue_date' => '2025-08-02',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'paid',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 0,
        'gst_amount' => 200,
        'total_amount' => 200,
    ]);
    InvoiceLine::create([
        'invoice_id' => $header->id,
        'description' => 'Header gst receipt',
        'quantity' => 1,
        'unit_price' => 2200,
        'line_total' => 2200,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    $headerPayment = gstWorksheetPaid($entity, 'invoice_payment', 200, 0, '2025-08-16', '2025-08-16');
    $headerPayment->update(['description' => 'Header gst receipt', 'invoice_number' => 'INV-GST-HEADER']);
    InvoicePaymentAllocation::create([
        'transaction_id' => $headerPayment->id,
        'invoice_id' => $header->id,
        'amount' => 200,
    ]);

    $ordinary = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-GST-PART',
        'issue_date' => '2025-08-03',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'paid',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 1000,
        'gst_amount' => 100,
        'total_amount' => 1100,
    ]);
    InvoiceLine::create([
        'invoice_id' => $ordinary->id,
        'description' => 'Ordinary receipt',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    $ordinaryPayment = gstWorksheetPaid($entity, 'invoice_payment', 1100, 100, '2025-08-17', '2025-08-17');
    $ordinaryPayment->update(['description' => 'Ordinary receipt', 'invoice_number' => 'INV-GST-PART']);
    InvoicePaymentAllocation::create([
        'transaction_id' => $ordinaryPayment->id,
        'invoice_id' => $ordinary->id,
        'amount' => 1100,
    ]);

    $unmatched = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-GST-FREE',
        'issue_date' => '2025-08-04',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'paid',
        'is_posted' => true,
        'gst_basis' => 'none',
        'subtotal' => 200,
        'gst_amount' => 0,
        'total_amount' => 200,
    ]);
    InvoiceLine::create([
        'invoice_id' => $unmatched->id,
        'description' => 'Unmatched gst receipt',
        'quantity' => 1,
        'unit_price' => 200,
        'line_total' => 200,
        'gst_rate' => 0,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    $unmatchedPayment = gstWorksheetPaid($entity, 'invoice_payment', 200, 200, '2025-08-18', '2025-08-18');
    $unmatchedPayment->update(['description' => 'Unmatched gst receipt', 'invoice_number' => 'INV-GST-FREE']);
    InvoicePaymentAllocation::create([
        'transaction_id' => $unmatchedPayment->id,
        'invoice_id' => $unmatched->id,
        'amount' => 200,
    ]);

    $params = [
        'entity_id' => $entity->id,
        'date_from' => '2025-07-01',
        'date_to' => '2025-09-30',
        'payment_status' => 'paid',
        'cash_dated' => 1,
        'gst_activity' => 1,
    ];

    $income = $this->actingAs($user)->get(route('transactions.index', array_merge($params, [
        'direction' => 'income',
    ])));

    $income->assertOk();
    $income->assertSee('data-tx-gst-gross="3887.12"', false);
    $income->assertSee('data-tx-gst-gross="2200.00"', false);
    $income->assertSee('data-tx-gst-gross="1100.00"', false);
    $income->assertSee('data-tx-gst-gross="200.00"', false);
    $income->assertDontSee('data-tx-gst-gross="353.37"', false);
    $income->assertSee('+$353.37', false);
    $income->assertSee('353.37');
    $income->assertSee('0.00');
    $income->assertSee('1,000.00');
    $income->assertSee('100.00');

    $this->actingAs($user)->get(route('transactions.index', array_merge($params, [
        'direction' => 'expense',
    ])))->assertOk()->assertDontSee('3887.12', false);

    $this->actingAs($user)->get(route('transactions.index', array_merge($params, [
        'gst_component' => 'credits',
    ])))->assertOk()->assertDontSee('3887.12', false);

    $periods = gstWorksheetReport([$entity->id])['entities'][0]['periods'];

    expect($periods['q1']['gst_collected'])->toBe(853.37)
        ->and($periods['q1']['gst_credits'])->toBe(0.0)
        ->and($periods['q1']['sales_ex_gst'])->toBe(1000.0);

    $csv = $this->actingAs($user)->get(route('financial-reports.gst', [
        'fy' => '2025-07-01',
        'scope' => 'selected',
        'entity_ids' => [$entity->id],
        'layout' => 'quarterly',
        'format' => 'csv',
    ]));
    $csv->assertOk();
    $rows = array_map(fn (string $line): array => str_getcsv($line, escape: ''), preg_split('/\r\n|\n|\r/', trim($csv->streamedContent())) ?: []);
    $storedRow = collect($rows)->first(fn (array $row) => ($row[5] ?? '') === 'Stored gst receipt');
    $headerRow = collect($rows)->first(fn (array $row) => ($row[5] ?? '') === 'Header gst receipt');
    $ordinaryRow = collect($rows)->first(fn (array $row) => ($row[5] ?? '') === 'Ordinary receipt');
    $unmatchedRow = collect($rows)->first(fn (array $row) => ($row[5] ?? '') === 'Unmatched gst receipt');

    expect($storedRow[8])->toBe('3887.12')
        ->and($storedRow[9])->toBe('353.37')
        ->and($headerRow[8])->toBe('2200.00')
        ->and($headerRow[9])->toBe('200.00')
        ->and($ordinaryRow[8])->toBe('1100.00')
        ->and($ordinaryRow[9])->toBe('1100.00')
        ->and($unmatchedRow[8])->toBe('200.00')
        ->and($unmatchedRow[9])->toBe('200.00');
});
