<?php

use App\Http\Controllers\Dev\NavigationSampleController;
use App\Models\BusinessEntity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('registers the local navigation sample route', function () {
    if (! app()->environment('local')) {
        expect(Route::has('dev.navigation-sample.show'))->toBeFalse();

        return;
    }

    expect(Route::has('dev.navigation-sample.show'))->toBeTrue()
        ->and(route('dev.navigation-sample.show'))->toContain('/dev/navigation-sample');
});

it('includes current and recommended navigation labels in the sample view', function () {
    $html = file_get_contents(resource_path('views/dev/navigation-sample.blade.php'));

    expect($html)->toContain('Sample preview only')
        ->and($html)->toContain('data-navigation-sample')
        ->and($html)->toContain('data-navigation-preview-bar')
        ->and($html)->toContain('data-navigation-entity-switcher')
        ->and($html)->toContain("'label' => 'Invoices'")
        ->and($html)->toContain("'label' => 'Bills & tasks'")
        ->and($html)->toContain("'label' => 'Tax'")
        ->and($html)->toContain("'label' => 'Journal entries'")
        ->and($html)->toContain("'label' => 'ATO lodgements'")
        ->and($html)->toContain("'label' => 'Contacts'")
        ->and($html)->toContain('Recommended')
        ->and($html)->toContain('Fuller Xero-style');
});

it('renders the sample navigation page from the controller', function () {
    $user = User::factory()->make([
        'id' => 1,
    ]);

    $this->actingAs($user);

    BusinessEntity::create([
        'legal_name' => 'Sample Nav Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'sample-nav@example.test',
        'phone_number' => '0400000000',
    ]);

    $html = app()->call([app(NavigationSampleController::class), 'show'])
        ->render();

    expect($html)->toContain('Sample preview only')
        ->and($html)->toContain('Current bar and a practical first cut')
        ->and($html)->toContain('The recommended bar is now the live top bar.')
        ->and($html)->toContain('Sample Nav Trust')
        ->and($html)->toContain('Open invoices')
        ->and($html)->toContain('GST figures and lodgement status belong together.')
        ->and($html)->toContain('Bills &amp; tasks')
        ->and($html)->toContain(route('invoices.index'))
        ->and($html)->toContain(route('financial-reports.gst'));
});

it('renders the sample navigation page for an authenticated user when local', function () {
    if (! app()->environment('local') || ! Route::has('dev.navigation-sample.show')) {
        expect(Route::has('dev.navigation-sample.show'))->toBeFalse();

        return;
    }

    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('dev.navigation-sample.show'))
        ->assertOk()
        ->assertSee('Sample preview only')
        ->assertSee('Recommended')
        ->assertSee('Invoices')
        ->assertSee('Bills & tasks')
        ->assertSee('Tax');
});
