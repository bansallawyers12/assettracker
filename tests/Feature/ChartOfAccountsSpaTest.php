<?php

use Tests\TestCase;

uses(TestCase::class);

it('renders the chart of accounts page as an alpine spa', function () {
    $index = file_get_contents(resource_path('views/chart-of-accounts/index.blade.php'));
    $controller = file_get_contents(app_path('Http/Controllers/ChartOfAccountController.php'));

    expect($index)->toContain('chartOfAccountsSpa')
        ->and($index)->toContain('openCreate()')
        ->and($index)->toContain('openEdit(account)')
        ->and($index)->toContain('saveAccount()')
        ->and($index)->toContain('confirmDelete(account)')
        ->and($index)->toContain('Add account')
        ->and($index)->toContain('Filters')
        ->and($index)->toContain('filtersOpen')
        ->and($index)->toContain('coa-filters-panel')
        ->and($index)->toContain('filteredAccounts')
        ->and($index)->toContain('reportPlacementHints')
        ->and($index)->toContain('reportPlacementHint')
        ->and($index)->toContain('isSystemAccount')
        ->and($index)->toContain('is_system_account')
        ->and($index)->toContain('System account — code, type, and category are fixed for posting and reports.')
        ->and($index)->toContain('journal line counts')
        ->and($index)->toContain('current_balance')
        ->and($index)->toContain('Firm-wide')
        ->and($index)->toContain('1150 Deposits Paid')
        ->and($index)->toContain('Search code or name')
        ->and($index)->toContain('ledgerUrl(account)')
        ->and($index)->toContain('showWorkspaceConfirm')
        ->and($index)->toContain('categoryKeysByType')
        ->and($index)->toContain('Entity-only')
        ->and($index)->toContain('canMutate')
        ->and($controller)->toContain('expectsJson()')
        ->and($controller)->toContain('accountPayload')
        ->and($controller)->toContain('is_system_account')
        ->and($controller)->toContain('reportPlacementHints')
        ->and($controller)->toContain('isSystemAccount')
        ->and($controller)->not->toContain("'opening_balance' => 'nullable|numeric'")
        ->and($controller)->toContain("['panel' => 'create']")
        ->and($controller)->toContain("'panel' => 'edit'")
        ->and($controller)->toContain('can_delete');
});

it('keeps create and edit named routes while funneling into the spa', function () {
    expect(route('chart-of-accounts.create'))->toContain('/chart-of-accounts/create')
        ->and(route('chart-of-accounts.edit', 1))->toContain('/chart-of-accounts/1/edit')
        ->and(route('chart-of-accounts.store'))->toContain('/chart-of-accounts')
        ->and(route('chart-of-accounts.destroy', 1))->toContain('/chart-of-accounts/1');
});

it('does not expose stored balances in the SPA account payload keys', function () {
    $model = file_get_contents(app_path('Models/ChartOfAccount.php'));
    $payloadStart = strpos($model, 'public function toSpaPayload');
    expect($payloadStart)->not->toBeFalse();
    $payload = substr($model, $payloadStart);

    expect($payload)->toContain("'journal_lines_count' => \$displayJournalLines")
        ->and($payload)->toContain("'can_delete' => ! \$this->isProtectedFromDeletion()")
        ->and($payload)->toContain('&& $deleteJournalLines === 0')
        ->and($payload)->not->toContain('current_balance')
        ->and($payload)->not->toContain('opening_balance');
});

it('supports entity context while keeping firm mutation endpoints', function () {
    $index = file_get_contents(resource_path('views/chart-of-accounts/index.blade.php'));
    $reportController = file_get_contents(app_path('Http/Controllers/FinancialReportController.php'));

    expect($index)->toContain('preserveJournalCountsOnSave')
        ->and($index)->toContain('businessEntityId')
        ->and($index)->toContain('payload.business_entity_id')
        ->and($reportController)->toContain("view('chart-of-accounts.index'")
        ->and($reportController)->toContain("route('chart-of-accounts.store')")
        ->and($reportController)->toContain('firm_journal_lines_count')
        ->and($reportController)->toContain("where('business_entity_id', \$entityId)")
        ->and($reportController)->toContain('toSpaPayload')
        ->and($reportController)->toContain('parentOptionsForEntity');

    $coaController = file_get_contents(app_path('Http/Controllers/ChartOfAccountController.php'));
    expect($coaController)->toContain('->firmWide()')
        ->and($coaController)->toContain('resolveAccountOwnerEntity');
});
