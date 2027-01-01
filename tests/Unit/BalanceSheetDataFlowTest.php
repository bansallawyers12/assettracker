<?php

use App\Models\ChartOfAccount;
use App\Models\Transaction;
use App\Services\BankStatementApplyService;
use App\Services\ManualJournalEntryService;
use App\Services\TransactionPostingService;
use Tests\TestCase;

uses(TestCase::class);

it('maps director loan transaction types to GL posting in TransactionPostingService', function () {
    $source = file_get_contents(app_path('Services/TransactionPostingService.php'));

    expect($source)->toContain('function buildDirectorLoanBookingLines')
        ->and($source)->toContain('function isDirectorLoanTransactionType')
        ->and($source)->toContain("'director_loan_in' => \$this->ensureDirectorLoanAccount()")
        ->and($source)->not->toContain("'director_loan_in' => null");
});

it('resolves GST receivable from dedicated asset account config', function () {
    $source = file_get_contents(app_path('Services/TransactionPostingService.php'));

    expect($source)->toContain("'gst_receivable' => \$this->ensureGstReceivableAccount()")
        ->and($source)->toContain("\$this->findByName('GST Receivable')")
        ->and($source)->toContain("config('financial.report_accounts.gst_receivable'");
});

it('maps loan repayments to long term loans account config', function () {
    $source = file_get_contents(app_path('Services/TransactionPostingService.php'));

    expect($source)->toContain("'loan_repayments' => \$this->ensureLongTermLoansAccount()")
        ->and($source)->toContain("config('financial.report_accounts.long_term_loans'");
});

it('includes director loan transaction GL on balance sheet manual 2500 balance', function () {
    $source = file_get_contents(app_path('Services/FinancialReportService.php'));
    $accountTx = file_get_contents(resource_path('views/financial-reports/account-transactions.blade.php'));

    expect($source)->toContain('directorLoanExplicitTransactionTypes')
        ->and($source)->toContain('whereHasMorph(\'source\', [Transaction::class]')
        ->and($source)->toContain('directorFundsOperatingTransactionsForLoanReport')
        ->and($source)->toContain("'is_director_entity_loan' => true")
        ->and($accountTx)->toContain('data-director-loan-rebuild-notice')
        ->and($accountTx)->toContain('is_director_entity_loan')
        ->and($accountTx)->toContain('trust the BS figure')
        ->and($accountTx)->toContain('Bank-received income is never synthesised')
        ->and($source)->toContain('isBankReceivedOperatingIncomeForDirectorLoanReport');
});

it('links balance sheet account amounts and leaves computed earnings and bank memo rows unlinked', function () {
    $view = file_get_contents(resource_path('views/financial-reports/balance-sheet.blade.php'));

    expect($view)->toContain('data-report-account-amount-link')
        ->and($view)->toContain('ComparativeFinancialReport::priorAsOf')
        ->and($view)->toContain("'currentUrl' => \$currentAccountUrl")
        ->and($view)->toContain("'priorUrl' => \$priorAccountUrl")
        ->and($view)->toContain('data-bs-director-loan-gl-hint')
        ->and($view)->toContain('$isComputedEquity')
        ->and($view)->toContain('Unallocated / reconciliation difference');
});

it('links cash flow account names and amounts to account transactions', function () {
    $view = file_get_contents(resource_path('views/financial-reports/cash-flow.blade.php'));

    expect($view)->toContain('$accountTransactionsUrl')
        ->and($view)->toContain('data-report-account-amount-link')
        ->and($view)->toContain('financial-reports.account-transactions');
});

it('explains cash flow is GL-derived and capitalised loan charges are non-cash', function () {
    $view = file_get_contents(resource_path('views/financial-reports/cash-flow.blade.php'));
    $service = file_get_contents(app_path('Services/FinancialReportService.php'));

    expect($view)->toContain('data-cash-flow-capitalisation-notice')
        ->and($view)->toContain('data-cash-flow-offset-notice')
        ->and($view)->toContain('derived from posted journal movements')
        ->and($view)->toContain('Rental Income')
        ->and($view)->toContain('actually received')
        ->and($view)->toContain('PAYG Payable')
        ->and($view)->toContain('capitalise')
        ->and($view)->toContain('Offset ↔ loan')
        ->and($view)->toContain('consolidated-drill-down-banner')
        ->and($service)->toContain('function generateCashFlow')
        ->and($service)->toContain("'operating_activities'")
        ->and($service)->toContain("'financing_activities'");
});

it('anchors report entity scope Tom Select dropdowns to body to avoid clipping', function () {
    $picker = file_get_contents(resource_path('views/components/report-entity-scope-picker.blade.php'));
    $shell = file_get_contents(resource_path('views/components/report-shell.blade.php'));
    $tom = file_get_contents(resource_path('js/tomselect-init.js'));

    expect($picker)->toContain('data-tomselect-dropdown-parent="body"')
        ->and(substr_count($picker, 'data-tomselect-dropdown-parent="body"'))->toBeGreaterThanOrEqual(2)
        ->and($shell)->toContain('overflow-visible')
        ->and($tom)->toContain('[data-report-entity-scope-picker]')
        ->and($tom)->toContain("return 'body'");
});

it('documents manual journal entry service and routes', function () {
    expect(class_exists(ManualJournalEntryService::class))->toBeTrue();

    $routes = file_get_contents(base_path('routes/web.php'));

    expect($routes)->toContain('financial-reports.journal-entries.index')
        ->and($routes)->toContain('financial-reports.journal-entries.create')
        ->and($routes)->toContain('financial-reports.journal-entries.show')
        ->and($routes)->toContain('business-entities.financial-reports.journal-entries.index')
        ->and($routes)->toContain('financial-reports.opening-balances.store');
});

it('keeps imported director, bank-loan, and equity funding types distinct', function () {
    $service = app(BankStatementApplyService::class);
    $directorLoan = new ChartOfAccount(['account_code' => '2500', 'account_type' => 'liability']);
    $longTermLoan = new ChartOfAccount(['account_code' => '4000', 'account_type' => 'liability']);
    $shareCapital = new ChartOfAccount(['account_code' => '3200', 'account_type' => 'equity']);

    expect($service->mapTransactionType($directorLoan, 1000))->toBe('director_loan_in')
        ->and($service->mapTransactionType($directorLoan, -1000))->toBe('director_loan_out')
        ->and($service->mapTransactionType($longTermLoan, 1000))->toBe('loan_drawdown')
        ->and($service->mapTransactionType($shareCapital, 1000))->toBe('equity_contribution')
        ->and(Transaction::allTypes())->toHaveKeys(['loan_drawdown', 'equity_contribution']);
});

it('supports invoice unpost when no payment recorded', function () {
    $service = file_get_contents(app_path('Services/InvoicePostingService.php'));
    $controller = file_get_contents(app_path('Http/Controllers/InvoiceController.php'));

    expect($service)->toContain('function unpost')
        ->and($service)->toContain('hasPaymentAllocations')
        ->and($controller)->toContain('function unpost');
});

it('seeds balance sheet foundation accounts', function () {
    $seeder = file_get_contents(database_path('seeders/ChartOfAccountSeeder.php'));

    expect($seeder)->toContain("'1140', 'GST Receivable'")
        ->and($seeder)->toContain("'4000', 'Long Term Loans'")
        ->and($seeder)->toContain("'3190', 'Opening Balance Equity'")
        ->and($seeder)->toContain("'1590', 'Accumulated Depreciation'");
});

it('stores chart_of_account_id on bank statement created transactions', function () {
    $migration = database_path('migrations/2026_08_10_120000_add_chart_of_account_id_to_transactions_table.php');

    expect(file_exists($migration))->toBeTrue()
        ->and(file_get_contents($migration))->toContain('chart_of_account_id');

    $apply = file_get_contents(app_path('Services/BankStatementApplyService.php'));
    expect($apply)->toContain("'chart_of_account_id' => \$chartAccountId");
});

it('keeps explicit director loan types on account 2500 despite a stale chart account override', function () {
    $service = app(TransactionPostingService::class);
    $method = (new ReflectionClass($service))->getMethod('shouldUseDirectorLoanBookingLines');
    $transaction = new Transaction([
        'transaction_type' => 'director_loan_in',
        'chart_of_account_id' => 4000,
    ]);

    expect($method->invoke($service, $transaction))->toBeTrue();
});

it('ignores chart_of_account_id overrides that flip P&L types onto balance-sheet accounts', function () {
    $service = app(TransactionPostingService::class);
    $method = (new ReflectionClass($service))->getMethod('chartOverrideCompatibleWithMappedAccount');

    $expense = new ChartOfAccount(['account_type' => 'expense']);
    $asset = new ChartOfAccount(['account_type' => 'asset']);
    $income = new ChartOfAccount(['account_type' => 'income']);

    expect($method->invoke($service, $expense, $income))->toBeTrue()
        ->and($method->invoke($service, $expense, $asset))->toBeFalse()
        ->and($method->invoke($service, $asset, $expense))->toBeFalse()
        ->and($method->invoke($service, null, $asset))->toBeTrue();
});
