<?php

use App\Models\BusinessEntity;
use App\Models\Transaction;
use App\Models\TransactionLine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function unpaidExpenseEntity(): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => 'Unpaid Expense Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'unpaid-expense@example.test',
        'phone_number' => '0400000000',
    ]);
}

function unpaidExpenseBill(BusinessEntity $entity, array $overrides = []): Transaction
{
    return Transaction::create(array_merge([
        'business_entity_id' => $entity->id,
        'date' => '2026-12-01',
        'amount' => 110,
        'description' => 'Current supplier bill',
        'transaction_type' => 'other_expenses',
        'payment_status' => 'unpaid',
        'due_date' => '2026-12-20',
    ], $overrides));
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-15');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('lists unpaid expenses only and shows unpaid and overdue totals', function () {
    $user = User::factory()->create();
    $entity = unpaidExpenseEntity();

    unpaidExpenseBill($entity, [
        'description' => 'Overdue council rates',
        'amount' => 330,
        'due_date' => '2026-12-01',
        'transaction_type' => 'valuation_and_rates',
    ]);
    unpaidExpenseBill($entity);
    unpaidExpenseBill($entity, [
        'description' => 'Unpaid rent receipt',
        'amount' => 75,
        'transaction_type' => 'other_income',
        'due_date' => '2026-12-10',
    ]);

    $this->actingAs($user)
        ->get(route('bills-tasks.index', ['tab' => 'unpaid']))
        ->assertSuccessful()
        ->assertSee('Overdue council rates', false)
        ->assertSee('Current supplier bill', false)
        ->assertDontSee('Unpaid rent receipt', false)
        ->assertSee('$440.00', false)
        ->assertSee('2 bills', false)
        ->assertSee('$330.00 overdue', false)
        ->assertSee('Unpaid approved expenses, including those without a scheduled due date.', false);

    $this->actingAs($user)
        ->get(route('bills-tasks.index', ['tab' => 'due']))
        ->assertSuccessful()
        ->assertSee('Overdue council rates', false)
        ->assertSee('Current supplier bill', false)
        ->assertDontSee('Unpaid rent receipt', false);
});

it('selects the same bills as the transaction direction used by the dashboard', function () {
    $entity = unpaidExpenseEntity();

    unpaidExpenseBill($entity);
    unpaidExpenseBill($entity, ['transaction_type' => null]);
    unpaidExpenseBill($entity, ['transaction_type' => 'other_income']);
    unpaidExpenseBill($entity, ['transaction_type' => Transaction::TYPE_SPLIT]);

    // Exclusive GST tips this split to money out: 100 income against 95 + 9.50.
    $mixed = unpaidExpenseBill($entity, ['transaction_type' => Transaction::TYPE_SPLIT, 'amount' => 4.5]);
    $mixed->lines()->createMany([
        ['transaction_type' => 'other_income', 'amount' => 100],
        ['transaction_type' => 'other_expenses', 'amount' => 95, 'gst_basis' => 'exclusive', 'gst_amount' => 9.5],
    ]);

    $expected = Transaction::query()->awaitingPayment()->get()
        ->filter(fn (Transaction $transaction): bool => $transaction->direction === 'expense')
        ->pluck('id')->sort()->values()->all();

    expect($expected)->toHaveCount(3)
        ->and(Transaction::query()->awaitingExpensePayment()->orderBy('id')->pluck('id')->all())->toBe($expected);
});

it('leaves unpaid income out of the dashboard bill due items', function () {
    $user = User::factory()->create();
    $entity = unpaidExpenseEntity();

    unpaidExpenseBill($entity);
    unpaidExpenseBill($entity, [
        'description' => 'Unpaid rent receipt',
        'transaction_type' => 'other_income',
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSee('Bill due: Current supplier bill', false)
        ->assertDontSee('Unpaid rent receipt', false);
});

it('keeps a net-expense split bill on the unpaid list', function () {
    $user = User::factory()->create();
    $entity = unpaidExpenseEntity();

    $split = unpaidExpenseBill($entity, [
        'description' => 'Split water bill',
        'amount' => 80,
        'transaction_type' => Transaction::TYPE_SPLIT,
        'due_date' => '2026-12-18',
    ]);
    TransactionLine::create([
        'transaction_id' => $split->id,
        'sort_order' => 0,
        'transaction_type' => 'water_service_expenses',
        'amount' => 80,
        'gst_basis' => 'none',
        'gst_amount' => 0,
        'description' => 'Water',
    ]);

    $incomeSplit = unpaidExpenseBill($entity, [
        'description' => 'Split income receipt',
        'amount' => 50,
        'transaction_type' => Transaction::TYPE_SPLIT,
        'due_date' => '2026-12-18',
    ]);
    TransactionLine::create([
        'transaction_id' => $incomeSplit->id,
        'sort_order' => 0,
        'transaction_type' => 'other_income',
        'amount' => 50,
        'gst_basis' => 'none',
        'gst_amount' => 0,
        'description' => 'Income split',
    ]);

    $this->actingAs($user)
        ->get(route('bills-tasks.index', ['tab' => 'unpaid']))
        ->assertSuccessful()
        ->assertSee('Split water bill', false)
        ->assertDontSee('Split income receipt', false)
        ->assertSee('$80.00', false);
});
