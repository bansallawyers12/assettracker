<?php

use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\ManualJournalEntryService;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function reviewEntity(string $name): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => $name,
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => strtolower(str_replace(' ', '-', $name)).'@example.test',
        'phone_number' => '0400000000',
        'gst_registered' => true,
        'bas_reporting_frequency' => 'quarterly',
    ]);
}

function reviewJournal(BusinessEntity $entity, string $reference): JournalEntry
{
    $bank = ChartOfAccount::query()->where('account_code', '1100')->firstOrFail();
    $equity = ChartOfAccount::query()->where('account_code', '3190')->firstOrFail();

    return app(ManualJournalEntryService::class)->post(
        $entity,
        '2026-08-15',
        'Review manual journal',
        [
            ['chart_of_account_id' => $bank->id, 'debit' => 100.0, 'credit' => 0.0],
            ['chart_of_account_id' => $equity->id, 'debit' => 0.0, 'credit' => 100.0],
        ],
        $reference
    );
}

it('shows all entities on the reports page after the header is cleared', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $alpha = reviewEntity('Review Hub Alpha Pty Ltd');
    reviewEntity('Review Hub Beta Pty Ltd');

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id]);

    $this->actingAs($user)->get(route('financial-reports.gst'))->assertOk();

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('working-entity.update'));

    $this->actingAs($user)
        ->get(route('financial-reports.index'))
        ->assertOk()
        ->assertSee("scope: 'all'", false);
});

it('forgets an earlier report selection when the header choice changes', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $alpha = reviewEntity('Review Stale Alpha Pty Ltd');
    $beta = reviewEntity('Review Stale Beta Pty Ltd');

    $this->actingAs($user)
        ->get(route('financial-reports.gst', [
            'scope' => 'selected',
            'entity_ids' => [$alpha->id, $beta->id],
        ]))
        ->assertOk();

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id]);

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('working-entity.update'));

    $this->actingAs($user)
        ->get(route('financial-reports.index'))
        ->assertOk()
        ->assertSee("scope: 'all'", false);
});

it('opens and saves a journal of another entity while one entity is selected', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $alpha = reviewEntity('Review Journal Alpha Pty Ltd');
    $beta = reviewEntity('Review Journal Beta Pty Ltd');
    $entry = reviewJournal($beta, 'MAN-REVIEW001');
    $bank = ChartOfAccount::query()->where('account_code', '1100')->firstOrFail();
    $equity = ChartOfAccount::query()->where('account_code', '3190')->firstOrFail();

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id]);

    $this->actingAs($user)
        ->get(route('financial-reports.journal-entries.show', $entry))
        ->assertOk()
        ->assertSee('MAN-REVIEW001');

    $this->actingAs($user)
        ->get(route('financial-reports.journal-entries.edit', $entry))
        ->assertOk();

    $this->actingAs($user)
        ->put(route('financial-reports.journal-entries.update', $entry), [
            'business_entity_id' => $beta->id,
            'entry_date' => '2026-08-17',
            'description' => 'Review updated journal',
            'reference_number' => 'MAN-REVIEW001',
            'lines' => [
                ['chart_of_account_id' => $bank->id, 'debit' => 200, 'credit' => 0],
                ['chart_of_account_id' => $equity->id, 'debit' => 0, 'credit' => 200],
            ],
        ])
        ->assertRedirect();

    expect((float) $entry->refresh()->total_debit)->toBe(200.0);

    $this->actingAs($user)
        ->get(route('financial-reports.journal-entries.index'))
        ->assertOk()
        ->assertViewHas('report', fn (array $report): bool => ($report['forms_entity_ids'] ?? []) === [$alpha->id]);
});

it('names the selected entity on the invoice and transaction lists', function () {
    $user = User::factory()->create();
    $alpha = reviewEntity('Review List Alpha Pty Ltd');

    $this->actingAs($user)
        ->get(route('invoices.index'))
        ->assertOk()
        ->assertDontSee('data-working-entity-hint', false);

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id]);

    $this->actingAs($user)
        ->get(route('invoices.index'))
        ->assertOk()
        ->assertSee('data-working-entity-hint="'.$alpha->id.'"', false)
        ->assertSee('No invoices for Review List Alpha Pty Ltd')
        ->assertDontSee('Try clearing filters');

    $this->actingAs($user)
        ->get(route('transactions.index'))
        ->assertOk()
        ->assertSee('data-working-entity-hint="'.$alpha->id.'"', false)
        ->assertDontSee('Portfolio-wide income and expenses');
});
