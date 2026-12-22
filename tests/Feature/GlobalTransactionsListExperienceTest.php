<?php

use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePaymentAllocation;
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
    $response->assertSee('Total — Income', false);
    $response->assertDontSee('matching filters');
    $response->assertSee('data-tx-filters-active="0"', false);
    $response->assertDontSee('date_from=', false);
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
        ->get(route('transactions.index', ['q' => 'Last year rates', 'all_dates' => 1]))
        ->assertOk()
        ->assertSee('Last year rates');
});

it('keeps search on the default list inside the current financial year', function () {
    $this->travelTo('2026-12-22');
    [$user, $entity] = globalTransactionsListFixture();

    globalTransactionsListRow($entity, [
        'date' => '2026-08-15',
        'description' => 'Current year rates',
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

    $this->actingAs($user)
        ->get(route('transactions.index', ['q' => 'rates']))
        ->assertOk()
        ->assertSee('Current year rates')
        ->assertDontSee('Last year rates')
        ->assertSee('data-tx-fy-default-notice', false)
        ->assertDontSee('date_from=', false)
        ->assertSee('data-tx-filters-active="1"', false);
});

it('keeps the financial year notice after sorting the default list', function () {
    $this->travelTo('2026-12-22');
    [$user, $entity] = globalTransactionsListFixture();

    globalTransactionsListRow($entity, [
        'description' => 'Sortable rent',
    ]);

    $this->actingAs($user)
        ->get(route('transactions.index', ['sort' => 'description', 'order' => 'asc']))
        ->assertOk()
        ->assertSee('Sortable rent')
        ->assertSee('data-tx-fy-default-notice', false)
        ->assertDontSee('date_from=', false)
        ->assertDontSee('matching filters')
        ->assertSee('data-tx-filters-active="0"', false);
});

it('keeps the financial year notice on later pages of the default list', function () {
    $this->travelTo('2026-12-22');
    [$user, $entity] = globalTransactionsListFixture();

    foreach (range(1, 51) as $index) {
        globalTransactionsListRow($entity, [
            'description' => 'Paged rent '.$index,
            'date' => '2026-08-15',
            'amount' => 10,
        ]);
    }

    $this->actingAs($user)
        ->get(route('transactions.index', ['page' => 2]))
        ->assertOk()
        ->assertSee('data-tx-fy-default-notice', false)
        ->assertDontSee('date_from=', false)
        ->assertDontSee('matching filters');
});

it('keeps the entity filter when showing all dates', function () {
    $this->travelTo('2026-12-22');
    [$user, $entity] = globalTransactionsListFixture();
    $other = BusinessEntity::create([
        'legal_name' => 'Other List Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '2 Test Street',
        'registered_email' => 'other-list@example.test',
        'phone_number' => '0400000167',
        'user_id' => $user->id,
    ]);

    globalTransactionsListRow($entity, [
        'description' => 'Kept entity rent',
    ]);
    globalTransactionsListRow($other, [
        'description' => 'Other entity rent',
    ]);
    globalTransactionsListRow($entity, [
        'date' => '2026-03-10',
        'paid_at' => '2026-03-10',
        'description' => 'Kept entity last year',
        'amount' => 80,
        'transaction_type' => 'other_expenses',
    ]);

    $default = $this->actingAs($user)
        ->get(route('transactions.index', ['entity_id' => $entity->id]));

    $default->assertOk();
    $default->assertSee('Kept entity rent');
    $default->assertDontSee('Other entity rent');
    $default->assertSee('entity_id='.$entity->id, false);
    $default->assertSee('all_dates=1', false);
    $default->assertSee('data-tx-filters-clear-url="'.e(route('transactions.index', [
        'all_dates' => 1,
        'entity_id' => $entity->id,
    ])).'"', false);

    $this->actingAs($user)
        ->get(route('transactions.index', [
            'entity_id' => $entity->id,
            'all_dates' => 1,
        ]))
        ->assertOk()
        ->assertSee('Kept entity rent')
        ->assertSee('Kept entity last year')
        ->assertDontSee('Other entity rent')
        ->assertDontSee('data-tx-fy-default-notice', false);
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
        ->assertSee('$150.00')
        ->assertSee('matching filters');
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

it('shows a dash for payment channel when a paid transaction has no bank account', function () {
    $this->travelTo('2026-12-22');
    [$user, $entity] = globalTransactionsListFixture();

    $transaction = globalTransactionsListRow($entity, [
        'description' => 'Paid without bank',
        'amount' => 75,
        'transaction_type' => 'other_expenses',
        'payment_status' => 'paid',
        'paid_at' => '2026-08-15',
        'bank_account_id' => null,
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
    ]);

    $this->actingAs($user)
        ->get(route('transactions.show', $transaction))
        ->assertOk()
        ->assertSee('Payment Channel')
        ->assertSeeInOrder([
            'Payment Channel',
            '—',
            'Paid By',
        ])
        ->assertDontSee(Transaction::nonBankFundingGlHint());
});

it('keeps the director funds hint when a paid transaction has no bank account', function () {
    $this->travelTo('2026-12-22');
    [$user, $entity] = globalTransactionsListFixture();

    $transaction = globalTransactionsListRow($entity, [
        'description' => 'Director paid rates',
        'amount' => 75,
        'transaction_type' => 'other_expenses',
        'payment_status' => 'paid',
        'paid_at' => '2026-08-15',
        'bank_account_id' => null,
        'payment_channel' => Transaction::PAYMENT_CHANNEL_DIRECTOR_FUNDS,
    ]);

    $this->actingAs($user)
        ->get(route('transactions.show', $transaction))
        ->assertOk()
        ->assertSee('Payment Channel')
        ->assertSeeInOrder([
            'Payment Channel',
            '—',
            Transaction::nonBankFundingGlHint(),
        ])
        ->assertDontSee('Director funds (loan 2500)');
});

it('counts expanded invoice expense lines in gst expense totals', function () {
    $this->travelTo('2026-12-22');
    [$user, $entity] = globalTransactionsListFixture();

    ChartOfAccount::create([
        'account_code' => '4100',
        'account_name' => 'Rental Income',
        'account_type' => 'income',
        'account_category' => 'operating_income',
        'is_active' => true,
    ]);
    ChartOfAccount::create([
        'account_code' => '5100',
        'account_name' => 'Water Service Expenses',
        'account_type' => 'expense',
        'account_category' => 'operating_expense',
        'is_active' => true,
    ]);
    ChartOfAccount::create([
        'account_code' => '5110',
        'account_name' => 'Management Fees',
        'account_type' => 'expense',
        'account_category' => 'operating_expense',
        'is_active' => true,
    ]);

    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-LIST-DEDUCT',
        'issue_date' => '2026-08-01',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'paid',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 812,
        'gst_amount' => 90,
        'total_amount' => 902,
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0.1,
        'gst_treatment' => 'income',
        'account_code' => '4100',
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Management Fee',
        'quantity' => 1,
        'unit_price' => -110,
        'line_total' => -110,
        'gst_rate' => 0.1,
        'gst_treatment' => 'expense',
        'account_code' => '5110',
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Water usage paid',
        'quantity' => 1,
        'unit_price' => -88,
        'line_total' => -88,
        'gst_rate' => 0,
        'account_code' => '5100',
    ]);

    $payment = globalTransactionsListRow($entity, [
        'date' => '2026-08-16',
        'paid_at' => '2026-08-16',
        'amount' => 902,
        'gst_amount' => 0,
        'description' => 'Rent receipt with deductions',
        'transaction_type' => 'invoice_payment',
        'invoice_number' => 'INV-LIST-DEDUCT',
    ]);
    InvoicePaymentAllocation::create([
        'transaction_id' => $payment->id,
        'invoice_id' => $invoice->id,
        'amount' => 902,
    ]);

    globalTransactionsListRow($entity, [
        'date' => '2026-09-10',
        'paid_at' => '2026-09-10',
        'amount' => 220,
        'gst_amount' => 20,
        'gst_basis' => 'inclusive',
        'description' => 'September repair',
        'transaction_type' => 'repairs_maintenance',
    ]);

    $response = $this->actingAs($user)->get(route('transactions.index', [
        'entity_id' => $entity->id,
        'date_from' => '2026-07-01',
        'date_to' => '2026-09-30',
        'payment_status' => 'paid',
        'cash_dated' => 1,
        'gst_activity' => 1,
        'gst_component' => 'expenses',
    ]));

    $response->assertOk();
    $response->assertSee('Management Fee');
    $response->assertSee('Water usage paid');
    $response->assertSee('September repair');
    $response->assertDontSee('Rent receipt with deductions');
    $response->assertSee('data-global-transactions-table', false);
    $response->assertDontSee('table-fixed', false);
    $response->assertDontSee('table-layout:fixed', false);
    $response->assertSee('min-w-[14rem]', false);
    $response->assertSee('Gross Amount');
    $response->assertSee('Filtered total — Income: <span class="font-medium text-green-700 dark:text-green-400">$0.00</span>', false);
    $response->assertSee('Filtered total — Expense: <span class="font-medium text-red-700 dark:text-red-400">$418.00</span>', false);
    $response->assertDontSee('$902.00');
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
