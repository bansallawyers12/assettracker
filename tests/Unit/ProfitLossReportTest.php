<?php

use App\Console\Commands\RepostPaidTransactionJournals;
use Tests\TestCase;

uses(TestCase::class);

it('uses paid_at for booking entity journal entry_date when paid', function () {
    $source = file_get_contents(app_path('Services/TransactionPostingService.php'));

    expect($source)->toContain('function journalEntryDateFor')
        ->and($source)->toContain('return $transaction->paid_at ?? $transaction->date;')
        ->and($source)->toContain('$entry->entry_date = $this->journalEntryDateFor($transaction);');
});

it('copies transaction tracking categories onto auto-posted journal lines', function () {
    $source = file_get_contents(app_path('Services/TransactionPostingService.php'));

    expect($source)->toContain("'tracking_category_id' => \$transaction->tracking_category_id")
        ->and($source)->toContain("'tracking_sub_category_id' => \$transaction->tracking_sub_category_id");
});

it('reposts when tracking categories change on a transaction', function () {
    $source = file_get_contents(app_path('Observers/TransactionObserver.php'));

    expect($source)->toContain("'tracking_category_id'")
        ->and($source)->toContain("'tracking_sub_category_id'");
});

it('seeds interest expense account 7500 in the canonical chart', function () {
    $source = file_get_contents(database_path('seeders/ChartOfAccountSeeder.php'));

    expect($source)->toContain("['7500', 'Interest Expense'")
        ->and(config('financial.report_accounts.interest_expense'))->toBe('7500');
});

it('maps loan interest to configured interest expense account', function () {
    $source = file_get_contents(app_path('Services/TransactionPostingService.php'));

    expect($source)->toContain("config('financial.report_accounts.interest_expense'");
});

it('supports hiding zero-balance accounts on entity profit and loss', function () {
    $source = file_get_contents(app_path('Services/FinancialReportService.php'));

    expect($source)->toContain('function generateProfitLoss')
        ->and($source)->toContain('bool $hideZeroBalances = true')
        ->and($source)->toContain('hide_zero_balances');
});

it('defaults profit and loss to hide zero balances unless show_zeros is set', function () {
    $controller = file_get_contents(app_path('Http/Controllers/FinancialReportController.php'));
    $view = file_get_contents(resource_path('views/financial-reports/profit-loss.blade.php'));

    expect($controller)->toContain('$hideZeroBalances = ! $request->boolean(\'show_zeros\');')
        ->and($view)->toContain('name="show_zeros"')
        ->and($view)->toContain('posted journal entries')
        ->and($view)->toContain('data-pnl-paid-basis-notice')
        ->and($view)->toContain('Paid basis')
        ->and($view)->toContain('data-pnl-unpaid-transactions')
        ->and($view)->toContain("\$unpaidTransactionsQuery['scope'] = 'all'")
        ->and($view)->toContain('name="columns"')
        ->and($view)->toContain('By month');
});

it('links profit and loss account amounts to account transactions for current and prior periods', function () {
    $view = file_get_contents(resource_path('views/financial-reports/profit-loss.blade.php'));
    $cells = file_get_contents(resource_path('views/financial-reports/partials/comparative-amount-cells.blade.php'));

    expect($view)->toContain('data-report-account-amount-link')
        ->and($view)->toContain('ComparativeFinancialReport::priorYearPeriod')
        ->and($view)->toContain("'currentUrl' => \$currentAccountUrl")
        ->and($view)->toContain("'priorUrl' => \$priorAccountUrl")
        ->and($cells)->toContain("'currentUrl' => null")
        ->and($cells)->toContain("'priorUrl' => null")
        ->and($cells)->toContain('data-report-account-amount-link');
});

it('supports consolidated profit and loss drill-down', function () {
    $service = file_get_contents(app_path('Services/FinancialReportService.php'));
    $controller = file_get_contents(app_path('Http/Controllers/FinancialReportController.php'));
    $view = file_get_contents(resource_path('views/financial-reports/profit-loss.blade.php'));
    $banner = file_get_contents(resource_path('views/financial-reports/partials/consolidated-drill-down-banner.blade.php'));

    expect($service)->toContain('function generateProfitLossEntityBreakdown')
        ->and($controller)->toContain('generateProfitLossEntityBreakdown')
        ->and($view)->toContain('consolidated-drill-down-banner')
        ->and($view)->toContain('profit-loss-entity-breakdown')
        ->and($view)->toContain('financial-reports.account-transactions')
        ->and($banner)->toContain('data-consolidated-report-notice')
        ->and($banner)->toContain('data-consolidated-no-elimination')
        ->and($banner)->toContain('no intercompany elimination');
});

it('shows balance sheet as-of shortcuts including last financial year', function () {
    $view = file_get_contents(resource_path('views/financial-reports/balance-sheet.blade.php'));

    expect($view)->toContain('FinancialYear::asOfShortcuts')
        ->and($view)->toContain("route('financial-reports.balance-sheet'")
        ->and($view)->toContain('data-bs-gl-basis-notice')
        ->and($view)->toContain('data-bs-bank-memo-notice')
        ->and($view)->toContain('data-bs-cross-entity-cash-notice')
        ->and($view)->toContain('data-bs-bank-memo-footnote')
        ->and($view)->toContain('data-bs-director-loan-gl-hint')
        ->and($view)->toContain('Bank-received operating income')
        ->and($view)->toContain('Unallocated / reconciliation difference')
        ->and($view)->toContain('Parent 1100 is the posted GL total');
});

it('supports consolidated balance sheet drill-down', function () {
    $service = file_get_contents(app_path('Services/FinancialReportService.php'));
    $controller = file_get_contents(app_path('Http/Controllers/FinancialReportController.php'));
    $view = file_get_contents(resource_path('views/financial-reports/balance-sheet.blade.php'));

    expect($service)->toContain('function generateBalanceSheetEntityBreakdown')
        ->and($controller)->toContain('generateBalanceSheetEntityBreakdown')
        ->and($view)->toContain('consolidated-drill-down-banner')
        ->and($view)->toContain('balance-sheet-entity-breakdown')
        ->and($view)->toContain('financial-reports.account-transactions');
});

it('shows account transactions quick date shortcuts including financial years', function () {
    $view = file_get_contents(resource_path('views/financial-reports/account-transactions.blade.php'));

    expect($view)->toContain('Quick period shortcuts')
        ->and($view)->toContain('FinancialYear::monthShortcuts')
        ->and($view)->toContain('FinancialYear::periodShortcuts')
        ->and($view)->toContain("route('financial-reports.account-transactions'")
        ->and($view)->toContain("\$merge['account_ids'] = \$accountIds");
});

it('shows tracking categories quick date shortcuts including financial years', function () {
    $view = file_get_contents(resource_path('views/financial-reports/tracking-categories.blade.php'));

    expect($view)->toContain('FinancialYear::monthShortcuts')
        ->and($view)->toContain('FinancialYear::periodShortcuts')
        ->and($view)->toContain("route('financial-reports.tracking-categories'");
});

it('persists optional tracking on manual journal lines', function () {
    $service = file_get_contents(app_path('Services/ManualJournalEntryService.php'));
    $controller = file_get_contents(app_path('Http/Controllers/ManualJournalEntryController.php'));

    expect($service)->toContain("'tracking_category_id' => \$line['tracking_category_id'] ?? null")
        ->and($controller)->toContain('lines.*.tracking_category_id');
});

it('validates manual journal tracking belongs to the selected entity', function () {
    $controller = file_get_contents(app_path('Http/Controllers/ManualJournalEntryController.php'));

    expect($controller)->toContain('function validateManualJournalTracking')
        ->and($controller)->toContain('tracking category does not belong to this entity');
});

it('registers a command to re-post paid transaction journals', function () {
    expect(class_exists(RepostPaidTransactionJournals::class))->toBeTrue();

    $source = file_get_contents(app_path('Console/Commands/RepostPaidTransactionJournals.php'));

    expect($source)->toContain('journals:repost-paid-transactions')
        ->and($source)->toContain("where('payment_status', 'paid')");
});
