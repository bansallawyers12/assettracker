<?php

use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('renders the live dashboard overview widgets', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Cash in books')
        ->assertSee('Invoices owed')
        ->assertSee('Bills to pay')
        ->assertSee('Profit this month')
        ->assertSee('Next BAS due')
        ->assertSee('Bank accounts')
        ->assertSee('Invoices owed to you')
        ->assertSee('Net profit or loss')
        ->assertSee('Cash in and out')
        ->assertSee('Account watchlist')
        ->assertSee('Recent invoice payments')
        ->assertSee('Add Transaction')
        ->assertSee('Reminders')
        ->assertSee('Upcoming Due Dates')
        ->assertDontSee('Quick Actions')
        ->assertDontSee('Entities & Portfolio')
        ->assertDontSee('Accounting & Finance')
        ->assertDontSee('Due Soon')
        ->assertDontSee('data-dashboard-attention', false)
        ->assertDontSee('Needs attention');
});

it('shows unpaid invoice and bill totals on the dashboard', function () {
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Dashboard Overview Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'dashboard-overview@example.test',
        'phone_number' => '0400000000',
        'gst_registered' => true,
    ]);

    Invoice::create([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-DASH-1',
        'issue_date' => now()->subDays(20)->toDateString(),
        'due_date' => now()->subDays(5)->toDateString(),
        'customer_name' => 'Tenant One',
        'subtotal' => 1000,
        'gst_amount' => 0,
        'total_amount' => 1000,
        'currency' => 'AUD',
        'status' => 'approved',
        'is_posted' => true,
    ]);

    Transaction::create([
        'business_entity_id' => $entity->id,
        'date' => now()->toDateString(),
        'amount' => 250,
        'description' => 'Overdue water bill',
        'transaction_type' => 'water_service_expenses',
        'payment_status' => 'unpaid',
        'due_date' => now()->subDays(2)->toDateString(),
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('INV-DASH-1')
        ->assertSee('$1,000.00')
        ->assertSee('Overdue water bill')
        ->assertSee('$250.00');
});

it('filters the dashboard overview to one entity', function () {
    $user = User::factory()->create();
    $first = BusinessEntity::create([
        'legal_name' => 'Alpha Dashboard Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'alpha-dashboard@example.test',
        'phone_number' => '0400000000',
    ]);
    $second = BusinessEntity::create([
        'legal_name' => 'Beta Dashboard Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '2 Test Street',
        'registered_email' => 'beta-dashboard@example.test',
        'phone_number' => '0400000001',
    ]);

    Invoice::create([
        'business_entity_id' => $first->id,
        'invoice_number' => 'INV-ALPHA',
        'issue_date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'customer_name' => 'Alpha Tenant',
        'subtotal' => 500,
        'gst_amount' => 0,
        'total_amount' => 500,
        'currency' => 'AUD',
        'status' => 'approved',
        'is_posted' => true,
    ]);
    Invoice::create([
        'business_entity_id' => $second->id,
        'invoice_number' => 'INV-BETA',
        'issue_date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'customer_name' => 'Beta Tenant',
        'subtotal' => 800,
        'gst_amount' => 0,
        'total_amount' => 800,
        'currency' => 'AUD',
        'status' => 'approved',
        'is_posted' => true,
    ]);

    $this->actingAs($user)
        ->get(route('dashboard', ['entity' => $first->id]))
        ->assertOk()
        ->assertSee('Alpha Dashboard Pty Ltd')
        ->assertSee('INV-ALPHA')
        ->assertDontSee('INV-BETA');
});

it('does not show another entity bank account when the dashboard is filtered', function () {
    $user = User::factory()->create();
    $first = BusinessEntity::create([
        'legal_name' => 'No Bank Dashboard Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'no-bank-dashboard@example.test',
        'phone_number' => '0400000000',
    ]);
    $second = BusinessEntity::create([
        'legal_name' => 'Has Bank Dashboard Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '2 Test Street',
        'registered_email' => 'has-bank-dashboard@example.test',
        'phone_number' => '0400000001',
    ]);

    BankAccount::create([
        'business_entity_id' => $second->id,
        'user_id' => $user->id,
        'bank_name' => 'Westpac',
        'bsb' => '033002',
        'account_number' => '12341820',
        'account_name' => 'Other Entity Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
        'holder_type' => BankAccount::HOLDER_ENTITY,
        'holder_entity_id' => $second->id,
    ]);

    $this->actingAs($user)
        ->get(route('dashboard', ['entity' => $first->id]))
        ->assertOk()
        ->assertSee('No bank accounts yet.')
        ->assertDontSee('Other Entity Operating');
});
