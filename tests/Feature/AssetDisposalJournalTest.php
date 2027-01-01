<?php

use App\Models\Asset;
use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Transaction;
use App\Models\User;
use App\Services\DepreciationPostingService;
use App\Services\InvoicePostingService;
use App\Support\PostedJournalReport;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function disposalEntity(): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => 'Disposal Test Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'disposal@example.test',
        'phone_number' => '0400000000',
    ]);
}

function disposalCar(BusinessEntity $entity, array $overrides = []): Asset
{
    return Asset::create(array_merge([
        'business_entity_id' => $entity->id,
        'asset_type' => 'Car',
        'name' => 'Work ute',
        'acquisition_date' => '2024-07-01',
        'acquisition_cost' => 20000,
        'current_value' => 14000,
        'status' => 'Active',
        'is_depreciable' => true,
        'depreciation_method' => 'straight_line',
        'useful_life_years' => null,
        'residual_value' => 0,
        'accumulated_depreciation' => 8000,
        'book_value' => 12000,
    ], $overrides));
}

/**
 * @return array<string, array{0: float, 1: float}>
 */
function disposalJournalTotals(JournalEntry $entry): array
{
    $totals = [];

    foreach ($entry->journalLines()->with('chartOfAccount')->get() as $line) {
        $code = (string) $line->chartOfAccount?->account_code;
        $totals[$code] = [
            round(($totals[$code][0] ?? 0) + (float) $line->debit_amount, 2),
            round(($totals[$code][1] ?? 0) + (float) $line->credit_amount, 2),
        ];
    }

    return $totals;
}

function activeDisposalJournal(Asset $asset): ?JournalEntry
{
    return JournalEntry::query()
        ->where('source_type', Asset::class)
        ->where('source_id', $asset->id)
        ->where('reference_number', 'like', 'DISP-'.$asset->id.'%')
        ->whereNull('reverses_journal_entry_id')
        ->whereDoesntHave('reversedBy')
        ->latest('id')
        ->first();
}

it('posts a disposal journal that clears cost and depreciation and records a gain', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = disposalEntity();
    $asset = disposalCar($entity);

    $this->actingAs($user)
        ->patch(route('business-entities.assets.update', [$entity, $asset]), [
            'asset_type' => 'Car',
            'name' => 'Work ute',
            'acquisition_date' => '2024-07-01',
            'acquisition_cost' => 20000,
            'current_value' => 14000,
            'status' => 'Sold',
            'is_depreciable' => 1,
            'disposal_date' => '2026-08-15',
            'disposal_amount' => 15000,
        ])
        ->assertRedirect();

    $asset->refresh();
    $journal = activeDisposalJournal($asset);

    expect($journal)->not->toBeNull()
        ->and($journal->entry_date->toDateString())->toBe('2026-08-15')
        ->and(app(PostedJournalReport::class)->sourceLabel($journal))->toBe('Disposal');

    $totals = disposalJournalTotals($journal);

    expect($totals['1590'] ?? null)->toBe([8000.0, 0.0])
        ->and($totals['1500'] ?? null)->toBe([0.0, 20000.0])
        ->and($totals['4900'] ?? null)->toBe([15000.0, 0.0])
        ->and($totals['4910'] ?? null)->toBe([0.0, 3000.0])
        ->and($totals)->not->toHaveKey('1100')
        ->and($totals)->not->toHaveKey('1130')
        ->and((float) $asset->book_value)->toBe(0.0);
});

it('posts a loss on disposal and keeps cash on the bank sale transaction', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = disposalEntity();
    $bank = BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '11112222',
        'account_name' => 'Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ]);
    $asset = disposalCar($entity);

    $sale = Transaction::create([
        'business_entity_id' => $entity->id,
        'asset_id' => $asset->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-08-15',
        'paid_at' => '2026-08-15',
        'amount' => 9000,
        'description' => 'Sold work ute',
        'transaction_type' => 'asset_sales',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_status' => 'gst_free',
    ]);

    $this->actingAs($user)
        ->patch(route('business-entities.assets.update', [$entity, $asset]), [
            'asset_type' => 'Car',
            'name' => 'Work ute',
            'acquisition_date' => '2024-07-01',
            'acquisition_cost' => 20000,
            'current_value' => 9000,
            'status' => 'Sold',
            'is_depreciable' => 1,
            'disposal_date' => '2026-08-15',
            'disposal_amount' => 9000,
        ])
        ->assertRedirect();

    $saleJournal = JournalEntry::query()
        ->where('source_type', Transaction::class)
        ->where('source_id', $sale->id)
        ->first();
    $disposal = activeDisposalJournal($asset->fresh());

    expect($saleJournal)->not->toBeNull()
        ->and($disposal)->not->toBeNull();

    $saleTotals = disposalJournalTotals($saleJournal);
    $disposalTotals = disposalJournalTotals($disposal);

    expect($saleTotals['1100'] ?? null)->toBe([9000.0, 0.0])
        ->and($saleTotals['4900'] ?? null)->toBe([0.0, 9000.0])
        ->and($disposalTotals['1100'] ?? null)->toBeNull()
        ->and($disposalTotals['1590'] ?? null)->toBe([8000.0, 0.0])
        ->and($disposalTotals['1500'] ?? null)->toBe([0.0, 20000.0])
        ->and($disposalTotals['4900'] ?? null)->toBe([9000.0, 0.0])
        ->and($disposalTotals['5910'] ?? null)->toBe([3000.0, 0.0]);
});

it('keeps invoice receivable cash off the disposal journal', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $entity = disposalEntity();
    $asset = disposalCar($entity, [
        'status' => 'Sold',
        'disposal_date' => '2026-08-15',
        'disposal_amount' => 15000,
    ]);

    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'asset_id' => $asset->id,
        'invoice_number' => 'INV-DISP-1',
        'issue_date' => '2026-08-15',
        'due_date' => '2026-08-22',
        'customer_name' => 'Buyer',
        'subtotal' => 15000,
        'gst_amount' => 0,
        'gst_basis' => 'none',
        'total_amount' => 15000,
        'currency' => 'AUD',
        'status' => 'draft',
        'is_posted' => false,
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Sale of work ute',
        'quantity' => 1,
        'unit_price' => 15000,
        'line_total' => 15000,
        'gst_rate' => 0,
        'account_code' => '4900',
    ]);

    app(InvoicePostingService::class)->post($invoice->fresh(['lines']));

    $invoiceJournal = JournalEntry::query()
        ->where('source_type', Invoice::class)
        ->where('source_id', $invoice->id)
        ->first();
    $disposal = activeDisposalJournal($asset->fresh());

    expect($invoiceJournal)->not->toBeNull()
        ->and($disposal)->not->toBeNull();

    $invoiceTotals = disposalJournalTotals($invoiceJournal);
    $disposalTotals = disposalJournalTotals($disposal);

    expect($invoiceTotals['1130'] ?? null)->toBe([15000.0, 0.0])
        ->and($invoiceTotals['4900'] ?? null)->toBe([0.0, 15000.0])
        ->and($disposalTotals['1130'] ?? null)->toBeNull()
        ->and($disposalTotals['1100'] ?? null)->toBeNull()
        ->and($disposalTotals['4900'] ?? null)->toBe([15000.0, 0.0])
        ->and($disposalTotals['4910'] ?? null)->toBe([0.0, 3000.0]);
});

it('does not post a disposal journal when a non-depreciable property is marked sold', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = disposalEntity();
    $asset = Asset::create([
        'business_entity_id' => $entity->id,
        'asset_type' => 'House Owned',
        'name' => 'Family home',
        'acquisition_date' => '2020-01-01',
        'acquisition_cost' => 500000,
        'current_value' => 700000,
        'status' => 'Active',
        'is_depreciable' => false,
    ]);

    $this->actingAs($user)
        ->patch(route('business-entities.assets.update', [$entity, $asset]), [
            'asset_type' => 'House Owned',
            'name' => 'Family home',
            'acquisition_date' => '2020-01-01',
            'acquisition_cost' => 500000,
            'current_value' => 700000,
            'status' => 'Sold',
            'is_depreciable' => 0,
        ])
        ->assertRedirect();

    expect(activeDisposalJournal($asset->fresh()))->toBeNull();
});

it('reverses the disposal journal when the asset is no longer sold', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = disposalEntity();
    $asset = disposalCar($entity);

    $payload = [
        'asset_type' => 'Car',
        'name' => 'Work ute',
        'acquisition_date' => '2024-07-01',
        'acquisition_cost' => 20000,
        'current_value' => 14000,
        'status' => 'Sold',
        'is_depreciable' => 1,
        'disposal_date' => '2026-08-15',
        'disposal_amount' => 15000,
    ];

    $this->actingAs($user)
        ->patch(route('business-entities.assets.update', [$entity, $asset]), $payload)
        ->assertRedirect();

    $this->actingAs($user)
        ->patch(route('business-entities.assets.update', [$entity, $asset]), array_merge($payload, [
            'status' => 'Active',
        ]))
        ->assertRedirect();

    $original = JournalEntry::query()
        ->where('reference_number', 'DISP-'.$asset->id)
        ->first();

    expect($original)->not->toBeNull()
        ->and($original->reversedBy()->exists())->toBeTrue()
        ->and(activeDisposalJournal($asset->fresh()))->toBeNull()
        ->and((float) $asset->fresh()->book_value)->toBe(12000.0);

    $net1500 = JournalLine::query()
        ->whereHas('journalEntry', fn ($query) => $query->where('business_entity_id', $entity->id)->where('is_posted', true))
        ->whereHas('chartOfAccount', fn ($query) => $query->where('account_code', '1500'))
        ->selectRaw('COALESCE(SUM(debit_amount - credit_amount), 0) as net')
        ->value('net');

    expect(round((float) $net1500, 2))->toBe(0.0);
});

it('skips monthly depreciation after the asset is sold', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $entity = disposalEntity();
    $asset = disposalCar($entity, [
        'status' => 'Sold',
        'disposal_date' => '2026-08-15',
        'disposal_amount' => 15000,
        'accumulated_depreciation' => 8000,
    ]);

    $result = app(DepreciationPostingService::class)->postMonthlyForDate(now()->setDate(2026, 8, 31));

    expect($result['posted'])->toBe(0)
        ->and(JournalEntry::query()->where('reference_number', 'like', 'DEP-'.$asset->id.'-%')->exists())->toBeFalse();
});

it('returns a redirect url when an asset is created over json', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = disposalEntity();

    $this->actingAs($user)
        ->postJson(route('business-entities.assets.store', $entity), [
            'asset_type' => 'Car',
            'name' => 'Yard ute',
            'acquisition_date' => '2026-07-01',
            'acquisition_cost' => 18000,
            'current_value' => 18000,
            'status' => 'Active',
            'is_depreciable' => 1,
        ])
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('redirect_url', route('business-entities.show', $entity).'#tab_assets');
});

it('requires sale date and proceeds when a car is marked sold', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = disposalEntity();
    $asset = disposalCar($entity);

    $this->actingAs($user)
        ->from(route('business-entities.assets.edit', [$entity, $asset]))
        ->patch(route('business-entities.assets.update', [$entity, $asset]), [
            'asset_type' => 'Car',
            'name' => 'Work ute',
            'acquisition_date' => '2024-07-01',
            'acquisition_cost' => 20000,
            'current_value' => 14000,
            'status' => 'Sold',
            'is_depreciable' => 1,
        ])
        ->assertRedirect(route('business-entities.assets.edit', [$entity, $asset]))
        ->assertSessionHasErrors(['disposal_date', 'disposal_amount']);
});
