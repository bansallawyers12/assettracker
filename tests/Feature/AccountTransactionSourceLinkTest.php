<?php

use App\Models\Asset;
use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Transaction;
use App\Models\User;
use App\Services\FinancialReportService;
use App\Services\InvoicePostingService;
use App\Services\ManualJournalEntryService;
use App\Support\AccountTransactionSourceUrl;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function sourceLinkUser(): User
{
    return User::factory()->create();
}

function sourceLinkEntity(User $user, string $legalName = 'Source Link Pty Ltd'): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => $legalName,
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'source-link@example.test',
        'phone_number' => '0400000000',
        'user_id' => $user->id,
    ]);
}

function sourceLinkAccountTransactionsUrl(BusinessEntity $entity, string $start, string $end, ?int $accountId = null): string
{
    $query = [
        'scope' => 'selected',
        'entity_ids' => [$entity->id],
        'start_date' => $start,
        'end_date' => $end,
    ];

    if ($accountId !== null) {
        $query['account_ids'] = [$accountId];
    }

    return route('financial-reports.account-transactions', $query);
}

it('links an invoice line on account transactions to the invoice page', function () {
    config(['security.headers.force_https' => false]);
    $this->seed(ChartOfAccountSeeder::class);
    $user = sourceLinkUser();
    $entity = sourceLinkEntity($user, 'Invoice Source Trust');

    $this->actingAs($user)->post(route('business-entities.invoices.store', $entity), [
        'invoice_number' => 'INV'.$entity->id.'-202609101',
        'issue_date' => '2026-09-03',
        'due_date' => '2026-09-10',
        'customer_name' => 'Alex Tenant',
        'currency' => 'AUD',
        'gst_basis' => 'inclusive',
        'gst_percent' => 10,
        'save_and_post' => 1,
        'lines' => [
            [
                'description' => 'September rent',
                'quantity' => 1,
                'unit_price' => 1100,
                'account_code' => '4100',
            ],
        ],
    ])->assertRedirect();

    $invoice = Invoice::query()->where('business_entity_id', $entity->id)->firstOrFail();
    $rentAccount = ChartOfAccount::query()->where('account_code', '4100')->firstOrFail();
    $invoiceUrl = route('business-entities.invoices.show', [$entity, $invoice]);

    $this->actingAs($user)
        ->get(sourceLinkAccountTransactionsUrl($entity, '2026-09-01', '2026-09-30', $rentAccount->id))
        ->assertOk()
        ->assertSee('data-account-transaction-source-link', false)
        ->assertSee($invoiceUrl, false);
});

it('links a paid expense line on account transactions to the transaction page', function () {
    config(['security.headers.force_https' => false]);
    $this->seed(ChartOfAccountSeeder::class);
    $user = sourceLinkUser();
    $entity = sourceLinkEntity($user, 'Expense Source Pty Ltd');
    $bank = BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '11112222',
        'account_name' => 'Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ]);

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

    $expenseAccount = ChartOfAccount::query()->where('account_code', '5100')->firstOrFail();
    $transactionUrl = route('transactions.show', $transaction);

    $this->actingAs($user)
        ->get(sourceLinkAccountTransactionsUrl($entity, '2026-12-01', '2026-12-31', $expenseAccount->id))
        ->assertOk()
        ->assertSee('Water rates', false)
        ->assertSee('data-account-transaction-source-link', false)
        ->assertSee($transactionUrl, false);
});

it('links a manual journal line on account transactions to the journal page', function () {
    config(['security.headers.force_https' => false]);
    $this->seed(ChartOfAccountSeeder::class);
    $user = sourceLinkUser();
    $entity = sourceLinkEntity($user, 'Journal Source Pty Ltd');
    $bank = ChartOfAccount::query()->where('account_code', '1100')->firstOrFail();
    $equity = ChartOfAccount::query()->where('account_code', '3190')->firstOrFail();

    $entry = app(ManualJournalEntryService::class)->post(
        $entity,
        '2026-08-15',
        'Test manual journal',
        [
            ['chart_of_account_id' => $bank->id, 'debit' => 100.0, 'credit' => 0.0],
            ['chart_of_account_id' => $equity->id, 'debit' => 0.0, 'credit' => 100.0],
        ],
        'MAN-SOURCE001'
    );

    $journalUrl = route('financial-reports.journal-entries.show', [
        'journalEntry' => $entry,
        'scope' => 'selected',
        'entity_ids' => [$entity->id],
    ]);

    $this->actingAs($user)
        ->get(sourceLinkAccountTransactionsUrl($entity, '2026-08-01', '2026-08-31', $bank->id))
        ->assertOk()
        ->assertSee('MAN-SOURCE001', false)
        ->assertSee('data-account-transaction-source-link', false)
        ->assertSee($journalUrl);
});

it('links a depreciation line to its asset and leaves a line with a deleted source unlinked', function () {
    config(['security.headers.force_https' => false]);
    $this->seed(ChartOfAccountSeeder::class);
    $user = sourceLinkUser();
    $entity = sourceLinkEntity($user, 'Depreciation Source Pty Ltd');
    $bank = ChartOfAccount::query()->where('account_code', '1100')->firstOrFail();
    $equity = ChartOfAccount::query()->where('account_code', '3190')->firstOrFail();
    $asset = Asset::create([
        'business_entity_id' => $entity->id,
        'asset_type' => 'House Owned',
        'name' => 'Depreciating property',
        'acquisition_date' => '2025-01-01',
        'acquisition_cost' => 500000,
        'current_value' => 500000,
        'status' => 'Active',
    ]);

    $postSystemJournal = function (string $reference, int $sourceId) use ($entity, $bank, $equity): void {
        $entry = app(ManualJournalEntryService::class)->post(
            $entity,
            '2026-08-20',
            'System journal '.$reference,
            [
                ['chart_of_account_id' => $bank->id, 'debit' => 40.0, 'credit' => 0.0],
                ['chart_of_account_id' => $equity->id, 'debit' => 0.0, 'credit' => 40.0],
            ],
            $reference
        );
        $entry->source_type = Asset::class;
        $entry->source_id = $sourceId;
        $entry->save();
    };

    $postSystemJournal('DEP-LINKED', (int) $asset->id);

    $this->actingAs($user)
        ->get(sourceLinkAccountTransactionsUrl($entity, '2026-08-01', '2026-08-31', $bank->id))
        ->assertOk()
        ->assertSee('DEP-LINKED', false)
        ->assertSee(route('business-entities.assets.show', [$entity, $asset]).'"', false);

    $postSystemJournal('DEP-ORPHAN', (int) $asset->id + 999);

    $report = app(FinancialReportService::class)->generateAccountTransactions(
        $entity->id,
        '2026-08-01',
        '2026-08-31',
        [$bank->id]
    );
    $orphan = collect($report['accounts'][0]['lines'])->firstWhere('reference', 'DEP-ORPHAN');

    expect($orphan['source_type'])->toBeNull()
        ->and(AccountTransactionSourceUrl::forLine($orphan, $report))->toBeNull();
});

it('keeps account transactions csv free of source urls', function () {
    config(['security.headers.force_https' => false]);
    $this->seed(ChartOfAccountSeeder::class);
    $user = sourceLinkUser();
    $entity = sourceLinkEntity($user, 'CSV Source Pty Ltd');
    $bankAccount = BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '33334444',
        'account_name' => 'Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ]);

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bankAccount->id,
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

    $csv = $this->actingAs($user)
        ->get(route('financial-reports.account-transactions', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'format' => 'csv',
        ]));

    $csv->assertOk();
    $body = $csv->streamedContent();

    expect($body)->toContain('Water rates')
        ->and($body)->not->toContain('http://')
        ->and($body)->not->toContain('https://')
        ->and($body)->not->toContain('/transactions/')
        ->and($body)->not->toContain('/invoices/')
        ->and($body)->not->toContain('/journal-entries/');
});

it('keeps the report entity scope on a consolidated journal link', function () {
    config(['security.headers.force_https' => false]);
    $this->seed(ChartOfAccountSeeder::class);
    $user = sourceLinkUser();
    $entity = sourceLinkEntity($user, 'Consolidated Journal A Pty Ltd');
    $other = sourceLinkEntity($user, 'Consolidated Journal B Pty Ltd');
    $bank = ChartOfAccount::query()->where('account_code', '1100')->firstOrFail();
    $equity = ChartOfAccount::query()->where('account_code', '3190')->firstOrFail();

    $entry = app(ManualJournalEntryService::class)->post(
        $entity,
        '2026-08-15',
        'Consolidated manual journal',
        [
            ['chart_of_account_id' => $bank->id, 'debit' => 75.0, 'credit' => 0.0],
            ['chart_of_account_id' => $equity->id, 'debit' => 0.0, 'credit' => 75.0],
        ],
        'MAN-SCOPE001'
    );

    $journalUrl = route('financial-reports.journal-entries.show', [
        'journalEntry' => $entry,
        'scope' => 'selected',
        'entity_ids' => [$entity->id, $other->id],
    ]);

    $this->actingAs($user)
        ->get(route('financial-reports.account-transactions', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id, $other->id],
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
            'account_ids' => [$bank->id],
        ]))
        ->assertOk()
        ->assertSee('MAN-SCOPE001', false)
        ->assertSee($journalUrl);
});

it('shows the invoice link on a receipt transaction page', function () {
    config(['security.headers.force_https' => false]);
    $this->seed(ChartOfAccountSeeder::class);
    $user = sourceLinkUser();
    $entity = sourceLinkEntity($user, 'Receipt Source Pty Ltd');
    $bank = BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '99887766',
        'account_name' => 'Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ]);

    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV'.$entity->id.'-202604201',
        'issue_date' => '2026-04-01',
        'due_date' => '2026-05-01',
        'customer_name' => 'Ranjeet Singh',
        'currency' => 'AUD',
        'status' => 'draft',
        'is_posted' => false,
        'gst_basis' => 'inclusive',
        'subtotal' => 1000,
        'gst_amount' => 100,
        'total_amount' => 1100,
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0.10,
        'account_code' => '4100',
    ]);
    app(InvoicePostingService::class)->post($invoice->fresh(['lines']));

    $this->actingAs($user)
        ->post(route('business-entities.invoices.record-payment', [$entity, $invoice]), [
            'paid_at' => '2026-08-10',
            'amount' => 1100,
            'bank_account_id' => $bank->id,
        ])
        ->assertRedirect();

    $invoice->refresh();
    $transaction = Transaction::query()->findOrFail($invoice->payment_transaction_id);
    $invoiceUrl = route('business-entities.invoices.show', [$entity, $invoice]);

    $this->actingAs($user)
        ->get(route('transactions.show', $transaction))
        ->assertOk()
        ->assertSee('Applied to invoice', false)
        ->assertSee('data-applied-to-invoice', false)
        ->assertSee('data-transaction-invoice-link', false)
        ->assertSee($invoice->invoice_number, false)
        ->assertSee($invoiceUrl, false);
});
