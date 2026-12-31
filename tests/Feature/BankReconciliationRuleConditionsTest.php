<?php

use App\Models\BankAccount;
use App\Models\BankReconciliationRule;
use App\Models\BankStatementEntry;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BankCsvStatementParser;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function ruleConditionEntity(User $user, string $name = 'Rule Conditions Pty Ltd'): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => $name,
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'rule-conditions@example.test',
        'phone_number' => '0400000000',
        'user_id' => $user->id,
    ]);
}

function ruleConditionAccount(BusinessEntity $entity, User $user, string $purpose = BankAccount::PURPOSE_GENERAL, string $number = '12341821'): BankAccount
{
    return BankAccount::create([
        'business_entity_id' => $entity->id,
        'user_id' => $user->id,
        'bank_name' => 'Westpac',
        'bsb' => '033002',
        'account_number' => $number,
        'account_name' => 'Westpac '.$purpose,
        'account_purpose' => $purpose,
        'holder_type' => BankAccount::HOLDER_ENTITY,
        'holder_entity_id' => $entity->id,
    ]);
}

it('does not let a twelve dollar fee rule match a twelve hundred payment', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = ruleConditionEntity($user);
    $account = ruleConditionAccount($entity, $user);
    $fees = ChartOfAccount::query()->where('account_type', 'expense')->firstOrFail();

    BankReconciliationRule::factory()->create([
        'business_entity_id' => $entity->id,
        'name' => 'Bank fee',
        'match_text' => 'ACCOUNT FEE',
        'direction' => BankReconciliationRule::DIRECTION_OUT,
        'amount_equals' => 12,
        'chart_account_id' => $fees->id,
        'transaction_type' => 'other_expenses',
    ]);

    BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-09',
        'amount' => -1200,
        'description' => 'ACCOUNT FEE PAYMENT',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.unmatched-lines.page', [
            'bankAccount' => $account,
            'business_entity_id' => $entity->id,
        ]))
        ->assertOk()
        ->assertDontSee('Bank rule: Bank fee');
});

it('matches a money out fee rule and skips a money in line with the same text', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = ruleConditionEntity($user);
    $account = ruleConditionAccount($entity, $user);
    $fees = ChartOfAccount::query()->where('account_type', 'expense')->firstOrFail();

    BankReconciliationRule::factory()->create([
        'business_entity_id' => $entity->id,
        'name' => 'Bank fee',
        'match_text' => 'ACCOUNT FEE',
        'direction' => BankReconciliationRule::DIRECTION_OUT,
        'amount_equals' => 12,
        'chart_account_id' => $fees->id,
        'transaction_type' => 'other_expenses',
    ]);

    BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-09',
        'amount' => -12,
        'description' => 'ACCOUNT FEE',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.unmatched-lines.page', [
            'bankAccount' => $account,
            'business_entity_id' => $entity->id,
        ]))
        ->assertOk()
        ->assertSee('Bank rule: Bank fee');

    BankStatementEntry::query()->delete();

    BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-10',
        'amount' => 12,
        'description' => 'ACCOUNT FEE',
        'transaction_type' => 'credit',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.unmatched-lines.page', [
            'bankAccount' => $account,
            'business_entity_id' => $entity->id,
        ]))
        ->assertOk()
        ->assertDontSee('Bank rule: Bank fee');
});

it('requires every text condition in all mode and only one in any mode', function () {
    $all = new BankReconciliationRule([
        'match_text' => 'ACCOUNT FEE',
        'payee_match_text' => 'WESTPAC',
        'match_mode' => BankReconciliationRule::MATCH_ALL,
        'direction' => BankReconciliationRule::DIRECTION_ANY,
    ]);
    $any = new BankReconciliationRule([
        'match_text' => 'ACCOUNT FEE',
        'payee_match_text' => 'WESTPAC',
        'match_mode' => BankReconciliationRule::MATCH_ANY,
        'direction' => BankReconciliationRule::DIRECTION_ANY,
    ]);

    $entry = new BankStatementEntry([
        'amount' => -12,
        'description' => 'ACCOUNT FEE',
        'meta' => ['payee' => 'OTHER BANK'],
    ]);

    expect($all->matchesEntry($entry))->toBeFalse()
        ->and($any->matchesEntry($entry))->toBeTrue();
});

it('does not match a payee condition when payee was not imported', function () {
    $rule = new BankReconciliationRule([
        'payee_match_text' => 'WESTPAC',
        'match_mode' => BankReconciliationRule::MATCH_ALL,
        'direction' => BankReconciliationRule::DIRECTION_ANY,
    ]);

    $entry = new BankStatementEntry([
        'amount' => -12,
        'description' => 'ACCOUNT FEE',
        'meta' => [],
    ]);

    expect($rule->matchesEntry($entry))->toBeFalse();
});

it('matches payee and reference when those values were imported', function () {
    $rule = new BankReconciliationRule([
        'payee_match_text' => 'SOUTH EAST WATER',
        'reference_match_text' => 'INV-88',
        'match_mode' => BankReconciliationRule::MATCH_ALL,
        'direction' => BankReconciliationRule::DIRECTION_OUT,
    ]);

    $entry = new BankStatementEntry([
        'amount' => -84.20,
        'description' => 'Direct debit',
        'meta' => ['payee' => 'South East Water', 'reference' => 'INV-88-SEPT'],
    ]);

    expect($rule->matchesEntry($entry))->toBeTrue();
});

it('lets the first rule in sort order win', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = ruleConditionEntity($user);
    $account = ruleConditionAccount($entity, $user);
    $water = ChartOfAccount::query()->where('account_code', '5100')->firstOrFail();
    $other = ChartOfAccount::query()->where('account_type', 'expense')->where('id', '!=', $water->id)->firstOrFail();

    BankReconciliationRule::factory()->create([
        'business_entity_id' => $entity->id,
        'name' => 'Broad water',
        'match_text' => 'WATER',
        'chart_account_id' => $other->id,
        'sort_order' => 2,
    ]);
    BankReconciliationRule::factory()->create([
        'business_entity_id' => $entity->id,
        'name' => 'South East Water',
        'match_text' => 'SOUTH EAST WATER',
        'chart_account_id' => $water->id,
        'sort_order' => 1,
    ]);

    BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-09',
        'amount' => -84.20,
        'description' => 'SOUTH EAST WATER DIRECT DEBIT',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.unmatched-lines.page', [
            'bankAccount' => $account,
            'business_entity_id' => $entity->id,
        ]))
        ->assertOk()
        ->assertSee('Bank rule: South East Water')
        ->assertDontSee('Bank rule: Broad water');
});

it('suggests an internal transfer from a transfer rule without posting', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = ruleConditionEntity($user);
    $offset = ruleConditionAccount($entity, $user, BankAccount::PURPOSE_OFFSET, '55550001');
    $loan = ruleConditionAccount($entity, $user, BankAccount::PURPOSE_LOAN, '55550002');

    BankReconciliationRule::factory()->create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $offset->id,
        'name' => 'Offset to loan',
        'rule_type' => BankReconciliationRule::TYPE_TRANSFER,
        'match_text' => 'TRANSFER TO LOAN',
        'direction' => BankReconciliationRule::DIRECTION_OUT,
        'counterpart_bank_account_id' => $loan->id,
        'chart_account_id' => null,
        'transaction_type' => null,
    ]);

    $entry = BankStatementEntry::create([
        'bank_account_id' => $offset->id,
        'date' => '2026-08-15',
        'amount' => -2000,
        'description' => 'TRANSFER TO LOAN',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.unmatched-lines.page', [
            'bankAccount' => $offset,
            'business_entity_id' => $entity->id,
        ]))
        ->assertOk()
        ->assertSee('Bank rule: Offset to loan')
        ->assertSee('Create · Internal Transfer')
        ->assertDontSee('data-cash-coding-grid', false);

    expect($entry->fresh()->transaction_id)->toBeNull()
        ->and(Transaction::query()->count())->toBe(0);
});

it('lets a paired transfer win over a transfer rule', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = ruleConditionEntity($user);
    $offset = ruleConditionAccount($entity, $user, BankAccount::PURPOSE_OFFSET, '66660001');
    $loan = ruleConditionAccount($entity, $user, BankAccount::PURPOSE_LOAN, '66660002');

    BankReconciliationRule::factory()->create([
        'business_entity_id' => $entity->id,
        'name' => 'Offset to loan',
        'rule_type' => BankReconciliationRule::TYPE_TRANSFER,
        'match_text' => 'TRANSFER TO LOAN',
        'counterpart_bank_account_id' => $loan->id,
        'transaction_type' => null,
    ]);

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
        'description' => 'TRANSFER TO LOAN',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.unmatched-lines.page', [
            'bankAccount' => $offset,
            'business_entity_id' => $entity->id,
        ]))
        ->assertOk()
        ->assertSee('Paired with Loan repayment')
        ->assertDontSee('Bank rule: Offset to loan');
});

it('saves money out when a cash coding line is saved as a bank rule', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = ruleConditionEntity($user);
    $account = ruleConditionAccount($entity, $user);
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
                'save_as_rule' => true,
            ]],
        ])
        ->assertOk();

    $rule = BankReconciliationRule::query()->first();

    expect($rule)->not->toBeNull()
        ->and($rule->direction)->toBe(BankReconciliationRule::DIRECTION_OUT)
        ->and($rule->amount_equals)->toBeNull();
});

it('saves a transfer rule from the rules page', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = ruleConditionEntity($user);
    $offset = ruleConditionAccount($entity, $user, BankAccount::PURPOSE_OFFSET, '77770001');
    $loan = ruleConditionAccount($entity, $user, BankAccount::PURPOSE_LOAN, '77770002');

    $this->actingAs($user)
        ->post(route('bank-accounts.rules.store'), [
            'business_entity_id' => $entity->id,
            'name' => 'Offset to loan',
            'rule_type' => 'transfer',
            'match_text' => 'TRANSFER TO LOAN',
            'direction' => 'out',
            'match_mode' => 'all',
            'bank_account_id' => $offset->id,
            'counterpart_bank_account_id' => $loan->id,
            'is_active' => '1',
        ])
        ->assertRedirect(route('bank-accounts.rules.index', ['business_entity_id' => $entity->id]));

    $this->actingAs($user)
        ->get(route('bank-accounts.rules.index', ['business_entity_id' => $entity->id]))
        ->assertOk()
        ->assertSee('Offset to loan')
        ->assertSee('TRANSFER TO LOAN')
        ->assertSee('Transfer');
});

it('falls through to the next rule when the first match cannot be used on the account', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = ruleConditionEntity($user);
    $account = ruleConditionAccount($entity, $user);
    $water = ChartOfAccount::query()->where('account_code', '5100')->firstOrFail();

    BankReconciliationRule::factory()->create([
        'business_entity_id' => $entity->id,
        'name' => 'Transfer into this account',
        'rule_type' => BankReconciliationRule::TYPE_TRANSFER,
        'match_text' => 'WATER',
        'counterpart_bank_account_id' => $account->id,
        'transaction_type' => null,
        'sort_order' => 1,
    ]);
    BankReconciliationRule::factory()->create([
        'business_entity_id' => $entity->id,
        'name' => 'South East Water',
        'match_text' => 'SOUTH EAST WATER',
        'chart_account_id' => $water->id,
        'sort_order' => 2,
    ]);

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
        ->assertSee('Bank rule: South East Water');
});

it('moves a rule up even when two rules share the same order value', function () {
    $user = User::factory()->create();
    $entity = ruleConditionEntity($user);

    $first = BankReconciliationRule::factory()->create([
        'business_entity_id' => $entity->id,
        'name' => 'First',
        'sort_order' => 1,
    ]);
    $second = BankReconciliationRule::factory()->create([
        'business_entity_id' => $entity->id,
        'name' => 'Second',
        'sort_order' => 1,
    ]);

    $this->actingAs($user)
        ->post(route('bank-accounts.rules.move', $second), ['direction' => 'up'])
        ->assertRedirect(route('bank-accounts.rules.index', ['business_entity_id' => $entity->id]));

    expect($second->fresh()->sort_order)->toBe(1)
        ->and($first->fresh()->sort_order)->toBe(2);
});

it('saves a transfer rule with its other account when a transfer line is saved as a rule', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = ruleConditionEntity($user);
    $offset = ruleConditionAccount($entity, $user, BankAccount::PURPOSE_OFFSET, '88880001');
    $loan = ruleConditionAccount($entity, $user, BankAccount::PURPOSE_LOAN, '88880002');

    $offsetEntry = BankStatementEntry::create([
        'bank_account_id' => $offset->id,
        'date' => '2026-08-16',
        'amount' => -1500,
        'description' => 'REGULAR LOAN TOPUP',
        'transaction_type' => 'debit',
    ]);
    $loanEntry = BankStatementEntry::create([
        'bank_account_id' => $loan->id,
        'date' => '2026-08-20',
        'amount' => -900,
        'description' => 'SCHEDULED REPAYMENT',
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
                'save_as_rule' => true,
            ]],
        ])
        ->assertOk();

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.apply', $loan), [
            'business_entity_id' => $entity->id,
            'matches' => [[
                'bank_entry_id' => $loanEntry->id,
                'action' => 'create_transaction',
                'transaction_type' => 'loan_repayments',
                'save_as_rule' => true,
            ]],
        ])
        ->assertOk();

    $transferRule = BankReconciliationRule::query()->where('bank_account_id', $offset->id)->firstOrFail();
    $loanRule = BankReconciliationRule::query()->where('bank_account_id', $loan->id)->firstOrFail();

    expect($transferRule->rule_type)->toBe(BankReconciliationRule::TYPE_TRANSFER)
        ->and($transferRule->counterpart_bank_account_id)->toBe($loan->id)
        ->and($loanRule->rule_type)->toBe(BankReconciliationRule::TYPE_CODING)
        ->and($loanRule->transaction_type)->toBe('loan_repayments');
});

it('maps a separate payee column and stores it on the parsed line', function () {
    $path = tempnam(sys_get_temp_dir(), 'bankcsv_').'.csv';
    file_put_contents($path, <<<'CSV'
Date,Description,Payee,Amount,Reference
09/08/2026,Direct debit,South East Water,-84.20,INV-88
CSV);

    $parser = new BankCsvStatementParser;
    $inspect = $parser->inspectFile($path);

    expect($inspect['suggested_mapping']['description'])->toBe('Description')
        ->and($inspect['suggested_mapping']['payee'])->toBe('Payee')
        ->and($inspect['suggested_mapping']['reference'])->toBe('Reference');

    $parsed = $parser->parseFile($path, 'Test Bank', $inspect['suggested_mapping']);

    expect($parsed['entries'][0]['payee'])->toBe('South East Water')
        ->and($parsed['entries'][0]['reference'])->toBe('INV-88');

    @unlink($path);
});
