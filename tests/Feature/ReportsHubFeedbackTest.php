<?php

use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\User;
use App\Support\ReportScopeQuery;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function reportsHubFeedbackEntity(string $legalName): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => $legalName,
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => strtolower(str_replace(' ', '-', $legalName)).'@example.test',
        'phone_number' => '0400000000',
    ]);
}

it('restores the selected entity on the reports hub from the query string', function () {
    $user = User::factory()->create();
    $kept = reportsHubFeedbackEntity('Kept Scope Pty Ltd');
    reportsHubFeedbackEntity('Other Scope Pty Ltd');

    $this->actingAs($user)
        ->get(route('financial-reports.index', [
            'scope' => 'selected',
            'entity_ids' => [$kept->id],
        ]))
        ->assertSuccessful()
        ->assertSee("scope: 'selected'", false)
        ->assertSee("selectedIds: JSON.parse('[".$kept->id."]')", false);
});

it('keeps the last report entity scope when returning to the hub without query params', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $kept = reportsHubFeedbackEntity('Session Scope Pty Ltd');
    reportsHubFeedbackEntity('Unselected Scope Pty Ltd');

    $this->actingAs($user)
        ->get(route('financial-reports.profit-loss', [
            'scope' => 'selected',
            'entity_ids' => [$kept->id],
        ]))
        ->assertSuccessful()
        ->assertSee(ReportScopeQuery::hubUrl('selected', [$kept->id]));

    $this->actingAs($user)
        ->get(route('financial-reports.index'))
        ->assertSuccessful()
        ->assertSee("scope: 'selected'", false)
        ->assertSee("selectedIds: JSON.parse('[".$kept->id."]')", false);
});

it('uses a short consolidated header instead of listing every entity name', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entities = collect([
        reportsHubFeedbackEntity('Alpha Header Pty Ltd'),
        reportsHubFeedbackEntity('Beta Header Pty Ltd'),
        reportsHubFeedbackEntity('Gamma Header Pty Ltd'),
    ]);

    $this->actingAs($user)
        ->get(route('financial-reports.journal-entries.index', ['scope' => 'all']))
        ->assertSuccessful()
        ->assertSee('All reporting entities (3)')
        ->assertDontSee('Alpha Header Pty Ltd, Beta Header Pty Ltd, Gamma Header Pty Ltd');

    $this->actingAs($user)
        ->get(route('financial-reports.profit-loss', ['scope' => 'all']))
        ->assertSuccessful()
        ->assertSee('All reporting entities (3)')
        ->assertDontSee('Alpha Header Pty Ltd, Beta Header Pty Ltd, Gamma Header Pty Ltd');

    expect($entities)->toHaveCount(3);
});

it('labels portfolio and asset summary scope as entities and keeps property counts separate', function () {
    $user = User::factory()->create();
    $entity = reportsHubFeedbackEntity('Property Label Pty Ltd');
    reportsHubFeedbackEntity('Second Label Pty Ltd');

    Asset::create([
        'business_entity_id' => $entity->id,
        'asset_type' => 'House Rented',
        'name' => '10 Label Street',
        'address' => '10 Label Street',
        'acquisition_date' => '2020-01-01',
        'acquisition_cost' => 500000,
    ]);

    $this->actingAs($user)
        ->get(route('portfolio.index', ['scope' => 'all']))
        ->assertSuccessful()
        ->assertSee('All reporting entities (2)')
        ->assertSee('1 property')
        ->assertDontSee('All reporting properties')
        ->assertSee('report-sticky-col', false);

    $this->actingAs($user)
        ->get(route('financial-reports.asset-summary', ['scope' => 'all']))
        ->assertSuccessful()
        ->assertSee('All reporting entities (2)')
        ->assertSee('Active properties')
        ->assertDontSee('All reporting properties')
        ->assertSee('report-sticky-col-secondary', false);
});
