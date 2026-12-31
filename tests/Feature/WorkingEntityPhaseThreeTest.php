<?php

use App\Models\Asset;
use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\Person;
use App\Models\Transaction;
use App\Models\User;
use App\Support\WorkingEntityScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function phaseThreeEntity(string $name): BusinessEntity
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

function phaseThreeAccount(BusinessEntity $entity, User $user, string $name, string $number): BankAccount
{
    return BankAccount::create([
        'business_entity_id' => $entity->id,
        'user_id' => $user->id,
        'bank_name' => 'Westpac',
        'bsb' => '033002',
        'account_number' => $number,
        'account_name' => $name,
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
        'holder_type' => BankAccount::HOLDER_ENTITY,
        'holder_entity_id' => $entity->id,
    ]);
}

function phaseThreeBill(BusinessEntity $entity, string $description): Transaction
{
    return Transaction::create([
        'business_entity_id' => $entity->id,
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(5)->toDateString(),
        'amount' => 80,
        'description' => $description,
        'transaction_type' => 'other_expenses',
        'payment_status' => 'unpaid',
    ]);
}

function phaseThreeAsset(BusinessEntity $entity, string $name): Asset
{
    return Asset::create([
        'business_entity_id' => $entity->id,
        'asset_type' => 'House Rented',
        'name' => $name,
        'acquisition_date' => '2025-01-01',
        'acquisition_cost' => 500000,
        'current_value' => 520000,
        'status' => 'Active',
    ]);
}

it('filters bills bank pages and assets to the working entity', function () {
    $user = User::factory()->create();
    $alpha = phaseThreeEntity('Phase Three Alpha Pty Ltd');
    $beta = phaseThreeEntity('Phase Three Beta Pty Ltd');
    $person = Person::create([
        'first_name' => 'Pat',
        'last_name' => 'Holder',
        'email' => 'pat.holder@example.test',
    ]);

    phaseThreeBill($alpha, 'Alpha unpaid bill');
    phaseThreeBill($beta, 'Beta unpaid bill');
    phaseThreeAccount($alpha, $user, 'Alpha Operating', '11110001');
    phaseThreeAccount($beta, $user, 'Beta Operating', '22220002');
    BankAccount::create([
        'business_entity_id' => null,
        'user_id' => $user->id,
        'bank_name' => 'CBA',
        'bsb' => '062000',
        'account_number' => '33330003',
        'account_name' => 'Pat Everyday',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
        'holder_type' => BankAccount::HOLDER_PERSON,
        'holder_person_id' => $person->id,
    ]);
    phaseThreeAsset($alpha, 'Alpha Warehouse');
    phaseThreeAsset($beta, 'Beta Warehouse');

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id])
        ->assertRedirect(route('dashboard'));

    $this->actingAs($user)
        ->get(route('bills-tasks.index'))
        ->assertOk()
        ->assertSee('Alpha unpaid bill')
        ->assertDontSee('Beta unpaid bill')
        ->assertSee('Phase Three Alpha Pty Ltd');

    $this->actingAs($user)
        ->get(route('bank-accounts.overview'))
        ->assertOk()
        ->assertSee('Alpha Operating')
        ->assertDontSee('Beta Operating')
        ->assertDontSee('Pat Everyday');

    $this->actingAs($user)
        ->get(route('bank-accounts.index'))
        ->assertOk()
        ->assertSee('Alpha Operating')
        ->assertDontSee('Beta Operating')
        ->assertDontSee('Pat Everyday');

    $assetsResponse = $this->actingAs($user)
        ->get(route('assets.index'))
        ->assertOk()
        ->assertSee('Alpha Warehouse')
        ->assertSee('Showing assets for Phase Three Alpha Pty Ltd');

    expect($assetsResponse->viewData('assets')->pluck('name')->all())
        ->toContain('Alpha Warehouse')
        ->not->toContain('Beta Warehouse');
});

it('shows every entity again after the switcher is cleared', function () {
    $user = User::factory()->create();
    $alpha = phaseThreeEntity('Phase Three Clear Alpha Pty Ltd');
    $beta = phaseThreeEntity('Phase Three Clear Beta Pty Ltd');
    $person = Person::create([
        'first_name' => 'Kim',
        'last_name' => 'Holder',
        'email' => 'kim.holder@example.test',
    ]);

    phaseThreeBill($alpha, 'Alpha clear bill');
    phaseThreeBill($beta, 'Beta clear bill');
    phaseThreeAccount($alpha, $user, 'Alpha Clear Operating', '44440004');
    phaseThreeAccount($beta, $user, 'Beta Clear Operating', '55550005');
    BankAccount::create([
        'business_entity_id' => null,
        'user_id' => $user->id,
        'bank_name' => 'CBA',
        'bsb' => '062000',
        'account_number' => '66660006',
        'account_name' => 'Kim Everyday',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
        'holder_type' => BankAccount::HOLDER_PERSON,
        'holder_person_id' => $person->id,
    ]);
    phaseThreeAsset($alpha, 'Alpha Clear Warehouse');
    phaseThreeAsset($beta, 'Beta Clear Warehouse');

    $this->actingAs($user)
        ->from(route('bills-tasks.index'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id]);

    $this->actingAs($user)
        ->from(route('bills-tasks.index'))
        ->post(route('working-entity.update'))
        ->assertRedirect(route('bills-tasks.index'));

    expect(session()->has(WorkingEntityScope::SESSION_KEY))->toBeFalse();

    $this->actingAs($user)
        ->get(route('bills-tasks.index'))
        ->assertOk()
        ->assertSee('Alpha clear bill')
        ->assertSee('Beta clear bill');

    $this->actingAs($user)
        ->get(route('bank-accounts.overview'))
        ->assertOk()
        ->assertSee('Alpha Clear Operating')
        ->assertSee('Beta Clear Operating')
        ->assertSee('Kim Everyday');

    $this->actingAs($user)
        ->get(route('bank-accounts.index'))
        ->assertOk()
        ->assertSee('Alpha Clear Operating')
        ->assertSee('Beta Clear Operating')
        ->assertSee('Kim Everyday');

    $clearedAssets = $this->actingAs($user)
        ->get(route('assets.index'))
        ->assertOk()
        ->assertSee('Alpha Clear Warehouse')
        ->assertSee('Beta Clear Warehouse');

    expect($clearedAssets->viewData('assets')->pluck('name')->all())
        ->toContain('Alpha Clear Warehouse')
        ->toContain('Beta Clear Warehouse');
});

it('shows no bank overview accounts when the working entity holds none', function () {
    $user = User::factory()->create();
    $alpha = phaseThreeEntity('Phase Three Empty Alpha Pty Ltd');
    $beta = phaseThreeEntity('Phase Three Empty Beta Pty Ltd');

    phaseThreeAccount($beta, $user, 'Beta Only Operating', '77770007');

    $this->actingAs($user)
        ->from(route('bank-accounts.overview'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id]);

    $this->actingAs($user)
        ->get(route('bank-accounts.overview'))
        ->assertOk()
        ->assertDontSee('Beta Only Operating');

    $this->actingAs($user)
        ->get(route('bank-accounts.index'))
        ->assertOk()
        ->assertDontSee('Beta Only Operating')
        ->assertSee('No bank accounts held by Phase Three Empty Alpha Pty Ltd.');
});

it('returns the header to all entities when a person holder is chosen on bank overview', function () {
    $user = User::factory()->create();
    $alpha = phaseThreeEntity('Phase Three Holder Alpha Pty Ltd');
    $person = Person::create([
        'first_name' => 'Sam',
        'last_name' => 'Holder',
        'email' => 'sam.holder@example.test',
    ]);

    phaseThreeAccount($alpha, $user, 'Alpha Holder Operating', '88880008');
    BankAccount::create([
        'business_entity_id' => null,
        'user_id' => $user->id,
        'bank_name' => 'CBA',
        'bsb' => '062000',
        'account_number' => '99990009',
        'account_name' => 'Sam Everyday',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
        'holder_type' => BankAccount::HOLDER_PERSON,
        'holder_person_id' => $person->id,
    ]);

    $this->actingAs($user)
        ->from(route('bank-accounts.overview'))
        ->post(route('working-entity.update'), ['entity_id' => $alpha->id]);

    $this->actingAs($user)
        ->get(route('bank-accounts.overview', ['holder' => 'person:'.$person->id]))
        ->assertOk()
        ->assertSee('Sam Everyday')
        ->assertDontSee('Alpha Holder Operating');

    expect(session()->has(WorkingEntityScope::SESSION_KEY))->toBeFalse();
});

it('shows every account when the bank overview holder is not recognised', function () {
    $user = User::factory()->create();
    $alpha = phaseThreeEntity('Phase Three Unknown Alpha Pty Ltd');

    phaseThreeAccount($alpha, $user, 'Alpha Unknown Operating', '12120012');

    $this->actingAs($user)
        ->get(route('bank-accounts.overview', ['holder' => 'person:999999']))
        ->assertOk()
        ->assertSee('Alpha Unknown Operating');
});

it('lets the dashboard bills link keep the working entity', function () {
    $user = User::factory()->create();
    $alpha = phaseThreeEntity('Phase Three Link Alpha Pty Ltd');
    $beta = phaseThreeEntity('Phase Three Link Beta Pty Ltd');

    phaseThreeBill($alpha, 'Alpha linked bill');
    phaseThreeBill($beta, 'Beta linked bill');

    $this->actingAs($user)
        ->get(route('bills-tasks.index', ['tab' => 'unpaid', 'entity_id' => $alpha->id]))
        ->assertOk()
        ->assertSee('Alpha linked bill')
        ->assertDontSee('Beta linked bill');

    expect(session(WorkingEntityScope::SESSION_KEY))->toBe($alpha->id);
});
