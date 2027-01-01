<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\EnsuresOperationalBusinessEntity;
use App\Http\Resources\AssetResource;
use App\Models\Asset;
use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Note;
use App\Models\RealEstateCompany;
use App\Models\RealEstateCompanyContact;
use App\Models\Tenant;
use App\Services\AssetDisposalPostingService;
use App\Services\AssetMoveToTrustService;
use App\Services\TenantLeaseSync;
use App\Support\RentInvoiceWorkflowInput;
use App\Support\WorkingEntityScope;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AssetController extends Controller
{
    use EnsuresOperationalBusinessEntity;

    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index(BusinessEntity $businessEntity)
    {
        $this->authorize('view', $businessEntity);

        $assets = $businessEntity->assets()->with(['notes' => function ($query) {
            $query->where('is_reminder', true)->where('reminder_date', '<=', now());
        }])->paginate(15);

        return view('assets.index', compact('businessEntity', 'assets'));
    }

    /**
     * List all assets across business entities (matches dashboard scope).
     */
    public function indexAll(Request $request, WorkingEntityScope $workingEntity)
    {
        $this->authorize('viewAny', Asset::class);

        $selectedEntityId = $workingEntity->idFromRequest($request, 'entity_id');

        $assets = Asset::query()
            ->whereHas('businessEntity', fn ($q) => $q->operationalEntities())
            ->when($selectedEntityId, fn ($query) => $query->where('business_entity_id', $selectedEntityId))
            ->with('businessEntity')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(15)
            ->withQueryString();

        $workingEntityName = $workingEntity->selectedEntity()?->legal_name;

        return view('assets.index-all', compact('assets', 'workingEntityName'));
    }

    public function create(BusinessEntity $businessEntity)
    {
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);
        $this->ensureOperationalForAccounting($businessEntity);

        return view('assets.create', $this->workspaceFormContext($businessEntity));
    }

    /**
     * @return array<string, mixed>
     */
    public function workspaceFormContext(BusinessEntity $businessEntity, ?Asset $asset = null, string $mode = 'create'): array
    {
        return array_merge(
            [
                'businessEntity' => $businessEntity,
                'asset' => $asset,
                'mode' => $mode,
                'rentPaidBySuggestions' => $this->rentPaidBySuggestions($businessEntity, $asset),
            ],
            $this->bankAccountPickerData($businessEntity, $asset)
        );
    }

    public function store(Request $request, BusinessEntity $businessEntity)
    {
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);
        $this->ensureOperationalForAccounting($businessEntity);

        $validatedData = $request->validate(array_merge([
            'asset_type' => 'nullable|in:Car,House Owned,House Rented,Warehouse,Land,Office,Shop,Real Estate,Suite',
            'name' => 'required|string|max:255',
            'acquisition_cost' => 'required|numeric|min:0',
            'current_value' => 'nullable|numeric|min:0',
            'acquisition_date' => 'required|date',
            'status' => 'nullable|in:Active,Inactive,Sold,Under Maintenance',
            'description' => 'nullable|string',
            'registration_number' => 'nullable|string',
            'registration_due_date' => 'nullable|date',
            'insurance_company' => 'nullable|string',
            'insurance_due_date' => 'nullable|date',
            'insurance_amount' => 'nullable|numeric|min:0',
            'vin_number' => 'nullable|string',
            'mileage' => 'nullable|integer',
            'fuel_type' => 'nullable|in:Petrol,Diesel,Electric,Hybrid',
            'service_due_date' => 'nullable|date',
            'vic_roads_updated' => 'nullable|boolean',
            'address' => 'nullable|string',
            'square_footage' => 'nullable|integer',
            'council_rates_amount' => 'nullable|numeric|min:0',
            'council_rates_due_date' => 'nullable|date',
            'owners_corp_amount' => 'nullable|numeric|min:0',
            'owners_corp_due_date' => 'nullable|date',
            'land_tax_amount' => 'nullable|numeric|min:0',
            'land_tax_due_date' => 'nullable|date',
            'sro_updated' => 'nullable|boolean',
            'real_estate_percentage' => 'nullable|numeric|min:0|max:100',
            'rental_income' => 'nullable|numeric|min:0',
        ], $this->phaseTwoFinanceRules(), $this->bankAccountLinkRules(), $this->depreciationAndDisposalRules($request)), [], $this->assetFieldAttributes());

        $validatedData['asset_type'] = $validatedData['asset_type'] ?? 'Car';
        $validatedData['current_value'] = $validatedData['current_value'] ?? 0;
        $validatedData['status'] = $validatedData['status'] ?? 'Active';
        $validatedData = $this->normalizeFinanceFieldsForAssetType($validatedData);
        $validatedData = $this->normalizeDepreciationAndDisposalFields($validatedData, $request);
        $bankAccountLinks = $this->extractBankAccountLinks($validatedData);
        $this->validateBankAccountLinks($bankAccountLinks, $businessEntity, $validatedData['asset_type'] ?? 'Car');

        $assetData = array_merge($validatedData, [
            'business_entity_id' => $businessEntity->id,
            'user_id' => auth()->id(),
        ]);

        $asset = $businessEntity->assets()->create($assetData);
        $this->syncBankAccountLinks($asset, $bankAccountLinks, $businessEntity, $validatedData['asset_type'] ?? 'Car');
        app(AssetDisposalPostingService::class)->sync($asset);

        if ($request->expectsJson()) {
            $asset->refresh();
            $assets = $businessEntity->assets()->orderBy('name')->get();

            return response()->json([
                'status' => true,
                'message' => 'Asset created successfully.',
                'redirect_url' => route('business-entities.show', $businessEntity->id).'#tab_assets',
                'asset' => (new AssetResource($asset))->resolve(),
                'assets' => AssetResource::collection($assets)->resolve(),
                'list_html' => AssetsWorkspaceController::listHtml($businessEntity),
            ]);
        }

        return redirect()->route('business-entities.show', $businessEntity->id)
            ->withFragment('tab_assets')
            ->with('success', 'Asset created successfully');
    }

    public function show(BusinessEntity $businessEntity, Asset $asset)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);

        $asset->load([
            'notes',
            'leases.tenant',
            'tenants.realEstateCompany.contacts',
            'bankAccounts.holderEntity',
            'bankAccounts.holderPerson',
            'bankAccounts.businessEntity',
            'transactions' => fn ($q) => $q->with('bankAccount')->orderBy('date', 'desc'),
        ]);

        $assetInvoices = collect();
        $invoiceSummary = ['ytd_invoiced' => 0.0, 'outstanding' => 0.0, 'ytd_paid' => 0.0];

        $documentCategories = $businessEntity->documentCategories()
            ->where('asset_id', $asset->id)
            ->with(['documents' => fn ($q) => $q->with(['invoices', 'linkedTransactions', 'journalEntries', 'bankStatementEntries'])->orderBy('id')])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if (in_array($asset->asset_type, Asset::LEASABLE_ASSET_TYPES)) {
            $year = (int) now()->format('Y');
            $assetInvoices = Invoice::query()
                ->where('asset_id', $asset->id)
                ->with(['lease.tenant', 'lines', 'paymentAllocations'])
                ->orderByDesc('issue_date')
                ->get();

            $invoiceSummary = [
                'ytd_invoiced' => (float) Invoice::query()
                    ->where('asset_id', $asset->id)
                    ->whereYear('issue_date', $year)
                    ->sum('total_amount'),
                'outstanding' => (float) Invoice::query()
                    ->where('asset_id', $asset->id)
                    ->unpaidPosted()
                    ->selectRaw('COALESCE(SUM('.Invoice::remainingBalanceSql().'), 0) as remaining_total')
                    ->value('remaining_total'),
                'ytd_paid' => (float) Invoice::query()
                    ->where('asset_id', $asset->id)
                    ->where('status', 'paid')
                    ->whereYear('paid_at', $year)
                    ->sum('total_amount'),
            ];
        }

        $moveToTrustTargets = collect();
        $preferredMoveToTrustId = null;
        if ($businessEntity->isCompany()) {
            $linkedTrusts = $businessEntity->trustsWhereCorporateTrustee();
            $moveToTrustTargets = $businessEntity->moveToTrustCandidates($linkedTrusts);
            if ($linkedTrusts->count() === 1) {
                $preferredMoveToTrustId = $linkedTrusts->first()->id;
            }
        }

        return view('assets.show', compact(
            'businessEntity',
            'asset',
            'assetInvoices',
            'invoiceSummary',
            'documentCategories',
            'moveToTrustTargets',
            'preferredMoveToTrustId'
        ));
    }

    /**
     * Reparent asset from a company onto a trust (wrong-entity correction).
     */
    public function moveToTrust(
        Request $request,
        BusinessEntity $businessEntity,
        Asset $asset,
        AssetMoveToTrustService $moveToTrustService
    ): RedirectResponse|JsonResponse {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);
        $this->ensureOperationalForAccounting($businessEntity);

        $validated = $request->validate([
            'target_business_entity_id' => [
                'required',
                'integer',
                BusinessEntity::ruleExistsOperationalTrust(),
                Rule::notIn([(int) $businessEntity->id]),
            ],
        ], [], [
            'target_business_entity_id' => 'trust',
        ]);

        $target = BusinessEntity::query()->findOrFail($validated['target_business_entity_id']);

        $this->authorize('update', $target);
        $this->ensureNotClosed($target);
        $this->ensureOperationalForAccounting($target);

        $result = $moveToTrustService->move(
            $asset,
            $businessEntity,
            $target,
            $request->user()?->id
        );

        $message = 'Asset moved to '.$target->legal_name.'.';
        if ($result['detached_bank_roles'] !== []) {
            $message .= ' Some bank account links were removed; re-link under the trust if needed.';
        }

        $redirectUrl = route('business-entities.assets.show', [$target->id, $asset->id]);

        if ($request->expectsJson()) {
            return response()->json([
                'status' => true,
                'message' => $message,
                'redirect' => $redirectUrl,
            ]);
        }

        return redirect()
            ->to($redirectUrl)
            ->with('success', $message);
    }

    public function edit(BusinessEntity $businessEntity, Asset $asset)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);

        $asset->load('bankAccounts');
        $rentPaidBySuggestions = $this->rentPaidBySuggestions($businessEntity, $asset);

        return view('assets.edit', array_merge(
            compact('businessEntity', 'asset', 'rentPaidBySuggestions'),
            $this->bankAccountPickerData($businessEntity, $asset)
        ));
    }

    public function update(Request $request, BusinessEntity $businessEntity, Asset $asset)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);
        $this->ensureOperationalForAccounting($businessEntity);

        $validatedData = $request->validate(array_merge([
            'asset_type' => 'required|in:Car,House Owned,House Rented,Warehouse,Land,Office,Shop,Real Estate,Suite',
            'name' => 'required|string|max:255',
            'acquisition_cost' => 'required|numeric|min:0',
            'current_value' => 'nullable|numeric|min:0',
            'acquisition_date' => 'required|date',
            'status' => 'nullable|in:Active,Inactive,Sold,Under Maintenance',
            'description' => 'nullable|string',
            'registration_number' => 'nullable|string',
            'registration_due_date' => 'nullable|date',
            'insurance_company' => 'nullable|string',
            'insurance_due_date' => 'nullable|date',
            'insurance_amount' => 'nullable|numeric|min:0',
            'vin_number' => 'nullable|string',
            'mileage' => 'nullable|integer',
            'fuel_type' => 'nullable|in:Petrol,Diesel,Electric,Hybrid',
            'service_due_date' => 'nullable|date',
            'vic_roads_updated' => 'nullable|boolean',
            'address' => 'nullable|string',
            'square_footage' => 'nullable|integer',
            'council_rates_amount' => 'nullable|numeric|min:0',
            'council_rates_due_date' => 'nullable|date',
            'owners_corp_amount' => 'nullable|numeric|min:0',
            'owners_corp_due_date' => 'nullable|date',
            'land_tax_amount' => 'nullable|numeric|min:0',
            'land_tax_due_date' => 'nullable|date',
            'sro_updated' => 'nullable|boolean',
            'real_estate_percentage' => 'nullable|numeric|min:0|max:100',
            'rental_income' => 'nullable|numeric|min:0',
        ], $this->phaseTwoFinanceRules(), $this->bankAccountLinkRules(), $this->depreciationAndDisposalRules($request, $asset)), [], $this->assetFieldAttributes());

        $validatedData = $this->normalizeFinanceFieldsForAssetType($validatedData);
        $validatedData = $this->normalizeDepreciationAndDisposalFields($validatedData, $request, $asset);

        if ($request->hasAny(['primary_bank_account_id', 'offset_bank_account_id', 'rental_bank_account_id', 'has_bank_account_fields'])) {
            $bankAccountLinks = $this->extractBankAccountLinks($validatedData);
            $this->validateBankAccountLinks($bankAccountLinks, $businessEntity, $validatedData['asset_type']);
            $this->syncBankAccountLinks($asset, $bankAccountLinks, $businessEntity, $validatedData['asset_type']);
        }

        $asset->update($validatedData);
        app(AssetDisposalPostingService::class)->sync($asset->fresh());

        if ($request->expectsJson()) {
            $asset->refresh();
            $assets = $businessEntity->assets()->orderBy('name')->get();

            return response()->json([
                'status' => true,
                'message' => 'Asset updated successfully.',
                'asset' => (new AssetResource($asset))->resolve(),
                'assets' => AssetResource::collection($assets)->resolve(),
                'list_html' => AssetsWorkspaceController::listHtml($businessEntity),
            ]);
        }

        return redirect()->route('business-entities.show', $businessEntity->id)
            ->withFragment('tab_assets')
            ->with('success', 'Asset updated successfully');
    }

    public function finalizeDueDate(Request $request, BusinessEntity $businessEntity, Asset $asset, $type)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);

        $fieldMap = [
            'registration' => 'registration_due_date',
            'insurance' => 'insurance_due_date',
            'service' => 'service_due_date',
            'council_rates' => 'council_rates_due_date',
            'owners_corp' => 'owners_corp_due_date',
            'land_tax' => 'land_tax_due_date',
        ];

        if (! isset($fieldMap[$type])) {
            return redirect()->back()->with('error', 'Invalid due date type.');
        }

        $field = $fieldMap[$type];
        $asset->update([$field => null]);

        return redirect()->back()->with('success', ucfirst($type).' due date finalized!');
    }

    public function extendDueDate(Request $request, BusinessEntity $businessEntity, Asset $asset, $type)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);

        $fieldMap = [
            'registration' => 'registration_due_date',
            'insurance' => 'insurance_due_date',
            'service' => 'service_due_date',
            'council_rates' => 'council_rates_due_date',
            'owners_corp' => 'owners_corp_due_date',
            'land_tax' => 'land_tax_due_date',
        ];

        if (! isset($fieldMap[$type])) {
            return redirect()->back()->with('error', 'Invalid due date type.');
        }

        $field = $fieldMap[$type];
        $currentDate = $asset->$field;
        if ($currentDate && $currentDate instanceof Carbon) {
            $asset->update([$field => $currentDate->addDays(3)]);

            return redirect()->back()->with('success', ucfirst($type).' due date extended by 3 days!');
        }

        Log::warning("No due date found for {$type} on asset {$asset->id}");

        return redirect()->back()->with('error', 'No valid due date to extend.');
    }

    public function destroy(BusinessEntity $businessEntity, Asset $asset)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);

        $markingInactive = $asset->status !== 'Inactive';
        $asset->update(['status' => $markingInactive ? 'Inactive' : 'Active']);

        return redirect()->route('business-entities.assets.show', [$businessEntity->id, $asset->id])
            ->with('success', $markingInactive
                ? 'Asset marked inactive. Its records stay, and it is hidden from the portfolio.'
                : 'Asset marked active.');
    }

    /**
     * Remove a linked bank account from an asset (disassociate by role).
     */
    public function detachBankAccountLink(BusinessEntity $businessEntity, Asset $asset, string $role): RedirectResponse
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);

        if (! in_array($role, array_merge(BankAccount::ASSET_ROLES, BankAccount::LEGACY_ASSET_ROLES), true)) {
            abort(404);
        }

        $asset->bankAccounts()->wherePivot('role', $role)->detach();

        // Loan account slot absorbed legacy loan_repayment links
        if ($role === BankAccount::ROLE_LOAN) {
            $asset->bankAccounts()->wherePivot('role', BankAccount::ROLE_LOAN_REPAYMENT)->detach();
        }

        return redirect()
            ->route('business-entities.assets.show', [$businessEntity->id, $asset->id])
            ->withFragment('linked-accounts')
            ->with('success', 'Bank account link removed.');
    }

    public function createTenant(BusinessEntity $businessEntity, Asset $asset)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);

        $realEstateCompanies = RealEstateCompany::query()
            ->orderBy('name')
            ->get();

        return view('assets.tenants.create', compact('businessEntity', 'asset', 'realEstateCompanies'));
    }

    public function storeTenant(Request $request, BusinessEntity $businessEntity, Asset $asset)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);

        $tenant = DB::transaction(function () use ($request, $asset, $businessEntity) {
            return $this->persistTenantFromRequest($request, $asset, $businessEntity);
        });

        app(TenantLeaseSync::class)->sync($asset, $tenant);

        if ($tenant->lease_expiry_date && $tenant->lease_expiry_reminder_days !== null) {
            $reminderDate = $tenant->lease_expiry_date->copy()->subDays($tenant->lease_expiry_reminder_days);
            $reminderDate = $reminderDate->lt(now()) ? now() : $reminderDate;

            $asset->notes()->create([
                'content' => "Lease expiry reminder for tenant {$tenant->name}. Lease ends on {$tenant->lease_expiry_date->format('d/m/Y')}.",
                'user_id' => auth()->id(),
                'is_reminder' => true,
                'reminder_date' => $reminderDate,
                'business_entity_id' => $businessEntity->id,
                'asset_id' => $asset->id,
            ]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'status' => true,
                'message' => 'Tenant added successfully!',
                'redirect_hash' => 'tab_tenants',
            ]);
        }

        return redirect()
            ->to(route('business-entities.assets.show', [$businessEntity->id, $asset->id]).'#tab_tenants')
            ->with('success', 'Tenant added successfully!');
    }

    public function editTenant(BusinessEntity $businessEntity, Asset $asset, Tenant $tenant)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);
        $this->ensureTenantBelongsToAsset($asset, $tenant);

        $realEstateCompanies = RealEstateCompany::query()
            ->orderBy('name')
            ->get();

        $tenant->load('realEstateCompany.contacts');

        return view('assets.tenants.edit', compact('businessEntity', 'asset', 'tenant', 'realEstateCompanies'));
    }

    public function updateTenant(Request $request, BusinessEntity $businessEntity, Asset $asset, Tenant $tenant)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);
        $this->ensureTenantBelongsToAsset($asset, $tenant);

        $tenant = DB::transaction(function () use ($request, $asset, $businessEntity, $tenant) {
            return $this->persistTenantFromRequest($request, $asset, $businessEntity, $tenant);
        });

        app(TenantLeaseSync::class)->sync($asset, $tenant);

        if ($request->expectsJson()) {
            return response()->json([
                'status' => true,
                'message' => 'Tenant updated successfully!',
                'redirect_hash' => 'tab_tenants',
            ]);
        }

        return redirect()
            ->to(route('business-entities.assets.show', [$businessEntity->id, $asset->id]).'#tab_tenants')
            ->with('success', 'Tenant updated successfully!');
    }

    /**
     * Create or update leases from tenant rent, frequency, move-in, and expiry.
     */
    public function syncLeasesFromTenants(BusinessEntity $businessEntity, Asset $asset)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);

        $asset->load('tenants');
        $result = app(TenantLeaseSync::class)->syncAsset($asset);

        if ($result['created'] === 0 && $result['updated'] === 0) {
            $message = 'No leases were synced. A tenant needs a rent amount and a move-in date.';
        } else {
            $message = "Synced leases from tenant records: {$result['created']} created, {$result['updated']} updated.";
        }

        return redirect()
            ->to(route('business-entities.assets.show', [$businessEntity->id, $asset->id]).'#tab_leases')
            ->with('success', $message);
    }

    public function createLease(BusinessEntity $businessEntity, Asset $asset)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);

        $tenants = $asset->tenants;

        return view('assets.leases.create', compact('businessEntity', 'asset', 'tenants'));
    }

    public function storeLease(Request $request, BusinessEntity $businessEntity, Asset $asset)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);

        $validated = $this->validatedLeaseRequest($request, $asset);
        $workflow = $this->validatedLeaseWorkflow($request, new Lease($validated));

        $lease = $asset->leases()->create($validated);
        if ($workflow !== null) {
            RentInvoiceWorkflowInput::save($lease, $workflow);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'status' => true,
                'message' => 'Lease added successfully!',
                'redirect_hash' => 'tab_leases',
            ]);
        }

        return redirect()
            ->to(route('business-entities.assets.show', [$businessEntity->id, $asset->id]).'#tab_leases')
            ->with('success', 'Lease added successfully!');
    }

    public function editLease(BusinessEntity $businessEntity, Asset $asset, Lease $lease)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);
        $this->ensureLeaseBelongsToAsset($asset, $lease);

        $tenants = $asset->tenants;
        $lease->load('rentInvoiceWorkflow');

        return view('assets.leases.edit', compact('businessEntity', 'asset', 'lease', 'tenants'));
    }

    public function updateLease(Request $request, BusinessEntity $businessEntity, Asset $asset, Lease $lease)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);
        $this->ensureLeaseBelongsToAsset($asset, $lease);

        $validated = $this->validatedLeaseRequest($request, $asset);
        $lease->fill($validated);
        $workflow = $this->validatedLeaseWorkflow($request, $lease);

        $lease->update($validated);
        if ($workflow !== null) {
            RentInvoiceWorkflowInput::save($lease, $workflow);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'status' => true,
                'message' => 'Lease updated successfully!',
                'redirect_hash' => 'tab_leases',
            ]);
        }

        return redirect()
            ->to(route('business-entities.assets.show', [$businessEntity->id, $asset->id]).'#tab_leases')
            ->with('success', 'Lease updated successfully!');
    }

    public function createNote(BusinessEntity $businessEntity, Asset $asset)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);

        return view('assets.notes.create', compact('businessEntity', 'asset'));
    }

    public function storeNote(Request $request, BusinessEntity $businessEntity, Asset $asset)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);

        $request->validate([
            'content' => 'required|string',
            'is_reminder' => 'boolean',
            'reminder_date' => 'nullable|required_if:is_reminder,1|date|after_or_equal:today',
            'repeat_type' => 'nullable|in:none,monthly,quarterly,annual',
            'repeat_end_date' => 'nullable|date|after_or_equal:reminder_date',
        ]);

        $asset->notes()->create([
            'content' => $request->content,
            'user_id' => auth()->id(),
            'is_reminder' => $request->is_reminder ?? false,
            'reminder_date' => $request->reminder_date,
            'repeat_type' => $request->repeat_type,
            'repeat_end_date' => $request->repeat_end_date,
            'business_entity_id' => $businessEntity->id,
            'asset_id' => $asset->id,
        ]);

        return redirect()->back()->with('success', 'Note added successfully.');
    }

    public function destroyNote(BusinessEntity $businessEntity, Asset $asset, Note $note)
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);

        if ((int) $note->asset_id !== (int) $asset->id) {
            abort(404);
        }

        $note->delete();

        return redirect()->back()->with('success', 'Note deleted successfully.');
    }

    /**
     * Finalize a note by removing its reminder status.
     *
     * @return RedirectResponse
     */
    public function finalizeNote(Note $note)
    {
        $businessEntity = $note->businessEntity ?: $note->asset?->businessEntity;
        if ($businessEntity) {
            $this->authorize('update', $businessEntity);
            $this->ensureNotClosed($businessEntity);
        }

        $note->update(['reminder_date' => null, 'is_reminder' => false]);

        return redirect()->back()->with('success', 'Reminder finalized.');
    }

    /**
     * Extend a note's reminder date by 3 days.
     *
     * @return RedirectResponse
     */
    public function extendNote(Note $note)
    {
        $businessEntity = $note->businessEntity ?: $note->asset?->businessEntity;
        if ($businessEntity) {
            $this->authorize('update', $businessEntity);
            $this->ensureNotClosed($businessEntity);
        }

        if ($note->reminder_date) {
            $note->update(['reminder_date' => Carbon::parse($note->reminder_date)->addDays(3)]);

            return redirect()->back()->with('success', 'Reminder extended by 3 days.');
        }

        return redirect()->back()->with('error', 'No valid reminder date to extend.');
    }

    /**
     * Nested routes resolve Asset by id only — ensure it belongs to the URL business entity.
     */
    private function ensureAssetBelongsToBusinessEntity(BusinessEntity $businessEntity, Asset $asset): void
    {
        $this->authorize('view', $businessEntity);

        if ((int) $asset->business_entity_id !== (int) $businessEntity->id) {
            abort(404);
        }
    }

    /**
     * Friendly validation attribute names for asset form fields.
     *
     * @return array<string, string>
     */
    private function assetFieldAttributes(): array
    {
        return [
            'acquisition_date' => 'Settlement Date',
            'acquisition_cost' => 'Purchase Price',
            'disposal_date' => 'Sale Date',
            'disposal_amount' => 'Sale Proceeds',
            'useful_life_years' => 'Useful Life (years)',
            'residual_value' => 'Residual Value',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function depreciationAndDisposalRules(Request $request, ?Asset $asset = null): array
    {
        $assetType = (string) $request->input('asset_type', $asset?->asset_type ?? 'Car');
        $isDepreciable = $request->has('is_depreciable')
            ? $request->boolean('is_depreciable')
            : (bool) ($asset?->is_depreciable || $assetType === 'Car');
        $soldDepreciable = $request->input('status') === 'Sold' && ($isDepreciable || $assetType === 'Car');

        return [
            'is_depreciable' => 'nullable|boolean',
            'depreciation_method' => 'nullable|in:straight_line,reducing_balance,units_of_production',
            'useful_life_years' => 'nullable|integer|min:1|max:100',
            'residual_value' => 'nullable|numeric|min:0',
            'disposal_date' => [$soldDepreciable ? 'required' : 'nullable', 'date'],
            'disposal_amount' => [$soldDepreciable ? 'required' : 'nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeDepreciationAndDisposalFields(array $data, Request $request, ?Asset $asset = null): array
    {
        if ($request->has('is_depreciable')) {
            $data['is_depreciable'] = $request->boolean('is_depreciable');
        } elseif ($asset === null && ($data['asset_type'] ?? 'Car') === 'Car') {
            $data['is_depreciable'] = true;
        }

        if (($data['is_depreciable'] ?? $asset?->is_depreciable) && empty($data['depreciation_method'])) {
            $data['depreciation_method'] = $asset?->depreciation_method ?: 'straight_line';
        }

        if (($data['status'] ?? $asset?->status) !== 'Sold') {
            $data['disposal_date'] = null;
            $data['disposal_amount'] = null;
        }

        return $data;
    }

    private function ensureTenantBelongsToAsset(Asset $asset, Tenant $tenant): void
    {
        if ((int) $tenant->asset_id !== (int) $asset->id) {
            abort(404);
        }
    }

    private function ensureLeaseBelongsToAsset(Asset $asset, Lease $lease): void
    {
        if ((int) $lease->asset_id !== (int) $asset->id) {
            abort(404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedLeaseRequest(Request $request, Asset $asset): array
    {
        $validated = $request->validate([
            'tenant_id' => [
                'nullable',
                Rule::exists('tenants', 'id')->where('asset_id', $asset->id),
            ],
            'rental_amount' => 'required|numeric|min:0',
            'payment_frequency' => 'required|in:Weekly,Fortnightly,Monthly,Quarterly,Yearly',
            'gst_applicable' => 'nullable|boolean',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'terms' => 'nullable|string',
        ]);

        $validated['gst_applicable'] = $request->boolean('gst_applicable');

        return $validated;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function validatedLeaseWorkflow(Request $request, Lease $lease): ?array
    {
        if (! $request->exists('workflow_issue_day') && ! $request->exists('workflow_is_active')) {
            return null;
        }

        return RentInvoiceWorkflowInput::validated($request, $lease);
    }

    private function persistTenantFromRequest(
        Request $request,
        Asset $asset,
        BusinessEntity $businessEntity,
        ?Tenant $tenant = null,
    ): Tenant {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string',
            'abn' => 'nullable|string|max:11|regex:/^\d*$/',
            'move_in_date' => 'nullable|date',
            'lease_duration_value' => 'nullable|integer|min:1|required_with:lease_duration_unit',
            'lease_duration_unit' => 'nullable|in:days,weeks,months,years|required_with:lease_duration_value',
            'lease_expiry_reminder_days' => 'nullable|integer|min:0|max:3650',
            'rent_amount' => 'nullable|numeric|min:0',
            'rent_frequency' => 'nullable|in:Weekly,Monthly|required_with:rent_amount',
            'notes' => 'nullable|string',
            'is_real_estate_managed' => 'nullable|boolean',
            'create_real_estate_company' => 'nullable|boolean',
            'real_estate_company_id' => [
                'nullable',
                Rule::exists('real_estate_companies', 'id'),
            ],
        ]);

        $isRealEstateManaged = $request->boolean('is_real_estate_managed');
        $isCreatingRealEstateCompany = $request->boolean('create_real_estate_company');
        $realEstateCompanyId = null;

        if ($isRealEstateManaged) {
            if ($isCreatingRealEstateCompany) {
                $request->validate([
                    'real_estate_company_name' => 'required|string|max:255',
                    'real_estate_contacts' => 'required|array|min:1',
                    'real_estate_contacts.*.contact_person_name' => 'required|string|max:255',
                    'real_estate_contacts.*.email' => 'required|email|max:255',
                    'real_estate_contacts.*.phone' => 'required|string|max:20',
                ]);
            } elseif (empty($validated['real_estate_company_id'])) {
                throw ValidationException::withMessages([
                    'real_estate_company_id' => 'Please select a real estate agency, or create a new one.',
                ]);
            } else {
                $realEstateCompanyId = (int) $validated['real_estate_company_id'];
            }
        }

        $leaseExpiryDate = null;
        $leaseDurationValue = isset($validated['lease_duration_value']) && $validated['lease_duration_value'] !== ''
            ? (int) $validated['lease_duration_value']
            : null;
        $leaseDurationUnit = $validated['lease_duration_unit'] ?? null;
        $leaseStartDate = ! empty($validated['move_in_date']) ? Carbon::parse($validated['move_in_date']) : null;
        $reminderDays = array_key_exists('lease_expiry_reminder_days', $validated)
            && $validated['lease_expiry_reminder_days'] !== ''
            ? (int) $validated['lease_expiry_reminder_days']
            : null;

        if ($leaseStartDate && $leaseDurationValue && $leaseDurationUnit) {
            $leaseExpiryDate = match ($leaseDurationUnit) {
                'days' => $leaseStartDate->copy()->addDays($leaseDurationValue),
                'weeks' => $leaseStartDate->copy()->addWeeks($leaseDurationValue),
                'months' => $leaseStartDate->copy()->addMonths($leaseDurationValue),
                'years' => $leaseStartDate->copy()->addYears($leaseDurationValue),
                default => null,
            };
        }

        if ($isRealEstateManaged && $isCreatingRealEstateCompany) {
            $contacts = collect($request->input('real_estate_contacts', []));
            $primaryContact = $contacts->first();
            $address = $request->input('address') ?: ($asset->address ?: null);
            $companyEmail = $primaryContact['email'] ?? $request->input('email');
            $companyPhone = $primaryContact['phone'] ?? $request->input('phone');

            $realEstateCompany = RealEstateCompany::create([
                'user_id' => auth()->id(),
                'name' => $request->input('real_estate_company_name'),
                'email' => $companyEmail,
                'phone' => $companyPhone,
                'address' => $address,
            ]);

            $realEstateCompanyId = $realEstateCompany->id;

            foreach ($contacts as $contact) {
                $fullName = trim((string) ($contact['contact_person_name'] ?? ''));
                if ($fullName === '') {
                    continue;
                }

                RealEstateCompanyContact::create([
                    'real_estate_company_id' => $realEstateCompany->id,
                    'contact_person_name' => $fullName,
                    'email' => $contact['email'] ?? null,
                    'phone' => $contact['phone'] ?? null,
                ]);
            }
        }

        $abnDigits = isset($validated['abn']) && $validated['abn'] !== ''
            ? preg_replace('/\D/', '', (string) $validated['abn'])
            : '';
        $abn = $abnDigits !== '' ? $abnDigits : null;

        $attributes = [
            'name' => $validated['name'],
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'abn' => $abn,
            'move_in_date' => $validated['move_in_date'] ?? null,
            'lease_duration_value' => $leaseDurationValue,
            'lease_duration_unit' => $leaseDurationUnit,
            'lease_expiry_date' => $leaseExpiryDate,
            'lease_expiry_reminder_days' => $reminderDays,
            'rent_amount' => $validated['rent_amount'] ?? null,
            'rent_frequency' => $validated['rent_frequency'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'is_real_estate_managed' => $isRealEstateManaged,
            'real_estate_company_id' => $isRealEstateManaged ? $realEstateCompanyId : null,
        ];

        if ($tenant) {
            $tenant->update($attributes);

            return $tenant->fresh();
        }

        return $asset->tenants()->create($attributes);
    }

    /**
     * @var list<string>
     */
    private const PROPERTY_ONLY_FINANCE_FIELDS = [
        'loan_provider',
        'loan_interest_rate',
        'loan_payment_amount',
        'loan_payment_frequency',
        'loan_balance',
        'equity_required',
        'direct_debit_amount',
        'rent_paid_by',
    ];

    /**
     * @return array<string, string>
     */
    private function phaseTwoFinanceRules(): array
    {
        $rules = [];
        foreach (self::PROPERTY_ONLY_FINANCE_FIELDS as $field) {
            $rules[$field] = match ($field) {
                'loan_provider', 'rent_paid_by' => 'nullable|string|max:255',
                'loan_interest_rate' => 'nullable|numeric|min:0|max:100',
                'loan_payment_frequency' => 'nullable|in:Weekly,Fortnightly,Monthly,Quarterly,Yearly',
                default => 'nullable|numeric|min:0',
            };
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    private function bankAccountLinkRules(): array
    {
        return [
            'loan_bank_account_id' => 'nullable|exists:bank_accounts,id',
            'offset_bank_account_id' => 'nullable|exists:bank_accounts,id',
            'rent_collection_bank_account_id' => 'nullable|exists:bank_accounts,id',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, int|null> keyed by pivot role
     */
    private function extractBankAccountLinks(array &$data): array
    {
        $links = [
            BankAccount::ROLE_LOAN => $data['loan_bank_account_id'] ?? null,
            BankAccount::ROLE_OFFSET => $data['offset_bank_account_id'] ?? null,
            BankAccount::ROLE_RENT_COLLECTION => $data['rent_collection_bank_account_id'] ?? null,
        ];

        unset(
            $data['loan_bank_account_id'],
            $data['offset_bank_account_id'],
            $data['rent_collection_bank_account_id'],
        );

        return $links;
    }

    /**
     * @param  array<string, int|null>  $links  keyed by pivot role
     */
    private function validateBankAccountLinks(array $links, BusinessEntity $businessEntity, ?string $assetType = null): void
    {
        $fieldMap = [
            BankAccount::ROLE_LOAN => 'loan_bank_account_id',
            BankAccount::ROLE_OFFSET => 'offset_bank_account_id',
            BankAccount::ROLE_RENT_COLLECTION => 'rent_collection_bank_account_id',
        ];

        $errors = [];
        $isLeasable = in_array($assetType ?? '', Asset::LEASABLE_ASSET_TYPES, true);

        foreach (BankAccount::ASSET_ROLES as $role) {
            $accountId = $links[$role] ?? null;

            if (! $accountId) {
                continue;
            }

            if ($role === BankAccount::ROLE_RENT_COLLECTION && ! $isLeasable) {
                $errors[$fieldMap[$role]] = 'Rent collection accounts can only be linked to leasable properties.';

                continue;
            }

            $bankAccount = BankAccount::with('businessEntity')->find($accountId);

            if (! $bankAccount || ! $bankAccount->isValidForAssetRole($businessEntity, $role)) {
                $errors[$fieldMap[$role]] = 'The selected bank account is not valid for this slot.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  array<string, int|null>  $links  keyed by pivot role
     */
    private function syncBankAccountLinks(Asset $asset, array $links, BusinessEntity $businessEntity, ?string $assetType = null): void
    {
        $assetType ??= $asset->asset_type;
        $isLeasable = in_array($assetType ?? '', Asset::LEASABLE_ASSET_TYPES, true);

        foreach (BankAccount::ASSET_ROLES as $role) {
            $accountId = $links[$role] ?? null;

            if ($role === BankAccount::ROLE_LOAN) {
                $asset->bankAccounts()->wherePivot('role', BankAccount::ROLE_LOAN)->detach();
                $asset->bankAccounts()->wherePivot('role', BankAccount::ROLE_LOAN_REPAYMENT)->detach();

                if ($accountId && ($bankAccount = BankAccount::find($accountId))) {
                    $asset->bankAccounts()->attach($bankAccount->id, ['role' => BankAccount::ROLE_LOAN]);
                }

                continue;
            }

            $asset->bankAccounts()->wherePivot('role', $role)->detach();

            if ($role === BankAccount::ROLE_RENT_COLLECTION && ! $isLeasable) {
                continue;
            }

            if (! $accountId) {
                continue;
            }

            $bankAccount = BankAccount::find($accountId);

            if ($bankAccount) {
                $asset->bankAccounts()->attach($bankAccount->id, ['role' => $role]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function bankAccountPickerData(BusinessEntity $businessEntity, ?Asset $asset = null): array
    {
        $holderEager = ['holderEntity', 'holderPerson'];

        return [
            'loanAccounts' => BankAccount::selectableForAssetRole($businessEntity, BankAccount::ROLE_LOAN)
                ->with(['businessEntity', ...$holderEager])
                ->orderBy('account_name')
                ->get(),
            'offsetAccounts' => BankAccount::selectableForAssetRole($businessEntity, BankAccount::ROLE_OFFSET)
                ->with(['businessEntity', ...$holderEager])
                ->orderBy('account_name')
                ->get(),
            'rentCollectionAccounts' => BankAccount::selectableForAssetRole($businessEntity, BankAccount::ROLE_RENT_COLLECTION)
                ->with(['businessEntity', ...$holderEager])
                ->orderBy('account_name')
                ->get(),

            'selectedLoanBankAccountId' => old(
                'loan_bank_account_id',
                $asset?->linkedLoanAccount()?->id
            ),
            'selectedOffsetBankAccountId' => old(
                'offset_bank_account_id',
                $asset?->bankAccountForRole(BankAccount::ROLE_OFFSET)?->id
            ),
            'selectedRentCollectionBankAccountId' => old(
                'rent_collection_bank_account_id',
                $asset?->bankAccountForRole(BankAccount::ROLE_RENT_COLLECTION)?->id
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeFinanceFieldsForAssetType(array $data): array
    {
        if (in_array($data['asset_type'] ?? '', Asset::PROPERTY_ASSET_TYPES, true)) {
            return $data;
        }

        foreach (self::PROPERTY_ONLY_FINANCE_FIELDS as $field) {
            $data[$field] = null;
        }

        return $data;
    }

    /**
     * @return array<int, string>
     */
    private function rentPaidBySuggestions(BusinessEntity $businessEntity, ?Asset $asset = null): array
    {
        $suggestions = collect([$businessEntity->legal_name]);

        if ($asset) {
            $asset->loadMissing(['tenants', 'leases.tenant']);

            $suggestions = $suggestions
                ->merge($asset->tenants->pluck('name'))
                ->merge($asset->leases->map(fn ($lease) => $lease->tenant?->name));
        }

        return $suggestions
            ->filter(fn ($name) => is_string($name) && trim($name) !== '')
            ->unique()
            ->values()
            ->all();
    }

    public function destroyLease(BusinessEntity $businessEntity, Asset $asset, Lease $lease): RedirectResponse
    {
        $this->ensureAssetBelongsToBusinessEntity($businessEntity, $asset);
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);

        if ((int) $lease->asset_id !== (int) $asset->id) {
            abort(404);
        }

        $lease->delete();

        return redirect()->back()->with('success', 'Lease deleted successfully.');
    }
}
