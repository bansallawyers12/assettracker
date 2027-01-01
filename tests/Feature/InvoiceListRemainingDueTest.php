<?php

use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\InvoicePaymentAllocation;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function remainingDueEntity(): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => 'Remaining Due Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'remaining-due@example.test',
        'phone_number' => '0400000000',
    ]);
}

function remainingDueInvoice(BusinessEntity $entity, array $overrides = []): Invoice
{
    return Invoice::create(array_merge([
        'business_entity_id' => $entity->id,
        'invoice_number' => 'INV-REMAIN-1',
        'issue_date' => '2026-12-01',
        'due_date' => '2026-12-08',
        'customer_name' => 'Partial Customer',
        'currency' => 'AUD',
        'status' => 'partial',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 200,
        'gst_amount' => 20,
        'total_amount' => 220,
    ], $overrides));
}

function remainingDuePartialPayment(BusinessEntity $entity, Invoice $invoice, float $amount = 70): void
{
    $payment = Transaction::create([
        'business_entity_id' => $entity->id,
        'date' => '2026-12-10',
        'paid_at' => '2026-12-10',
        'amount' => $amount,
        'gst_amount' => 0,
        'description' => 'Part payment',
        'transaction_type' => 'invoice_payment',
        'payment_status' => 'paid',
    ]);

    InvoicePaymentAllocation::create([
        'transaction_id' => $payment->id,
        'invoice_id' => $invoice->id,
        'amount' => $amount,
    ]);
}

it('shows remaining due on the invoice list after a partial payment', function () {
    $user = User::factory()->create();
    $entity = remainingDueEntity();
    $invoice = remainingDueInvoice($entity);
    remainingDuePartialPayment($entity, $invoice);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.index', $entity))
        ->assertSuccessful()
        ->assertSee('Due', false)
        ->assertSee('150.00', false)
        ->assertSee('of 220.00', false)
        ->assertSee('$150.00 unpaid', false);

    $this->actingAs($user)
        ->get(route('invoices.index'))
        ->assertSuccessful()
        ->assertSee($invoice->invoice_number, false)
        ->assertSee('150.00', false)
        ->assertSee('of 220.00', false)
        ->assertSee('$150.00 unpaid', false);
});

it('labels the due date and amount due columns separately', function () {
    $user = User::factory()->create();
    $entity = remainingDueEntity();

    $this->actingAs($user)
        ->get(route('business-entities.invoices.index', $entity))
        ->assertSuccessful()
        ->assertSeeInOrder(['Due Date', 'Amount Due']);
});

it('shows nothing due on paid and void invoices without allocations', function (string $status) {
    $user = User::factory()->create();
    $entity = remainingDueEntity();
    $invoice = remainingDueInvoice($entity, ['status' => $status]);

    expect($invoice->outstandingAmount())->toBe(0.0);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.index', $entity))
        ->assertSuccessful()
        ->assertSeeInOrder(['INV-REMAIN-1', '0.00', 'of 220.00']);
})->with(['paid', 'void']);

it('sorts the invoice list by the amount still due', function () {
    $user = User::factory()->create();
    $entity = remainingDueEntity();
    $partial = remainingDueInvoice($entity, ['invoice_number' => 'INV-SORT-PARTIAL', 'total_amount' => 500]);
    remainingDuePartialPayment($entity, $partial, 450);
    remainingDueInvoice($entity, ['invoice_number' => 'INV-SORT-OPEN', 'status' => 'approved', 'total_amount' => 100]);
    remainingDueInvoice($entity, ['invoice_number' => 'INV-SORT-VOID', 'status' => 'void', 'total_amount' => 900]);

    foreach ([route('invoices.index', ['sort' => 'total', 'order' => 'asc']), route('business-entities.invoices.index', [$entity, 'sort' => 'total', 'order' => 'asc'])] as $url) {
        $this->actingAs($user)
            ->get($url)
            ->assertSuccessful()
            ->assertSeeInOrder(['INV-SORT-VOID', 'INV-SORT-PARTIAL', 'INV-SORT-OPEN']);
    }
});

it('shows remaining due on the asset invoice history after a partial payment', function () {
    $user = User::factory()->create();
    $entity = remainingDueEntity();
    $asset = Asset::create([
        'business_entity_id' => $entity->id,
        'asset_type' => 'House Rented',
        'name' => '12 Example Street',
        'acquisition_date' => '2025-01-01',
        'acquisition_cost' => 500000,
        'current_value' => 520000,
        'status' => 'Active',
    ]);
    $invoice = remainingDueInvoice($entity, [
        'asset_id' => $asset->id,
    ]);
    remainingDuePartialPayment($entity, $invoice);

    $this->actingAs($user)
        ->get(route('business-entities.assets.show', [$entity, $asset]))
        ->assertSuccessful()
        ->assertSee('Due', false)
        ->assertSee('$150.00', false)
        ->assertSee('of $220.00', false);
});
