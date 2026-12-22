<?php

use App\Models\BusinessEntity;
use App\Models\Transaction;
use App\Models\User;
use App\Support\FinancialYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @return array{User, BusinessEntity}
 */
function globalTransactionsListFixture(): array
{
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'List Experience Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'list-experience@example.test',
        'phone_number' => '0400000166',
        'user_id' => $user->id,
    ]);

    return [$user, $entity];
}

function globalTransactionsListRow(BusinessEntity $entity, array $overrides = []): Transaction
{
    return Transaction::create(array_merge([
        'business_entity_id' => $entity->id,
        'date' => '2026-08-15',
        'amount' => 110,
        'description' => 'Current year rent',
        'transaction_type' => 'rental_income',
        'payment_status' => 'paid',
        'paid_at' => '2026-08-15',
    ], $overrides));
}

it('defaults the portfolio list to the current financial year and keeps search visible', function () {
    $this->travelTo('2026-12-22');
    [$user, $entity] = globalTransactionsListFixture();

    globalTransactionsListRow($entity, [
        'date' => '2026-08-15',
        'description' => 'Current year rent',
        'amount' => 110,
        'transaction_type' => 'rental_income',
    ]);
    globalTransactionsListRow($entity, [
        'date' => '2026-03-10',
        'paid_at' => '2026-03-10',
        'description' => 'Last year rates',
        'amount' => 80,
        'transaction_type' => 'other_expenses',
    ]);

    $response = $this->actingAs($user)->get(route('transactions.index'));

    $response->assertOk();
    $response->assertSee('Current year rent');
    $response->assertDontSee('Last year rates');
    $response->assertSee('data-tx-fy-default-notice', false);
    $response->assertSee('data-global-transactions-search', false);
    $response->assertSee('data-global-transactions-add', false);
    $response->assertSee('Add transaction');
    $response->assertSee('Filtered total — Income', false);
    $response->assertSee('$110.00');
    $response->assertSee(FinancialYear::currentStart()->format('d/m/Y'));
    $response->assertDontSee('Invoice #');
    $response->assertSee('data-global-tx-amount', false);
});

it('can show every date and still find older rows by search', function () {
    $this->travelTo('2026-12-22');
    [$user, $entity] = globalTransactionsListFixture();

    globalTransactionsListRow($entity, [
        'date' => '2026-03-10',
        'paid_at' => '2026-03-10',
        'description' => 'Last year rates',
        'amount' => 80,
        'transaction_type' => 'other_expenses',
    ]);

    $this->actingAs($user)
        ->get(route('transactions.index', ['all_dates' => 1]))
        ->assertOk()
        ->assertSee('Last year rates')
        ->assertDontSee('data-tx-fy-default-notice', false);

    $this->actingAs($user)
        ->get(route('transactions.index', ['q' => 'Last year rates']))
        ->assertOk()
        ->assertSee('Last year rates');
});

it('totals the filtered set rather than only the current page', function () {
    $this->travelTo('2026-12-22');
    [$user, $entity] = globalTransactionsListFixture();

    globalTransactionsListRow($entity, [
        'description' => 'August rent',
        'amount' => 200,
        'transaction_type' => 'rental_income',
    ]);
    globalTransactionsListRow($entity, [
        'description' => 'August rates',
        'amount' => 50,
        'transaction_type' => 'other_expenses',
        'date' => '2026-08-16',
        'paid_at' => '2026-08-16',
    ]);

    $this->actingAs($user)
        ->get(route('transactions.index', [
            'date_from' => '2026-07-01',
            'date_to' => '2027-06-30',
        ]))
        ->assertOk()
        ->assertSee('Filtered total — Income', false)
        ->assertSee('$200.00')
        ->assertSee('Filtered total — Expense', false)
        ->assertSee('$50.00')
        ->assertSee('Filtered total — Net', false)
        ->assertSee('$150.00');
});

it('offers view for an unpaid bill with no bank account', function () {
    $this->travelTo('2026-12-22');
    [$user, $entity] = globalTransactionsListFixture();

    $transaction = globalTransactionsListRow($entity, [
        'description' => 'Unpaid council bill',
        'amount' => 95,
        'transaction_type' => 'other_expenses',
        'payment_status' => 'unpaid',
        'paid_at' => null,
        'bank_account_id' => null,
        'due_date' => '2026-09-01',
    ]);

    $list = $this->actingAs($user)->get(route('transactions.index'));
    $list->assertOk();
    $list->assertSee('Unpaid council bill');
    $list->assertSee(route('transactions.show', $transaction), false);

    $this->actingAs($user)
        ->get(route('transactions.show', [
            'transaction' => $transaction,
            'return_to' => 'transactions-list',
            'return_query' => 'date_from=2026-07-01&date_to=2027-06-30',
        ]))
        ->assertOk()
        ->assertSee('Unpaid council bill')
        ->assertSee('Back to Transactions');
});

it('returns to the same portfolio list after editing a transaction', function () {
    $this->travelTo('2026-12-22');
    [$user, $entity] = globalTransactionsListFixture();

    $transaction = globalTransactionsListRow($entity, [
        'description' => 'Editable rent',
        'payment_status' => 'unpaid',
        'paid_at' => null,
        'transaction_type' => 'rental_income',
        'amount' => 120,
    ]);

    $returnQuery = 'date_from=2026-07-01&date_to=2027-06-30&entity_id='.$entity->id;

    $this->actingAs($user)
        ->get(route('business-entities.transactions.edit', [
            $entity,
            $transaction,
            'return_to' => 'transactions-list',
            'return_query' => $returnQuery,
        ]))
        ->assertOk()
        ->assertSee('name="return_to" value="transactions-list"', false)
        ->assertSee('name="return_query"', false)
        ->assertSee('transactions?date_from=2026-07-01', false);

    $this->actingAs($user)
        ->from(route('business-entities.transactions.edit', [$entity, $transaction]))
        ->put(route('business-entities.transactions.update', [$entity, $transaction]), [
            'return_to' => 'transactions-list',
            'return_query' => $returnQuery,
            'date' => '2026-08-15',
            'amount' => '120.00',
            'description' => 'Editable rent',
            'transaction_type' => 'rental_income',
            'gst_basis' => '',
            'payment_status' => 'unpaid',
            'paid_by_select' => 'be:'.$entity->id,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('transactions.index', [
            'date_from' => '2026-07-01',
            'date_to' => '2027-06-30',
            'entity_id' => $entity->id,
        ]));
});
