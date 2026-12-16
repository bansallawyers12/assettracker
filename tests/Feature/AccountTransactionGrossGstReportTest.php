<?php

use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\JournalLine;
use App\Models\User;
use App\Services\FinancialReportService;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('shows gross and gst on account transactions without changing the posted balance', function () {
    config(['security.headers.force_https' => false]);
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Gross GST Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'gross-gst@example.test',
        'phone_number' => '0400000000',
    ]);

    $response = $this->actingAs($user)->post(route('business-entities.invoices.store', $entity), [
        'invoice_number' => 'INV'.$entity->id.'-202609001',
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
    ]);

    $response->assertRedirect();
    expect(session('errors')?->all() ?? [])->toBe([])
        ->and(session('error'))->toBeNull();

    $invoice = Invoice::query()->where('business_entity_id', $entity->id)->first();
    expect($invoice)->not->toBeNull()
        ->and((bool) $invoice->is_posted)->toBeTrue();

    $postedCodes = JournalLine::query()->with('chartOfAccount')->get()
        ->map(fn (JournalLine $line) => $line->chartOfAccount?->account_code)
        ->all();
    expect($postedCodes)->toContain('4100');

    $rentAccount = ChartOfAccount::query()->where('account_code', '4100')->firstOrFail();
    $report = app(FinancialReportService::class)->generateAccountTransactions(
        $entity->id,
        '2026-09-01',
        '2026-09-30',
        [$rentAccount->id]
    );

    $block = $report['accounts'][0];
    $line = $block['lines'][0];

    expect($block['account']->account_code)->toBe('4100')
        ->and($line['credit'])->toBe(1000.0)
        ->and($line['debit'])->toBeNull()
        ->and($line['gross'])->toBe(1100.0)
        ->and($line['gst'])->toBe(100.0)
        ->and($line['running_balance'])->toBe(-1000.0)
        ->and($block['closing_balance'])->toBe(-1000.0);

    $profitLoss = app(FinancialReportService::class)->generateProfitLoss($entity->id, '2026-09-01', '2026-09-30');

    expect(round(-$profitLoss['income']['total'], 2))->toBe(1000.0)
        ->and(round($profitLoss['net_profit'], 2))->toBe(1000.0);

    $this->actingAs($user)
        ->get(route('financial-reports.account-transactions', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'start_date' => '2026-09-01',
            'end_date' => '2026-09-30',
            'account_ids' => [$rentAccount->id],
        ]))
        ->assertOk()
        ->assertSee('Gross', false)
        ->assertSee('GST', false)
        ->assertSee('1,000.00', false)
        ->assertSee('1,100.00', false)
        ->assertSee('100.00', false)
        ->assertSee('-1,000.00', false);
});
