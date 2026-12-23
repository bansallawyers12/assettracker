<?php

use App\Models\Asset;
use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\EntityPerson;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\User;
use App\Support\InvoiceEmailMessage;
use App\Support\InvoicePaymentDetails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @return array{0: User, 1: BusinessEntity, 2: Invoice, 3: Asset}
 */
function invoicePaymentDetailsFixture(): array
{
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Invoice Payee Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'payto@example.test',
        'phone_number' => '0400000000',
        'user_id' => $user->id,
    ]);
    $asset = Asset::create([
        'business_entity_id' => $entity->id,
        'asset_type' => 'House Rented',
        'name' => '12 Example Street',
        'acquisition_date' => '2025-01-01',
        'acquisition_cost' => 500000,
        'current_value' => 520000,
        'status' => 'Active',
    ]);
    $invoice = Invoice::create([
        'business_entity_id' => $entity->id,
        'asset_id' => $asset->id,
        'invoice_number' => 'INV-PAY-100',
        'issue_date' => '2026-12-01',
        'due_date' => '2026-12-08',
        'customer_name' => 'Pay Tenant',
        'currency' => 'AUD',
        'status' => 'approved',
        'is_posted' => true,
        'gst_basis' => 'inclusive',
        'subtotal' => 200,
        'gst_amount' => 20,
        'total_amount' => 220,
    ]);
    InvoiceLine::create([
        'invoice_id' => $invoice->id,
        'description' => 'Rent',
        'quantity' => 1,
        'unit_price' => 220,
        'line_total' => 220,
        'gst_rate' => 0.10,
        'account_code' => '4100',
    ]);

    return [$user, $entity, $invoice, $asset];
}

function invoicePaymentBank(BusinessEntity $entity, array $overrides = []): BankAccount
{
    return BankAccount::create(array_merge([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '99887766',
        'account_name' => 'Rent Collection',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ], $overrides));
}

it('shows pay to bank details on the invoice page and printable invoice', function () {
    [$user, $entity, $invoice] = invoicePaymentDetailsFixture();
    invoicePaymentBank($entity);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.show', [$entity, $invoice]))
        ->assertSuccessful()
        ->assertSee('Pay To', false)
        ->assertSee('Rent Collection', false)
        ->assertSee('Test Bank', false)
        ->assertSee('BSB 123-456', false)
        ->assertSee('Account 99887766', false)
        ->assertSee('Reference INV-PAY-100', false);

    $this->actingAs($user)
        ->get(route('business-entities.invoices.download', [$entity, $invoice]))
        ->assertSuccessful()
        ->assertSee('Pay To', false)
        ->assertSee('BSB 123-456', false)
        ->assertSee('Account 99887766', false)
        ->assertSee('Reference INV-PAY-100', false);
});

it('prefers the property rent collection account over other receiving accounts', function () {
    [, $entity, $invoice, $asset] = invoicePaymentDetailsFixture();
    invoicePaymentBank($entity, [
        'account_name' => 'Rent Receiving One',
        'account_number' => '11112222',
        'account_purpose' => BankAccount::PURPOSE_RENT_RECEIVING,
    ]);
    $collection = invoicePaymentBank($entity, [
        'account_name' => 'Property Rent',
        'bsb' => '654321',
        'account_number' => '33334444',
        'account_purpose' => BankAccount::PURPOSE_RENT_RECEIVING,
    ]);

    $collection->setRelation('pivot', (object) ['role' => BankAccount::ROLE_RENT_COLLECTION]);
    $asset->setRelation('bankAccounts', collect([$collection]));
    $invoice->setRelation('asset', $asset);

    $details = InvoicePaymentDetails::forInvoice($invoice, $entity);

    expect($details)->not->toBeNull()
        ->and($details['account_name'])->toBe('Property Rent')
        ->and($details['bsb'])->toBe('654-321')
        ->and($details['account_number'])->toBe('33334444');
});

it('uses a single rent receiving account when the property has no collection account', function () {
    [, $entity, $invoice] = invoicePaymentDetailsFixture();
    invoicePaymentBank($entity, [
        'account_name' => 'General Operating',
        'account_number' => '11112222',
    ]);
    invoicePaymentBank($entity, [
        'account_name' => 'Rent Receiving',
        'account_number' => '55556666',
        'account_purpose' => BankAccount::PURPOSE_RENT_RECEIVING,
    ]);

    $details = InvoicePaymentDetails::forInvoice($invoice->fresh(['asset']), $entity);

    expect($details)->not->toBeNull()
        ->and($details['account_name'])->toBe('Rent Receiving')
        ->and($details['account_number'])->toBe('55556666');
});

it('omits pay to details when only a loan account is linked', function () {
    [$user, $entity, $invoice] = invoicePaymentDetailsFixture();
    invoicePaymentBank($entity, [
        'account_name' => 'Property Loan',
        'account_purpose' => BankAccount::PURPOSE_LOAN,
    ]);

    expect(InvoicePaymentDetails::forInvoice($invoice->fresh(['asset']), $entity))->toBeNull();

    $this->actingAs($user)
        ->get(route('business-entities.invoices.show', [$entity, $invoice]))
        ->assertSuccessful()
        ->assertDontSee('Pay To', false)
        ->assertDontSee('Account 99887766', false);
});

it('omits pay to details when two general accounts exist and the property has no collection account', function () {
    [, $entity, $invoice] = invoicePaymentDetailsFixture();
    invoicePaymentBank($entity, [
        'account_name' => 'Operating One',
        'account_number' => '11112222',
    ]);
    invoicePaymentBank($entity, [
        'account_name' => 'Operating Two',
        'account_number' => '33334444',
    ]);

    expect(InvoicePaymentDetails::forInvoice($invoice->fresh(['asset']), $entity))->toBeNull();
});

it('omits pay to details when two rent receiving accounts exist and the property has no collection account', function () {
    [, $entity, $invoice] = invoicePaymentDetailsFixture();
    invoicePaymentBank($entity, [
        'account_name' => 'Rent Receiving One',
        'account_number' => '11112222',
        'account_purpose' => BankAccount::PURPOSE_RENT_RECEIVING,
    ]);
    invoicePaymentBank($entity, [
        'account_name' => 'Rent Receiving Two',
        'account_number' => '33334444',
        'account_purpose' => BankAccount::PURPOSE_RENT_RECEIVING,
    ]);

    expect(InvoicePaymentDetails::forInvoice($invoice->fresh(['asset']), $entity))->toBeNull();
});

it('uses the corporate trustee bank account when the trust has no payable account', function () {
    [, $entity, $invoice] = invoicePaymentDetailsFixture();
    $trustee = BusinessEntity::create([
        'legal_name' => 'Trustee Company Pty Ltd',
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Trustee Street',
        'registered_email' => 'trustee-pay@example.test',
        'phone_number' => '0400000000',
        'user_id' => $entity->user_id,
    ]);
    EntityPerson::create([
        'business_entity_id' => $entity->id,
        'entity_trustee_id' => $trustee->id,
        'role' => 'Trustee',
        'role_status' => 'Active',
        'appointment_date' => '2024-01-01',
    ]);
    invoicePaymentBank($trustee, [
        'account_name' => 'Trustee Rent',
        'account_number' => '77778888',
        'account_purpose' => BankAccount::PURPOSE_RENT_RECEIVING,
    ]);

    $details = InvoicePaymentDetails::forInvoice($invoice->fresh(['asset']), $entity);

    expect($details)->not->toBeNull()
        ->and($details['account_name'])->toBe('Trustee Rent')
        ->and($details['account_number'])->toBe('77778888')
        ->and($details['reference'])->toBe('INV-PAY-100');
});

it('includes pay to details in the default invoice email body', function () {
    [, $entity, $invoice] = invoicePaymentDetailsFixture();
    invoicePaymentBank($entity);

    $body = InvoiceEmailMessage::body($invoice->fresh(['asset']), $entity);

    expect($body)->toContain('Pay to:')
        ->and($body)->toContain('BSB: 123-456')
        ->and($body)->toContain('Account: 99887766')
        ->and($body)->toContain('Reference: INV-PAY-100');
});
