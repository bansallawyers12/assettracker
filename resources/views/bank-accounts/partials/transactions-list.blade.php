@php
    use App\Models\Transaction;
@endphp

@if($transactions->isEmpty())
    <p class="text-sm text-gray-500 dark:text-gray-400 text-center py-6">
        @if(! empty($filtersActive))
            No transactions match these filters.
        @else
            No transactions on this account yet.
        @endif
    </p>
@else
    <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
        <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
            <thead class="bg-gray-50 dark:bg-gray-800/80">
                <tr>
                    <th class="px-4 py-2 text-left text-xs font-semibold uppercase text-gray-600 dark:text-gray-300">Date</th>
                    <th class="px-4 py-2 text-left text-xs font-semibold uppercase text-gray-600 dark:text-gray-300">Amount</th>
                    <th class="px-4 py-2 text-left text-xs font-semibold uppercase text-gray-600 dark:text-gray-300">Description</th>
                    <th class="px-4 py-2 text-left text-xs font-semibold uppercase text-gray-600 dark:text-gray-300">Entity</th>
                    <th class="px-4 py-2 text-left text-xs font-semibold uppercase text-gray-600 dark:text-gray-300">Asset</th>
                    <th class="px-4 py-2 text-left text-xs font-semibold uppercase text-gray-600 dark:text-gray-300">Type</th>
                    <th class="px-4 py-2 text-left text-xs font-semibold uppercase text-gray-600 dark:text-gray-300">Account / GST</th>
                    <th class="px-4 py-2 text-left text-xs font-semibold uppercase text-gray-600 dark:text-gray-300">Markers</th>
                    <th class="px-4 py-2 text-left text-xs font-semibold uppercase text-gray-600 dark:text-gray-300">Payment</th>
                    <th class="px-4 py-2 text-left text-xs font-semibold uppercase text-gray-600 dark:text-gray-300">Bank</th>
                    <th class="px-4 py-2 text-right text-xs font-semibold uppercase text-gray-600 dark:text-gray-300">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 bg-white dark:divide-gray-700 dark:bg-gray-900">
                @foreach($transactions as $transaction)
                    @php
                        $txEntity = $transaction->businessEntity;
                        $txEntityId = (int) $transaction->business_entity_id;
                        $signedAmount = $transaction->bankAccountSignedAmount();
                    @endphp
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60" data-bank-transaction-row="{{ $transaction->id }}">
                        <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300 whitespace-nowrap">
                            {{ $transaction->date?->format('d/m/Y') ?? '—' }}
                        </td>
                        <td class="px-4 py-3 text-sm font-medium tabular-nums whitespace-nowrap">
                            @if ($signedAmount >= 0)
                                <span class="text-green-700 dark:text-green-400">+${{ number_format(abs($signedAmount), 2) }}</span>
                            @else
                                <span class="text-red-700 dark:text-red-400">−${{ number_format(abs($signedAmount), 2) }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300 max-w-[12rem] truncate" title="{{ $transaction->description }}">
                            {{ $transaction->description ?: '—' }}
                        </td>
                        <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300 max-w-[10rem] truncate">
                            {{ $txEntity?->legal_name ?? '—' }}
                        </td>
                        <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300 max-w-[10rem] truncate">
                            @if ($transaction->asset)
                                <a
                                    href="{{ route('business-entities.assets.show', [$txEntityId, $transaction->asset_id]) }}#tab_transactions"
                                    class="text-indigo-600 hover:text-indigo-800 dark:text-indigo-400 dark:hover:text-indigo-300"
                                >
                                    {{ $transaction->asset->name }}
                                </a>
                            @else
                                <span class="text-gray-400">—</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300 max-w-[10rem] truncate">
                            {{ Transaction::allTypes()[$transaction->transaction_type] ?? 'Unknown' }}
                        </td>
                        <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">
                            @php
                                $canRecode = $transaction->bankStatementEntries->isNotEmpty()
                                    && $transaction->transaction_type !== Transaction::TYPE_INVOICE_PAYMENT
                                    && ! $transaction->isSplit()
                                    && ! Transaction::isInternalTransfer((string) $transaction->transaction_type)
                                    && ! $transaction->isLoanLedgerMemoRepayment();
                                $statementEntry = $transaction->bankStatementEntries->first();
                            @endphp
                            @if ($canRecode)
                                <div class="min-w-[12rem] space-y-1" data-bank-tx-recode data-transaction-id="{{ $transaction->id }}" data-business-entity-id="{{ $txEntityId }}">
                                    <select data-bank-tx-recode-account class="block w-full rounded-md border-gray-300 py-1 text-xs shadow-xs dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                                        <option value="">Account…</option>
                                        @foreach(($chartAccounts ?? collect()) as $chartAccount)
                                            <option value="{{ $chartAccount->id }}" @selected((int) $transaction->chart_of_account_id === (int) $chartAccount->id)>
                                                {{ $chartAccount->account_code }} - {{ $chartAccount->account_name }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <div class="flex gap-1">
                                        <select data-bank-tx-recode-gst-basis class="block w-full rounded-md border-gray-300 py-1 text-xs shadow-xs dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                                            <option value="" @selected(! $transaction->gst_basis)>No GST</option>
                                            <option value="inclusive" @selected($transaction->gst_basis === 'inclusive')>Inclusive</option>
                                            <option value="manual" @selected($transaction->gst_basis === 'manual')>Manual</option>
                                        </select>
                                        <input type="number" step="0.01" min="0" data-bank-tx-recode-gst-amount value="{{ $transaction->gst_amount }}" placeholder="GST" class="w-20 rounded-md border-gray-300 py-1 text-xs shadow-xs dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                                    </div>
                                    <button type="button" data-bank-tx-recode-save class="rounded-md border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[11px] font-medium text-indigo-800 hover:bg-indigo-100">Save coding</button>
                                    @if($statementEntry?->notes)
                                        <p class="text-[11px] text-gray-500" title="{{ $statementEntry->notes }}">{{ \Illuminate\Support\Str::limit($statementEntry->notes, 40) }}</p>
                                    @endif
                                </div>
                            @else
                                <span class="text-xs text-gray-500">
                                    {{ $transaction->chart_of_account_id ? 'Coded' : '—' }}
                                    @if($transaction->gst_amount)
                                        · GST {{ number_format((float) $transaction->gst_amount, 2) }}
                                    @endif
                                </span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">
                            <div class="flex flex-wrap items-center gap-1">
                                @if ($transaction->subject_to_bas)
                                    <span class="inline-flex items-center rounded-full bg-indigo-100 px-2 py-0.5 text-xs font-medium text-indigo-800 dark:bg-indigo-900 dark:text-indigo-200">BAS</span>
                                @endif
                                @if ($transaction->is_flagged)
                                    <span class="inline-flex items-center rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-800 dark:bg-red-900 dark:text-red-200">Flagged</span>
                                @endif
                                @if ($transaction->comments)
                                    <span class="inline-flex items-center rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700 dark:bg-gray-800 dark:text-gray-200" title="{{ $transaction->comments }}">Comment: {{ \Illuminate\Support\Str::limit($transaction->comments, 20) }}</span>
                                @endif
                                @if (! $transaction->subject_to_bas && ! $transaction->is_flagged && ! $transaction->comments)
                                    <span class="text-gray-400">—</span>
                                @endif
                            </div>
                        </td>
                        <td class="px-4 py-3 text-sm">
                            @if (($transaction->payment_status ?? 'paid') === 'draft')
                                <span class="inline-flex items-center rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-800 dark:bg-slate-800 dark:text-slate-200">Draft</span>
                            @elseif (($transaction->payment_status ?? 'paid') === 'unpaid')
                                <span class="inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-900 dark:text-amber-200">Unpaid</span>
                            @else
                                <span class="inline-flex items-center rounded-full bg-blue-100 px-2 py-0.5 text-xs font-medium text-blue-800 dark:bg-blue-900 dark:text-blue-200">Paid</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-sm">
                            @if ($transaction->bankStatementEntries->isNotEmpty())
                                <span class="inline-flex items-center rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-800 dark:bg-green-900 dark:text-green-200">Matched</span>
                            @else
                                <span class="inline-flex items-center rounded-full bg-orange-100 px-2 py-0.5 text-xs font-medium text-orange-800 dark:bg-orange-900 dark:text-orange-200">Unmatched</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right text-sm whitespace-nowrap">
                            <div class="flex justify-end flex-wrap gap-1">
                                @if ($txEntity && $transaction->bank_account_id)
                                    <a
                                        href="{{ route('business-entities.bank-accounts.transactions.show', [$txEntityId, $bankAccount->id, $transaction->id]) }}"
                                        class="inline-flex items-center rounded-md border border-gray-300 bg-white px-2 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                                    >
                                        View
                                    </a>
                                    <a
                                        href="{{ route('business-entities.transactions.edit', [$txEntityId, $transaction->id]) }}?return_to=bank-account&bank_account_id={{ $bankAccount->id }}"
                                        class="inline-flex items-center rounded-md border border-indigo-300 bg-indigo-50 px-2 py-1 text-xs font-medium text-indigo-700 hover:bg-indigo-100 dark:border-indigo-800 dark:bg-indigo-950/40 dark:text-indigo-300"
                                    >
                                        Edit
                                    </a>
                                    @if ($transaction->bankStatementEntries->isNotEmpty())
                                        @php
                                            $hasTransferSibling = filled($transaction->transfer_group_id)
                                                && ! empty(($transferGroupsWithSiblings ?? [])[(string) $transaction->transfer_group_id]);
                                        @endphp
                                        <button
                                            type="button"
                                            data-bank-tx-unmatch
                                            data-transaction-id="{{ $transaction->id }}"
                                            data-business-entity-id="{{ $txEntityId }}"
                                            class="inline-flex items-center rounded-md border border-amber-300 bg-amber-50 px-2 py-1 text-xs font-medium text-amber-800 hover:bg-amber-100 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200"
                                        >
                                            Unmatch
                                        </button>
                                        <button
                                            type="button"
                                            data-bank-tx-remove-and-redo
                                            data-transaction-id="{{ $transaction->id }}"
                                            data-business-entity-id="{{ $txEntityId }}"
                                            @if ($hasTransferSibling) data-has-transfer-sibling="1" @endif
                                            class="inline-flex items-center rounded-md border border-red-300 bg-red-50 px-2 py-1 text-xs font-medium text-red-700 hover:bg-red-100 dark:border-red-800 dark:bg-red-950/40 dark:text-red-300"
                                        >
                                            Remove &amp; Redo
                                        </button>
                                    @endif
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
