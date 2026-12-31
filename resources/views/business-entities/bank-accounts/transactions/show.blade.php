<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center gap-4">
            <h2 class="font-semibold text-2xl text-gray-900 dark:text-white leading-tight">
                Transaction Details
            </h2>
            <div class="flex gap-2">
                <a href="{{ route('business-entities.transactions.edit', array_filter([
                        $businessEntity,
                        $transaction,
                        'return_to' => $returnTo ?? null,
                        'return_query' => $returnQuery ?? null,
                    ], fn ($value) => $value !== null && $value !== '')) }}"
                   class="inline-flex items-center px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-medium shadow-xs transition-colors">
                    Edit
                </a>
                <a href="{{ $backUrl ?? route('business-entities.show', $businessEntity) }}"
                   class="inline-flex items-center px-4 py-2 bg-gray-200 hover:bg-gray-300 dark:bg-gray-700 dark:hover:bg-gray-600 text-gray-800 dark:text-gray-100 rounded-lg text-sm font-medium shadow-xs transition-colors">
                    {{ $backLabel ?? 'Back to Entity' }}
                </a>
            </div>
        </div>
    </x-slot>

    <div class="py-8 w-full px-4 sm:px-6 lg:px-8">
        <div class="bg-white dark:bg-gray-900 rounded-xl shadow-lg border border-gray-100 dark:border-gray-800">

            {{-- Header bar --}}
            <div class="px-6 py-4 border-b border-gray-100 dark:border-gray-700 flex items-center justify-between">
                <div>
                    <p class="text-xs text-gray-500 dark:text-gray-400">Entity</p>
                    <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ $businessEntity->legal_name }}</p>
                </div>
                <div class="text-right">
                    <p class="text-xs text-gray-500 dark:text-gray-400">Bank Account</p>
                    <p class="text-sm font-semibold text-gray-900 dark:text-white">
                        @if ($bankAccount)
                            {{ $bankAccount->bank_name }}{{ $bankAccount->account_name ? ' ('.$bankAccount->account_name.')' : '' }}
                        @else
                            —
                        @endif
                    </p>
                </div>
            </div>

            <div class="p-6 grid grid-cols-1 sm:grid-cols-2 gap-6">
                <div>
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Date</p>
                    <p class="text-sm text-gray-900 dark:text-gray-100">{{ $transaction->date?->format('d/m/Y') ?? '—' }}</p>
                </div>

                <div>
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Amount</p>
                    <p class="text-sm font-semibold text-gray-900 dark:text-gray-100">${{ number_format((float) $transaction->amount, 2) }}</p>
                </div>

                <div class="sm:col-span-2">
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Description</p>
                    <p class="text-sm text-gray-900 dark:text-gray-100">{{ $transaction->description ?? '—' }}</p>
                </div>

                <div class="sm:col-span-2">
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Vendor</p>
                    <p class="text-sm text-gray-900 dark:text-gray-100">{{ $transaction->vendor_display ?? '—' }}</p>
                </div>

                <div>
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Transaction Type</p>
                    <p class="text-sm text-gray-900 dark:text-gray-100">
                        @if ($transaction->transaction_type === \App\Models\Transaction::TYPE_SPLIT)
                            Split remittance
                        @else
                            {{ \App\Models\Transaction::allTypes()[$transaction->transaction_type] ?? '—' }}
                        @endif
                    </p>
                </div>

                @if ($transaction->counterpartBankAccount)
                    <div>
                        <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Transfer counterpart</p>
                        <p class="text-sm text-gray-900 dark:text-gray-100">{{ $transaction->counterpartBankAccount->displayLabel() }}</p>
                    </div>
                @endif

                <div>
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Invoice Number</p>
                    <p class="text-sm text-gray-900 dark:text-gray-100">{{ $transaction->invoice_number ?? '—' }}</p>
                </div>

                @if ($transaction->invoicePaymentAllocations->isNotEmpty())
                    <div class="sm:col-span-2" data-applied-to-invoice>
                        <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Applied to invoice</p>
                        <ul class="space-y-1">
                            @foreach ($transaction->invoicePaymentAllocations as $allocation)
                                @php $appliedInvoice = $allocation->invoice; @endphp
                                <li class="text-sm text-gray-900 dark:text-gray-100">
                                    @if ($appliedInvoice)
                                        <a href="{{ route('business-entities.invoices.show', [$appliedInvoice->business_entity_id, $appliedInvoice]) }}"
                                           class="text-blue-600 hover:underline dark:text-blue-400"
                                           data-transaction-invoice-link>
                                            {{ $appliedInvoice->invoice_number }}
                                        </a>
                                        <span class="text-gray-500 dark:text-gray-400">
                                            · ${{ number_format((float) $allocation->amount, 2) }}
                                        </span>
                                    @else
                                        —
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($transaction->relatedEntity)
                    <div>
                        <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Director / Related Entity</p>
                        <p class="text-sm text-gray-900 dark:text-gray-100">{{ $transaction->relatedEntity->legal_name }}</p>
                    </div>
                @endif

                <div>
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Asset</p>
                    @if ($transaction->asset)
                        <a href="{{ route('business-entities.assets.show', [$businessEntity->id, $transaction->asset_id]) }}#tab_transactions" class="text-sm text-purple-600 hover:text-purple-800 dark:text-purple-400 dark:hover:text-purple-300">{{ $transaction->asset->name }}</a>
                    @else
                        <p class="text-sm text-gray-500 dark:text-gray-400">—</p>
                    @endif
                </div>

                <div>
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Payment Status</p>
                    @if (($transaction->payment_status ?? 'paid') === 'draft')
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-slate-100 text-slate-800 dark:bg-slate-800 dark:text-slate-200">Draft</span>
                    @elseif (($transaction->payment_status ?? 'paid') === 'unpaid')
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200">Unpaid</span>
                    @else
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200">Paid</span>
                    @endif
                </div>

                @if (in_array($transaction->payment_status ?? 'paid', ['unpaid', 'draft'], true))
                    <div>
                        <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Due Date</p>
                        <p class="text-sm text-gray-900 dark:text-gray-100">{{ $transaction->due_date?->format('d/m/Y') ?? '—' }}</p>
                    </div>
                @else
                    <div>
                        <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Payment Date</p>
                        <p class="text-sm text-gray-900 dark:text-gray-100">{{ $transaction->paid_at?->format('d/m/Y') ?? '—' }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Payment Method</p>
                        <p class="text-sm text-gray-900 dark:text-gray-100">{{ \App\Models\Transaction::$paymentMethods[$transaction->payment_method] ?? ($transaction->payment_method ? ucfirst($transaction->payment_method) : '—') }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Payment Channel</p>
                        <p class="text-sm text-gray-900 dark:text-gray-100">
                            @if ($transaction->bank_account_id)
                                {{ \App\Models\Transaction::$paymentChannels[$transaction->payment_channel ?? \App\Models\Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT] ?? '—' }}
                            @else
                                —
                            @endif
                        </p>
                        @if (\App\Models\Transaction::usesDirectorLoanFundingChannel($transaction->payment_channel ?? null))
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ \App\Models\Transaction::nonBankFundingGlHint() }}</p>
                        @endif
                    </div>
                    <div>
                        <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">
                            {{ $transaction->direction === 'income' ? 'Received By' : 'Paid By' }}
                        </p>
                        <p class="text-sm text-gray-900 dark:text-gray-100">{{ $transaction->paid_by ? $transaction->paid_by_display : '—' }}</p>
                    </div>
                    @if ($transaction->bankAccount)
                        <div>
                            <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Bank account</p>
                            <p class="text-sm text-gray-900 dark:text-gray-100">{{ $transaction->bankAccount->transactionAccountLabel() }}</p>
                        </div>
                    @endif
                @endif

                <div>
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Match Status</p>
                    @if ($transaction->bankStatementEntries()->exists())
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200">
                            Matched
                        </span>
                    @else
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-orange-100 text-orange-800 dark:bg-orange-900 dark:text-orange-200">
                            Unmatched
                        </span>
                    @endif
                </div>

                <div>
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">GST Amount</p>
                    <p class="text-sm text-gray-900 dark:text-gray-100">
                        {{ $transaction->gst_amount ? '$'.number_format((float) $transaction->gst_amount, 2) : '—' }}
                    </p>
                </div>

                <div>
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">GST basis</p>
                    <p class="text-sm text-gray-900 dark:text-gray-100">
                        {{ $transaction->gst_basis ? (\App\Models\Transaction::$gstBasisLabels[$transaction->gst_basis] ?? $transaction->gst_basis) : '—' }}
                    </p>
                </div>

                <div>
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">GST Status</p>
                    <p class="text-sm text-gray-900 dark:text-gray-100">
                        {{ \App\Models\Transaction::$gstStatusLabels[$transaction->gst_status] ?? ($transaction->gst_status ? ucfirst($transaction->gst_status) : '—') }}
                    </p>
                </div>

                <div>
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Subject to BAS</p>
                    <p class="text-sm text-gray-900 dark:text-gray-100">{{ $transaction->subject_to_bas ? 'Yes' : 'No' }}</p>
                </div>

                <div>
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Flagged</p>
                    <p class="text-sm text-gray-900 dark:text-gray-100">{{ $transaction->is_flagged ? 'Yes' : 'No' }}</p>
                </div>

                <div class="sm:col-span-2">
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Comments</p>
                    <p class="text-sm text-gray-900 dark:text-gray-100">{{ $transaction->comments ?: '—' }}</p>
                </div>

                @include('business-entities.bank-accounts.transactions.partials.attachments-display', [
                    'businessEntity' => $businessEntity,
                    'transaction' => $transaction,
                ])
            </div>

            @if ($transaction->lines->isNotEmpty())
                <div class="px-6 pb-6">
                    <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-3">Allocations</h3>
                    <div class="overflow-x-auto rounded-lg border border-gray-100 dark:border-gray-700">
                        <table class="min-w-full text-sm">
                            <thead class="bg-gray-50 dark:bg-gray-800/60 text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="px-3 py-2 font-medium">Type</th>
                                    <th class="px-3 py-2 font-medium">Description</th>
                                    <th class="px-3 py-2 font-medium text-right">Amount</th>
                                    <th class="px-3 py-2 font-medium text-right">GST</th>
                                    <th class="px-3 py-2 font-medium">Vendor</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                @foreach ($transaction->lines as $line)
                                    <tr class="bg-white dark:bg-gray-900">
                                        <td class="px-3 py-2 text-gray-900 dark:text-gray-100">
                                            {{ \App\Models\Transaction::allTypes()[$line->transaction_type] ?? $line->transaction_type }}
                                        </td>
                                        <td class="px-3 py-2 text-gray-700 dark:text-gray-300">{{ $line->description ?? '—' }}</td>
                                        <td class="px-3 py-2 text-right tabular-nums text-gray-900 dark:text-gray-100">
                                            {{ $line->direction === 'income' ? '+' : '−' }}${{ number_format((float) $line->amount, 2) }}
                                        </td>
                                        <td class="px-3 py-2 text-right tabular-nums text-gray-700 dark:text-gray-300">
                                            {{ $line->gst_amount ? '$'.number_format((float) $line->gst_amount, 2) : '—' }}
                                        </td>
                                        <td class="px-3 py-2 text-gray-700 dark:text-gray-300">{{ $line->vendor_display ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
