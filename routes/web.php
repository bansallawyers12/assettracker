<?php

use App\Http\Controllers\Admin\AdminUsersWorkspaceController;
use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\AgedPayablesReportController;
use App\Http\Controllers\AgedReceivablesReportController;
use App\Http\Controllers\AssetController;
use App\Http\Controllers\AssetInvoiceController;
use App\Http\Controllers\AssetShowWorkspaceController;
use App\Http\Controllers\AssetsWorkspaceController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\BalanceSheetEntryController;
use App\Http\Controllers\BankAccountImportController;
use App\Http\Controllers\BankAccountPanelController;
use App\Http\Controllers\BankAccountsOverviewController;
use App\Http\Controllers\BankAccountStatementController;
use App\Http\Controllers\BankAccountsWorkspaceController;
use App\Http\Controllers\BankAccountTransactionClearController;
use App\Http\Controllers\BankAccountTransactionController;
use App\Http\Controllers\BankReconciliationRuleController;
use App\Http\Controllers\BillsTasksController;
use App\Http\Controllers\BusinessEntityController;
use App\Http\Controllers\CarReportController;
use App\Http\Controllers\ChartOfAccountController;
use App\Http\Controllers\ComplianceController;
use App\Http\Controllers\ComplianceReportController;
use App\Http\Controllers\ComplianceWorkspaceController;
use App\Http\Controllers\ContactListController;
use App\Http\Controllers\ContactListsWorkspaceController;
use App\Http\Controllers\Dev\BankStatementPdfTestController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DocumentWorkspaceController;
use App\Http\Controllers\Email\GmailController;
use App\Http\Controllers\Email\MailMessageController;
use App\Http\Controllers\EmailTemplateController;
use App\Http\Controllers\EmailTemplatesWorkspaceController;
use App\Http\Controllers\EntityPersonController;
use App\Http\Controllers\EntityShowWorkspaceController;
use App\Http\Controllers\FinancialReportController;
use App\Http\Controllers\HeaderSearchController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\LedgerLockController;
use App\Http\Controllers\ManualJournalEntryController;
use App\Http\Controllers\PersonShowWorkspaceController;
use App\Http\Controllers\PersonsIndexWorkspaceController;
use App\Http\Controllers\PersonsWorkspaceController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PropertyReportController;
use App\Http\Controllers\ReminderController;
use App\Http\Controllers\RentInvoiceController;
use App\Http\Controllers\TenantDirectoryController;
use App\Http\Controllers\TrackingCategoryController;
use App\Http\Controllers\TrackingSubCategoryController;
use App\Http\Controllers\VendorController;
use App\Http\Controllers\VendorsWorkspaceController;
use App\Http\Controllers\WorkingEntityController;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Local-only phpinfo — requires APP_ENV=local AND PHPINFO_ACCESS_TOKEN via X-Phpinfo-Token header.
Route::get('/phpinfo', function (Request $request) {
    if (! app()->environment('local')) {
        abort(404);
    }

    $expected = (string) config('app.phpinfo_access_token', '');
    $headerToken = $request->header('X-Phpinfo-Token');
    $token = is_string($headerToken) ? trim($headerToken) : '';
    if ($expected === '' || $token === '' || ! hash_equals($expected, $token)) {
        abort(403, 'Forbidden. Set PHPINFO_ACCESS_TOKEN in .env (local only) and pass via X-Phpinfo-Token header.');
    }

    $toBytes = static function (string $value): int {
        $value = trim($value);
        if ($value === '' || $value === '0') {
            return 0;
        }
        $unit = strtolower(substr($value, -1));
        $number = (float) $value;

        return (int) match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    };

    $uploadMax = (string) ini_get('upload_max_filesize');
    $postMax = (string) ini_get('post_max_size');
    $minOk = 20 * 1024 * 1024;
    $better = 64 * 1024 * 1024;
    $uploadBytes = $toBytes($uploadMax);
    $postBytes = $toBytes($postMax);
    $uploadOk = $uploadBytes >= $minOk;
    $postOk = $postBytes >= $minOk;
    $bothBetter = $uploadBytes >= $better && $postBytes >= $better;
    $statusColor = ($uploadOk && $postOk) ? ($bothBetter ? '#166534' : '#854d0e') : '#991b1b';
    $statusBg = ($uploadOk && $postOk) ? ($bothBetter ? '#dcfce7' : '#fef9c3') : '#fee2e2';
    $statusText = ! ($uploadOk && $postOk)
        ? 'Below recommended — increase both to at least 20M (prefer 64M) in php.ini for the web SAPI, then restart the server.'
        : ($bothBetter
            ? 'OK — both limits are ≥ 64M.'
            : 'OK for ≥ 20M — consider raising both to 64M for larger documents.');

    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>PHP upload limits</title></head><body>';
    echo '<div style="font-family:ui-sans-serif,system-ui,sans-serif;max-width:52rem;margin:1.5rem auto;padding:1rem 1.25rem;border-radius:8px;border:1px solid #e5e7eb;background:'.$statusBg.';color:'.$statusColor.';">';
    echo '<h1 style="margin:0 0 .5rem;font-size:1.25rem;">PHP upload limits (this web SAPI)</h1>';
    echo '<p style="margin:.25rem 0;"><strong>upload_max_filesize</strong>: '.e($uploadMax).($uploadOk ? ' ✓' : ' ✗ need ≥ 20M').'</p>';
    echo '<p style="margin:.25rem 0;"><strong>post_max_size</strong>: '.e($postMax).($postOk ? ' ✓' : ' ✗ need ≥ 20M, usually ≥ upload_max_filesize').'</p>';
    echo '<p style="margin:.75rem 0 0;font-size:.95rem;">'.e($statusText).'</p>';
    echo '<p style="margin:.5rem 0 0;font-size:.85rem;opacity:.85;">Local only. Prefer <code>X-Phpinfo-Token</code> header; leave <code>PHPINFO_ACCESS_TOKEN</code> unset outside local.</p>';
    echo '</div>';
    phpinfo();
    exit;
});

if (app()->environment('local')) {
    Route::middleware(['auth', '2fa.enrolled', '2fa.verified'])->group(function () {
        Route::get('/dev/bank-statement-pdf-test', [BankStatementPdfTestController::class, 'show'])
            ->name('dev.bank-statement-pdf-test.show');
        Route::post('/dev/bank-statement-pdf-test', [BankStatementPdfTestController::class, 'parse'])
            ->name('dev.bank-statement-pdf-test.parse');
    });
}

// -----------------------------------------------------------------------
// TOTP login challenge — no guest restriction because TwoFactorVerified
// middleware can also redirect already-authenticated users here when the
// 2fa_verified session flag is missing (e.g. after session partial expiry).
// -----------------------------------------------------------------------
Route::get('/two-factor/challenge', [TwoFactorController::class, 'showChallenge'])
    ->name('two-factor.totp-challenge');
Route::post('/two-factor/challenge', [TwoFactorController::class, 'verifyChallenge'])
    ->name('two-factor.totp-verify');

// -----------------------------------------------------------------------
// 2FA setup — auth only so unenrolled users can reach enrollment.
// Manage / disable / regenerate / view codes require a verified 2FA session.
// -----------------------------------------------------------------------
Route::middleware(['auth'])->group(function () {
    Route::get('/two-factor/setup', [TwoFactorController::class, 'show'])->name('two-factor.setup');
    Route::post('/two-factor/enable', [TwoFactorController::class, 'enable'])->name('two-factor.enable');
});

Route::middleware(['auth', '2fa.enrolled', '2fa.verified'])->group(function () {
    Route::get('/two-factor/manage', [TwoFactorController::class, 'show'])->name('two-factor.manage');
    Route::post('/two-factor/disable', [TwoFactorController::class, 'disable'])->name('two-factor.disable');
    Route::post('/two-factor/regenerate-codes', [TwoFactorController::class, 'regenerateBackupCodes'])->name('two-factor.regenerate-codes');
    Route::get('/two-factor/backup-codes', [TwoFactorController::class, 'showBackupCodes'])->name('two-factor.backup-codes');
});

// -----------------------------------------------------------------------
// Fully protected routes — require auth + 2FA enrolled + 2FA verified
// -----------------------------------------------------------------------
Route::middleware(['auth', '2fa.enrolled', '2fa.verified'])->group(function () {
    Route::get('/dashboard', [BusinessEntityController::class, 'dashboard'])->name('dashboard');
    Route::post('/working-entity', [WorkingEntityController::class, 'update'])->name('working-entity.update');
    Route::get('/bills-tasks', [BillsTasksController::class, 'index'])->name('bills-tasks.index');
    Route::get('/help', [HelpController::class, 'index'])->name('help.index');
    Route::get('/help/panel', [HelpController::class, 'panel'])->name('help.panel');
    Route::get('/header-search', HeaderSearchController::class)->name('header-search');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::middleware(['auth', '2fa.enrolled', '2fa.verified'])->group(function () {
    // Business Entities
    Route::get('business-entities/closed', [BusinessEntityController::class, 'closedIndex'])->name('business-entities.closed.index');
    Route::get('business-entities/inactive', [BusinessEntityController::class, 'inactiveIndex'])->name('business-entities.inactive.index');
    Route::post('business-entities/{businessEntity}/activate', [BusinessEntityController::class, 'activate'])->name('business-entities.activate');
    Route::resource('business-entities', BusinessEntityController::class)->only(['index', 'create', 'store', 'show', 'edit', 'update']);
    Route::post('business-entities/{businessEntity}/close', [BusinessEntityController::class, 'close'])->name('business-entities.close');
    Route::get('business-entities/{businessEntity}/delete', [BusinessEntityController::class, 'confirmDestroy'])->name('business-entities.delete.confirm');
    Route::delete('business-entities/{businessEntity}', [BusinessEntityController::class, 'destroy'])->name('business-entities.destroy');
    Route::post('business-entities/{businessEntity}/notes', [BusinessEntityController::class, 'storeNote'])->name('business-entities.notes.store');
    Route::delete('business-entities/{businessEntity}/notes/{note}', [BusinessEntityController::class, 'destroyNote'])->name('business-entities.notes.destroy');
    Route::post('business-entities/{businessEntity}/import-persons', [BusinessEntityController::class, 'importPersons'])->name('business-entities.import-persons');
    Route::post('business-entities/{businessEntity}/upload-document', [DocumentController::class, 'uploadDocument'])->name('business-entities.upload-document');
    Route::post('business-entities/{businessEntity}/document-categories', [DocumentWorkspaceController::class, 'storeCategory'])->name('entities.document-categories.store');
    Route::patch('business-entities/{businessEntity}/document-categories/{category}', [DocumentWorkspaceController::class, 'updateCategory'])->name('entities.document-categories.update');
    Route::delete('business-entities/{businessEntity}/document-categories/{category}', [DocumentWorkspaceController::class, 'destroyCategory'])->name('entities.document-categories.destroy');
    Route::post('business-entities/{businessEntity}/document-categories/{category}/slots', [DocumentWorkspaceController::class, 'storeSlot'])->name('entities.document-slots.store');
    Route::patch('business-entities/{businessEntity}/document-slots/{document}', [DocumentWorkspaceController::class, 'updateSlotLabel'])->name('entities.document-slots.update');
    Route::delete('business-entities/{businessEntity}/document-slots/{document}', [DocumentWorkspaceController::class, 'destroySlot'])->name('entities.document-slots.destroy');
    Route::post('business-entities/{businessEntity}/document-slots/{document}/clear-file', [DocumentWorkspaceController::class, 'clearFile'])->name('entities.document-slots.clear-file');
    Route::patch('business-entities/{businessEntity}/document-slots/{document}/move', [DocumentWorkspaceController::class, 'moveSlot'])->name('entities.document-slots.move');
    Route::post('business-entities/{businessEntity}/documents/bulk-upload', [DocumentController::class, 'bulkUpload'])->name('entities.documents.bulk-upload');
    Route::post('business-entities/{businessEntity}/documents/auto-match', [DocumentController::class, 'autoMatch'])->name('entities.documents.auto-match');

    // Notes
    Route::post('notes/{note}/finalize', [AssetController::class, 'finalizeNote'])->name('notes.finalize');
    Route::post('notes/{note}/extend', [AssetController::class, 'extendNote'])->name('notes.extend');

    // All assets (cross-entity; dashboard "View All")
    Route::get('/assets', [AssetController::class, 'indexAll'])->name('assets.index');
    Route::get('/tenants', [TenantDirectoryController::class, 'index'])->name('tenants.index');

    // Assets (Nested under Business Entities)
    Route::resource('business-entities.assets', AssetController::class)->only(['create', 'store', 'show', 'edit', 'update', 'destroy']);
    Route::post('business-entities/{businessEntity}/assets/{asset}/move-to-trust', [AssetController::class, 'moveToTrust'])
        ->name('business-entities.assets.move-to-trust');
    Route::post('business-entities/{businessEntity}/assets/{asset}/finalize/{type}', [AssetController::class, 'finalizeDueDate'])->name('assets.finalize-due-date');
    Route::post('business-entities/{businessEntity}/assets/{asset}/extend/{type}', [AssetController::class, 'extendDueDate'])->name('assets.extend-due-date');

    // Asset Notes Routes
    Route::get('business-entities/{businessEntity}/assets/{asset}/notes/create', [AssetController::class, 'createNote'])->name('business-entities.assets.notes.create');
    Route::post('business-entities/{businessEntity}/assets/{asset}/notes', [AssetController::class, 'storeNote'])->name('business-entities.assets.notes.store');
    Route::delete('business-entities/{businessEntity}/assets/{asset}/notes/{note}', [AssetController::class, 'destroyNote'])->name('business-entities.assets.notes.destroy');
    Route::delete('business-entities/{businessEntity}/assets/{asset}/leases/{lease}', [AssetController::class, 'destroyLease'])->name('business-entities.assets.leases.destroy');

    // Document workspace JSON (used by JS for refresh after bulk upload / structural ops)
    Route::get('/business-entities/{businessEntity}/documents/workspace', [DocumentWorkspaceController::class, 'indexWorkspace'])->name('entities.documents.workspace');
    Route::get('/business-entities/{businessEntity}/assets/{asset}/documents/workspace', [DocumentWorkspaceController::class, 'indexAssetWorkspace'])->name('entities.asset-documents.workspace');

    // Asset Document Routes
    Route::post('/business-entities/{businessEntity}/assets/{asset}/documents', [DocumentController::class, 'uploadAssetDocument'])->name('business-entities.assets.documents.store');
    Route::get('/business-entities/{businessEntity}/documents/{document}/content', [DocumentController::class, 'streamDocument'])
        ->name('business-entities.documents.content');

    // Compliance / FY document workspace
    Route::get('/business-entities/{businessEntity}/compliance/workspace', [ComplianceWorkspaceController::class, 'indexWorkspace'])->name('entities.compliance.workspace');
    Route::get('/business-entities/{businessEntity}/assets/{asset}/compliance/workspace', [ComplianceWorkspaceController::class, 'indexAssetWorkspace'])->name('entities.asset-compliance.workspace');
    Route::patch('/business-entities/{businessEntity}/compliance/bas-reporting', [ComplianceWorkspaceController::class, 'updateBasReporting'])->name('entities.compliance.bas-reporting');
    Route::patch('/business-entities/{businessEntity}/compliance-years/{record}', [ComplianceWorkspaceController::class, 'updateYearNotes'])->name('entities.compliance-years.update');
    Route::post('/business-entities/{businessEntity}/compliance-years/{record}/categories', [ComplianceWorkspaceController::class, 'storeCategory'])->name('entities.compliance-categories.store');
    Route::patch('/business-entities/{businessEntity}/compliance-categories/{category}', [ComplianceWorkspaceController::class, 'updateCategory'])->name('entities.compliance-categories.update');
    Route::delete('/business-entities/{businessEntity}/compliance-categories/{category}', [ComplianceWorkspaceController::class, 'destroyCategory'])->name('entities.compliance-categories.destroy');
    Route::post('/business-entities/{businessEntity}/compliance-categories/{category}/slots', [ComplianceWorkspaceController::class, 'storeSlot'])->name('entities.compliance-slots.store');
    Route::patch('/business-entities/{businessEntity}/compliance-files/{complianceFile}', [ComplianceWorkspaceController::class, 'updateFile'])->name('entities.compliance-files.update');
    Route::patch('/business-entities/{businessEntity}/compliance-files/{complianceFile}/move', [ComplianceWorkspaceController::class, 'moveFile'])->name('entities.compliance-files.move');
    Route::delete('/business-entities/{businessEntity}/compliance-files/{complianceFile}', [ComplianceWorkspaceController::class, 'destroyFile'])->name('entities.compliance-files.destroy');
    Route::patch('/business-entities/{businessEntity}/compliance-files/{complianceFile}/status', [ComplianceWorkspaceController::class, 'updateFileStatus'])->name('entities.compliance-files.status');
    Route::post('/business-entities/{businessEntity}/compliance-years/{record}/copy-custom-rows', [ComplianceWorkspaceController::class, 'copyCustomRowsFromPrior'])->name('entities.compliance-years.copy-custom-rows');
    Route::post('/business-entities/{businessEntity}/compliance/auto-match', [ComplianceController::class, 'autoMatch'])->name('entities.compliance.auto-match');
    Route::post('/business-entities/{businessEntity}/compliance/bulk-upload', [ComplianceController::class, 'bulkUpload'])->name('entities.compliance.bulk-upload');
    Route::post('/business-entities/{businessEntity}/compliance-files/{complianceFile}/upload', [ComplianceController::class, 'upload'])->name('entities.compliance-files.upload');
    Route::post('/business-entities/{businessEntity}/compliance-files/{complianceFile}/clear', [ComplianceController::class, 'clear'])->name('entities.compliance-files.clear');
    Route::get('/business-entities/{businessEntity}/compliance-files/{complianceFile}/content', [ComplianceController::class, 'streamDocument'])->name('entities.compliance-files.content');
    Route::post('/business-entities/{businessEntity}/assets/{asset}/compliance-files/{complianceFile}/upload', [ComplianceController::class, 'uploadAsset'])->name('entities.asset-compliance-files.upload');
    Route::post('/business-entities/{businessEntity}/assets/{asset}/compliance-files/{complianceFile}/clear', [ComplianceController::class, 'clearAsset'])->name('entities.asset-compliance-files.clear');

    // Tenant and Lease Routes
    Route::get('/business-entities/{businessEntity}/assets/{asset}/tenants/create', [AssetController::class, 'createTenant'])->name('business-entities.assets.tenants.create');
    Route::get('/business-entities/{businessEntity}/assets/{asset}/tenants/form/create', [AssetShowWorkspaceController::class, 'createTenantForm'])->name('business-entities.assets.tenants.form.create');
    Route::post('/business-entities/{businessEntity}/assets/{asset}/tenants', [AssetController::class, 'storeTenant'])->name('business-entities.assets.tenants.store');
    Route::get('/business-entities/{businessEntity}/assets/{asset}/tenants/{tenant}/edit', [AssetController::class, 'editTenant'])->name('business-entities.assets.tenants.edit');
    Route::get('/business-entities/{businessEntity}/assets/{asset}/tenants/{tenant}/form/edit', [AssetShowWorkspaceController::class, 'editTenantForm'])->name('business-entities.assets.tenants.form.edit');
    Route::patch('/business-entities/{businessEntity}/assets/{asset}/tenants/{tenant}', [AssetController::class, 'updateTenant'])->name('business-entities.assets.tenants.update');
    Route::get('/business-entities/{businessEntity}/assets/{asset}/leases/create', [AssetController::class, 'createLease'])->name('business-entities.assets.leases.create');
    Route::get('/business-entities/{businessEntity}/assets/{asset}/leases/form/create', [AssetShowWorkspaceController::class, 'createLeaseForm'])->name('business-entities.assets.leases.form.create');
    Route::post('/business-entities/{businessEntity}/assets/{asset}/leases', [AssetController::class, 'storeLease'])->name('business-entities.assets.leases.store');
    Route::get('/business-entities/{businessEntity}/assets/{asset}/leases/{lease}/edit', [AssetController::class, 'editLease'])->name('business-entities.assets.leases.edit');
    Route::get('/business-entities/{businessEntity}/assets/{asset}/leases/{lease}/form/edit', [AssetShowWorkspaceController::class, 'editLeaseForm'])->name('business-entities.assets.leases.form.edit');
    Route::patch('/business-entities/{businessEntity}/assets/{asset}/leases/{lease}', [AssetController::class, 'updateLease'])->name('business-entities.assets.leases.update');
    Route::get('/business-entities/{businessEntity}/assets/{asset}/loan-banking/form/edit', [AssetShowWorkspaceController::class, 'editLoanBankingForm'])->name('business-entities.assets.loan-banking.form.edit');
    Route::patch('/business-entities/{businessEntity}/assets/{asset}/loan-banking', [AssetShowWorkspaceController::class, 'updateLoanBanking'])->name('business-entities.assets.loan-banking.update');
    Route::get('/business-entities/{businessEntity}/assets/{asset}/move-to-trust/form', [AssetShowWorkspaceController::class, 'moveToTrustForm'])->name('business-entities.assets.move-to-trust.form');
    Route::post('/business-entities/{businessEntity}/assets/{asset}/leases/sync-from-tenants', [AssetController::class, 'syncLeasesFromTenants'])->name('business-entities.assets.leases.sync-from-tenants');
    Route::delete('/business-entities/{businessEntity}/assets/{asset}/bank-account-links/{role}', [AssetController::class, 'detachBankAccountLink'])->name('business-entities.assets.bank-account-links.destroy');
    Route::post('business-entities/{businessEntity}/assets/{asset}/invoices/create-for-lease', [AssetInvoiceController::class, 'storeForLease'])->name('assets.invoices.store-for-lease');

    // Entity Persons
    Route::resource('entity-persons', EntityPersonController::class)->only(['store', 'update']);
    Route::post('entity-persons/{entityPerson}/finalize-due-date', [EntityPersonController::class, 'finalizeDueDate'])->name('entity-persons.finalize-due-date');
    Route::post('entity-persons/{entityPerson}/extend-due-date', [EntityPersonController::class, 'extendDueDate'])->name('entity-persons.extend-due-date');
    Route::get('/business-entities/{businessEntity}/persons/workspace', [PersonsWorkspaceController::class, 'index'])->name('entities.persons.workspace');
    Route::get('/business-entities/{businessEntity}/persons/form/create', [PersonsWorkspaceController::class, 'createForm'])->name('entities.persons.form.create');
    Route::get('/business-entities/{businessEntity}/persons/{entityPerson}/form/edit', [PersonsWorkspaceController::class, 'editForm'])->name('entities.persons.form.edit');
    Route::get('/business-entities/{businessEntity}/persons/{entityPerson}/detail', [PersonsWorkspaceController::class, 'showDetail'])->name('entities.persons.detail');
    Route::delete('/business-entities/{businessEntity}/persons/{entityPerson}', [PersonsWorkspaceController::class, 'destroy'])->name('entities.persons.destroy');
    Route::get('/business-entities/{businessEntity}/assets/workspace', [AssetsWorkspaceController::class, 'index'])->name('entities.assets.workspace');
    Route::get('/business-entities/{businessEntity}/assets/form/create', [AssetsWorkspaceController::class, 'createForm'])->name('entities.assets.form.create');
    Route::get('/business-entities/{businessEntity}/assets/{asset}/form/edit', [AssetsWorkspaceController::class, 'editForm'])->name('entities.assets.form.edit');
    Route::get('/business-entities/{businessEntity}/assets/{asset}/detail', [AssetsWorkspaceController::class, 'showDetail'])->name('entities.assets.detail');
    Route::get('/business-entities/{businessEntity}/contact-lists/workspace', [ContactListsWorkspaceController::class, 'index'])->name('entities.contact-lists.workspace');
    Route::get('/business-entities/{businessEntity}/contact-lists/form/create', [ContactListsWorkspaceController::class, 'createForm'])->name('entities.contact-lists.form.create');
    Route::get('/business-entities/{businessEntity}/contact-lists/{contactList}/form/edit', [ContactListsWorkspaceController::class, 'editForm'])->name('entities.contact-lists.form.edit');
    Route::get('/business-entities/{businessEntity}/profile/form', [EntityShowWorkspaceController::class, 'profileForm'])->name('entities.profile.form');

    Route::get('/business-entities/{businessEntity}/bank-accounts/workspace', [BankAccountsWorkspaceController::class, 'index'])->name('entities.bank-accounts.workspace');
    Route::get('/business-entities/{businessEntity}/bank-accounts/attach-form', [BankAccountsWorkspaceController::class, 'attachForm'])->name('entities.bank-accounts.attach-form');
    Route::get('/business-entities/{businessEntity}/bank-accounts/form/create', [BankAccountsWorkspaceController::class, 'createForm'])->name('entities.bank-accounts.form.create');
    Route::get('/business-entities/{businessEntity}/bank-accounts/{bankAccount}/form/edit', [BankAccountsWorkspaceController::class, 'editForm'])->name('entities.bank-accounts.form.edit');
    Route::get('/business-entities/{businessEntity}/bank-account-links/{bankAccountLink}/rent-assets-form', [BankAccountsWorkspaceController::class, 'rentAssetsForm'])->name('entities.bank-account-links.rent-assets-form');
    Route::get('/business-entities/{businessEntity}/bank-account-links/{bankAccountLink}/form/edit', [BankAccountsWorkspaceController::class, 'editLinkForm'])->name('entities.bank-account-links.form.edit');

    // Person routes
    Route::get('persons', [EntityPersonController::class, 'indexPersons'])->name('persons.index');
    Route::get('/persons/workspace', [PersonsIndexWorkspaceController::class, 'workspace'])->name('persons.workspace');
    Route::get('/persons/form/create', [PersonsIndexWorkspaceController::class, 'createForm'])->name('persons.form.create');
    Route::get('persons/create', [EntityPersonController::class, 'createPerson'])->name('persons.create');
    Route::post('persons', [EntityPersonController::class, 'storePerson'])->name('persons.store');
    Route::get('persons/{person}', [EntityPersonController::class, 'showPerson'])->name('persons.show');
    Route::get('/persons/{person}/workspace/roles', [PersonShowWorkspaceController::class, 'roles'])->name('persons.workspace.roles');
    Route::get('/persons/{person}/roles/form/create', [PersonShowWorkspaceController::class, 'entityPicker'])->name('persons.roles.form.create');
    Route::get('/persons/{person}/bank-accounts/workspace', [PersonShowWorkspaceController::class, 'bankAccounts'])->name('persons.bank-accounts.workspace');
    Route::get('/persons/{person}/bank-accounts/form/create', [PersonShowWorkspaceController::class, 'createBankAccountForm'])->name('persons.bank-accounts.form.create');
    Route::get('/persons/{person}/bank-accounts/{bankAccount}/form/edit', [PersonShowWorkspaceController::class, 'editBankAccountForm'])->name('persons.bank-accounts.form.edit');

    // Bank Accounts
    Route::get('/business-entities/{businessEntity}/bank-accounts/create', [BusinessEntityController::class, 'createBankAccount'])->name('business-entities.bank-accounts.create');
    Route::get('/business-entities/{businessEntity}/bank-accounts', function ($businessEntity) {
        return redirect()->route('business-entities.show', $businessEntity)->withFragment('tab_bank_accounts');
    });
    Route::post('/business-entities/{businessEntity}/bank-accounts', [BusinessEntityController::class, 'storeBankAccount'])->name('business-entities.bank-accounts.store');
    Route::post('/business-entities/{businessEntity}/bank-accounts/assign', [BusinessEntityController::class, 'assignBankAccountToEntity'])->name('business-entities.bank-accounts.assign');
    Route::post('/business-entities/{businessEntity}/bank-account-links/{bankAccountLink}/rent-assets', [BusinessEntityController::class, 'syncRentCollectionAssets'])->name('business-entities.bank-account-links.rent-assets');
    Route::put('/business-entities/{businessEntity}/bank-account-links/{bankAccountLink}', [BusinessEntityController::class, 'updateBankAccountLink'])->name('business-entities.bank-account-links.update');
    Route::delete('/business-entities/{businessEntity}/bank-account-links/{bankAccountLink}', [BusinessEntityController::class, 'detachBankAccountLink'])->name('business-entities.bank-account-links.destroy');
    Route::get('/business-entities/{businessEntity}/bank-accounts/{bankAccount}/edit', [BusinessEntityController::class, 'editBankAccount'])->name('business-entities.bank-accounts.edit');
    Route::put('/business-entities/{businessEntity}/bank-accounts/{bankAccount}', [BusinessEntityController::class, 'updateBankAccount'])->name('business-entities.bank-accounts.update');
    Route::delete('/business-entities/{businessEntity}/bank-accounts/{bankAccount}', [BusinessEntityController::class, 'destroyBankAccount'])->name('business-entities.bank-accounts.destroy');

    // Transaction Routes
    // GET bookmarks / typed URLs used to 405 (POST-only). Send them to the entity Transactions tab.
    Route::get('business-entities/{businessEntity}/transactions', function (BusinessEntity $businessEntity) {
        return redirect()
            ->route('business-entities.show', $businessEntity)
            ->withFragment('tab_transactions');
    })->name('business-entities.transactions.index');
    Route::post('business-entities/{businessEntity}/transactions', [BusinessEntityController::class, 'storeTransaction'])->name('business-entities.transactions.store');
    Route::get('business-entities/{businessEntity}/transactions/{transaction}/edit', [BusinessEntityController::class, 'editTransaction'])->whereNumber('transaction')->name('business-entities.transactions.edit');
    Route::put('business-entities/{businessEntity}/transactions/{transaction}', [BusinessEntityController::class, 'updateTransaction'])->whereNumber('transaction')->name('business-entities.transactions.update');
    Route::delete('business-entities/{businessEntity}/transactions/{transaction}', [BusinessEntityController::class, 'destroyTransaction'])->whereNumber('transaction')->name('business-entities.transactions.destroy');

    // Balance sheet entries (non-bank capital / deposits / director loan movements)
    Route::get('business-entities/{businessEntity}/balance-sheet-entries/create', [BalanceSheetEntryController::class, 'create'])->name('business-entities.balance-sheet-entries.create');
    Route::post('business-entities/{businessEntity}/balance-sheet-entries', [BalanceSheetEntryController::class, 'store'])->name('business-entities.balance-sheet-entries.store');

    // Existing Bank Account Transaction Routes
    Route::get('/business-entities/{businessEntity}/bank-accounts/{bankAccount}/transactions/create', [BusinessEntityController::class, 'createTransaction'])->name('business-entities.bank-accounts.transactions.create');
    Route::post('/business-entities/{businessEntity}/bank-accounts/{bankAccount}/transactions', [BusinessEntityController::class, 'storeBankTransaction'])->name('business-entities.bank-accounts.transactions.store');
    Route::get('/business-entities/{businessEntity}/bank-accounts/{bankAccount}/transactions/clear', [BankAccountTransactionClearController::class, 'create'])->name('business-entities.bank-accounts.transactions.clear.create');
    Route::delete('/business-entities/{businessEntity}/bank-accounts/{bankAccount}/transactions/clear', [BankAccountTransactionClearController::class, 'destroy'])->name('business-entities.bank-accounts.transactions.clear.destroy');
    Route::get('/business-entities/{businessEntity}/bank-accounts/{bankAccount}/transactions/{transaction}', [BusinessEntityController::class, 'showTransaction'])->whereNumber('transaction')->name('business-entities.bank-accounts.transactions.show');

    // API for Bank Accounts
    Route::get('/api/business-entities/{businessEntity}/bank-accounts', [BusinessEntityController::class, 'getBankAccounts'])->name('business-entities.bank-accounts.api');

    // Chart of Accounts JSON (global list; entity in legacy URL is ignored)
    Route::get('/api/chart-of-accounts', [ChartOfAccountController::class, 'apiIndex'])->name('chart-of-accounts.api');

    // Reminder routes
    Route::resource('reminders', ReminderController::class)->only(['store', 'show', 'destroy']);
    Route::post('reminders/{reminder}/complete', [ReminderController::class, 'complete'])->name('reminders.complete');
    Route::post('reminders/{reminder}/extend', [ReminderController::class, 'extend'])->name('reminders.extend');
    Route::post('reminders/bulk-complete', [ReminderController::class, 'bulkComplete'])->name('reminders.bulk-complete');
    Route::get('/reminders', function () {
        return redirect()->route('bills-tasks.index', ['tab' => 'due']);
    });
    Route::get('/reminders/create', function () {
        return redirect()->route('bills-tasks.index', ['tab' => 'due']);
    });
    Route::get('/reminders/{reminder}/edit', function () {
        return redirect()->route('bills-tasks.index', ['tab' => 'due']);
    })->whereNumber('reminder');

    // Contact List Routes
    Route::resource('business-entities.contact-lists', ContactListController::class);

    // Email Section — static paths before /emails/{id}
    Route::get('/emails', [MailMessageController::class, 'index'])->name('emails.index');
    Route::get('/emails/upload', [MailMessageController::class, 'uploadIndex'])->name('emails.upload');
    Route::post('/emails/upload', [MailMessageController::class, 'uploadMsg'])->name('emails.upload.store');
    Route::get('/emails/drafts', [MailMessageController::class, 'drafts'])->name('emails.drafts');
    Route::delete('/emails/drafts/{draft}', [MailMessageController::class, 'destroyDraft'])->name('emails.drafts.destroy');
    Route::post('/emails/send', [MailMessageController::class, 'sendEmail'])->name('emails.send');
    Route::post('/emails/save-draft', [MailMessageController::class, 'saveDraft'])->name('emails.save-draft');
    Route::get('/emails-sync', [GmailController::class, 'sync'])->name('emails.sync');
    Route::get('/emails/{id}', [MailMessageController::class, 'show'])->whereNumber('id')->name('emails.show');
    Route::get('/emails/{id}/reply', [MailMessageController::class, 'reply'])->whereNumber('id')->name('emails.reply');
    Route::get('/emails/{id}/reply-data', [MailMessageController::class, 'getReplyData'])->whereNumber('id')->name('emails.reply-data');
    Route::post('/emails/{id}/allocate-entity', [MailMessageController::class, 'allocateToBusinessEntity'])->whereNumber('id')->name('emails.allocate.entity');
    Route::post('/emails/{id}/allocate-asset', [MailMessageController::class, 'allocateToAsset'])->whereNumber('id')->name('emails.allocate.asset');

    // Email Template Management Routes
    Route::get('/email-templates/workspace', [EmailTemplatesWorkspaceController::class, 'workspace'])->name('email-templates.workspace');
    Route::get('/email-templates/form/create', [EmailTemplatesWorkspaceController::class, 'createForm'])->name('email-templates.form.create');
    Route::get('/email-templates/{emailTemplate}/form/edit', [EmailTemplatesWorkspaceController::class, 'editForm'])->name('email-templates.form.edit');
    Route::resource('email-templates', EmailTemplateController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::get('/email-templates/create', function () {
        return redirect()->route('email-templates.index');
    });
    Route::get('/email-templates/{emailTemplate}', function () {
        return redirect()->route('email-templates.index');
    })->whereNumber('emailTemplate');
    Route::get('/email-templates/{emailTemplate}/edit', function () {
        return redirect()->route('email-templates.index');
    })->whereNumber('emailTemplate');
    Route::get('/email-templates/{emailTemplate}/preview', [EmailTemplateController::class, 'preview'])->name('email-templates.preview');
    Route::get('/email-templates-api/templates', [EmailTemplateController::class, 'getTemplates'])->name('email-templates.api');

    // Email Routes (Nested under Business Entities)
    Route::get('business-entities/{businessEntity}/compose-email-data', [BusinessEntityController::class, 'getComposeEmailData'])->name('business-entities.compose-email-data');
    Route::post('business-entities/{businessEntity}/send-email', [BusinessEntityController::class, 'sendEmail'])->name('business-entities.send-email');
    Route::get('business-entities/{businessEntity}/outgoing-files', [BusinessEntityController::class, 'outgoingFiles'])->name('business-entities.outgoing-files');
    Route::get('business-entities/{businessEntity}/email-file', [BusinessEntityController::class, 'emailStoredFile'])->name('business-entities.email-file');
    Route::post('business-entities/{businessEntity}/email-file', [BusinessEntityController::class, 'sendStoredFile'])->name('business-entities.email-file.send');

    // Accounting System Routes — chart of accounts is global; legacy nested URLs redirect
    Route::get('/business-entities/{businessEntity}/chart-of-accounts', function () {
        return redirect()
            ->route('chart-of-accounts.index')
            ->with('success', 'The chart of accounts is firm-wide — not per entity. Showing the shared chart.');
    })->name('business-entities.chart-of-accounts.index');
    Route::get('/business-entities/{businessEntity}/chart-of-accounts/create', function () {
        return redirect()
            ->route('chart-of-accounts.create')
            ->with('success', 'The chart of accounts is firm-wide — not per entity. Add accounts on the shared chart.');
    })->name('business-entities.chart-of-accounts.create');
    Route::get('/business-entities/{businessEntity}/chart-of-accounts/{chartOfAccount}/edit', function (ChartOfAccount $chartOfAccount) {
        return redirect()
            ->route('chart-of-accounts.edit', $chartOfAccount)
            ->with('success', 'The chart of accounts is firm-wide — not per entity. Editing the shared account.');
    })->name('business-entities.chart-of-accounts.edit');
    Route::get('business-entities/{businessEntity}/financial-reports/account-transactions', [FinancialReportController::class, 'accountTransactions'])->name('business-entities.financial-reports.account-transactions');
    Route::get('business-entities/{businessEntity}/financial-reports/journal-report', [FinancialReportController::class, 'journalReport'])->name('business-entities.financial-reports.journal-report');
    Route::get('business-entities/{businessEntity}/financial-reports/profit-loss', [FinancialReportController::class, 'profitLoss'])->name('business-entities.financial-reports.profit-loss');
    Route::get('business-entities/{businessEntity}/financial-reports/balance-sheet', [FinancialReportController::class, 'balanceSheet'])->name('business-entities.financial-reports.balance-sheet');
    Route::get('business-entities/{businessEntity}/financial-reports/trial-balance', [FinancialReportController::class, 'trialBalance'])->name('business-entities.financial-reports.trial-balance');
    Route::post('business-entities/{businessEntity}/ledger-lock', [LedgerLockController::class, 'update'])->name('business-entities.ledger-lock.update');
    Route::get('business-entities/{businessEntity}/financial-reports/cash-flow', [FinancialReportController::class, 'cashFlow'])->name('business-entities.financial-reports.cash-flow');
    Route::get('business-entities/{businessEntity}/financial-reports/tracking-categories', [FinancialReportController::class, 'trackingCategories'])->name('business-entities.financial-reports.tracking-categories');
    Route::get('business-entities/{businessEntity}/financial-reports/chart-of-accounts', [FinancialReportController::class, 'chartOfAccounts'])->name('business-entities.financial-reports.chart-of-accounts');
    Route::get('business-entities/{businessEntity}/financial-reports/journal-entries', [ManualJournalEntryController::class, 'index'])->name('business-entities.financial-reports.journal-entries.index');
    Route::get('business-entities/{businessEntity}/financial-reports/journal-entries/create', [ManualJournalEntryController::class, 'createForEntity'])->name('business-entities.financial-reports.journal-entries.create');
    Route::post('business-entities/{businessEntity}/financial-reports/journal-entries', [ManualJournalEntryController::class, 'storeForEntity'])->name('business-entities.financial-reports.journal-entries.store');
    Route::post('business-entities/{businessEntity}/financial-reports/opening-balances', [ManualJournalEntryController::class, 'storeOpeningBalancesForEntity'])->name('business-entities.financial-reports.opening-balances.store');
    Route::get('business-entities/{businessEntity}/financial-reports/journal-entries/{journalEntry}/edit', [ManualJournalEntryController::class, 'editForEntity'])->scopeBindings()->name('business-entities.financial-reports.journal-entries.edit');
    Route::put('business-entities/{businessEntity}/financial-reports/journal-entries/{journalEntry}', [ManualJournalEntryController::class, 'updateForEntity'])->scopeBindings()->name('business-entities.financial-reports.journal-entries.update');
    Route::post('business-entities/{businessEntity}/financial-reports/journal-entries/{journalEntry}/reverse', [ManualJournalEntryController::class, 'reverseForEntity'])->scopeBindings()->name('business-entities.financial-reports.journal-entries.reverse');
    Route::post('business-entities/{businessEntity}/financial-reports/journal-entries/{journalEntry}/void', [ManualJournalEntryController::class, 'voidForEntity'])->scopeBindings()->name('business-entities.financial-reports.journal-entries.void');
    Route::post('business-entities/{businessEntity}/financial-reports/journal-entries/{journalEntry}/attachments', [ManualJournalEntryController::class, 'attachForEntity'])->scopeBindings()->name('business-entities.financial-reports.journal-entries.attachments');
    Route::get('business-entities/{businessEntity}/financial-reports/journal-entries/{journalEntry}', [ManualJournalEntryController::class, 'show'])->scopeBindings()->name('business-entities.financial-reports.journal-entries.show');

    // Invoice Routes
    Route::get('business-entities/{businessEntity}/invoices/suggest-number', [InvoiceController::class, 'suggestNumber'])
        ->name('business-entities.invoices.suggest-number');
    Route::resource('business-entities.invoices', InvoiceController::class);
    Route::get('business-entities/{businessEntity}/invoices/{invoice}/download', [InvoiceController::class, 'download'])->name('business-entities.invoices.download');
    Route::get('business-entities/{businessEntity}/invoices/{invoice}/post', [InvoiceController::class, 'postRedirect'])->name('business-entities.invoices.post.get');
    Route::post('business-entities/{businessEntity}/invoices/{invoice}/post', [InvoiceController::class, 'post'])->name('business-entities.invoices.post');
    Route::post('business-entities/{businessEntity}/invoices/{invoice}/unpost', [InvoiceController::class, 'unpost'])->name('business-entities.invoices.unpost');
    Route::post('business-entities/{businessEntity}/invoices/{invoice}/record-payment', [InvoiceController::class, 'recordPayment'])->name('business-entities.invoices.record-payment');
    Route::post('business-entities/{businessEntity}/invoices/{invoice}/remind', [InvoiceController::class, 'remind'])->name('business-entities.invoices.remind');
    Route::get('business-entities/{businessEntity}/invoices/{invoice}/email', [InvoiceController::class, 'email'])->name('business-entities.invoices.email');
    Route::post('business-entities/{businessEntity}/invoices/{invoice}/send', [InvoiceController::class, 'send'])->name('business-entities.invoices.send');

    // Tracking Categories Routes
    Route::resource('business-entities.tracking-categories', TrackingCategoryController::class);
    Route::resource('business-entities.tracking-categories.tracking-sub-categories', TrackingSubCategoryController::class)->except(['index', 'show']);

    // Rent Invoice Routes
    Route::get('business-entities/{businessEntity}/rent-invoices', [RentInvoiceController::class, 'index'])->name('business-entities.rent-invoices.index');
    Route::post('business-entities/{businessEntity}/rent-invoices/preview-bulk', [RentInvoiceController::class, 'previewBulk'])->name('business-entities.rent-invoices.preview-bulk');
    Route::post('business-entities/{businessEntity}/rent-invoices/generate-all', [RentInvoiceController::class, 'generateAll'])->name('business-entities.rent-invoices.generate-all');
    Route::post('business-entities/{businessEntity}/rent-invoices/generate-lease/{lease}', [RentInvoiceController::class, 'generateForLease'])->name('business-entities.rent-invoices.generate-lease');
    Route::put('business-entities/{businessEntity}/rent-invoices/leases/{lease}/workflow', [RentInvoiceController::class, 'updateWorkflow'])->name('business-entities.rent-invoices.workflow.update');
    Route::get('business-entities/{businessEntity}/rent-invoices/preview/{lease}', [RentInvoiceController::class, 'preview'])->name('business-entities.rent-invoices.preview');
    Route::get('business-entities/{businessEntity}/rent-invoices/suite-assets', [RentInvoiceController::class, 'getSuiteAssets'])->name('business-entities.rent-invoices.suite-assets');
    Route::get('business-entities/{businessEntity}/rent-invoices/upcoming', [RentInvoiceController::class, 'getUpcomingInvoices'])->name('business-entities.rent-invoices.upcoming');

    // Global chart of accounts (single shared GL for all entities)
    Route::resource('chart-of-accounts', ChartOfAccountController::class)->except(['show']);
    Route::get('/vendors/workspace', [VendorsWorkspaceController::class, 'workspace'])->name('vendors.workspace');
    Route::get('/vendors/form/create', [VendorsWorkspaceController::class, 'createForm'])->name('vendors.form.create');
    Route::get('/vendors/{vendor}/form/edit', [VendorsWorkspaceController::class, 'editForm'])->name('vendors.form.edit');
    Route::resource('vendors', VendorController::class);
    Route::post('vendors/auto-link-all', [VendorController::class, 'autoLinkAll'])->name('vendors.auto-link-all');
    Route::post('vendors/sync-all-names', [VendorController::class, 'syncAllNames'])->name('vendors.sync-all-names');
    Route::post('vendors/resolve-unlinked', [VendorController::class, 'resolveUnlinked'])->name('vendors.resolve-unlinked');
    Route::post('vendors/{vendor}/link-transactions', [VendorController::class, 'linkTransactions'])->name('vendors.link-transactions');
    Route::post('vendors/{vendor}/merge', [VendorController::class, 'merge'])->name('vendors.merge');
    Route::get('/bank-accounts', [BusinessEntityController::class, 'bankAccountsIndex'])->name('bank-accounts.index');
    Route::get('/bank-accounts/overview', [BankAccountsOverviewController::class, 'show'])->name('bank-accounts.overview');
    Route::get('/bank-accounts/rules', [BankReconciliationRuleController::class, 'index'])->name('bank-accounts.rules.index');
    Route::post('/bank-accounts/rules', [BankReconciliationRuleController::class, 'store'])->name('bank-accounts.rules.store');
    Route::put('/bank-accounts/rules/{bankReconciliationRule}', [BankReconciliationRuleController::class, 'update'])->name('bank-accounts.rules.update');
    Route::post('/bank-accounts/rules/{bankReconciliationRule}/move', [BankReconciliationRuleController::class, 'move'])->name('bank-accounts.rules.move');
    Route::delete('/bank-accounts/rules/{bankReconciliationRule}', [BankReconciliationRuleController::class, 'destroy'])->name('bank-accounts.rules.destroy');
    Route::get('/bank-accounts/workspace', [BankAccountPanelController::class, 'portfolioWorkspace'])->name('bank-accounts.workspace');
    Route::get('/bank-accounts/form/create', [BankAccountPanelController::class, 'portfolioCreateForm'])->name('bank-accounts.form.create');
    Route::get('/bank-accounts/{bankAccount}/form/edit', [BankAccountPanelController::class, 'portfolioEditForm'])->name('bank-accounts.form.edit');
    Route::get('/bank-accounts/create', [BusinessEntityController::class, 'createPortfolioBankAccount'])->name('bank-accounts.create');
    Route::post('/bank-accounts', [BusinessEntityController::class, 'storePortfolioBankAccount'])->name('bank-accounts.store');
    Route::get('/bank-accounts/{bankAccount}/edit', [BusinessEntityController::class, 'editPortfolioBankAccount'])->name('bank-accounts.edit');
    Route::put('/bank-accounts/{bankAccount}', [BusinessEntityController::class, 'updatePortfolioBankAccount'])->name('bank-accounts.update');
    Route::delete('/bank-accounts/{bankAccount}', [BusinessEntityController::class, 'destroyPortfolioBankAccount'])->name('bank-accounts.destroy');
    Route::get('/bank-accounts/{bankAccount}/reveal-account-number', [BusinessEntityController::class, 'revealBankAccountNumber'])->name('bank-accounts.reveal-account-number');
    Route::get('/bank-accounts/{bankAccount}/statements', [BankAccountStatementController::class, 'index'])->name('bank-accounts.statements.index');
    Route::post('/bank-accounts/{bankAccount}/statements', [BankAccountStatementController::class, 'store'])->name('bank-accounts.statements.store');
    Route::get('/bank-accounts/{bankAccount}/statements/{bankAccountStatement}/download', [BankAccountStatementController::class, 'download'])->name('bank-accounts.statements.download');
    Route::delete('/bank-accounts/{bankAccount}/statements/{bankAccountStatement}', [BankAccountStatementController::class, 'destroy'])->name('bank-accounts.statements.destroy');
    Route::get('/bank-accounts/{bankAccount}/transactions', [BankAccountTransactionController::class, 'index'])->name('bank-accounts.transactions.index');
    Route::get('/bank-accounts/{bankAccount}/transactions/page', [BankAccountTransactionController::class, 'page'])->name('bank-accounts.transactions.page');
    Route::get('/bank-accounts/{bankAccount}/unmatched-lines', [BankAccountTransactionController::class, 'unmatchedLinesPage'])->name('bank-accounts.unmatched-lines.page');
    Route::post('/bank-accounts/{bankAccount}/import/preview', [BankAccountImportController::class, 'preview'])->name('bank-accounts.import.preview');
    Route::post('/bank-accounts/{bankAccount}/import/process', [BankAccountImportController::class, 'process'])->name('bank-accounts.import.process');
    Route::get('/bank-accounts/{bankAccount}/import/unmatched', [BankAccountImportController::class, 'unmatched'])->name('bank-accounts.import.unmatched');
    Route::post('/bank-accounts/{bankAccount}/import/apply', [BankAccountImportController::class, 'apply'])->name('bank-accounts.import.apply');
    Route::post('/bank-accounts/{bankAccount}/import/entries/{entry}/note', [BankAccountImportController::class, 'saveEntryNote'])->name('bank-accounts.import.entry-note');
    Route::post('/bank-accounts/{bankAccount}/import/entries/{entry}/attachments', [BankAccountImportController::class, 'storeEntryAttachments'])->name('bank-accounts.import.entry-attachments.store');
    Route::post('/bank-accounts/{bankAccount}/import/entries/{entry}/attachments/remove', [BankAccountImportController::class, 'removeEntryAttachment'])->name('bank-accounts.import.entry-attachments.remove');
    Route::post('/bank-accounts/{bankAccount}/import/recode', [BankAccountImportController::class, 'recode'])->name('bank-accounts.import.recode');
    Route::post('/bank-accounts/{bankAccount}/import/unmatch', [BankAccountImportController::class, 'unmatch'])->name('bank-accounts.import.unmatch');
    Route::post('/bank-accounts/{bankAccount}/import/remove-and-redo', [BankAccountImportController::class, 'removeAndRedo'])->name('bank-accounts.import.remove-and-redo');
    Route::post('/bank-accounts/{bankAccount}/import/clear-entries', [BankAccountImportController::class, 'destroyEntries'])->name('bank-accounts.import.clear-entries');
    Route::get('/transactions', [BusinessEntityController::class, 'transactionsIndex'])->name('transactions.index');
    Route::get('/transactions/{transaction}', [BusinessEntityController::class, 'showPortfolioTransaction'])->whereNumber('transaction')->name('transactions.show');
    Route::get('/invoices', [InvoiceController::class, 'index'])->name('invoices.index');
    Route::get('/invoices/create', [InvoiceController::class, 'createPortfolio'])->name('invoices.create');
    Route::get('/financial-reports', [FinancialReportController::class, 'index'])->name('financial-reports.index');
    Route::get('/financial-reports/entity-summary', [FinancialReportController::class, 'entitySummaryHub'])->name('financial-reports.entity-summary');
    Route::get('/financial-reports/profit-loss', [FinancialReportController::class, 'profitLossHub'])->name('financial-reports.profit-loss');
    Route::get('/financial-reports/gst', [FinancialReportController::class, 'gstHub'])->name('financial-reports.gst');
    Route::get('/financial-reports/balance-sheet', [FinancialReportController::class, 'balanceSheetHub'])->name('financial-reports.balance-sheet');
    Route::get('/financial-reports/trial-balance', [FinancialReportController::class, 'trialBalanceHub'])->name('financial-reports.trial-balance');
    Route::get('/financial-reports/cash-flow', [FinancialReportController::class, 'cashFlowHub'])->name('financial-reports.cash-flow');
    Route::get('/financial-reports/account-transactions', [FinancialReportController::class, 'accountTransactionsHub'])->name('financial-reports.account-transactions');
    Route::get('/financial-reports/journal-report', [FinancialReportController::class, 'journalReportHub'])->name('financial-reports.journal-report');
    Route::get('/financial-reports/tracking-categories', [FinancialReportController::class, 'trackingCategoriesHub'])->name('financial-reports.tracking-categories');
    Route::get('/financial-reports/journal-entries', [ManualJournalEntryController::class, 'indexHub'])->name('financial-reports.journal-entries.index');
    Route::get('/financial-reports/journal-entries/create', [ManualJournalEntryController::class, 'create'])->name('financial-reports.journal-entries.create');
    Route::post('/financial-reports/journal-entries', [ManualJournalEntryController::class, 'store'])->name('financial-reports.journal-entries.store');
    Route::get('/financial-reports/journal-entries/{journalEntry}/edit', [ManualJournalEntryController::class, 'editHub'])->name('financial-reports.journal-entries.edit');
    Route::put('/financial-reports/journal-entries/{journalEntry}', [ManualJournalEntryController::class, 'updateHub'])->name('financial-reports.journal-entries.update');
    Route::post('/financial-reports/journal-entries/{journalEntry}/reverse', [ManualJournalEntryController::class, 'reverseHub'])->name('financial-reports.journal-entries.reverse');
    Route::post('/financial-reports/journal-entries/{journalEntry}/void', [ManualJournalEntryController::class, 'voidHub'])->name('financial-reports.journal-entries.void');
    Route::post('/financial-reports/journal-entries/{journalEntry}/attachments', [ManualJournalEntryController::class, 'attachHub'])->name('financial-reports.journal-entries.attachments');
    Route::get('/financial-reports/journal-entries/{journalEntry}', [ManualJournalEntryController::class, 'showHub'])->name('financial-reports.journal-entries.show');
    Route::post('/financial-reports/opening-balances', [ManualJournalEntryController::class, 'storeOpeningBalances'])->name('financial-reports.opening-balances.store');
    Route::redirect('/financial-reports/fleet-register', '/financial-reports/car-register');
    Route::get('/financial-reports/car-register', [CarReportController::class, 'carRegister'])->name('financial-reports.car-register');
    Route::redirect('/financial-reports/compliance-gaps', '/financial-reports/ato-lodgements');
    Route::get('/financial-reports/ato-lodgements', [ComplianceReportController::class, 'atoLodgements'])->name('financial-reports.ato-lodgements');
    Route::get('/financial-reports/asset-summary', [PropertyReportController::class, 'assetSummary'])->name('financial-reports.asset-summary');
    Route::get('/financial-reports/aged-receivables', [AgedReceivablesReportController::class, 'index'])->name('financial-reports.aged-receivables');
    Route::get('/financial-reports/aged-payables', [AgedPayablesReportController::class, 'index'])->name('financial-reports.aged-payables');
    Route::get('/portfolio', [PropertyReportController::class, 'portfolio'])->name('portfolio.index');
    Route::get('/business-entities/{businessEntity}/assets/{asset}/financials', [PropertyReportController::class, 'show'])->name('assets.financials');
});

Route::middleware(['auth', '2fa.enrolled', '2fa.verified', 'super.admin'])->group(function () {
    Route::get('/admin/users', [UserManagementController::class, 'index'])->name('admin.users.index');
    Route::get('/admin/users/workspace', [AdminUsersWorkspaceController::class, 'workspace'])->name('admin.users.workspace');
    Route::get('/admin/users/form/create', [AdminUsersWorkspaceController::class, 'createForm'])->name('admin.users.form.create');
    Route::get('/admin/users/{user}/form/password', [AdminUsersWorkspaceController::class, 'passwordForm'])->name('admin.users.form.password');
    Route::get('/admin/users/create', [UserManagementController::class, 'create'])->name('admin.users.create');
});

Route::middleware(['auth', '2fa.enrolled', '2fa.verified', 'super.admin', 'password.confirm'])->group(function () {
    Route::post('/admin/users', [UserManagementController::class, 'store'])->name('admin.users.store');
    Route::patch('/admin/users/{user}/activate', [UserManagementController::class, 'activate'])->name('admin.users.activate');
    Route::patch('/admin/users/{user}/deactivate', [UserManagementController::class, 'deactivate'])->name('admin.users.deactivate');
    Route::patch('/admin/users/{user}/password', [UserManagementController::class, 'updatePassword'])->name('admin.users.password');
    Route::delete('/admin/users/{user}', [UserManagementController::class, 'destroy'])->name('admin.users.destroy');
});

require __DIR__.'/auth.php';
