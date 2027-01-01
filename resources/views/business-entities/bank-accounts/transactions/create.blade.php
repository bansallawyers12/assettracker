<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-white leading-tight">
            Add Transaction for {{ $bankAccount->bank_name }} ({{ $businessEntity->legal_name }})
        </h2>
    </x-slot>

    @php
        $td = $transactionData;
        $oldDir = old('direction', $td['direction'] ?? 'expense');
        $oldPay = old('payment_status', $td['payment_status'] ?? 'paid');
    @endphp

    <div class="py-12 bg-gray-100 dark:bg-gray-900 min-h-screen">
        <div class="w-full px-4 sm:px-6 lg:px-8">
            <div class="bg-white dark:bg-gray-800 shadow-md rounded-lg p-6 border-t-4 border-purple-300 dark:border-purple-600">
                @if (session('success'))
                    <div class="mb-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-800 dark:bg-green-900/30 dark:text-green-200">
                        {{ session('success') }}
                    </div>
                @endif
                @if (session('error'))
                    <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-800 dark:bg-red-900/30 dark:text-red-200">
                        {{ session('error') }}
                    </div>
                @endif
                @if ($errors->any())
                    <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-800 dark:bg-red-900/30 dark:text-red-200" role="alert">
                        <p class="font-semibold mb-2">Could not save this transaction:</p>
                        <ul class="list-disc list-inside space-y-1.5 leading-snug">
                            @foreach ($errors->all() as $err)
                                <li class="whitespace-normal wrap-break-word">{{ $err }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form method="POST" action="{{ route('business-entities.bank-accounts.transactions.store', [$businessEntity->id, $bankAccount->id]) }}" enctype="multipart/form-data" id="bank-store-transaction-form" data-transaction-paid-by-form>
                    @csrf
                    <input type="hidden" name="payment_channel" value="{{ \App\Models\Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT }}">
                    @if(in_array(request('return_to'), ['bank-account', 'entity', 'transactions-page'], true))
                        <input type="hidden" name="return_to" value="{{ request('return_to') }}">
                        @if(request('return_to') === 'transactions-page' && request()->filled('return_business_entity_id'))
                            <input type="hidden" name="return_business_entity_id" value="{{ request()->integer('return_business_entity_id') }}">
                        @endif
                    @endif

                    <div class="flex gap-3 mb-5">
                        <label class="flex-1 cursor-pointer">
                            <input type="radio" name="direction" value="expense" class="sr-only peer" {{ $oldDir === 'expense' ? 'checked' : '' }}>
                            <div class="flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl border-2 border-gray-200 dark:border-gray-600 peer-checked:border-red-500 peer-checked:bg-red-50 dark:peer-checked:bg-red-900/20 peer-checked:text-red-700 dark:peer-checked:text-red-300 text-gray-600 dark:text-gray-400 font-semibold text-sm transition-all">
                                Expense
                            </div>
                        </label>
                        <label class="flex-1 cursor-pointer">
                            <input type="radio" name="direction" value="income" class="sr-only peer" {{ $oldDir === 'income' ? 'checked' : '' }}>
                            <div class="flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl border-2 border-gray-200 dark:border-gray-600 peer-checked:border-green-500 peer-checked:bg-green-50 dark:peer-checked:bg-green-900/20 peer-checked:text-green-700 dark:peer-checked:text-green-300 text-gray-600 dark:text-gray-400 font-semibold text-sm transition-all">
                                Income
                            </div>
                        </label>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Date</label>
                            <x-date-input  name="date" value="{{ old('date', $td['date'] ?? now()->toDateString()) }}" class="mt-1 block w-full border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-md shadow-xs" required />
                            @error('date') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Amount</label>
                            <input type="number" name="amount" id="bank_create_amount" step="0.01" value="{{ old('amount', $td['amount'] ?? '') }}" class="mt-1 block w-full border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-md shadow-xs" required>
                            @error('amount') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Description</label>
                            <input type="text" name="description" value="{{ old('description', $td['description'] ?? '') }}" class="mt-1 block w-full border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-md shadow-xs">
                            @error('description') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                        </div>
                        @include('partials.vendor-select', [
                            'vendors' => $vendors,
                            'selected' => old('vendor_id', $td['vendor_id'] ?? null),
                            'selectClass' => 'mt-1 block w-full border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-md shadow-xs',
                        ])
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Invoice Number <span class="text-gray-400 font-normal">(optional)</span></label>
                            <input type="text" name="invoice_number" value="{{ old('invoice_number', $td['invoice_number'] ?? '') }}" class="mt-1 block w-full border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-md shadow-xs" placeholder="e.g., INV-0042">
                            @error('invoice_number') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Transaction Type</label>
                            @include('partials.transaction-type-select', [
                                'selected' => old('transaction_type', $td['transaction_type'] ?? ''),
                                'bankAccount' => $bankAccount,
                                'class' => 'mt-1 block w-full border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-md shadow-xs',
                            ])
                            @error('transaction_type') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                        </div>
                        <div id="counterpart_account_field" class="hidden">
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Transfer to / from account</label>
                            <select name="counterpart_bank_account_id" id="counterpart_bank_account_id" class="mt-1 block w-full border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-md shadow-xs">
                                <option value="">Select account</option>
                                @foreach ($counterpartAccounts ?? [] as $counterpart)
                                    <option value="{{ $counterpart->id }}" @selected((string) old('counterpart_bank_account_id', $td['counterpart_bank_account_id'] ?? '') === (string) $counterpart->id)>
                                        {{ $counterpart->displayLabel() }}
                                    </option>
                                @endforeach
                            </select>
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Required for internal transfers. Loan interest and repayments stay on the loan account.</p>
                            @error('counterpart_bank_account_id') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                        </div>
                        <div id="related_entity_field" style="display: none;">
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Related Entity</label>
                            <x-tom-select name="related_entity_id" class="mt-1 rounded-md shadow-xs focus:ring-blue-500 focus:border-blue-500">
                                <option value="">Select Related Entity</option>
                                @foreach(\App\Models\BusinessEntity::operationalEntities()->where('id', '!=', $businessEntity->id)->orderBy('legal_name')->get() as $entity)
                                    <option value="{{ $entity->id }}" {{ old('related_entity_id', $td['related_entity_id'] ?? '') == $entity->id ? 'selected' : '' }}>{{ $entity->legal_name }}</option>
                                @endforeach
                            </x-tom-select>
                            @error('related_entity_id') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Asset <span class="text-gray-400 font-normal">(optional)</span></label>
                            <x-tom-select name="asset_id" class="mt-1 rounded-md shadow-xs">
                                <option value="">None — entity only</option>
                                @foreach ($businessEntity->assets()->orderBy('name')->get() as $asset)
                                    <option value="{{ $asset->id }}" {{ (string) old('asset_id', $td['asset_id'] ?? '') === (string) $asset->id ? 'selected' : '' }}>{{ $asset->name }}</option>
                                @endforeach
                            </x-tom-select>
                            @error('asset_id') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                        </div>
                        @include('partials.transaction-marker-fields')
                        @php $createGstBasis = old('gst_basis', $td['gst_basis'] ?? ''); @endphp
                        <div class="md:col-span-2">
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">GST (10%)</label>
                            <div class="space-y-2">
                                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                    <input type="radio" name="gst_basis" value="" class="rounded-full border-gray-300 text-purple-600" {{ $createGstBasis === '' || $createGstBasis === null ? 'checked' : '' }}> No GST
                                </label>
                                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                    <input type="radio" name="gst_basis" value="inclusive" class="rounded-full border-gray-300 text-purple-600" {{ $createGstBasis === 'inclusive' ? 'checked' : '' }}> GST inclusive — full amount includes 10%
                                </label>
                                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                    <input type="radio" name="gst_basis" value="exclusive" class="rounded-full border-gray-300 text-purple-600" {{ $createGstBasis === 'exclusive' ? 'checked' : '' }}> GST exclusive — 10% on top
                                </label>
                                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                    <input type="radio" name="gst_basis" value="manual" class="rounded-full border-gray-300 text-purple-600" {{ $createGstBasis === 'manual' ? 'checked' : '' }}> Manual GST — enter amount from invoice (mixed rates)
                                </label>
                            </div>
                            <p class="text-xs text-gray-500 dark:text-gray-400 mt-2">Inclusive/Exclusive auto-calculate. Use Manual when the invoice has mixed GST (some lines GST-free).</p>
                            @error('gst_basis') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">GST amount <span class="text-gray-400 font-normal">(optional unless Manual)</span></label>
                            <input type="number" name="gst_amount" id="bank_create_gst_amount" step="0.01" value="{{ old('gst_amount', $td['gst_amount'] ?? '') }}" class="mt-1 block w-full border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-md shadow-xs">
                            @error('gst_amount') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Business Entity</label>
                            @if(in_array(request('return_to'), ['bank-account', 'entity', 'transactions-page'], true))
                                <input type="hidden" name="business_entity_id" value="{{ $businessEntity->id }}">
                                <p class="mt-1 rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-800 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100">
                                    {{ $businessEntity->legal_name }}
                                </p>
                            @else
                                <x-tom-select name="business_entity_id" class="mt-1 rounded-md shadow-xs" required>
                                    @foreach ($businessEntities as $entity)
                                        <option value="{{ $entity->id }}" {{ old('business_entity_id', $businessEntity->id) == $entity->id ? 'selected' : '' }}>{{ $entity->legal_name }}</option>
                                    @endforeach
                                </x-tom-select>
                            @endif
                            @error('business_entity_id') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Invoice / Bill <span class="text-gray-400 font-normal">(optional)</span></label>
                            <div class="mt-1">
                                @include('partials.attachment-dropzone', [
                                    'inputName' => 'documents[]',
                                    'inputId' => 'bank-txn-create-documents',
                                    'zoneId' => 'bank-txn-create-documents-dropzone',
                                    'previewId' => 'bank-txn-create-documents-pending',
                                    'accent' => 'blue',
                                ])
                            </div>
                            @error('document') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                            @error('documents.*') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Invoice / Bill Name</label>
                            <input type="text" name="document_name" value="{{ old('document_name') }}" class="mt-1 block w-full border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-md shadow-xs" placeholder="e.g., Invoice123">
                            @error('document_name') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                        </div>
                    </div>

                    <div class="mt-6 pt-5 border-t border-gray-200 dark:border-gray-700">
                        <p class="text-sm font-semibold text-gray-700 dark:text-gray-300 mb-3">Payment Status</p>
                        <div class="flex gap-3 mb-4">
                            <label class="flex-1 cursor-pointer">
                                <input type="radio" name="payment_status" value="paid" id="payment_status_paid" class="sr-only peer" {{ $oldPay === 'paid' ? 'checked' : '' }}>
                                <div class="flex items-center justify-center gap-2 py-2 px-4 rounded-xl border-2 border-gray-200 dark:border-gray-600 peer-checked:border-blue-500 peer-checked:bg-blue-50 dark:peer-checked:bg-blue-900/20 peer-checked:text-blue-700 dark:peer-checked:text-blue-300 text-gray-600 dark:text-gray-400 font-semibold text-sm transition-all">Paid</div>
                            </label>
                            <label class="flex-1 cursor-pointer">
                                <input type="radio" name="payment_status" value="unpaid" id="payment_status_unpaid" class="sr-only peer" {{ $oldPay === 'unpaid' ? 'checked' : '' }}>
                                <div class="flex items-center justify-center gap-2 py-2 px-4 rounded-xl border-2 border-gray-200 dark:border-gray-600 peer-checked:border-amber-500 peer-checked:bg-amber-50 dark:peer-checked:bg-amber-900/20 peer-checked:text-amber-700 dark:peer-checked:text-amber-300 text-gray-600 dark:text-gray-400 font-semibold text-sm transition-all">Unpaid</div>
                            </label>
                            <label class="flex-1 cursor-pointer">
                                <input type="radio" name="payment_status" value="draft" id="payment_status_draft" class="sr-only peer" {{ $oldPay === 'draft' ? 'checked' : '' }}>
                                <div class="flex items-center justify-center gap-2 py-2 px-4 rounded-xl border-2 border-gray-200 dark:border-gray-600 peer-checked:border-slate-500 peer-checked:bg-slate-50 dark:peer-checked:bg-slate-900/20 peer-checked:text-slate-700 dark:peer-checked:text-slate-300 text-gray-600 dark:text-gray-400 font-semibold text-sm transition-all">Draft</div>
                            </label>
                        </div>

                        <div id="unpaid_block" class="{{ in_array($oldPay, ['unpaid', 'draft'], true) ? '' : 'hidden' }} grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Due Date</label>
                                <x-date-input  name="due_date" value="{{ old('due_date', $td['due_date'] ?? '') }}" class="mt-1 block w-full border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-md shadow-xs" :required="in_array($oldPay, ['unpaid', 'draft'], true)" />
                                @error('due_date') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                            </div>
                        </div>

                        <div id="paid_block" class="{{ $oldPay === 'paid' ? '' : 'hidden' }} grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Payment Date</label>
                                <x-date-input  name="paid_at" value="{{ old('paid_at', $td['paid_at'] ?? '') }}" class="mt-1 block w-full border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-md shadow-xs" />
                                @error('paid_at') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Payment Method</label>
                                <select name="payment_method" class="mt-1 block w-full border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-md shadow-xs">
                                    <option value="">Select Method</option>
                                    @foreach (\App\Models\Transaction::$paymentMethods as $val => $lbl)
                                        <option value="{{ $val }}" {{ old('payment_method', $td['payment_method'] ?? '') == $val ? 'selected' : '' }}>{{ $lbl }}</option>
                                    @endforeach
                                </select>
                                @error('payment_method') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                            </div>
                            @php
                                $pbSplit = \App\Support\TransactionPayerResolver::splitStoredForForm($td['paid_by'] ?? null);
                            @endphp
                            @include('partials.transaction-paid-by-fields', [
                                'payerOptions' => $payerOptions,
                                'paidBySelect' => $pbSplit['select'],
                                'paidByOther' => $pbSplit['other'],
                                'paidByLabelText' => $oldDir === 'income' ? 'Received By' : 'Paid By',
                                'hideBankAccountField' => true,
                            ])
                            <div>
                                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Payment Receipt <span class="text-gray-400 font-normal">(optional)</span></label>
                                <div class="mt-1">
                                    @include('partials.attachment-dropzone', [
                                        'inputName' => 'payment_documents[]',
                                        'inputId' => 'bank-txn-create-payment-documents',
                                        'zoneId' => 'bank-txn-create-payment-documents-dropzone',
                                        'previewId' => 'bank-txn-create-payment-documents-pending',
                                        'accent' => 'emerald',
                                    ])
                                </div>
                                @error('payment_document') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                                @error('payment_documents.*') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Payment Receipt Name</label>
                                <input type="text" name="payment_document_name" value="{{ old('payment_document_name') }}" class="mt-1 block w-full border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-md shadow-xs" placeholder="e.g., Transfer confirmation">
                                @error('payment_document_name') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                            </div>
                        </div>
                    </div>

                    <input type="hidden" name="receipt_path" value="{{ old('receipt_path', $td['receipt_path'] ?? '') }}">

                    <div class="flex gap-4 mt-6">
                        <button type="submit" class="bg-purple-500 hover:bg-purple-600 text-white px-4 py-2 rounded-md shadow-xs transition duration-200 font-medium">Add Transaction</button>
                        @php
                            $cancelHref = match (request('return_to')) {
                                'bank-account' => route('bank-accounts.index'),
                                'entity' => route('business-entities.show', [
                                    'business_entity' => $businessEntity->id,
                                    'open_bank_transactions' => $bankAccount->id,
                                ]).'#tab_bank_accounts',
                                'transactions-page' => route('bank-accounts.transactions.page', array_filter([
                                    'bankAccount' => $bankAccount,
                                    'business_entity_id' => request()->filled('return_business_entity_id')
                                        ? request()->integer('return_business_entity_id')
                                        : null,
                                ])),
                                default => route('business-entities.show', [
                                    'business_entity' => $businessEntity->id,
                                    'bank_account_id' => $bankAccount->id,
                                ]).'#tab_bank_accounts',
                            };
                        @endphp
                        <a href="{{ $cancelHref }}" class="bg-gray-200 hover:bg-gray-300 dark:bg-gray-600 dark:hover:bg-gray-500 dark:text-gray-200 text-gray-700 px-4 py-2 rounded-md shadow-xs transition duration-200 font-medium">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const directionRadios = document.querySelectorAll('input[name="direction"]');
            const transactionTypeSelect = document.getElementById('transaction_type');
            const relatedEntityField = document.getElementById('related_entity_field');
            const paymentStatusPaid = document.getElementById('payment_status_paid');
            const paymentStatusUnpaid = document.getElementById('payment_status_unpaid');
            const paymentStatusDraft = document.getElementById('payment_status_draft');
            const unpaidBlock = document.getElementById('unpaid_block');
            const paidBlock = document.getElementById('paid_block');
            const paidByLabel = document.getElementById('paid_by_label');

            function getDirection() {
                const c = document.querySelector('input[name="direction"]:checked');
                return c ? c.value : 'expense';
            }

            function filterTypesByDirection(direction) {
                if (!transactionTypeSelect) return;
                Array.from(transactionTypeSelect.options).forEach(opt => {
                    if (!opt.value) return;
                    const optDir = opt.dataset.direction || '';
                    const match = !optDir || optDir === direction || optDir === 'both';
                    opt.hidden = !match;
                    opt.disabled = !match;
                });
                const sel = transactionTypeSelect.options[transactionTypeSelect.selectedIndex];
                if (sel && sel.disabled) transactionTypeSelect.value = '';
            }

            function updatePaidByLabel(direction) {
                if (paidByLabel) paidByLabel.textContent = direction === 'income' ? 'Received By' : 'Paid By';
            }

            directionRadios.forEach(r => r.addEventListener('change', function () {
                filterTypesByDirection(this.value);
                updatePaidByLabel(this.value);
            }));
            filterTypesByDirection(getDirection());
            updatePaidByLabel(getDirection());

            function syncPaymentBlocks() {
                const paid = paymentStatusPaid && paymentStatusPaid.checked;
                if (unpaidBlock) unpaidBlock.classList.toggle('hidden', paid);
                if (paidBlock) paidBlock.classList.toggle('hidden', !paid);
                const dueDateInput = unpaidBlock?.querySelector('input[name="due_date"]');
                if (dueDateInput) dueDateInput.required = !paid;
            }
            if (paymentStatusPaid) paymentStatusPaid.addEventListener('change', syncPaymentBlocks);
            if (paymentStatusUnpaid) paymentStatusUnpaid.addEventListener('change', syncPaymentBlocks);
            if (paymentStatusDraft) paymentStatusDraft.addEventListener('change', syncPaymentBlocks);
            syncPaymentBlocks();

            const paidBySelect = document.getElementById('paid_by_select');
            const paidByOtherWrap = document.getElementById('paid_by_other_wrap');
            function syncPaidByOther() {
                if (!paidBySelect || !paidByOtherWrap) return;
                paidByOtherWrap.classList.toggle('hidden', paidBySelect.value !== 'other');
            }
            if (paidBySelect) paidBySelect.addEventListener('change', syncPaidByOther);
            syncPaidByOther();

            if (transactionTypeSelect && relatedEntityField) {
                const relatedPartyTypes = @json(\App\Models\Transaction::directorLoanRelatedPartyTypes());
                const counterpartField = document.getElementById('counterpart_account_field');
                function syncTypeDependentFields() {
                    const type = transactionTypeSelect.value;
                    const showRelated = relatedPartyTypes.includes(type);
                    relatedEntityField.style.display = showRelated ? 'block' : 'none';
                    const rs = relatedEntityField.querySelector('select');
                    if (rs) { rs.required = showRelated; if (!showRelated) window.setSelectValue?.(rs, ''); }
                    if (counterpartField) {
                        const showTransfer = type === 'internal_transfer';
                        counterpartField.classList.toggle('hidden', !showTransfer);
                        if (!showTransfer) {
                            const cs = counterpartField.querySelector('select');
                            if (cs) cs.value = '';
                        }
                    }
                }
                transactionTypeSelect.addEventListener('change', syncTypeDependentFields);
                syncTypeDependentFields();
            }

            (function bankCreateGstCalc() {
                const form = document.getElementById('bank-store-transaction-form');
                const amtEl = document.getElementById('bank_create_amount');
                const gstEl = document.getElementById('bank_create_gst_amount');
                if (!form || !amtEl || !gstEl) return;
                function basis() {
                    const r = form.querySelector('input[name="gst_basis"]:checked');
                    return r ? r.value : '';
                }
                function expectedGst(amount, b) {
                    if (b === 'inclusive') return Math.round((amount - amount / 1.1) * 100) / 100;
                    if (b === 'exclusive') return Math.round(amount * 0.1 * 100) / 100;
                    return null;
                }
                let gstTouched = false;
                (function initGstTouched() {
                    const b = basis();
                    const a = parseFloat(amtEl.value);
                    const g = parseFloat(gstEl.value);
                    if (b === 'manual') {
                        gstTouched = true;
                        return;
                    }
                    if (Number.isNaN(a) || Number.isNaN(g) || g <= 0) return;
                    const expected = expectedGst(a, b);
                    if (expected !== null && Math.abs(expected - g) > 0.009) {
                        gstTouched = true;
                    }
                })();
                gstEl.addEventListener('input', () => { gstTouched = true; });
                function recalc() {
                    if (gstTouched) return;
                    const a = parseFloat(amtEl.value);
                    const b = basis();
                    if (!b || b === 'manual' || Number.isNaN(a)) {
                        if (b !== 'manual') gstEl.value = '';
                        return;
                    }
                    const expected = expectedGst(a, b);
                    if (expected !== null) gstEl.value = expected.toFixed(2);
                }
                amtEl.addEventListener('input', recalc);
                form.querySelectorAll('input[name="gst_basis"]').forEach((r) => r.addEventListener('change', () => {
                    if (!r.checked) return;
                    if (r.value === 'manual') {
                        gstTouched = true;
                        gstEl.value = '';
                        return;
                    }
                    gstTouched = false;
                    recalc();
                }));
            })();
        });
    </script>
</x-app-layout>
