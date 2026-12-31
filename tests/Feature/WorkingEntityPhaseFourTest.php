<?php

use App\Models\BusinessEntity;
use App\Models\User;
use App\Support\WorkingEntityScope;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function phaseFourEntity(string $name): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => $name,
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => strtolower(str_replace(' ', '-', $name)).'@example.test',
        'phone_number' => '0400000000',
        'gst_registered' => true,
        'bas_reporting_frequency' => 'quarterly',
    ]);
}

it('opens gst profit and loss and ato lodgements for the working entity', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $alpha = phaseFourEntity('Phase Four Alpha Pty Ltd');
    $beta = phaseFourEntity('Phase Four Beta Pty Ltd');

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id])
        ->assertRedirect(route('dashboard'));

    $this->actingAs($user)
        ->get(route('financial-reports.gst'))
        ->assertOk()
        ->assertViewHas('report', function (array $report) use ($alpha, $beta): bool {
            return ($report['forms_scope'] ?? null) === 'selected'
                && ($report['forms_entity_ids'] ?? []) === [$alpha->id]
                && (int) ($report['business_entity']?->id) === $alpha->id
                && collect($report['entities'] ?? [])->pluck('entity.id')->doesntContain($beta->id);
        })
        ->assertSee('data-gst-entity="'.$alpha->id.'"', false)
        ->assertDontSee('data-gst-entity="'.$beta->id.'"', false);

    $this->actingAs($user)
        ->get(route('financial-reports.profit-loss'))
        ->assertOk()
        ->assertViewHas('report', function (array $report) use ($alpha): bool {
            return ($report['forms_scope'] ?? null) === 'selected'
                && ($report['forms_entity_ids'] ?? []) === [$alpha->id]
                && (int) ($report['business_entity']?->id) === $alpha->id
                && ($report['is_consolidated'] ?? true) === false;
        })
        ->assertSee('Phase Four Alpha Pty Ltd');

    $this->actingAs($user)
        ->get(route('financial-reports.ato-lodgements'))
        ->assertOk()
        ->assertViewHas('formsScope', 'selected')
        ->assertViewHas('formsEntityIds', [$alpha->id]);

    $this->actingAs($user)
        ->get(route('financial-reports.index'))
        ->assertOk()
        ->assertSee("scope: 'selected'", false)
        ->assertSee("selectedIds: JSON.parse('[".$alpha->id."]')", false);
});

it('keeps a multi-entity report selection without changing the header', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $alpha = phaseFourEntity('Phase Four Multi Alpha Pty Ltd');
    $beta = phaseFourEntity('Phase Four Multi Beta Pty Ltd');

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id]);

    $this->actingAs($user)
        ->get(route('financial-reports.gst', [
            'scope' => 'selected',
            'entity_ids' => [$alpha->id, $beta->id],
        ]))
        ->assertOk()
        ->assertViewHas('report', function (array $report) use ($alpha, $beta): bool {
            $ids = $report['forms_entity_ids'] ?? [];
            sort($ids);

            return ($report['forms_scope'] ?? null) === 'selected'
                && $ids === [$alpha->id, $beta->id]
                && ($report['is_consolidated'] ?? false) === true;
        })
        ->assertSee('data-gst-entity="'.$alpha->id.'"', false)
        ->assertSee('data-gst-entity="'.$beta->id.'"', false);

    expect(session(WorkingEntityScope::SESSION_KEY))->toBe($alpha->id);

    $this->actingAs($user)
        ->get(route('financial-reports.gst'))
        ->assertOk()
        ->assertViewHas('report', function (array $report) use ($alpha): bool {
            return ($report['forms_entity_ids'] ?? []) === [$alpha->id];
        })
        ->assertDontSee('data-gst-entity="'.$beta->id.'"', false);
});

it('shows every reporting entity again after the switcher is cleared', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $alpha = phaseFourEntity('Phase Four Clear Alpha Pty Ltd');
    $beta = phaseFourEntity('Phase Four Clear Beta Pty Ltd');

    $this->actingAs($user)
        ->from(route('financial-reports.gst'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id]);

    $this->actingAs($user)
        ->from(route('financial-reports.gst'))
        ->post(route('working-entity.update'))
        ->assertRedirect(route('financial-reports.gst'));

    expect(session()->has(WorkingEntityScope::SESSION_KEY))->toBeFalse();

    $this->actingAs($user)
        ->get(route('financial-reports.gst', ['scope' => 'all']))
        ->assertOk()
        ->assertSee('data-gst-entity="'.$alpha->id.'"', false)
        ->assertSee('data-gst-entity="'.$beta->id.'"', false);
});

it('drops the old report scope when the header choice changes', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $alpha = phaseFourEntity('Phase Four Scope Alpha Pty Ltd');
    $beta = phaseFourEntity('Phase Four Scope Beta Pty Ltd');

    $this->actingAs($user)
        ->from(route('financial-reports.profit-loss', [
            'scope' => 'selected',
            'entity_ids' => [$alpha->id],
        ]))
        ->post(route('working-entity.update'), ['entity_id' => $beta->id])
        ->assertRedirect(route('financial-reports.profit-loss'));

    $this->actingAs($user)
        ->get(route('financial-reports.profit-loss'))
        ->assertOk()
        ->assertViewHas('report', function (array $report) use ($beta): bool {
            return ($report['forms_entity_ids'] ?? []) === [$beta->id]
                && (int) ($report['business_entity']?->id) === $beta->id;
        });
});
