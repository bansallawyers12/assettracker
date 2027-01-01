<?php

namespace App\Http\Controllers;

// Import necessary models and classes
use App\Exceptions\LedgerLockedException;
use App\Http\Controllers\Concerns\EnsuresOperationalBusinessEntity;
use App\Mail\ContactEmail;
use App\Models\Asset;
use App\Models\BankAccount;
use App\Models\BankStatementEntry;
use App\Models\BusinessEntity;
use App\Models\BusinessEntityBankAccount;
use App\Models\ChartOfAccount;
use App\Models\Document;
use App\Models\EmailTemplate;
use App\Models\EntityPerson;
use App\Models\Invoice;
use App\Models\Note; // Added for date manipulation
use App\Models\Person; // Added for logging
use App\Models\Reminder; // Added for file storage
use App\Models\Transaction;
use App\Models\TransactionLine;
use App\Models\Vendor;
use App\Rules\UniqueAbnHash;
use App\Rules\UniqueAcnHash;
use App\Services\BankAccountAssetLinkService;
use App\Services\BankStatementMatchSuggester;
use App\Services\BusinessEntityDeletionService;
use App\Services\CompanyStoredFileResolver;
use App\Services\ComplianceYearService;
use App\Services\DashboardOverviewService;
use App\Services\DocumentUploadService;
use App\Services\FinancialReportService;
use App\Services\LedgerLockService;
use App\Services\LoanOffsetTransactionGuard;
use App\Services\TransactionPostingService;
use App\Support\ChartAccountTransactionTypeMapper;
use App\Support\DashboardTransactionFormLines;
use App\Support\FinancialYear;
use App\Support\OutgoingMailRecipients;
use App\Support\SecurityAuditLogger;
use App\Support\TableSort;
use App\Support\TransactionCashParts;
use App\Support\TransactionGstResolver;
use App\Support\TransactionListFilters;
use App\Support\TransactionPayerResolver; // Added for handling validation exceptions
use App\Support\WorkingEntityScope;
use Carbon\Carbon;
// Add this at the top with other use statements

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class BusinessEntityController extends Controller
{
    use EnsuresOperationalBusinessEntity;

    public function __construct(
        private DocumentUploadService $documentUploadService,
        private BankAccountAssetLinkService $bankAccountAssetLinkService,
        private LoanOffsetTransactionGuard $loanOffsetTransactionGuard
    ) {}

    /**
     * Validation rules for transaction invoice / payment uploads (KB max matches config/documents.php).
     *
     * @return array<string, string>
     */
    private function transactionReceiptUploadRules(bool $includeInvoiceField = true): array
    {
        $maxKb = max(1, (int) config('documents.max_kilobytes', 20480));
        $mimes = (string) config('documents.mimes', 'pdf,jpeg,png,jpg');
        $fileRule = "nullable|file|mimes:{$mimes}|max:{$maxKb}";
        $out = [
            'payment_document' => $fileRule,
            'payment_documents' => 'nullable|array',
            'payment_documents.*' => $fileRule,
            'remove_documents' => 'nullable|array',
            'remove_documents.*' => 'integer|exists:documents,id',
            'remove_payment_documents' => 'nullable|array',
            'remove_payment_documents.*' => 'integer|exists:documents,id',
        ];
        if ($includeInvoiceField) {
            $out['document'] = $fileRule;
            $out['documents'] = 'nullable|array';
            $out['documents.*'] = $fileRule;
        }

        return $out;
    }

    /**
     * Human-readable validation messages for transaction file fields (explicit limits + PHP ini hints).
     *
     * @return array<string, string>
     */
    private function transactionReceiptValidationMessages(): array
    {
        $maxKb = max(1, (int) config('documents.max_kilobytes', 20480));
        $maxMb = number_format($maxKb / 1024, 1);
        $uploadMax = ini_get('upload_max_filesize');
        $postMax = ini_get('post_max_size');

        return [
            'document.max' => "Invoice / bill is larger than the app limit ({$maxKb} KB, ~{$maxMb} MB from DOCUMENTS_MAX_KB / config documents.max_kilobytes). PHP upload_max_filesize is {$uploadMax} and post_max_size is {$postMax} — both must be at least as large as your file. Restart Apache/nginx after changing php.ini.",
            'payment_document.max' => "Payment receipt is larger than the app limit ({$maxKb} KB, ~{$maxMb} MB from DOCUMENTS_MAX_KB / config documents.max_kilobytes). PHP upload_max_filesize is {$uploadMax} and post_max_size is {$postMax} — both must be at least as large as your file. Restart Apache/nginx after changing php.ini.",
            'document.mimes' => 'Invoice / bill type is not allowed, or PHP could not detect the type. Allowed extensions match config documents.mimes (try PDF or a common image format).',
            'payment_document.mimes' => 'Payment receipt type is not allowed, or PHP could not detect the type. Allowed extensions match config documents.mimes (try PDF or a common image format).',
            'document.uploaded' => 'Invoice / bill did not upload successfully. See the detailed message on this field or check PHP upload_max_filesize / post_max_size.',
            'payment_document.uploaded' => 'Payment receipt did not upload successfully. See the detailed message on this field or check PHP upload_max_filesize / post_max_size.',
        ];
    }

    private static function iniSizeToBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return 0;
        }
        $unit = strtolower($value[strlen($value) - 1]);
        if (in_array($unit, ['g', 'm', 'k'], true)) {
            $num = (float) substr($value, 0, -1);
        } else {
            $num = (float) $value;
            $unit = 'b';
        }

        return (int) match ($unit) {
            'g' => $num * 1073741824,
            'm' => $num * 1048576,
            'k' => $num * 1024,
            default => $num,
        };
    }

    private static function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 1).' GB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1).' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 1).' KB';
        }

        return $bytes.' B';
    }

    /**
     * When the raw body is larger than post_max_size, PHP discards POST data — explain before generic "required" errors.
     */
    private function rejectOversizedMultipartRequest(Request $request): void
    {
        $ct = (string) $request->header('Content-Type', '');
        if (! str_contains($ct, 'multipart/form-data')) {
            return;
        }
        $len = (int) $request->header('Content-Length', 0);
        if ($len <= 0) {
            return;
        }
        $postMaxBytes = self::iniSizeToBytes((string) ini_get('post_max_size'));
        if ($postMaxBytes > 0 && $len > $postMaxBytes) {
            throw ValidationException::withMessages([
                'document' => 'This request is about '.self::formatBytes($len).' but PHP post_max_size is only '.ini_get('post_max_size').'. Increase post_max_size in php.ini (it must be larger than your largest upload; usually ≥ upload_max_filesize). Restart the web server.',
            ]);
        }
    }

    /**
     * If PHP dropped a large multipart body, $_POST / $_FILES are empty but Content-Length can still be set.
     */
    private function hintIfMultipartBodyLikelyDiscarded(Request $request): void
    {
        $ct = (string) $request->header('Content-Type', '');
        if (! str_contains($ct, 'multipart/form-data')) {
            return;
        }
        $len = (int) $request->header('Content-Length', 0);
        if ($len < 512 * 1024) {
            return;
        }
        if ($request->request->count() > 0 || $request->files->count() > 0) {
            return;
        }

        throw ValidationException::withMessages([
            'document' => 'No form data was received, but the browser reported a large upload (~'.self::formatBytes($len).'). This usually means the request exceeded PHP post_max_size ('.ini_get('post_max_size').'). Increase post_max_size and upload_max_filesize in php.ini and restart the web server.',
        ]);
    }

    private function assertPhpUploadSucceeded(Request $request, string $field, string $label): void
    {
        if (! $request->hasFile($field)) {
            return;
        }
        $file = $request->file($field);
        if ($file->isValid()) {
            return;
        }

        $iniUp = ini_get('upload_max_filesize');
        $postMax = ini_get('post_max_size');
        $code = $file->getError();
        $msg = match ($code) {
            UPLOAD_ERR_INI_SIZE => "The {$label} is larger than PHP upload_max_filesize (currently {$iniUp}). Increase upload_max_filesize in php.ini; post_max_size (currently {$postMax}) should be greater than or equal to that value. Restart the web server.",
            UPLOAD_ERR_FORM_SIZE => "The {$label} exceeded the HTML MAX_FILE_SIZE limit for this form.",
            UPLOAD_ERR_PARTIAL => "The {$label} was only partially uploaded. Try again with a stable connection.",
            UPLOAD_ERR_NO_FILE => "No file was received for the {$label}.",
            UPLOAD_ERR_NO_TMP_DIR => 'The server has no temporary folder for uploads (see upload_tmp_dir in php.ini).',
            UPLOAD_ERR_CANT_WRITE => 'The server could not write the uploaded file to disk.',
            UPLOAD_ERR_EXTENSION => 'A PHP extension blocked this file upload.',
            default => "The {$label} upload failed (PHP upload error code {$code}). Check upload_max_filesize ({$iniUp}) and post_max_size ({$postMax}).",
        };

        throw ValidationException::withMessages([$field => $msg]);
    }

    /**
     * @param  list<string>  $fileFields  e.g. ['document', 'payment_document']
     */
    private function prepareTransactionUploadValidation(Request $request, array $fileFields): void
    {
        $this->rejectOversizedMultipartRequest($request);
        $this->hintIfMultipartBodyLikelyDiscarded($request);
        foreach ($fileFields as $field) {
            $label = $field === 'payment_document' ? 'payment receipt' : 'invoice / bill file';
            if ($request->hasFile($field)) {
                $this->assertPhpUploadSucceeded($request, $field, $label);
            }

            $arrayField = match ($field) {
                'document' => 'documents',
                'payment_document' => 'payment_documents',
                default => null,
            };

            if ($arrayField !== null && $request->hasFile($arrayField)) {
                $files = $request->file($arrayField);
                if (! is_array($files)) {
                    $files = [$files];
                }
                foreach ($files as $index => $file) {
                    if (! $file instanceof UploadedFile) {
                        continue;
                    }
                    if ($file->isValid()) {
                        continue;
                    }
                    $this->assertPhpUploadSucceeded($request, $arrayField.'.'.$index, $label);
                }
            }
        }
    }

    /**
     * Display a listing of the business entities.
     *
     * @return View
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', BusinessEntity::class);

        $search = trim((string) $request->input('q', ''));
        $typeFilter = (string) $request->input('type', '');
        $tableSort = TableSort::resolve($request, ['name', 'type', 'officer', 'address'], 'name', 'asc');

        $allowedTypes = ['Sole Trader', 'Company', 'Trust', 'Partnership'];
        if ($typeFilter !== '' && ! in_array($typeFilter, $allowedTypes, true)) {
            $typeFilter = '';
        }

        $businessEntitiesQuery = BusinessEntity::query()
            ->operationalEntities()
            ->with([
                'directors.person',
                'trustees.person',
                'trustees.trusteeEntity',
            ]);

        if ($typeFilter !== '') {
            $businessEntitiesQuery->where('entity_type', $typeFilter);
        }

        $businessEntities = $businessEntitiesQuery->get();

        $tenancyContactEntities = BusinessEntity::query()
            ->where('exclude_from_financial_reports', true)
            ->whereNull('closed_date')
            ->when($typeFilter !== '', fn ($q) => $q->where('entity_type', $typeFilter))
            ->get();

        if ($search !== '') {
            $businessEntities = $this->filterEntitiesBySearch($businessEntities, $search);
            $tenancyContactEntities = $this->filterEntitiesBySearch($tenancyContactEntities, $search);
        }

        $businessEntities = $tableSort->sortCollection($businessEntities, function (BusinessEntity $entity, string $column) {
            return match ($column) {
                'type' => $entity->entity_type,
                'officer' => $entity->directorOrTrusteeDisplayNames()->first(),
                'address' => $entity->formattedRegisteredAddress(),
                default => $entity->legal_name,
            };
        });

        $tenancySort = TableSort::resolve($request, ['name', 'type'], in_array($tableSort->column, ['name', 'type'], true) ? $tableSort->column : 'name', $tableSort->order);
        $tenancyContactEntities = $tenancySort->sortCollection($tenancyContactEntities, function (BusinessEntity $entity, string $column) {
            return match ($column) {
                'type' => $entity->entity_type,
                default => $entity->legal_name,
            };
        });

        $entityTypeOptions = BusinessEntity::query()
            ->operationalEntities()
            ->select('entity_type')
            ->distinct()
            ->orderBy('entity_type')
            ->pluck('entity_type')
            ->merge(
                BusinessEntity::query()
                    ->where('exclude_from_financial_reports', true)
                    ->select('entity_type')
                    ->distinct()
                    ->pluck('entity_type')
            )
            ->unique()
            ->sort()
            ->values();

        $sortQuery = array_filter(['q' => $search, 'type' => $typeFilter]);

        return view('business-entities.index', compact(
            'businessEntities',
            'tenancyContactEntities',
            'search',
            'typeFilter',
            'tableSort',
            'tenancySort',
            'sortQuery',
            'entityTypeOptions',
        ));
    }

    public function closedIndex(Request $request): View
    {
        $this->authorize('viewAny', BusinessEntity::class);

        $tableSort = TableSort::resolve($request, ['name', 'type', 'closed_date', 'reason'], 'closed_date', 'desc');

        $businessEntities = BusinessEntity::query()
            ->closedEntities()
            ->get();

        $businessEntities = $tableSort->sortCollection($businessEntities, function (BusinessEntity $entity, string $column) {
            return match ($column) {
                'type' => $entity->entity_type,
                'closed_date' => $entity->closed_date?->format('Y-m-d') ?? '',
                'reason' => $entity->closed_reason,
                default => $entity->legal_name,
            };
        });

        return view('business-entities.closed-index', compact('businessEntities', 'tableSort'));
    }

    public function inactiveIndex(Request $request): View
    {
        $this->authorize('viewAny', BusinessEntity::class);

        $tableSort = TableSort::resolve($request, ['name', 'type'], 'name', 'asc');

        $businessEntities = $tableSort->sortCollection(
            BusinessEntity::query()->inactiveEntities()->get(),
            function (BusinessEntity $entity, string $column) {
                return match ($column) {
                    'type' => $entity->entity_type,
                    default => $entity->legal_name,
                };
            }
        );

        return view('business-entities.inactive-index', compact('businessEntities', 'tableSort'));
    }

    /**
     * @param  Collection<int, BusinessEntity>  $entities
     * @return Collection<int, BusinessEntity>
     */
    private function filterEntitiesBySearch($entities, string $search)
    {
        $needle = mb_strtolower($search);

        return $entities
            ->filter(function (BusinessEntity $entity) use ($needle) {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $entity->legal_name,
                    $entity->trading_name,
                    $entity->entity_type,
                    $entity->registered_address,
                    $entity->formattedRegisteredAddress(),
                    ...$entity->directorOrTrusteeDisplayNames()->all(),
                ])));

                return str_contains($haystack, $needle);
            })
            ->values();
    }

    /**
     * Show the form for creating a new business entity.
     *
     * @return View
     */
    public function create()
    {
        $this->authorize('create', BusinessEntity::class);

        $persons = Person::query()
            ->orderBy('id')
            ->get();

        $businessEntities = BusinessEntity::query()
            ->operationalEntities()
            ->where('entity_type', '!=', 'Trust')
            ->orderBy('legal_name')
            ->get();

        return view('business-entities.create', compact('persons', 'businessEntities'));
    }

    /**
     * @return array<string, mixed>
     */
    private function trustAttributesFromRequest(Request $request, bool $isTrust): array
    {
        if (! $isTrust) {
            return [
                'trust_type' => null,
                'trust_establishment_date' => null,
                'trust_deed_date' => null,
                'trust_deed_reference' => null,
                'trust_vesting_date' => null,
                'trust_vesting_conditions' => null,
                'appointor_person_id' => null,
                'appointor_entity_id' => null,
            ];
        }

        return [
            'trust_type' => $request->trust_type,
            'trust_establishment_date' => $request->trust_establishment_date,
            'trust_deed_date' => $request->trust_deed_date,
            'trust_deed_reference' => $request->trust_deed_reference,
            'trust_vesting_date' => $request->trust_vesting_date,
            'trust_vesting_conditions' => $request->trust_vesting_conditions,
            'appointor_person_id' => $request->appointor_type === 'person' ? $request->appointor_person_id : null,
            'appointor_entity_id' => $request->appointor_type === 'entity' ? $request->appointor_entity_id : null,
        ];
    }

    private function registrationDateFromRequest(Request $request, bool $isTrust): ?string
    {
        if ($isTrust || ! $request->has('registration_date')) {
            return null;
        }

        return $request->filled('registration_date') ? $request->input('registration_date') : null;
    }

    /**
     * @return list<string|ValidationRule>
     */
    private function asicRenewalDateValidationRules(): array
    {
        // Optional override for companies; defaults from registration_date when omitted.
        return [
            'nullable',
            'prohibited_unless:entity_type,Company',
            'date',
        ];
    }

    private function asicRenewalDateFromRequest(Request $request, ?BusinessEntity $entity = null): ?string
    {
        if ($request->entity_type !== 'Company') {
            return null;
        }

        $registrationDate = $request->filled('registration_date')
            ? $request->input('registration_date')
            : $entity?->registration_date?->format('Y-m-d');

        $previousRegistrationDate = $entity?->registration_date?->format('Y-m-d');

        // Create omits the field → default from registration.
        // Update with empty field → reset to registration.
        // Update with field omitted → keep existing anniversary (with sync if still defaulted).
        if (! $request->has('asic_renewal_date')) {
            return BusinessEntity::resolveAsicRenewalDate(
                $request->entity_type,
                $entity?->asic_renewal_date?->format('Y-m-d'),
                $registrationDate,
                $previousRegistrationDate,
            );
        }

        return BusinessEntity::resolveAsicRenewalDate(
            $request->entity_type,
            $request->filled('asic_renewal_date') ? $request->input('asic_renewal_date') : null,
            $registrationDate,
            $previousRegistrationDate,
        );
    }

    private function acnFromRequest(Request $request): ?string
    {
        if ($request->entity_type !== 'Company') {
            return null;
        }

        return $request->filled('acn') ? $request->input('acn') : null;
    }

    private function corporateKeyFromRequest(Request $request): ?string
    {
        if ($request->entity_type !== 'Company') {
            return null;
        }

        return $request->filled('corporate_key') ? $request->input('corporate_key') : null;
    }

    /**
     * Store a newly created business entity in storage.
     *
     * @return RedirectResponse
     */
    public function store(Request $request)
    {
        $this->authorize('create', BusinessEntity::class);

        // Validate the incoming request data
        $request->validate([
            'legal_name' => 'required|string|max:255',
            'trading_name' => 'nullable|string|max:255',
            'entity_type' => 'required|in:Sole Trader,Company,Trust,Partnership',
            'abn' => ['nullable', 'string', function ($attribute, $value, $fail) {
                if ($value !== null && $value !== '') {
                    $digits = preg_replace('/\D/', '', (string) $value);
                    if (strlen($digits) !== 11) {
                        $fail('The ABN must contain exactly 11 digits.');
                    }
                }
            }, new UniqueAbnHash],
            'acn' => ['nullable', 'prohibited_unless:entity_type,Company', 'string', function ($attribute, $value, $fail) {
                if ($value !== null && $value !== '') {
                    $digits = preg_replace('/\D/', '', (string) $value);
                    if (strlen($digits) !== 9) {
                        $fail('The ACN must contain exactly 9 digits.');
                    }
                }
            }, new UniqueAcnHash],
            'tfn' => 'nullable|string|max:9',
            'corporate_key' => 'nullable|prohibited_unless:entity_type,Company|string|max:255',
            'registered_address' => 'required|string',
            'registered_email' => 'required|email|max:255',
            'phone_number' => 'required|string|max:15',
            'registration_date' => 'nullable|prohibited_if:entity_type,Trust|required_if:entity_type,Company|date|before_or_equal:today',
            'asic_renewal_date' => $this->asicRenewalDateValidationRules(),
            'bas_reporting_frequency' => 'nullable|in:annual,quarterly,monthly',
            'uses_tax_agent' => 'nullable|boolean',
            'gst_registered' => 'nullable|boolean',
            'entity_tax_return_required' => 'nullable|boolean',

            // Trust-specific validation (nullable first so empty values skip date/rules when entity is not Trust)
            'trust_type' => 'nullable|required_if:entity_type,Trust|in:Discretionary,Unit,Fixed,Testamentary,Charitable',
            'trust_establishment_date' => 'nullable|required_if:entity_type,Trust|date|before_or_equal:today',
            'trust_deed_date' => 'nullable|required_if:entity_type,Trust|date|before_or_equal:today',
            'trust_deed_reference' => 'nullable|string|max:255',
            'trust_vesting_date' => 'nullable|date|after:trust_establishment_date',
            'trust_vesting_conditions' => 'nullable|string|max:1000',
            'appointor_type' => 'nullable|required_if:entity_type,Trust|in:person,entity',
            'appointor_person_id' => [
                'nullable',
                'required_if:appointor_type,person',
                Rule::exists('persons', 'id'),
            ],
            'appointor_entity_id' => [
                'nullable',
                'required_if:appointor_type,entity',
                BusinessEntity::ruleExistsOperationalAppointorCompany(),
            ],
            'exclude_from_financial_reports' => 'nullable|boolean',
        ], [
            'trust_type.required_if' => 'Trust type is required when entity type is Trust.',
            'trust_establishment_date.required_if' => 'Trust establishment date is required when entity type is Trust.',
            'trust_deed_date.required_if' => 'Trust deed date is required when entity type is Trust.',
            'appointor_type.required_if' => 'Appointor type is required when entity type is Trust.',
            'appointor_person_id.required_if' => 'Please select an appointor person.',
            'appointor_entity_id.required_if' => 'Please select an appointor entity.',
            'registration_date.required_if' => 'Registration date is required for companies (used as the ASIC annual review anniversary).',
            'asic_renewal_date.prohibited_unless' => 'ASIC renewal date can only be set for companies.',
            'acn.prohibited_unless' => 'ACN can only be set for companies.',
            'corporate_key.prohibited_unless' => 'Corporate key can only be set for companies.',
        ]);

        $isTrust = $request->entity_type === 'Trust';

        try {
            BusinessEntity::create([
                'legal_name' => $request->legal_name,
                'trading_name' => $request->trading_name,
                'entity_type' => $request->entity_type,
                ...$this->trustAttributesFromRequest($request, $isTrust),
                'abn' => $request->abn,
                'acn' => $this->acnFromRequest($request),
                'tfn' => $request->tfn, // Ensure proper encryption/security if stored
                'corporate_key' => $this->corporateKeyFromRequest($request),
                'registered_address' => $request->registered_address,
                'registered_email' => $request->registered_email,
                'phone_number' => $request->phone_number,
                'registration_date' => $this->registrationDateFromRequest($request, $isTrust),
                'asic_renewal_date' => $this->asicRenewalDateFromRequest($request),
                'bas_reporting_frequency' => $request->input('bas_reporting_frequency') ?: null,
                'uses_tax_agent' => $request->boolean('uses_tax_agent'),
                'gst_registered' => $request->has('gst_registered') ? $request->boolean('gst_registered') : true,
                'entity_tax_return_required' => $request->has('entity_tax_return_required')
                    ? $request->boolean('entity_tax_return_required')
                    : true,
                'user_id' => auth()->id(), // Associate with the logged-in user
                'status' => 'Active', // Default status
                'exclude_from_financial_reports' => $request->boolean('exclude_from_financial_reports'),
            ]);
        } catch (QueryException $e) {
            Log::error('BusinessEntity store failed', [
                'message' => $e->getMessage(),
                'user_id' => auth()->id(),
            ]);

            return redirect()->back()
                ->withInput()
                ->withErrors(['save' => 'Could not save the business entity. If ABN or ACN is already in use, use different values or edit the existing entity.']);
        }

        return redirect()->route('business-entities.index')->with('success', 'Business entity added successfully!');
    }

    /**
     * Display the specified business entity.
     *
     * @return View
     */
    public function show(BusinessEntity $businessEntity)
    {
        $this->authorize('view', $businessEntity);

        $businessEntity->load(['appointorPerson', 'appointorEntity', 'trustees.trusteeEntity']);

        $assets = $businessEntity->assets;
        $persons = $businessEntity->persons()->with(['person', 'trusteeEntity'])->get();
        $entityBankAccountLinks = $businessEntity->bankAccountLinksForDisplay();
        $entityBankAccountGroups = $this->entityBankAccountHolderGroups($businessEntity, $entityBankAccountLinks);
        $operatingAccountIds = $entityBankAccountLinks
            ->filter(fn (BusinessEntityBankAccount $link) => in_array($link->purpose, BankAccount::ENTITY_OPERATING_PURPOSES, true))
            ->pluck('bank_account_id')
            ->unique()
            ->values();
        $bankAccounts = BankAccount::query()
            ->whereIn('id', $operatingAccountIds)
            ->with([
                'bankStatementEntries.transaction',
                'entityPurposeLinks' => fn ($q) => $q->where('business_entity_id', $businessEntity->id),
            ])
            ->get();
        $portfolioBankAccounts = BankAccount::query()
            ->visibleInPortfolio()
            ->with([
                'businessEntity',
                'holderEntity',
                'holderPerson',
                'entityPurposeLinks' => fn ($q) => $q->where('business_entity_id', $businessEntity->id),
            ])
            ->orderBy('account_name')
            ->get();
        $transactions = $businessEntity->transactions()
            ->with([
                'bankStatementEntries',
                'asset',
                'relatedEntity',
                'paymentDocument',
                'vendor',
                'lines',
                'bankAccount.entityPurposeLinks' => fn ($q) => $q->where('business_entity_id', $businessEntity->id),
            ])
            ->orderBy('date', 'desc')
            ->get();
        $invoices = Invoice::where('business_entity_id', $businessEntity->id)
            ->with(['asset'])
            ->orderByDesc('issue_date')
            ->get();
        $documentCategories = $businessEntity->documentCategories()
            ->whereNull('asset_id')
            ->with(['documents' => fn ($q) => $q->with(['invoices', 'linkedTransactions', 'journalEntries', 'bankStatementEntries'])->orderBy('id')])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $notes = $businessEntity->notes()->where('is_reminder', false)->orderBy('created_at', 'desc')->get();

        // Get unmatched transactions for each bank account
        $unmatchedTransactions = [];
        foreach ($bankAccounts as $bankAccount) {
            $unmatchedTransactions[$bankAccount->id] = $businessEntity->transactions()
                ->whereDoesntHave('bankStatementEntries')
                ->get();
        }

        // Get contact lists for the business entity
        $contactLists = $businessEntity->contactLists()->paginate(10);

        return view('business-entities.show', compact(
            'businessEntity',
            'assets',
            'persons',
            'bankAccounts',
            'entityBankAccountLinks',
            'entityBankAccountGroups',
            'portfolioBankAccounts',
            'transactions',
            'invoices',
            'documentCategories',
            'notes',
            'unmatchedTransactions',
            'contactLists'
        ));
    }

    /**
     * Display the main dashboard.
     *
     * @return View
     */
    public function dashboard(Request $request, DashboardOverviewService $dashboardOverview, WorkingEntityScope $workingEntity)
    {
        $this->authorize('viewAny', BusinessEntity::class);

        $businessEntities = BusinessEntity::query()->operationalEntities()->get();
        $assets = Asset::query()
            ->whereIn('business_entity_id', $businessEntities->modelKeys())
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $opIds = $businessEntities->modelKeys();

        // Fetch Reminder records (overdue by calendar date, or due in the next 15 days)
        $reminders = Reminder::query()
            ->active()
            ->dueOverdueOrWithinDays(15)
            ->where(function ($q) use ($opIds) {
                $q->whereIn('business_entity_id', $opIds)
                    ->orWhereNull('business_entity_id');
            })
            ->with(['businessEntity', 'asset', 'user'])
            ->orderBy('next_due_date')
            ->get();

        // Fetch Note-based reminders
        $noteReminders = Note::where('is_reminder', true)
            ->where(function ($q) use ($opIds) {
                $q->whereIn('business_entity_id', $opIds)
                    ->orWhereNull('business_entity_id');
            })
            ->whereDate('reminder_date', '<=', now()->addDays(15))
            ->with(['businessEntity', 'asset', 'user'])
            ->orderBy('reminder_date')
            ->get()
            ->map(function ($note) {
                // Normalize Note to match Reminder structure
                return (object) [
                    'id' => $note->id,
                    'content' => $note->content,
                    'next_due_date' => $note->reminder_date,
                    'repeat_type' => $note->repeat_type,
                    'repeat_end_date' => $note->repeat_end_date,
                    'business_entity_id' => $note->business_entity_id,
                    'asset_id' => $note->asset_id,
                    'user_id' => $note->user_id,
                    'created_at' => $note->created_at,
                    'businessEntity' => $note->businessEntity,
                    'asset' => $note->asset,
                    'user' => $note->user,
                    'is_note' => true, // Flag to identify Note-based reminder
                ];
            });

        $transactionDueReminders = Transaction::query()
            ->whereIn('business_entity_id', $opIds)
            ->awaitingExpensePayment()
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<=', now()->addDays(15))
            ->with(['businessEntity.user', 'asset', 'vendor'])
            ->orderBy('due_date')
            ->get()
            ->map(function (Transaction $t) {
                $amt = number_format((float) $t->amount, 2);
                $desc = $t->description ?: 'Unpaid bill';
                $vendor = $t->vendor_display ? ' · '.$t->vendor_display : '';
                $content = 'Bill due: '.$desc.$vendor.' — $'.$amt;

                return (object) [
                    'content' => $content,
                    'next_due_date' => $t->due_date,
                    'repeat_type' => 'none',
                    'business_entity_id' => $t->business_entity_id,
                    'asset_id' => $t->asset_id,
                    'user' => $t->businessEntity?->user,
                    'businessEntity' => $t->businessEntity,
                    'asset' => $t->asset,
                    'is_note' => false,
                    'is_transaction' => true,
                    'transaction_id' => $t->id,
                ];
            });

        // Combine reminders, sort by due date ascending
        $allReminders = $reminders->concat($noteReminders)->concat($transactionDueReminders)->sortBy(function ($r) {
            return $r->next_due_date ? Carbon::parse($r->next_due_date)->timestamp : PHP_INT_MAX;
        })->values();

        $assetDueDateItems = Asset::upcomingDueDateRows(15, $opIds);

        $entityDueDates = collect();
        if ($businessEntities->isNotEmpty()) {
            $entityDueDates = EntityPerson::whereNotNull('asic_due_date')
                ->whereDate('asic_due_date', '<=', now()->addDays(15))
                ->whereIn('business_entity_id', $opIds)
                ->with('businessEntity')
                ->orderBy('asic_due_date')
                ->get();
        }

        // Next ASIC annual review within 15 days (anniversary rolled from asic_renewal_date)
        $asicRenewalDueDates = BusinessEntity::upcomingAsicRenewalRows(15);
        $companiesMissingAsicRenewalDate = BusinessEntity::companiesMissingAsicRenewalDate();

        $payerOptions = TransactionPayerResolver::payerOptions();
        $vendors = Vendor::orderedForSelect();

        $selectedEntityId = $workingEntity->idFromRequest($request, 'entity');
        $period = (string) $request->query('period', 'month');
        $overview = $dashboardOverview->build($businessEntities, $selectedEntityId, $period);

        return view('dashboard', array_merge(compact(
            'businessEntities',
            'assets',
            'allReminders',
            'assetDueDateItems',
            'entityDueDates',
            'asicRenewalDueDates',
            'companiesMissingAsicRenewalDate',
            'payerOptions',
            'vendors'
        ), $overview));
    }

    /**
     * Extract transaction information from an uploaded document using OpenAI.
     *
     * @return RedirectResponse
     */

    /**
     * Store one or more transactions for a business entity (Dashboard batch / single create).
     *
     * @return RedirectResponse
     */
    public function storeTransaction(Request $request, BusinessEntity $businessEntity)
    {
        $this->authorize('recordTransaction', $businessEntity);
        $this->ensureOperationalForAccounting($businessEntity);

        $this->normalizeDashboardTransactionLines($request);
        $this->normalizeOptionalTransactionAssetId($request);
        $this->normalizeBatchTransactionLineFields($request);
        $this->normalizeOptionalBankAccountId($request);

        $resolvedEntityId = $request->filled('business_entity_id')
            ? (int) $request->business_entity_id
            : (int) $businessEntity->id;

        $this->prepareTransactionUploadValidation($request, ['document', 'payment_document']);

        $typeRule = 'nullable|in:'.implode(',', array_keys(Transaction::allTypes()));

        $request->validate(array_merge([
            'business_entity_id' => ['nullable', BusinessEntity::ruleExistsOperational()],
            'date' => 'required|date',
            'asset_id' => [
                'nullable',
                'integer',
                Rule::exists('assets', 'id')->where(fn ($q) => $q->where('business_entity_id', $resolvedEntityId)),
            ],
            'document_name' => 'nullable|string|max:255',
            'payment_status' => 'required|in:'.implode(',', Transaction::paymentStatuses()),
            'due_date' => $this->transactionDueDateRules($request),
            'paid_at' => 'nullable|date',
            'payment_method' => 'nullable|in:'.implode(',', array_keys(Transaction::$paymentMethods)),
            'payment_channel' => 'nullable|in:'.implode(',', array_keys(Transaction::$paymentChannels)),
            'paid_by_select' => ['nullable', 'string', 'max:255'],
            'paid_by_other' => ['nullable', 'string', 'max:255'],
            'payment_document_name' => 'nullable|string|max:255',
            'subject_to_bas' => ['sometimes', 'boolean'],
            'is_flagged' => ['sometimes', 'boolean'],
            'comments' => ['nullable', 'string'],
            'lines' => 'required|array|min:1|max:20',
            'lines.*.amount' => 'required|numeric|gt:0',
            'lines.*.description' => 'nullable|string|max:255',
            'lines.*.vendor_id' => ['nullable', 'integer', Rule::exists('vendors', 'id')],
            'lines.*.invoice_number' => 'nullable|string|max:100',
            'lines.*.direction' => 'nullable|in:income,expense',
            'lines.*.chart_of_account_id' => [
                'nullable',
                'integer',
                Rule::exists('chart_of_accounts', 'id')->where(fn ($q) => $q->where('is_active', true)),
            ],
            'lines.*.transaction_type' => $typeRule,
            'lines.*.related_entity_id' => ['nullable', BusinessEntity::ruleExistsOperational()],
            'lines.*.gst_amount' => 'nullable|numeric|min:0',
            'lines.*.gst_basis' => 'nullable|in:'.implode(',', Transaction::$gstBasisValues),
        ], $this->transactionReceiptUploadRules(true)), $this->transactionReceiptValidationMessages());

        Log::info('Dashboard add transaction: validation passed, persisting', $this->storeTransactionRequestLogContext($request, $businessEntity));

        try {
            $targetEntity = $request->filled('business_entity_id')
                ? BusinessEntity::findOrFail($request->integer('business_entity_id'))
                : $businessEntity;

            $this->ensureOperationalForAccounting($targetEntity);
            $this->authorize('recordTransaction', $targetEntity);

            $lines = array_values($request->input('lines', []));
            $this->assertDashboardTransactionLinesValid($lines, $targetEntity);

            $resolvedLines = $this->resolveDashboardAllocationLines($lines);
            $netCash = $this->netCashFromResolvedAllocationLines($resolvedLines);
            if (abs($netCash) < 0.005) {
                throw ValidationException::withMessages([
                    'lines' => 'Net to bank cannot be zero. Adjust allocation amounts so income and expense do not cancel out.',
                ]);
            }

            $isSplit = count($resolvedLines) > 1;
            $representativeType = $isSplit
                ? Transaction::TYPE_SPLIT
                : (string) $resolvedLines[0]['transaction_type'];
            $request->merge(['transaction_type' => $isSplit
                ? $this->representativeTransactionTypeForBatch($resolvedLines)
                : $representativeType]);

            $asset = $request->filled('asset_id')
                ? Asset::query()->find($request->integer('asset_id'))
                : null;

            $paidBy = $this->validatedPaidBy($request);
            $bankAccountId = $this->resolveBankAccountIdForTransactionSave(
                $request,
                null,
                $targetEntity,
                requireWhenPaid: true
            );

            if ($bankAccountId !== null) {
                $bookingBankAccount = BankAccount::query()->find($bankAccountId);
                if ($bookingBankAccount) {
                    $assetIdForGuard = $request->filled('asset_id') ? $request->integer('asset_id') : null;
                    foreach ($resolvedLines as $index => $resolvedLine) {
                        try {
                            $this->loanOffsetTransactionGuard->assertAllowed(
                                $bookingBankAccount,
                                (string) $resolvedLine['transaction_type'],
                                $targetEntity,
                                null,
                                requireCounterpart: true,
                                assetId: $assetIdForGuard
                            );
                        } catch (ValidationException $e) {
                            $messages = $e->errors();
                            $remapped = [];
                            foreach ($messages as $key => $errs) {
                                $remapped["lines.{$index}.{$key}"] = $errs;
                            }
                            throw ValidationException::withMessages($remapped);
                        }
                    }
                }
            }

            $created = DB::transaction(function () use (
                $request,
                $targetEntity,
                $asset,
                $resolvedLines,
                $isSplit,
                $netCash,
                $paidBy,
                $bankAccountId
            ) {
                $receiptPath = null;
                $documentId = null;
                $prefillPath = $request->input('receipt_path');
                $headerDescription = $this->dashboardTransactionHeaderDescription($resolvedLines, $isSplit);
                $docLabel = $headerDescription !== ''
                    ? $headerDescription
                    : ($isSplit ? 'Split remittance ('.count($resolvedLines).' allocations)' : '');

                if (
                    $prefillPath
                    && $this->prefillReceiptPathAllowedForEntity($prefillPath, $targetEntity)
                    && Storage::disk('s3')->exists($prefillPath)
                ) {
                    $displayName = $this->documentUploadService->sanitizeDisplayFileName(
                        basename(str_replace('\\', '/', $prefillPath))
                    );
                    $labelBase = pathinfo($displayName, PATHINFO_FILENAME) ?: 'Receipt';
                    $desc = trim('Transaction receipt'.($docLabel !== '' ? ': '.$docLabel : ''));
                    $document = $this->documentUploadService->createTransactionReceiptFromExistingS3Path(
                        $targetEntity,
                        $asset,
                        $prefillPath,
                        $displayName,
                        $labelBase,
                        $desc !== '' ? $desc : null
                    );
                    $receiptPath = $document->path;
                    $documentId = $document->id;
                }

                $paymentDocumentId = null;

                $shared = [
                    'business_entity_id' => $targetEntity->id,
                    'asset_id' => $request->filled('asset_id') ? $request->integer('asset_id') : null,
                    'date' => $request->date,
                    'receipt_path' => $receiptPath,
                    'document_id' => $documentId,
                    'payment_status' => $request->payment_status ?? 'paid',
                    'due_date' => $request->due_date,
                    'paid_at' => $request->paid_at,
                    'payment_method' => $request->payment_method,
                    'payment_channel' => $this->resolvedPaymentChannel($request),
                    'paid_by' => $paidBy,
                    'bank_account_id' => $bankAccountId,
                    'payment_document_id' => $paymentDocumentId,
                    'subject_to_bas' => $request->boolean('subject_to_bas'),
                    'is_flagged' => $request->boolean('is_flagged'),
                    'comments' => $request->input('comments'),
                ];

                if (! $isSplit) {
                    $line = $resolvedLines[0];

                    return Transaction::create(array_merge($shared, [
                        'related_entity_id' => $line['related_entity_id'],
                        'amount' => $line['amount'],
                        'description' => $line['description'],
                        'vendor_id' => $line['vendor_id'],
                        'vendor_name' => $line['vendor_name'],
                        'invoice_number' => $line['invoice_number'],
                        'transaction_type' => $line['transaction_type'],
                        'chart_of_account_id' => $line['chart_of_account_id'],
                        'gst_amount' => $line['gst_amount'],
                        'gst_status' => $line['gst_status'],
                        'gst_basis' => $line['gst_basis'],
                    ]));
                }

                $headerAmount = round(abs($netCash), 2);

                $transaction = Transaction::withoutEvents(function () use (
                    $shared,
                    $headerAmount,
                    $headerDescription,
                    $resolvedLines
                ) {
                    $transaction = new Transaction(array_merge($shared, [
                        'related_entity_id' => null,
                        'amount' => $headerAmount,
                        'description' => $headerDescription !== ''
                            ? $headerDescription
                            : 'Split remittance ('.count($resolvedLines).' allocations)',
                        'vendor_id' => null,
                        'vendor_name' => null,
                        'invoice_number' => null,
                        'transaction_type' => Transaction::TYPE_SPLIT,
                        'chart_of_account_id' => null,
                        'gst_amount' => null,
                        'gst_status' => 'gst_free',
                        'gst_basis' => null,
                    ]));
                    // withoutEvents skips creating, which is what marks a new row for 2100.
                    $transaction->expense_gst_on_clearing = true;
                    $transaction->save();

                    foreach ($resolvedLines as $index => $line) {
                        TransactionLine::create([
                            'transaction_id' => $transaction->id,
                            'sort_order' => $index,
                            'transaction_type' => $line['transaction_type'],
                            'chart_of_account_id' => $line['chart_of_account_id'],
                            'amount' => $line['amount'],
                            'gst_basis' => $line['gst_basis'],
                            'gst_amount' => $line['gst_amount'],
                            'gst_status' => $line['gst_status'],
                            'description' => $line['description'],
                            'vendor_id' => $line['vendor_id'],
                            'vendor_name' => $line['vendor_name'],
                            'invoice_number' => $line['invoice_number'],
                            'related_entity_id' => $line['related_entity_id'],
                        ]);
                    }

                    return $transaction;
                });

                $transaction->load('lines');
                app(TransactionPostingService::class)->post($transaction);

                return $transaction;
            });

            if ($created->document_id) {
                $prefillDocument = Document::query()->find($created->document_id);
                if ($prefillDocument !== null) {
                    $this->documentUploadService->linkDocumentToTransaction($created, $prefillDocument, 'receipt');
                }
            }

            $this->syncTransactionReceiptUploads(
                $request,
                $created,
                $targetEntity,
                $asset,
                $created->description
            );
            $this->syncTransactionPaymentUploads(
                $request,
                $created,
                $targetEntity,
                $asset,
                $created->description
            );

            Log::info('Dashboard add transaction: saved', [
                'transaction_id' => $created->id,
                'is_split' => $isSplit,
                'line_count' => $isSplit ? count($resolvedLines) : 1,
                'amount' => $created->amount,
                'target_business_entity_id' => $targetEntity->id,
                'user_id' => auth()->id(),
            ]);

            $success = $isSplit
                ? ("Split transaction '".($created->description ?: 'saved')."' added with ".count($resolvedLines).' allocations.')
                : ("Transaction '".($created->description ?: 'saved')."' added successfully!");

            if ($bankAccountId) {
                return redirect()
                    ->route('bank-accounts.index')
                    ->with('success', $success)
                    ->with('open_bank_transactions_account_id', $bankAccountId);
            }

            return redirect()->route('dashboard')->with('success', $success);
        } catch (ValidationException $e) {
            throw $e;
        } catch (LedgerLockedException $e) {
            return redirect()
                ->route('dashboard')
                ->withInput()
                ->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            $context = $this->storeTransactionRequestLogContext($request, $businessEntity);
            if ($e instanceof QueryException) {
                $context['sql'] = $e->getSql();
                $context['bindings'] = $e->getBindings();
            }
            Log::error('Dashboard add transaction: failed', array_merge($context, [
                'exception_class' => $e::class,
                'exception_message' => $e->getMessage(),
                'exception_file' => $e->getFile(),
                'exception_line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]));

            return redirect()
                ->route('dashboard')
                ->withInput()
                ->with('error', 'Could not save this transaction. Please try again.');
        }
    }

    /**
     * Store a new transaction for a bank account.
     *
     * @return RedirectResponse
     */
    public function storeBankTransaction(Request $request, BusinessEntity $businessEntity, BankAccount $bankAccount)
    {
        $bookingEntity = $this->resolveBookingEntityForBankAccountTransaction($request, $bankAccount, $businessEntity);

        $this->authorize('update', $bookingEntity);

        $this->ensureOperationalForAccounting($bookingEntity);

        if (! $bankAccount->canUseForTransaction($bookingEntity)) {
            abort(403, 'Unauthorized');
        }

        $this->normalizeOptionalTransactionAssetId($request);
        $this->normalizeOptionalRelatedEntityId($request);
        $this->normalizeOptionalVendorId($request);
        $this->normalizeEmptyGstBasisRequest($request);

        $this->prepareTransactionUploadValidation($request, ['document', 'payment_document']);

        // Validate the transaction data
        $request->validate(array_merge([
            'business_entity_id' => ['nullable', BusinessEntity::ruleExistsOperational()],
            'date' => 'required|date',
            'amount' => 'required|numeric',
            'description' => 'nullable|string|max:255',
            'vendor_id' => ['nullable', 'integer', Rule::exists('vendors', 'id')],
            'invoice_number' => 'nullable|string|max:100',
            'transaction_type' => 'required|in:'.implode(',', array_keys(Transaction::allTypes())),
            'related_entity_id' => ['nullable', BusinessEntity::ruleExistsOperational()],
            'asset_id' => [
                'nullable',
                'integer',
                Rule::exists('assets', 'id')->where(fn ($q) => $q->where('business_entity_id', $bookingEntity->id)),
            ],
            'gst_amount' => 'nullable|numeric',
            'gst_basis' => 'nullable|in:'.implode(',', Transaction::$gstBasisValues),
            'document_name' => 'nullable|string|max:255',
            'payment_status' => 'required|in:'.implode(',', Transaction::paymentStatuses()),
            'due_date' => $this->transactionDueDateRules($request),
            'paid_at' => 'nullable|date',
            'payment_method' => 'nullable|in:'.implode(',', array_keys(Transaction::$paymentMethods)),
            'payment_channel' => 'nullable|in:'.implode(',', array_keys(Transaction::$paymentChannels)),
            'paid_by_select' => ['nullable', 'string', 'max:255'],
            'paid_by_other' => ['nullable', 'string', 'max:255'],
            'payment_document_name' => 'nullable|string|max:255',
            'counterpart_bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'subject_to_bas' => ['sometimes', 'boolean'],
            'is_flagged' => ['sometimes', 'boolean'],
            'comments' => ['nullable', 'string'],
        ], $this->transactionReceiptUploadRules(true)), $this->transactionReceiptValidationMessages());

        $this->validateTransactionGstBasis($request);

        $counterpartId = $request->filled('counterpart_bank_account_id')
            ? $request->integer('counterpart_bank_account_id')
            : null;
        $assetIdForGuard = $request->filled('asset_id') ? $request->integer('asset_id') : null;

        $this->loanOffsetTransactionGuard->assertAllowed(
            $bankAccount,
            (string) $request->transaction_type,
            $bookingEntity,
            $counterpartId,
            requireCounterpart: true,
            assetId: $assetIdForGuard
        );

        if (! Transaction::isAllowedOnBankAccount($bankAccount, (string) $request->transaction_type)) {
            throw ValidationException::withMessages([
                'transaction_type' => Transaction::bankAccountTypeRestrictionMessage($bankAccount),
            ]);
        }

        if (Transaction::isInternalTransfer((string) $request->transaction_type)) {
            $counterpartId = $counterpartId
                ?? $this->loanOffsetTransactionGuard->suggestCounterpartBankAccountId(
                    $bankAccount,
                    $bookingEntity,
                    $assetIdForGuard
                );
            $request->merge([
                'gst_basis' => null,
                'gst_amount' => null,
            ]);
        }

        $gstResolved = TransactionGstResolver::resolve(
            (float) $request->amount,
            $request->input('gst_basis') ?: null,
            $request->input('gst_amount'),
            Transaction::directionFromType((string) $request->transaction_type)
        );

        if (Transaction::isInternalTransfer((string) $request->transaction_type)) {
            $gstResolved = [
                'gst_amount' => null,
                'gst_status' => 'gst_free',
                'gst_basis' => null,
            ];
        }

        $asset = $request->filled('asset_id')
            ? Asset::query()->find($request->integer('asset_id'))
            : null;

        $paidBy = $this->validatedPaidBy($request);
        $vendorData = $this->resolveTransactionVendorData($request);
        $isInternalTransfer = Transaction::isInternalTransfer((string) $request->transaction_type);
        if (! $isInternalTransfer) {
            $counterpartId = null;
        }
        $transferGroupId = $isInternalTransfer
            ? (string) Str::uuid()
            : null;

        $transaction = DB::transaction(function () use ($request, $bookingEntity, $bankAccount, $asset, $gstResolved, $paidBy, $vendorData, $counterpartId, $transferGroupId) {
            $receiptPath = null;
            $documentId = null;
            $prefillPath = $request->input('receipt_path');

            if (
                $prefillPath
                && $this->prefillReceiptPathAllowedForEntity($prefillPath, $bookingEntity)
                && Storage::disk('s3')->exists($prefillPath)
            ) {
                $displayName = $this->documentUploadService->sanitizeDisplayFileName(
                    basename(str_replace('\\', '/', $prefillPath))
                );
                $labelBase = pathinfo($displayName, PATHINFO_FILENAME) ?: 'Receipt';
                $desc = trim('Transaction receipt'.($request->description ? ': '.$request->description : ''));
                $document = $this->documentUploadService->createTransactionReceiptFromExistingS3Path(
                    $bookingEntity,
                    $asset,
                    $prefillPath,
                    $displayName,
                    $labelBase,
                    $desc !== '' ? $desc : null
                );
                $receiptPath = $document->path;
                $documentId = $document->id;
            }

            $paymentDocumentId = null;

            return Transaction::create([
                'business_entity_id' => $bookingEntity->id,
                'asset_id' => $request->filled('asset_id') ? $request->integer('asset_id') : null,
                'related_entity_id' => $request->related_entity_id,
                'bank_account_id' => $bankAccount->id,
                'counterpart_bank_account_id' => $counterpartId,
                'transfer_group_id' => $transferGroupId,
                'date' => $request->date,
                'amount' => $request->amount,
                'description' => $request->description,
                'vendor_id' => $vendorData['vendor_id'],
                'vendor_name' => $vendorData['vendor_name'],
                'invoice_number' => $request->invoice_number,
                'transaction_type' => $request->transaction_type,
                'gst_amount' => $gstResolved['gst_amount'],
                'gst_status' => $gstResolved['gst_status'],
                'gst_basis' => $gstResolved['gst_basis'],
                'receipt_path' => $receiptPath,
                'document_id' => $documentId,
                'payment_status' => $request->payment_status ?? 'paid',
                'due_date' => $request->due_date,
                'paid_at' => $request->paid_at,
                'payment_method' => $request->payment_method,
                'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
                'paid_by' => $paidBy,
                'payment_document_id' => $paymentDocumentId,
                'subject_to_bas' => $request->boolean('subject_to_bas'),
                'is_flagged' => $request->boolean('is_flagged'),
                'comments' => $request->input('comments'),
            ]);
        });

        if ($transaction->document_id) {
            $prefillDocument = Document::query()->find($transaction->document_id);
            if ($prefillDocument !== null) {
                $this->documentUploadService->linkDocumentToTransaction($transaction, $prefillDocument, 'receipt');
            }
        }

        $this->syncTransactionReceiptUploads(
            $request,
            $transaction,
            $bookingEntity,
            $asset,
            $transaction->description
        );
        $this->syncTransactionPaymentUploads(
            $request,
            $transaction,
            $bookingEntity,
            $asset,
            $transaction->description
        );

        if ($request->input('return_to') === 'bank-account') {
            return redirect()
                ->route('bank-accounts.index')
                ->with('success', "Transaction '{$transaction->description}' added successfully!")
                ->with('open_bank_transactions_account_id', $bankAccount->id);
        }

        if ($request->input('return_to') === 'transactions-page') {
            return redirect()
                ->route('bank-accounts.transactions.page', array_filter([
                    'bankAccount' => $bankAccount,
                    'business_entity_id' => $request->filled('return_business_entity_id')
                        ? $request->integer('return_business_entity_id')
                        : null,
                ]))
                ->with('success', "Transaction '{$transaction->description}' added successfully!");
        }

        if ($request->input('return_to') === 'entity') {
            return redirect()
                ->route('business-entities.show', [
                    'business_entity' => $bookingEntity->id,
                    'open_bank_transactions' => $bankAccount->id,
                ])
                ->withFragment('tab_bank_accounts')
                ->with('success', "Transaction '{$transaction->description}' added successfully!");
        }

        return redirect()
            ->route('business-entities.show', [
                'business_entity' => $bookingEntity->id,
                'open_bank_transactions' => $bankAccount->id,
            ])
            ->withFragment('tab_bank_accounts')
            ->with('success', "Transaction '{$transaction->description}' added successfully!");
    }

    /**
     * Show the form for editing the specified transaction.
     *
     * @return View|RedirectResponse
     */
    public function editTransaction(BusinessEntity $businessEntity, Transaction $transaction)
    {
        $this->authorize('view', $businessEntity);

        $this->ensureOperationalForAccounting($businessEntity);

        // Authorization check: ensure the transaction belongs to the business entity
        if ($transaction->business_entity_id !== $businessEntity->id) {
            abort(403, 'Unauthorized action.');
        }

        $transaction->load(['asset', 'lines', 'bankStatementEntries', 'bankAccount', 'receiptDocument', 'paymentDocument', 'receiptDocuments', 'paymentDocuments']);

        $payerOptions = TransactionPayerResolver::payerOptions();
        $vendors = Vendor::orderedForSelect();
        $bankAccount = $transaction->bankAccount;
        $entityAssets = $businessEntity->assets()->orderBy('name')->get();

        $dashboardChartAccounts = ChartOfAccount::activeForSelect((int) $businessEntity->id)->map(fn ($account) => [
            'id' => $account->id,
            'code' => $account->account_code,
            'name' => $account->account_name,
            'direction' => ChartAccountTransactionTypeMapper::pickerDirection($account),
            'label' => $account->account_code.' — '.$account->account_name,
        ])->values();

        $dashboardRelatedEntitiesJson = BusinessEntity::operationalEntities()
            ->where('id', '!=', $businessEntity->id)
            ->orderBy('legal_name')
            ->get()
            ->map(fn ($e) => ['id' => $e->id, 'name' => $e->legal_name])
            ->values();

        $editLines = old('lines');
        if (! is_array($editLines) || count($editLines) === 0) {
            $editLines = DashboardTransactionFormLines::fromTransaction($transaction);
        } else {
            $editLines = array_values(array_map(function ($line) {
                $type = (string) ($line['transaction_type'] ?? '');
                $direction = $line['direction'] ?? null;
                if (! in_array($direction, ['income', 'expense'], true)) {
                    $direction = $type && array_key_exists($type, Transaction::$incomeTypes)
                        ? 'income'
                        : 'expense';
                }
                $gstBasis = $line['gst_basis'] ?? 'none';
                if ($gstBasis === '' || $gstBasis === null) {
                    $gstBasis = 'none';
                }

                return [
                    'direction' => $direction,
                    'amount' => $line['amount'] ?? '',
                    'description' => $line['description'] ?? '',
                    'vendor_id' => isset($line['vendor_id']) && $line['vendor_id'] !== null ? (string) $line['vendor_id'] : '',
                    'chart_of_account_id' => isset($line['chart_of_account_id']) && $line['chart_of_account_id'] !== null
                        ? (string) $line['chart_of_account_id']
                        : '',
                    'invoice_number' => $line['invoice_number'] ?? '',
                    'related_entity_id' => isset($line['related_entity_id']) && $line['related_entity_id'] !== null
                        ? (string) $line['related_entity_id']
                        : '',
                    'gst_basis' => $gstBasis,
                    'gst_amount' => $line['gst_amount'] ?? '',
                ];
            }, $editLines));
        }

        $dashboardTxnBatchConfig = [
            'initialLines' => $editLines,
            'chartAccounts' => $dashboardChartAccounts->all(),
            'vendors' => $vendors->map(fn ($v) => ['id' => $v->id, 'name' => $v->name])->values()->all(),
            'relatedEntities' => $dashboardRelatedEntitiesJson->all(),
            'maxLines' => 20,
            'directorLoanAccountCodes' => ['2500'],
            'lockLineAmount' => $transaction->isLinkedToBankStatement(),
            'submitLabel' => 'Update transaction',
        ];

        return view('business-entities.bank-accounts.transactions.edit', compact(
            'businessEntity',
            'transaction',
            'payerOptions',
            'vendors',
            'bankAccount',
            'entityAssets',
            'dashboardChartAccounts',
            'dashboardRelatedEntitiesJson',
            'dashboardTxnBatchConfig',
        ));
    }

    /**
     * Update the specified transaction in storage.
     *
     * @return RedirectResponse
     */
    public function updateTransaction(Request $request, BusinessEntity $businessEntity, Transaction $transaction)
    {
        $this->authorize('update', $businessEntity);

        $this->ensureOperationalForAccounting($businessEntity);

        // Authorization check
        if ($transaction->business_entity_id !== $businessEntity->id) {
            abort(403, 'Unauthorized action.');
        }

        $transaction->loadMissing(['lines', 'bankStatementEntries']);
        $isStatementEdit = $transaction->isLinkedToBankStatement();

        if ($isStatementEdit) {
            $this->mergePreservedFieldsForStatementEdit($request, $transaction);
        }

        $this->normalizeOptionalTransactionAssetId($request);
        $this->normalizeOptionalRelatedEntityId($request);
        $this->normalizeOptionalVendorId($request);
        $this->normalizeEmptyGstBasisRequest($request);
        $this->normalizeOptionalBankAccountId($request);
        $this->normalizeBatchTransactionLineFields($request);

        $isSplit = $transaction->isSplit();
        $resolvedDashboardLines = $this->resolvedDashboardLinesFromRequest($request, $businessEntity);

        if ($resolvedDashboardLines !== null && $isStatementEdit) {
            if ($isSplit) {
                $existingLines = $transaction->lines->sortBy('sort_order')->values();
                foreach ($resolvedDashboardLines as $index => $line) {
                    $existing = $existingLines->get($index);
                    if ($existing) {
                        $resolvedDashboardLines[$index]['amount'] = (float) $existing->amount;
                    }
                }
            } elseif (count($resolvedDashboardLines) === 1) {
                $resolvedDashboardLines[0]['amount'] = (float) $transaction->amount;
            }
        }

        if ($resolvedDashboardLines !== null && ! $isSplit && count($resolvedDashboardLines) === 1) {
            $line = $resolvedDashboardLines[0];
            $request->merge([
                'amount' => (string) $line['amount'],
                'description' => $line['description'],
                'vendor_id' => $line['vendor_id'],
                'invoice_number' => $line['invoice_number'],
                'transaction_type' => $line['transaction_type'],
                'related_entity_id' => $line['related_entity_id'],
                'gst_amount' => $line['gst_amount'],
                'gst_basis' => $line['gst_basis'],
                'chart_of_account_id' => $line['chart_of_account_id'],
            ]);
        }

        $this->prepareTransactionUploadValidation($request, ['document', 'payment_document']);

        $typeRule = $isSplit
            ? 'nullable|string'
            : 'required|in:'.implode(',', array_keys(Transaction::allTypes()));

        $data = $request->validate(array_merge([
            'date' => 'required|date',
            'amount' => 'required|numeric',
            'description' => 'nullable|string|max:255',
            'vendor_id' => ['nullable', 'integer', Rule::exists('vendors', 'id')],
            'invoice_number' => 'nullable|string|max:100',
            'transaction_type' => $typeRule,
            'related_entity_id' => ['nullable', BusinessEntity::ruleExistsOperational()],
            'asset_id' => [
                'nullable',
                'integer',
                Rule::exists('assets', 'id')->where(fn ($q) => $q->where('business_entity_id', $businessEntity->id)),
            ],
            'chart_of_account_id' => [
                'nullable',
                'integer',
                Rule::exists('chart_of_accounts', 'id')->where(fn ($q) => $q->where('is_active', true)),
            ],
            'lines' => 'sometimes|array|min:1|max:20',
            'lines.*.amount' => 'required_with:lines|numeric',
            'lines.*.description' => 'nullable|string|max:255',
            'lines.*.vendor_id' => ['nullable', 'integer', Rule::exists('vendors', 'id')],
            'lines.*.invoice_number' => 'nullable|string|max:100',
            'lines.*.direction' => 'nullable|in:income,expense',
            'lines.*.chart_of_account_id' => [
                'nullable',
                'integer',
                Rule::exists('chart_of_accounts', 'id')->where(fn ($q) => $q->where('is_active', true)),
            ],
            'lines.*.related_entity_id' => ['nullable', BusinessEntity::ruleExistsOperational()],
            'lines.*.gst_amount' => 'nullable|numeric|min:0',
            'lines.*.gst_basis' => 'nullable|in:'.implode(',', Transaction::$gstBasisValues),
            'gst_amount' => 'nullable|numeric',
            'gst_basis' => 'nullable|in:'.implode(',', Transaction::$gstBasisValues),
            'payment_status' => 'required|in:'.implode(',', Transaction::paymentStatuses()),
            'due_date' => $this->transactionDueDateRules($request),
            'paid_at' => 'nullable|date',
            'payment_method' => 'nullable|in:'.implode(',', array_keys(Transaction::$paymentMethods)),
            'payment_channel' => 'nullable|in:'.implode(',', array_keys(Transaction::$paymentChannels)),
            'paid_by_select' => ['nullable', 'string', 'max:255'],
            'paid_by_other' => ['nullable', 'string', 'max:255'],
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'counterpart_bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'document_name' => 'nullable|string|max:255',
            'payment_document_name' => 'nullable|string|max:255',
            'subject_to_bas' => ['sometimes', 'boolean'],
            'is_flagged' => ['sometimes', 'boolean'],
            'comments' => ['nullable', 'string'],
        ], $this->transactionReceiptUploadRules(true)), $this->transactionReceiptValidationMessages());

        if (! $isSplit) {
            $this->validateTransactionGstBasis($request);
        }

        if ($isStatementEdit) {
            $data['date'] = $transaction->date->toDateString();
            if (! $isSplit) {
                $data['amount'] = $transaction->amount;
            }
            $data['payment_status'] = $transaction->payment_status ?? 'paid';
            $data['payment_channel'] = $transaction->payment_channel;
            $data['paid_at'] = $transaction->paid_at?->toDateString();
            $data['payment_method'] = $transaction->payment_method;

            if (($data['gst_basis'] ?? null) === 'exclusive') {
                throw ValidationException::withMessages([
                    'gst_basis' => 'GST exclusive cannot be used while this line is matched to a bank statement. Use Inclusive or Manual (GST included in the bank amount), or Unmatch to change cash.',
                ]);
            }

            if ($resolvedDashboardLines !== null) {
                foreach ($resolvedDashboardLines as $index => $line) {
                    if (($line['gst_basis'] ?? null) === 'exclusive') {
                        throw ValidationException::withMessages([
                            "lines.{$index}.gst_basis" => 'GST exclusive cannot be used while this line is matched to a bank statement. Use Inclusive or Manual, or Unmatch to change cash.',
                        ]);
                    }
                }
            }
        }

        if ($isSplit) {
            // Split remittances keep header amount/type from allocations; payment/date/docs can change.
            if ($resolvedDashboardLines !== null && count($resolvedDashboardLines) > 0) {
                $netCash = $this->netCashFromResolvedAllocationLines($resolvedDashboardLines);
                if (! $isStatementEdit) {
                    $data['amount'] = round(abs($netCash), 2);
                } else {
                    $data['amount'] = $transaction->amount;
                }
                $headerDescription = $this->dashboardTransactionHeaderDescription($resolvedDashboardLines, true);
                if ($headerDescription !== '') {
                    $data['description'] = $headerDescription;
                }
            } else {
                $data['amount'] = $transaction->amount;
            }
            $data['transaction_type'] = Transaction::TYPE_SPLIT;
            $gstResolved = [
                'gst_amount' => null,
                'gst_status' => 'gst_free',
                'gst_basis' => null,
            ];
            $data['vendor_id'] = $transaction->vendor_id;
            $data['vendor_name'] = $transaction->vendor_name;
            $data['invoice_number'] = $transaction->invoice_number;
            $data['related_entity_id'] = $transaction->related_entity_id;
            $data['description'] = $request->filled('description')
                ? $data['description']
                : $transaction->description;
            $data['asset_id'] = $request->filled('asset_id') ? (int) $data['asset_id'] : null;
            $this->detachIncompatibleReceiptDocument($transaction, $data['asset_id']);
            $request->merge([
                'transaction_type' => $this->representativeTransactionTypeForBatch(
                    $transaction->lines->map(fn ($l) => ['transaction_type' => $l->transaction_type])->all()
                ),
            ]);
        } else {
            $bankAccountForGuard = $request->filled('bank_account_id')
                ? BankAccount::query()->find($request->integer('bank_account_id'))
                : $transaction->bankAccount;
            $counterpartId = $request->filled('counterpart_bank_account_id')
                ? (int) $data['counterpart_bank_account_id']
                : null;
            if (
                $isStatementEdit
                && $counterpartId === null
                && Transaction::isInternalTransfer((string) $data['transaction_type'])
                && $transaction->counterpart_bank_account_id
            ) {
                $counterpartId = (int) $transaction->counterpart_bank_account_id;
            }
            $assetIdForGuard = $request->filled('asset_id') ? (int) $data['asset_id'] : null;

            if ($bankAccountForGuard) {
                $this->loanOffsetTransactionGuard->assertAllowed(
                    $bankAccountForGuard,
                    (string) $data['transaction_type'],
                    $businessEntity,
                    $counterpartId,
                    requireCounterpart: ! $isStatementEdit,
                    assetId: $assetIdForGuard
                );

                if (! Transaction::isAllowedOnBankAccount(
                    $bankAccountForGuard,
                    (string) $data['transaction_type'],
                    (string) $transaction->transaction_type
                )) {
                    throw ValidationException::withMessages([
                        'transaction_type' => Transaction::bankAccountTypeRestrictionMessage($bankAccountForGuard),
                    ]);
                }
            }

            if (Transaction::isInternalTransfer((string) $data['transaction_type'])) {
                $counterpartId = $counterpartId
                    ?? ($bankAccountForGuard
                        ? $this->loanOffsetTransactionGuard->suggestCounterpartBankAccountId(
                            $bankAccountForGuard,
                            $businessEntity,
                            $assetIdForGuard
                        )
                        : null);
                $data['counterpart_bank_account_id'] = $counterpartId;
                $data['transfer_group_id'] = $transaction->transfer_group_id
                    ?: (string) Str::uuid();
                $data['gst_basis'] = null;
                $gstResolved = [
                    'gst_amount' => null,
                    'gst_status' => 'gst_free',
                    'gst_basis' => null,
                ];
            } else {
                $data['counterpart_bank_account_id'] = null;
                $data['transfer_group_id'] = null;
                $gstResolved = TransactionGstResolver::resolve(
                    (float) $data['amount'],
                    $data['gst_basis'] ?? null,
                    $request->input('gst_amount'),
                    Transaction::directionFromType((string) $data['transaction_type'])
                );
            }

            $data['asset_id'] = $request->filled('asset_id') ? (int) $data['asset_id'] : null;
            $data['related_entity_id'] = $request->filled('related_entity_id') ? (int) $data['related_entity_id'] : null;
            $vendorData = $this->resolveTransactionVendorData($request);
            $data['vendor_id'] = $vendorData['vendor_id'];
            $data['vendor_name'] = $vendorData['vendor_name'];
            $this->detachIncompatibleReceiptDocument($transaction, $data['asset_id']);
        }

        $asset = ! empty($data['asset_id']) ? Asset::query()->find($data['asset_id']) : null;

        $paidBy = $this->validatedPaidBy($request, requireWhenPaid: ! $isStatementEdit);
        $bankAccountId = $this->resolveBankAccountIdForTransactionSave(
            $request,
            $transaction,
            $businessEntity,
            requireWhenPaid: ! $isStatementEdit
        );

        if ($isStatementEdit) {
            $paidBy = $transaction->paid_by;
            $bankAccountId = $transaction->bank_account_id;
        }

        DB::transaction(function () use (
            $request,
            $transaction,
            $businessEntity,
            $asset,
            $data,
            $gstResolved,
            $paidBy,
            $bankAccountId,
            $isSplit,
            $resolvedDashboardLines
        ) {
            $transaction->update(array_merge(
                Arr::only($data, [
                    'date', 'amount', 'description', 'vendor_id', 'vendor_name', 'invoice_number', 'transaction_type',
                    'related_entity_id', 'asset_id', 'counterpart_bank_account_id', 'transfer_group_id',
                    'payment_status', 'due_date', 'paid_at', 'payment_method',
                    'payment_channel',
                    'document_id', 'receipt_path', 'payment_document_id',
                    'chart_of_account_id',
                    'subject_to_bas', 'is_flagged', 'comments',
                ]),
                [
                    'gst_amount' => $gstResolved['gst_amount'],
                    'gst_status' => $gstResolved['gst_status'],
                    'gst_basis' => $gstResolved['gst_basis'],
                    'paid_by' => $paidBy,
                    'bank_account_id' => $bankAccountId,
                    'subject_to_bas' => $request->boolean('subject_to_bas'),
                    'is_flagged' => $request->boolean('is_flagged'),
                    'comments' => $request->input('comments'),
                ]
            ));

            $ledgerChanged = $transaction->wasChanged(LedgerLockService::TRANSACTION_LEDGER_FIELDS);

            $this->syncTransactionReceiptUploads(
                $request,
                $transaction,
                $businessEntity,
                $asset,
                $transaction->description
            );
            $this->syncTransactionPaymentUploads(
                $request,
                $transaction,
                $businessEntity,
                $asset,
                $transaction->description
            );

            if ($isSplit && $resolvedDashboardLines !== null && count($resolvedDashboardLines) > 0) {
                $linesChanged = $this->splitAllocationLinesDiffer($transaction, $resolvedDashboardLines);

                if ($linesChanged || $ledgerChanged) {
                    if ($transaction->postsToLedger()) {
                        $locks = app(LedgerLockService::class);
                        $locks->assertTransactionUnpostAllowed($transaction);
                        $locks->assertTransactionPostingAllowed($transaction);
                    }

                    if ($linesChanged) {
                        $this->replaceTransactionLinesFromResolved($transaction, $resolvedDashboardLines);
                        $transaction->load('lines');
                    }

                    app(TransactionPostingService::class)->post($transaction);
                }
            }
        });

        $returnTo = $request->input('return_to');

        if ($returnTo === 'transactions-list') {
            return redirect()
                ->route('transactions.index', TransactionListFilters::returnParamsFromQuery($request->input('return_query')))
                ->with('success', 'Transaction updated successfully!');
        }

        $openBank = $returnTo === 'bank-account'
            ? ($bankAccountId ?: $transaction->bank_account_id)
            : null;

        return redirect()->route('business-entities.show', array_filter([
            'business_entity' => $businessEntity->id,
            'open_bank_transactions' => $openBank,
        ]))
            ->withFragment($openBank ? 'tab_bank_accounts' : 'tab_transactions')
            ->with('success', 'Transaction updated successfully!');
    }

    /**
     * Remove a transaction; optionally remove its linked receipt document.
     */
    public function destroyTransaction(Request $request, BusinessEntity $businessEntity, Transaction $transaction): RedirectResponse
    {
        $this->authorize('update', $businessEntity);

        if ((int) $transaction->business_entity_id !== (int) $businessEntity->id) {
            abort(403, 'Unauthorized action.');
        }

        $deleteLinkedDocument = $request->boolean('delete_linked_document');
        $document = $transaction->document_id
            ? Document::query()->find($transaction->document_id)
            : null;
        $paymentDocument = $transaction->payment_document_id
            ? Document::query()->find($transaction->payment_document_id)
            : null;

        $transaction->delete();

        if ($deleteLinkedDocument && $document) {
            if ($document->path && Storage::disk('s3')->exists($document->path)) {
                Storage::disk('s3')->delete($document->path);
            }
            $document->delete();
        }

        if ($deleteLinkedDocument && $paymentDocument) {
            if ($paymentDocument->path && Storage::disk('s3')->exists($paymentDocument->path)) {
                Storage::disk('s3')->delete($paymentDocument->path);
            }
            $paymentDocument->delete();
        }

        return redirect()->route('business-entities.show', $businessEntity->id)
            ->withFragment('tab_transactions')
            ->with('success', 'Transaction deleted.');
    }

    /**
     * Update the specified bank account transaction.
     *
     * @return RedirectResponse
     */
    public function updateBankTransaction(Request $request, BusinessEntity $businessEntity, BankAccount $bankAccount, Transaction $transaction)
    {
        $this->authorize('update', $businessEntity);

        $this->ensureOperationalForAccounting($businessEntity);

        // Authorization checks
        if ($transaction->business_entity_id !== $businessEntity->id || $transaction->bank_account_id !== $bankAccount->id) {
            abort(403, 'Unauthorized action.');
        }

        $this->normalizeOptionalTransactionAssetId($request);
        $this->normalizeOptionalRelatedEntityId($request);
        $this->normalizeOptionalVendorId($request);
        $this->normalizeEmptyGstBasisRequest($request);

        $this->prepareTransactionUploadValidation($request, ['payment_document']);

        $data = $request->validate(array_merge([
            'date' => 'required|date',
            'amount' => 'required|numeric',
            'description' => 'nullable|string|max:255',
            'vendor_id' => ['nullable', 'integer', Rule::exists('vendors', 'id')],
            'invoice_number' => 'nullable|string|max:100',
            'transaction_type' => 'required|in:'.implode(',', array_keys(Transaction::allTypes())),
            'related_entity_id' => ['nullable', BusinessEntity::ruleExistsOperational()],
            'asset_id' => [
                'nullable',
                'integer',
                Rule::exists('assets', 'id')->where(fn ($q) => $q->where('business_entity_id', $businessEntity->id)),
            ],
            'gst_amount' => 'nullable|numeric',
            'gst_basis' => 'nullable|in:'.implode(',', Transaction::$gstBasisValues),
            'payment_status' => 'required|in:'.implode(',', Transaction::paymentStatuses()),
            'due_date' => $this->transactionDueDateRules($request),
            'paid_at' => 'nullable|date',
            'payment_method' => 'nullable|in:'.implode(',', array_keys(Transaction::$paymentMethods)),
            'payment_channel' => 'nullable|in:'.implode(',', array_keys(Transaction::$paymentChannels)),
            'paid_by_select' => ['nullable', 'string', 'max:255'],
            'paid_by_other' => ['nullable', 'string', 'max:255'],
            'payment_document_name' => 'nullable|string|max:255',
            'counterpart_bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'subject_to_bas' => ['sometimes', 'boolean'],
            'is_flagged' => ['sometimes', 'boolean'],
            'comments' => ['nullable', 'string'],
        ], $this->transactionReceiptUploadRules(false)), $this->transactionReceiptValidationMessages());

        $this->validateTransactionGstBasis($request);

        $counterpartId = $request->filled('counterpart_bank_account_id')
            ? (int) $data['counterpart_bank_account_id']
            : null;
        $assetIdForGuard = $request->filled('asset_id') ? (int) $data['asset_id'] : null;

        $this->loanOffsetTransactionGuard->assertAllowed(
            $bankAccount,
            (string) $data['transaction_type'],
            $businessEntity,
            $counterpartId,
            requireCounterpart: true,
            assetId: $assetIdForGuard
        );

        if (Transaction::isInternalTransfer((string) $data['transaction_type'])) {
            $counterpartId = $counterpartId
                ?? $this->loanOffsetTransactionGuard->suggestCounterpartBankAccountId(
                    $bankAccount,
                    $businessEntity,
                    $assetIdForGuard
                );
            $data['gst_basis'] = null;
        }

        $gstResolved = TransactionGstResolver::resolve(
            (float) $data['amount'],
            $data['gst_basis'] ?? null,
            $request->input('gst_amount'),
            Transaction::directionFromType((string) $data['transaction_type'])
        );

        if (Transaction::isInternalTransfer((string) $data['transaction_type'])) {
            $gstResolved = [
                'gst_amount' => null,
                'gst_status' => 'gst_free',
                'gst_basis' => null,
            ];
        }

        $data['asset_id'] = $request->filled('asset_id') ? (int) $data['asset_id'] : null;
        $data['related_entity_id'] = $request->filled('related_entity_id') ? (int) $data['related_entity_id'] : null;
        $data['counterpart_bank_account_id'] = $counterpartId;
        if (Transaction::isInternalTransfer((string) $data['transaction_type']) && empty($transaction->transfer_group_id)) {
            $data['transfer_group_id'] = (string) Str::uuid();
        } elseif (! Transaction::isInternalTransfer((string) $data['transaction_type'])) {
            $data['counterpart_bank_account_id'] = null;
            $data['transfer_group_id'] = null;
        }
        $vendorData = $this->resolveTransactionVendorData($request);
        $data['vendor_id'] = $vendorData['vendor_id'];
        $data['vendor_name'] = $vendorData['vendor_name'];

        $this->detachIncompatibleReceiptDocument($transaction, $data['asset_id']);

        $asset = $data['asset_id'] ? Asset::query()->find($data['asset_id']) : null;

        if ($request->hasFile('payment_document')) {
            $payFile = $request->file('payment_document');
            $payDisplayName = $this->buildReceiptUploadDisplayName($request, $payFile, 'payment_document_name');
            $payLabelBase = $this->transactionUploadChecklistLabel($request, $payFile, 'payment_document_name', 'Payment Receipt');
            $payDesc = trim('Payment receipt'.($request->description ? ': '.$request->description : ''));
            $payDocument = $this->documentUploadService->createTransactionReceiptDocumentFromUpload(
                $businessEntity,
                $asset,
                $payFile,
                $payDisplayName,
                $payLabelBase ?: 'Payment Receipt',
                $payDesc !== '' ? $payDesc : null
            );
            $data['payment_document_id'] = $payDocument->id;
        }

        $paidBy = $this->validatedPaidBy($request);

        $transaction->update(array_merge(
            Arr::only($data, [
                'date', 'amount', 'description', 'vendor_id', 'vendor_name', 'invoice_number', 'transaction_type',
                'related_entity_id', 'asset_id', 'counterpart_bank_account_id', 'transfer_group_id',
                'payment_status', 'due_date', 'paid_at', 'payment_method',
                'payment_channel',
                'payment_document_id',
                'subject_to_bas', 'is_flagged', 'comments',
            ]),
            [
                'gst_amount' => $gstResolved['gst_amount'],
                'gst_status' => $gstResolved['gst_status'],
                'gst_basis' => $gstResolved['gst_basis'],
                'paid_by' => $paidBy,
                'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
                'subject_to_bas' => $request->boolean('subject_to_bas'),
                'is_flagged' => $request->boolean('is_flagged'),
                'comments' => $request->input('comments'),
            ]
        ));

        return redirect()
            ->route('business-entities.show', [
                'business_entity' => $businessEntity->id,
                'open_bank_transactions' => $bankAccount->id,
            ])
            ->withFragment('tab_bank_accounts')
            ->with('success', 'Transaction updated successfully!');
    }

    /**
     * Match a transaction to a bank statement entry.
     *
     * @return RedirectResponse
     */
    public function matchTransaction(Request $request, BusinessEntity $businessEntity, Transaction $transaction)
    {
        $this->authorize('update', $businessEntity);

        $this->ensureOperationalForAccounting($businessEntity);

        // Authorization check
        if ($transaction->business_entity_id !== $businessEntity->id) {
            abort(403, 'Unauthorized action.');
        }

        // Validate the bank statement entry ID
        $request->validate([
            'bank_statement_entry_id' => 'required|exists:bank_statement_entries,id',
        ]);

        // Find the bank statement entry
        $entry = BankStatementEntry::with('bankAccount')->findOrFail($request->bank_statement_entry_id);

        // Further authorization: ensure the bank statement entry belongs to the same business entity
        if (! $entry->bankAccount || ! $entry->bankAccount->canUseForBankImport($businessEntity)) {
            abort(403, 'Bank statement entry does not belong to this business entity.');
        }

        // Update the bank statement entry to link it to the transaction
        $entry->update(['transaction_id' => $transaction->id]);
        // Optionally, update the transaction's bank_account_id if it's null
        if (is_null($transaction->bank_account_id)) {
            $transaction->update([
                'bank_account_id' => $entry->bank_account_id,
                'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
            ]);
        }

        // Redirect back to the entity show page (likely to the bank accounts tab)
        return $this->redirectToBusinessEntityShow($businessEntity, $entry->bank_account_id, 'tab_bank_accounts')
            ->with('success', 'Transaction matched successfully!');
    }

    /**
     * Get bank accounts for a specific business entity (useful for AJAX calls).
     *
     * @return JsonResponse
     */
    public function getBankAccounts(Request $request, BusinessEntity $businessEntity)
    {
        $this->authorize('view', $businessEntity);

        if ($businessEntity->isTenancyContactOnly()) {
            return response()->json([]);
        }

        $purpose = $request->query('purpose');

        if ($purpose && ! in_array($purpose, BankAccount::PURPOSES, true)) {
            return response()->json([], 422);
        }

        $forTransaction = $request->boolean('for_transaction');

        $query = BankAccount::query()
            ->select('id', 'account_name', 'bank_name', 'bsb', 'account_number', 'account_purpose', 'business_entity_id', 'user_id');

        if ($purpose === BankAccount::PURPOSE_LOAN || $purpose === BankAccount::PURPOSE_LOAN_REPAYMENT) {
            $query->forLoanAssetLinkPicker($businessEntity);
        } else {
            $accountIds = BusinessEntityBankAccount::query()
                ->where('business_entity_id', $businessEntity->id)
                ->when($purpose, fn ($q) => $q->where('purpose', $purpose))
                ->pluck('bank_account_id');

            $query->where(function ($q) use ($businessEntity, $purpose, $accountIds) {
                if ($accountIds->isNotEmpty()) {
                    $q->whereIn('id', $accountIds);
                }

                $q->orWhere(function ($inner) use ($businessEntity, $purpose) {
                    $inner->where('business_entity_id', $businessEntity->id);

                    if ($purpose) {
                        $inner->where('account_purpose', $purpose);
                    } else {
                        $inner->whereIn('account_purpose', BankAccount::ENTITY_PURPOSES);
                    }
                });
            });
        }

        $accounts = $query->orderBy('account_name')->get();

        if ($forTransaction) {
            $accounts = $accounts
                ->filter(fn (BankAccount $account) => $account->canUseForTransaction($businessEntity))
                ->values();
        }

        return response()->json(
            $accounts->map(fn (BankAccount $account) => [
                'id' => $account->id,
                'account_name' => $account->account_name,
                'bank_name' => $account->bank_name,
                'bsb' => BankAccount::formatBsb($account->bsb),
                'account_purpose' => $account->account_purpose,
                'label' => $forTransaction ? $account->transactionAccountLabel() : $account->displayLabel(),
            ])
        );
    }

    /**
     * Store a new note for a business entity.
     *
     * @return RedirectResponse
     */
    public function storeNote(Request $request, BusinessEntity $businessEntity)
    {
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);

        // Validate note content and reminder details
        try {
            $validated = $request->validate([
                'content' => 'required|string|max:1000', // Max length for note content
                'is_reminder' => 'boolean', // Ensure it's treated as boolean
                'reminder_date' => 'nullable|required_if:is_reminder,1|date|after_or_equal:today', // Required only if it's a reminder
            ], [
                // Custom error messages for clarity
                'reminder_date.required_if' => 'The reminder date is required when setting a note as a reminder.',
                'reminder_date.date' => 'The reminder date must be a valid date.',
                'reminder_date.after_or_equal' => 'The reminder date must be today or a future date.',
            ]);
        } catch (ValidationException $e) {
            Log::error('Note validation failed: ', $e->errors());

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => false,
                    'message' => collect($e->errors())->flatten()->first(),
                    'errors' => $e->errors(),
                ], 422);
            }

            return redirect()->back()->withErrors($e->errors())->withInput();
        }

        $isReminder = $request->boolean('is_reminder'); // Use boolean() helper

        // Prepare data for note creation
        $noteData = [
            'content' => $request->content,
            'business_entity_id' => $businessEntity->id,
            'user_id' => auth()->id(), // Associate with logged-in user
            'is_reminder' => $isReminder,
            'reminder_date' => $isReminder ? $request->reminder_date : null, // Set date only if it's a reminder
        ];

        // Create the note
        try {
            $note = Note::create($noteData);
        } catch (\Exception $e) {
            Log::error('Failed to save note: '.$e->getMessage());

            return redirect()->back()->with('error', 'Failed to save note. Please try again.')->withInput();
        }

        // Redirect back with success message
        if ($request->expectsJson()) {
            $note->load('user');

            return response()->json([
                'status' => true,
                'message' => 'Note added successfully.',
                'list_html' => view('business-entities.partials.notes.list', [
                    'businessEntity' => $businessEntity,
                    'notes' => $businessEntity->notes()->where('is_reminder', false)->orderByDesc('created_at')->get(),
                ])->render(),
            ]);
        }

        return redirect()->back()->withFragment('tab_notes')->with('success', 'Note added successfully!');
    }

    /**
     * Show the form for editing the specified business entity.
     *
     * @return View
     */
    public function edit(BusinessEntity $businessEntity)
    {
        $this->authorize('update', $businessEntity);

        $persons = Person::query()->orderBy('id')->get();

        $businessEntities = BusinessEntity::query()
            ->operationalEntities()
            ->where('entity_type', '!=', 'Trust')
            ->orderBy('legal_name')
            ->get();

        return view('business-entities.edit', compact('businessEntity', 'persons', 'businessEntities'));
    }

    /**
     * Update the specified business entity in storage.
     *
     * @return RedirectResponse
     */
    public function update(Request $request, BusinessEntity $businessEntity)
    {
        $this->authorize('update', $businessEntity);

        // Validate the incoming request data, ensuring uniqueness checks ignore the current entity
        $request->validate([
            'legal_name' => 'required|string|max:255',
            'trading_name' => 'nullable|string|max:255',
            'entity_type' => 'required|in:Sole Trader,Company,Trust,Partnership',
            'abn' => ['nullable', 'string', function ($attribute, $value, $fail) {
                if ($value !== null && $value !== '') {
                    $digits = preg_replace('/\D/', '', (string) $value);
                    if (strlen($digits) !== 11) {
                        $fail('The ABN must contain exactly 11 digits.');
                    }
                }
            }, new UniqueAbnHash($businessEntity->id)],
            'acn' => ['nullable', 'prohibited_unless:entity_type,Company', 'string', function ($attribute, $value, $fail) {
                if ($value !== null && $value !== '') {
                    $digits = preg_replace('/\D/', '', (string) $value);
                    if (strlen($digits) !== 9) {
                        $fail('The ACN must contain exactly 9 digits.');
                    }
                }
            }, new UniqueAcnHash($businessEntity->id)],
            'tfn' => 'nullable|string|max:9',
            'corporate_key' => 'nullable|prohibited_unless:entity_type,Company|string|max:255',
            'registered_address' => 'required|string',
            'registered_email' => 'required|email|max:255',
            'phone_number' => 'required|string|max:15',
            'registration_date' => 'nullable|prohibited_if:entity_type,Trust|required_if:entity_type,Company|date|before_or_equal:today',
            'asic_renewal_date' => $this->asicRenewalDateValidationRules(),
            'status' => 'required|in:Active,Inactive,Deregistered',
            'exclude_from_financial_reports' => 'nullable|boolean',
            'bas_reporting_frequency' => 'nullable|in:annual,quarterly,monthly',
            'uses_tax_agent' => 'nullable|boolean',
            'gst_registered' => 'nullable|boolean',
            'entity_tax_return_required' => 'nullable|boolean',
            'trust_type' => 'nullable|required_if:entity_type,Trust|in:Discretionary,Unit,Fixed,Testamentary,Charitable',
            'trust_establishment_date' => 'nullable|required_if:entity_type,Trust|date|before_or_equal:today',
            'trust_deed_date' => 'nullable|required_if:entity_type,Trust|date|before_or_equal:today',
            'trust_deed_reference' => 'nullable|string|max:255',
            'trust_vesting_date' => 'nullable|date|after:trust_establishment_date',
            'trust_vesting_conditions' => 'nullable|string|max:1000',
            'appointor_type' => 'nullable|required_if:entity_type,Trust|in:person,entity',
            'appointor_person_id' => [
                'nullable',
                'required_if:appointor_type,person',
                Rule::exists('persons', 'id'),
            ],
            'appointor_entity_id' => [
                'nullable',
                'required_if:appointor_type,entity',
                BusinessEntity::ruleExistsOperationalAppointorCompany(),
            ],
        ], [
            'trust_type.required_if' => 'Trust type is required when entity type is Trust.',
            'trust_establishment_date.required_if' => 'Trust establishment date is required when entity type is Trust.',
            'trust_deed_date.required_if' => 'Trust deed date is required when entity type is Trust.',
            'appointor_type.required_if' => 'Appointor type is required when entity type is Trust.',
            'appointor_person_id.required_if' => 'Please select an appointor person.',
            'appointor_entity_id.required_if' => 'Please select an appointor entity.',
            'registration_date.required_if' => 'Registration date is required for companies (used as the ASIC annual review anniversary).',
            'asic_renewal_date.prohibited_unless' => 'ASIC renewal date can only be set for companies.',
            'acn.prohibited_unless' => 'ACN can only be set for companies.',
            'corporate_key.prohibited_unless' => 'Corporate key can only be set for companies.',
        ]);

        $isTrust = $request->entity_type === 'Trust';

        // Update the business entity with validated data
        $payload = [
            'legal_name' => $request->legal_name,
            'trading_name' => $request->trading_name,
            'entity_type' => $request->entity_type,
            ...$this->trustAttributesFromRequest($request, $isTrust),
            'abn' => $request->abn,
            'registered_address' => $request->registered_address,
            'registered_email' => $request->registered_email,
            'phone_number' => $request->phone_number,
            'status' => $request->status, // Update status
        ];

        if ($businessEntity->isClosed()) {
            if ($request->status === 'Active') {
                $payload['closed_date'] = null;
                $payload['closed_reason'] = null;
            } else {
                $this->ensureNotClosed($businessEntity);
            }
        }

        if ($request->has('tfn')) {
            $payload['tfn'] = $request->tfn;
        }

        if ($request->has('exclude_from_financial_reports')) {
            $payload['exclude_from_financial_reports'] = $request->boolean('exclude_from_financial_reports');
        }

        // Company-only fields: clear when not a company. On company updates, only touch
        // fields present in the request so the profile workspace form does not wipe them.
        if ($request->entity_type !== 'Company') {
            $payload['acn'] = null;
            $payload['corporate_key'] = null;
            $payload['asic_renewal_date'] = null;
        } else {
            $payload['asic_renewal_date'] = $this->asicRenewalDateFromRequest($request, $businessEntity);
            if ($request->has('acn')) {
                $payload['acn'] = $this->acnFromRequest($request);
            }
            if ($request->has('corporate_key')) {
                $payload['corporate_key'] = $this->corporateKeyFromRequest($request);
            }
        }

        if ($isTrust) {
            $payload['registration_date'] = null;
        } elseif ($request->has('registration_date')) {
            $payload['registration_date'] = $this->registrationDateFromRequest($request, false);
        }

        // Profile workspace form omits these; only persist when the compliance section is submitted.
        $shouldSyncBasSlots = false;
        if ($request->has('bas_reporting_frequency')) {
            $previousBasFrequency = $businessEntity->bas_reporting_frequency;
            $previousGstRegistered = $businessEntity->gst_registered;

            $payload['bas_reporting_frequency'] = $request->input('bas_reporting_frequency') ?: null;
            $payload['uses_tax_agent'] = $request->boolean('uses_tax_agent');
            $payload['gst_registered'] = $request->boolean('gst_registered');
            $payload['entity_tax_return_required'] = $request->boolean('entity_tax_return_required');

            $shouldSyncBasSlots = true;
        }

        $businessEntity->update($payload);

        if ($shouldSyncBasSlots) {
            $businessEntity->refresh();
            if (
                $businessEntity->bas_reporting_frequency !== $previousBasFrequency
                || $businessEntity->gst_registered !== $previousGstRegistered
            ) {
                app(ComplianceYearService::class)->syncBasSlotsForEntity($businessEntity);
            }
        }
        if ($request->expectsJson() || $request->wantsJson()) {
            $businessEntity->refresh();
            $businessEntity->load(['appointorPerson', 'appointorEntity', 'trustees.trusteeEntity']);

            return response()->json([
                'status' => true,
                'message' => 'Business entity updated successfully.',
                'sidebar_html' => view('business-entities.partials.entity-details-sidebar', [
                    'businessEntity' => $businessEntity,
                ])->render(),
                'closed_banner_html' => view('business-entities.partials.closed-entity-banner', [
                    'businessEntity' => $businessEntity,
                ])->render(),
                'tenancy_banner_html' => view('business-entities.partials.tenancy-contact-banner', [
                    'businessEntity' => $businessEntity,
                ])->render(),
                'entity' => [
                    'legal_name' => $businessEntity->legal_name,
                    'entity_type' => $businessEntity->entity_type,
                    'trading_name' => $businessEntity->trading_name,
                    'is_closed' => $businessEntity->isClosed(),
                    'is_tenancy_contact_only' => $businessEntity->isTenancyContactOnly(),
                ],
            ]);
        }

        // Redirect to the show page for the updated entity with success message
        return redirect()->route('business-entities.show', $businessEntity->id)->with('success', 'Business entity updated successfully!');
    }

    public function close(Request $request, BusinessEntity $businessEntity): RedirectResponse
    {
        $this->authorize('update', $businessEntity);

        if ($businessEntity->isClosed()) {
            return redirect()
                ->route('business-entities.show', $businessEntity)
                ->with('error', 'This entity is already closed.');
        }

        $validated = $request->validate([
            'closed_date' => 'required|date|before_or_equal:today',
            'closed_reason' => 'required|string|max:2000',
        ], [
            'closed_date.required' => 'Please enter the closed date.',
            'closed_reason.required' => 'Please enter a reason for closing this entity.',
        ]);

        DB::transaction(function () use ($businessEntity, $validated) {
            $businessEntity->update([
                'status' => 'Inactive',
                'closed_date' => $validated['closed_date'],
                'closed_reason' => $validated['closed_reason'],
            ]);
        });

        return redirect()
            ->route('business-entities.show', $businessEntity)
            ->with('success', 'Entity closed successfully.');
    }

    public function confirmDestroy(BusinessEntity $businessEntity, BusinessEntityDeletionService $deletion): View
    {
        $this->authorize('delete', $businessEntity);
        $this->ensureNotClosed($businessEntity);

        $preview = $deletion->preview($businessEntity);

        return view('business-entities.delete', [
            'businessEntity' => $businessEntity,
            'willDelete' => $preview['will_delete'],
            'warnings' => $preview['warnings'],
        ]);
    }

    public function destroy(Request $request, BusinessEntity $businessEntity, BusinessEntityDeletionService $deletion): RedirectResponse
    {
        $this->authorize('delete', $businessEntity);
        $this->ensureNotClosed($businessEntity);

        $preview = $deletion->preview($businessEntity);

        if ($preview['warnings'] !== [] && ! $request->boolean('acknowledge_links')) {
            return redirect()
                ->route('business-entities.delete.confirm', $businessEntity)
                ->with('error', 'This company is linked to other companies or assets. Review that list, then tick the confirmation before marking it inactive.');
        }

        $businessEntity->update(['status' => 'Inactive']);

        return redirect()
            ->route('business-entities.inactive.index')
            ->with('success', $businessEntity->legal_name.' was marked inactive. Its records stay in place.');
    }

    public function activate(BusinessEntity $businessEntity): RedirectResponse
    {
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);

        $businessEntity->update(['status' => 'Active']);

        return redirect()
            ->route('business-entities.show', $businessEntity)
            ->with('success', $businessEntity->legal_name.' is active again.');
    }

    // --- Bank Account Methods ---

    /**
     * Show the form for creating a new bank account for a business entity.
     *
     * @return View
     */
    public function createBankAccount(BusinessEntity $businessEntity)
    {
        $this->authorize('update', $businessEntity);

        $this->ensureOperationalForAccounting($businessEntity);

        $businessEntities = BusinessEntity::operationalEntities()->orderBy('legal_name')->get();
        $persons = $this->personOptionsForHolder();
        $leasableAssets = $this->bankAccountAssetLinkService->leasableAssetsForEntity($businessEntity);

        return view('business-entities.bank-accounts.create', compact('businessEntity', 'businessEntities', 'persons', 'leasableAssets'));
    }

    /**
     * Store a newly created bank account for a business entity.
     *
     * @return RedirectResponse
     */
    public function storeBankAccount(Request $request, BusinessEntity $businessEntity)
    {
        $this->authorize('update', $businessEntity);

        $this->ensureOperationalForAccounting($businessEntity);

        $this->mergeBankNameFromRequest($request);
        $this->prepareBankAccountCreateRequest($request);

        // Validate bank account details
        $validated = $request->validate(
            $this->entityBankAccountValidationRules(forCreate: true)
        );
        $this->applyCreateBankAccountDefaults($validated);

        $bankAccount = $businessEntity->bankAccounts()->create(
            $this->bankAccountAttributesFromRequest($validated, $businessEntity)
        );

        BusinessEntityBankAccount::firstOrCreate([
            'business_entity_id' => $businessEntity->id,
            'bank_account_id' => $bankAccount->id,
            'purpose' => $validated['account_purpose'],
        ]);

        $message = 'Bank account added successfully!';

        if ($request->expectsJson()) {
            return $this->bankAccountWorkspaceJsonResponse(
                $businessEntity,
                $message,
                $bankAccount,
                $validated['account_purpose']
            );
        }

        return $this->redirectToBusinessEntityShow($businessEntity, null, 'tab_bank_accounts')
            ->with('success', $message);
    }

    /**
     * Attach an existing portfolio account to this entity with a purpose (same account may have multiple purposes).
     *
     * @return RedirectResponse
     */
    public function assignBankAccountToEntity(Request $request, BusinessEntity $businessEntity)
    {
        $this->authorize('update', $businessEntity);

        $this->ensureOperationalForAccounting($businessEntity);

        $this->forgetRentCollectionAssetIdsUnlessRentReceiving($request);

        $validated = $request->validate(array_merge([
            'bank_account_id' => 'required|integer|exists:bank_accounts,id',
            'account_purpose' => ['required', Rule::in(BankAccount::ENTITY_PURPOSES)],
        ], $this->bankAccountAssetLinkService->rentCollectionAssetValidationRules()));

        $bankAccount = BankAccount::query()
            ->visibleInPortfolio()
            ->find($validated['bank_account_id']);

        if ($bankAccount === null || ! $bankAccount->isAccessibleByCurrentUser()) {
            abort(403, 'Unauthorized action.');
        }

        $purpose = $validated['account_purpose'];

        if (! $bankAccount->canAttachPurposeToEntity($businessEntity, $purpose)) {
            if (! $bankAccount->canReceiveEntityPurposeLinks()) {
                $message = 'Portfolio lender accounts cannot be attached to an entity.';
            } else {
                $message = 'This account already has purpose '.BankAccount::purposeLabel($purpose).' on this entity.';
            }

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => false,
                    'message' => $message,
                ], 422);
            }

            return $this->redirectToBusinessEntityShow($businessEntity, null, 'tab_bank_accounts')
                ->with('error', $message);
        }

        if ($purpose === BankAccount::PURPOSE_RENT_RECEIVING) {
            // Fail before creating the purpose link when leasable assets exist but none were selected.
            $this->bankAccountAssetLinkService->requireRentCollectionAssetsWhenLeasable(
                $businessEntity,
                $validated['rent_collection_asset_ids'] ?? []
            );
        }

        BusinessEntityBankAccount::firstOrCreate([
            'business_entity_id' => $businessEntity->id,
            'bank_account_id' => $bankAccount->id,
            'purpose' => $purpose,
        ]);

        if ($bankAccount->business_entity_id === null) {
            $bankAccount->update([
                'business_entity_id' => $businessEntity->id,
                'user_id' => $businessEntity->user_id ?? auth()->id(),
            ]);
        }

        $message = 'Bank account attached as '.BankAccount::purposeLabel($purpose).'.';
        if ($purpose === BankAccount::PURPOSE_RENT_RECEIVING) {
            $linked = $this->bankAccountAssetLinkService->linkRentCollectionToAssets(
                $bankAccount,
                $businessEntity,
                $validated['rent_collection_asset_ids'] ?? []
            );
            if ($linked > 0) {
                $message .= ' Linked as Rent Paid Into on '.$linked.' asset'.($linked === 1 ? '' : 's').'.';
            }
        }

        if ($request->expectsJson()) {
            return $this->bankAccountWorkspaceJsonResponse($businessEntity, $message, $bankAccount, $purpose);
        }

        return $this->redirectToBusinessEntityShow($businessEntity, $bankAccount->id, 'tab_bank_accounts')
            ->with('success', $message);
    }

    /**
     * Sync assets that use this rent-receiving account as Rent Paid Into.
     */
    public function syncRentCollectionAssets(
        Request $request,
        BusinessEntity $businessEntity,
        BusinessEntityBankAccount $bankAccountLink
    ) {
        $this->authorize('update', $businessEntity);
        $this->ensureOperationalForAccounting($businessEntity);

        if ((int) $bankAccountLink->business_entity_id !== (int) $businessEntity->id) {
            abort(403, 'Unauthorized action.');
        }

        if ($bankAccountLink->purpose !== BankAccount::PURPOSE_RENT_RECEIVING) {
            throw ValidationException::withMessages([
                'rent_collection_asset_ids' => 'Asset links can only be managed for rent receiving accounts.',
            ]);
        }

        $validated = $request->validate(
            $this->bankAccountAssetLinkService->rentCollectionAssetValidationRules()
        );

        $bankAccount = $bankAccountLink->bankAccount;
        if ($bankAccount === null) {
            abort(404);
        }

        $result = $this->bankAccountAssetLinkService->syncRentCollectionAssets(
            $bankAccount,
            $businessEntity,
            $validated['rent_collection_asset_ids'] ?? []
        );

        $parts = [];
        if ($result['linked'] > 0) {
            $parts[] = 'linked '.$result['linked'].' asset'.($result['linked'] === 1 ? '' : 's');
        }
        if ($result['unlinked'] > 0) {
            $parts[] = 'unlinked '.$result['unlinked'];
        }
        $message = $parts === []
            ? 'Rent asset links updated.'
            : 'Rent asset links updated ('.implode(', ', $parts).').';

        if ($request->expectsJson()) {
            return $this->bankAccountWorkspaceJsonResponse($businessEntity, $message);
        }

        return $this->redirectToBusinessEntityShow($businessEntity, $bankAccount->id, 'tab_bank_accounts')
            ->with('success', $message);
    }

    /**
     * Update an entity purpose link (purpose and optional rent asset links).
     *
     * @return RedirectResponse|JsonResponse
     */
    public function updateBankAccountLink(
        Request $request,
        BusinessEntity $businessEntity,
        BusinessEntityBankAccount $bankAccountLink
    ) {
        $this->authorize('update', $businessEntity);
        $this->ensureOperationalForAccounting($businessEntity);

        if ((int) $bankAccountLink->business_entity_id !== (int) $businessEntity->id) {
            abort(403, 'Unauthorized action.');
        }

        $bankAccount = $bankAccountLink->bankAccount;
        if ($bankAccount === null) {
            abort(404);
        }

        $this->forgetRentCollectionAssetIdsUnlessRentReceiving($request);

        $validated = $request->validate(array_merge([
            'account_purpose' => ['required', Rule::in(BankAccount::ENTITY_PURPOSES)],
        ], $this->bankAccountAssetLinkService->rentCollectionAssetValidationRules()));

        $newPurpose = $validated['account_purpose'];
        $oldPurpose = $bankAccountLink->purpose;
        $clearedRentAssets = 0;

        if ($newPurpose !== $oldPurpose) {
            if (! $bankAccount->canAttachPurposeToEntity($businessEntity, $newPurpose)) {
                $message = ! $bankAccount->canReceiveEntityPurposeLinks()
                    ? 'Portfolio lender accounts cannot be attached to an entity.'
                    : 'This account already has purpose '.BankAccount::purposeLabel($newPurpose).' on this entity.';

                if ($request->expectsJson()) {
                    return response()->json([
                        'status' => false,
                        'message' => $message,
                    ], 422);
                }

                return $this->redirectToBusinessEntityShow($businessEntity, $bankAccount->id, 'tab_bank_accounts')
                    ->with('error', $message);
            }

            if ($oldPurpose === BankAccount::PURPOSE_RENT_RECEIVING) {
                $clearedRentAssets = $this->bankAccountAssetLinkService->unlinkAllRentCollectionAssetsForAccount(
                    $bankAccount,
                    $businessEntity
                );
            }

            $bankAccountLink->update(['purpose' => $newPurpose]);

            // Keep the account's primary purpose aligned when it still mirrored this link.
            if ($bankAccount->account_purpose === $oldPurpose
                && in_array($newPurpose, BankAccount::ENTITY_PURPOSES, true)) {
                $bankAccount->update(['account_purpose' => $newPurpose]);
            }
        }

        $message = $newPurpose !== $oldPurpose
            ? 'Link updated to '.BankAccount::purposeLabel($newPurpose).'.'
            : 'Link updated.';

        if ($clearedRentAssets > 0) {
            $message .= ' Also cleared Rent Paid Into on '.$clearedRentAssets.' asset'
                .($clearedRentAssets === 1 ? '' : 's').'.';
        }

        if ($newPurpose === BankAccount::PURPOSE_RENT_RECEIVING) {
            $result = $this->bankAccountAssetLinkService->syncRentCollectionAssets(
                $bankAccount,
                $businessEntity,
                $validated['rent_collection_asset_ids'] ?? []
            );

            $parts = [];
            if ($result['linked'] > 0) {
                $parts[] = 'linked '.$result['linked'].' asset'.($result['linked'] === 1 ? '' : 's');
            }
            if ($result['unlinked'] > 0) {
                $parts[] = 'unlinked '.$result['unlinked'];
            }
            if ($parts !== []) {
                $message .= ' Rent assets updated ('.implode(', ', $parts).').';
            }
        }

        if ($request->expectsJson()) {
            return $this->bankAccountWorkspaceJsonResponse($businessEntity, $message, $bankAccount, $newPurpose);
        }

        return $this->redirectToBusinessEntityShow($businessEntity, $bankAccount->id, 'tab_bank_accounts')
            ->with('success', $message);
    }

    /**
     * Remove one entity purpose link (does not delete the underlying bank account).
     *
     * @return RedirectResponse|JsonResponse
     */
    public function detachBankAccountLink(
        Request $request,
        BusinessEntity $businessEntity,
        BusinessEntityBankAccount $bankAccountLink
    ) {
        $this->authorize('update', $businessEntity);

        $this->ensureOperationalForAccounting($businessEntity);

        if ((int) $bankAccountLink->business_entity_id !== (int) $businessEntity->id) {
            abort(403, 'Unauthorized action.');
        }

        $message = 'Bank account purpose removed from this entity.';

        if ($bankAccountLink->purpose === BankAccount::PURPOSE_RENT_RECEIVING && $bankAccountLink->bankAccount) {
            $unlinked = $this->bankAccountAssetLinkService->unlinkAllRentCollectionAssetsForAccount(
                $bankAccountLink->bankAccount,
                $businessEntity
            );
            if ($unlinked > 0) {
                $message .= ' Also cleared Rent Paid Into on '.$unlinked.' asset'.($unlinked === 1 ? '' : 's').'.';
            }
        }

        $bankAccountLink->delete();

        if ($request->expectsJson()) {
            return $this->bankAccountWorkspaceJsonResponse($businessEntity, $message);
        }

        return $this->redirectToBusinessEntityShow($businessEntity, null, 'tab_bank_accounts')
            ->with('success', $message);
    }

    /**
     * Show the form for editing the specified bank account.
     *
     * @return View|RedirectResponse
     */
    public function editBankAccount(BusinessEntity $businessEntity, BankAccount $bankAccount)
    {
        $this->authorize('update', $businessEntity);

        $this->ensureOperationalForAccounting($businessEntity);

        $this->ensureBankAccountAccessibleOnEntity($businessEntity, $bankAccount);

        $bankAccount->load(['holderEntity', 'holderPerson']);
        $businessEntities = BusinessEntity::operationalEntities()->orderBy('legal_name')->get();
        $persons = $this->personOptionsForHolder();

        SecurityAuditLogger::bankAccountNumberViewed(auth()->user(), $bankAccount, 'edit_form');

        return view('business-entities.bank-accounts.edit', compact('businessEntity', 'bankAccount', 'businessEntities', 'persons'));
    }

    /**
     * Update the specified bank account in storage.
     *
     * @return RedirectResponse
     */
    public function updateBankAccount(Request $request, BusinessEntity $businessEntity, BankAccount $bankAccount)
    {
        $this->authorize('update', $businessEntity);

        $this->ensureOperationalForAccounting($businessEntity);

        $this->ensureBankAccountAccessibleOnEntity($businessEntity, $bankAccount);

        $this->mergeBankNameFromRequest($request);

        // Validate the updated bank account details
        $validated = $request->validate($this->entityBankAccountValidationRules());

        $attributes = $this->bankAccountAttributesFromRequest($validated, $businessEntity);
        if ($bankAccount->business_entity_id !== null
            && (int) $bankAccount->business_entity_id !== (int) $businessEntity->id) {
            unset($attributes['business_entity_id']);
        }

        $bankAccount->update($attributes);

        if ($request->expectsJson()) {
            return $this->bankPanelJsonResponse($request, 'Bank account updated successfully.');
        }

        // Redirect back to the entity show page (bank accounts tab) with success message
        return $this->redirectToBusinessEntityShow($businessEntity, null, 'tab_bank_accounts')
            ->with('success', 'Bank account updated successfully!');
    }

    /**
     * Allocate a bank statement entry to an existing transaction.
     *
     * @return RedirectResponse
     */
    public function allocateTransaction(Request $request, BusinessEntity $businessEntity, BankAccount $bankAccount, BankStatementEntry $bankStatementEntry)
    {
        $this->authorize('update', $businessEntity);

        $this->ensureOperationalForAccounting($businessEntity);

        // Authorization checks
        if ($bankStatementEntry->bank_account_id !== $bankAccount->id || ! $bankAccount->canUseForTransaction($businessEntity)) {
            abort(403, 'Unauthorized action.');
        }

        // Validate that a transaction ID is provided (or null to unallocate)
        $request->validate([
            'transaction_id' => 'nullable|exists:transactions,id',
        ]);

        $transactionId = $request->input('transaction_id');

        // If allocating, ensure the selected transaction belongs to the same business entity
        if ($transactionId) {
            $transaction = Transaction::find($transactionId);
            if (! $transaction || $transaction->business_entity_id !== $businessEntity->id) {
                return $this->redirectToBusinessEntityShow($businessEntity, $bankAccount->id, 'tab_bank_accounts')
                    ->with('error', 'Selected transaction does not belong to this business entity.');
            }
            // Update the transaction's bank_account_id if it's not already set
            if (is_null($transaction->bank_account_id)) {
                $transaction->update([
                    'bank_account_id' => $bankAccount->id,
                    'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
                ]);
            } elseif ($transaction->bank_account_id !== $bankAccount->id) {
                // Handle case where transaction is already linked to a different account (optional)
                Log::warning("Transaction {$transactionId} allocated to BankStatementEntry {$bankStatementEntry->id} but already belongs to BankAccount {$transaction->bank_account_id}.");
            }
        }

        // Update the bank statement entry's transaction link
        $bankStatementEntry->update([
            'transaction_id' => $transactionId ?: null, // Set to null if unallocating
        ]);

        $message = $transactionId ? 'Transaction allocated successfully!' : 'Transaction unallocated successfully!';

        // Redirect back with success message
        return $this->redirectToBusinessEntityShow($businessEntity, $bankAccount->id, 'tab_bank_accounts')
            ->with('success', $message);
    }

    /**
     * Show the form for creating a new transaction.
     *
     * @return View|RedirectResponse
     */
    public function createTransaction(Request $request, BusinessEntity $businessEntity, BankAccount $bankAccount)
    {
        $this->authorize('update', $businessEntity);

        $this->ensureOperationalForAccounting($businessEntity);

        // Authorization check
        if (! $bankAccount->canUseForTransaction($businessEntity)) {
            abort(403, 'Unauthorized');
        }

        $businessEntities = $bankAccount->eligibleTransactionEntities()
            ->filter(fn (BusinessEntity $entity) => auth()->user()?->can('update', $entity))
            ->values();

        if ($businessEntities->isEmpty() || ! $businessEntities->contains('id', $businessEntity->id)) {
            abort(403, 'Unauthorized');
        }

        // Optional session defaults (e.g. flashed form values from another entry point)
        $transactionData = session('transactionData', [
            'date' => now()->toDateString(),
            'amount' => '',
            'description' => '',
            'vendor_id' => '',
            'vendor_name' => '',
            'invoice_number' => '',
            'transaction_type' => '',
            'gst_amount' => '',
            'gst_basis' => '',
            'receipt_path' => '',
            'asset_id' => '',
            'payment_status' => 'paid',
            'due_date' => '',
            'paid_at' => '',
            'payment_method' => '',
            'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
            'paid_by' => '',
            'direction' => 'expense',
        ]);

        if ($request->filled('payment_channel')) {
            $requestedChannel = (string) $request->input('payment_channel');
            if (array_key_exists($requestedChannel, Transaction::$paymentChannels)) {
                $transactionData['payment_channel'] = $requestedChannel;
            }
        }

        if ($request->filled('payment_status')) {
            $requestedStatus = (string) $request->input('payment_status');
            if (in_array($requestedStatus, Transaction::paymentStatuses(), true)) {
                $transactionData['payment_status'] = $requestedStatus;
            }
        }

        if (empty($transactionData['vendor_id']) && ! empty($transactionData['vendor_name'])) {
            $matchedVendorId = Vendor::query()
                ->where('name', $transactionData['vendor_name'])
                ->value('id');
            if ($matchedVendorId) {
                $transactionData['vendor_id'] = $matchedVendorId;
            }
        }

        $payerOptions = TransactionPayerResolver::payerOptions();
        $vendors = Vendor::orderedForSelect();
        $counterpartAccounts = $this->counterpartAccountsForEntity($businessEntity, $bankAccount);

        return view('business-entities.bank-accounts.transactions.create', compact(
            'businessEntity', 'bankAccount', 'businessEntities', 'transactionData', 'payerOptions', 'vendors', 'counterpartAccounts'
        ));
    }

    /**
     * Display the specified transaction.
     *
     * @return View|RedirectResponse
     */
    public function showTransaction(BusinessEntity $businessEntity, BankAccount $bankAccount, Transaction $transaction)
    {
        $this->authorize('view', $businessEntity);

        // Authorization checks
        if ($transaction->bank_account_id !== $bankAccount->id || ! $bankAccount->canUseForTransaction($businessEntity)) {
            abort(404); // Or abort(403) if preferred
        }

        $transaction->load(['asset', 'bankAccount', 'counterpartBankAccount', 'lines.vendor', 'lines.relatedEntity', 'receiptDocument', 'paymentDocument', 'receiptDocuments', 'paymentDocuments', 'invoicePaymentAllocations.invoice']);

        return view('business-entities.bank-accounts.transactions.show', [
            'businessEntity' => $businessEntity,
            'bankAccount' => $bankAccount,
            'transaction' => $transaction,
            'backUrl' => route('business-entities.show', $businessEntity),
            'backLabel' => 'Back to Entity',
            'returnTo' => null,
            'returnQuery' => null,
        ]);
    }

    /**
     * Display a transaction from the portfolio list, including unpaid bills with no bank account.
     *
     * @return View
     */
    public function showPortfolioTransaction(Request $request, Transaction $transaction)
    {
        $businessEntity = $transaction->businessEntity;

        if ($businessEntity === null) {
            abort(404);
        }

        $this->authorize('view', $businessEntity);

        $transaction->load(['asset', 'bankAccount', 'counterpartBankAccount', 'lines.vendor', 'lines.relatedEntity', 'receiptDocument', 'paymentDocument', 'receiptDocuments', 'paymentDocuments', 'businessEntity', 'invoicePaymentAllocations.invoice']);

        $returnTo = $request->query('return_to') === 'transactions-list' ? 'transactions-list' : null;
        $returnQuery = $returnTo === 'transactions-list' ? (string) $request->query('return_query', '') : null;
        $backUrl = $returnTo === 'transactions-list'
            ? route('transactions.index', TransactionListFilters::returnParamsFromQuery($returnQuery))
            : route('business-entities.show', $businessEntity);

        return view('business-entities.bank-accounts.transactions.show', [
            'businessEntity' => $businessEntity,
            'bankAccount' => $transaction->bankAccount,
            'transaction' => $transaction,
            'backUrl' => $backUrl,
            'backLabel' => $returnTo === 'transactions-list' ? 'Back to Transactions' : 'Back to Entity',
            'returnTo' => $returnTo,
            'returnQuery' => $returnQuery,
        ]);
    }

    /**
     * Finalize a reminder by removing its reminder status.
     *
     * @return RedirectResponse
     */
    public function finalizeReminder(Note $note)
    {
        $note->update(['reminder_date' => null, 'is_reminder' => false]);

        return redirect()->back()->with('success', 'Reminder finalized.');
    }

    /**
     * Extend a reminder's due date by 3 days.
     *
     * @return RedirectResponse
     */
    public function extendReminder(Note $note)
    {
        if ($note->reminder_date) {
            $note->update(['reminder_date' => Carbon::parse($note->reminder_date)->addDays(3)]);

            return redirect()->back()->with('success', 'Reminder extended by 3 days.');
        }

        return redirect()->back()->with('error', 'No valid reminder date to extend.');
    }

    /**
     * Delete a note from a business entity.
     *
     * @return RedirectResponse
     */
    public function destroyNote(BusinessEntity $businessEntity, Note $note)
    {
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);

        // Verify the note belongs to the business entity
        if ($note->business_entity_id !== $businessEntity->id) {
            return redirect()->back()->with('error', 'Invalid note.');
        }

        $note->delete();

        if (request()->expectsJson()) {
            return response()->json([
                'status' => true,
                'message' => 'Note deleted successfully.',
                'list_html' => view('business-entities.partials.notes.list', [
                    'businessEntity' => $businessEntity,
                    'notes' => $businessEntity->notes()->where('is_reminder', false)->orderByDesc('created_at')->get(),
                ])->render(),
            ]);
        }

        return redirect()->back()->withFragment('tab_notes')->with('success', 'Note deleted successfully.');
    }

    // --- Helper Methods ---

    /**
     * Helper method to determine file type based on extension.
     * Moved inside the class definition.
     *
     * @param  string  $extension  File extension.
     * @return string File type category ('image', 'document', 'spreadsheet', 'presentation', 'email', 'other').
     */
    private function normalizeEmptyGstBasisRequest(Request $request): void
    {
        if ($request->input('gst_basis') === '') {
            $request->merge(['gst_basis' => null]);
        }
    }

    private function validateTransactionGstBasis(Request $request): void
    {
        $basis = $request->input('gst_basis');
        $raw = $request->input('gst_amount');
        $hasGstAmount = $raw !== null && $raw !== '' && is_numeric($raw) && round((float) $raw, 2) > 0;

        if ($basis === 'manual') {
            if (! $hasGstAmount) {
                throw ValidationException::withMessages([
                    'gst_amount' => 'Enter the GST amount from the invoice when using Manual GST.',
                ]);
            }

            $this->assertIncludedGstDoesNotExceedAmount(
                'gst_amount',
                $request->input('amount'),
                $raw,
                $basis
            );

            return;
        }

        if (! $hasGstAmount) {
            return;
        }

        if (! in_array($basis, Transaction::$gstBasisValues, true)) {
            throw ValidationException::withMessages([
                'gst_basis' => 'Select whether the amount is GST inclusive, exclusive, or manual when you enter a GST amount.',
            ]);
        }

        $this->assertIncludedGstDoesNotExceedAmount(
            'gst_amount',
            $request->input('amount'),
            $raw,
            $basis
        );
    }

    /**
     * Inclusive/manual totals already include GST, so GST cannot exceed the line amount.
     */
    private function assertIncludedGstDoesNotExceedAmount(
        string $errorKey,
        mixed $amount,
        mixed $gstAmount,
        ?string $basis
    ): void {
        if (! in_array($basis, ['inclusive', 'manual'], true)) {
            return;
        }
        if ($amount === null || $amount === '' || ! is_numeric($amount)) {
            return;
        }
        if ($gstAmount === null || $gstAmount === '' || ! is_numeric($gstAmount)) {
            return;
        }

        $gst = round((float) $gstAmount, 2);
        $amt = round(abs((float) $amount), 2);
        if ($gst > $amt) {
            throw ValidationException::withMessages([
                $errorKey => 'GST amount cannot be greater than the line amount when GST is included in the total.',
            ]);
        }
    }

    private function getFileType($extension)
    {
        $imageTypes = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'svg', 'webp'];
        $documentTypes = ['pdf', 'doc', 'docx', 'txt'];
        $spreadsheetTypes = ['xls', 'xlsx', 'csv'];
        $presentationTypes = ['ppt', 'pptx'];
        $emailTypes = ['eml', 'msg']; // Added email types

        $extension = strtolower($extension);

        if (in_array($extension, $imageTypes)) {
            return 'image';
        }
        if (in_array($extension, $documentTypes)) {
            return 'document';
        }
        if (in_array($extension, $spreadsheetTypes)) {
            return 'spreadsheet';
        }
        if (in_array($extension, $presentationTypes)) {
            return 'presentation';
        }
        if (in_array($extension, $emailTypes)) {
            return 'email';
        } // Check for email

        return 'other'; // Default category
    }

    /**
     * Determine a likely transaction type based on description keywords and amount.
     * This is a basic inference and may need refinement or user confirmation.
     *
     * @param  string  $description  Transaction description.
     * @param  float  $amount  Transaction amount.
     * @return string Key from Transaction::$transactionTypes or 'unknown'.
     */
    protected function determineTransactionType($description, $amount)
    {
        return app(BankStatementMatchSuggester::class)
            ->determineTransactionType((string) $description, (float) $amount);
    }

    /**
     * Calculate GST amount and determine status based on amount and transaction type.
     * Assumes standard Australian GST rules (10%). Needs adjustment for specific cases.
     *
     * @param  float  $amount  The transaction amount (positive for income, negative for expense).
     * @param  string  $transactionType  The key for the transaction type.
     * @param  string  $description  Transaction description (optional, for context).
     * @return array ['gst_amount' => float, 'gst_status' => string]
     */
    protected function calculateGST($amount, $transactionType, $description)
    {
        $gstRate = 0.10; // Standard Australian GST rate
        $gstAmount = 0.0;
        // Default status: GST Free or not applicable
        $gstStatus = 'gst_free'; // Or 'not_applicable'

        // List of transaction types typically subject to GST in Australia
        // This list might need refinement based on specific business activities
        $gstApplicableTypes = [
            'sales_revenue',            // Usually taxable supply
            'rental_income',            // Commercial rent is usually taxable
            'cogs',                     // Purchases likely include GST (input credit)
            'rent_utilities',           // Expenses likely include GST (input credit)
            'marketing_advertising',    // Services likely include GST (input credit)
            'travel_expenses',          // Some elements taxable (e.g., domestic flights, hotels)
            'capital_expenditure',      // Asset purchases likely include GST (input credit)
            'directors_fees',           // Often treated as taxable supply
            'rent_to_related_party',    // Usually taxable
            'purchases_from_related_party', // Likely include GST (input credit)
            'sales_to_related_party',   // Usually taxable supply
        ];

        // List of types typically GST-free or input-taxed
        $gstFreeTypes = [
            'interest_income',          // Financial supply (input taxed)
            'grants_subsidies',         // Often GST-free, depends on conditions
            'directors_loans_to_company', // Financial supply
            'wages_superannuation',     // Outside scope of GST
            'loan_repayments',          // Principal is financial supply, interest might be
            'loan_interest',            // Financial supply / input taxed
            'loan_fees',                // Often treated as financial / bank fee
            'internal_transfer',        // Same-entity bank move — outside GST
            'bas_payments',             // Tax payment, outside scope
            'repayment_directors_loans', // Financial supply
            'company_loans_to_directors', // Financial supply
        ];

        $amount = floatval($amount);

        if (in_array($transactionType, $gstApplicableTypes)) {
            // Calculate GST assuming the amount is GST-inclusive
            // GST = Total Amount * (Rate / (1 + Rate)) => Amount * (0.1 / 1.1) => Amount / 11
            $gstComponent = abs($amount) / (1 + $gstRate); // Calculate GST component
            $gstAmount = round(abs($amount) - $gstComponent, 2); // Round to 2 decimal places

            // Determine status based on income/expense
            $gstStatus = ($amount > 0) ? 'collected' : 'input_credit'; // GST collected on income, claimed on expenses

            // Refinement: Check description for explicit "GST Free" mentions?
            if (preg_match('/gst free/i', $description)) {
                $gstAmount = 0.0;
                $gstStatus = 'gst_free';
            }

        } elseif (in_array($transactionType, $gstFreeTypes)) {
            $gstAmount = 0.0;
            $gstStatus = 'gst_free'; // Explicitly GST-free or out of scope
        } else {
            // Handle 'unknown' or other types - default to GST Free unless specific rules apply
            $gstAmount = 0.0;
            $gstStatus = 'gst_free'; // Or 'check_manually'
        }

        return [
            // Return absolute value for gst_amount for consistency? Or keep sign? Convention varies.
            // Let's return positive value, status indicates direction.
            'gst_amount' => $gstAmount,
            'gst_status' => $gstStatus,
        ];
    }

    public function importPersons(Request $request, BusinessEntity $businessEntity)
    {
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);

        $request->validate([
            'person_ids' => 'required|array',
            'person_ids.*' => 'exists:persons,id',
            'role' => 'nullable|string|in:'.implode(',', EntityPerson::ROLES),
        ]);

        $role = $request->input('role', 'Director');
        $personIds = $request->input('person_ids', []);
        $importedCount = 0;

        foreach ($personIds as $personId) {
            $exists = EntityPerson::where('business_entity_id', $businessEntity->id)
                ->where('person_id', $personId)
                ->where('role', $role)
                ->exists();

            if (! $exists) {
                EntityPerson::create([
                    'business_entity_id' => $businessEntity->id,
                    'person_id' => $personId,
                    'role' => $role,
                    'role_status' => 'Active',
                    'appointment_date' => now()->toDateString(),
                ]);
                $importedCount++;
            }
        }

        if ($request->expectsJson()) {
            return response()->json([
                'status' => true,
                'message' => "Successfully imported {$importedCount} person(s).",
            ]);
        }

        return redirect()->back()->with('success', "Successfully imported {$importedCount} person(s).");
    }

    // Method to fetch data for compose email modal
    public function getComposeEmailData(BusinessEntity $businessEntity)
    {
        $this->authorize('view', $businessEntity);

        $senderEmails = Email::pluck('email')->toArray();

        return response()->json([
            'senderEmails' => $senderEmails,
            // 'emailTemplates' => EmailTemplate::all(), // if you re-introduce templates
        ]);
    }

    // Method to send email
    public function sendEmail(Request $request, BusinessEntity $businessEntity)
    {
        $this->authorize('update', $businessEntity);

        $validated = $request->validate([
            'to_email' => ['nullable', 'email'],
            'cc_email' => ['nullable', 'email'],
            'subject' => ['required', 'string'],
            'message' => ['required', 'string'],
            'attachments.*' => ['nullable', 'file', 'max:10240'],
            'document_ids' => ['nullable', 'array'],
            'document_ids.*' => ['integer'],
            'compliance_file_ids' => ['nullable', 'array'],
            'compliance_file_ids.*' => ['integer'],
            'asset_id' => ['nullable', 'integer'],
        ]);

        $typedRecipient = trim((string) ($validated['to_email'] ?? ''));
        $recipientEmail = $typedRecipient !== ''
            ? $typedRecipient
            : trim((string) $businessEntity->registered_email);
        $ccEmail = trim((string) ($validated['cc_email'] ?? ''));

        if (
            ! filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)
            || (new BusinessEntity(['registered_email' => $recipientEmail]))->registeredEmailIsPlaceholder()
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Enter a recipient email address.',
            ], 422);
        }

        $subject = $validated['subject'];
        $message = $validated['message'];
        $attachments = $request->file('attachments');
        $assetId = isset($validated['asset_id']) ? (int) $validated['asset_id'] : null;
        if ($assetId) {
            Asset::query()->where('business_entity_id', $businessEntity->id)->findOrFail($assetId);
        }
        $storedFiles = app(CompanyStoredFileResolver::class)->forCompany(
            $businessEntity,
            $validated['document_ids'] ?? [],
            $validated['compliance_file_ids'] ?? [],
            $assetId ?: null,
        );

        try {
            Log::info('Attempting to send email', [
                'to' => $recipientEmail,
                'cc' => $ccEmail !== '' ? $ccEmail : null,
                'subject' => $subject,
            ]);

            $email = new ContactEmail($subject, $message, $attachments, null, $storedFiles);
            $pending = Mail::to($recipientEmail);
            if ($ccEmail !== '') {
                $pending->cc($ccEmail);
            }
            $pending->send($email);

            // Log successful email
            Log::info('Email sent successfully', [
                'to' => $recipientEmail,
                'subject' => $subject,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Email sent successfully!',
            ]);

        } catch (\Exception $e) {
            // Log the detailed error
            Log::error('Email sending failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'to' => $recipientEmail,
                'subject' => $subject,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to send email: '.$e->getMessage(),
            ], 500);
        }
    }

    public function outgoingFiles(Request $request, BusinessEntity $businessEntity, CompanyStoredFileResolver $files): JsonResponse
    {
        $this->authorize('update', $businessEntity);
        $assetId = $request->integer('asset') ?: null;
        if ($assetId) {
            Asset::query()->where('business_entity_id', $businessEntity->id)->findOrFail($assetId);
        }

        return response()->json([
            'files' => $files->catalog($businessEntity, $assetId),
        ]);
    }

    public function emailStoredFile(
        Request $request,
        BusinessEntity $businessEntity,
        CompanyStoredFileResolver $files,
        OutgoingMailRecipients $recipients,
    ): View {
        $this->authorize('update', $businessEntity);

        $documentId = $request->integer('document') ?: null;
        $complianceFileId = $request->integer('compliance_file') ?: null;
        $assetId = $request->integer('asset') ?: null;
        $from = $request->string('from')->toString() === 'compliance' ? 'compliance' : 'documents';

        if (($documentId === null && $complianceFileId === null) || ($documentId !== null && $complianceFileId !== null)) {
            abort(404);
        }

        if ($assetId) {
            Asset::query()->where('business_entity_id', $businessEntity->id)->findOrFail($assetId);
        }

        try {
            $primaryFiles = $files->forCompany(
                $businessEntity,
                $documentId ? [$documentId] : [],
                $complianceFileId ? [$complianceFileId] : [],
                $assetId,
            );
        } catch (ValidationException $e) {
            abort(422, 'That file is not available for this company.');
        }
        $primary = $primaryFiles[0] ?? null;
        if ($primary === null) {
            abort(422, 'That file is not available for this company.');
        }

        $catalog = collect($files->catalog($businessEntity, $assetId))
            ->reject(function (array $item) use ($documentId, $complianceFileId): bool {
                if ($documentId && $item['kind'] === 'document' && (int) $item['id'] === $documentId) {
                    return true;
                }

                return $complianceFileId && $item['kind'] === 'compliance' && (int) $item['id'] === $complianceFileId;
            })
            ->values()
            ->all();

        $recipientOptions = $recipients->options($businessEntity, $assetId);
        $companyRecipient = collect($recipientOptions)->first(fn (array $row): bool => str_starts_with($row['label'], 'Company'));
        $fragment = $from === 'compliance' ? 'tab_compliance' : 'tab_documents';
        $cancelUrl = $assetId
            ? route('business-entities.assets.show', [$businessEntity, $assetId]).'#'.$fragment
            : route('business-entities.show', $businessEntity).'#'.$fragment;

        return view('emails.stored-file', [
            'businessEntity' => $businessEntity,
            'primaryName' => $primary->name,
            'primaryDocumentId' => $documentId,
            'primaryComplianceFileId' => $complianceFileId,
            'assetId' => $assetId,
            'from' => $from,
            'extraFiles' => $catalog,
            'recipients' => $recipientOptions,
            'toEmail' => old('to_email', $companyRecipient['email'] ?? ''),
            'subjectLine' => old('subject', $primary->name),
            'messageBody' => old('message', 'Please find '.$primary->name.' attached.'),
            'cancelUrl' => $cancelUrl,
        ]);
    }

    public function sendStoredFile(Request $request, BusinessEntity $businessEntity, CompanyStoredFileResolver $files): RedirectResponse
    {
        $this->authorize('update', $businessEntity);

        $validated = $request->validate([
            'to_email' => ['required', 'email'],
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],
            'primary_document_id' => ['nullable', 'integer'],
            'primary_compliance_file_id' => ['nullable', 'integer'],
            'document_ids' => ['nullable', 'array'],
            'document_ids.*' => ['integer'],
            'compliance_file_ids' => ['nullable', 'array'],
            'compliance_file_ids.*' => ['integer'],
            'asset_id' => ['nullable', 'integer'],
            'attachments.*' => ['nullable', 'file', 'max:10240'],
            'from' => ['nullable', 'string'],
        ]);

        $assetId = isset($validated['asset_id']) ? (int) $validated['asset_id'] : null;
        if ($assetId) {
            Asset::query()->where('business_entity_id', $businessEntity->id)->findOrFail($assetId);
        }

        $documentIds = array_values(array_unique(array_filter(array_merge(
            ! empty($validated['primary_document_id']) ? [(int) $validated['primary_document_id']] : [],
            array_map('intval', $validated['document_ids'] ?? []),
        ))));
        $complianceIds = array_values(array_unique(array_filter(array_merge(
            ! empty($validated['primary_compliance_file_id']) ? [(int) $validated['primary_compliance_file_id']] : [],
            array_map('intval', $validated['compliance_file_ids'] ?? []),
        ))));

        $storedFiles = $files->forCompany($businessEntity, $documentIds, $complianceIds, $assetId ?: null);
        if ($storedFiles === []) {
            throw ValidationException::withMessages([
                'document_ids' => 'Choose a stored file to email.',
            ]);
        }

        try {
            Mail::to($validated['to_email'])->send(new ContactEmail(
                $validated['subject'],
                nl2br(e($validated['message'])),
                $request->file('attachments') ?? [],
                $request->user()?->email,
                $storedFiles,
            ));
        } catch (\Throwable $e) {
            report($e);

            return back()->withInput()->with('error', 'Could not send email. Check your mail configuration.');
        }

        $fragment = ($validated['from'] ?? '') === 'compliance' ? 'tab_compliance' : 'tab_documents';
        $redirect = $assetId
            ? route('business-entities.assets.show', [$businessEntity, $assetId])
            : route('business-entities.show', $businessEntity);

        return redirect($redirect.'#'.$fragment)->with('success', 'Email sent to '.$validated['to_email']);
    }

    /**
     * Display all bank accounts across all business entities for the current user.
     *
     * @return View
     */
    public function bankAccountsIndex(Request $request, WorkingEntityScope $workingEntity)
    {
        $this->authorize('viewAny', BusinessEntity::class);

        $workingEntity->idFromRequest($request, 'entity_id');

        $tableSort = TableSort::resolve($request, ['account', 'bsb', 'number', 'purpose'], 'account', 'asc');

        $businessEntities = BusinessEntity::operationalEntities()->orderBy('legal_name')->get();
        $bankAccounts = BankAccount::query()
            ->visibleInPortfolio()
            ->withDeleteCounts()
            ->with(['businessEntity', 'holderEntity', 'holderPerson', 'bankStatementEntries.transaction'])
            ->get();
        $bankAccounts = $workingEntity->bankAccountsHeldBySelection($bankAccounts);

        $bankAccounts = $tableSort->sortCollection($bankAccounts, function (BankAccount $account, string $column) {
            return match ($column) {
                'bsb' => $account->bsb,
                'number' => $account->account_number,
                'purpose' => $account->account_purpose,
                default => $account->account_name,
            };
        });

        $holderGroups = BankAccount::groupedByHolder($bankAccounts);
        $workingEntityName = $workingEntity->selectedEntity()?->legal_name;

        return view('bank-accounts.index', compact('bankAccounts', 'businessEntities', 'holderGroups', 'tableSort', 'workingEntityName'));
    }

    public function createPortfolioBankAccount()
    {
        $this->authorize('create', BusinessEntity::class);

        $businessEntities = BusinessEntity::operationalEntities()->orderBy('legal_name')->get();
        $persons = $this->personOptionsForHolder();

        return view('bank-accounts.create', compact('businessEntities', 'persons'));
    }

    public function storePortfolioBankAccount(Request $request)
    {
        $this->authorize('create', BusinessEntity::class);

        $this->mergeBankNameFromRequest($request);
        $this->prepareBankAccountCreateRequest($request);

        $validated = $request->validate($this->portfolioBankAccountValidationRules(forCreate: true));
        $this->applyCreateBankAccountDefaults($validated);

        BankAccount::create(
            $this->portfolioBankAccountAttributesFromRequest($validated, null)
        );

        if ($request->expectsJson()) {
            return $this->bankPanelJsonResponse($request, 'Bank account added successfully!');
        }

        return redirect()->route('bank-accounts.index')
            ->with('success', 'Bank account added successfully!');
    }

    public function editPortfolioBankAccount(BankAccount $bankAccount)
    {
        $this->authorize('create', BusinessEntity::class);
        $this->ensureBankAccountOwnedByUser($bankAccount);

        $bankAccount->load(['holderEntity', 'holderPerson']);
        $businessEntities = BusinessEntity::operationalEntities()->orderBy('legal_name')->get();
        $persons = $this->personOptionsForHolder();

        SecurityAuditLogger::bankAccountNumberViewed(auth()->user(), $bankAccount, 'edit_form');

        return view('bank-accounts.edit', compact('bankAccount', 'businessEntities', 'persons'));
    }

    public function updatePortfolioBankAccount(Request $request, BankAccount $bankAccount)
    {
        $this->authorize('create', BusinessEntity::class);
        $this->ensureBankAccountOwnedByUser($bankAccount);

        $this->mergeBankNameFromRequest($request);

        $validated = $request->validate($this->portfolioBankAccountValidationRules($bankAccount));

        $bankAccount->update(
            $this->portfolioBankAccountAttributesFromRequest($validated, $bankAccount)
        );

        if ($request->expectsJson()) {
            return $this->bankPanelJsonResponse($request, 'Bank account updated successfully!');
        }

        return redirect()->route('bank-accounts.index')
            ->with('success', 'Bank account updated successfully!');
    }

    public function destroyPortfolioBankAccount(Request $request, BankAccount $bankAccount)
    {
        $this->authorize('create', BusinessEntity::class);
        $this->ensureBankAccountOwnedByUser($bankAccount);

        if (! $bankAccount->isPortfolioWide()) {
            abort(403, 'Entity-scoped bank accounts must be deleted via their business entity.');
        }

        return $this->deleteBankAccountIfAllowed($bankAccount, $request);
    }

    public function destroyBankAccount(Request $request, BusinessEntity $businessEntity, BankAccount $bankAccount)
    {
        $this->authorize('update', $businessEntity);

        $this->ensureOperationalForAccounting($businessEntity);

        $this->ensureBankAccountAccessibleOnEntity($businessEntity, $bankAccount);

        return $this->deleteBankAccountIfAllowed($bankAccount, $request);
    }

    public function revealBankAccountNumber(Request $request, BankAccount $bankAccount)
    {
        $this->authorize('create', BusinessEntity::class);
        $this->ensureBankAccountOwnedByUser($bankAccount);

        if ($bankAccount->businessEntity) {
            $this->authorize('update', $bankAccount->businessEntity);
            $this->ensureNotClosed($bankAccount->businessEntity);
        }

        SecurityAuditLogger::bankAccountNumberViewed(
            $request->user(),
            $bankAccount,
            $request->query('context', 'reveal')
        );

        return response()->json([
            'account_number' => $bankAccount->account_number,
        ]);
    }

    /**
     * Display all transactions across all business entities for the current user.
     *
     * @return View
     */
    public function transactionsIndex(Request $request, WorkingEntityScope $workingEntity)
    {
        $this->authorize('viewAny', BusinessEntity::class);

        $tableSort = TableSort::resolve(
            $request,
            ['date', 'entity', 'asset', 'bank', 'type', 'amount', 'vendor', 'payment', 'due', 'description'],
            'date',
            'desc'
        );

        $filters = TransactionListFilters::fromRequest($request);
        $reportEntityScope = TransactionListFilters::usesReportEntityScope($filters);

        if ($reportEntityScope) {
            $filters['entity_id'] = null;
        } else {
            $filters['entity_id'] = $workingEntity->idFromRequest($request, 'entity_id');
        }
        $allDates = $request->boolean('all_dates');
        $defaultedFinancialYear = false;

        if (
            ! $allDates
            && $filters['date_from'] === null
            && $filters['date_to'] === null
        ) {
            $filters['date_from'] = FinancialYear::currentStart()->toDateString();
            $filters['date_to'] = FinancialYear::currentEnd()->toDateString();
            $defaultedFinancialYear = true;
        }

        $formFilters = $filters;
        if ($defaultedFinancialYear) {
            $formFilters['date_from'] = null;
            $formFilters['date_to'] = null;
        }

        $uiFilters = $formFilters;
        $uiFilters['entity_id'] = null;
        $uiFilters['entity_ids'] = [];
        $uiFilters['scope'] = null;
        $listIsFiltered = TransactionListFilters::isActive($uiFilters);
        $filtersActive = $listIsFiltered;

        $businessEntities = BusinessEntity::operationalEntities()->orderBy('legal_name')->get();
        $vendors = Vendor::orderedForSelect();

        $query = Transaction::query()
            ->with(['businessEntity', 'bankAccount', 'bankStatementEntries', 'asset', 'relatedEntity', 'vendor', 'lines']);

        TransactionListFilters::apply($query, $filters);

        if (($filters['gst_component'] ?? null) === 'credits') {
            app(FinancialReportService::class)->restrictQueryToGstCredits($query);
        }

        if (($filters['gst_component'] ?? null) === 'expenses') {
            app(FinancialReportService::class)->restrictQueryToGstExpenses($query);
        }

        // Prefer correlated subqueries over joins so filters never collide with related
        // table columns (assets.description, assets.business_entity_id, etc.).
        match ($tableSort->column) {
            'entity' => $query
                ->orderBy(
                    BusinessEntity::query()
                        ->select('legal_name')
                        ->whereColumn('business_entities.id', 'transactions.business_entity_id')
                        ->limit(1),
                    $tableSort->order
                )
                ->orderBy('transactions.id', $tableSort->order),
            'asset' => $query
                ->orderBy(
                    Asset::query()
                        ->select('name')
                        ->whereColumn('assets.id', 'transactions.asset_id')
                        ->limit(1),
                    $tableSort->order
                )
                ->orderBy('transactions.id', $tableSort->order),
            'bank' => $query
                ->orderBy(
                    BankAccount::query()
                        ->select('account_name')
                        ->whereColumn('bank_accounts.id', 'transactions.bank_account_id')
                        ->limit(1),
                    $tableSort->order
                )
                ->orderBy('transactions.id', $tableSort->order),
            'vendor' => $query
                ->orderBy(
                    Vendor::query()
                        ->select('name')
                        ->whereColumn('vendors.id', 'transactions.vendor_id')
                        ->limit(1),
                    $tableSort->order
                )
                ->orderBy('transactions.vendor_name', $tableSort->order)
                ->orderBy('transactions.id', $tableSort->order),
            default => $tableSort->applyToQuery($query, [
                'date' => ['date', 'id'],
                'type' => ['transaction_type', 'id'],
                'amount' => ['amount', 'id'],
                'payment' => ['payment_status', 'id'],
                'due' => ['due_date', 'id'],
                'description' => ['description', 'id'],
                'vendor' => ['vendor_name', 'id'],
            ], 'date'),
        };

        if (! empty($filters['gst_activity'])) {
            $query->with([
                'invoicePaymentAllocations.invoice.paymentAllocations.transaction',
                'invoicePaymentAllocations.invoice.lines.chartOfAccount',
            ]);
        }

        [$filteredIncomeSum, $filteredExpenseSum] = $this->transactionListCashTotals(clone $query, $filters);

        $transactions = $query->paginate(50)->withQueryString();

        if (! empty($filters['gst_activity'])) {
            $gstActivity = app(FinancialReportService::class);
            $incomeList = ($filters['direction'] ?? null) === 'income'
                && ($filters['gst_component'] ?? null) !== 'credits';
            $expenseList = ($filters['gst_component'] ?? null) === 'expenses';
            $transactions->getCollection()->each(function (Transaction $transaction) use ($gstActivity, $incomeList): void {
                $transaction->setAttribute(
                    'gst_worksheet_figures',
                    $gstActivity->gstActivityForTransaction($transaction)
                );
                $transaction->setAttribute(
                    'gst_income_line_gross',
                    $incomeList ? $gstActivity->gstActivityIncomeGross($transaction) : null
                );
            });

            if ($expenseList) {
                $expanded = collect();

                foreach ($transactions->getCollection() as $transaction) {
                    $expenseLines = $gstActivity->invoiceReceiptExpenseLines($transaction);
                    if ($expenseLines === []) {
                        $expanded->push($transaction);

                        continue;
                    }

                    foreach ($expenseLines as $expenseLine) {
                        $row = clone $transaction;
                        $row->setAttribute('description', $expenseLine['description']);
                        $row->setAttribute('amount', $expenseLine['gross']);
                        $row->setAttribute('gst_list_direction', 'expense');
                        $row->setAttribute('gst_expense_type_label', $expenseLine['type']);
                        $row->setAttribute('gst_worksheet_figures', [
                            'sales_ex_gst' => 0.0,
                            'purchases_ex_gst' => $expenseLine['ex_gst'],
                            'collected' => 0.0,
                            'credits' => $expenseLine['gst'],
                        ]);
                        $row->setAttribute('gst_income_line_gross', null);
                        $expanded->push($row);
                    }
                }

                $transactions->setCollection($expanded);
            }
        }

        // Preserve filters only — sort/order are set by the header component.
        $sortQuery = TransactionListFilters::queryParams($formFilters, array_filter([
            'all_dates' => $allDates ? 1 : null,
        ]), false);

        $dateScopeFilters = array_merge($formFilters, [
            'date_from' => null,
            'date_to' => null,
        ]);
        $showAllDatesQuery = TransactionListFilters::queryParams($dateScopeFilters, [
            'all_dates' => 1,
        ], false);

        $listReturnQuery = http_build_query(array_filter(array_merge(
            $sortQuery,
            [
                'sort' => $tableSort->column,
                'order' => $tableSort->order,
                'page' => $request->integer('page') > 1 ? $request->integer('page') : null,
            ]
        ), fn ($value) => $value !== null && $value !== ''));

        return view('transactions.index', [
            'transactions' => $transactions,
            'businessEntities' => $businessEntities,
            'vendors' => $vendors,
            'tableSort' => $tableSort,
            'sortQuery' => $sortQuery,
            'filters' => $filters,
            'formFilters' => $formFilters,
            'filtersActive' => $filtersActive,
            'listIsFiltered' => $listIsFiltered,
            'filteredIncomeSum' => $filteredIncomeSum,
            'filteredExpenseSum' => $filteredExpenseSum,
            'defaultedFinancialYear' => $defaultedFinancialYear,
            'allDates' => $allDates,
            'listReturnQuery' => $listReturnQuery,
            'showAllDatesQuery' => $showAllDatesQuery,
            'workingEntityId' => $filters['entity_id'],
            'workingEntityName' => $filters['entity_id'] ? $workingEntity->selectedEntity()?->legal_name : null,
            'reportEntityScope' => $reportEntityScope,
            'reportEntityScopeLabel' => $reportEntityScope
                ? self::transactionReportScopeLabel($filters, $businessEntities)
                : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  Collection<int, BusinessEntity>  $businessEntities
     */
    private static function transactionReportScopeLabel(array $filters, Collection $businessEntities): string
    {
        if (($filters['scope'] ?? null) === 'all') {
            return 'all entities';
        }

        $names = $businessEntities
            ->whereIn('id', $filters['entity_ids'] ?? [])
            ->pluck('legal_name')
            ->values();

        if ($names->count() === 1) {
            return (string) $names->first();
        }

        if ($names->count() === 2) {
            return $names->implode(' and ');
        }

        return $names->count().' entities';
    }

    /**
     * @param  Builder<Transaction>  $query
     * @param  array<string, mixed>  $filters
     * @return array{0: float, 1: float}
     */
    private function transactionListCashTotals(Builder $query, array $filters): array
    {
        if (! empty($filters['gst_activity'])) {
            return $this->gstTransactionListCashTotals(clone $query, $filters);
        }

        $incomeTypes = array_keys(Transaction::$incomeTypes);
        $ordinary = (clone $query)
            ->reorder()
            ->where('transactions.transaction_type', '!=', Transaction::TYPE_SPLIT)
            ->whereDoesntHave('lines');

        $income = (float) (clone $ordinary)
            ->whereIn('transactions.transaction_type', $incomeTypes)
            ->sum('transactions.amount');
        $expense = (float) (clone $ordinary)
            ->whereNotIn('transactions.transaction_type', $incomeTypes)
            ->sum('transactions.amount');

        $complex = (clone $query)
            ->reorder()
            ->where(function (Builder $complexQuery): void {
                $complexQuery->where('transactions.transaction_type', Transaction::TYPE_SPLIT)
                    ->orWhereHas('lines');
            })
            ->with('lines')
            ->get();

        foreach ($complex as $transaction) {
            if ($transaction->direction === 'income') {
                $income += (float) $transaction->amount;
            } else {
                $expense += (float) $transaction->amount;
            }
        }

        return [$income, $expense];
    }

    /**
     * GST lists follow the same row amounts as the table, including expanded invoice expense lines.
     *
     * @param  Builder<Transaction>  $query
     * @param  array<string, mixed>  $filters
     * @return array{0: float, 1: float}
     */
    private function gstTransactionListCashTotals(Builder $query, array $filters): array
    {
        $gstActivity = app(FinancialReportService::class);
        $expenseList = ($filters['gst_component'] ?? null) === 'expenses';
        $income = 0.0;
        $expense = 0.0;

        $with = ['lines'];
        if ($expenseList) {
            $with[] = 'invoicePaymentAllocations.invoice.paymentAllocations.transaction';
            $with[] = 'invoicePaymentAllocations.invoice.lines.chartOfAccount';
        }

        foreach ($query->reorder()->with($with)->get() as $transaction) {
            if ($expenseList) {
                $expenseLines = $gstActivity->invoiceReceiptExpenseLines($transaction);
                if ($expenseLines !== []) {
                    foreach ($expenseLines as $expenseLine) {
                        $expense += (float) $expenseLine['gross'];
                    }

                    continue;
                }
            }

            if ($transaction->direction === 'income') {
                $income += (float) $transaction->amount;
            } else {
                $expense += (float) $transaction->amount;
            }
        }

        return [$income, $expense];
    }

    /**
     * @return list<UploadedFile>
     */
    private function normalizedTransactionUploadFiles(Request $request, string $arrayField, string $legacyField): array
    {
        $files = [];
        $fromArray = $request->file($arrayField);
        if (is_array($fromArray)) {
            foreach ($fromArray as $file) {
                if ($file instanceof UploadedFile) {
                    $files[] = $file;
                }
            }
        } elseif ($fromArray instanceof UploadedFile) {
            $files[] = $fromArray;
        }

        $legacy = $request->file($legacyField);
        if ($legacy instanceof UploadedFile) {
            $files[] = $legacy;
        }

        return $files;
    }

    private function removeSelectedTransactionDocuments(Request $request, Transaction $transaction, string $inputKey): void
    {
        $ids = array_filter(array_map('intval', (array) $request->input($inputKey, [])));
        foreach ($ids as $documentId) {
            $this->documentUploadService->detachTransactionDocumentById($transaction, $documentId);
        }
    }

    private function syncTransactionReceiptUploads(
        Request $request,
        Transaction $transaction,
        BusinessEntity $businessEntity,
        ?Asset $asset,
        ?string $contextLabel,
    ): void {
        $this->removeSelectedTransactionDocuments($request, $transaction, 'remove_documents');

        foreach ($this->normalizedTransactionUploadFiles($request, 'documents', 'document') as $file) {
            $displayName = $this->buildReceiptUploadDisplayName($request, $file);
            $labelBase = $this->transactionUploadChecklistLabel($request, $file, 'document_name', 'Receipt');
            $desc = trim('Transaction receipt'.($contextLabel ? ': '.$contextLabel : ''));
            $document = $this->documentUploadService->createTransactionReceiptDocumentFromUpload(
                $businessEntity,
                $asset,
                $file,
                $displayName,
                $labelBase ?: 'Receipt',
                $desc !== '' ? $desc : null
            );
            $this->documentUploadService->linkDocumentToTransaction($transaction, $document, 'receipt');
        }
    }

    private function syncTransactionPaymentUploads(
        Request $request,
        Transaction $transaction,
        BusinessEntity $businessEntity,
        ?Asset $asset,
        ?string $contextLabel,
    ): void {
        $this->removeSelectedTransactionDocuments($request, $transaction, 'remove_payment_documents');

        foreach ($this->normalizedTransactionUploadFiles($request, 'payment_documents', 'payment_document') as $file) {
            $payDisplayName = $this->buildReceiptUploadDisplayName($request, $file, 'payment_document_name');
            $payLabelBase = $this->transactionUploadChecklistLabel($request, $file, 'payment_document_name', 'Payment Receipt');
            $payDesc = trim('Payment receipt'.($contextLabel ? ': '.$contextLabel : ''));
            $payDocument = $this->documentUploadService->createTransactionReceiptDocumentFromUpload(
                $businessEntity,
                $asset,
                $file,
                $payDisplayName,
                $payLabelBase ?: 'Payment Receipt',
                $payDesc !== '' ? $payDesc : null
            );
            $this->documentUploadService->linkDocumentToTransaction($transaction, $payDocument, 'payment');
        }
    }

    /**
     * Request fields safe for logs (no uploads, tokens, or full request dump).
     *
     * @return array<string, mixed>
     */
    private function storeTransactionRequestLogContext(Request $request, BusinessEntity $routeBusinessEntity): array
    {
        $lines = $request->input('lines');

        return [
            'route_business_entity_id' => $routeBusinessEntity->id,
            'request_business_entity_id' => $request->input('business_entity_id'),
            'payment_status' => $request->input('payment_status'),
            'payment_channel' => $request->input('payment_channel'),
            'due_date' => $request->input('due_date'),
            'paid_at' => $request->input('paid_at'),
            'transaction_type' => $request->input('transaction_type'),
            'line_count' => is_array($lines) ? count($lines) : null,
            'date' => $request->input('date'),
            'amount' => $request->input('amount'),
            'description' => $request->input('description'),
            'asset_id' => $request->input('asset_id'),
            'related_entity_id' => $request->input('related_entity_id'),
            'gst_basis' => $request->input('gst_basis'),
            'has_document_upload' => $request->hasFile('document'),
            'has_payment_document' => $request->hasFile('payment_document'),
            'has_receipt_path_prefill' => $request->filled('receipt_path'),
            'user_id' => auth()->id(),
        ];
    }

    /**
     * Accept flat single-transaction payloads or an explicit lines[] batch from the Dashboard form.
     */
    /**
     * @return list<array<string, mixed>>|null
     */
    private function resolvedDashboardLinesFromRequest(Request $request, BusinessEntity $businessEntity): ?array
    {
        $lines = $request->input('lines');
        if (! is_array($lines) || count($lines) === 0) {
            return null;
        }

        $lines = array_values($lines);
        $this->assertDashboardTransactionLinesValid($lines, $businessEntity);

        return $this->resolveDashboardAllocationLines($lines);
    }

    /**
     * @param  list<array<string, mixed>>  $resolvedLines
     */
    private function splitAllocationLinesDiffer(Transaction $transaction, array $resolvedLines): bool
    {
        $existing = $transaction->lines()->orderBy('sort_order')->get();
        if ($existing->count() !== count($resolvedLines)) {
            return true;
        }

        foreach ($resolvedLines as $index => $line) {
            $current = $existing[$index];
            if ((string) $current->transaction_type !== (string) $line['transaction_type']
                || (int) ($current->chart_of_account_id ?? 0) !== (int) ($line['chart_of_account_id'] ?? 0)
                || round((float) $current->amount, 2) !== round((float) $line['amount'], 2)
                || (string) ($current->gst_basis ?? '') !== (string) ($line['gst_basis'] ?? '')
                || round((float) ($current->gst_amount ?? 0), 2) !== round((float) ($line['gst_amount'] ?? 0), 2)
                || (string) ($current->gst_status ?? '') !== (string) ($line['gst_status'] ?? '')
                || (string) ($current->description ?? '') !== (string) ($line['description'] ?? '')
                || (int) ($current->vendor_id ?? 0) !== (int) ($line['vendor_id'] ?? 0)
                || (string) ($current->invoice_number ?? '') !== (string) ($line['invoice_number'] ?? '')
                || (int) ($current->related_entity_id ?? 0) !== (int) ($line['related_entity_id'] ?? 0)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $resolvedLines
     */
    private function replaceTransactionLinesFromResolved(Transaction $transaction, array $resolvedLines): void
    {
        $transaction->lines()->delete();

        foreach ($resolvedLines as $index => $line) {
            TransactionLine::create([
                'transaction_id' => $transaction->id,
                'sort_order' => $index,
                'transaction_type' => $line['transaction_type'],
                'chart_of_account_id' => $line['chart_of_account_id'],
                'amount' => $line['amount'],
                'gst_basis' => $line['gst_basis'],
                'gst_amount' => $line['gst_amount'],
                'gst_status' => $line['gst_status'],
                'description' => $line['description'],
                'vendor_id' => $line['vendor_id'],
                'vendor_name' => $line['vendor_name'],
                'invoice_number' => $line['invoice_number'],
                'related_entity_id' => $line['related_entity_id'],
            ]);
        }
    }

    private function normalizeDashboardTransactionLines(Request $request): void
    {
        $lines = $request->input('lines');
        if (is_array($lines) && count($lines) > 0) {
            return;
        }

        if (! $request->has('amount') && ! $request->has('transaction_type')) {
            return;
        }

        $request->merge([
            'lines' => [[
                'amount' => $request->input('amount'),
                'description' => $request->input('description'),
                'vendor_id' => $request->input('vendor_id'),
                'invoice_number' => $request->input('invoice_number'),
                'transaction_type' => $request->input('transaction_type'),
                'related_entity_id' => $request->input('related_entity_id'),
                'gst_amount' => $request->input('gst_amount'),
                'gst_basis' => $request->input('gst_basis'),
            ]],
        ]);
    }

    private function normalizeBatchTransactionLineFields(Request $request): void
    {
        $lines = $request->input('lines');
        if (! is_array($lines)) {
            return;
        }

        foreach ($lines as $i => $line) {
            if (! is_array($line)) {
                continue;
            }
            foreach (['vendor_id', 'related_entity_id', 'gst_amount', 'invoice_number', 'description', 'chart_of_account_id'] as $key) {
                if (array_key_exists($key, $line) && $line[$key] === '') {
                    $lines[$i][$key] = null;
                }
            }

            // UI uses "none" for No GST; empty string from legacy payloads.
            if (array_key_exists('gst_basis', $line)
                && ($line['gst_basis'] === '' || $line['gst_basis'] === 'none' || $line['gst_basis'] === null)) {
                $lines[$i]['gst_basis'] = null;
            }
        }

        $request->merge(['lines' => $lines]);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function assertDashboardTransactionLinesValid(array $lines, BusinessEntity $targetEntity): void
    {
        $relatedPartyTypes = Transaction::directorLoanRelatedPartyTypes();

        $isSplit = count($lines) > 1;

        foreach ($lines as $index => $line) {
            $type = $this->resolvedDashboardLineTransactionType($line, $index);
            $gstAmount = $line['gst_amount'] ?? null;
            $hasGstAmount = $gstAmount !== null && $gstAmount !== '' && is_numeric($gstAmount) && round((float) $gstAmount, 2) > 0;
            $basis = $line['gst_basis'] ?? null;

            if ($basis === 'manual' && ! $hasGstAmount) {
                throw ValidationException::withMessages([
                    "lines.{$index}.gst_amount" => 'Enter the GST amount from the invoice when using Manual GST.',
                ]);
            }

            if ($hasGstAmount && ! in_array($basis, Transaction::$gstBasisValues, true)) {
                throw ValidationException::withMessages([
                    "lines.{$index}.gst_basis" => 'Select whether the amount is GST inclusive, exclusive, or manual when you enter a GST amount.',
                ]);
            }

            if ($hasGstAmount) {
                $this->assertIncludedGstDoesNotExceedAmount(
                    "lines.{$index}.gst_amount",
                    $line['amount'] ?? null,
                    $gstAmount,
                    is_string($basis) ? $basis : null
                );
            }

            $relatedId = $line['related_entity_id'] ?? null;
            if ($relatedId !== null && $relatedId !== '' && (int) $relatedId === (int) $targetEntity->id) {
                throw ValidationException::withMessages([
                    "lines.{$index}.related_entity_id" => 'Related entity must be different from the business entity.',
                ]);
            }

            if (in_array($type, $relatedPartyTypes, true) && ($relatedId === null || $relatedId === '')) {
                throw ValidationException::withMessages([
                    "lines.{$index}.related_entity_id" => 'Related entity is required for this transaction type.',
                ]);
            }

            if ($isSplit && in_array($type, $relatedPartyTypes, true)) {
                throw ValidationException::withMessages([
                    $this->dashboardAllocationAccountErrorKey($line, $index) => 'Director loan accounts cannot be used as allocations on a split remittance. Enter them as a separate single transaction.',
                ]);
            }

            if (Transaction::isInternalTransfer($type)) {
                throw ValidationException::withMessages([
                    $this->dashboardAllocationAccountErrorKey($line, $index) => 'Internal transfers must be entered from a bank account so you can choose the counterpart account.',
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function dashboardAllocationAccountErrorKey(array $line, int $index): string
    {
        $chartAccountId = $line['chart_of_account_id'] ?? null;
        if ($chartAccountId !== null && $chartAccountId !== '') {
            return "lines.{$index}.chart_of_account_id";
        }

        return "lines.{$index}.transaction_type";
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function resolvedDashboardLineTransactionType(array $line, int $index): string
    {
        $chartAccountId = $line['chart_of_account_id'] ?? null;
        if ($chartAccountId !== null && $chartAccountId !== '') {
            $account = ChartOfAccount::query()->find((int) $chartAccountId);
            if (! $account || ! $account->is_active) {
                throw ValidationException::withMessages([
                    "lines.{$index}.chart_of_account_id" => 'Select an active chart of accounts row.',
                ]);
            }

            $direction = $line['direction'] ?? null;
            if (! in_array($direction, ['income', 'expense'], true)) {
                $direction = $account->account_type === 'income' ? 'income' : 'expense';
            }

            if (! ChartAccountTransactionTypeMapper::isAllowedForDirection($account, $direction)) {
                throw ValidationException::withMessages([
                    "lines.{$index}.chart_of_account_id" => 'That account does not match the selected income/expense direction.',
                ]);
            }

            return ChartAccountTransactionTypeMapper::typeFor($account, $direction);
        }

        $type = (string) ($line['transaction_type'] ?? '');
        if ($type === '' || ! array_key_exists($type, Transaction::allTypes())) {
            throw ValidationException::withMessages([
                "lines.{$index}.chart_of_account_id" => 'Select a chart of accounts row for this allocation.',
            ]);
        }

        return $type;
    }

    /**
     * Prefer an income type when present so paid bank-account rules apply to remittance batches.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function representativeTransactionTypeForBatch(array $lines): string
    {
        foreach ($lines as $line) {
            $type = (string) ($line['transaction_type'] ?? '');
            if ($type !== '' && Transaction::directionFromType($type) === 'income') {
                return $type;
            }
        }

        return (string) ($lines[0]['transaction_type'] ?? '');
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{
     *     transaction_type: string,
     *     chart_of_account_id: ?int,
     *     amount: float,
     *     description: ?string,
     *     vendor_id: ?int,
     *     vendor_name: ?string,
     *     invoice_number: ?string,
     *     related_entity_id: ?int,
     *     gst_amount: float|null,
     *     gst_status: string|null,
     *     gst_basis: string|null,
     *     direction: string,
     *     cash: float
     * }>
     */
    private function resolveDashboardAllocationLines(array $lines): array
    {
        $resolved = [];

        foreach ($lines as $index => $line) {
            $chartAccountId = isset($line['chart_of_account_id']) && $line['chart_of_account_id'] !== null && $line['chart_of_account_id'] !== ''
                ? (int) $line['chart_of_account_id']
                : null;
            $type = $this->resolvedDashboardLineTransactionType($line, $index);
            $direction = $line['direction'] ?? null;
            if (! in_array($direction, ['income', 'expense'], true)) {
                $direction = Transaction::directionFromType($type);
            }
            $gstResolved = TransactionGstResolver::resolve(
                (float) $line['amount'],
                ! empty($line['gst_basis']) ? (string) $line['gst_basis'] : null,
                $line['gst_amount'] ?? null,
                $direction
            );
            $vendorData = $this->resolveVendorDataFromId(
                isset($line['vendor_id']) && $line['vendor_id'] !== '' && $line['vendor_id'] !== null
                    ? (int) $line['vendor_id']
                    : null
            );
            $cash = TransactionCashParts::resolve(
                (float) $line['amount'],
                $gstResolved['gst_amount'],
                $gstResolved['gst_basis']
            )['cash'];

            $relatedId = $line['related_entity_id'] ?? null;
            $resolved[] = [
                'transaction_type' => $type,
                'chart_of_account_id' => $chartAccountId,
                'amount' => round((float) $line['amount'], 2),
                'description' => isset($line['description']) && $line['description'] !== ''
                    ? (string) $line['description']
                    : null,
                'vendor_id' => $vendorData['vendor_id'],
                'vendor_name' => $vendorData['vendor_name'],
                'invoice_number' => isset($line['invoice_number']) && $line['invoice_number'] !== ''
                    ? (string) $line['invoice_number']
                    : null,
                'related_entity_id' => ($relatedId !== null && $relatedId !== '') ? (int) $relatedId : null,
                'gst_amount' => $gstResolved['gst_amount'],
                'gst_status' => $gstResolved['gst_status'],
                'gst_basis' => $gstResolved['gst_basis'],
                'direction' => $direction,
                'cash' => $cash,
            ];
        }

        return $resolved;
    }

    /**
     * @param  list<array{direction: string, cash: float}>  $resolvedLines
     */
    private function netCashFromResolvedAllocationLines(array $resolvedLines): float
    {
        return TransactionCashParts::netFromLineCash(
            array_map(fn (array $line) => [
                'direction' => $line['direction'],
                'cash' => $line['cash'],
            ], $resolvedLines)
        );
    }

    /**
     * @param  list<array{description: ?string, direction: string}>  $resolvedLines
     */
    private function dashboardTransactionHeaderDescription(array $resolvedLines, bool $isSplit): string
    {
        if (! $isSplit) {
            return trim((string) ($resolvedLines[0]['description'] ?? ''));
        }

        foreach ($resolvedLines as $line) {
            if (($line['direction'] ?? '') === 'income' && trim((string) ($line['description'] ?? '')) !== '') {
                return trim((string) $line['description']);
            }
        }

        foreach ($resolvedLines as $line) {
            if (trim((string) ($line['description'] ?? '')) !== '') {
                return trim((string) $line['description']);
            }
        }

        return '';
    }

    /**
     * @return array{vendor_id: ?int, vendor_name: ?string}
     */
    private function resolveVendorDataFromId(?int $vendorId): array
    {
        $vendorName = null;
        if ($vendorId) {
            $vendorName = Vendor::query()->find($vendorId)?->name;
        }

        return [
            'vendor_id' => $vendorId,
            'vendor_name' => $vendorName,
        ];
    }

    /**
     * HTML selects submit "" for the empty option; normalize so nullable|integer rules pass.
     */
    private function normalizeOptionalTransactionAssetId(Request $request): void
    {
        if ($request->has('asset_id') && $request->input('asset_id') === '') {
            $request->merge(['asset_id' => null]);
        }
    }

    /**
     * HTML selects submit "" for "no related entity"; PostgreSQL rejects '' for nullable bigint FKs.
     */
    private function normalizeOptionalRelatedEntityId(Request $request): void
    {
        if ($request->has('related_entity_id') && $request->input('related_entity_id') === '') {
            $request->merge(['related_entity_id' => null]);
        }
    }

    private function normalizeOptionalVendorId(Request $request): void
    {
        if ($request->has('vendor_id') && $request->input('vendor_id') === '') {
            $request->merge(['vendor_id' => null]);
        }
    }

    /**
     * @return array{vendor_id: ?int, vendor_name: ?string}
     */
    private function resolveTransactionVendorData(Request $request): array
    {
        $vendorId = $request->filled('vendor_id') ? (int) $request->input('vendor_id') : null;
        $vendorName = null;

        if ($vendorId) {
            $vendorName = Vendor::query()->find($vendorId)?->name;
        }

        return [
            'vendor_id' => $vendorId,
            'vendor_name' => $vendorName,
        ];
    }

    private function validatedPaidBy(Request $request, bool $requireWhenPaid = true): ?string
    {
        $raw = $request->input('paid_by_select');
        if (is_array($raw)) {
            throw ValidationException::withMessages([
                'paid_by_select' => 'Invalid payer selection.',
            ]);
        }
        $sel = trim((string) ($raw ?? ''));
        if ($sel !== '' && $sel !== 'other' && ! preg_match('/^(be|ep):\d+$/', $sel)) {
            throw ValidationException::withMessages([
                'paid_by_select' => 'Invalid payer selection.',
            ]);
        }

        $paidBy = TransactionPayerResolver::resolveFromRequest($request);

        $transactionType = trim((string) $request->input('transaction_type', ''));
        if ($requireWhenPaid && $request->input('payment_status') === 'paid' && $transactionType !== '') {
            $direction = Transaction::directionFromType($transactionType);
            if ($paidBy === null || trim($paidBy) === '') {
                $lines = $request->input('lines');
                $mixedBatch = is_array($lines) && count($lines) > 1;
                throw ValidationException::withMessages([
                    'paid_by_select' => $mixedBatch
                        ? 'Paid / received by is required.'
                        : ($direction === 'income'
                            ? 'Received by is required.'
                            : 'Paid by is required.'),
                ]);
            }
        }

        TransactionPayerResolver::assertSelectionAllowed($paidBy);

        return $paidBy;
    }

    /**
     * Statement-linked edits lock cash identity (date, amount, payment, bank, paid-by).
     * GST, vendor, and invoice come from the form.
     */
    /**
     * Unpaid and draft bills need a due date so Aged payables can age them.
     *
     * @return list<mixed>
     */
    private function transactionDueDateRules(Request $request): array
    {
        return [
            'nullable',
            'date',
            Rule::requiredIf(fn (): bool => in_array($request->input('payment_status'), [
                Transaction::PAYMENT_STATUS_UNPAID,
                Transaction::PAYMENT_STATUS_DRAFT,
            ], true)),
        ];
    }

    private function mergePreservedFieldsForStatementEdit(Request $request, Transaction $transaction): void
    {
        $pbSplit = TransactionPayerResolver::splitStoredForForm($transaction->paid_by);

        $request->merge([
            'date' => $transaction->date->toDateString(),
            'amount' => $transaction->amount,
            'payment_status' => $transaction->payment_status ?? 'paid',
            'due_date' => $transaction->due_date?->toDateString(),
            'paid_at' => $transaction->paid_at?->toDateString(),
            'payment_method' => $transaction->payment_method,
            'payment_channel' => $transaction->payment_channel,
            'paid_by_select' => $pbSplit['select'],
            'paid_by_other' => $pbSplit['other'],
            'bank_account_id' => $transaction->bank_account_id,
        ]);
    }

    private function normalizeOptionalBankAccountId(Request $request): void
    {
        if (! $request->filled('bank_account_id')) {
            $request->merge(['bank_account_id' => null]);
        }
    }

    private function resolvedPaymentChannel(Request $request, ?Transaction $existing = null): string
    {
        $raw = $request->input('payment_channel');
        if (is_string($raw) && array_key_exists($raw, Transaction::$paymentChannels)) {
            return $raw;
        }

        if ($existing && is_string($existing->payment_channel) && array_key_exists($existing->payment_channel, Transaction::$paymentChannels)) {
            return $existing->payment_channel;
        }

        return Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT;
    }

    /**
     * Other entity bank accounts selectable as an internal-transfer counterpart.
     *
     * @return Collection<int, BankAccount>
     */
    private function counterpartAccountsForEntity(BusinessEntity $entity, BankAccount $current): Collection
    {
        return BankAccount::query()
            ->visibleInPortfolio()
            ->whereKeyNot($current->id)
            ->where(function ($q) use ($entity) {
                $q->where('business_entity_id', $entity->id)
                    ->orWhereIn('id', BusinessEntityBankAccount::query()
                        ->where('business_entity_id', $entity->id)
                        ->pluck('bank_account_id'));
            })
            ->orderBy('bank_name')
            ->orderBy('id')
            ->get();
    }

    private function resolveBankAccountOwnerEntity(
        Request $request,
        ?BusinessEntity $bookingEntity = null
    ): ?BusinessEntity {
        $raw = $request->input('paid_by_select');
        $sel = is_string($raw) ? trim($raw) : '';

        if (preg_match('/^be:(\d+)$/', $sel, $matches)) {
            $entity = BusinessEntity::query()->find((int) $matches[1]);
            if (! $entity) {
                throw ValidationException::withMessages([
                    'paid_by_select' => 'Invalid entity selected.',
                ]);
            }

            return $entity;
        }

        if ($bookingEntity) {
            return $bookingEntity;
        }

        if ($request->filled('business_entity_id')) {
            return BusinessEntity::query()->find($request->integer('business_entity_id'));
        }

        return null;
    }

    private function validatedBankAccountId(
        Request $request,
        ?BusinessEntity $bookingEntity = null
    ): ?int {
        $bankAccountId = $request->filled('bank_account_id')
            ? (int) $request->integer('bank_account_id')
            : null;

        if ($bankAccountId === null) {
            return null;
        }

        $entity = $this->resolveBankAccountOwnerEntity($request, $bookingEntity);
        if (! $entity) {
            throw ValidationException::withMessages([
                'bank_account_id' => 'Select an entity before choosing a bank account.',
            ]);
        }

        $bankAccount = BankAccount::query()->find($bankAccountId);
        if (! $bankAccount || ! $bankAccount->canUseForTransaction($entity)) {
            throw ValidationException::withMessages([
                'bank_account_id' => 'The selected bank account is not linked to this entity.',
            ]);
        }

        return $bankAccountId;
    }

    private function resolveBookingEntityForBankAccountTransaction(
        Request $request,
        BankAccount $bankAccount,
        ?BusinessEntity $routeEntity = null
    ): BusinessEntity {
        $candidateId = $request->filled('business_entity_id')
            ? $request->integer('business_entity_id')
            : ($routeEntity?->id);

        if ($candidateId) {
            $entity = BusinessEntity::query()->findOrFail($candidateId);
            $this->ensureOperationalForAccounting($entity);
            if (! $bankAccount->canUseForTransaction($entity)) {
                throw ValidationException::withMessages([
                    'business_entity_id' => 'The selected entity cannot use this bank account.',
                ]);
            }

            return $entity;
        }

        $eligible = $bankAccount->eligibleTransactionEntities();
        if ($eligible->count() === 1) {
            return $eligible->first();
        }

        throw ValidationException::withMessages([
            'business_entity_id' => 'Select which entity should own this transaction.',
        ]);
    }

    private function resolveBankAccountIdForTransactionSave(
        Request $request,
        ?Transaction $existing = null,
        ?BusinessEntity $bookingEntity = null,
        bool $requireWhenPaid = false
    ): ?int {
        $paymentChannel = $this->resolvedPaymentChannel($request, $existing);
        if ($paymentChannel !== Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT) {
            return null;
        }

        if ($request->input('payment_status') !== 'paid') {
            return $this->validatedBankAccountId($request, $bookingEntity);
        }

        $validated = $this->validatedBankAccountId($request, $bookingEntity);

        if ($validated !== null) {
            return $validated;
        }

        if ($existing?->bank_account_id) {
            $entity = $this->resolveBankAccountOwnerEntity($request, $bookingEntity);
            $account = BankAccount::query()->find($existing->bank_account_id);

            if ($account && $entity && $account->canUseForTransaction($entity)) {
                return $existing->bank_account_id;
            }

            if ($account && ! $entity) {
                return $existing->bank_account_id;
            }
        }

        if ($requireWhenPaid) {
            throw ValidationException::withMessages([
                'bank_account_id' => $existing?->bank_account_id
                    ? 'Select a bank account linked to the payer or booking entity.'
                    : 'Bank account is required for paid transactions.',
            ]);
        }

        return null;
    }

    private function bankAccountWorkspaceJsonResponse(
        BusinessEntity $businessEntity,
        string $message,
        ?BankAccount $bankAccount = null,
        ?string $linkedPurpose = null
    ): JsonResponse {
        $entityBankAccountLinks = $businessEntity->bankAccountLinksForDisplay();
        $entityBankAccountGroups = $this->entityBankAccountHolderGroups($businessEntity, $entityBankAccountLinks);

        $payload = [
            'status' => true,
            'message' => $message,
            'list_html' => view('business-entities.partials.bank-accounts.list', [
                'businessEntity' => $businessEntity,
                'holderGroups' => $entityBankAccountGroups,
            ])->render(),
        ];

        if ($bankAccount !== null) {
            $payload['bank_account'] = [
                'id' => $bankAccount->id,
                'label' => $bankAccount->displayLabel(),
                'edit_url' => $bankAccount->editRoute(),
                'edit_form_url' => route('entities.bank-accounts.form.edit', [$businessEntity, $bankAccount]),
                'purpose' => $linkedPurpose ?? $bankAccount->account_purpose,
            ];
        }

        return response()->json($payload);
    }

    /**
     * @param  Collection<int, BusinessEntityBankAccount>  $links
     * @return array<int, array<string, mixed>>
     */
    private function entityBankAccountHolderGroups(BusinessEntity $businessEntity, $links): array
    {
        $groups = BankAccount::groupedLinksByHolder($links, $businessEntity->id);

        return $this->bankAccountAssetLinkService->enrichHolderGroupsWithRentAssets($businessEntity, $groups);
    }

    /**
     * Hidden rent-asset pickers can still submit stale IDs when purpose is not rent receiving.
     */
    private function forgetRentCollectionAssetIdsUnlessRentReceiving(Request $request): void
    {
        if ($request->input('account_purpose') !== BankAccount::PURPOSE_RENT_RECEIVING) {
            $request->merge([
                'rent_collection_asset_ids' => null,
            ]);
        }
    }

    private function redirectToBusinessEntityShow(
        BusinessEntity $businessEntity,
        ?int $bankAccountId,
        string $fragment
    ): RedirectResponse {
        $params = ['business_entity' => $businessEntity->id];
        if ($bankAccountId !== null) {
            $params['bank_account_id'] = $bankAccountId;
        }

        return redirect()->route('business-entities.show', $params)->withFragment($fragment);
    }

    /**
     * Only allow pre-filled S3 keys that belong to this entity (prevents cross-tenant path injection).
     */
    private function prefillReceiptPathAllowedForEntity(?string $path, BusinessEntity $entity): bool
    {
        if ($path === null || $path === '') {
            return false;
        }
        $path = str_replace('\\', '/', $path);
        if (str_contains($path, '..')) {
            return false;
        }

        $needle = 'Receipts/'.$entity->id.'_';

        return str_starts_with($path, $needle)
            || str_starts_with($path, 'BusinessEntities/'.$entity->id.'_');
    }

    private function transactionUploadChecklistLabel(
        Request $request,
        UploadedFile $file,
        string $nameField,
        string $defaultLabel,
    ): string {
        if ($request->filled($nameField)) {
            return $this->documentUploadService->sanitizeDisplayFileBase(trim((string) $request->input($nameField)));
        }

        $sanitizedFileName = $this->documentUploadService->sanitizeDisplayFileName($file->getClientOriginalName());

        return pathinfo($sanitizedFileName, PATHINFO_FILENAME) ?: $defaultLabel;
    }

    private function buildReceiptUploadDisplayName(Request $request, UploadedFile $file, string $nameField = 'document_name'): string
    {
        $custom = $request->filled($nameField) ? trim((string) $request->input($nameField)) : null;

        return $this->documentUploadService->composeUploadDisplayName(
            $file,
            $custom !== '' ? $custom : null
        );
    }

    /**
     * Receipt documents are scoped to entity or a specific asset; changing asset breaks the link.
     */
    private function detachIncompatibleReceiptDocument(Transaction $transaction, ?int $newAssetId): void
    {
        if (! $transaction->document_id) {
            return;
        }

        $doc = Document::query()->find($transaction->document_id);
        if (! $doc) {
            $transaction->forceFill(['document_id' => null, 'receipt_path' => null])->save();

            return;
        }

        $docAsset = $doc->asset_id !== null ? (int) $doc->asset_id : null;
        $new = $newAssetId !== null ? (int) $newAssetId : null;

        if ($docAsset !== $new) {
            $transaction->forceFill(['document_id' => null, 'receipt_path' => null])->save();
        }
    }

    private function mergeBankNameFromRequest(Request $request): void
    {
        $request->merge([
            'bank_name' => BankAccount::resolveBankNameFromFormInput(
                $request->input('bank_name_select'),
                $request->input('bank_name_other'),
            ),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function bankNameFieldValidationRules(): array
    {
        return [
            'bank_name_select' => ['nullable', 'string', 'max:255'],
            'bank_name_other' => ['nullable', 'string', 'max:255'],
            'bank_name' => [
                'required',
                'string',
                'max:255',
                function ($attribute, $value, $fail) {
                    if ($value === BankAccount::BANK_OTHER) {
                        $fail('Please enter a bank name.');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function entityBankAccountValidationRules(bool $forCreate = false): array
    {
        $rules = array_merge([
            'account_name' => 'required|string|max:255',
        ], $this->bankNameFieldValidationRules(), [
            'bsb' => ['required', 'string', 'max:10', function ($attribute, $value, $fail) {
                $normalized = BankAccount::normalizeBsb($value);
                if ($normalized === null || strlen($normalized) !== 6) {
                    $fail('The BSB must be 6 digits (with or without a hyphen).');
                }
            }],
            'account_number' => 'required|string|max:255',
        ], $this->holderValidationRules());

        if (! $forCreate) {
            $rules['account_purpose'] = ['required', Rule::in(BankAccount::ENTITY_PURPOSES)];
        }

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    private function portfolioBankAccountValidationRules(?BankAccount $existing = null, bool $forCreate = false): array
    {
        $rules = array_merge([
            'account_name' => 'required|string|max:255',
        ], $this->bankNameFieldValidationRules(), [
            'bsb' => ['required', 'string', 'max:10', function ($attribute, $value, $fail) {
                $normalized = BankAccount::normalizeBsb($value);
                if ($normalized === null || strlen($normalized) !== 6) {
                    $fail('The BSB must be 6 digits (with or without a hyphen).');
                }
            }],
            'account_number' => 'required|string|max:255',
        ], $this->holderValidationRules());

        if ($forCreate) {
            return $rules;
        }

        $rules['account_purpose'] = ['required', Rule::in(BankAccount::PURPOSES)];
        $rules['business_entity_id'] = [
            Rule::requiredIf(fn () => ! in_array(request('account_purpose'), [
                BankAccount::PURPOSE_GENERAL,
                BankAccount::PURPOSE_LOAN_REPAYMENT,
            ], true)),
            'nullable',
            BusinessEntity::ruleExistsOperational(),
        ];

        return $rules;
    }

    /**
     * Strip create-only fields that are assigned later via link/edit flows.
     */
    private function prepareBankAccountCreateRequest(Request $request): void
    {
        $request->merge([
            'account_purpose' => null,
            'business_entity_id' => null,
            'rent_collection_asset_ids' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function applyCreateBankAccountDefaults(array &$validated): void
    {
        $validated['account_purpose'] = BankAccount::PURPOSE_GENERAL;
    }

    /**
     * Shared validation rules for the Account Holder section on bank account forms.
     *
     * @return array<string, mixed>
     */
    private function holderValidationRules(): array
    {
        return [
            'holder_type' => ['required', Rule::in(BankAccount::HOLDER_TYPES)],
            'holder_entity_id' => [
                'nullable',
                Rule::requiredIf(fn () => request('holder_type') === BankAccount::HOLDER_ENTITY),
                BusinessEntity::ruleExistsOperational(),
            ],
            'holder_person_id' => [
                'nullable',
                Rule::requiredIf(fn () => request('holder_type') === BankAccount::HOLDER_PERSON),
                Rule::exists('persons', 'id')->where(function ($query) {
                    $query->whereExists(function ($sub) {
                        $sub->selectRaw('1')
                            ->from('entity_person')
                            ->join('business_entities', 'business_entities.id', '=', 'entity_person.business_entity_id')
                            ->whereColumn('entity_person.person_id', 'persons.id')
                            ->where('business_entities.exclude_from_financial_reports', false);
                    });
                }),
            ],
            'holder_other' => [
                'nullable',
                Rule::requiredIf(fn () => request('holder_type') === BankAccount::HOLDER_OTHER),
                'string',
                'max:255',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function bankAccountAttributesFromRequest(array $validated, BusinessEntity $businessEntity): array
    {
        return array_merge([
            'business_entity_id' => $businessEntity->id,
            'user_id' => $businessEntity->user_id ?? auth()->id(),
            'account_name' => $validated['account_name'],
            'bank_name' => $validated['bank_name'],
            'bsb' => BankAccount::normalizeBsb($validated['bsb']),
            'account_number' => $validated['account_number'],
            'account_purpose' => $validated['account_purpose'],
        ], $this->holderAttributesFromValidated($validated));
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function portfolioBankAccountAttributesFromRequest(array $validated, ?BankAccount $existing = null): array
    {
        $purpose = $validated['account_purpose'];
        $entityId = $purpose === BankAccount::PURPOSE_LOAN_REPAYMENT
            ? null
            : (isset($validated['business_entity_id']) ? (int) $validated['business_entity_id'] : null);

        if ($entityId) {
            BusinessEntity::query()
                ->operationalEntities()
                ->whereKey($entityId)
                ->firstOrFail();
        }

        return array_merge([
            'business_entity_id' => $entityId,
            // Portfolio accounts are created by the logged-in user; entity ownership may differ.
            'user_id' => $existing?->user_id ?? (int) auth()->id(),
            'account_name' => $validated['account_name'],
            'bank_name' => $validated['bank_name'],
            'bsb' => BankAccount::normalizeBsb($validated['bsb']),
            'account_number' => $validated['account_number'],
            'account_purpose' => $purpose,
        ], $this->holderAttributesFromValidated($validated));
    }

    /**
     * Extract and normalise holder fields from validated data.
     * Only the fields relevant to the chosen holder_type are kept non-null.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function holderAttributesFromValidated(array $validated): array
    {
        $type = $validated['holder_type'] ?? null;

        return [
            'holder_type' => $type,
            'holder_entity_id' => $type === BankAccount::HOLDER_ENTITY
                ? (isset($validated['holder_entity_id']) ? (int) $validated['holder_entity_id'] : null)
                : null,
            'holder_person_id' => $type === BankAccount::HOLDER_PERSON
                ? (isset($validated['holder_person_id']) ? (int) $validated['holder_person_id'] : null)
                : null,
            'holder_other' => $type === BankAccount::HOLDER_OTHER
                ? ($validated['holder_other'] ?? null)
                : null,
        ];
    }

    /**
     * Persons linked to any of the authenticated user's entities, suitable for the holder picker.
     *
     * @return Collection<int, Person>
     */
    private function personOptionsForHolder(): Collection
    {
        return Person::query()
            ->linkedToOperationalEntities()
            ->get()
            ->sortBy(fn (Person $person) => $person->displayName(), SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    private function deleteBankAccountIfAllowed(BankAccount $bankAccount, ?Request $request = null): RedirectResponse|JsonResponse
    {
        $bankAccount->loadCount(['transactions', 'bankStatementEntries', 'assets']);

        if (! $bankAccount->canBeDeleted()) {
            if ($request?->expectsJson()) {
                return response()->json([
                    'status' => false,
                    'message' => $bankAccount->deleteBlockedReason(),
                ], 422);
            }

            return redirect()->back()->with('error', $bankAccount->deleteBlockedReason());
        }

        $bankAccount->delete();

        if ($request?->expectsJson()) {
            return $this->bankPanelJsonResponse($request, 'Bank account deleted successfully.');
        }

        return redirect()->back()->with('success', 'Bank account deleted successfully.');
    }

    private function bankPanelJsonResponse(Request $request, string $message): JsonResponse
    {
        $context = $request->input('_bank_list_context');

        if ($context === null && $request->integer('_person_workspace_id')) {
            $context = 'person:'.$request->integer('_person_workspace_id');
        }

        return response()->json([
            'status' => true,
            'message' => $message,
            'list_html' => BankAccountPanelController::listHtmlForContext($context),
        ]);
    }

    private function ensureBankAccountOwnedByUser(BankAccount $bankAccount): void
    {
        if ($bankAccount->isAccessibleByCurrentUser()) {
            return;
        }

        abort(403, 'Unauthorized action.');
    }

    private function ensureBankAccountAccessibleOnEntity(BusinessEntity $businessEntity, BankAccount $bankAccount): void
    {
        if ($bankAccount->hasLinkOnEntity($businessEntity)) {
            return;
        }

        abort(403, 'Unauthorized action.');
    }
}
