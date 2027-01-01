<?php

namespace App\Http\Controllers;

use App\Exceptions\LedgerLockedException;
use App\Http\Controllers\Concerns\EnsuresOperationalBusinessEntity;
use App\Models\BankAccount;
use App\Models\BankStatementEntry;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Services\BankStatementApplyService;
use App\Services\BankStatementMatchCorrectionService;
use App\Services\BankStatementMatchSuggester;
use App\Services\BankStatementParseService;
use App\Services\BankStatementRecodeService;
use App\Services\DocumentUploadService;
use App\Support\DocumentUploadValidation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BankAccountImportController extends Controller
{
    use EnsuresOperationalBusinessEntity;

    public function __construct(
        private BankStatementParseService $parseService,
        private BankStatementApplyService $applyService,
        private BankStatementMatchCorrectionService $matchCorrectionService,
        private BankStatementMatchSuggester $suggester,
        private DocumentUploadService $documentUploadService,
        private BankStatementRecodeService $recodeService,
    ) {}

    public function preview(Request $request, BankAccount $bankAccount): JsonResponse
    {
        $this->ensureAccessible($bankAccount);

        $validated = $request->validate([
            'business_entity_id' => ['required', BusinessEntity::ruleExistsOperational()],
            'statement_file' => 'required|file|mimes:csv,txt,xlsx|max:10240',
        ]);

        $businessEntity = BusinessEntity::query()->findOrFail((int) $validated['business_entity_id']);
        $this->authorizeImportEntity($bankAccount, $businessEntity);

        try {
            $file = $request->file('statement_file');
            $displayOriginalName = $this->documentUploadService->sanitizeDisplayFileName($file->getClientOriginalName());
            $ext = strtolower($file->getClientOriginalExtension() ?: 'csv');
            $filename = 'bank_statement_preview_'.time().'_'.Str::random(16).'.'.$ext;
            $filePath = $file->storeAs('bank_statements', $filename, 'local');

            $inspect = $this->parseService->inspectStoredFile($filePath);
            if (! ($inspect['success'] ?? false)) {
                Storage::disk('local')->delete($filePath);

                return response()->json([
                    'success' => false,
                    'message' => $inspect['error'] ?? 'Could not read the statement file.',
                ], 400);
            }

            $token = (string) Str::uuid();
            Cache::put($this->previewCacheKey($token), [
                'path' => $filePath,
                'bank_account_id' => (int) $bankAccount->id,
                'business_entity_id' => (int) $businessEntity->id,
                'original_name' => $displayOriginalName,
            ], now()->addMinutes(30));

            return response()->json([
                'success' => true,
                'preview_token' => $token,
                'original_name' => $displayOriginalName,
                'headers' => $inspect['headers'] ?? [],
                'sample_rows' => $inspect['sample_rows'] ?? [],
                'suggested_mapping' => $inspect['suggested_mapping'] ?? [],
                'mapping_complete' => (bool) ($inspect['mapping_complete'] ?? false),
                'profile' => $inspect['profile'] ?? 'generic',
                'row_count' => $inspect['row_count'] ?? 0,
                'required_fields' => ['date', 'description', 'amount'],
                'message' => ($inspect['mapping_complete'] ?? false)
                    ? 'Columns were auto-matched. Confirm import, or adjust Date / Description / Amount below.'
                    : 'Review the column mapping, then confirm import. Date, Description, and Amount are required.',
            ]);
        } catch (\Throwable $e) {
            Log::error('Bank account import preview error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while reading the file.',
            ], 500);
        }
    }

    public function process(Request $request, BankAccount $bankAccount): JsonResponse
    {
        $this->ensureAccessible($bankAccount);

        $validated = $request->validate([
            'business_entity_id' => ['required', BusinessEntity::ruleExistsOperational()],
            'preview_token' => 'required|string|uuid',
            'column_mapping' => 'required|array',
            'column_mapping.date' => 'required|string|max:255',
            'column_mapping.description' => 'required|string|max:255',
            'column_mapping.amount' => 'nullable|string|max:255',
            'column_mapping.debit' => 'nullable|string|max:255',
            'column_mapping.credit' => 'nullable|string|max:255',
            'column_mapping.reference' => 'nullable|string|max:255',
            'column_mapping.payee' => 'nullable|string|max:255',
            'column_mapping.balance' => 'nullable|string|max:255',
        ]);

        $businessEntity = BusinessEntity::query()->findOrFail((int) $validated['business_entity_id']);
        $this->authorizeImportEntity($bankAccount, $businessEntity);

        $cacheKey = $this->previewCacheKey($validated['preview_token']);
        $preview = Cache::get($cacheKey);
        if (! is_array($preview) || empty($preview['path'])) {
            return response()->json([
                'success' => false,
                'message' => 'Preview expired. Upload the statement again.',
            ], 422);
        }

        if ((int) ($preview['bank_account_id'] ?? 0) !== (int) $bankAccount->id
            || (int) ($preview['business_entity_id'] ?? 0) !== (int) $businessEntity->id) {
            return response()->json([
                'success' => false,
                'message' => 'Preview does not match this bank account or entity.',
            ], 422);
        }

        $filePath = (string) $preview['path'];
        $mapping = [
            'date' => $validated['column_mapping']['date'],
            'description' => $validated['column_mapping']['description'],
            'amount' => $validated['column_mapping']['amount'] ?? null,
            'debit' => $validated['column_mapping']['debit'] ?? null,
            'credit' => $validated['column_mapping']['credit'] ?? null,
            'reference' => $validated['column_mapping']['reference'] ?? null,
            'payee' => $validated['column_mapping']['payee'] ?? null,
            'balance' => $validated['column_mapping']['balance'] ?? null,
        ];

        if (empty($mapping['amount']) && empty($mapping['debit']) && empty($mapping['credit'])) {
            return response()->json([
                'success' => false,
                'message' => 'Amount is required. Map Amount, or Debit and/or Credit.',
            ], 422);
        }

        try {
            $result = $this->parseService->parseStoredFile($filePath, (string) $bankAccount->bank_name, $mapping);

            if (! ($result['success'] ?? false)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to parse file: '.($result['error'] ?? 'Unknown error'),
                ], 400);
            }

            $storeResult = $this->parseService->storeEntries($result['entries'] ?? [], $bankAccount->id);
            Storage::disk('local')->delete($filePath);
            Cache::forget($cacheKey);

            $created = $storeResult['created'];
            $skipped = $storeResult['skippedDuplicates'];
            $message = $created === 0 && $skipped > 0
                ? "No new lines imported ({$skipped} duplicate".($skipped === 1 ? '' : 's').' skipped).'
                : 'File processed successfully'
                    .($skipped > 0 ? " ({$skipped} duplicate".($skipped === 1 ? '' : 's').' skipped)' : '');

            return response()->json([
                'success' => true,
                'message' => $message,
                'entriesCount' => $created,
                'skippedDuplicates' => $skipped,
                'bankAccountId' => $bankAccount->id,
                'profile' => $result['profile'] ?? null,
            ]);
        } catch (\Throwable $e) {
            Log::error('Bank account import error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while processing the file.',
            ], 500);
        }
    }

    private function previewCacheKey(string $token): string
    {
        return 'bank_import_preview:'.$token;
    }

    public function unmatched(Request $request, BankAccount $bankAccount): JsonResponse
    {
        $this->ensureAccessible($bankAccount);

        $businessEntityId = $request->integer('business_entity_id') ?: null;
        $matchedEntryCount = 0;
        if ($businessEntityId !== null) {
            $businessEntity = BusinessEntity::query()->find($businessEntityId);
            if ($businessEntity === null || ! auth()->user()?->can('view', $businessEntity)) {
                abort(403, 'Unauthorized action.');
            }

            $matchedEntryCount = BankStatementEntry::query()
                ->where('bank_account_id', $bankAccount->id)
                ->whereNotNull('transaction_id')
                ->whereIn(
                    'transaction_id',
                    Transaction::query()
                        ->select('id')
                        ->where('business_entity_id', $businessEntityId)
                        ->where('bank_account_id', $bankAccount->id)
                )
                ->count();
        }

        $entries = BankStatementEntry::query()
            ->where('bank_account_id', $bankAccount->id)
            ->whereNull('transaction_id')
            ->with(['documents' => fn ($q) => $q->whereNotNull('path')])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        $candidates = $this->matchCandidates($bankAccount, $businessEntityId);
        $invoiceCandidates = $this->invoiceCandidates($bankAccount, $businessEntityId);
        $defaultAssetId = $this->defaultLoanAssetId($bankAccount);
        $suggestions = $this->suggester->suggestMany(
            $entries,
            $bankAccount,
            $candidates,
            $defaultAssetId,
            $invoiceCandidates,
            $businessEntityId
        );

        $entryPayloads = $entries->map(function (BankStatementEntry $entry) use ($suggestions) {
            $payload = $this->entryPayload($entry);
            $payload['suggestion'] = $suggestions[(int) $entry->id] ?? [
                'action' => 'none',
                'confidence' => 'low',
                'reason' => null,
                'transaction_id' => null,
                'transaction_type' => null,
                'chart_account_id' => null,
                'asset_id' => null,
                'invoice_id' => null,
                'invoice_number' => null,
                'allocations' => [],
                'alternates' => [],
            ];

            return $payload;
        });

        return response()->json([
            'success' => true,
            'entries' => $entryPayloads,
            'candidates' => $candidates->map(fn (Transaction $transaction) => $this->candidatePayload($transaction)),
            'invoice_candidates' => $invoiceCandidates->map(fn (Invoice $invoice) => $this->invoicePayload($invoice)),
            'transaction_types' => Transaction::typeSelectGroupsForBankAccount($bankAccount),
            'chart_accounts' => ChartOfAccount::activeForStatementCreate(
                $bankAccount->isLoanLedgerAccount(),
                $bankAccount->business_entity_id !== null ? (int) $bankAccount->business_entity_id : null,
            )
                ->map(fn (ChartOfAccount $account) => [
                    'id' => $account->id,
                    'account_code' => $account->account_code,
                    'account_name' => $account->account_name,
                    'account_type' => $account->account_type,
                ])
                ->values()
                ->all(),
            'is_loan_activity' => $bankAccount->isLoanLedgerAccount(),
            'matched_count' => $matchedEntryCount,
        ]);
    }

    public function apply(Request $request, BankAccount $bankAccount): JsonResponse
    {
        $this->ensureAccessible($bankAccount);

        $validated = $request->validate([
            'business_entity_id' => ['required', BusinessEntity::ruleExistsOperational()],
            'matches' => 'required|array|min:1',
            'matches.*.bank_entry_id' => 'required|integer|exists:bank_statement_entries,id',
            'matches.*.action' => ['nullable', 'string', Rule::in(['match_transaction', 'match_invoice', 'create_transaction', 'none'])],
            'matches.*.transaction_id' => 'nullable|integer|exists:transactions,id',
            'matches.*.invoice_id' => 'nullable|integer|exists:invoices,id',
            'matches.*.allocations' => ['nullable', 'array', 'min:1'],
            'matches.*.allocations.*.invoice_id' => ['required', 'integer', 'exists:invoices,id'],
            'matches.*.allocations.*.amount' => ['required', 'numeric', 'min:0.01'],
            'matches.*.chart_account_id' => 'nullable|integer|exists:chart_of_accounts,id',
            'matches.*.transaction_type' => 'nullable|string|max:100',
            'matches.*.asset_id' => 'nullable|integer|exists:assets,id',
            'matches.*.subject_to_bas' => 'nullable|boolean',
            'matches.*.is_flagged' => 'nullable|boolean',
            'matches.*.comments' => 'nullable|string',
            'matches.*.save_as_rule' => 'nullable|boolean',
            'matches.*.counterpart_bank_account_id' => 'nullable|integer|exists:bank_accounts,id',
        ]);

        $businessEntity = BusinessEntity::query()->findOrFail((int) $validated['business_entity_id']);
        $this->authorizeImportEntity($bankAccount, $businessEntity);

        try {
            $result = $this->applyService->apply($bankAccount, $businessEntity, $validated['matches']);

            return response()->json([
                'success' => true,
                'message' => 'Matches applied successfully',
                'matchedExisting' => $result['matchedExisting'],
                'transactionsCreated' => $result['transactionsCreated'],
                'invoicesMatched' => $result['invoicesMatched'],
                'skipped' => $result['skipped'],
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (LedgerLockedException $e) {
            return $this->ledgerLockedJson($e);
        } catch (\Throwable $e) {
            Log::error('Bank account apply matches error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while applying matches.',
            ], 500);
        }
    }

    public function saveEntryNote(Request $request, BankAccount $bankAccount, BankStatementEntry $entry): JsonResponse
    {
        $this->ensureAccessible($bankAccount);

        if ((int) $entry->bank_account_id !== (int) $bankAccount->id) {
            abort(404);
        }

        $validated = $request->validate([
            'business_entity_id' => ['required', BusinessEntity::ruleExistsOperational()],
            'notes' => ['nullable', 'string', 'max:2000'],
            'discuss_with_accountant' => ['sometimes', 'boolean'],
        ]);

        $businessEntity = BusinessEntity::query()->findOrFail((int) $validated['business_entity_id']);
        $this->authorizeImportEntity($bankAccount, $businessEntity);

        $entry->notes = filled($validated['notes'] ?? null) ? (string) $validated['notes'] : null;
        $entry->discuss_with_accountant = (bool) ($validated['discuss_with_accountant'] ?? false);
        $entry->save();

        if ($entry->transaction_id) {
            $transaction = Transaction::query()->find($entry->transaction_id);
            if ($transaction && blank($transaction->comments) && filled($entry->notes)) {
                $transaction->comments = $entry->notes;
                $transaction->save();
            }
            if ($transaction && $entry->discuss_with_accountant && ! $transaction->is_flagged) {
                $transaction->is_flagged = true;
                $transaction->save();
            }
        }

        return response()->json([
            'success' => true,
            'notes' => $entry->notes,
            'discuss_with_accountant' => (bool) $entry->discuss_with_accountant,
        ]);
    }

    public function storeEntryAttachments(Request $request, BankAccount $bankAccount, BankStatementEntry $entry): JsonResponse
    {
        $this->ensureAccessible($bankAccount);

        if ((int) $entry->bank_account_id !== (int) $bankAccount->id) {
            abort(404);
        }

        if ($entry->transaction_id !== null) {
            return response()->json([
                'success' => false,
                'message' => 'Attach files on the transaction after this line is accepted.',
            ], 422);
        }

        $validated = $request->validate([
            'business_entity_id' => ['required', BusinessEntity::ruleExistsOperational()],
            ...DocumentUploadValidation::nullableFileArrayRules('attachments'),
        ]);

        $businessEntity = BusinessEntity::query()->findOrFail((int) $validated['business_entity_id']);
        $this->authorizeImportEntity($bankAccount, $businessEntity);

        $files = $this->normalizedEntryAttachmentUploads($request);
        if ($files === []) {
            return response()->json([
                'success' => false,
                'message' => 'Choose a file to attach.',
            ], 422);
        }

        $entry->loadMissing('documents');
        $remaining = DocumentUploadService::MAX_STATEMENT_ENTRY_ATTACHMENTS - $entry->documents->count();
        if (count($files) > $remaining) {
            return response()->json([
                'success' => false,
                'message' => 'A statement line can have up to '.DocumentUploadService::MAX_STATEMENT_ENTRY_ATTACHMENTS.' files.',
            ], 422);
        }

        try {
            foreach ($files as $file) {
                $this->documentUploadService->createStatementEntryAttachmentFromUpload(
                    $businessEntity,
                    $file,
                    $entry,
                    $this->documentUploadService->sanitizeDisplayFileName($file->getClientOriginalName()),
                );
            }
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage() !== '' ? $e->getMessage() : 'Could not attach the file.',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'attachments' => $this->statementEntryAttachmentPayload($entry->fresh(['documents']), $businessEntity),
        ]);
    }

    public function removeEntryAttachment(Request $request, BankAccount $bankAccount, BankStatementEntry $entry): JsonResponse
    {
        $this->ensureAccessible($bankAccount);

        if ((int) $entry->bank_account_id !== (int) $bankAccount->id) {
            abort(404);
        }

        $validated = $request->validate([
            'business_entity_id' => ['required', BusinessEntity::ruleExistsOperational()],
            'document_id' => ['required', 'integer'],
        ]);

        $businessEntity = BusinessEntity::query()->findOrFail((int) $validated['business_entity_id']);
        $this->authorizeImportEntity($bankAccount, $businessEntity);

        try {
            $this->documentUploadService->detachStatementEntryDocumentById($entry, (int) $validated['document_id']);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage() !== '' ? $e->getMessage() : 'Could not remove the file.',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'attachments' => $this->statementEntryAttachmentPayload($entry->fresh(['documents']), $businessEntity),
        ]);
    }

    public function recode(Request $request, BankAccount $bankAccount): JsonResponse
    {
        $this->ensureAccessible($bankAccount);

        $validated = $request->validate([
            'business_entity_id' => ['required', BusinessEntity::ruleExistsOperational()],
            'transaction_id' => ['required', 'integer', 'exists:transactions,id'],
            'chart_of_account_id' => ['nullable', 'integer', 'exists:chart_of_accounts,id'],
            'gst_basis' => ['nullable', 'string', 'in:inclusive,manual'],
            'gst_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $businessEntity = BusinessEntity::query()->findOrFail((int) $validated['business_entity_id']);
        $this->authorizeImportEntity($bankAccount, $businessEntity);

        $transaction = Transaction::query()->findOrFail((int) $validated['transaction_id']);

        try {
            $updated = $this->recodeService->recode($bankAccount, $businessEntity, $transaction, $validated);

            return response()->json([
                'success' => true,
                'message' => 'Account and GST updated. The bank match is unchanged.',
                'transaction_id' => $updated->id,
                'transaction_type' => $updated->transaction_type,
                'chart_of_account_id' => $updated->chart_of_account_id,
                'gst_basis' => $updated->gst_basis,
                'gst_amount' => $updated->gst_amount,
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (LedgerLockedException $e) {
            return $this->ledgerLockedJson($e);
        } catch (\Throwable $e) {
            Log::error('Bank account recode error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while recoding this line.',
            ], 500);
        }
    }

    public function unmatch(Request $request, BankAccount $bankAccount): JsonResponse
    {
        $this->ensureAccessible($bankAccount);

        $validated = $request->validate([
            'business_entity_id' => ['required', 'integer', 'exists:business_entities,id'],
            'transaction_id' => ['required', 'integer', 'exists:transactions,id'],
        ]);

        $businessEntity = BusinessEntity::query()->findOrFail((int) $validated['business_entity_id']);
        $this->authorizeImportEntity($bankAccount, $businessEntity);

        $transaction = Transaction::query()->findOrFail((int) $validated['transaction_id']);

        try {
            $result = $this->matchCorrectionService->unmatch($bankAccount, $businessEntity, $transaction);

            return response()->json([
                'success' => true,
                'message' => 'Bank line unlinked. The transaction is unmatched so you can match it again.',
                'unlinked_entries' => $result['unlinked_entries'],
                'transaction_id' => $result['transaction_id'],
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (LedgerLockedException $e) {
            return $this->ledgerLockedJson($e);
        } catch (\Throwable $e) {
            Log::error('Bank account unmatch error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while unmatching.',
            ], 500);
        }
    }

    public function removeAndRedo(Request $request, BankAccount $bankAccount): JsonResponse
    {
        $this->ensureAccessible($bankAccount);

        $validated = $request->validate([
            'business_entity_id' => ['required', 'integer', 'exists:business_entities,id'],
            'transaction_id' => ['required', 'integer', 'exists:transactions,id'],
        ]);

        $businessEntity = BusinessEntity::query()->findOrFail((int) $validated['business_entity_id']);
        $this->authorizeImportEntity($bankAccount, $businessEntity);

        $transaction = Transaction::query()->findOrFail((int) $validated['transaction_id']);

        try {
            $result = $this->matchCorrectionService->removeAndRedo($bankAccount, $businessEntity, $transaction);

            return response()->json([
                'success' => true,
                'message' => 'Booking removed. The bank line is unmatched again.',
                'transaction_id' => $result['transaction_id'],
                'invoices_reset' => $result['invoices_reset'],
                'unlinked_entries' => $result['unlinked_entries'],
                'had_transfer_sibling' => $result['had_transfer_sibling'],
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (LedgerLockedException $e) {
            return $this->ledgerLockedJson($e);
        } catch (\Throwable $e) {
            Log::error('Bank account remove-and-redo error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while removing the booking.',
            ], 500);
        }
    }

    public function destroyEntries(Request $request, BankAccount $bankAccount): JsonResponse
    {
        $this->ensureAccessible($bankAccount);

        $validated = $request->validate([
            'business_entity_id' => ['required', BusinessEntity::ruleExistsOperational()],
            'match_status' => ['required', Rule::in(['unmatched', 'matched'])],
            'scope' => ['required', Rule::in(['selected', 'all'])],
            'entry_ids' => ['required_if:scope,selected', 'array'],
            'entry_ids.*' => ['integer'],
        ]);

        $businessEntity = BusinessEntity::query()->findOrFail((int) $validated['business_entity_id']);
        $this->authorizeImportEntity($bankAccount, $businessEntity);

        $matchStatus = $validated['match_status'];
        if ($matchStatus === 'matched' && $validated['scope'] === 'selected') {
            return response()->json([
                'success' => false,
                'message' => 'Matched statement lines can only be cleared in bulk.',
            ], 422);
        }

        $query = BankStatementEntry::query()->where('bank_account_id', $bankAccount->id);

        if ($matchStatus === 'unmatched') {
            $query->whereNull('transaction_id');
        } else {
            $query->whereNotNull('transaction_id')
                ->whereIn(
                    'transaction_id',
                    Transaction::query()
                        ->select('id')
                        ->where('business_entity_id', $businessEntity->id)
                        ->where('bank_account_id', $bankAccount->id)
                );
        }

        if ($validated['scope'] === 'selected') {
            $ids = collect($validated['entry_ids'] ?? [])
                ->map(fn ($id) => (int) $id)
                ->filter(fn (int $id) => $id > 0)
                ->unique()
                ->values()
                ->all();

            if ($ids === []) {
                return response()->json([
                    'success' => false,
                    'message' => 'Select at least one unmatched line to remove.',
                ], 422);
            }

            $query->whereIn('id', $ids);
        }

        $entriesToClear = (clone $query)->with('documents')->get();
        foreach ($entriesToClear as $entryToClear) {
            $this->documentUploadService->clearStatementEntryDocuments($entryToClear);
        }

        $deleted = $query->delete();

        if ($deleted === 0) {
            $emptyMessage = $matchStatus === 'matched'
                ? 'There are no matched statement lines to remove.'
                : ($validated['scope'] === 'selected'
                    ? 'No selected unmatched lines were found to remove.'
                    : 'There are no unmatched statement lines to remove.');

            return response()->json([
                'success' => false,
                'message' => $emptyMessage,
            ], 422);
        }

        $label = $matchStatus === 'matched' ? 'matched' : 'unmatched';

        return response()->json([
            'success' => true,
            'deleted' => $deleted,
            'message' => $deleted === 1
                ? "Removed 1 {$label} statement line."
                : "Removed {$deleted} {$label} statement lines.",
        ]);
    }

    private function authorizeImportEntity(BankAccount $bankAccount, BusinessEntity $businessEntity): void
    {
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);
        $this->ensureOperationalForAccounting($businessEntity);

        if (! $bankAccount->canUseForBankImport($businessEntity)
            && ! $bankAccount->canUseForTransaction($businessEntity)) {
            abort(403, 'Bank account cannot be used for this entity.');
        }
    }

    private function ensureAccessible(BankAccount $bankAccount): void
    {
        if (! $bankAccount->isAccessibleByCurrentUser()) {
            abort(403, 'Unauthorized action.');
        }
    }

    /**
     * @return Collection<int, Transaction>
     */
    private function matchCandidates(BankAccount $bankAccount, ?int $businessEntityId)
    {
        $query = Transaction::query()
            ->where(function ($q) use ($bankAccount) {
                $q->where('bank_account_id', $bankAccount->id)
                    ->orWhereNull('bank_account_id');
            })
            ->whereDoesntHave('bankStatementEntries')
            ->with('businessEntity')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit(200);

        if ($businessEntityId) {
            $query->where('business_entity_id', $businessEntityId);
        } else {
            $entityIds = $bankAccount->eligibleTransactionEntities()->pluck('id');
            $query->whereIn('business_entity_id', $entityIds);
        }

        return $query->get()->filter(function (Transaction $transaction) use ($bankAccount) {
            if ($transaction->bank_account_id === null) {
                $entity = $transaction->businessEntity;

                return $entity && $bankAccount->canUseForTransaction($entity);
            }

            return (int) $transaction->bank_account_id === (int) $bankAccount->id;
        })->values();
    }

    /**
     * @return Collection<int, Invoice>
     */
    private function invoiceCandidates(BankAccount $bankAccount, ?int $businessEntityId): Collection
    {
        if ($bankAccount->isLoanLedgerAccount()) {
            return collect();
        }

        $entityIds = $businessEntityId
            ? [$businessEntityId]
            : $bankAccount->eligibleTransactionEntities()->pluck('id')->all();

        return Invoice::unpaidPostedForMatching($entityIds);
    }

    private function defaultLoanAssetId(BankAccount $bankAccount): ?int
    {
        if ($bankAccount->account_purpose !== BankAccount::PURPOSE_LOAN) {
            return null;
        }

        $asset = $bankAccount->assets()
            ->wherePivot('role', BankAccount::ROLE_LOAN)
            ->orderBy('assets.id')
            ->first();

        return $asset?->id ? (int) $asset->id : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function entryPayload(BankStatementEntry $entry): array
    {
        $meta = is_array($entry->meta) ? $entry->meta : [];

        return [
            'id' => $entry->id,
            'date' => $entry->date?->format('Y-m-d'),
            'amount' => (float) $entry->amount,
            'description' => $entry->description,
            'transaction_type' => $entry->transaction_type,
            'meta' => $meta,
            'balance_after' => $meta['balance_after'] ?? null,
            'notes' => $entry->notes,
            'discuss_with_accountant' => (bool) $entry->discuss_with_accountant,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function candidatePayload(Transaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'date' => $transaction->date?->format('Y-m-d'),
            'amount' => (float) $transaction->amount,
            'description' => $transaction->description,
            'business_entity_id' => $transaction->business_entity_id,
            'entity_name' => $transaction->businessEntity?->legal_name,
            'transaction_type' => $transaction->transaction_type,
            'payment_status' => $transaction->payment_status,
        ];
    }

    private function ledgerLockedJson(LedgerLockedException $exception): JsonResponse
    {
        return response()->json([
            'success' => false,
            'status' => false,
            'message' => $exception->getMessage(),
        ], 422);
    }

    /**
     * @return array<string, mixed>
     */
    private function invoicePayload(Invoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'issue_date' => $invoice->issue_date?->format('Y-m-d'),
            'due_date' => $invoice->due_date?->format('Y-m-d'),
            'total_amount' => (float) $invoice->total_amount,
            'amount_due' => $invoice->amountDue(),
            'lease_id' => $invoice->lease_id ? (int) $invoice->lease_id : null,
            'customer_name' => $invoice->customer_name,
        ];
    }

    /**
     * @return list<UploadedFile>
     */
    private function normalizedEntryAttachmentUploads(Request $request): array
    {
        $fromArray = $request->file('attachments');
        if (is_array($fromArray)) {
            return array_values(array_filter($fromArray));
        }

        return $fromArray ? [$fromArray] : [];
    }

    /**
     * @return list<array{id: int, name: string, url: string|null}>
     */
    private function statementEntryAttachmentPayload(BankStatementEntry $entry, BusinessEntity $businessEntity): array
    {
        $entry->loadMissing('documents');

        return $entry->documents
            ->filter(fn (Document $document) => $document->hasFile())
            ->map(fn (Document $document) => [
                'id' => (int) $document->id,
                'name' => (string) ($document->file_name ?: 'Attachment'),
                'url' => $document->contentRouteUrl($businessEntity),
            ])
            ->values()
            ->all();
    }
}
