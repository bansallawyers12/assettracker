<?php

use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Transaction;
use App\Models\TransactionLine;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Posted journal lines for a transaction, totalled per account code => [debit, credit].
 *
 * @return array<string, array{0: float, 1: float}>
 */
function expenseGstLedgerLines(Transaction $transaction): array
{
    $entryIds = JournalEntry::query()
        ->where('source_type', Transaction::class)
        ->where('source_id', $transaction->id)
        ->pluck('id');

    return JournalLine::query()
        ->whereIn('journal_entry_id', $entryIds)
        ->with('chartOfAccount')
        ->get()
        ->groupBy(fn (JournalLine $line) => (string) $line->chartOfAccount->account_code)
        ->map(fn ($lines) => [
            round((float) $lines->sum(fn (JournalLine $line) => (float) $line->debit_amount), 2),
            round((float) $lines->sum(fn (JournalLine $line) => (float) $line->credit_amount), 2),
        ])
        ->all();
}

/**
 * @return array{0: BusinessEntity, 1: BankAccount}
 */
function expenseGstFixture(): array
{
    $entity = BusinessEntity::create([
        'legal_name' => 'Expense GST Cutover Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'expense-gst@example.test',
        'phone_number' => '0400000000',
    ]);
    $bank = BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '11112222',
        'account_name' => 'Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ]);

    return [$entity, $bank];
}

it('sets the clearing flag when a dashboard split is saved without model events', function () {
    $source = file_get_contents(app_path('Http/Controllers/BusinessEntityController.php'));

    expect($source)->toContain('Transaction::withoutEvents')
        ->and($source)->toContain('$transaction->expense_gst_on_clearing = true');
});

it('debits GST on a new expense to 2100 and leaves 1140 unused', function () {
    $this->seed(ChartOfAccountSeeder::class);
    [$entity, $bank] = expenseGstFixture();

    $transaction = Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-12-08',
        'paid_at' => '2026-12-08',
        'amount' => 220,
        'gst_amount' => 20,
        'gst_basis' => 'inclusive',
        'description' => 'Water rates',
        'transaction_type' => 'water_service_expenses',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
    ]);

    expect($transaction->postsExpenseGstToClearing())->toBeTrue()
        ->and(expenseGstLedgerLines($transaction))->toEqual([
            '1100' => [0.0, 220.0],
            '5100' => [200.0, 0.0],
            '2100' => [20.0, 0.0],
        ]);
});

it('keeps an existing expense on 1140 when that transaction is edited', function () {
    $this->seed(ChartOfAccountSeeder::class);
    [$entity, $bank] = expenseGstFixture();
    ChartOfAccount::where('account_code', '1140')->delete();

    $transaction = new Transaction([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-08-10',
        'paid_at' => '2026-08-10',
        'amount' => 220,
        'gst_amount' => 20,
        'gst_basis' => 'inclusive',
        'description' => 'Water rates already booked',
        'transaction_type' => 'water_service_expenses',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
    ]);
    $transaction->expense_gst_on_clearing = false;
    $transaction->save();

    expect($transaction->postsExpenseGstToClearing())->toBeFalse()
        ->and(expenseGstLedgerLines($transaction))->toEqual([
            '1100' => [0.0, 220.0],
            '5100' => [200.0, 0.0],
            '1140' => [20.0, 0.0],
        ]);

    $transaction->update([
        'amount' => 330,
        'gst_amount' => 30,
    ]);

    expect($transaction->fresh()->postsExpenseGstToClearing())->toBeFalse()
        ->and(expenseGstLedgerLines($transaction))->toEqual([
            '1100' => [0.0, 330.0],
            '5100' => [300.0, 0.0],
            '1140' => [30.0, 0.0],
        ]);
});

it('still credits GST on income to 2100', function () {
    $this->seed(ChartOfAccountSeeder::class);
    [$entity, $bank] = expenseGstFixture();

    $transaction = Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-12-08',
        'paid_at' => '2026-12-08',
        'amount' => 1100,
        'gst_amount' => 100,
        'gst_basis' => 'inclusive',
        'description' => 'Rent received',
        'transaction_type' => 'rental_income',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
    ]);

    expect(expenseGstLedgerLines($transaction))->toEqual([
        '1100' => [1100.0, 0.0],
        '4100' => [0.0, 1000.0],
        '2100' => [0.0, 100.0],
    ]);
});

it('nets purchase GST and sales GST on 2100 for a new split transaction', function () {
    $this->seed(ChartOfAccountSeeder::class);
    [$entity, $bank] = expenseGstFixture();

    $transaction = Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-12-08',
        'paid_at' => '2026-12-08',
        'amount' => 880,
        'description' => 'Rent less a bill',
        'transaction_type' => Transaction::TYPE_SPLIT,
        'payment_status' => 'unpaid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
    ]);

    TransactionLine::create([
        'transaction_id' => $transaction->id,
        'sort_order' => 1,
        'transaction_type' => 'rental_income',
        'amount' => 1100,
        'gst_amount' => 100,
        'gst_basis' => 'inclusive',
        'description' => 'Rent',
    ]);
    TransactionLine::create([
        'transaction_id' => $transaction->id,
        'sort_order' => 2,
        'transaction_type' => 'water_service_expenses',
        'amount' => 220,
        'gst_amount' => 20,
        'gst_basis' => 'inclusive',
        'description' => 'Water',
    ]);

    $transaction->unsetRelation('lines');
    $transaction->update(['payment_status' => 'paid']);

    expect($transaction->postsExpenseGstToClearing())->toBeTrue()
        ->and(expenseGstLedgerLines($transaction))->toEqual([
            '1100' => [880.0, 0.0],
            '4100' => [0.0, 1000.0],
            '5100' => [200.0, 0.0],
            '2100' => [20.0, 100.0],
        ]);
});
