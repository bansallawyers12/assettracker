<?php

use App\Models\BankAccount;
use App\Models\BankStatementEntry;
use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Models\User;
use App\Services\GstPrelodgeChecklistService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function gstChecklistEntity(): array
{
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Checklist Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'checklist@example.test',
        'phone_number' => '0400000192',
        'gst_registered' => true,
        'bas_reporting_frequency' => 'quarterly',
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
    $loan = BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '33334444',
        'account_name' => 'Loan',
        'account_purpose' => BankAccount::PURPOSE_LOAN,
    ]);

    return [$user, $entity, $bank, $loan];
}

it('lists open items that can still change the quarter', function () {
    [$user, $entity, $bank, $loan] = gstChecklistEntity();

    BankStatementEntry::create([
        'bank_account_id' => $bank->id,
        'date' => '2025-08-04',
        'amount' => 1100,
        'description' => 'Rent not coded',
    ]);
    BankStatementEntry::create([
        'bank_account_id' => $bank->id,
        'date' => '2025-11-04',
        'amount' => 50,
        'description' => 'Next quarter',
    ]);
    BankStatementEntry::create([
        'bank_account_id' => $loan->id,
        'date' => '2025-08-05',
        'amount' => -400,
        'description' => 'Loan activity',
    ]);

    Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-DRAFT',
        'issue_date' => '2025-08-01',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'draft',
        'gst_basis' => 'none',
        'subtotal' => 100,
        'gst_amount' => 0,
        'total_amount' => 100,
    ]);
    Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-LATER',
        'issue_date' => '2025-10-01',
        'customer_name' => 'Tenant',
        'currency' => 'AUD',
        'status' => 'draft',
        'gst_basis' => 'none',
        'subtotal' => 100,
        'gst_amount' => 0,
        'total_amount' => 100,
    ]);

    Transaction::create([
        'business_entity_id' => $entity->id,
        'date' => '2025-08-12',
        'amount' => 220,
        'gst_amount' => 20,
        'gst_basis' => 'inclusive',
        'description' => 'Draft repair',
        'transaction_type' => 'repairs_maintenance',
        'payment_status' => 'draft',
    ]);
    Transaction::create([
        'business_entity_id' => $entity->id,
        'date' => '2025-06-01',
        'due_date' => '2025-08-20',
        'amount' => 110,
        'gst_amount' => 10,
        'gst_basis' => 'inclusive',
        'description' => 'Unpaid bill due in quarter',
        'transaction_type' => 'repairs_maintenance',
        'payment_status' => 'unpaid',
    ]);

    $checklist = app(GstPrelodgeChecklistService::class)->forEntityPeriod(
        $entity,
        '2025-07-01',
        '2025-09-30',
    );

    expect($checklist['unmatched_statement_lines']['count'])->toBe(1)
        ->and($checklist['draft_invoices']['count'])->toBe(1)
        ->and($checklist['draft_bills']['count'])->toBe(1)
        ->and($checklist['unpaid_bills']['count'])->toBe(1)
        ->and($checklist['ready'])->toBeFalse()
        ->and($checklist['unmatched_statement_lines']['url'])->toContain('/unmatched-lines');

    $page = $this->actingAs($user)->get(route('financial-reports.gst', [
        'fy' => '2025-07-01',
        'scope' => 'selected',
        'entity_ids' => [$entity->id],
        'layout' => 'quarterly',
    ]));
    $page->assertOk();
    $page->assertSee('data-gst-checklist-period="q1"', false);
    $page->assertSee('data-gst-checklist-ready="0"', false);
    $page->assertSee('Unmatched statement lines: 1');
    $page->assertSee('Draft invoices: 1');
    $page->assertSee('Draft bills: 1');
    $page->assertSee('Unpaid bills: 1');
});

it('includes month-end draft bills in the quarter checklist', function () {
    [, $entity] = gstChecklistEntity();

    Transaction::create([
        'business_entity_id' => $entity->id,
        'date' => '2025-09-30',
        'amount' => 220,
        'gst_amount' => 20,
        'gst_basis' => 'inclusive',
        'description' => 'Month-end draft',
        'transaction_type' => 'repairs_maintenance',
        'payment_status' => 'draft',
    ]);

    $checklist = app(GstPrelodgeChecklistService::class)->forEntityPeriod(
        $entity,
        '2025-07-01',
        '2025-09-30',
    );

    expect($checklist['draft_bills']['count'])->toBe(1)
        ->and($checklist['ready'])->toBeFalse();
});

it('marks a quiet quarter ready to lodge', function () {
    [, $entity] = gstChecklistEntity();

    $checklist = app(GstPrelodgeChecklistService::class)->forEntityPeriod(
        $entity,
        '2025-07-01',
        '2025-09-30',
    );

    expect($checklist['ready'])->toBeTrue()
        ->and($checklist['unmatched_statement_lines']['count'])->toBe(0);
});
