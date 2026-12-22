<?php

use Tests\TestCase;

uses(TestCase::class);

it('registers the invoice download route', function () {
    expect(route('business-entities.invoices.download', [1, 1]))
        ->toContain('/business-entities/1/invoices/1/download');
});

it('includes download actions on the invoice index and show views', function () {
    $index = file_get_contents(resource_path('views/invoices/index.blade.php'));
    $show = file_get_contents(resource_path('views/invoices/show.blade.php'));
    $print = file_get_contents(resource_path('views/invoices/print.blade.php'));
    $form = file_get_contents(resource_path('views/invoices/partials/form.blade.php'));
    $edit = file_get_contents(resource_path('views/invoices/edit.blade.php'));
    $controller = file_get_contents(app_path('Http/Controllers/InvoiceController.php'));
    $routes = file_get_contents(base_path('routes/web.php'));

    expect($index)->toContain('business-entities.invoices.show')
        ->and($index)->toContain('statusBadge')
        ->and($index)->toContain('Unpaid Invoices')
        ->and($index)->toContain('invoice_filter_q')
        ->and($index)->toContain('Overdue')
        ->and($index)->toContain('Filters')
        ->and($index)->toContain('lucide-filter')
        ->and($index)->toContain('filtersOpen')
        ->and($index)->toContain('invoice-filters-panel')
        ->and($index)->toContain('Invoice List')
        ->and($show)->toContain('business-entities.invoices.download')
        ->and($show)->toContain('Bill To')
        ->and($show)->toContain('Amount Due')
        ->and($show)->toContain('Line Items')
        ->and($show)->toContain('>Account</th>')
        ->and($show)->toContain('line-account-label')
        ->and($print)->not->toContain('>Account</th>')
        ->and($print)->not->toContain('line-account-label')
        ->and($print)->toContain('Print / Save as PDF')
        ->and($print)->toContain('Bill To')
        ->and($print)->toContain('invoices.partials.pay-to')
        ->and($show)->toContain('invoices.partials.pay-to')
        ->and($print)->toContain('customer-abn')
        ->and($print)->toContain('InvoiceDocument::money')
        ->and($print)->not->toContain('Amounts in')
        ->and($print)->toContain('class="card"')
        ->and($print)->toContain('InvoiceDocument::title')
        ->and($print)->toContain('class="page"')
        ->and($edit)->toContain('Edit Invoice')
        ->and($form)->toContain('Invoice Schedule &amp; GST')
        ->and($form)->toContain('Customer &amp; Lease')
        ->and($form)->toContain('Yes — 10% inclusive')
        ->and($form)->toContain('Save &amp; Post')
        ->and($controller)->toContain('function download(')
        ->and($controller)->toContain("view('invoices.print'")
        ->and($routes)->toContain("name('business-entities.invoices.download')");
});
