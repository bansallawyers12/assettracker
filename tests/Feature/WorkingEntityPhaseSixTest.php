<?php

use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Models\User;
use App\Support\WorkingEntityScope;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function phaseSixEntity(string $name): BusinessEntity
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

function phaseSixInvoice(BusinessEntity $entity, string $number): Invoice
{
    return Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => $number,
        'issue_date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'customer_name' => $entity->legal_name.' Tenant',
        'subtotal' => 100,
        'gst_amount' => 0,
        'total_amount' => 100,
        'currency' => 'AUD',
        'status' => 'approved',
        'is_posted' => true,
    ]);
}

function phaseSixTransaction(BusinessEntity $entity, string $description): Transaction
{
    return Transaction::create([
        'business_entity_id' => $entity->id,
        'date' => now()->toDateString(),
        'amount' => 110,
        'description' => $description,
        'transaction_type' => 'rental_income',
        'payment_status' => 'paid',
        'paid_at' => now()->toDateString(),
    ]);
}

it('removes duplicate entity pickers and lets the header drive the pages', function () {
    $user = User::factory()->create();
    $alpha = phaseSixEntity('Phase Six Alpha Pty Ltd');
    $beta = phaseSixEntity('Phase Six Beta Pty Ltd');

    phaseSixInvoice($alpha, 'INV-P6-ALPHA');
    phaseSixInvoice($beta, 'INV-P6-BETA');
    phaseSixTransaction($alpha, 'Alpha phase six rent');
    phaseSixTransaction($beta, 'Beta phase six rent');

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id])
        ->assertRedirect(route('dashboard'));

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-dashboard-entity-filter', false)
        ->assertSee('INV-P6-ALPHA')
        ->assertDontSee('INV-P6-BETA');

    $this->actingAs($user)
        ->get(route('invoices.index'))
        ->assertOk()
        ->assertDontSee('id="invoice_filter_entity"', false)
        ->assertSee('INV-P6-ALPHA')
        ->assertDontSee('INV-P6-BETA');

    $this->actingAs($user)
        ->get(route('transactions.index'))
        ->assertOk()
        ->assertDontSee('id="global_tx_filter_entity"', false)
        ->assertSee('Alpha phase six rent')
        ->assertDontSee('Beta phase six rent');
});

it('keeps report entity scope and the bank overview holder filter', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $alpha = phaseSixEntity('Phase Six Scope Alpha Pty Ltd');
    $beta = phaseSixEntity('Phase Six Scope Beta Pty Ltd');

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id]);

    $this->actingAs($user)
        ->get(route('financial-reports.gst', [
            'scope' => 'selected',
            'entity_ids' => [$alpha->id, $beta->id],
        ]))
        ->assertOk()
        ->assertSee('data-report-entity-scope-picker', false)
        ->assertViewHas('report', function (array $report) use ($alpha, $beta): bool {
            $ids = $report['forms_entity_ids'] ?? [];
            sort($ids);

            return ($report['forms_scope'] ?? null) === 'selected'
                && $ids === [$alpha->id, $beta->id];
        });

    expect(session(WorkingEntityScope::SESSION_KEY))->toBe($alpha->id);

    $this->actingAs($user)
        ->get(route('bank-accounts.overview'))
        ->assertOk()
        ->assertSee('data-bank-overview-holder-filter', false)
        ->assertSee('View holder');
});

it('describes the header switcher in the help guide', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('help.panel', ['route' => 'dashboard']))
        ->assertOk()
        ->assertSee('Choose')
        ->assertSee('All entities')
        ->assertDontSee('View entity');

    $this->actingAs($user)
        ->get(route('help.index'))
        ->assertOk()
        ->assertSee('Choose the entity once in the menu beside Help')
        ->assertSee('View holder');
});
