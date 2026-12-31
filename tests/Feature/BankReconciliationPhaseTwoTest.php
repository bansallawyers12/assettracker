<?php

use App\Models\BankAccount;
use App\Models\BankReconciliationRule;
use App\Models\BankStatementEntry;
use App\Models\BankStatementLastCoding;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BankStatementApplyService;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function phaseTwoReconEntity(User $user, string $name = 'Phase Two Recon Pty Ltd'): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => $name,
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'phase-two-recon@example.test',
        'phone_number' => '0400000000',
        'user_id' => $user->id,
    ]);
}

function phaseTwoReconAccount(BusinessEntity $entity, User $user, string $purpose = BankAccount::PURPOSE_GENERAL): BankAccount
{
    return BankAccount::create([
        'business_entity_id' => $entity->id,
        'user_id' => $user->id,
        'bank_name' => 'Westpac',
        'bsb' => '033002',
        'account_number' => '12341821',
        'account_name' => 'Westpac Business Two',
        'account_purpose' => $purpose,
        'holder_type' => BankAccount::HOLDER_ENTITY,
        'holder_entity_id' => $entity->id,
    ]);
}

it('suggests last coding for SOUTH EAST WATER after a create', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = phaseTwoReconEntity($user);
    $account = phaseTwoReconAccount($entity, $user);
    $water = ChartOfAccount::query()->where('account_code', '5100')->firstOrFail();

    $first = BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-09',
        'amount' => -84.20,
        'description' => 'SOUTH EAST WATER',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.apply', $account), [
            'business_entity_id' => $entity->id,
            'matches' => [
                [
                    'bank_entry_id' => $first->id,
                    'action' => 'create_transaction',
                    'chart_account_id' => $water->id,
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('success', true);

    expect(BankStatementLastCoding::query()->where('description_key', 'SOUTH EAST WATER')->exists())->toBeTrue()
        ->and(Transaction::query()->where('description', 'SOUTH EAST WATER')->value('transaction_type'))->toBe('water_service_expenses')
        ->and(BankStatementLastCoding::query()->where('description_key', 'SOUTH EAST WATER')->value('transaction_type'))->toBe('water_service_expenses');

    BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-09-09',
        'amount' => -91.10,
        'description' => 'SOUTH EAST WATER 998877',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.unmatched-lines.page', [
            'bankAccount' => $account,
            'business_entity_id' => $entity->id,
        ]))
        ->assertOk()
        ->assertSee('Last coding')
        ->assertSee('5100')
        ->assertSee('Cash coding');
});

it('suggests a saved bank rule without posting the line', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = phaseTwoReconEntity($user);
    $account = phaseTwoReconAccount($entity, $user);
    $water = ChartOfAccount::query()->where('account_code', '5100')->firstOrFail();

    BankReconciliationRule::factory()->create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => null,
        'name' => 'Water',
        'match_text' => 'SOUTH EAST WATER',
        'chart_account_id' => $water->id,
        'transaction_type' => 'water_service_expenses',
        'is_active' => true,
    ]);

    $entry = BankStatementEntry::create([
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
        ->assertSee('Bank rule: Water')
        ->assertSee('data-cash-coding-grid', false);

    expect($entry->fresh()->transaction_id)->toBeNull()
        ->and(Transaction::query()->count())->toBe(0);
});

it('does not let a bank rule override an invoice match', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = phaseTwoReconEntity($user);
    $account = phaseTwoReconAccount($entity, $user);
    $otherIncome = ChartOfAccount::query()->where('account_code', '4900')->first()
        ?? ChartOfAccount::query()->where('account_type', 'income')->firstOrFail();

    Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-WATER-1',
        'issue_date' => '2026-08-01',
        'due_date' => '2026-08-15',
        'customer_name' => 'Alex Tenant',
        'subtotal' => 100,
        'gst_amount' => 0,
        'total_amount' => 100,
        'currency' => 'AUD',
        'status' => 'approved',
        'is_posted' => true,
    ]);

    BankReconciliationRule::factory()->create([
        'business_entity_id' => $entity->id,
        'name' => 'Tenant receipt',
        'match_text' => 'Alex Tenant',
        'chart_account_id' => $otherIncome->id,
        'transaction_type' => 'other_income',
        'is_active' => true,
    ]);

    BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-10',
        'amount' => 100,
        'description' => 'Alex Tenant rent',
        'transaction_type' => 'credit',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.unmatched-lines.page', [
            'bankAccount' => $account,
            'business_entity_id' => $entity->id,
        ]))
        ->assertOk()
        ->assertSee('Match · Invoice · INV-WATER-1')
        ->assertDontSee('Bank rule: Tenant receipt')
        ->assertDontSee('data-cash-coding-grid', false);
});

it('hides cash coding and match invoice on loan apply', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = phaseTwoReconEntity($user);
    $account = phaseTwoReconAccount($entity, $user, BankAccount::PURPOSE_LOAN);

    BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-09',
        'amount' => -120.00,
        'description' => 'Loan interest',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.unmatched-lines.page', [
            'bankAccount' => $account,
            'business_entity_id' => $entity->id,
        ]))
        ->assertOk()
        ->assertSee('Update loan activity')
        ->assertDontSee('data-cash-coding-grid', false)
        ->assertDontSee('Match invoice(s)');
});

it('posts cash coding 5100 as water service expenses even when the keyword type was rent utilities', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = phaseTwoReconEntity($user);
    $account = phaseTwoReconAccount($entity, $user);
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
            'matches' => [
                [
                    'bank_entry_id' => $entry->id,
                    'action' => 'create_transaction',
                    'transaction_type' => 'rent_utilities',
                    'chart_account_id' => $water->id,
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('success', true);

    expect($entry->fresh()->transaction?->transaction_type)->toBe('water_service_expenses')
        ->and($entry->fresh()->transaction?->chart_of_account_id)->toBe($water->id);
});

it('keeps the generic type when a refund lands in an expense account or the code is a loan charge', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $apply = app(BankStatementApplyService::class);
    $water = ChartOfAccount::query()->where('account_code', '5100')->firstOrFail();
    $interest = ChartOfAccount::query()->where('account_code', '7500')->firstOrFail();

    expect($apply->mapTransactionType($water, -84.20))->toBe('water_service_expenses')
        ->and($apply->mapTransactionType($water, 84.20))->toBe('sales_revenue')
        ->and($apply->mapTransactionType($interest, -120.00))->toBe('cogs');
});

it('keeps an explicit loan type when a chart account is sent on a loan ledger', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = phaseTwoReconEntity($user);
    $account = phaseTwoReconAccount($entity, $user, BankAccount::PURPOSE_LOAN);
    $water = ChartOfAccount::query()->where('account_code', '5100')->firstOrFail();

    $entry = BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-09',
        'amount' => -120.00,
        'description' => 'Loan fee',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.apply', $account), [
            'business_entity_id' => $entity->id,
            'matches' => [
                [
                    'bank_entry_id' => $entry->id,
                    'action' => 'create_transaction',
                    'transaction_type' => 'loan_fees',
                    'chart_account_id' => $water->id,
                ],
            ],
        ])
        ->assertOk();

    expect($entry->fresh()->transaction?->transaction_type)->toBe('loan_fees');
});

it('matches a bank rule when the statement description has extra spaces', function () {
    $rule = new BankReconciliationRule(['match_text' => 'SOUTH EAST WATER']);

    expect($rule->matchesDescription('Direct debit  south   east  water 1234'))->toBeTrue()
        ->and($rule->matchesDescription('YARRA VALLEY WATER'))->toBeFalse();

    $entry = new BankStatementEntry([
        'amount' => -84.20,
        'description' => 'Direct debit  south   east  water 1234',
    ]);
    $rule->direction = BankReconciliationRule::DIRECTION_ANY;
    $rule->match_mode = BankReconciliationRule::MATCH_ALL;

    expect($rule->matchesEntry($entry))->toBeTrue();
});

it('rejects a bank rule for an account the entity cannot use', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = phaseTwoReconEntity($user);
    $other = phaseTwoReconEntity($user, 'Phase Two Other Pty Ltd');
    $otherAccount = phaseTwoReconAccount($other, $user);
    $water = ChartOfAccount::query()->where('account_code', '5100')->firstOrFail();

    $this->actingAs($user)
        ->post(route('bank-accounts.rules.store'), [
            'business_entity_id' => $entity->id,
            'bank_account_id' => $otherAccount->id,
            'name' => 'Water',
            'match_text' => 'SOUTH EAST WATER',
            'chart_account_id' => $water->id,
        ])
        ->assertSessionHasErrors('bank_account_id');

    expect(BankReconciliationRule::query()->count())->toBe(0);
});

it('does not post a cash coding suggestion after the account picker is cleared', function () {
    $js = file_get_contents(resource_path('js/bank-reconciliation.js'));

    expect($js)->toContain("entryEl.dataset.cashCodingRow === '1' && chartSelect && !chartSelect.value && suggestedChartAccountId")
        ->and($js)->toContain("transactionType = '';");
});

it('saves a bank rule from the rules page', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = phaseTwoReconEntity($user);
    $water = ChartOfAccount::query()->where('account_code', '5100')->firstOrFail();

    $this->actingAs($user)
        ->post(route('bank-accounts.rules.store'), [
            'business_entity_id' => $entity->id,
            'name' => 'Water',
            'match_text' => 'SOUTH EAST WATER',
            'chart_account_id' => $water->id,
            'is_active' => '1',
        ])
        ->assertRedirect(route('bank-accounts.rules.index', ['business_entity_id' => $entity->id]));

    $this->actingAs($user)
        ->get(route('bank-accounts.rules.index', ['business_entity_id' => $entity->id]))
        ->assertOk()
        ->assertSee('SOUTH EAST WATER')
        ->assertSee('5100');
});
