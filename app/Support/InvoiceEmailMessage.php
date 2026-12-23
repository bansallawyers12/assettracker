<?php

namespace App\Support;

use App\Models\BusinessEntity;
use App\Models\Invoice;

class InvoiceEmailMessage
{
    public static function body(Invoice $invoice, BusinessEntity $businessEntity): string
    {
        $customer = trim((string) $invoice->customer_name);
        $greeting = $customer !== '' ? 'Hello '.$customer.',' : 'Hello,';
        $amount = number_format((float) $invoice->total_amount, 2);
        $currency = trim((string) ($invoice->currency ?: 'AUD'));
        $lines = [
            $greeting,
            '',
            'Please find invoice '.$invoice->invoice_number.' attached.',
            '',
            'Amount: $'.$amount.($currency !== '' ? ' '.$currency : ''),
        ];

        if ($invoice->due_date) {
            $lines[] = 'Due: '.$invoice->due_date->format('d/m/Y');
        }

        $paymentDetails = InvoicePaymentDetails::forInvoice($invoice, $businessEntity);

        if ($paymentDetails !== null) {
            $lines[] = '';
            $lines[] = 'Pay to:';
            $lines[] = $paymentDetails['account_name'];
            if ($paymentDetails['bank_name'] !== '') {
                $lines[] = $paymentDetails['bank_name'];
            }
            $lines[] = 'BSB: '.$paymentDetails['bsb'];
            $lines[] = 'Account: '.$paymentDetails['account_number'];
            $lines[] = 'Reference: '.$paymentDetails['reference'];
        }

        $lines[] = '';
        $lines[] = 'Kind regards,';
        $lines[] = $businessEntity->invoiceSellerName();

        return implode("\n", $lines);
    }
}
