@php
    $paymentDetails = $paymentDetails ?? \App\Support\InvoicePaymentDetails::forInvoice($invoice, $businessEntity);
    $variant = $variant ?? 'show';
@endphp

@if ($paymentDetails)
    @if ($variant === 'print')
        <div class="pay-to">
            <span class="label">Pay To</span>
            <div class="name">{{ $paymentDetails['account_name'] }}</div>
            @if ($paymentDetails['bank_name'] !== '')
                <div class="line">{{ $paymentDetails['bank_name'] }}</div>
            @endif
            <div class="line">BSB {{ $paymentDetails['bsb'] }}</div>
            <div class="line">Account {{ $paymentDetails['account_number'] }}</div>
            <div class="line">Reference {{ $paymentDetails['reference'] }}</div>
        </div>
    @else
        <div>
            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Pay To</p>
            <p class="mt-1 text-sm font-semibold text-gray-900 dark:text-white">{{ $paymentDetails['account_name'] }}</p>
            @if ($paymentDetails['bank_name'] !== '')
                <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">{{ $paymentDetails['bank_name'] }}</p>
            @endif
            <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">BSB {{ $paymentDetails['bsb'] }}</p>
            <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">Account {{ $paymentDetails['account_number'] }}</p>
            <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">Reference {{ $paymentDetails['reference'] }}</p>
        </div>
    @endif
@endif
