<?php

use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AgedPayablesReportService;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @return array{0: User, 1: BusinessEntity, 2: BankAccount, 3: ChartOfAccount}
 */
function billDueDateFixture(): array
{
    test()->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Bill Due Date Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'bill-due-date@example.test',
        'phone_number' => '0400000000',
        'user_id' => $user->id,
    ]);
    $bank = BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '12345678',
        'account_name' => 'Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ]);
    $expense = ChartOfAccount::query()->where('account_code', '5900')->first()
        ?? ChartOfAccount::query()->where('account_type', 'expense')->firstOrFail();

    return [$user, $entity, $bank, $expense];
}

it('rejects an unpaid dashboard bill without a due date', function () {
    [$user, $entity, , $expense] = billDueDateFixture();

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('business-entities.transactions.store', $entity), [
            'date' => '2026-12-15',
            'payment_status' => 'unpaid',
            'lines' => [[
                'direction' => 'expense',
                'chart_of_account_id' => $expense->id,
                'amount' => '330.00',
                'description' => 'Council rates',
                'gst_basis' => 'none',
            ]],
        ])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHasErrors('due_date');

    expect(Transaction::query()->where('business_entity_id', $entity->id)->exists())->toBeFalse();
});

it('saves an unpaid dashboard bill when a due date is entered', function () {
    [$user, $entity, , $expense] = billDueDateFixture();

    $this->actingAs($user)
        ->post(route('business-entities.transactions.store', $entity), [
            'date' => '2026-12-15',
            'payment_status' => 'unpaid',
            'due_date' => '2026-12-01',
            'lines' => [[
                'direction' => 'expense',
                'chart_of_account_id' => $expense->id,
                'amount' => '330.00',
                'description' => 'Council rates',
                'gst_basis' => 'none',
            ]],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $transaction = Transaction::query()->where('business_entity_id', $entity->id)->sole();

    expect($transaction->payment_status)->toBe('unpaid')
        ->and($transaction->due_date?->toDateString())->toBe('2026-12-01');

    Carbon::setTestNow(Carbon::parse('2026-12-31 10:00:00', 'Australia/Melbourne'));
    $payables = app(AgedPayablesReportService::class)->report([(int) $entity->id]);
    Carbon::setTestNow();

    expect($payables['totals']['days_1_30'])->toBe(330.0)
        ->and($payables['totals']['current'])->toBe(0.0);
});

it('still saves a paid dashboard transaction without a due date', function () {
    [$user, $entity, $bank, $expense] = billDueDateFixture();

    $this->actingAs($user)
        ->post(route('business-entities.transactions.store', $entity), [
            'date' => '2026-12-15',
            'payment_status' => 'paid',
            'paid_at' => '2026-12-15',
            'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
            'bank_account_id' => $bank->id,
            'paid_by_select' => 'be:'.$entity->id,
            'lines' => [[
                'direction' => 'expense',
                'chart_of_account_id' => $expense->id,
                'amount' => '80.00',
                'description' => 'Paid expense',
                'gst_basis' => 'none',
            ]],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(Transaction::query()->where('business_entity_id', $entity->id)->sole()->due_date)->toBeNull();
});

it('rejects a draft dashboard bill without a due date', function () {
    [$user, $entity, , $expense] = billDueDateFixture();

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('business-entities.transactions.store', $entity), [
            'date' => '2026-12-15',
            'payment_status' => 'draft',
            'lines' => [[
                'direction' => 'expense',
                'chart_of_account_id' => $expense->id,
                'amount' => '50.00',
                'description' => 'Draft bill',
                'gst_basis' => 'none',
            ]],
        ])
        ->assertSessionHasErrors('due_date');
});

it('rejects an unpaid bank-account bill without a due date', function () {
    [$user, $entity, $bank] = billDueDateFixture();

    $this->actingAs($user)
        ->from(route('business-entities.bank-accounts.transactions.create', [$entity, $bank]))
        ->post(route('business-entities.bank-accounts.transactions.store', [$entity, $bank]), [
            'date' => '2026-12-15',
            'amount' => '120.00',
            'description' => 'Unpaid bank bill',
            'transaction_type' => 'other_expenses',
            'payment_status' => 'unpaid',
            'gst_basis' => 'none',
        ])
        ->assertSessionHasErrors('due_date');
});

it('keeps a bill with no due date in current aged payables', function () {
    [, $entity] = billDueDateFixture();
    Transaction::create([
        'business_entity_id' => $entity->id,
        'date' => '2026-12-20',
        'amount' => 330,
        'description' => 'Unpaid bill missing due date',
        'transaction_type' => 'other_expenses',
        'payment_status' => 'unpaid',
    ]);

    Carbon::setTestNow(Carbon::parse('2027-01-01 10:00:00', 'Australia/Melbourne'));
    $payables = app(AgedPayablesReportService::class)->report([(int) $entity->id]);
    Carbon::setTestNow();

    expect($payables['totals']['current'])->toBe(330.0)
        ->and($payables['totals']['days_1_30'])->toBe(0.0)
        ->and($payables['rows'][0]['bills'][0]['due_date'])->toBeNull()
        ->and($payables['rows'][0]['bills'][0]['due_label'])->toBe('No due date');
});

it('requires a due date when editing an unpaid bill', function () {
    [$user, $entity] = billDueDateFixture();
    $transaction = Transaction::create([
        'business_entity_id' => $entity->id,
        'date' => '2026-12-15',
        'amount' => 90,
        'description' => 'Legacy unpaid bill',
        'transaction_type' => 'other_expenses',
        'payment_status' => 'unpaid',
    ]);

    $this->actingAs($user)
        ->from(route('business-entities.transactions.edit', [$entity, $transaction]))
        ->put(route('business-entities.transactions.update', [$entity, $transaction]), [
            'date' => '2026-12-15',
            'amount' => '90.00',
            'description' => 'Legacy unpaid bill',
            'transaction_type' => 'other_expenses',
            'payment_status' => 'unpaid',
            'gst_basis' => 'none',
        ])
        ->assertSessionHasErrors('due_date');
});
