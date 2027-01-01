<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('puts invoices on the top bar and groups tax reports and accounting', function () {
    $nav = file_get_contents(resource_path('views/layouts/navigation.blade.php'));
    $desktopStart = strpos($nav, '{{-- Desktop nav links (sm+) --}}');
    $mobileStart = strpos($nav, 'id="mobile-primary-nav"');

    expect($desktopStart)->not->toBeFalse()
        ->and($mobileStart)->not->toBeFalse();

    $desktopNav = substr($nav, $desktopStart, $mobileStart - $desktopStart);
    $mobileNav = substr($nav, $mobileStart);

    expect($desktopNav)->toContain("route('invoices.index')")
        ->and($desktopNav)->toContain("{{ __('Invoices') }}")
        ->and($desktopNav)->toContain("{{ __('Tax') }}")
        ->and($desktopNav)->toContain("route('financial-reports.gst')")
        ->and($desktopNav)->toContain("route('financial-reports.ato-lodgements')")
        ->and($desktopNav)->toContain("route('financial-reports.journal-entries.index')")
        ->and($desktopNav)->toContain("route('financial-reports.profit-loss')")
        ->and($desktopNav)->toContain("route('financial-reports.balance-sheet')")
        ->and($desktopNav)->toContain("route('financial-reports.trial-balance')")
        ->and($desktopNav)->toContain("route('financial-reports.index')")
        ->and($desktopNav)->toContain("{{ __('Bills & tasks') }}")
        ->and($desktopNav)->toContain("{{ __('Bank overview') }}")
        ->and($desktopNav)->toContain("{{ __('Entities') }}")
        ->and($desktopNav)->toContain("{{ __('Portfolio') }}")
        ->and($desktopNav)->toContain("{{ __('Emails') }}")
        ->and($desktopNav)->toContain("{{ __('More') }}")
        ->and($desktopNav)->toContain("{{ __('Contacts') }}");

    $accountingPos = strpos($desktopNav, '{{-- Accounting Dropdown --}}');
    $taxPos = strpos($desktopNav, '{{-- Tax Dropdown --}}');
    $reportsPos = strpos($desktopNav, '{{-- Reports Dropdown --}}');
    $contactsPos = strpos($desktopNav, '{{-- Contacts Dropdown --}}');
    $entitiesPos = strpos($desktopNav, '{{-- Entities Dropdown --}}');

    expect($accountingPos)->not->toBeFalse()
        ->and($taxPos)->toBeGreaterThan($accountingPos)
        ->and($reportsPos)->toBeGreaterThan($taxPos)
        ->and($contactsPos)->toBeGreaterThan($reportsPos)
        ->and($entitiesPos)->toBeGreaterThan($contactsPos);

    $accountingBlock = substr($desktopNav, $accountingPos, $taxPos - $accountingPos);
    $taxBlock = substr($desktopNav, $taxPos, $reportsPos - $taxPos);
    $contactsBlock = substr($desktopNav, $contactsPos, $entitiesPos - $contactsPos);
    $entitiesBlock = substr($desktopNav, $entitiesPos);

    expect($accountingBlock)->toContain("route('bank-accounts.index')")
        ->and($accountingBlock)->toContain("route('transactions.index')")
        ->and($accountingBlock)->toContain("route('chart-of-accounts.index')")
        ->and($accountingBlock)->toContain("route('financial-reports.journal-entries.index')")
        ->and($accountingBlock)->not->toContain("route('vendors.index')")
        ->and($accountingBlock)->not->toContain("route('invoices.index')")
        ->and($taxBlock)->toContain("route('financial-reports.gst')")
        ->and($taxBlock)->toContain("route('financial-reports.ato-lodgements')")
        ->and($contactsBlock)->toContain("route('persons.index')")
        ->and($contactsBlock)->toContain("route('tenants.index')")
        ->and($contactsBlock)->toContain("route('vendors.index')")
        ->and($entitiesBlock)->toContain("route('business-entities.index')")
        ->and($entitiesBlock)->toContain("route('assets.index')")
        ->and($entitiesBlock)->toContain("! request()->routeIs('assets.financials')")
        ->and($entitiesBlock)->not->toContain("route('persons.index')")
        ->and($entitiesBlock)->not->toContain("route('financial-reports.ato-lodgements')");

    expect($mobileNav)->toContain("{{ __('Invoices') }}")
        ->and($mobileNav)->toContain("{{ __('Tax') }}")
        ->and($mobileNav)->toContain("route('financial-reports.gst')")
        ->and($mobileNav)->toContain("route('financial-reports.ato-lodgements')")
        ->and($mobileNav)->toContain("route('financial-reports.journal-entries.index')")
        ->and($mobileNav)->toContain("route('financial-reports.profit-loss')")
        ->and($mobileNav)->toContain("{{ __('Accounting') }}")
        ->and($mobileNav)->toContain("{{ __('Contacts') }}");
});

it('renders the rearranged top bar for an authenticated user', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Invoices')
        ->assertSee('Tax')
        ->assertSee('Bills & tasks')
        ->assertSee('Bank overview')
        ->assertSee('Contacts')
        ->assertSee(route('invoices.index'), false)
        ->assertSee(route('financial-reports.gst'), false)
        ->assertSee(route('financial-reports.ato-lodgements'), false)
        ->assertSee(route('financial-reports.profit-loss'), false)
        ->assertSee(route('financial-reports.journal-entries.index'), false)
        ->assertSee(route('tenants.index'), false);
});
