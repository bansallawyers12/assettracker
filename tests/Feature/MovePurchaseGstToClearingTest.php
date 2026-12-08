<?php

use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Transaction;
use App\Services\PurchaseGstJournalMover;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @return array{0: BusinessEntity, 1: BankAccount}
 */
function purchaseGstMoveFixture(): array
{
    $entity = BusinessEntity::create([
        'legal_name' => 'GST Move Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'gst-move@example.test',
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

/**
 * @return array<string, array{0: float, 1: float}>
 */
function purchaseGstMoveLines(Transaction $transaction): array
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

it('moves transaction purchase GST from 1140 to 2100 and leaves other lines alone', function () {
    $this->seed(ChartOfAccountSeeder::class);
    [$entity, $bank] = purchaseGstMoveFixture();
    $receivable = ChartOfAccount::query()->where('account_code', '1140')->sole();
    $clearing = ChartOfAccount::query()->where('account_code', '2100')->sole();

    $legacy = new Transaction([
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
    $legacy->expense_gst_on_clearing = false;
    $legacy->save();

    $income = Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-08-11',
        'paid_at' => '2026-08-11',
        'amount' => 1100,
        'gst_amount' => 100,
        'gst_basis' => 'inclusive',
        'description' => 'Rent received',
        'transaction_type' => 'rental_income',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
    ]);

    $manual = JournalEntry::create([
        'business_entity_id' => $entity->id,
        'entry_date' => '2026-08-12',
        'reference_number' => 'MAN-1140',
        'description' => 'Manual GST receivable',
        'total_debit' => 15,
        'total_credit' => 15,
        'is_posted' => true,
        'source_type' => null,
        'source_id' => null,
    ]);
    $manualGst = JournalLine::create([
        'journal_entry_id' => $manual->id,
        'chart_of_account_id' => $receivable->id,
        'debit_amount' => 15,
        'credit_amount' => 0,
        'description' => 'Typed onto GST Receivable',
    ]);
    JournalLine::create([
        'journal_entry_id' => $manual->id,
        'chart_of_account_id' => ChartOfAccount::query()->where('account_code', '1100')->value('id'),
        'debit_amount' => 0,
        'credit_amount' => 15,
        'description' => 'Cash',
    ]);

    $invoiceEntry = JournalEntry::create([
        'business_entity_id' => $entity->id,
        'entry_date' => '2026-08-13',
        'reference_number' => 'INV-1140',
        'description' => 'Invoice line left on 1140',
        'total_debit' => 5,
        'total_credit' => 5,
        'is_posted' => true,
        'source_type' => Invoice::class,
        'source_id' => 1,
    ]);
    $invoiceGst = JournalLine::create([
        'journal_entry_id' => $invoiceEntry->id,
        'chart_of_account_id' => $receivable->id,
        'debit_amount' => 5,
        'credit_amount' => 0,
        'description' => 'GST Receivable',
    ]);

    $result = app(PurchaseGstJournalMover::class)->move();

    expect($result)->toBe(['moved_lines' => 1, 'transactions_marked' => 1])
        ->and($legacy->fresh()->postsExpenseGstToClearing())->toBeTrue()
        ->and(purchaseGstMoveLines($legacy))->toEqual([
            '1100' => [0.0, 220.0],
            '5100' => [200.0, 0.0],
            '2100' => [20.0, 0.0],
        ])
        ->and(purchaseGstMoveLines($income))->toEqual([
            '1100' => [1100.0, 0.0],
            '4100' => [0.0, 1000.0],
            '2100' => [0.0, 100.0],
        ])
        ->and((int) $manualGst->fresh()->chart_of_account_id)->toBe($receivable->id)
        ->and((int) $invoiceGst->fresh()->chart_of_account_id)->toBe($receivable->id);

    $moved = JournalLine::query()
        ->whereHas('journalEntry', fn ($query) => $query
            ->where('source_type', Transaction::class)
            ->where('source_id', $legacy->id))
        ->where('chart_of_account_id', $clearing->id)
        ->sole();

    expect($moved->description)->toBe('GST')
        ->and((float) $moved->debit_amount)->toBe(20.0)
        ->and((float) $moved->credit_amount)->toBe(0.0);

    $legacy->refresh();
    $legacy->update(['amount' => 330, 'gst_amount' => 30]);

    expect($legacy->fresh()->postsExpenseGstToClearing())->toBeTrue()
        ->and(purchaseGstMoveLines($legacy))->toEqual([
            '1100' => [0.0, 330.0],
            '5100' => [300.0, 0.0],
            '2100' => [30.0, 0.0],
        ]);

    $again = app(PurchaseGstJournalMover::class)->move();
    expect($again)->toBe(['moved_lines' => 0, 'transactions_marked' => 0]);
});

it('previews the move without writing', function () {
    $this->seed(ChartOfAccountSeeder::class);
    [$entity, $bank] = purchaseGstMoveFixture();

    $legacy = new Transaction([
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
    $legacy->expense_gst_on_clearing = false;
    $legacy->save();

    expect(app(PurchaseGstJournalMover::class)->preview())->toBe(['lines' => 1, 'transactions' => 1]);

    $this->artisan('journals:move-purchase-gst-to-clearing', ['--dry-run' => true])
        ->assertSuccessful();

    expect($legacy->fresh()->postsExpenseGstToClearing())->toBeFalse()
        ->and(purchaseGstMoveLines($legacy))->toHaveKey('1140');
});
