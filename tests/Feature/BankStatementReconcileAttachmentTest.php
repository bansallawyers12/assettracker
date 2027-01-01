<?php

use App\Models\BankAccount;
use App\Models\BankStatementEntry;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Document;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function reconcileAttachmentEntity(User $user): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => 'Reconcile Files Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'reconcile-files@example.test',
        'phone_number' => '0400000005',
        'user_id' => $user->id,
    ]);
}

function reconcileAttachmentAccount(BusinessEntity $entity, User $user): BankAccount
{
    return BankAccount::create([
        'business_entity_id' => $entity->id,
        'user_id' => $user->id,
        'bank_name' => 'Westpac',
        'bsb' => '033002',
        'account_number' => '55550077',
        'account_name' => 'Reconcile operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
        'holder_type' => BankAccount::HOLDER_ENTITY,
        'holder_entity_id' => $entity->id,
    ]);
}

beforeEach(function () {
    Storage::fake('s3');
    $this->seed(ChartOfAccountSeeder::class);
});

it('shows a paperclip on unmatched and cash coding lines', function () {
    $user = User::factory()->create();
    $entity = reconcileAttachmentEntity($user);
    $account = reconcileAttachmentAccount($entity, $user);

    BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-09',
        'amount' => -84.20,
        'description' => 'SOUTH EAST WATER',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->get(route('bank-accounts.unmatched-lines.page', [
            'bankAccount' => $account,
            'business_entity_id' => $entity->id,
        ]))
        ->assertOk()
        ->assertSee('data-bank-import-attach-input', false)
        ->assertSee('data-bank-import-attach-url-template', false);
});

it('attaches a file to an unmatched line and moves it onto the transaction when accepted', function () {
    $user = User::factory()->create();
    $entity = reconcileAttachmentEntity($user);
    $account = reconcileAttachmentAccount($entity, $user);
    $water = ChartOfAccount::query()->where('account_code', '5100')->firstOrFail();

    $entry = BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-09',
        'amount' => -84.20,
        'description' => 'SOUTH EAST WATER',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->post(route('bank-accounts.import.entry-attachments.store', [$account, $entry]), [
            'business_entity_id' => $entity->id,
            'attachments' => [
                UploadedFile::fake()->create('water-bill.pdf', 16, 'application/pdf'),
            ],
        ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('attachments.0.name', 'water_bill.pdf');

    $document = $entry->fresh()->documents()->first();
    expect($document)->not->toBeNull()
        ->and($document->hasFile())->toBeTrue();

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.apply', $account), [
            'business_entity_id' => $entity->id,
            'matches' => [[
                'bank_entry_id' => $entry->id,
                'action' => 'create_transaction',
                'chart_account_id' => $water->id,
            ]],
        ])
        ->assertOk();

    $entry->refresh();
    $transaction = Transaction::query()->findOrFail($entry->transaction_id);

    expect($entry->documents()->count())->toBe(0)
        ->and($transaction->receiptDocuments()->where('documents.id', $document->id)->exists())->toBeTrue()
        ->and($document->fresh()->usageLinks($entity)[0]['label'])->toBe('Transaction · SOUTH EAST WATER');

    $this->actingAs($user)
        ->post(route('bank-accounts.import.entry-attachments.store', [$account, $entry]), [
            'business_entity_id' => $entity->id,
            'attachments' => [
                UploadedFile::fake()->create('late.pdf', 8, 'application/pdf'),
            ],
        ])
        ->assertStatus(422);
});

it('removes a pending statement file and deletes unused files when unmatched lines are cleared', function () {
    $user = User::factory()->create();
    $entity = reconcileAttachmentEntity($user);
    $account = reconcileAttachmentAccount($entity, $user);

    $entry = BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-10',
        'amount' => -12.00,
        'description' => 'Bank fee',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->post(route('bank-accounts.import.entry-attachments.store', [$account, $entry]), [
            'business_entity_id' => $entity->id,
            'attachments' => [
                UploadedFile::fake()->create('fee.pdf', 10, 'application/pdf'),
            ],
        ])
        ->assertOk();

    $document = $entry->fresh()->documents()->firstOrFail();

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.entry-attachments.remove', [$account, $entry]), [
            'business_entity_id' => $entity->id,
            'document_id' => $document->id,
        ])
        ->assertOk()
        ->assertJsonPath('attachments', []);

    expect($document->fresh()->hasFile())->toBeFalse();

    $this->actingAs($user)
        ->post(route('bank-accounts.import.entry-attachments.store', [$account, $entry]), [
            'business_entity_id' => $entity->id,
            'attachments' => [
                UploadedFile::fake()->create('fee-again.pdf', 10, 'application/pdf'),
            ],
        ])
        ->assertOk();

    $pending = $entry->fresh()->documents()->firstOrFail();

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.clear-entries', $account), [
            'business_entity_id' => $entity->id,
            'match_status' => 'unmatched',
            'scope' => 'selected',
            'entry_ids' => [$entry->id],
        ])
        ->assertOk();

    expect(BankStatementEntry::query()->whereKey($entry->id)->exists())->toBeFalse()
        ->and(Document::query()->whereKey($pending->id)->whereNotNull('path')->exists())->toBeFalse();
});

it('returns json and leaves no empty checklist row when statement attach storage fails', function () {
    $user = User::factory()->create();
    $entity = reconcileAttachmentEntity($user);
    $account = reconcileAttachmentAccount($entity, $user);

    $entry = BankStatementEntry::create([
        'bank_account_id' => $account->id,
        'date' => '2026-08-11',
        'amount' => -84.20,
        'description' => 'REVIEW WATER',
        'transaction_type' => 'debit',
    ]);

    config(['documents.storage_disk' => 'local']);

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.entry-attachments.store', [$account, $entry]), [
            'business_entity_id' => $entity->id,
            'attachments' => [
                UploadedFile::fake()->create('review-water.pdf', 16, 'application/pdf'),
            ],
        ])
        ->assertStatus(500)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'Document storage must use S3. Set DOCUMENTS_STORAGE_DISK=s3 in .env and run php artisan config:clear.');

    expect($entry->fresh()->documents()->count())->toBe(0)
        ->and(Document::query()->where('checklist_label', 'review_water')->exists())->toBeFalse();
});
