<?php

use App\Models\BankAccount;
use App\Models\BankStatementEntry;
use App\Models\BusinessEntity;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function overviewEntity(User $user, string $name = 'Maanya Street Pty Ltd'): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => $name,
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test St',
        'registered_email' => 'overview@example.test',
        'phone_number' => '0400000000',
        'user_id' => $user->id,
    ]);
}

function overviewAccount(BusinessEntity $entity, User $user, array $overrides = []): BankAccount
{
    return BankAccount::create(array_merge([
        'business_entity_id' => $entity->id,
        'user_id' => $user->id,
        'bank_name' => 'Westpac',
        'bsb' => '033002',
        'account_number' => '12341820',
        'account_name' => 'Westpac Business One',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
        'holder_type' => BankAccount::HOLDER_ENTITY,
        'holder_entity_id' => $entity->id,
    ], $overrides));
}

it('registers the bank overview route for every environment', function () {
    expect(route('bank-accounts.overview'))->toContain('/bank-accounts/overview');
});

it('redirects guests away from the bank overview', function () {
    $this->get(route('bank-accounts.overview'))
        ->assertRedirect(route('login'));
});

it('shows live statement and books figures on the bank overview', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = overviewEntity($user);
    $account = overviewAccount($entity, $user);

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $account->id,
        'date' => now()->subDay()->toDateString(),
        'paid_at' => now()->subDay()->toDateString(),
        'amount' => 150.50,
        'description' => 'Rent received',
        'transaction_type' => 'rental_income',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
    ]);

    BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => now()->subDay()->toDateString(),
        'amount' => 150.50,
        'description' => 'Rent received',
        'transaction_type' => 'credit',
        'meta' => ['balance_after' => 150.50],
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.overview'))
        ->assertOk()
        ->assertSee('Bank overview')
        ->assertSee('Westpac Business One')
        ->assertSee('****1820')
        ->assertSee('$150.50')
        ->assertSee('Maanya Street Pty Ltd')
        ->assertSee('Reconcile 1 item')
        ->assertDontSee('Sample preview only')
        ->assertDontSee('Reconcile 0 items');
});

it('warns when the latest live bank entry is more than 3 months old', function () {
    $user = User::factory()->create();
    $entity = overviewEntity($user, 'Ajay Holdings');
    $account = overviewAccount($entity, $user, [
        'account_name' => 'Personal Everyday',
        'account_number' => '12343341',
        'bank_name' => 'CBA',
        'bsb' => '062000',
    ]);

    BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => now()->subMonths(4)->toDateString(),
        'amount' => 20,
        'description' => 'Old deposit',
        'transaction_type' => 'credit',
        'transaction_id' => null,
        'meta' => ['balance_after' => 20],
    ]);

    $html = $this->actingAs($user)
        ->get(route('bank-accounts.overview'))
        ->assertOk()
        ->assertSee('Bank entries are more than 3 months old')
        ->assertSee('Import statement')
        ->getContent();

    preg_match('/<h3[^>]*>\s*Personal Everyday\s*<\/h3>.*?<\/article>/s', $html, $matches);

    expect($matches[0] ?? '')->toContain('Import statement')
        ->and($matches[0] ?? '')->not->toContain('Reconciled');
});

it('filters the live overview to the selected holder', function () {
    $user = User::factory()->create();
    $first = overviewEntity($user, 'Alpha Pty Ltd');
    $second = overviewEntity($user, 'Beta Pty Ltd');
    overviewAccount($first, $user, ['account_name' => 'Alpha Operating']);
    overviewAccount($second, $user, [
        'account_name' => 'Beta Operating',
        'account_number' => '99990001',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.overview', ['holder' => 'entity:'.$first->id]))
        ->assertOk()
        ->assertSee('Alpha Operating')
        ->assertDontSee('Beta Operating');
});

it('shows the bank overview link in the authenticated layout', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Bank overview')
        ->assertSee(route('bank-accounts.overview'), false);
});
