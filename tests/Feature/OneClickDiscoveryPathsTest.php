<?php

use Tests\TestCase;

uses(TestCase::class);

it('includes all 1-click destinations in top navigation', function () {
    $nav = file_get_contents(resource_path('views/layouts/navigation.blade.php'));

    // Top nav 1-click links
    expect($nav)->toContain("route('dashboard')")
        ->and($nav)->toContain("route('invoices.index')")
        ->and($nav)->toContain("route('bills-tasks.index')")
        ->and($nav)->toContain("route('emails.index')")
        ->and($nav)->toContain("route('financial-reports.index')")
        ->and($nav)->toContain("route('portfolio.index')")
        ->and($nav)->toContain("route('bank-accounts.overview')");
});

it('keeps money overview links on the dashboard and leaves directory hubs in the nav', function () {
    $dashboard = file_get_contents(resource_path('views/dashboard.blade.php'));
    $overview = file_get_contents(resource_path('views/partials/dashboard-overview.blade.php'));
    $nav = file_get_contents(resource_path('views/layouts/navigation.blade.php'));

    expect($overview)->toContain("route('invoices.index')")
        ->and($overview)->toContain("route('financial-reports.index')")
        ->and($overview)->toContain("route('bank-accounts.overview')")
        ->and($dashboard)->toContain("route('bills-tasks.index'")
        ->and($dashboard)->not->toContain('Entities & Portfolio')
        ->and($dashboard)->not->toContain('Accounting & Finance')
        ->and($dashboard)->not->toContain('Quick Actions');

    expect($nav)->toContain("route('business-entities.index')")
        ->and($nav)->toContain("route('assets.index')")
        ->and($nav)->toContain("route('persons.index')")
        ->and($nav)->toContain("route('tenants.index')")
        ->and($nav)->toContain("route('chart-of-accounts.index')")
        ->and($nav)->toContain("route('bank-accounts.index')")
        ->and($nav)->toContain("route('transactions.index')")
        ->and($nav)->toContain("route('vendors.index')")
        ->and($nav)->toContain("route('invoices.index')")
        ->and($nav)->toContain("route('portfolio.index')")
        ->and($nav)->toContain("route('financial-reports.index')");
});
