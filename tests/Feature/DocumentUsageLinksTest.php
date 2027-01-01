<?php

use App\Models\BankAccount;
use App\Models\BankStatementEntry;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Document;
use App\Models\DocumentCategory;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Models\User;
use App\Services\DocumentUploadService;
use App\Services\ManualJournalEntryService;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function usageEntity(User $user): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => 'Usage Links Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'usage-links@example.test',
        'phone_number' => '0400000003',
        'user_id' => $user->id,
    ]);
}

function usageDocument(BusinessEntity $entity, string $label, string $fileName): Document
{
    $category = DocumentCategory::query()->firstOrCreate(
        [
            'business_entity_id' => $entity->id,
            'asset_id' => null,
            'title' => 'Transaction Receipts',
        ],
        ['sort_order' => 1]
    );

    return Document::create([
        'business_entity_id' => $entity->id,
        'document_category_id' => $category->id,
        'checklist_label' => $label,
        'file_name' => $fileName,
        'path' => 'documents/'.$fileName,
        'type' => 'financial',
    ]);
}

it('lists used-on links for invoices transactions journals and unmatched bank lines', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = usageEntity($user);

    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-USED-1',
        'issue_date' => '2026-08-01',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'approved',
        'gst_basis' => 'none',
        'subtotal' => 100,
        'gst_amount' => 0,
        'total_amount' => 100,
    ]);
    $invoiceDocument = usageDocument($entity, 'Invoice file', 'invoice.pdf');
    app(DocumentUploadService::class)->linkDocumentToInvoice($invoice, $invoiceDocument);

    $transaction = Transaction::create([
        'business_entity_id' => $entity->id,
        'date' => '2026-08-02',
        'amount' => 55,
        'description' => 'Water bill',
        'transaction_type' => 'utilities',
        'payment_status' => 'paid',
        'paid_at' => '2026-08-02',
    ]);
    $transactionDocument = usageDocument($entity, 'Receipt file', 'receipt.pdf');
    app(DocumentUploadService::class)->linkDocumentToTransaction($transaction, $transactionDocument, 'receipt');

    $journal = app(ManualJournalEntryService::class)->post(
        $entity,
        '2026-08-03',
        'Usage journal',
        [
            ['chart_of_account_id' => ChartOfAccount::query()->where('account_code', '1100')->value('id'), 'debit' => 10.0, 'credit' => 0.0],
            ['chart_of_account_id' => ChartOfAccount::query()->where('account_code', '3190')->value('id'), 'debit' => 0.0, 'credit' => 10.0],
        ],
        'MAN-USED001'
    );
    $journalDocument = usageDocument($entity, 'Journal file', 'journal.pdf');
    app(DocumentUploadService::class)->linkDocumentToJournal($journal, $journalDocument);

    $account = BankAccount::create([
        'business_entity_id' => $entity->id,
        'user_id' => $user->id,
        'bank_name' => 'Westpac',
        'bsb' => '033002',
        'account_number' => '55550099',
        'account_name' => 'Usage operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
        'holder_type' => BankAccount::HOLDER_ENTITY,
        'holder_entity_id' => $entity->id,
    ]);
    $entry = BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-04',
        'amount' => -20,
        'description' => 'Unmatched fee',
        'transaction_type' => 'debit',
    ]);
    $statementDocument = usageDocument($entity, 'Statement file', 'statement.pdf');
    app(DocumentUploadService::class)->linkDocumentToStatementEntry($entry, $statementDocument);

    $this->actingAs($user)
        ->get(route('business-entities.show', $entity))
        ->assertOk()
        ->assertSee('Used on')
        ->assertSee('Invoice INV-USED-1')
        ->assertSee('Transaction · Water bill')
        ->assertSee('Journal MAN-USED001')
        ->assertSee('Unmatched bank line');

    expect($invoiceDocument->fresh()->usageLinks($entity)[0]['url'])
        ->toBe(route('business-entities.invoices.show', [$entity, $invoice]))
        ->and($transactionDocument->fresh()->usageLinks($entity)[0]['url'])
        ->toBe(route('business-entities.transactions.edit', [$entity, $transaction]))
        ->and($journalDocument->fresh()->usageLinks($entity)[0]['url'])
        ->toBe(route('business-entities.financial-reports.journal-entries.show', [$entity, $journal]))
        ->and($statementDocument->fresh()->usageLinks($entity)[0]['label'])
        ->toBe('Unmatched bank line');
});

it('hides unmatched bank line used-on links after the line is accepted', function () {
    $user = User::factory()->create();
    $entity = usageEntity($user);
    $account = BankAccount::create([
        'business_entity_id' => $entity->id,
        'user_id' => $user->id,
        'bank_name' => 'Westpac',
        'bsb' => '033002',
        'account_number' => '55550098',
        'account_name' => 'Usage operating 2',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
        'holder_type' => BankAccount::HOLDER_ENTITY,
        'holder_entity_id' => $entity->id,
    ]);
    $transaction = Transaction::create([
        'business_entity_id' => $entity->id,
        'date' => '2026-08-05',
        'amount' => 20,
        'description' => 'Accepted fee',
        'transaction_type' => 'bank_fees',
        'payment_status' => 'paid',
        'paid_at' => '2026-08-05',
        'bank_account_id' => $account->id,
    ]);
    $entry = BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-05',
        'amount' => -20,
        'description' => 'Accepted fee',
        'transaction_type' => 'debit',
        'transaction_id' => $transaction->id,
    ]);
    $document = usageDocument($entity, 'Accepted statement file', 'accepted.pdf');
    app(DocumentUploadService::class)->linkDocumentToStatementEntry($entry, $document);

    expect($document->fresh()->usageLinks($entity))->toBe([]);
});
