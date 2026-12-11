<?php

use App\Models\BankAccount;
use App\Models\BankStatementEntry;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\JournalLine;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BankStatementApplyService;
use App\Services\FinancialReportService;
use App\Services\PropertyReportService;
use App\Support\ChartAccountTransactionTypeMapper;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['security.headers.force_https' => false]);
});

/**
 * @return array{User, BusinessEntity, BankAccount}
 */
function incomeTaxPostingFixture(): array
{
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Income Tax Posting Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'income-tax@example.test',
        'phone_number' => '0400000000',
        'user_id' => $user->id,
    ]);
    $bank = BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '11112222',
        'account_name' => 'Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ]);

    return [$user, $entity, $bank];
}

it('maps only account 0510 to an income tax type and leaves other accounts alone', function () {
    $tax = new ChartOfAccount([
        'account_code' => '0510',
        'account_name' => 'Income Tax Payable',
        'account_type' => 'liability',
        'account_category' => 'current_liability',
        'is_active' => true,
    ]);
    $payg = new ChartOfAccount([
        'account_code' => '2120',
        'account_name' => 'PAYG Payable',
        'account_type' => 'liability',
        'is_active' => true,
    ]);
    $gst = new ChartOfAccount([
        'account_code' => '2100',
        'account_name' => 'GST Clearing',
        'account_type' => 'liability',
        'is_active' => true,
    ]);
    $other = new ChartOfAccount([
        'account_code' => '5900',
        'account_name' => 'Other Expenses',
        'account_type' => 'expense',
        'is_active' => true,
    ]);
    $longTerm = new ChartOfAccount([
        'account_code' => '4000',
        'account_name' => 'Long Term Loans',
        'account_type' => 'liability',
        'is_active' => true,
    ]);

    $apply = app(BankStatementApplyService::class);

    expect(ChartAccountTransactionTypeMapper::typeFor($tax, 'expense'))->toBe('income_tax_payment')
        ->and(ChartAccountTransactionTypeMapper::typeFor($tax, 'income'))->toBe('income_tax_refund')
        ->and(ChartAccountTransactionTypeMapper::typeFor($payg, 'expense'))->toBe('other_expenses')
        ->and(ChartAccountTransactionTypeMapper::typeFor($gst, 'expense'))->toBe('bas_payments')
        ->and(ChartAccountTransactionTypeMapper::typeFor($other, 'expense'))->toBe('other_expenses')
        ->and($apply->mapTransactionType($tax, -4663))->toBe('income_tax_payment')
        ->and($apply->mapTransactionType($tax, 200))->toBe('income_tax_refund')
        ->and($apply->mapTransactionType($payg, -80))->toBe('loan_repayments')
        ->and($apply->mapTransactionType($longTerm, 1000))->toBe('loan_drawdown')
        ->and($apply->mapTransactionType($gst, -1500))->toBe('bas_payments');
});

it('keeps income tax types out of pickers and out of GST and property operating totals', function () {
    $pickerKeys = collect(Transaction::typeSelectGroups())
        ->flatMap(fn (array $types) => array_keys($types))
        ->merge(collect(Transaction::loanActivityTypeSelectGroups())->flatMap(fn (array $types) => array_keys($types)));
    $loanAccount = new BankAccount(['account_purpose' => BankAccount::PURPOSE_LOAN]);

    expect($pickerKeys->all())->not->toContain('income_tax_payment')
        ->and($pickerKeys->all())->not->toContain('income_tax_refund')
        ->and(Transaction::gstRemittanceTypes())->toBe(['bas_payments'])
        ->and(Transaction::paygPaymentTypes())->toBe(['payg_payment'])
        ->and(Transaction::gstWorksheetExcludedTypes())->toContain('income_tax_payment')
        ->and(Transaction::gstWorksheetExcludedTypes())->toContain('income_tax_refund')
        ->and(PropertyReportService::EXCLUDED_TRANSACTION_TYPES)->toContain('income_tax_payment')
        ->and(Transaction::isAllowedOnBankAccount($loanAccount, 'income_tax_payment'))->toBeTrue()
        ->and(Transaction::isAllowedOnBankAccount($loanAccount, 'sales_revenue'))->toBeFalse();

    $report = app(PropertyReportService::class)->aggregateTransactions(new Collection([
        new Transaction([
            'transaction_type' => 'income_tax_payment',
            'amount' => 4663,
        ]),
        new Transaction([
            'transaction_type' => 'other_expenses',
            'amount' => 100,
        ]),
    ]));

    expect($report['expenses']['total'])->toBe(100.0)
        ->and($report['expenses']['by_type'])->not->toHaveKey('income_tax_payment')
        ->and($report['expenses']['by_type'])->toHaveKey('other_expenses');
});

it('posts a dashboard income tax payment to 0510 and shows it as a liability', function () {
    /** @var TestCase $this */
    $this->seed(ChartOfAccountSeeder::class);
    [$user, $entity, $bank] = incomeTaxPostingFixture();
    $tax = ChartOfAccount::query()->where('account_code', '0510')->sole();

    $this->actingAs($user)->post(route('business-entities.transactions.store', $entity), [
        'date' => '2026-07-14',
        'payment_status' => 'paid',
        'paid_at' => '2026-07-14',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'bank_account_id' => $bank->id,
        'paid_by_select' => 'be:'.$entity->id,
        'lines' => [[
            'direction' => 'expense',
            'chart_of_account_id' => $tax->id,
            'amount' => '4663.00',
            'description' => 'Income Tax - FY2025',
            'gst_basis' => 'none',
        ]],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $transaction = Transaction::query()->where('business_entity_id', $entity->id)->sole();
    expect($transaction->transaction_type)->toBe('income_tax_payment')
        ->and((int) $transaction->chart_of_account_id)->toBe($tax->id);

    $lines = JournalLine::query()
        ->whereHas('journalEntry', fn ($query) => $query
            ->where('source_type', Transaction::class)
            ->where('source_id', $transaction->id))
        ->with('chartOfAccount')
        ->get();

    $taxLine = $lines->firstWhere('chart_of_account_id', $tax->id);
    expect($taxLine)->not->toBeNull()
        ->and((float) $taxLine->debit_amount)->toBe(4663.0)
        ->and((float) $taxLine->credit_amount)->toBe(0.0)
        ->and($lines->contains(fn (JournalLine $line) => $line->chartOfAccount->account_code === '5900'))->toBeFalse();

    $reports = app(FinancialReportService::class);
    $balanceSheet = $reports->generateBalanceSheet($entity->id, '2026-07-31');
    $taxRow = collect($balanceSheet['liabilities']['by_category'])
        ->flatMap(fn (array $category) => $category['accounts'])
        ->firstWhere(fn (array $row) => ($row['account']->account_code ?? null) === '0510');
    $profitLoss = $reports->generateProfitLoss($entity->id, '2026-07-01', '2026-07-31');
    $activity = $reports->generateAccountTransactions($entity->id, '2026-07-01', '2026-07-31', [$tax->id]);
    $block = collect($activity['accounts'])->firstWhere(
        fn (array $accountBlock) => ($accountBlock['account']->account_code ?? null) === '0510'
    );

    expect($taxRow)->not->toBeNull()
        ->and(round((float) $taxRow['balance'], 2))->toBe(4663.0)
        ->and(round((float) $profitLoss['expenses']['total'], 2))->toBe(0.0)
        ->and($block['lines'])->toHaveCount(1)
        ->and($block['lines'][0]['transaction_type'])->toBe('Income Tax Payment')
        ->and((float) $block['lines'][0]['debit'])->toBe(4663.0);
});

it('credits an income tax refund to 0510 rather than other income', function () {
    /** @var TestCase $this */
    $this->seed(ChartOfAccountSeeder::class);
    [$user, $entity, $bank] = incomeTaxPostingFixture();
    $tax = ChartOfAccount::query()->where('account_code', '0510')->sole();

    $this->actingAs($user)->post(route('business-entities.transactions.store', $entity), [
        'date' => '2026-08-01',
        'payment_status' => 'paid',
        'paid_at' => '2026-08-01',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'bank_account_id' => $bank->id,
        'paid_by_select' => 'be:'.$entity->id,
        'lines' => [[
            'direction' => 'income',
            'chart_of_account_id' => $tax->id,
            'amount' => '200.00',
            'description' => 'Income tax refund',
            'gst_basis' => 'none',
        ]],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $transaction = Transaction::query()->where('business_entity_id', $entity->id)->sole();
    expect($transaction->transaction_type)->toBe('income_tax_refund');

    $lines = JournalLine::query()
        ->whereHas('journalEntry', fn ($query) => $query
            ->where('source_type', Transaction::class)
            ->where('source_id', $transaction->id))
        ->with('chartOfAccount')
        ->get();
    $taxLine = $lines->firstWhere('chart_of_account_id', $tax->id);

    expect($taxLine)->not->toBeNull()
        ->and((float) $taxLine->credit_amount)->toBe(200.0)
        ->and((float) $taxLine->debit_amount)->toBe(0.0)
        ->and($lines->contains(fn (JournalLine $line) => in_array($line->chartOfAccount->account_code, ['4900', '5900'], true)))->toBeFalse();
});

it('still posts a normal other-expense selection to 5900', function () {
    /** @var TestCase $this */
    $this->seed(ChartOfAccountSeeder::class);
    [$user, $entity, $bank] = incomeTaxPostingFixture();
    $other = ChartOfAccount::query()->where('account_code', '5900')->sole();

    $this->actingAs($user)->post(route('business-entities.transactions.store', $entity), [
        'date' => '2026-07-14',
        'payment_status' => 'paid',
        'paid_at' => '2026-07-14',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'bank_account_id' => $bank->id,
        'paid_by_select' => 'be:'.$entity->id,
        'lines' => [[
            'direction' => 'expense',
            'chart_of_account_id' => $other->id,
            'amount' => '80.00',
            'description' => 'Sundry expense',
            'gst_basis' => 'none',
        ]],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $transaction = Transaction::query()->where('business_entity_id', $entity->id)->sole();
    expect($transaction->transaction_type)->toBe('other_expenses');

    $line = JournalLine::query()
        ->whereHas('journalEntry', fn ($query) => $query
            ->where('source_type', Transaction::class)
            ->where('source_id', $transaction->id))
        ->where('chart_of_account_id', $other->id)
        ->sole();

    expect((float) $line->debit_amount)->toBe(80.0);
});

it('posts a statement line coded to 0510 to that liability', function () {
    /** @var TestCase $this */
    $this->seed(ChartOfAccountSeeder::class);
    [$user, $entity, $bank] = incomeTaxPostingFixture();
    $tax = ChartOfAccount::query()->where('account_code', '0510')->sole();
    $entry = BankStatementEntry::create([
        'bank_account_id' => $bank->id,
        'date' => '2026-07-14',
        'amount' => -4663,
        'description' => 'Income Tax - FY2025',
        'transaction_type' => 'debit',
    ]);

    $this->actingAs($user)
        ->postJson(route('bank-accounts.import.apply', $bank), [
            'business_entity_id' => $entity->id,
            'matches' => [[
                'bank_entry_id' => $entry->id,
                'action' => 'create_transaction',
                'chart_account_id' => $tax->id,
            ]],
        ])
        ->assertSuccessful()
        ->assertJsonPath('success', true);

    $transaction = Transaction::query()->where('business_entity_id', $entity->id)->sole();
    expect($transaction->transaction_type)->toBe('income_tax_payment')
        ->and((int) $transaction->chart_of_account_id)->toBe($tax->id);

    $taxLine = JournalLine::query()
        ->whereHas('journalEntry', fn ($query) => $query
            ->where('source_type', Transaction::class)
            ->where('source_id', $transaction->id))
        ->where('chart_of_account_id', $tax->id)
        ->sole();

    expect((float) $taxLine->debit_amount)->toBe(4663.0)
        ->and((float) $taxLine->credit_amount)->toBe(0.0);
});
