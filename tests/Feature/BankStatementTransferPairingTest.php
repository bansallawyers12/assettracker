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

function pairingEntity(User $user): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => 'Pairing Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'pairing@example.test',
        'phone_number' => '0400000001',
        'user_id' => $user->id,
    ]);
}

function pairingAccount(BusinessEntity $entity, User $user, string $purpose, string $number): BankAccount
{
    return BankAccount::create([
        'business_entity_id' => $entity->id,
        'user_id' => $user->id,
        'bank_name' => 'Westpac',
        'bsb' => '033002',
        'account_number' => $number,
        'account_name' => 'Pairing '.$purpose,
        'account_purpose' => $purpose,
        'holder_type' => BankAccount::HOLDER_ENTITY,
        'holder_entity_id' => $entity->id,
    ]);
}

it('suggests an internal transfer on the offset after the loan repayment is booked', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = pairingEntity($user);
    $offset = pairingAccount($entity, $user, BankAccount::PURPOSE_OFFSET, '11110001');
    $loan = pairingAccount($entity, $user, BankAccount::PURPOSE_LOAN, '11110002');

    $loanEntry = BankStatementEntry::create([
        'bank_account_id' => $loan->id,
        'date' => '2026-08-15',
        'amount' => -2000,
        'description' => 'Loan repayment',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.apply', $loan), [
            'business_entity_id' => $entity->id,
            'matches' => [[
                'bank_entry_id' => $loanEntry->id,
                'action' => 'create_transaction',
                'transaction_type' => 'loan_repayments',
            ]],
        ])
        ->assertOk();

    BankStatementEntry::create([
        'bank_account_id' => $offset->id,
        'date' => '2026-08-15',
        'amount' => -2000,
        'description' => 'Transfer to loan',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.unmatched-lines.page', [
            'bankAccount' => $offset,
            'business_entity_id' => $entity->id,
        ]))
        ->assertOk()
        ->assertSee('Paired with Loan repayment')
        ->assertSee('Create · Internal Transfer');

    expect(Transaction::query()->where('bank_account_id', $offset->id)->count())->toBe(0);
});

it('suggests a loan repayment after the offset transfer is booked and does not post it', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = pairingEntity($user);
    $offset = pairingAccount($entity, $user, BankAccount::PURPOSE_OFFSET, '22220001');
    $loan = pairingAccount($entity, $user, BankAccount::PURPOSE_LOAN, '22220002');

    $offsetEntry = BankStatementEntry::create([
        'bank_account_id' => $offset->id,
        'date' => '2026-08-16',
        'amount' => -1500,
        'description' => 'Transfer to loan',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.apply', $offset), [
            'business_entity_id' => $entity->id,
            'matches' => [[
                'bank_entry_id' => $offsetEntry->id,
                'action' => 'create_transaction',
                'transaction_type' => 'internal_transfer',
                'counterpart_bank_account_id' => $loan->id,
            ]],
        ])
        ->assertOk();

    BankStatementEntry::create([
        'bank_account_id' => $loan->id,
        'date' => '2026-08-16',
        'amount' => -1500,
        'description' => 'Repayment received',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.unmatched-lines.page', [
            'bankAccount' => $loan,
            'business_entity_id' => $entity->id,
        ]))
        ->assertOk()
        ->assertSee('Paired with Internal transfer')
        ->assertSee('Create · Loan Repayment');

    expect(Transaction::query()->where('bank_account_id', $loan->id)->count())->toBe(0);
});

it('suggests the other cash account line after a general transfer is booked', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = pairingEntity($user);
    $from = pairingAccount($entity, $user, BankAccount::PURPOSE_GENERAL, '33330001');
    $to = pairingAccount($entity, $user, BankAccount::PURPOSE_GENERAL, '33330002');

    $fromEntry = BankStatementEntry::create([
        'bank_account_id' => $from->id,
        'date' => '2026-08-20',
        'amount' => -320,
        'description' => 'Transfer to savings',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.apply', $from), [
            'business_entity_id' => $entity->id,
            'matches' => [[
                'bank_entry_id' => $fromEntry->id,
                'action' => 'create_transaction',
                'transaction_type' => 'internal_transfer',
                'counterpart_bank_account_id' => $to->id,
            ]],
        ])
        ->assertOk();

    BankStatementEntry::create([
        'bank_account_id' => $to->id,
        'date' => '2026-08-20',
        'amount' => 320,
        'description' => 'Transfer from operating',
        'transaction_type' => 'credit',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.unmatched-lines.page', [
            'bankAccount' => $to,
            'business_entity_id' => $entity->id,
        ]))
        ->assertOk()
        ->assertSee('Paired with Internal transfer');

    expect(Transaction::query()->where('bank_account_id', $to->id)->count())->toBe(0);
});

it('does not pair a loan interest line with a cash transfer of the same amount', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = pairingEntity($user);
    $offset = pairingAccount($entity, $user, BankAccount::PURPOSE_OFFSET, '44440001');
    $loan = pairingAccount($entity, $user, BankAccount::PURPOSE_LOAN, '44440002');

    $offsetEntry = BankStatementEntry::create([
        'bank_account_id' => $offset->id,
        'date' => '2026-08-18',
        'amount' => -120,
        'description' => 'Transfer to loan',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.apply', $offset), [
            'business_entity_id' => $entity->id,
            'matches' => [[
                'bank_entry_id' => $offsetEntry->id,
                'action' => 'create_transaction',
                'transaction_type' => 'internal_transfer',
                'counterpart_bank_account_id' => $loan->id,
            ]],
        ])
        ->assertOk();

    BankStatementEntry::create([
        'bank_account_id' => $loan->id,
        'date' => '2026-08-18',
        'amount' => -120,
        'description' => 'Loan interest',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.unmatched-lines.page', [
            'bankAccount' => $loan,
            'business_entity_id' => $entity->id,
        ]))
        ->assertOk()
        ->assertDontSee('Paired with Internal transfer')
        ->assertSee('Create · Loan Interest');
});
