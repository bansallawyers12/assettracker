<?php

use App\Models\BankAccount;
use App\Models\BankStatementEntry;
use App\Models\BusinessEntity;
use App\Models\Transaction;
use App\Models\User;
use App\Support\WorkingEntityScope;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function phaseOneEntity(User $user, string $name = 'Phase One Pty Ltd'): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => $name,
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'phase-one@example.test',
        'phone_number' => '0400000000',
        'user_id' => $user->id,
    ]);
}

function phaseOneAccount(BusinessEntity $entity, User $user): BankAccount
{
    return BankAccount::create([
        'business_entity_id' => $entity->id,
        'user_id' => $user->id,
        'bank_name' => 'Westpac',
        'bsb' => '033002',
        'account_number' => '12341820',
        'account_name' => 'Westpac Business One',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
        'holder_type' => BankAccount::HOLDER_ENTITY,
        'holder_entity_id' => $entity->id,
    ]);
}

it('renders booking entity, errors, and OK on the unmatched lines page', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = phaseOneEntity($user);
    $account = phaseOneAccount($entity, $user);

    BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-09',
        'amount' => -12.50,
        'description' => 'Monthly account fee',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.unmatched-lines.page', $account))
        ->assertOk()
        ->assertSee('data-bank-unmatched-lines-page', false)
        ->assertSee('data-bank-import-errors', false)
        ->assertSee('data-bank-import-entity', false)
        ->assertSee('data-bank-import-ok', false)
        ->assertSee('data-bank-import-find-match', false)
        ->assertSee('Find & match')
        ->assertSee('Monthly account fee')
        ->assertDontSee('Upload & preview');
});

it('opens unmatched lines from overview reconcile with the working entity', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = phaseOneEntity($user);
    $account = phaseOneAccount($entity, $user);

    BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => now()->subDay()->toDateString(),
        'amount' => -20,
        'description' => 'Unmatched fee',
        'transaction_type' => 'debit',
        'meta' => ['balance_after' => 80],
    ]);

    $unmatchedUrl = route('bank-accounts.unmatched-lines.page', [
        'bankAccount' => $account,
        'business_entity_id' => $entity->id,
    ]);

    $this->actingAs($user)
        ->withSession([WorkingEntityScope::SESSION_KEY => $entity->id])
        ->get(route('bank-accounts.overview'))
        ->assertOk()
        ->assertSee('Reconcile 1 item')
        ->assertSee($unmatchedUrl, false)
        ->assertDontSee(route('bank-accounts.transactions.page', [
            'bankAccount' => $account,
            'business_entity_id' => $entity->id,
        ]), false);

    $this->actingAs($user)
        ->withSession([WorkingEntityScope::SESSION_KEY => $entity->id])
        ->get(route('bank-accounts.unmatched-lines.page', $account))
        ->assertOk()
        ->assertSee('data-bank-import-entity', false)
        ->assertSee((string) $entity->id, false);
});

it('accepts one suggested line with OK and leaves the other unmatched', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = phaseOneEntity($user);
    $account = phaseOneAccount($entity, $user);

    $first = BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-09',
        'amount' => -575.14,
        'description' => 'Payment to ASIC - CRN 2296823408705',
        'transaction_type' => 'debit',
    ]);
    $second = BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-10',
        'amount' => -18.00,
        'description' => 'Uncoded cafe purchase',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.apply', $account), [
            'business_entity_id' => $entity->id,
            'matches' => [
                [
                    'bank_entry_id' => $first->id,
                    'action' => 'create_transaction',
                    'transaction_type' => 'asic_payment',
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('transactionsCreated', 1);

    expect($first->fresh()->transaction_id)->not->toBeNull()
        ->and($second->fresh()->transaction_id)->toBeNull()
        ->and(Transaction::query()->where('business_entity_id', $entity->id)->count())->toBe(1);
});
