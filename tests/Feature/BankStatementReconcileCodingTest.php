<?php

use App\Models\BankAccount;
use App\Models\BankStatementEntry;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function codingEntity(User $user): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => 'Coding Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'coding@example.test',
        'phone_number' => '0400000002',
        'user_id' => $user->id,
    ]);
}

function codingAccount(BusinessEntity $entity, User $user): BankAccount
{
    return BankAccount::create([
        'business_entity_id' => $entity->id,
        'user_id' => $user->id,
        'bank_name' => 'Westpac',
        'bsb' => '033002',
        'account_number' => '55550001',
        'account_name' => 'Coding operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
        'holder_type' => BankAccount::HOLDER_ENTITY,
        'holder_entity_id' => $entity->id,
    ]);
}

it('shows unmatched filters cash coding spreadsheet controls and line notes', function () {
    $user = User::factory()->create();
    $entity = codingEntity($user);
    $account = codingAccount($entity, $user);

    BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-09',
        'amount' => -84.20,
        'description' => 'SOUTH EAST WATER',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.unmatched-lines.page', [
            'bankAccount' => $account,
            'business_entity_id' => $entity->id,
        ]))
        ->assertOk()
        ->assertSee('data-bank-import-unmatched-date-from', false)
        ->assertSee('data-bank-import-unmatched-direction', false)
        ->assertSee('data-cash-coding-sort', false)
        ->assertSee('Apply to selected')
        ->assertSee('Discuss with accountant')
        ->assertSee('data-bank-import-note', false);
});

it('saves a note on an unmatched statement line and keeps it after accept', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = codingEntity($user);
    $account = codingAccount($entity, $user);
    $water = ChartOfAccount::query()->where('account_code', '5100')->firstOrFail();

    $entry = BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-09',
        'amount' => -84.20,
        'description' => 'SOUTH EAST WATER',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.entry-note', [$account, $entry]), [
            'business_entity_id' => $entity->id,
            'notes' => 'Ask accountant about this bill',
            'discuss_with_accountant' => true,
        ])
        ->assertOk()
        ->assertJsonPath('success', true);

    expect($entry->fresh()->notes)->toBe('Ask accountant about this bill')
        ->and($entry->fresh()->discuss_with_accountant)->toBeTrue();

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.apply', $account), [
            'business_entity_id' => $entity->id,
            'matches' => [[
                'bank_entry_id' => $entry->id,
                'action' => 'create_transaction',
                'chart_account_id' => $water->id,
            ]],
        ])
        ->assertOk();

    $transaction = Transaction::query()->findOrFail($entry->fresh()->transaction_id);

    expect($transaction->comments)->toBe('Ask accountant about this bill')
        ->and($transaction->is_flagged)->toBeTrue()
        ->and($entry->fresh()->notes)->toBe('Ask accountant about this bill');
});

it('keeps a typed note on the statement line when the line is accepted', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = codingEntity($user);
    $account = codingAccount($entity, $user);
    $water = ChartOfAccount::query()->where('account_code', '5100')->firstOrFail();

    $entry = BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-09',
        'amount' => -84.20,
        'description' => 'SOUTH EAST WATER',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.apply', $account), [
            'business_entity_id' => $entity->id,
            'matches' => [[
                'bank_entry_id' => $entry->id,
                'action' => 'create_transaction',
                'chart_account_id' => $water->id,
                'comments' => 'Check the meter reading',
                'is_flagged' => true,
            ]],
        ])
        ->assertOk();

    $entry->refresh();
    $transaction = Transaction::query()->findOrFail($entry->transaction_id);

    expect($entry->notes)->toBe('Check the meter reading')
        ->and($entry->discuss_with_accountant)->toBeTrue()
        ->and($transaction->comments)->toBe('Check the meter reading')
        ->and($transaction->is_flagged)->toBeTrue();
});

it('recodes account and gst on a reconciled line without unmatching', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = codingEntity($user);
    $account = codingAccount($entity, $user);
    $water = ChartOfAccount::query()->where('account_code', '5100')->firstOrFail();
    $rates = ChartOfAccount::query()->where('account_code', '5140')->firstOrFail();

    $entry = BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-10',
        'amount' => -55.00,
        'description' => 'Office supplies',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.apply', $account), [
            'business_entity_id' => $entity->id,
            'matches' => [[
                'bank_entry_id' => $entry->id,
                'action' => 'create_transaction',
                'chart_account_id' => $water->id,
            ]],
        ])
        ->assertOk();

    $transaction = Transaction::query()->findOrFail($entry->fresh()->transaction_id);
    $originalDate = $transaction->date->toDateString();
    $originalAmount = (float) $transaction->amount;

    $this->actingAs($user)
        ->get(route('bank-accounts.transactions.page', [
            'bankAccount' => $account,
            'business_entity_id' => $entity->id,
        ]))
        ->assertOk()
        ->assertSee('Save coding')
        ->assertSee('data-bank-tx-recode', false);

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.recode', $account), [
            'business_entity_id' => $entity->id,
            'transaction_id' => $transaction->id,
            'chart_of_account_id' => $rates->id,
            'gst_basis' => 'inclusive',
            'gst_amount' => 5,
        ])
        ->assertOk()
        ->assertJsonPath('success', true);

    $transaction->refresh();

    expect($transaction->chart_of_account_id)->toBe($rates->id)
        ->and($transaction->gst_basis)->toBe('inclusive')
        ->and((float) $transaction->gst_amount)->toBe(5.0)
        ->and($transaction->date->toDateString())->toBe($originalDate)
        ->and((float) $transaction->amount)->toBe($originalAmount)
        ->and($entry->fresh()->transaction_id)->toBe($transaction->id);
});

it('rejects exclusive gst when recoding a reconciled line', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = codingEntity($user);
    $account = codingAccount($entity, $user);

    $entry = BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-10',
        'amount' => -55.00,
        'description' => 'Office supplies',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.apply', $account), [
            'business_entity_id' => $entity->id,
            'matches' => [[
                'bank_entry_id' => $entry->id,
                'action' => 'create_transaction',
                'transaction_type' => 'other_expenses',
            ]],
        ])
        ->assertOk();

    $transaction = Transaction::query()->findOrFail($entry->fresh()->transaction_id);

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.recode', $account), [
            'business_entity_id' => $entity->id,
            'transaction_id' => $transaction->id,
            'gst_basis' => 'exclusive',
            'gst_amount' => 5,
        ])
        ->assertStatus(422);
});
