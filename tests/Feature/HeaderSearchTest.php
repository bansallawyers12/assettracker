<?php

use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\EntityPerson;
use App\Models\Person;
use App\Models\User;
use App\Support\HeaderSearchIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function headerSearchEntity(string $legalName = 'Header Search Holdings Pty Ltd'): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => $legalName,
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'header-search@example.test',
        'phone_number' => '0400000000',
    ]);
}

it('does not embed the header search index in authenticated page html', function () {
    headerSearchEntity('Unique Header Search Entity Pty Ltd');

    $this->actingAs(User::factory()->create())
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertDontSee('header-search-index-data', false)
        ->assertSee('data-header-search-url="'.route('header-search').'"', false)
        ->assertSee('data-header-search-input', false);
});

it('rejects guests from the header search endpoint', function () {
    $this->get(route('header-search', ['q' => 'holdings']))
        ->assertRedirect(route('login'));

    $this->getJson(route('header-search', ['q' => 'holdings']))
        ->assertUnauthorized();
});

it('returns matching entities assets and persons from the header search endpoint', function () {
    $entity = headerSearchEntity('Harbour Search Trust');
    $asset = Asset::create([
        'business_entity_id' => $entity->id,
        'asset_type' => 'House Rented',
        'name' => '88 Harbour Search Street',
        'acquisition_date' => '2025-01-01',
        'acquisition_cost' => 500000,
        'current_value' => 520000,
        'status' => 'Active',
    ]);
    $person = Person::create([
        'first_name' => 'Harbour',
        'last_name' => 'Searcher',
        'email' => 'harbour.searcher@example.test',
    ]);
    EntityPerson::create([
        'business_entity_id' => $entity->id,
        'person_id' => $person->id,
        'role' => 'Director',
        'role_status' => 'Active',
        'appointment_date' => '2024-01-01',
    ]);

    $this->actingAs(User::factory()->create())
        ->getJson(route('header-search', ['q' => 'Harbour Search']))
        ->assertOk()
        ->assertJsonFragment([
            'type' => 'entity',
            'label' => 'Harbour Search Trust',
            'url' => route('business-entities.show', $entity),
        ])
        ->assertJsonFragment([
            'type' => 'asset',
            'label' => '88 Harbour Search Street',
            'url' => route('business-entities.assets.show', [$entity, $asset]),
        ])
        ->assertJsonFragment([
            'type' => 'person',
            'label' => 'Harbour Searcher',
            'url' => route('persons.show', $person),
        ]);
});

it('returns no header search results for an empty query', function () {
    headerSearchEntity();

    $this->actingAs(User::factory()->create())
        ->getJson(route('header-search', ['q' => '']))
        ->assertOk()
        ->assertExactJson(['results' => []]);
});

it('rebuilds the cached header search index after entities assets and persons change', function () {
    $entity = headerSearchEntity('Cached Search Alpha Pty Ltd');

    expect(HeaderSearchIndex::cached())->not->toBeEmpty()
        ->and(Cache::has(HeaderSearchIndex::CACHE_KEY))->toBeTrue();

    $entity->update(['legal_name' => 'Cached Search Renamed Pty Ltd']);

    expect(Cache::has(HeaderSearchIndex::CACHE_KEY))->toBeFalse();

    $this->actingAs(User::factory()->create())
        ->getJson(route('header-search', ['q' => 'Cached Search Renamed']))
        ->assertOk()
        ->assertJsonFragment(['label' => 'Cached Search Renamed Pty Ltd'])
        ->assertJsonMissing(['label' => 'Cached Search Alpha Pty Ltd']);

    $asset = Asset::create([
        'business_entity_id' => $entity->id,
        'asset_type' => 'Office',
        'name' => 'Cached Search Asset',
        'acquisition_date' => '2025-01-01',
        'acquisition_cost' => 100000,
        'current_value' => 110000,
        'status' => 'Active',
    ]);

    $this->getJson(route('header-search', ['q' => 'Cached Search Asset']))
        ->assertOk()
        ->assertJsonFragment([
            'type' => 'asset',
            'label' => 'Cached Search Asset',
            'url' => route('business-entities.assets.show', [$entity, $asset]),
        ]);

    $person = Person::create([
        'first_name' => 'Cached',
        'last_name' => 'Searcher',
        'email' => 'cached.searcher@example.test',
    ]);
    EntityPerson::create([
        'business_entity_id' => $entity->id,
        'person_id' => $person->id,
        'role' => 'Director',
        'role_status' => 'Active',
        'appointment_date' => '2024-01-01',
    ]);

    $this->getJson(route('header-search', ['q' => 'Cached Searcher']))
        ->assertOk()
        ->assertJsonFragment([
            'type' => 'person',
            'label' => 'Cached Searcher',
        ]);
});
