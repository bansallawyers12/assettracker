<?php

use App\Mail\InvoiceMail;
use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\RentInvoiceWorkflow;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\User;
use App\Services\RentInvoiceService;
use App\Services\RentInvoiceWorkflowRunner;
use App\Services\UpcomingRentInvoiceMailer;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function workflowEntity(): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => 'Workflow Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Rent Street',
        'registered_email' => 'rent@example.test',
        'phone_number' => '0400000001',
    ]);
}

function workflowLease(BusinessEntity $entity, array $leaseOverrides = [], array $tenantOverrides = []): Lease
{
    $asset = Asset::create([
        'business_entity_id' => $entity->id,
        'asset_type' => 'House Rented',
        'name' => '88 Lease Lane',
        'acquisition_date' => '2025-01-01',
        'acquisition_cost' => 400000,
        'current_value' => 420000,
        'status' => 'Active',
    ]);

    $tenant = Tenant::create(array_merge([
        'asset_id' => $asset->id,
        'name' => 'Sam Tenant',
        'email' => 'sam@example.test',
    ], $tenantOverrides));

    return Lease::create(array_merge([
        'asset_id' => $asset->id,
        'tenant_id' => $tenant->id,
        'rental_amount' => 1100,
        'payment_frequency' => 'Monthly',
        'start_date' => '2026-01-01',
        'end_date' => null,
    ], $leaseOverrides));
}

function activateWorkflow(Lease $lease, array $overrides = []): RentInvoiceWorkflow
{
    return RentInvoiceWorkflow::query()->updateOrCreate(
        ['lease_id' => $lease->id],
        array_merge(RentInvoiceWorkflow::defaults(), [
            'is_active' => true,
            'issue_day' => 1,
            'due_day' => 15,
            'send_day' => 13,
        ], $overrides),
    );
}

it('creates a due-day-15 invoice on the 15th and emails it on the send day', function () {
    Mail::fake();
    Storage::fake('s3');
    User::factory()->create();
    $lease = workflowLease(workflowEntity());
    activateWorkflow($lease);

    $this->travelTo(Carbon::parse('2026-01-01 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    $invoice = Invoice::query()->where('lease_id', $lease->id)->first();

    expect($invoice)->not->toBeNull()
        ->and($invoice->issue_date->toDateString())->toBe('2026-01-01')
        ->and($invoice->due_date->toDateString())->toBe('2026-01-15')
        ->and($invoice->email_on->toDateString())->toBe('2026-01-13')
        ->and($invoice->status)->toBe('approved')
        ->and($invoice->is_posted)->toBeTrue()
        ->and($invoice->last_invoice_emailed_at)->toBeNull();

    $this->travelTo(Carbon::parse('2026-01-13 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    expect($invoice->fresh()->last_invoice_emailed_at)->not->toBeNull();
    Mail::assertSent(InvoiceMail::class, 1);
});

it('lets a different lease use another due day', function () {
    Mail::fake();
    Storage::fake('s3');
    $entity = workflowEntity();
    $fifteenth = workflowLease($entity);
    $eighth = workflowLease($entity, ['rental_amount' => 900]);
    activateWorkflow($fifteenth, ['due_day' => 15, 'send_day' => 13]);
    activateWorkflow($eighth, ['due_day' => 8, 'send_day' => 6]);

    $this->travelTo(Carbon::parse('2026-01-01 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    expect(Invoice::query()->where('lease_id', $fifteenth->id)->first()->due_date->toDateString())->toBe('2026-01-15')
        ->and(Invoice::query()->where('lease_id', $eighth->id)->first()->due_date->toDateString())->toBe('2026-01-08');
});

it('does not duplicate the invoice or the email on a second run', function () {
    Mail::fake();
    Storage::fake('s3');
    User::factory()->create();
    $lease = workflowLease(workflowEntity());
    activateWorkflow($lease);

    $this->travelTo(Carbon::parse('2026-01-13 07:00:00', 'Australia/Melbourne'));
    $runner = app(RentInvoiceWorkflowRunner::class);
    $runner->run();
    $runner->run();

    expect(Invoice::query()->where('lease_id', $lease->id)->count())->toBe(1)
        ->and(Invoice::query()->where('lease_id', $lease->id)->first()->last_invoice_emailed_at)->not->toBeNull();
    Mail::assertSent(InvoiceMail::class, 1);
});

it('does not email a draft invoice', function () {
    Mail::fake();
    Storage::fake('s3');
    User::factory()->create();
    $lease = workflowLease(workflowEntity());
    activateWorkflow($lease, ['auto_post' => false]);

    $this->travelTo(Carbon::parse('2026-01-13 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    $invoice = Invoice::query()->where('lease_id', $lease->id)->first();

    expect($invoice->status)->toBe('draft')
        ->and($invoice->is_posted)->toBeFalse()
        ->and($invoice->last_invoice_emailed_at)->toBeNull();
    Mail::assertNothingSent();
});

it('skips a missing tenant email and records the reason', function () {
    Mail::fake();
    Storage::fake('s3');
    $lease = workflowLease(workflowEntity(), [], ['email' => null]);
    $workflow = activateWorkflow($lease);

    $this->travelTo(Carbon::parse('2026-01-13 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    $invoice = Invoice::query()->where('lease_id', $lease->id)->first();

    expect($invoice)->not->toBeNull()
        ->and($invoice->status)->toBe('approved')
        ->and($invoice->last_invoice_emailed_at)->toBeNull()
        ->and($workflow->fresh()->last_error)->toBe('Tenant email is missing.');
    Mail::assertNothingSent();
});

it('rejects a send day after the due day', function () {
    $user = User::factory()->create();
    $entity = workflowEntity();
    $lease = workflowLease($entity);

    $this->actingAs($user)
        ->from(route('business-entities.rent-invoices.index', $entity))
        ->put(route('business-entities.rent-invoices.workflow.update', [$entity, $lease]), [
            'workflow_lease_id' => $lease->id,
            'workflow_is_active' => '1',
            'workflow_auto_post' => '1',
            'workflow_issue_day' => 1,
            'workflow_due_day' => 15,
            'workflow_send_day' => 16,
        ])
        ->assertRedirect(route('business-entities.rent-invoices.index', $entity))
        ->assertSessionHasErrors('workflow_send_day');

    expect(RentInvoiceWorkflow::query()->where('lease_id', $lease->id)->exists())->toBeFalse();
});

it('does not change a posted invoice', function () {
    Mail::fake();
    Storage::fake('s3');
    $lease = workflowLease(workflowEntity());
    activateWorkflow($lease, ['amount' => 1500]);

    $this->travelTo(Carbon::parse('2026-01-01 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    $invoice = Invoice::query()->where('lease_id', $lease->id)->first();
    $invoice->update(['total_amount' => 999, 'due_date' => '2026-01-20']);

    activateWorkflow($lease, ['amount' => 1800, 'due_day' => 10, 'send_day' => 8]);
    app(RentInvoiceWorkflowRunner::class)->run();

    $invoice->refresh();

    expect((float) $invoice->total_amount)->toBe(999.0)
        ->and($invoice->due_date->toDateString())->toBe('2026-01-20')
        ->and(Invoice::query()->where('lease_id', $lease->id)->count())->toBe(1);
});

it('clamps day 31 to the last day of February', function () {
    Mail::fake();
    Storage::fake('s3');
    $lease = workflowLease(workflowEntity());
    activateWorkflow($lease, [
        'issue_day' => 31,
        'due_day' => 31,
        'send_day' => 31,
    ]);

    $this->travelTo(Carbon::parse('2026-02-28 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    $invoice = Invoice::query()->where('lease_id', $lease->id)->first();

    expect($invoice)->not->toBeNull()
        ->and($invoice->issue_date->toDateString())->toBe('2026-02-28')
        ->and($invoice->due_date->toDateString())->toBe('2026-02-28')
        ->and($invoice->email_on->toDateString())->toBe('2026-02-28');
});

it('does not bill a closed entity', function () {
    Mail::fake();
    Storage::fake('s3');
    $entity = workflowEntity();
    $lease = workflowLease($entity);
    activateWorkflow($lease);
    $entity->update(['closed_date' => '2026-01-01', 'status' => 'Closed']);

    $this->travelTo(Carbon::parse('2026-01-01 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    expect(Invoice::query()->where('lease_id', $lease->id)->exists())->toBeFalse();
});

it('still emails a stored send-date invoice after the workflow is paused', function () {
    Mail::fake();
    Storage::fake('s3');
    User::factory()->create();
    $lease = workflowLease(workflowEntity());
    $workflow = activateWorkflow($lease);

    $this->travelTo(Carbon::parse('2026-01-01 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    $workflow->update(['is_active' => false]);

    $this->travelTo(Carbon::parse('2026-01-13 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    expect(Invoice::query()->where('lease_id', $lease->id)->first()->last_invoice_emailed_at)->not->toBeNull();
    Mail::assertSent(InvoiceMail::class, 1);
});

it('leaves a catch-up invoice with no send date to the morning mailer', function () {
    Mail::fake();
    Storage::fake('s3');
    User::factory()->create();
    $lease = workflowLease(workflowEntity());
    $invoice = app(RentInvoiceService::class)->createRentInvoice($lease, Carbon::parse('2026-01-01'));
    activateWorkflow($lease);

    $this->travelTo(Carbon::parse('2026-01-06 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    expect($invoice->fresh()->is_posted)->toBeTrue()
        ->and($invoice->fresh()->email_on)->toBeNull()
        ->and($invoice->fresh()->last_invoice_emailed_at)->toBeNull();
    Mail::assertNothingSent();

    $this->travelTo(Carbon::parse('2026-01-06 08:00:00', 'Australia/Melbourne'));
    expect(app(UpcomingRentInvoiceMailer::class)->sendDueSoon()['sent'])->toBe(1);
});

it('creates a missing commission bill when the rent invoice already exists', function () {
    Mail::fake();
    Storage::fake('s3');
    $lease = workflowLease(workflowEntity());
    app(RentInvoiceService::class)->createRentInvoice($lease, Carbon::parse('2026-01-01'));
    activateWorkflow($lease, ['commission_percent' => 10, 'agent_name' => 'Lee Agent']);

    $this->travelTo(Carbon::parse('2026-01-01 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    $fee = Transaction::query()->where('transaction_type', 'management_fees')->first();

    expect($fee)->not->toBeNull()
        ->and((float) $fee->amount)->toBe(110.0)
        ->and($fee->vendor_name)->toBe('Lee Agent');
});

it('emails on the stored send date after the workflow send day changes', function () {
    Mail::fake();
    Storage::fake('s3');
    User::factory()->create();
    $lease = workflowLease(workflowEntity());
    activateWorkflow($lease);

    $this->travelTo(Carbon::parse('2026-01-01 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    activateWorkflow($lease, ['send_day' => 10]);

    $this->travelTo(Carbon::parse('2026-01-10 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    expect(Invoice::query()->where('lease_id', $lease->id)->first()->last_invoice_emailed_at)->toBeNull();
    Mail::assertNothingSent();

    $this->travelTo(Carbon::parse('2026-01-13 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    expect(Invoice::query()->where('lease_id', $lease->id)->first()->last_invoice_emailed_at)->not->toBeNull();
    Mail::assertSent(InvoiceMail::class, 1);
});

it('clears a stale missing-email skip reason after the tenant email is added', function () {
    Mail::fake();
    Storage::fake('s3');
    $lease = workflowLease(workflowEntity(), [], ['email' => null]);
    $workflow = activateWorkflow($lease);

    $this->travelTo(Carbon::parse('2026-01-13 07:00:00', 'Australia/Melbourne'));
    app(RentInvoiceWorkflowRunner::class)->run();

    $lease->tenant->update(['email' => 'sam@example.test']);
    $invoice = Invoice::query()->where('lease_id', $lease->id)->first();

    expect(app(RentInvoiceWorkflowRunner::class)->skipReason($lease->fresh(['tenant']), $workflow->fresh(), $invoice))
        ->toBeNull();
});

it('blocks a viewer from saving a lease workflow', function () {
    $viewer = User::factory()->viewer()->create();
    $entity = workflowEntity();
    $lease = workflowLease($entity);

    $this->actingAs($viewer)
        ->post(route('business-entities.assets.leases.store', [$entity, $lease->asset]), [
            'tenant_id' => $lease->tenant_id,
            'rental_amount' => 1100,
            'payment_frequency' => 'Monthly',
            'start_date' => '2026-01-01',
            'workflow_is_active' => '1',
            'workflow_auto_post' => '1',
            'workflow_issue_day' => 1,
            'workflow_due_day' => 15,
            'workflow_send_day' => 13,
        ])
        ->assertForbidden();
});

it('blocks saving a lease workflow on a closed entity', function () {
    $user = User::factory()->create();
    $entity = workflowEntity();
    $lease = workflowLease($entity);
    $entity->update(['closed_date' => '2026-01-01', 'status' => 'Closed']);

    $this->actingAs($user)
        ->patch(route('business-entities.assets.leases.update', [$entity, $lease->asset, $lease]), [
            'tenant_id' => $lease->tenant_id,
            'rental_amount' => 1100,
            'payment_frequency' => 'Monthly',
            'start_date' => '2026-01-01',
            'workflow_is_active' => '1',
            'workflow_auto_post' => '1',
            'workflow_issue_day' => 1,
            'workflow_due_day' => 15,
            'workflow_send_day' => 13,
        ])
        ->assertForbidden();
});

it('rejects an active workflow on a weekly lease', function () {
    $user = User::factory()->create();
    $entity = workflowEntity();
    $lease = workflowLease($entity, ['payment_frequency' => 'Weekly']);

    $this->actingAs($user)
        ->from(route('business-entities.rent-invoices.index', $entity))
        ->put(route('business-entities.rent-invoices.workflow.update', [$entity, $lease]), [
            'workflow_lease_id' => $lease->id,
            'workflow_is_active' => '1',
            'workflow_auto_post' => '1',
            'workflow_issue_day' => 1,
            'workflow_due_day' => 15,
            'workflow_send_day' => 13,
        ])
        ->assertRedirect(route('business-entities.rent-invoices.index', $entity))
        ->assertSessionHasErrors('workflow_is_active');
});

it('does not reuse another lease workflow old input after a failed save', function () {
    $user = User::factory()->create();
    $entity = workflowEntity();
    $first = workflowLease($entity);
    $second = workflowLease($entity, ['rental_amount' => 900]);
    activateWorkflow($second, ['send_day' => 13, 'due_day' => 15, 'issue_day' => 1]);

    $this->actingAs($user)
        ->from(route('business-entities.rent-invoices.index', $entity))
        ->put(route('business-entities.rent-invoices.workflow.update', [$entity, $first]), [
            'workflow_lease_id' => $first->id,
            'workflow_is_active' => '1',
            'workflow_auto_post' => '1',
            'workflow_issue_day' => 1,
            'workflow_due_day' => 15,
            'workflow_send_day' => 16,
        ])
        ->assertRedirect(route('business-entities.rent-invoices.index', $entity))
        ->assertSessionHasErrors('workflow_send_day');

    $html = $this->actingAs($user)
        ->get(route('business-entities.rent-invoices.index', $entity))
        ->assertSuccessful()
        ->getContent();

    expect($html)->toContain('id="workflow-modal-'.$second->id.'"')
        ->and($html)->toContain('name="workflow_send_day" min="1" max="31" required')
        ->and(substr_count($html, 'value="16"'))->toBe(1);
});
