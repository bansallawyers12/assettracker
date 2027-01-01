<?php

use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\User;
use App\Support\WorkingEntityScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function workingEntity(string $name): BusinessEntity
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

it('shows the header switcher on authenticated pages', function () {
    $user = User::factory()->create();
    workingEntity('Switcher Alpha Pty Ltd');

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-working-entity-switcher="desktop"', false)
        ->assertSee('data-working-entity-switcher="mobile"', false)
        ->assertSee('All entities')
        ->assertSee('Switcher Alpha Pty Ltd');
});

it('remembers one entity across dashboard invoices and reports', function () {
    $user = User::factory()->create();
    $alpha = workingEntity('Switcher Alpha Pty Ltd');
    workingEntity('Switcher Beta Pty Ltd');

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id])
        ->assertRedirect(route('dashboard'));

    expect(session(WorkingEntityScope::SESSION_KEY))->toBe($alpha->id);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Switcher Alpha Pty Ltd');

    $this->actingAs($user)
        ->get(route('invoices.index'))
        ->assertOk()
        ->assertSee('Switcher Alpha Pty Ltd');

    $this->actingAs($user)
        ->get(route('financial-reports.index'))
        ->assertOk()
        ->assertSee('Switcher Alpha Pty Ltd');
});

it('returns to all entities when the switcher is cleared', function () {
    $user = User::factory()->create();
    $alpha = workingEntity('Switcher Alpha Pty Ltd');

    $this->actingAs($user)
        ->from(route('invoices.index'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id])
        ->assertRedirect(route('invoices.index'));

    $this->actingAs($user)
        ->from(route('invoices.index'))
        ->post(route('working-entity.update'))
        ->assertRedirect(route('invoices.index'));

    expect(session()->has(WorkingEntityScope::SESSION_KEY))->toBeFalse();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('All entities');
});

it('rejects an entity that is not available', function () {
    $user = User::factory()->create();
    $closed = workingEntity('Closed Switcher Pty Ltd');
    $closed->update([
        'closed_date' => now()->toDateString(),
        'status' => 'Closed',
    ]);

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('working-entity.update'), ['entity_id' => $closed->id])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('error');

    expect(session()->has(WorkingEntityScope::SESSION_KEY))->toBeFalse();
});

it('filters invoice lists to the working entity', function () {
    $user = User::factory()->create();
    $alpha = workingEntity('Switcher Alpha Pty Ltd');
    $beta = workingEntity('Switcher Beta Pty Ltd');

    Invoice::create([
        'business_entity_id' => $alpha->id,
        'invoice_number' => 'INV-ALPHA-SWITCH',
        'issue_date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'customer_name' => 'Alpha Tenant',
        'subtotal' => 100,
        'gst_amount' => 0,
        'total_amount' => 100,
        'currency' => 'AUD',
        'status' => 'approved',
        'is_posted' => true,
    ]);
    Invoice::create([
        'business_entity_id' => $beta->id,
        'invoice_number' => 'INV-BETA-SWITCH',
        'issue_date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'customer_name' => 'Beta Tenant',
        'subtotal' => 200,
        'gst_amount' => 0,
        'total_amount' => 200,
        'currency' => 'AUD',
        'status' => 'approved',
        'is_posted' => true,
    ]);

    $this->actingAs($user)
        ->from(route('invoices.index'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id]);

    $this->actingAs($user)
        ->get(route('invoices.index'))
        ->assertOk()
        ->assertSee('INV-ALPHA-SWITCH')
        ->assertDontSee('INV-BETA-SWITCH');
});

it('drops the old page entity filter when the header choice changes', function (string $routeName, string $key, string $prefix) {
    $user = User::factory()->create();
    $alpha = workingEntity('Switcher Alpha Pty Ltd');
    $beta = workingEntity('Switcher Beta Pty Ltd');

    $this->actingAs($user)
        ->from(route($routeName, [$key => $prefix.$alpha->id, 'tab' => 'paid', 'page' => 2]))
        ->post(route('working-entity.update'), ['entity_id' => $beta->id])
        ->assertRedirect(route($routeName, ['tab' => 'paid']));

    $this->actingAs($user)->get(route($routeName, ['tab' => 'paid']))->assertOk();

    expect(session(WorkingEntityScope::SESSION_KEY))->toBe($beta->id);

    $this->actingAs($user)
        ->from(route($routeName, [$key => $prefix.$alpha->id]))
        ->post(route('working-entity.update'))
        ->assertRedirect(route($routeName));

    $this->actingAs($user)->get(route($routeName))->assertOk();

    expect(session()->has(WorkingEntityScope::SESSION_KEY))->toBeFalse();
})->with([
    'dashboard' => ['dashboard', 'entity', ''],
    'invoices' => ['invoices.index', 'entity_id', ''],
    'transactions' => ['transactions.index', 'entity_id', ''],
    'bills and tasks' => ['bills-tasks.index', 'entity_id', ''],
    'assets' => ['assets.index', 'entity_id', ''],
    'tenants' => ['tenants.index', 'entity_id', ''],
    'bank accounts' => ['bank-accounts.index', 'entity_id', ''],
    'bank overview' => ['bank-accounts.overview', 'holder', 'entity:'],
]);

it('keeps other page query values when the header choice changes', function () {
    $user = User::factory()->create();
    $alpha = workingEntity('Switcher Alpha Pty Ltd');

    $this->actingAs($user)
        ->from(route('vendors.index', ['entity_id' => 7, 'q' => 'water']))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id])
        ->assertRedirect(route('vendors.index', ['entity_id' => 7, 'q' => 'water']));
});

it('requires sign in to change the working entity', function () {
    $this->post(route('working-entity.update'), ['entity_id' => 1])
        ->assertRedirect(route('login'));
});
