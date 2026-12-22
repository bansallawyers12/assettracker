<?php

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

uses(TestCase::class);

it('does not register removed legacy routes', function (string $name) {
    expect(Route::has($name))->toBeFalse();
})->with([
    'bank-import.index',
    'business-entities.bank-import.process',
    'business-entities.bank-import.entries',
    'business-entities.bank-import.save-matches',
    'business-entities.transactions.match',
    'business-entities.bank-accounts.match-transaction',
    'business-entities.chart-of-accounts.api',
    'business-entities.chart-of-accounts.store',
    'business-entities.chart-of-accounts.update',
    'business-entities.chart-of-accounts.destroy',
    'business-entities.bank-accounts.transactions.update',
    'commitments.index',
    'business-entities.commitments.create',
    'business-entities.commitments.store',
    'business-entities.commitments.show',
    'business-entities.commitments.edit',
    'business-entities.commitments.update',
    'business-entities.commitments.destroy',
    'business-entities.commitments.payments.store',
    'business-entities.commitments.payments.destroy',
    'business-entities.commitments.settle',
    'financial-reports.commitments',
    'business-entities.assets.index',
    'business-entities.assets.tenants.index',
    'entity-persons.index',
    'entity-persons.show',
    'entity-persons.edit',
    'entity-persons.create',
    'entity-persons.destroy',
    'reminders.index',
    'reminders.create',
    'reminders.edit',
    'reminders.update',
    'email-templates.create',
    'email-templates.show',
    'email-templates.edit',
]);

it('keeps active replacement routes registered', function (string $name) {
    expect(Route::has($name))->toBeTrue();
})->with([
    'bank-accounts.import.process',
    'chart-of-accounts.api',
    'business-entities.bank-accounts.api',
    'entities.assets.workspace',
    'entities.persons.workspace',
    'bills-tasks.index',
    'email-templates.workspace',
    'vendors.workspace',
    'reminders.store',
    'reminders.show',
    'business-entities.transactions.store',
    'business-entities.chart-of-accounts.index',
    'business-entities.financial-reports.chart-of-accounts',
    'chart-of-accounts.index',
]);

it('redirects legacy entity chart-of-accounts urls to the shared chart with guidance', function () {
    $routes = file_get_contents(base_path('routes/web.php'));

    expect($routes)->toContain("route('chart-of-accounts.index')")
        ->and($routes)->toContain("route('chart-of-accounts.create')")
        ->and($routes)->toContain("route('chart-of-accounts.edit', \$chartOfAccount)")
        ->and($routes)->toContain('The chart of accounts is firm-wide')
        ->and(Route::has('business-entities.chart-of-accounts.store'))->toBeFalse()
        ->and(Route::has('business-entities.chart-of-accounts.update'))->toBeFalse()
        ->and(Route::has('business-entities.chart-of-accounts.destroy'))->toBeFalse();
});

it('posts dashboard transactions to the named store route', function () {
    $dashboard = file_get_contents(resource_path('views/dashboard.blade.php'));

    expect(route('business-entities.transactions.store', 49))
        ->toContain('/business-entities/49/transactions')
        ->and($dashboard)->toContain("route('business-entities.transactions.store'")
        ->and($dashboard)->toContain('data-store-action-template');
});

it('renders a reminder show view for bills and tasks links', function () {
    expect(view()->exists('reminders.show'))->toBeTrue()
        ->and(file_get_contents(resource_path('views/bills-tasks/index.blade.php')))
        ->toContain("route('reminders.show'");
});

it('redirects legacy email-templates urls to email-templates index', function () {
    $routes = file_get_contents(base_path('routes/web.php'));

    expect($routes)->toContain("Route::get('/email-templates/create'")
        ->and($routes)->toContain("Route::get('/email-templates/{emailTemplate}'")
        ->and($routes)->toContain("Route::get('/email-templates/{emailTemplate}/edit'")
        ->and(Route::has('email-templates.create'))->toBeFalse()
        ->and(Route::has('email-templates.show'))->toBeFalse()
        ->and(Route::has('email-templates.edit'))->toBeFalse();
});

it('redirects legacy reminders urls to bills-tasks due tab', function () {
    $routes = file_get_contents(base_path('routes/web.php'));

    expect($routes)->toContain("Route::get('/reminders'")
        ->and($routes)->toContain("Route::get('/reminders/create'")
        ->and($routes)->toContain("Route::get('/reminders/{reminder}/edit'")
        ->and(Route::has('reminders.index'))->toBeFalse()
        ->and(Route::has('reminders.create'))->toBeFalse()
        ->and(Route::has('reminders.edit'))->toBeFalse()
        ->and(Route::has('reminders.update'))->toBeFalse();
});

it('registers a GET redirect for entity transactions index bookmarks', function () {
    $routes = file_get_contents(base_path('routes/web.php'));

    expect(Route::has('business-entities.transactions.index'))->toBeTrue()
        ->and(route('business-entities.transactions.index', 47))->toContain('/business-entities/47/transactions')
        ->and($routes)->toContain("Route::get('business-entities/{businessEntity}/transactions'")
        ->and($routes)->toContain("->withFragment('tab_transactions')")
        ->and(Route::has('business-entities.transactions.store'))->toBeTrue();
});
