<?php

use App\Models\Lease;
use App\Support\RentInvoiceWorkflowDates;
use Carbon\Carbon;
use Tests\TestCase;

uses(TestCase::class);

function workflowDatesLease(string $start = '2026-01-01'): Lease
{
    return new Lease([
        'start_date' => $start,
        'payment_frequency' => 'Monthly',
        'rental_amount' => 1100,
    ]);
}

it('sets due on the 15th when due day is 15', function () {
    $dates = RentInvoiceWorkflowDates::forMonth(workflowDatesLease(), 1, 15, 13, Carbon::parse('2026-01-01'));

    expect($dates['issue_date']->toDateString())->toBe('2026-01-01')
        ->and($dates['due_date']->toDateString())->toBe('2026-01-15')
        ->and($dates['email_on']->toDateString())->toBe('2026-01-13');
});

it('moves the due date to next month when due day is before issue day', function () {
    $dates = RentInvoiceWorkflowDates::forMonth(workflowDatesLease(), 20, 15, 22, Carbon::parse('2026-01-01'));

    expect($dates['issue_date']->toDateString())->toBe('2026-01-20')
        ->and($dates['due_date']->toDateString())->toBe('2026-02-15')
        ->and($dates['email_on']->toDateString())->toBe('2026-01-22');
});

it('clamps day 31 to the last day of February', function () {
    $dates = RentInvoiceWorkflowDates::forMonth(workflowDatesLease(), 31, 31, 31, Carbon::parse('2026-02-01'));

    expect($dates['issue_date']->toDateString())->toBe('2026-02-28')
        ->and($dates['due_date']->toDateString())->toBe('2026-02-28')
        ->and($dates['email_on']->toDateString())->toBe('2026-02-28');
});

it('uses the lease start as the first issue date and moves due to next month when the due day has passed', function () {
    $dates = RentInvoiceWorkflowDates::forMonth(workflowDatesLease('2026-01-20'), 1, 15, 13, Carbon::parse('2026-01-01'));

    expect($dates['issue_date']->toDateString())->toBe('2026-01-20')
        ->and($dates['due_date']->toDateString())->toBe('2026-02-15');
});

it('rejects a send day that falls after the due date', function () {
    expect(RentInvoiceWorkflowDates::sendFallsAfterDue(workflowDatesLease(), 1, 15, 16))->toBeTrue()
        ->and(RentInvoiceWorkflowDates::sendFallsAfterDue(workflowDatesLease(), 1, 15, 13))->toBeFalse();
});

it('samples send-day validation from the Melbourne calendar day', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-01 00:30:00', 'Australia/Melbourne'));

    expect(RentInvoiceWorkflowDates::day(now())->toDateString())->toBe('2026-02-28')
        ->and(RentInvoiceWorkflowDates::sendFallsAfterDue(workflowDatesLease(), 1, 15, 16))->toBeTrue()
        ->and(RentInvoiceWorkflowDates::sendFallsAfterDue(workflowDatesLease(), 1, 15, 13))->toBeFalse();

    Carbon::setTestNow();
});
