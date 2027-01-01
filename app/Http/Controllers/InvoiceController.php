<?php

namespace App\Http\Controllers;

use App\Exceptions\LedgerLockedException;
use App\Http\Controllers\Concerns\EnsuresOperationalBusinessEntity;
use App\Mail\InvoiceMail;
use App\Mail\InvoiceReminderMail;
use App\Models\Asset;
use App\Models\BankAccount;
use App\Models\BankStatementEntry;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Lease;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Services\BankStatementMatchSuggester;
use App\Services\CompanyStoredFileResolver;
use App\Services\DocumentUploadService;
use App\Services\InvoicePaymentService;
use App\Services\InvoicePdfRenderer;
use App\Services\InvoicePostingService;
use App\Services\SentMailRecorder;
use App\Support\DocumentUploadValidation;
use App\Support\InvoiceEmailMessage;
use App\Support\InvoicePaymentDetails;
use App\Support\TableSort;
use App\Support\WorkingEntityScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class InvoiceController extends Controller
{
    use EnsuresOperationalBusinessEntity;

    public function __construct(
        private DocumentUploadService $documentUploadService,
    ) {}

    public function index(Request $request, WorkingEntityScope $workingEntity, ?BusinessEntity $businessEntity = null)
    {
        $tableSort = TableSort::resolve(
            $request,
            ['number', 'entity', 'customer', 'issue', 'due', 'total', 'status'],
            'issue',
            'desc'
        );

        $filters = $this->invoiceListFiltersFromRequest($request);

        if (! $businessEntity) {
            $filters['entity_id'] = $workingEntity->idFromRequest($request, 'entity_id');
        }
        $statusFilter = $filters['status'];
        $receivableOnly = $filters['receivable'];
        $overdueOnly = $filters['overdue'];
        $assetIdFilter = $filters['asset_id'];
        $leaseIdFilter = $filters['lease_id'];
        $entityIdFilter = $filters['entity_id'];
        $searchQuery = $filters['q'];

        if ($businessEntity) {
            $this->authorize('view', $businessEntity);

            $baseQuery = Invoice::where('business_entity_id', $businessEntity->id);
            $arSummary = Invoice::unpaidPostedSummary($baseQuery);

            $query = (clone $baseQuery)->with(['asset', 'lease', 'attachmentDocuments', 'paymentAllocations']);
            $this->applyInvoiceListFilters($query, $filters);
            $this->applyInvoiceListSort($query, $tableSort);

            $invoices = $query->paginate(20)->withQueryString();
            $filterAssets = Asset::query()
                ->where('business_entity_id', $businessEntity->id)
                ->where('status', 'Active')
                ->orderBy('name')
                ->get(['id', 'name']);
            $filterEntities = collect();

            return view('invoices.index', compact(
                'businessEntity',
                'invoices',
                'tableSort',
                'statusFilter',
                'receivableOnly',
                'overdueOnly',
                'assetIdFilter',
                'leaseIdFilter',
                'entityIdFilter',
                'searchQuery',
                'filterAssets',
                'filterEntities',
                'arSummary'
            ));
        }

        $operationalEntityIds = BusinessEntity::query()->operationalEntities()->pluck('id');
        $baseQuery = Invoice::query()->whereIn('business_entity_id', $operationalEntityIds);

        if ($filters['entity_id']) {
            $baseQuery->where('business_entity_id', $filters['entity_id']);
        }

        $arSummary = Invoice::unpaidPostedSummary($baseQuery);

        $query = (clone $baseQuery)->with(['asset', 'businessEntity', 'lease', 'attachmentDocuments', 'paymentAllocations']);
        $this->applyInvoiceListFilters($query, $filters);

        if ($tableSort->column === 'entity') {
            $query->join('business_entities', 'invoices.business_entity_id', '=', 'business_entities.id')
                ->select('invoices.*')
                ->orderBy('business_entities.legal_name', $tableSort->order)
                ->orderByDesc('invoices.issue_date');
        } else {
            $this->applyInvoiceListSort($query, $tableSort);
        }

        $invoices = $query->paginate(30)->withQueryString();
        $filterAssets = collect();
        $filterEntities = collect();
        $workingEntityName = $filters['entity_id'] ? $workingEntity->selectedEntity()?->legal_name : null;

        return view('invoices.index', compact(
            'invoices',
            'workingEntityName',
            'tableSort',
            'statusFilter',
            'receivableOnly',
            'overdueOnly',
            'assetIdFilter',
            'leaseIdFilter',
            'entityIdFilter',
            'searchQuery',
            'filterAssets',
            'filterEntities',
            'arSummary'
        ));
    }

    public function createPortfolio()
    {
        $entities = BusinessEntity::query()
            ->operationalEntities()
            ->orderBy('legal_name')
            ->get(['id', 'legal_name']);

        return view('invoices.create-select', compact('entities'));
    }

    public function create(BusinessEntity $businessEntity)
    {
        $this->authorize('view', $businessEntity);
        $this->ensureAccountingMutationsAllowed($businessEntity);

        $issueDate = old('issue_date', now()->toDateString());
        $suggestedInvoiceNumber = old('invoice_number', Invoice::suggestNumber($businessEntity, $issueDate));
        $defaultDueDate = old('due_date', Carbon::parse($issueDate)->addDays(Invoice::PAYMENT_TERMS_DAYS)->toDateString());

        return view('invoices.create', array_merge(
            $this->invoiceFormContext($businessEntity),
            [
                'businessEntity' => $businessEntity,
                'suggestedInvoiceNumber' => $suggestedInvoiceNumber,
                'defaultDueDate' => $defaultDueDate,
                'issueDate' => $issueDate,
                'invoice' => null,
                'lockInvoiceNumber' => false,
                'lockDueDate' => false,
            ]
        ));
    }

    public function suggestNumber(Request $request, BusinessEntity $businessEntity)
    {
        $this->authorize('view', $businessEntity);
        $this->ensureAccountingMutationsAllowed($businessEntity);

        $data = $request->validate([
            'issue_date' => ['required', 'date'],
        ]);

        return response()->json([
            'invoice_number' => Invoice::suggestNumber($businessEntity, $data['issue_date']),
        ]);
    }

    public function store(Request $request, BusinessEntity $businessEntity, InvoicePostingService $postingService)
    {
        $this->authorize('update', $businessEntity);
        $this->ensureAccountingMutationsAllowed($businessEntity);

        $lineAccountCodes = $this->lineAccountCodes((int) $businessEntity->id);
        $data = $this->validateInvoicePayload($request, $businessEntity, $lineAccountCodes);
        [$assetId, $leaseId] = $this->resolveAssetAndLease($businessEntity, $data);
        $this->assertLeaseInvoiceBillsTenantRent($leaseId, $data['lines']);

        $gstRate = round(((float) $data['gst_percent']) / 100, 4);
        $gstBasis = $data['gst_basis'];
        if ($gstBasis === 'none') {
            $gstRate = 0.0;
        }
        $saveAndPost = $request->boolean('save_and_post');

        try {
            $invoice = DB::transaction(function () use ($request, $businessEntity, $data, $assetId, $leaseId, $gstRate, $gstBasis, $saveAndPost, $postingService) {
                $invoice = new Invoice;
                $invoice->fill([
                    'invoice_number' => $data['invoice_number'],
                    'issue_date' => $data['issue_date'],
                    'due_date' => $data['due_date'] ?? Carbon::parse($data['issue_date'])->addDays(Invoice::PAYMENT_TERMS_DAYS)->toDateString(),
                    'customer_name' => $data['customer_name'],
                    'reference' => $data['reference'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'currency' => $data['currency'] ?? 'AUD',
                    'gst_basis' => $gstBasis,
                ]);
                $invoice->business_entity_id = $businessEntity->id;
                $invoice->asset_id = $assetId;
                $invoice->lease_id = $leaseId;
                $invoice->status = 'draft';
                $invoice->is_posted = false;
                $invoice->subtotal = 0;
                $invoice->gst_amount = 0;
                $invoice->total_amount = 0;
                $invoice->save();

                $this->syncInvoiceLines(
                    $invoice,
                    $data['lines'],
                    $gstRate,
                    $gstBasis,
                );

                $invoice->load('lines');
                $this->syncInvoiceAttachment($request, $invoice, $businessEntity);
                if ($saveAndPost) {
                    $postingService->post($invoice);
                }

                return $invoice;
            });
        } catch (LedgerLockedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return back()->withInput()->with('error', 'Invoice was not saved: '.$e->getMessage());
        }

        $message = $saveAndPost ? 'Invoice created and posted to ledger' : 'Invoice created';

        return redirect()->route('business-entities.invoices.show', [$businessEntity, $invoice])
            ->with('success', $message);
    }

    public function show(Request $request, BusinessEntity $businessEntity, Invoice $invoice)
    {
        $this->authorize('view', $businessEntity);
        $this->authorizeInvoice($businessEntity, $invoice);
        $invoice->load([
            'lines.chartOfAccount',
            'attachmentDocuments',
            'document',
            'lease.tenant',
            'asset',
            'paymentAllocations.transaction.bankAccount',
            'paymentAllocations.transaction.bankStatementEntries',
            'paymentTransaction.bankAccount',
            'paymentTransaction.bankStatementEntries',
        ]);

        $paymentBankAccounts = collect();
        $unmatchedStatementEntries = collect();
        $suggestedStatementEntryId = null;
        $suggestedPaymentBankAccountId = null;
        $amountDue = $invoice->amountDue();
        $canRecordPayment = in_array($invoice->status, ['approved', 'partial'], true) && $amountDue > 0.005;

        if ($canRecordPayment) {
            $paymentBankAccounts = $businessEntity->bankAccountLinksForDisplay()
                ->map(fn ($link) => $link->bankAccount)
                ->filter()
                ->unique('id')
                ->filter(fn (BankAccount $account) => $account->canUseForTransaction($businessEntity))
                ->sortBy('account_name')
                ->values();

            if ($paymentBankAccounts->isNotEmpty()) {
                $unmatchedStatementEntries = BankStatementEntry::query()
                    ->whereIn('bank_account_id', $paymentBankAccounts->pluck('id'))
                    ->whereNull('transaction_id')
                    ->orderByDesc('date')
                    ->orderByDesc('id')
                    ->get()
                    ->sortByDesc(function (BankStatementEntry $entry) use ($amountDue) {
                        $amount = (float) $entry->amount;
                        if ($amount <= 0) {
                            return -1;
                        }

                        if (abs($amount - $amountDue) <= BankStatementMatchSuggester::AMOUNT_TOLERANCE) {
                            return 2;
                        }

                        return $amount <= $amountDue + BankStatementMatchSuggester::AMOUNT_TOLERANCE
                            ? 1
                            : 0;
                    })
                    ->values();

                $suggestedEntry = $unmatchedStatementEntries
                    ->first(function (BankStatementEntry $entry) use ($amountDue) {
                        $amount = (float) $entry->amount;

                        return $amount > 0
                            && abs($amount - $amountDue) <= BankStatementMatchSuggester::AMOUNT_TOLERANCE;
                    });

                $suggestedStatementEntryId = $suggestedEntry?->id;
                $suggestedPaymentBankAccountId = $suggestedEntry?->bank_account_id;
            }
        }

        $invoiceReturnQuery = $this->invoiceReturnQuery($request);
        $allInvoicesUrl = $this->invoiceAllInvoicesUrl($request, $businessEntity);
        $leaseEditUrl = $this->invoiceLeaseEditUrl($businessEntity, $invoice);
        $paymentDetails = InvoicePaymentDetails::forInvoice($invoice, $businessEntity);

        return view('invoices.show', compact(
            'businessEntity',
            'invoice',
            'paymentBankAccounts',
            'unmatchedStatementEntries',
            'suggestedStatementEntryId',
            'suggestedPaymentBankAccountId',
            'amountDue',
            'canRecordPayment',
            'invoiceReturnQuery',
            'allInvoicesUrl',
            'leaseEditUrl',
            'paymentDetails'
        ));
    }

    /**
     * Printable invoice page (use browser Print → Save as PDF).
     */
    public function download(BusinessEntity $businessEntity, Invoice $invoice): View|Response
    {
        $this->authorize('view', $businessEntity);
        $this->authorizeInvoice($businessEntity, $invoice);
        $invoice->load(['lines.chartOfAccount', 'lease.tenant', 'asset.bankAccounts', 'businessEntity']);
        $paymentDetails = InvoicePaymentDetails::forInvoice($invoice, $businessEntity);

        $filename = Str::of($invoice->invoice_number)
            ->replaceMatches('/[^\w.\-]+/', '-')
            ->trim('-')
            ->append('.html')
            ->toString();

        return response()
            ->view('invoices.print', compact('businessEntity', 'invoice', 'paymentDetails'))
            ->header('Content-Disposition', 'inline; filename="'.$filename.'"');
    }

    public function edit(BusinessEntity $businessEntity, Invoice $invoice)
    {
        $this->authorize('update', $businessEntity);
        $this->authorizeInvoice($businessEntity, $invoice, mutating: true);

        if ($invoice->is_posted) {
            return redirect()->route('business-entities.invoices.show', [$businessEntity, $invoice])
                ->with('error', 'Posted invoices cannot be edited.');
        }

        $invoice->load(['lines', 'attachmentDocuments', 'document', 'lease.tenant']);

        $issueDate = old('issue_date', $invoice->issue_date->toDateString());
        $suggestedInvoiceNumber = old('invoice_number', $invoice->invoice_number);
        $defaultDueDate = old('due_date', optional($invoice->due_date)?->toDateString()
            ?? Carbon::parse($issueDate)->addDays(Invoice::PAYMENT_TERMS_DAYS)->toDateString());

        $gstPercent = old(
            'gst_percent',
            round(((float) ($invoice->lines->first()?->gst_rate ?? 0.1)) * 100, 2)
        );

        return view('invoices.edit', array_merge(
            $this->invoiceFormContext($businessEntity),
            [
                'businessEntity' => $businessEntity,
                'invoice' => $invoice,
                'suggestedInvoiceNumber' => $suggestedInvoiceNumber,
                'defaultDueDate' => $defaultDueDate,
                'issueDate' => $issueDate,
                'defaultGstPercent' => $gstPercent,
                // Existing drafts keep their number/due date unless the user edits them.
                'lockInvoiceNumber' => true,
                'lockDueDate' => true,
            ]
        ));
    }

    public function update(Request $request, BusinessEntity $businessEntity, Invoice $invoice, InvoicePostingService $postingService)
    {
        $this->authorize('update', $businessEntity);
        $this->authorizeInvoice($businessEntity, $invoice, mutating: true);
        if ($invoice->is_posted) {
            return back()->with('error', 'Posted invoices cannot be edited.');
        }

        $lineAccountCodes = $this->lineAccountCodes((int) $businessEntity->id);
        $data = $this->validateInvoicePayload($request, $businessEntity, $lineAccountCodes, $invoice);
        [$assetId, $leaseId] = $this->resolveAssetAndLease($businessEntity, $data);
        $this->assertLeaseInvoiceBillsTenantRent($leaseId, $data['lines']);

        $gstRate = round(((float) $data['gst_percent']) / 100, 4);
        $gstBasis = $data['gst_basis'];
        if ($gstBasis === 'none') {
            $gstRate = 0.0;
        }
        $saveAndPost = $request->boolean('save_and_post');

        try {
            DB::transaction(function () use ($request, $invoice, $data, $assetId, $leaseId, $gstRate, $gstBasis, $saveAndPost, $postingService, $businessEntity) {
                $invoice->fill([
                    'invoice_number' => $data['invoice_number'],
                    'issue_date' => $data['issue_date'],
                    'due_date' => $data['due_date'] ?? Carbon::parse($data['issue_date'])->addDays(Invoice::PAYMENT_TERMS_DAYS)->toDateString(),
                    'customer_name' => $data['customer_name'],
                    'reference' => $data['reference'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'currency' => $data['currency'] ?? $invoice->currency ?? 'AUD',
                    'gst_basis' => $gstBasis,
                ]);
                $invoice->asset_id = $assetId;
                $invoice->lease_id = $leaseId;
                $invoice->save();

                $invoice->lines()->delete();
                $this->syncInvoiceLines(
                    $invoice,
                    $data['lines'],
                    $gstRate,
                    $gstBasis,
                );
                $invoice->load('lines');
                $this->syncInvoiceAttachment($request, $invoice, $businessEntity);

                if ($saveAndPost) {
                    $postingService->post($invoice);
                }
            });
        } catch (LedgerLockedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return back()->withInput()->with('error', 'Invoice was not saved: '.$e->getMessage());
        }

        $invoice->refresh()->load(['lines', 'attachmentDocuments', 'document']);
        $message = $saveAndPost ? 'Invoice updated and posted to ledger' : 'Invoice updated';

        return redirect()->route('business-entities.invoices.show', [$businessEntity, $invoice])
            ->with('success', $message);
    }

    public function destroy(BusinessEntity $businessEntity, Invoice $invoice)
    {
        $this->authorize('update', $businessEntity);
        $this->authorizeInvoice($businessEntity, $invoice, mutating: true);
        if ($invoice->is_posted) {
            return back()->with('error', 'Posted invoices cannot be deleted.');
        }
        $invoice->delete();

        return redirect()->route('business-entities.invoices.index', $businessEntity)
            ->with('success', 'Invoice deleted');
    }

    /**
     * Browsers issue GET when this URL is opened directly; posting requires POST from the invoice page.
     */
    public function postRedirect(BusinessEntity $businessEntity, Invoice $invoice)
    {
        $this->authorize('view', $businessEntity);
        $this->authorizeInvoice($businessEntity, $invoice);

        return redirect()->route('business-entities.invoices.show', [$businessEntity, $invoice])
            ->with('info', 'Use the Post to ledger button on this page to post the invoice.');
    }

    public function post(BusinessEntity $businessEntity, Invoice $invoice, InvoicePostingService $postingService)
    {
        $this->authorize('update', $businessEntity);
        $this->authorizeInvoice($businessEntity, $invoice, mutating: true);
        if ($invoice->is_posted) {
            return back()->with('info', 'Invoice already posted.');
        }
        $invoice->load('lines');
        $postingService->post($invoice);

        return redirect()->route('business-entities.invoices.show', array_merge(
            [$businessEntity, $invoice],
            $this->invoiceReturnQuery(request())
        ))->with('success', 'Invoice posted to ledger');
    }

    public function unpost(BusinessEntity $businessEntity, Invoice $invoice, InvoicePostingService $postingService)
    {
        $this->authorize('update', $businessEntity);
        $this->authorizeInvoice($businessEntity, $invoice, mutating: true);

        if (! $invoice->is_posted) {
            return back()->with('info', 'Invoice is not posted.');
        }

        try {
            $postingService->unpost($invoice);
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('business-entities.invoices.show', array_merge(
            [$businessEntity, $invoice],
            $this->invoiceReturnQuery(request())
        ))->with('success', 'Invoice unposted from ledger.');
    }

    public function recordPayment(
        Request $request,
        BusinessEntity $businessEntity,
        Invoice $invoice,
        InvoicePaymentService $paymentService
    ) {
        $this->authorize('update', $businessEntity);
        $this->authorizeInvoice($businessEntity, $invoice, mutating: true);

        $transaction = $paymentService->record($request, $businessEntity, $invoice);
        $invoice->refresh();

        $message = $invoice->status === 'partial'
            ? 'Partial payment recorded against Accounts Receivable.'
            : 'Payment recorded and AR cleared.';

        if ($transaction->payment_channel === Transaction::PAYMENT_CHANNEL_DIRECTOR_FUNDS) {
            $message = $invoice->status === 'partial'
                ? 'Partial payment recorded via director funds (AR reduced, director loan updated).'
                : 'Payment recorded via director funds (AR cleared against director loan).';
        } elseif ($transaction->bankStatementEntries()->exists()) {
            $message = $invoice->status === 'partial'
                ? 'Partial payment recorded, AR reduced, and matched to the bank statement line.'
                : 'Payment recorded, AR cleared, and matched to the bank statement line.';
        } else {
            $message .= ' Match a statement line later from the bank account panel if needed.';
        }

        return back()->with('success', $message);
    }

    public function remind(BusinessEntity $businessEntity, Invoice $invoice)
    {
        $this->authorize('update', $businessEntity);
        $this->authorizeInvoice($businessEntity, $invoice, mutating: true);

        if ($invoice->status !== 'approved' && $invoice->status !== 'partial') {
            return back()->with('error', 'Reminders can only be sent for approved or partially paid invoices.');
        }

        $invoice->loadMissing(['lease.tenant', 'lines', 'asset.bankAccounts', 'businessEntity']);
        $tenant = $invoice->lease?->tenant;
        $email = $tenant?->email;
        if (! $email) {
            return back()->with('error', 'No tenant email on file for this invoice.');
        }

        $customerName = $tenant->name ?? $invoice->customer_name;

        try {
            Mail::to($email)->send(new InvoiceReminderMail($invoice, $customerName));
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'Could not send email. Check your mail configuration.');
        }

        $invoice->update([
            'last_reminder_sent_at' => now(),
            'reminder_count' => (int) $invoice->reminder_count + 1,
        ]);

        return back()->with('success', 'Reminder sent to '.$email);
    }

    public function email(Request $request, BusinessEntity $businessEntity, Invoice $invoice, CompanyStoredFileResolver $files)
    {
        $this->authorizeInvoiceEmail($businessEntity, $invoice);
        $invoice->loadMissing(['lease.tenant', 'asset']);

        $tenantEmail = trim((string) ($invoice->lease?->tenant?->email ?? ''));

        return view('invoices.email', [
            'businessEntity' => $businessEntity,
            'invoice' => $invoice,
            'files' => $files->invoiceDocuments($invoice),
            'toEmail' => old('to_email', $tenantEmail),
            'subjectLine' => old('subject', 'Invoice '.$invoice->invoice_number),
            'messageBody' => old('message', InvoiceEmailMessage::body($invoice, $businessEntity)),
            'leaseEditUrl' => $this->invoiceLeaseEditUrl($businessEntity, $invoice),
            'invoiceReturnQuery' => $this->invoiceReturnQuery($request),
        ]);
    }

    public function send(
        Request $request,
        BusinessEntity $businessEntity,
        Invoice $invoice,
        InvoicePdfRenderer $pdf,
        CompanyStoredFileResolver $files,
        SentMailRecorder $recorder,
    ) {
        $this->authorizeInvoiceEmail($businessEntity, $invoice);

        $data = $request->validate([
            'to_email' => ['required', 'email'],
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],
            'document_ids' => ['nullable', 'array'],
            'document_ids.*' => ['integer'],
        ]);

        $invoice->load(['attachmentDocuments', 'document', 'asset', 'lease.tenant', 'lines.chartOfAccount']);
        $invoice->setRelation('businessEntity', $businessEntity);
        $stored = $files->forInvoice($invoice, $data['document_ids'] ?? []);

        try {
            Mail::to($data['to_email'])->send(new InvoiceMail(
                invoice: $invoice,
                messageBody: $data['message'],
                pdfFilename: $pdf->filename($invoice),
                pdfContents: $pdf->binary($businessEntity, $invoice),
                storedFiles: $stored,
                replyToAddress: $request->user()?->email,
                subjectLine: $data['subject'],
            ));
        } catch (\Throwable $e) {
            report($e);

            return back()->withInput()->with('error', 'Could not send email. Check your mail configuration.');
        }

        $invoice->update([
            'last_invoice_emailed_at' => now(),
        ]);

        $recorder->record(
            userId: (int) $request->user()->id,
            senderName: (string) $request->user()->name,
            subject: $data['subject'],
            recipients: $data['to_email'],
            message: $data['message'],
            entity: $businessEntity,
            assetId: $invoice->asset_id ? (int) $invoice->asset_id : null,
        );

        return redirect()
            ->route('business-entities.invoices.show', array_merge(
                [$businessEntity, $invoice],
                $this->invoiceReturnQuery($request)
            ))
            ->with('success', 'Invoice emailed to '.$data['to_email']);
    }

    /**
     * @return array{lineAccounts: Collection, defaultAccountCode: string|null, assetsForForm: Collection, tenantsForForm: Collection}
     */
    private function invoiceFormContext(BusinessEntity $businessEntity): array
    {
        $lineAccounts = ChartOfAccount::activeForSelect((int) $businessEntity->id);
        if ($lineAccounts->isEmpty() || $lineAccounts->firstWhere('account_code', '4100') === null) {
            $this->ensureDefaultRentalIncomeAccount();
            $lineAccounts = ChartOfAccount::activeForSelect((int) $businessEntity->id);
        }
        $defaultAccountCode = old(
            'lines.0.account_code',
            $lineAccounts->firstWhere('account_code', '4100')?->account_code
                ?? $lineAccounts->first()?->account_code
        );

        // Lease end_date is the planned term/expiry, not "closed". Keep all leases on Active
        // assets in the picker; removing the lease (or inactivating the asset) is what drops it.
        $assets = Asset::query()
            ->where('business_entity_id', $businessEntity->id)
            ->where('status', 'Active')
            ->with(['leases' => fn ($query) => $query->with('tenant')->orderByDesc('start_date')])
            ->orderBy('name')
            ->get();

        $assetsForForm = $assets->map(function (Asset $asset) {
            return [
                'id' => $asset->id,
                'name' => $asset->name,
                'leases' => $asset->leases->map(function (Lease $lease) use ($asset) {
                    $tenantName = $lease->tenant?->name ?: 'No tenant';
                    $start = optional($lease->start_date)->format('d/m/Y') ?? '—';
                    $end = $lease->end_date ? $lease->end_date->format('d/m/Y') : 'ongoing';

                    return [
                        'id' => $lease->id,
                        'label' => "{$tenantName} ({$start} – {$end})",
                        'tenant_name' => $lease->tenant?->name,
                        'tenant_abn' => $lease->tenant?->abn,
                        'asset_name' => $asset->name,
                        'gst_applicable' => (bool) ($lease->gst_applicable ?? $asset->defaultLeaseGstApplicable()),
                    ];
                })->values(),
            ];
        })->values();

        $tenantsForForm = Tenant::query()
            ->whereHas('asset', fn ($q) => $q->where('business_entity_id', $businessEntity->id))
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'asset_id'])
            ->map(fn (Tenant $tenant) => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'email' => $tenant->email,
                'asset_id' => $tenant->asset_id,
            ])
            ->values();

        return [
            'lineAccounts' => $lineAccounts,
            'defaultAccountCode' => $defaultAccountCode,
            'assetsForForm' => $assetsForForm,
            'tenantsForForm' => $tenantsForForm,
        ];
    }

    /**
     * @return list<string>
     */
    private function lineAccountCodes(int $businessEntityId): array
    {
        $codes = ChartOfAccount::activeForSelect($businessEntityId)->pluck('account_code')->all();
        if ($codes === [] || ! in_array('4100', $codes, true)) {
            $this->ensureDefaultRentalIncomeAccount();
            $codes = ChartOfAccount::activeForSelect($businessEntityId)->pluck('account_code')->all();
        }

        return $codes;
    }

    /**
     * @param  list<string>  $lineAccountCodes
     * @return array<string, mixed>
     */
    private function validateInvoicePayload(
        Request $request,
        BusinessEntity $businessEntity,
        array $lineAccountCodes,
        ?Invoice $invoice = null
    ): array {
        $numberRule = Rule::unique('invoices', 'invoice_number')->where('business_entity_id', $businessEntity->id);
        if ($invoice) {
            $numberRule = $numberRule->ignore($invoice->id);
        }

        $data = $request->validate([
            'invoice_number' => ['required', 'max:50', $numberRule],
            'issue_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:issue_date'],
            'asset_id' => [
                'nullable',
                'integer',
                Rule::exists('assets', 'id')->where(fn ($query) => $query->where('business_entity_id', $businessEntity->id)),
            ],
            'lease_id' => ['nullable', 'integer', 'exists:leases,id'],
            'customer_name' => ['required', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:255'],
            'currency' => ['nullable', 'string', 'size:3'],
            'notes' => ['nullable', 'string'],
            'gst_basis' => ['required', Rule::in(['inclusive', 'exclusive', 'none', 'manual'])],
            'gst_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'gst_amount' => ['nullable', 'numeric', 'min:0.01'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.0001'],
            'lines.*.unit_price' => ['required', 'numeric'],
            'lines.*.account_code' => ['required', 'string', Rule::in($lineAccountCodes)],
            'lines.*.tax_code' => ['nullable', Rule::in(['gst', 'gst_income', 'gst_expense', 'free'])],
            'save_and_post' => ['nullable', 'boolean'],
            'remove_attachment' => ['nullable', 'boolean'],
            'remove_attachments' => ['nullable', 'array'],
            'remove_attachments.*' => ['integer', 'exists:documents,id'],
            ...$this->invoiceAttachmentFileRules(),
            'expected_attachment_count' => ['nullable', 'integer', 'min:0', 'max:50'],
        ]);

        $this->assertStagedAttachmentsReceived($request);

        if ($data['gst_basis'] === 'none') {
            $data['gst_percent'] = 0;
        }

        if ($data['gst_basis'] === 'manual') {
            $data['gst_percent'] = 0;
            foreach ($data['lines'] as $index => $line) {
                if (! in_array($line['tax_code'] ?? null, ['gst', 'gst_income', 'gst_expense', 'free'], true)) {
                    throw ValidationException::withMessages([
                        "lines.$index.tax_code" => 'Select GST 10% On Income, GST 10% On Expense, or GST Free for each line when using mixed rates.',
                    ]);
                }
            }
        }

        return $data;
    }

    private function assertStagedAttachmentsReceived(Request $request): void
    {
        $expected = (int) $request->input('expected_attachment_count', 0);
        if ($expected <= 0) {
            return;
        }

        $uploaded = $this->normalizedAttachmentUploads($request);

        if ($uploaded === []) {
            throw ValidationException::withMessages([
                'attachments' => 'Your selected files were not received by the server. Re-select them and save again, or check PHP upload_max_filesize and post_max_size.',
            ]);
        }
    }

    /**
     * @return list<UploadedFile>
     */
    private function normalizedAttachmentUploads(Request $request): array
    {
        $files = [];
        $fromArray = $request->file('attachments');
        if (is_array($fromArray)) {
            $files = array_values(array_filter($fromArray));
        } elseif ($fromArray) {
            $files[] = $fromArray;
        }

        $legacy = $request->file('attachment');
        if ($legacy) {
            $files[] = $legacy;
        }

        return $files;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: int|null, 1: int|null}
     */
    private function resolveAssetAndLease(BusinessEntity $businessEntity, array $data): array
    {
        $assetId = ! empty($data['asset_id']) ? (int) $data['asset_id'] : null;
        $leaseId = ! empty($data['lease_id']) ? (int) $data['lease_id'] : null;

        if ($leaseId) {
            $lease = Lease::query()->with(['asset', 'tenant'])->findOrFail($leaseId);
            if ((int) $lease->asset->business_entity_id !== (int) $businessEntity->id) {
                throw ValidationException::withMessages([
                    'lease_id' => 'The selected lease does not belong to this entity.',
                ]);
            }
            if ($assetId !== null && (int) $lease->asset_id !== $assetId) {
                throw ValidationException::withMessages([
                    'lease_id' => 'The selected lease does not belong to the selected asset.',
                ]);
            }
            $assetId = (int) $lease->asset_id;
        }

        return [$assetId, $leaseId];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function assertLeaseInvoiceBillsTenantRent(?int $leaseId, array $lines): void
    {
        if ($leaseId === null) {
            return;
        }

        foreach ($lines as $index => $line) {
            $accountCode = (string) ($line['account_code'] ?? '');
            $description = strtolower((string) ($line['description'] ?? ''));
            $unitPrice = (float) ($line['unit_price'] ?? 0);
            $isLandlordFee = $accountCode === '5110'
                || str_contains($description, 'management fee')
                || str_contains($description, 'letting fee')
                || str_contains($description, 'advertising fee');

            if ($isLandlordFee || $unitPrice < 0) {
                throw ValidationException::withMessages([
                    "lines.$index.unit_price" => 'Tenant invoices must bill the rent owing. Management, letting, and advertising fees are landlord expenses and cannot reduce the invoice.',
                ]);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function syncInvoiceLines(
        Invoice $invoice,
        array $lines,
        float $gstRate,
        string $gstBasis,
    ): void {
        $subtotal = 0.0;
        $gstTotal = 0.0;
        $grand = 0.0;

        foreach ($lines as $line) {
            [$lineRate, $lineBasis] = $this->resolveLineGst($line, $gstRate, $gstBasis);
            $amounts = $this->calculateInvoiceLineAmounts(
                (float) $line['quantity'],
                (float) $line['unit_price'],
                $lineRate,
                $lineBasis
            );

            InvoiceLine::create([
                'invoice_id' => $invoice->id,
                'description' => $line['description'],
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'line_total' => $amounts['line_total'],
                'gst_rate' => $lineRate,
                'gst_treatment' => $gstBasis === 'manual' ? $this->resolveGstTreatment($line) : null,
                'account_code' => $line['account_code'],
            ]);

            $subtotal += $amounts['net'];
            $gstTotal += $amounts['gst'];
            $grand += $amounts['line_total'];
        }

        $invoice->subtotal = round($subtotal, 2);
        $invoice->gst_amount = round($gstTotal, 2);
        $invoice->total_amount = round($grand, 2);
        $invoice->save();
    }

    /**
     * Mixed-rate invoices price each line as a cash total and carry their own rate.
     * GST 10% is inclusive; GST Free stores a zero rate so posting leaves the full amount on the P&L account.
     *
     * @param  array<string, mixed>  $line
     * @return array{0: float, 1: string}
     */
    private function resolveLineGst(array $line, float $gstRate, string $gstBasis): array
    {
        if ($gstBasis !== 'manual') {
            return [$gstRate, $gstBasis];
        }

        if (in_array($line['tax_code'] ?? null, ['gst', 'gst_income', 'gst_expense'], true)) {
            return [0.1, 'inclusive'];
        }

        return [0.0, 'none'];
    }

    /**
     * Explicit mixed-rate bucket. Plain "gst" stays null so older saves still follow the account.
     */
    private function resolveGstTreatment(array $line): ?string
    {
        return match ($line['tax_code'] ?? null) {
            'gst_income' => 'income',
            'gst_expense' => 'expense',
            default => null,
        };
    }

    private function ensureDefaultRentalIncomeAccount(): ChartOfAccount
    {
        $account = ChartOfAccount::firstOrCreate(
            ['account_code' => '4100'],
            [
                'account_name' => 'Rental Income',
                'account_type' => 'income',
                'account_category' => 'operating_income',
                'is_active' => true,
                'opening_balance' => 0,
                'current_balance' => 0,
            ]
        );

        if (! $account->is_active
            || $account->account_type !== 'income'
            || $account->account_name !== 'Rental Income') {
            $account->fill([
                'account_name' => 'Rental Income',
                'account_type' => 'income',
                'account_category' => 'operating_income',
                'is_active' => true,
            ]);
            $account->save();
        }

        return $account->refresh();
    }

    /**
     * @return array{net: float, gst: float, line_total: float}
     */
    private function calculateInvoiceLineAmounts(float $quantity, float $unitPrice, float $gstRate, string $gstBasis): array
    {
        if ($gstBasis === 'none' || $gstRate <= 0 || $gstBasis === 'manual') {
            $lineTotal = round($quantity * $unitPrice, 2);

            return [
                'net' => $lineTotal,
                'gst' => 0.0,
                'line_total' => $lineTotal,
            ];
        }

        if ($gstBasis === 'inclusive') {
            $lineTotal = round($quantity * $unitPrice, 2);
            $net = round($lineTotal / (1 + $gstRate), 2);
            $gst = round($lineTotal - $net, 2);

            return [
                'net' => $net,
                'gst' => $gst,
                'line_total' => $lineTotal,
            ];
        }

        $net = round($quantity * $unitPrice, 2);
        $gst = round($net * $gstRate, 2);
        $lineTotal = round($net + $gst, 2);

        return [
            'net' => $net,
            'gst' => $gst,
            'line_total' => $lineTotal,
        ];
    }

    /**
     * @return array{status: string, receivable: bool, overdue: bool, asset_id: ?int, lease_id: ?int, entity_id: ?int, q: string}
     */
    private function invoiceListFiltersFromRequest(Request $request): array
    {
        return [
            'status' => $request->string('status')->toString(),
            'receivable' => $request->boolean('receivable'),
            'overdue' => $request->boolean('overdue'),
            'asset_id' => $request->integer('asset_id') ?: null,
            'lease_id' => $request->integer('lease_id') ?: null,
            'entity_id' => $request->integer('entity_id') ?: null,
            'q' => trim($request->string('q')->toString()),
        ];
    }

    /**
     * @param  Builder<Invoice>  $query
     */
    private function applyInvoiceListSort(Builder $query, TableSort $tableSort): void
    {
        if ($tableSort->column === 'total') {
            $query->orderByRaw(Invoice::outstandingAmountSql().' '.$tableSort->order)
                ->orderByDesc('invoices.issue_date')
                ->orderByDesc('invoices.id');

            return;
        }

        $tableSort->applyToQuery($query, [
            'number' => 'invoice_number',
            'customer' => 'customer_name',
            'issue' => 'issue_date',
            'due' => 'due_date',
            'status' => 'status',
        ], 'issue');
    }

    /**
     * @param  array{status: string, receivable: bool, overdue: bool, asset_id: ?int, lease_id: ?int, entity_id: ?int, q: string}  $filters
     */
    private function applyInvoiceListFilters($query, array $filters): void
    {
        if ($filters['overdue']) {
            $query->overdueUnpaid();
        } elseif ($filters['receivable']) {
            $query->unpaidPosted();
        } elseif ($filters['status'] !== '' && array_key_exists($filters['status'], Invoice::$statuses)) {
            $query->where('invoices.status', $filters['status']);
        }

        if ($filters['asset_id']) {
            $query->where('invoices.asset_id', $filters['asset_id']);
        }

        if ($filters['lease_id']) {
            $query->where('invoices.lease_id', $filters['lease_id']);
        }

        if ($filters['entity_id']) {
            $query->where('invoices.business_entity_id', $filters['entity_id']);
        }

        if ($filters['q'] !== '') {
            $search = $filters['q'];
            $query->where(function ($inner) use ($search) {
                $inner->whereLike('invoices.invoice_number', '%'.$search.'%', caseSensitive: false)
                    ->orWhereLike('invoices.customer_name', '%'.$search.'%', caseSensitive: false)
                    ->orWhereHas('asset', fn ($asset) => $asset->whereLike('name', '%'.$search.'%', caseSensitive: false))
                    ->orWhereHas('businessEntity', fn ($entity) => $entity->whereLike('legal_name', '%'.$search.'%', caseSensitive: false));
            });
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceReturnQuery(Request $request): array
    {
        $query = [];
        foreach (['return_to', 'status', 'receivable', 'overdue', 'asset_id', 'lease_id', 'entity_id', 'q'] as $key) {
            $value = $request->query($key, $request->input($key));
            if ($value !== null && $value !== '') {
                $query[$key] = $value;
            }
        }

        return $query;
    }

    private function invoiceAllInvoicesUrl(Request $request, BusinessEntity $businessEntity): string
    {
        $query = $this->invoiceReturnQuery($request);
        $returnTo = $query['return_to'] ?? null;
        unset($query['return_to']);

        if ($returnTo === 'portfolio') {
            return route('invoices.index', $query);
        }

        unset($query['entity_id']);

        return route('business-entities.invoices.index', array_merge(
            ['business_entity' => $businessEntity],
            $query
        ));
    }

    private function invoiceLeaseEditUrl(BusinessEntity $businessEntity, Invoice $invoice): ?string
    {
        $invoice->loadMissing(['lease.asset']);
        $lease = $invoice->lease;
        $assetId = $lease?->asset_id ?? $invoice->asset_id;
        if (! $lease || ! $assetId) {
            return null;
        }

        return route('business-entities.assets.leases.edit', [$businessEntity, $assetId, $lease]);
    }

    private function authorizeInvoice(BusinessEntity $businessEntity, Invoice $invoice, bool $mutating = false): void
    {
        abort_unless((int) $invoice->business_entity_id === (int) $businessEntity->id, 404);

        if ($mutating) {
            $this->ensureAccountingMutationsAllowed($businessEntity);
        }
    }

    /**
     * Emailing an invoice stays available when the company is closed, the same way Download does.
     * Tenancy-only contacts remain blocked from accounting actions.
     */
    private function authorizeInvoiceEmail(BusinessEntity $businessEntity, Invoice $invoice): void
    {
        $this->authorize('update', $businessEntity);
        $this->authorizeInvoice($businessEntity, $invoice);

        if (! $businessEntity->isTenancyContactOnly()) {
            return;
        }

        $this->abortOperationalRestriction(
            403,
            'This action is not available for tenancy or property-manager contacts. Edit the company profile if this should be one of your operating entities.'
        );
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function invoiceAttachmentFileRules(): array
    {
        $arrayRules = DocumentUploadValidation::nullableFileArrayRules('attachments');
        $single = DocumentUploadValidation::rules('attachment');
        $attachmentRules = $single['attachment'] ?? ['file'];
        $attachmentRules = array_values(array_filter(
            $attachmentRules,
            static fn ($rule) => $rule !== 'required'
        ));
        array_unshift($attachmentRules, 'nullable');

        return array_merge($arrayRules, ['attachment' => $attachmentRules]);
    }

    private function syncInvoiceAttachment(Request $request, Invoice $invoice, BusinessEntity $businessEntity): void
    {
        foreach (array_filter(array_map('intval', (array) $request->input('remove_attachments', []))) as $documentId) {
            $this->documentUploadService->detachInvoiceDocumentById($invoice, $documentId);
        }

        if ($request->boolean('remove_attachment') && $invoice->document_id) {
            $this->documentUploadService->detachInvoiceDocumentById($invoice, (int) $invoice->document_id);
        }

        $files = $this->normalizedAttachmentUploads($request);

        if ($files === []) {
            return;
        }

        $asset = $invoice->asset_id ? Asset::query()->find($invoice->asset_id) : null;

        foreach ($files as $file) {
            $document = $this->documentUploadService->createInvoiceAttachmentDocumentFromUpload(
                $businessEntity,
                $asset,
                $file,
                (int) $invoice->id,
                $this->documentUploadService->sanitizeDisplayFileName($file->getClientOriginalName()),
            );
            $this->documentUploadService->linkDocumentToInvoice($invoice, $document);
        }
    }
}
