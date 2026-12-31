<?php

use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Models\User;
use App\Support\WorkingEntityScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function phaseTwoEntity(string $name): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => $name,
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => strtolower(str_replace(' ', '-', $name)).'@example.test',
        'phone_number' => '0400000000',
    ]);
}

function phaseTwoInvoice(BusinessEntity $entity, string $number): Invoice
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

function phaseTwoTransaction(BusinessEntity $entity, string $description): Transaction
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

it('filters dashboard invoices and transactions to the working entity', function () {
    $user = User::factory()->create();
    $alpha = phaseTwoEntity('Phase Two Alpha Pty Ltd');
    $beta = phaseTwoEntity('Phase Two Beta Pty Ltd');

    phaseTwoInvoice($alpha, 'INV-P2-ALPHA');
    phaseTwoInvoice($beta, 'INV-P2-BETA');
    phaseTwoTransaction($alpha, 'Alpha phase two rent');
    phaseTwoTransaction($beta, 'Beta phase two rent');

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id])
        ->assertRedirect(route('dashboard'));

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Phase Two Alpha Pty Ltd')
        ->assertSee('INV-P2-ALPHA')
        ->assertDontSee('INV-P2-BETA')
        ->assertSee('entity_id='.$alpha->id, false);

    $this->actingAs($user)
        ->get(route('invoices.index'))
        ->assertOk()
        ->assertSee('INV-P2-ALPHA')
        ->assertDontSee('INV-P2-BETA');

    $this->actingAs($user)
        ->get(route('transactions.index'))
        ->assertOk()
        ->assertSee('Alpha phase two rent')
        ->assertDontSee('Beta phase two rent');
});

it('shows every entity again after the switcher is cleared', function () {
    $user = User::factory()->create();
    $alpha = phaseTwoEntity('Phase Two Clear Alpha Pty Ltd');
    $beta = phaseTwoEntity('Phase Two Clear Beta Pty Ltd');

    phaseTwoInvoice($alpha, 'INV-P2-CLEAR-ALPHA');
    phaseTwoInvoice($beta, 'INV-P2-CLEAR-BETA');
    phaseTwoTransaction($alpha, 'Alpha clear rent');
    phaseTwoTransaction($beta, 'Beta clear rent');

    $this->actingAs($user)
        ->from(route('invoices.index'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id]);

    $this->actingAs($user)
        ->from(route('invoices.index'))
        ->post(route('working-entity.update'))
        ->assertRedirect(route('invoices.index'));

    expect(session()->has(WorkingEntityScope::SESSION_KEY))->toBeFalse();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('INV-P2-CLEAR-ALPHA')
        ->assertSee('INV-P2-CLEAR-BETA');

    $this->actingAs($user)
        ->get(route('invoices.index'))
        ->assertOk()
        ->assertSee('INV-P2-CLEAR-ALPHA')
        ->assertSee('INV-P2-CLEAR-BETA');

    $this->actingAs($user)
        ->get(route('transactions.index'))
        ->assertOk()
        ->assertSee('Alpha clear rent')
        ->assertSee('Beta clear rent');
});

it('lets the dashboard view entity control update the working entity', function () {
    $user = User::factory()->create();
    $alpha = phaseTwoEntity('Phase Two View Alpha Pty Ltd');
    $beta = phaseTwoEntity('Phase Two View Beta Pty Ltd');

    phaseTwoInvoice($alpha, 'INV-P2-VIEW-ALPHA');
    phaseTwoInvoice($beta, 'INV-P2-VIEW-BETA');

    $this->actingAs($user)
        ->get(route('dashboard', ['entity' => $beta->id]))
        ->assertOk()
        ->assertSee('INV-P2-VIEW-BETA')
        ->assertDontSee('INV-P2-VIEW-ALPHA');

    expect(session(WorkingEntityScope::SESSION_KEY))->toBe($beta->id);

    $this->actingAs($user)
        ->get(route('invoices.index'))
        ->assertOk()
        ->assertSee('INV-P2-VIEW-BETA')
        ->assertDontSee('INV-P2-VIEW-ALPHA');
});

it('keeps an entity invoice list on that entity', function () {
    $user = User::factory()->create();
    $alpha = phaseTwoEntity('Phase Two Nested Alpha Pty Ltd');
    $beta = phaseTwoEntity('Phase Two Nested Beta Pty Ltd');

    phaseTwoInvoice($alpha, 'INV-P2-NESTED-ALPHA');
    phaseTwoInvoice($beta, 'INV-P2-NESTED-BETA');

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id]);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.index', $beta))
        ->assertOk()
        ->assertSee('INV-P2-NESTED-BETA')
        ->assertDontSee('INV-P2-NESTED-ALPHA');
});
