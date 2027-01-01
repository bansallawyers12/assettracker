<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('puts persons tenants and vendors under contacts', function () {
    $nav = file_get_contents(resource_path('views/layouts/navigation.blade.php'));

    expect($nav)->toContain("{{ __('Contacts') }}")
        ->and($nav)->toContain("route('persons.index')")
        ->and($nav)->toContain("route('tenants.index')")
        ->and($nav)->toContain("route('vendors.index')");

    $accountingPos = strpos($nav, '{{-- Accounting Dropdown --}}');
    $contactsPos = strpos($nav, '{{-- Contacts Dropdown --}}');
    $entitiesPos = strpos($nav, '{{-- Entities Dropdown --}}');

    expect($accountingPos)->not->toBeFalse()
        ->and($contactsPos)->toBeGreaterThan($accountingPos)
        ->and($entitiesPos)->toBeGreaterThan($contactsPos);

    $accountingBlock = substr($nav, $accountingPos, $contactsPos - $accountingPos);
    $contactsBlock = substr($nav, $contactsPos, $entitiesPos - $contactsPos);
    $entitiesBlock = substr($nav, $entitiesPos, strpos($nav, 'id="mobile-primary-nav"') - $entitiesPos);

    expect($accountingBlock)->not->toContain("route('vendors.index')")
        ->and($contactsBlock)->toContain("route('persons.index')")
        ->and($contactsBlock)->toContain("route('tenants.index')")
        ->and($contactsBlock)->toContain("route('vendors.index')")
        ->and($entitiesBlock)->not->toContain("route('persons.index')");
});

it('renders the contacts menu for an authenticated user', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Contacts')
        ->assertSee(route('persons.index'), false)
        ->assertSee(route('tenants.index'), false)
        ->assertSee(route('vendors.index'), false);
});
