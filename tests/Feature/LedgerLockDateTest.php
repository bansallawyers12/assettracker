<?php

use App\Exceptions\LedgerLockedException;
use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\InvoicePostingService;
use App\Services\ManualJournalEntryService;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['admin.email' => 'primary-admin@example.test']);
});

function lockEntity(): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => 'Lock Date Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'lock-date@example.test',
        'phone_number' => '0400000000',
    ]);
}

function lockBank(BusinessEntity $entity): BankAccount
{
    return BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '12345678',
        'account_name' => 'Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ]);
}

it('blocks a paid transaction on or before the lock date and still allows a draft', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $entity = lockEntity();
    $bank = lockBank($entity);
    $entity->update(['ledger_lock_date' => '2026-06-30']);

    expect(fn () => Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-06-30',
        'paid_at' => '2026-06-30',
        'amount' => 25,
        'description' => 'Locked expense',
        'transaction_type' => 'other_expenses',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
    ]))->toThrow(LedgerLockedException::class);

    $draft = Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-06-15',
        'amount' => 25,
        'description' => 'Draft bill',
        'transaction_type' => 'other_expenses',
        'payment_status' => Transaction::PAYMENT_STATUS_DRAFT,
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
    ]);

    expect($draft->isDraftBill())->toBeTrue()
        ->and(JournalEntry::query()->where('source_id', $draft->id)->exists())->toBeFalse();
});

it('allows a locked paid transaction to keep notes and flags', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $entity = lockEntity();
    $bank = lockBank($entity);

    $transaction = Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-06-10',
        'paid_at' => '2026-06-10',
        'amount' => 25,
        'description' => 'Paid expense',
        'transaction_type' => 'other_expenses',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
    ]);

    $entity->update(['ledger_lock_date' => '2026-06-30']);

    $transaction->update([
        'comments' => 'Discuss with accountant',
        'is_flagged' => true,
    ]);

    expect($transaction->fresh()->comments)->toBe('Discuss with accountant');

    expect(fn () => $transaction->update(['amount' => 30]))
        ->toThrow(LedgerLockedException::class);
});

it('blocks posting an invoice dated in the lock period', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $entity = lockEntity();
    $entity->update(['ledger_lock_date' => '2026-06-30']);

    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-LOCK-1',
        'issue_date' => '2026-06-20',
        'due_date' => '2026-06-27',
        'customer_name' => 'Tenant',
        'status' => 'draft',
        'is_posted' => false,
        'subtotal' => 100,
        'gst_amount' => 0,
        'total_amount' => 100,
        'gst_basis' => 'none',
    ]);

    expect(fn () => app(InvoicePostingService::class)->post($invoice->load('lines')))
        ->toThrow(LedgerLockedException::class);
});

it('blocks a manual journal on the lock date', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $entity = lockEntity();
    $entity->update(['ledger_lock_date' => '2026-06-30']);
    $bank = ChartOfAccount::query()->where('account_code', '1100')->firstOrFail();
    $equity = ChartOfAccount::query()->where('account_code', '3190')->firstOrFail();

    expect(fn () => app(ManualJournalEntryService::class)->post(
        $entity,
        '2026-06-30',
        'Locked journal',
        [
            ['chart_of_account_id' => $bank->id, 'debit' => 10, 'credit' => 0],
            ['chart_of_account_id' => $equity->id, 'debit' => 0, 'credit' => 10],
        ]
    ))->toThrow(LedgerLockedException::class);
});

it('lets staff set a lock and only the administrator lift it', function () {
    $entity = lockEntity();
    $staff = User::factory()->staff()->create();
    $admin = User::factory()->create(['email' => 'primary-admin@example.test']);

    $this->actingAs($staff)
        ->post(route('business-entities.ledger-lock.update', $entity), [
            'ledger_lock_date' => '2026-06-30',
            'reason' => 'BAS lodged',
        ])
        ->assertRedirect();

    expect($entity->fresh()->ledger_lock_date?->toDateString())->toBe('2026-06-30');

    $this->actingAs($staff)
        ->from(route('business-entities.show', $entity))
        ->post(route('business-entities.ledger-lock.update', $entity), [
            'ledger_lock_date' => '2026-03-31',
        ])
        ->assertSessionHasErrors('ledger_lock_date');

    $this->actingAs($admin)
        ->post(route('business-entities.ledger-lock.update', $entity), [
            'ledger_lock_date' => null,
            'reason' => 'Correction',
        ])
        ->assertRedirect();

    expect($entity->fresh()->ledger_lock_date)->toBeNull();
});

it('checks both entities on a cross-entity payment', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $booker = lockEntity();
    $payer = BusinessEntity::create([
        'legal_name' => 'Payer Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '2 Test Street',
        'registered_email' => 'payer@example.test',
        'phone_number' => '0400000001',
    ]);
    $payerBank = lockBank($payer);
    $payer->update(['ledger_lock_date' => '2026-06-30']);

    expect(fn () => Transaction::create([
        'business_entity_id' => $booker->id,
        'bank_account_id' => $payerBank->id,
        'date' => '2026-06-10',
        'paid_at' => '2026-06-10',
        'amount' => 25,
        'description' => 'Paid by other entity',
        'transaction_type' => 'other_expenses',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'paid_by' => 'be:'.$payer->id,
    ]))->toThrow(LedgerLockedException::class);
});
