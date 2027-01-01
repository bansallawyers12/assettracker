<?php

use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Document;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\DocumentUploadService;
use App\Services\ManualJournalEntryService;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function journalAttachmentEntity(User $user): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => 'Journal Files Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'journal-files@example.test',
        'phone_number' => '0400000004',
        'user_id' => $user->id,
    ]);
}

function journalAttachmentAccounts(): array
{
    return [
        'bank' => ChartOfAccount::query()->where('account_code', '1100')->firstOrFail(),
        'equity' => ChartOfAccount::query()->where('account_code', '3190')->firstOrFail(),
    ];
}

beforeEach(function () {
    Storage::fake('s3');
    $this->seed(ChartOfAccountSeeder::class);
});

it('stores files when a manual journal is posted and shows them on the journal', function () {
    $user = User::factory()->create();
    $entity = journalAttachmentEntity($user);
    ['bank' => $bank, 'equity' => $equity] = journalAttachmentAccounts();

    $this->actingAs($user)
        ->post(route('business-entities.financial-reports.journal-entries.store', $entity), [
            'business_entity_id' => $entity->id,
            'entry_date' => '2026-08-20',
            'description' => 'Journal with files',
            'reference_number' => 'MAN-FILE001',
            'lines' => [
                ['chart_of_account_id' => $bank->id, 'debit' => 80, 'credit' => 0],
                ['chart_of_account_id' => $equity->id, 'debit' => 0, 'credit' => 80],
            ],
            'attachments' => [
                UploadedFile::fake()->create('board-minutes.pdf', 20, 'application/pdf'),
            ],
        ])
        ->assertRedirect();

    $entry = JournalEntry::query()->where('reference_number', 'MAN-FILE001')->sole();
    $document = $entry->attachmentDocuments()->first();

    expect($document)->not->toBeNull()
        ->and($document->file_name)->toBe('board_minutes.pdf')
        ->and($document->documentCategory?->title)->toBe(DocumentUploadService::JOURNAL_ATTACHMENTS_CATEGORY_TITLE);

    $this->actingAs($user)
        ->get(route('business-entities.financial-reports.journal-entries.show', [$entity, $entry]))
        ->assertOk()
        ->assertSee('board_minutes.pdf')
        ->assertSee('Save files');

    $this->actingAs($user)
        ->get(route('business-entities.financial-reports.journal-entries.index', [
            'businessEntity' => $entity,
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
        ]))
        ->assertOk()
        ->assertSee('Files');
});

it('keeps the posted journal and shows an error when journal file storage fails', function () {
    $user = User::factory()->create();
    $entity = journalAttachmentEntity($user);
    ['bank' => $bank, 'equity' => $equity] = journalAttachmentAccounts();

    config(['documents.storage_disk' => 'local']);

    $this->actingAs($user)
        ->post(route('business-entities.financial-reports.journal-entries.store', $entity), [
            'business_entity_id' => $entity->id,
            'entry_date' => '2026-08-21',
            'description' => 'Journal with failed files',
            'reference_number' => 'MAN-FILEFAIL',
            'lines' => [
                ['chart_of_account_id' => $bank->id, 'debit' => 25, 'credit' => 0],
                ['chart_of_account_id' => $equity->id, 'debit' => 0, 'credit' => 25],
            ],
            'attachments' => [
                UploadedFile::fake()->create('failed-minutes.pdf', 20, 'application/pdf'),
            ],
        ])
        ->assertRedirect()
        ->assertSessionHas('error', 'Journal posted, but the files could not be attached.');

    $entry = JournalEntry::query()->where('reference_number', 'MAN-FILEFAIL')->sole();

    expect($entry->attachmentDocuments()->count())->toBe(0)
        ->and(Document::query()->where('checklist_label', 'like', 'Journal MAN-FILEFAIL%')->exists())->toBeFalse();
});

it('keeps files on the original journal after reverse and still allows attaching', function () {
    $user = User::factory()->create();
    $entity = journalAttachmentEntity($user);
    ['bank' => $bank, 'equity' => $equity] = journalAttachmentAccounts();

    $entry = app(ManualJournalEntryService::class)->post(
        $entity,
        '2026-08-15',
        'Journal to reverse',
        [
            ['chart_of_account_id' => $bank->id, 'debit' => 40.0, 'credit' => 0.0],
            ['chart_of_account_id' => $equity->id, 'debit' => 0.0, 'credit' => 40.0],
        ],
        'MAN-FILE002'
    );

    $this->actingAs($user)
        ->post(route('business-entities.financial-reports.journal-entries.attachments', [$entity, $entry]), [
            'attachments' => [
                UploadedFile::fake()->create('support.pdf', 12, 'application/pdf'),
            ],
        ])
        ->assertRedirect();

    $this->actingAs($user)
        ->post(route('business-entities.financial-reports.journal-entries.reverse', [$entity, $entry]), [
            'entry_date' => '2026-08-22',
        ])
        ->assertRedirect();

    $entry->refresh();
    expect($entry->attachmentDocuments()->count())->toBe(1)
        ->and($entry->canEdit())->toBeFalse();

    $this->actingAs($user)
        ->post(route('business-entities.financial-reports.journal-entries.attachments', [$entity, $entry]), [
            'attachments' => [
                UploadedFile::fake()->create('after-reverse.pdf', 12, 'application/pdf'),
            ],
        ])
        ->assertRedirect();

    expect($entry->fresh()->attachmentDocuments()->count())->toBe(2);
});

it('allows attaching files when the ledger is locked and blocks a closed entity', function () {
    $user = User::factory()->create();
    $entity = journalAttachmentEntity($user);
    ['bank' => $bank, 'equity' => $equity] = journalAttachmentAccounts();

    $entry = app(ManualJournalEntryService::class)->post(
        $entity,
        '2026-06-15',
        'Locked journal',
        [
            ['chart_of_account_id' => $bank->id, 'debit' => 25.0, 'credit' => 0.0],
            ['chart_of_account_id' => $equity->id, 'debit' => 0.0, 'credit' => 25.0],
        ],
        'MAN-FILE003'
    );

    $entity->update(['ledger_lock_date' => '2026-06-30']);

    $this->actingAs($user)
        ->post(route('business-entities.financial-reports.journal-entries.attachments', [$entity, $entry]), [
            'attachments' => [
                UploadedFile::fake()->create('locked.pdf', 10, 'application/pdf'),
            ],
        ])
        ->assertRedirect();

    expect($entry->fresh()->attachmentDocuments()->count())->toBe(1);

    $entity->update(['closed_date' => '2026-07-01', 'status' => 'Closed', 'ledger_lock_date' => null]);

    $this->actingAs($user)
        ->post(route('business-entities.financial-reports.journal-entries.attachments', [$entity, $entry]), [
            'attachments' => [
                UploadedFile::fake()->create('closed.pdf', 10, 'application/pdf'),
            ],
        ])
        ->assertForbidden();

    expect($entry->fresh()->attachmentDocuments()->count())->toBe(1)
        ->and(Document::query()->where('file_name', 'closed.pdf')->exists())->toBeFalse();
});

it('rejects more than 10 files on a manual journal', function () {
    $user = User::factory()->create();
    $entity = journalAttachmentEntity($user);
    ['bank' => $bank, 'equity' => $equity] = journalAttachmentAccounts();

    $entry = app(ManualJournalEntryService::class)->post(
        $entity,
        '2026-08-18',
        'Too many files',
        [
            ['chart_of_account_id' => $bank->id, 'debit' => 15.0, 'credit' => 0.0],
            ['chart_of_account_id' => $equity->id, 'debit' => 0.0, 'credit' => 15.0],
        ],
        'MAN-FILE004'
    );

    $files = [];
    for ($i = 1; $i <= 11; $i++) {
        $files[] = UploadedFile::fake()->create("file-{$i}.pdf", 8, 'application/pdf');
    }

    $this->actingAs($user)
        ->from(route('business-entities.financial-reports.journal-entries.show', [$entity, $entry]))
        ->post(route('business-entities.financial-reports.journal-entries.attachments', [$entity, $entry]), [
            'attachments' => $files,
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('attachments');

    expect($entry->fresh()->attachmentDocuments()->count())->toBe(0);
});
