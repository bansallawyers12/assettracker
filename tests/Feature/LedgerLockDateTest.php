<?php

use App\Exceptions\LedgerLockedException;
use App\Models\Asset;
use App\Models\BankAccount;
use App\Models\BankStatementEntry;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Lease;
use App\Models\RentInvoiceWorkflow;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\User;
use App\Services\InvoicePostingService;
use App\Services\ManualJournalEntryService;
use App\Services\RentInvoiceWorkflowRunner;
use Carbon\Carbon;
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

it('shows the lock message when a dashboard paid transaction falls in the lock period', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->staff()->create();
    $entity = lockEntity();
    $bank = lockBank($entity);
    $account = ChartOfAccount::query()->where('account_code', '5900')->firstOrFail();
    $entity->update(['ledger_lock_date' => '2026-06-30']);

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('business-entities.transactions.store', $entity), [
            'date' => '2026-06-15',
            'payment_status' => 'paid',
            'paid_at' => '2026-06-15',
            'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
            'bank_account_id' => $bank->id,
            'paid_by_select' => 'be:'.$entity->id,
            'lines' => [[
                'direction' => 'expense',
                'chart_of_account_id' => $account->id,
                'amount' => '40.00',
                'description' => 'Locked dashboard expense',
                'gst_basis' => 'none',
            ]],
        ])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('error', fn (string $message) => str_contains($message, 'locked up to and including'));

    expect(Transaction::query()->where('business_entity_id', $entity->id)->exists())->toBeFalse();
});

it('shows the lock message on the transaction edit page', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->staff()->create();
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
        'paid_by' => 'be:'.$entity->id,
        'gst_status' => 'gst_free',
    ]);

    $entity->update(['ledger_lock_date' => '2026-06-30']);

    $this->actingAs($user)
        ->from(route('business-entities.transactions.edit', [$entity, $transaction]))
        ->put(route('business-entities.transactions.update', [$entity, $transaction]), [
            'date' => '2026-06-10',
            'amount' => '30.00',
            'description' => 'Paid expense',
            'transaction_type' => 'other_expenses',
            'payment_status' => 'paid',
            'paid_at' => '2026-06-10',
            'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
            'bank_account_id' => $bank->id,
            'paid_by_select' => 'be:'.$entity->id,
        ])
        ->assertRedirect()
        ->assertSessionHas('error', fn (string $message) => str_contains($message, 'locked up to and including'));

    $this->actingAs($user)
        ->from(route('business-entities.transactions.edit', [$entity, $transaction]))
        ->followingRedirects()
        ->put(route('business-entities.transactions.update', [$entity, $transaction]), [
            'date' => '2026-06-10',
            'amount' => '30.00',
            'description' => 'Paid expense',
            'transaction_type' => 'other_expenses',
            'payment_status' => 'paid',
            'paid_at' => '2026-06-10',
            'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
            'bank_account_id' => $bank->id,
            'paid_by_select' => 'be:'.$entity->id,
        ])
        ->assertSuccessful()
        ->assertSee('locked up to and including');

    expect((float) $transaction->fresh()->amount)->toBe(25.0);
});

it('lets a locked split keep comments and blocks a split recode', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->staff()->create();
    $entity = lockEntity();
    $bank = lockBank($entity);
    $water = ChartOfAccount::query()->where('account_code', '5100')->firstOrFail();
    $other = ChartOfAccount::query()->where('account_code', '5900')->firstOrFail();

    $this->actingAs($user)
        ->post(route('business-entities.transactions.store', $entity), [
            'date' => '2026-06-12',
            'payment_status' => 'paid',
            'paid_at' => '2026-06-12',
            'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
            'bank_account_id' => $bank->id,
            'paid_by_select' => 'be:'.$entity->id,
            'lines' => [
                [
                    'direction' => 'expense',
                    'chart_of_account_id' => $water->id,
                    'amount' => '20.00',
                    'description' => 'Water',
                    'gst_basis' => 'none',
                ],
                [
                    'direction' => 'expense',
                    'chart_of_account_id' => $other->id,
                    'amount' => '15.00',
                    'description' => 'Sundry',
                    'gst_basis' => 'none',
                ],
            ],
        ])
        ->assertSessionHasNoErrors();

    $transaction = Transaction::query()->where('business_entity_id', $entity->id)->sole();
    $entity->update(['ledger_lock_date' => '2026-06-30']);

    $transaction->update(['comments' => 'Discuss with accountant']);
    expect($transaction->fresh()->comments)->toBe('Discuss with accountant');

    $this->actingAs($user)
        ->from(route('business-entities.transactions.edit', [$entity, $transaction]))
        ->put(route('business-entities.transactions.update', [$entity, $transaction]), [
            'date' => '2026-06-12',
            'amount' => '35.00',
            'description' => $transaction->description,
            'transaction_type' => Transaction::TYPE_SPLIT,
            'payment_status' => 'paid',
            'paid_at' => '2026-06-12',
            'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
            'bank_account_id' => $bank->id,
            'paid_by_select' => 'be:'.$entity->id,
            'comments' => 'Keep this note',
            'lines' => [
                [
                    'direction' => 'expense',
                    'chart_of_account_id' => $water->id,
                    'amount' => '20.00',
                    'description' => 'Water',
                    'gst_basis' => 'none',
                ],
                [
                    'direction' => 'expense',
                    'chart_of_account_id' => $other->id,
                    'amount' => '15.00',
                    'description' => 'Sundry',
                    'gst_basis' => 'none',
                ],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($transaction->fresh()->comments)->toBe('Keep this note')
        ->and((int) $transaction->fresh()->lines()->orderBy('sort_order')->first()->chart_of_account_id)->toBe($water->id);

    $this->actingAs($user)
        ->from(route('business-entities.transactions.edit', [$entity, $transaction]))
        ->put(route('business-entities.transactions.update', [$entity, $transaction]), [
            'date' => '2026-06-12',
            'amount' => '35.00',
            'description' => $transaction->description,
            'transaction_type' => Transaction::TYPE_SPLIT,
            'payment_status' => 'paid',
            'paid_at' => '2026-06-12',
            'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
            'bank_account_id' => $bank->id,
            'paid_by_select' => 'be:'.$entity->id,
            'lines' => [
                [
                    'direction' => 'expense',
                    'chart_of_account_id' => $other->id,
                    'amount' => '20.00',
                    'description' => 'Water',
                    'gst_basis' => 'none',
                ],
                [
                    'direction' => 'expense',
                    'chart_of_account_id' => $other->id,
                    'amount' => '15.00',
                    'description' => 'Sundry',
                    'gst_basis' => 'none',
                ],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHas('error', fn (string $message) => str_contains($message, 'locked up to and including'));

    expect((int) $transaction->fresh()->lines()->orderBy('sort_order')->first()->chart_of_account_id)->toBe($water->id);
});

it('returns the lock message when recoding a reconciled line in a locked period', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->staff()->create();
    $entity = lockEntity();
    $bank = lockBank($entity);
    $water = ChartOfAccount::query()->where('account_code', '5100')->firstOrFail();
    $rates = ChartOfAccount::query()->where('account_code', '5140')->firstOrFail();

    $entry = BankStatementEntry::create([
        'bank_account_id' => $bank->id,
        'date' => '2026-06-10',
        'amount' => -55.00,
        'description' => 'Office supplies',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.apply', $bank), [
            'business_entity_id' => $entity->id,
            'matches' => [[
                'bank_entry_id' => $entry->id,
                'action' => 'create_transaction',
                'chart_account_id' => $water->id,
            ]],
        ])
        ->assertOk();

    $transaction = Transaction::query()->findOrFail($entry->fresh()->transaction_id);
    $entity->update(['ledger_lock_date' => '2026-06-30']);

    $recode = $this->actingAs($user)
        ->postJson(route('bank-accounts.import.recode', $bank), [
            'business_entity_id' => $entity->id,
            'transaction_id' => $transaction->id,
            'chart_of_account_id' => $rates->id,
            'gst_basis' => 'inclusive',
            'gst_amount' => 5,
        ]);

    $recode->assertStatus(422)
        ->assertJsonPath('success', false);
    expect((string) $recode->json('message'))->toContain('locked up to and including');

    expect((int) $transaction->fresh()->chart_of_account_id)->toBe($water->id);
});

it('leaves a rent invoice as a draft when auto-post hits a lock date', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $entity = lockEntity();
    $asset = Asset::create([
        'business_entity_id' => $entity->id,
        'asset_type' => 'House Rented',
        'name' => '12 Lock Street',
        'acquisition_date' => '2025-01-01',
        'acquisition_cost' => 400000,
        'current_value' => 420000,
        'status' => 'Active',
    ]);
    $tenant = Tenant::create([
        'asset_id' => $asset->id,
        'name' => 'Locked Tenant',
        'email' => 'locked-tenant@example.test',
    ]);
    $lease = Lease::create([
        'asset_id' => $asset->id,
        'tenant_id' => $tenant->id,
        'rental_amount' => 1100,
        'payment_frequency' => 'Monthly',
        'start_date' => '2026-01-01',
        'end_date' => null,
    ]);
    RentInvoiceWorkflow::query()->updateOrCreate(
        ['lease_id' => $lease->id],
        array_merge(RentInvoiceWorkflow::defaults(), [
            'is_active' => true,
            'auto_post' => true,
            'issue_day' => 1,
            'due_day' => 15,
            'send_day' => 13,
        ]),
    );
    $entity->update(['ledger_lock_date' => '2026-01-31']);

    $this->travelTo(Carbon::parse('2026-01-01 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    $invoice = Invoice::query()->where('lease_id', $lease->id)->first();
    $workflow = RentInvoiceWorkflow::query()->where('lease_id', $lease->id)->first();

    expect($invoice)->not->toBeNull()
        ->and($invoice->status)->toBe('draft')
        ->and($invoice->is_posted)->toBeFalse()
        ->and($workflow?->last_error)->toContain('locked up to and including');
});
