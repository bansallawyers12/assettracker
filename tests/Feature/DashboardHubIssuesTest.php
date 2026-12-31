<?php

use Tests\TestCase;

uses(TestCase::class);

it('renders extend 30 days button for asic due dates on dashboard', function () {
    $html = file_get_contents(resource_path('views/dashboard.blade.php'));

    expect($html)->toContain('Extend (30 days)')
        ->and($html)->toContain("route('entity-persons.extend-due-date'");
});

it('falls back to entity create for add asset when no entities exist', function () {
    $html = file_get_contents(resource_path('views/dashboard.blade.php'));

    expect($html)->toContain("route('business-entities.assets.create', \$businessEntities->first()->id) : route('business-entities.create')");
});

it('differentiates reminder validation errors from transaction errors', function () {
    $html = file_get_contents(resource_path('views/dashboard.blade.php'));

    expect($html)->toContain('$isReminderError =')
        ->and($html)->toContain('$isTransactionError =')
        ->and($html)->toContain('$dashboardReminderErrorToast')
        ->and($html)->toContain("title: 'Could not save reminder'");
});

it('preserves reminder form selections on validation redirect', function () {
    $html = file_get_contents(resource_path('views/dashboard.blade.php'));

    expect($html)->toContain("@selected(old('business_entity_id') == \$entity->id)")
        ->and($html)->toContain("@selected(old('asset_id') == \$asset->id)")
        ->and($html)->toContain("@selected(old('repeat_type', 'none') === 'none')")
        ->and($html)->toContain('syncReminderAssetSelect');
});

it('links reminders and due dates to the bills and tasks lists', function () {
    $html = file_get_contents(resource_path('views/dashboard.blade.php'));

    expect($html)->toContain("route('bills-tasks.index', ['tab' => 'due'])")
        ->and($html)->not->toContain("route('commitments.index')");
});

it('provides primary creation actions in the hero banner', function () {
    $html = file_get_contents(resource_path('views/dashboard.blade.php'));

    expect($html)->toContain('New Entity')
        ->and($html)->toContain('New Asset')
        ->and($html)->toContain('New Person')
        ->and($html)->toContain('Add Transaction')
        ->and($html)->not->toContain('Quick Actions');
});

it('does not keep directory lists or hub sidebars on the dashboard', function () {
    $html = file_get_contents(resource_path('views/dashboard.blade.php'));

    expect($html)->not->toContain('No entities yet.')
        ->and($html)->not->toContain('No assets yet.')
        ->and($html)->not->toContain('No persons yet.')
        ->and($html)->not->toContain('Entities & Portfolio')
        ->and($html)->not->toContain('Accounting & Finance')
        ->and($html)->not->toContain("route('commitments.index')");
});
