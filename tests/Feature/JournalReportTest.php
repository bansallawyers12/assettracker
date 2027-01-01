<?php

use App\Models\Asset;
use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ManualJournalEntryService;
use App\Support\ManualJournalRegister;
use App\Support\PostedJournalReport;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function journalReportEntity(): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => 'Journal Report Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'journal-report@example.test',
        'phone_number' => '0400000000',
    ]);
}

it('lists every posted journal in date order and leaves the manual register unchanged', function () {
    $this->seed(ChartOfAccountSeeder::class);
    config(['security.headers.force_https' => false]);

    $user = User::factory()->create();
    $entity = journalReportEntity();
    $entity->update(['user_id' => $user->id]);
    $bank = BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '11112222',
        'account_name' => 'Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ]);

    $this->actingAs($user)->post(route('business-entities.invoices.store', $entity), [
        'invoice_number' => 'INV'.$entity->id.'-202608001',
        'issue_date' => '2026-08-03',
        'due_date' => '2026-08-10',
        'customer_name' => 'Alex Tenant',
        'currency' => 'AUD',
        'gst_basis' => 'none',
        'gst_percent' => 0,
        'save_and_post' => 1,
        'lines' => [
            [
                'description' => 'August rent invoice',
                'quantity' => 1,
                'unit_price' => 800,
                'account_code' => '4100',
            ],
        ],
    ])->assertRedirect();

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-08-08',
        'paid_at' => '2026-08-08',
        'amount' => 120,
        'description' => 'Paid water bill',
        'transaction_type' => 'water_service_expenses',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_status' => 'gst_free',
    ]);

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-08-09',
        'paid_at' => '2026-08-09',
        'amount' => 800,
        'description' => 'Invoice receipt',
        'transaction_type' => 'rental_income',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_status' => 'gst_free',
    ]);

    $asset = Asset::create([
        'business_entity_id' => $entity->id,
        'user_id' => $user->id,
        'asset_type' => 'House Owned',
        'name' => 'Report property',
        'acquisition_date' => '2026-07-01',
        'acquisition_cost' => 12000,
        'current_value' => 12000,
        'status' => 'Active',
        'is_depreciable' => true,
        'depreciation_method' => 'straight_line',
        'useful_life_years' => 10,
        'residual_value' => 0,
        'accumulated_depreciation' => 0,
    ]);

    $depreciation = app(ManualJournalEntryService::class)->post(
        $entity,
        '2026-08-31',
        'Depreciation — '.$asset->name,
        [
            ['chart_of_account_id' => ChartOfAccount::query()->where('account_code', '5195')->value('id'), 'debit' => 100.0, 'credit' => 0.0],
            ['chart_of_account_id' => ChartOfAccount::query()->where('account_code', '1590')->value('id'), 'debit' => 0.0, 'credit' => 100.0],
        ],
        'DEP-'.$asset->id.'-2026-08'
    );
    $depreciation->source_type = Asset::class;
    $depreciation->source_id = $asset->id;
    $depreciation->save();

    $manual = app(ManualJournalEntryService::class)->post(
        $entity,
        '2026-08-15',
        'Manual adjustment',
        [
            ['chart_of_account_id' => ChartOfAccount::query()->where('account_code', '1100')->value('id'), 'debit' => 25.0, 'credit' => 0.0],
            ['chart_of_account_id' => ChartOfAccount::query()->where('account_code', '3190')->value('id'), 'debit' => 0.0, 'credit' => 25.0],
        ],
        'MAN-REPORT001'
    );

    expect(Invoice::query()->where('business_entity_id', $entity->id)->where('is_posted', true)->exists())->toBeTrue()
        ->and(JournalEntry::query()->where('source_type', Asset::class)->where('source_id', $asset->id)->exists())->toBeTrue();

    $report = app(PostedJournalReport::class)->paginateForEntities(
        [$entity->id],
        '2026-08-01',
        '2026-08-31'
    );

    $sources = $report['entries']->getCollection()->map(
        fn (JournalEntry $entry) => app(PostedJournalReport::class)->sourceLabel($entry)
    );

    expect($report['entry_count'])->toBeGreaterThanOrEqual(5)
        ->and($sources)->toContain('Invoice')
        ->and($sources)->toContain('Transaction')
        ->and($sources)->toContain('Depreciation')
        ->and($sources)->toContain('Manual')
        ->and($report['entries']->first()->entry_date->toDateString())->toBe('2026-08-03');

    $manualRegister = app(ManualJournalRegister::class)->listForEntities(
        [$entity->id],
        '2026-08-01',
        '2026-08-31'
    );
    expect($manualRegister['entries']->pluck('id')->all())->toBe([$manual->id]);

    $this->actingAs($user)
        ->get(route('financial-reports.journal-report', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
        ]))
        ->assertOk()
        ->assertSee('Journal report')
        ->assertSee('asset disposals')
        ->assertSee('Invoice')
        ->assertSee('Transaction')
        ->assertSee('Depreciation')
        ->assertSee('Manual adjustment')
        ->assertSee('Paid water bill');

    $csv = $this->actingAs($user)
        ->get(route('financial-reports.journal-report', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
            'format' => 'csv',
        ]));

    $csv->assertOk();
    expect($csv->streamedContent())
        ->toContain('Journal Report')
        ->toContain('Manual adjustment')
        ->toContain('Paid water bill');
});
