<?php

use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JournalLine;
use App\Models\User;
use App\Services\FinancialReportService;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('shows a tax rate on each line when mixed GST is selected', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Mixed Line Tax Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'mixed-line-tax@example.test',
        'phone_number' => '0400000000',
    ]);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.create', $entity))
        ->assertSuccessful()
        ->assertSee('Mixed rates — tax per line', false)
        ->assertSee('Tax Rate', false)
        ->assertSee('GST 10% On Income', false)
        ->assertSee('GST 10% On Expense', false)
        ->assertSee('GST on Income', false)
        ->assertSee('GST on Expenses', false)
        ->assertSee('GST Free', false)
        ->assertSee('Tax Amount', false)
        ->assertDontSee('Invoice TOTAL GST', false);
});

it('posts mixed GST from each line so profit and loss is net of GST', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Mixed Line Posting Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'mixed-line-post@example.test',
        'phone_number' => '0400000000',
    ]);

    $response = $this->actingAs($user)->post(route('business-entities.invoices.store', $entity), [
        'invoice_number' => 'INV'.$entity->id.'-202609001',
        'issue_date' => '2026-09-03',
        'due_date' => '2026-10-03',
        'customer_name' => 'Alex Tenant',
        'currency' => 'AUD',
        'gst_basis' => 'manual',
        'gst_percent' => 0,
        'save_and_post' => 1,
        'lines' => [
            [
                'description' => 'September rent',
                'quantity' => 1,
                'unit_price' => 1100,
                'account_code' => '4100',
                'tax_code' => 'gst',
            ],
            [
                'description' => 'Outgoings reimbursement',
                'quantity' => 1,
                'unit_price' => 500,
                'account_code' => '4200',
                'tax_code' => 'free',
            ],
        ],
    ]);

    $response->assertSessionHasNoErrors();

    $invoice = Invoice::query()->where('business_entity_id', $entity->id)->first();
    expect($invoice)->not->toBeNull();
    $response->assertRedirect(route('business-entities.invoices.show', [$entity, $invoice]));

    $invoice->load('lines');
    $rent = $invoice->lines->firstWhere('account_code', '4100');
    $outgoings = $invoice->lines->firstWhere('account_code', '4200');

    expect($invoice->gst_basis)->toBe('manual')
        ->and($invoice->is_posted)->toBeTrue()
        ->and((float) $invoice->total_amount)->toBe(1600.0)
        ->and((float) $invoice->gst_amount)->toBe(100.0)
        ->and((float) $invoice->subtotal)->toBe(1500.0)
        ->and((float) $rent->gst_rate)->toBe(0.1)
        ->and($rent->gst_treatment)->toBeNull()
        ->and((float) $rent->line_total)->toBe(1100.0)
        ->and((float) $outgoings->gst_rate)->toBe(0.0)
        ->and((float) $outgoings->line_total)->toBe(500.0);

    $journalLines = JournalLine::query()
        ->whereHas('journalEntry', fn ($query) => $query
            ->where('source_type', Invoice::class)
            ->where('source_id', $invoice->id))
        ->with('chartOfAccount')
        ->get();

    $creditFor = function (string $code) use ($journalLines): float {
        return round((float) $journalLines
            ->filter(fn (JournalLine $line) => $line->chartOfAccount?->account_code === $code)
            ->sum('credit_amount'), 2);
    };

    expect($creditFor('4100'))->toBe(1000.0)
        ->and($creditFor('4200'))->toBe(500.0)
        ->and($creditFor('2100'))->toBe(100.0)
        ->and(round((float) $journalLines
            ->filter(fn (JournalLine $line) => $line->chartOfAccount?->account_code === '1130')
            ->sum('debit_amount'), 2))->toBe(1600.0);

    $profitLoss = app(FinancialReportService::class)->generateProfitLoss($entity->id, '2026-09-01', '2026-09-30');

    expect(round(-$profitLoss['income']['total'], 2))->toBe(1500.0)
        ->and(round($profitLoss['net_profit'], 2))->toBe(1500.0);
});

it('rejects mixed GST when a line has no tax rate', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Mixed Line Validation Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'mixed-line-valid@example.test',
        'phone_number' => '0400000000',
    ]);

    $response = $this->actingAs($user)->from(route('business-entities.invoices.create', $entity))
        ->post(route('business-entities.invoices.store', $entity), [
            'invoice_number' => 'INV'.$entity->id.'-202609001',
            'issue_date' => '2026-09-03',
            'customer_name' => 'Alex Tenant',
            'currency' => 'AUD',
            'gst_basis' => 'manual',
            'gst_percent' => 0,
            'lines' => [
                [
                    'description' => 'September rent',
                    'quantity' => 1,
                    'unit_price' => 1100,
                    'account_code' => '4100',
                ],
            ],
        ]);

    $response->assertRedirect(route('business-entities.invoices.create', $entity));
    $response->assertSessionHasErrors('lines.0.tax_code');
    expect(Invoice::query()->where('business_entity_id', $entity->id)->count())->toBe(0);
});

it('does not treat an old mixed draft as GST free until each line has a rate', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Legacy Mixed Draft Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'legacy-mixed@example.test',
        'phone_number' => '0400000000',
    ]);

    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV'.$entity->id.'-202609001',
        'issue_date' => '2026-09-03',
        'due_date' => '2026-10-03',
        'customer_name' => 'Alex Tenant',
        'currency' => 'AUD',
        'status' => 'draft',
        'is_posted' => false,
        'gst_basis' => 'manual',
        'subtotal' => 1500,
        'gst_amount' => 100,
        'total_amount' => 1600,
    ]);
    $invoice->lines()->create([
        'description' => 'September rent',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0,
        'account_code' => '4100',
    ]);
    $invoice->lines()->create([
        'description' => 'Outgoings',
        'quantity' => 1,
        'unit_price' => 500,
        'line_total' => 500,
        'gst_rate' => 0,
        'account_code' => '4200',
    ]);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.edit', [$entity, $invoice]))
        ->assertSuccessful()
        ->assertSee('Choose GST 10% or GST Free on every line before you save.', false)
        ->assertSee('\u0022tax_code\u0022:\u0022\u0022', false);

    $unchanged = $this->actingAs($user)
        ->from(route('business-entities.invoices.edit', [$entity, $invoice]))
        ->put(route('business-entities.invoices.update', [$entity, $invoice]), [
            'invoice_number' => $invoice->invoice_number,
            'issue_date' => '2026-09-03',
            'due_date' => '2026-10-03',
            'customer_name' => 'Alex Tenant',
            'currency' => 'AUD',
            'gst_basis' => 'manual',
            'gst_percent' => 0,
            'lines' => [
                [
                    'description' => 'September rent',
                    'quantity' => 1,
                    'unit_price' => 1100,
                    'account_code' => '4100',
                ],
                [
                    'description' => 'Outgoings',
                    'quantity' => 1,
                    'unit_price' => 500,
                    'account_code' => '4200',
                    'tax_code' => 'free',
                ],
            ],
        ]);

    $unchanged->assertSessionHasErrors('lines.0.tax_code');
    expect((float) $invoice->fresh()->gst_amount)->toBe(100.0);

    $saved = $this->actingAs($user)->put(route('business-entities.invoices.update', [$entity, $invoice]), [
        'invoice_number' => $invoice->invoice_number,
        'issue_date' => '2026-09-03',
        'due_date' => '2026-10-03',
        'customer_name' => 'Alex Tenant',
        'currency' => 'AUD',
        'gst_basis' => 'manual',
        'gst_percent' => 0,
        'lines' => [
            [
                'description' => 'September rent',
                'quantity' => 1,
                'unit_price' => 1100,
                'account_code' => '4100',
                'tax_code' => 'gst',
            ],
            [
                'description' => 'Outgoings',
                'quantity' => 1,
                'unit_price' => 500,
                'account_code' => '4200',
                'tax_code' => 'free',
            ],
        ],
    ]);

    $saved->assertSessionHasNoErrors();
    $invoice->refresh()->load('lines');

    expect((float) $invoice->gst_amount)->toBe(100.0)
        ->and((float) $invoice->subtotal)->toBe(1500.0)
        ->and((float) $invoice->lines->firstWhere('account_code', '4100')->gst_rate)->toBe(0.1)
        ->and((float) $invoice->lines->firstWhere('account_code', '4200')->gst_rate)->toBe(0.0);
});

it('shows income and expense GST separately and still posts one GST total', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Split GST Display Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'split-gst@example.test',
        'phone_number' => '0400000000',
    ]);

    $response = $this->actingAs($user)->post(route('business-entities.invoices.store', $entity), [
        'invoice_number' => 'INV'.$entity->id.'-202612001',
        'issue_date' => '2026-12-02',
        'due_date' => '2026-12-09',
        'customer_name' => 'Alex Tenant',
        'currency' => 'AUD',
        'gst_basis' => 'inclusive',
        'gst_percent' => 10,
        'save_and_post' => 1,
        'lines' => [
            [
                'description' => 'Rent',
                'quantity' => 1,
                'unit_price' => 1100,
                'account_code' => '4100',
            ],
            [
                'description' => 'Management Fee',
                'quantity' => 1,
                'unit_price' => 110,
                'account_code' => '5110',
            ],
        ],
    ]);

    $response->assertSessionHasNoErrors();
    $invoice = Invoice::query()->where('business_entity_id', $entity->id)->firstOrFail();
    $invoice->load('lines.chartOfAccount');

    expect($invoice->gst_basis)->toBe('inclusive')
        ->and((float) $invoice->subtotal)->toBe(1100.0)
        ->and((float) $invoice->gst_amount)->toBe(110.0)
        ->and((float) $invoice->total_amount)->toBe(1210.0)
        ->and($invoice->gstDisplaySplit())->toBe([
            'income' => 100.0,
            'expense' => 10.0,
        ]);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.show', [$entity, $invoice]))
        ->assertSuccessful()
        ->assertSee('GST on Income', false)
        ->assertSee('GST on Expenses', false)
        ->assertSee('$100.00', false)
        ->assertSee('$10.00', false);

    $print = view('invoices.print', [
        'businessEntity' => $entity,
        'invoice' => $invoice,
        'forPdf' => true,
    ])->render();

    expect($print)->toContain('Tax invoice')
        ->and($print)->toContain('GST')
        ->and($print)->toContain('10%')
        ->and($print)->toContain('Price (incl. GST)')
        ->and($print)->toContain('Amount (incl. GST)')
        ->and($print)->toContain('$110.00')
        ->and($print)->not->toContain('GST 10% On Income')
        ->and($print)->not->toContain('GST 10% On Expense')
        ->and($print)->not->toContain('GST on Income')
        ->and($print)->not->toContain('GST on Expenses');

    $journalLines = JournalLine::query()
        ->whereHas('journalEntry', fn ($query) => $query
            ->where('source_type', Invoice::class)
            ->where('source_id', $invoice->id))
        ->with('chartOfAccount')
        ->get();

    $creditFor = function (string $code) use ($journalLines): float {
        return round((float) $journalLines
            ->filter(fn (JournalLine $line) => $line->chartOfAccount?->account_code === $code)
            ->sum('credit_amount'), 2);
    };

    expect($creditFor('4100'))->toBe(1000.0)
        ->and($creditFor('5110'))->toBe(100.0)
        ->and($creditFor('2100'))->toBe(110.0)
        ->and(round((float) $journalLines
            ->filter(fn (JournalLine $line) => $line->chartOfAccount?->account_code === '1130')
            ->sum('debit_amount'), 2))->toBe(1210.0);
});

it('keeps a header-only GST amount on GST on Income', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $entity = BusinessEntity::create([
        'legal_name' => 'Legacy GST Header Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'legacy-gst-header@example.test',
        'phone_number' => '0400000000',
    ]);

    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-LEGACY',
        'issue_date' => '2026-12-02',
        'customer_name' => 'Alex Tenant',
        'subtotal' => 1000,
        'gst_amount' => 100,
        'gst_basis' => 'manual',
        'total_amount' => 1100,
        'currency' => 'AUD',
        'status' => 'draft',
        'is_posted' => false,
    ]);

    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 1100,
        'line_total' => 1100,
        'gst_rate' => 0,
        'account_code' => '4100',
    ]);

    expect($invoice->fresh()->gstDisplaySplit())->toBe([
        'income' => 100.0,
        'expense' => 0.0,
    ]);
});

it('lets a mixed-rate line choose expense GST without changing the posted total', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Chosen GST Bucket Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'chosen-gst@example.test',
        'phone_number' => '0400000000',
    ]);

    $response = $this->actingAs($user)->post(route('business-entities.invoices.store', $entity), [
        'invoice_number' => 'INV'.$entity->id.'-202612002',
        'issue_date' => '2026-12-02',
        'due_date' => '2026-12-09',
        'customer_name' => 'Alex Tenant',
        'currency' => 'AUD',
        'gst_basis' => 'manual',
        'gst_percent' => 0,
        'save_and_post' => 1,
        'lines' => [
            [
                'description' => 'Rent',
                'quantity' => 1,
                'unit_price' => 1100,
                'account_code' => '4100',
                'tax_code' => 'gst_income',
            ],
            [
                'description' => 'Management Fee',
                'quantity' => 1,
                'unit_price' => 110,
                'account_code' => '4100',
                'tax_code' => 'gst_expense',
            ],
        ],
    ]);

    $response->assertSessionHasNoErrors();
    $invoice = Invoice::query()->where('business_entity_id', $entity->id)->firstOrFail();
    $invoice->load('lines.chartOfAccount');
    $rent = $invoice->lines->firstWhere('description', 'Rent');
    $fee = $invoice->lines->firstWhere('description', 'Management Fee');

    expect((float) $invoice->gst_amount)->toBe(110.0)
        ->and((float) $invoice->total_amount)->toBe(1210.0)
        ->and($rent->gst_treatment)->toBe('income')
        ->and($fee->gst_treatment)->toBe('expense')
        ->and((float) $rent->gst_rate)->toBe(0.1)
        ->and((float) $fee->gst_rate)->toBe(0.1)
        ->and($invoice->gstDisplaySplit())->toBe([
            'income' => 100.0,
            'expense' => 10.0,
        ]);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.show', [$entity, $invoice]))
        ->assertSuccessful()
        ->assertSee('GST 10% On Income', false)
        ->assertSee('GST 10% On Expense', false)
        ->assertSee('GST on Expenses', false);

    $journalLines = JournalLine::query()
        ->whereHas('journalEntry', fn ($query) => $query
            ->where('source_type', Invoice::class)
            ->where('source_id', $invoice->id))
        ->with('chartOfAccount')
        ->get();

    expect(round((float) $journalLines
        ->filter(fn (JournalLine $line) => $line->chartOfAccount?->account_code === '2100')
        ->sum('credit_amount'), 2))->toBe(110.0)
        ->and(round((float) $journalLines
            ->filter(fn (JournalLine $line) => $line->chartOfAccount?->account_code === '4100')
            ->sum('credit_amount'), 2))->toBe(1100.0)
        ->and(round((float) $journalLines
            ->filter(fn (JournalLine $line) => $line->chartOfAccount?->account_code === '1130')
            ->sum('debit_amount'), 2))->toBe(1210.0);
});
