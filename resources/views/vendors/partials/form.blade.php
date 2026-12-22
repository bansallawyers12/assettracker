@php
    $isEdit = $vendor !== null;
    $usage = $usage ?? null;
    $recentTransactions = $recentTransactions ?? collect();
    $mergeCandidates = $mergeCandidates ?? collect();
    $referenceAreas = $referenceAreas ?? [];
    $linkedCount = (int) ($usage['linked_transactions'] ?? 0);
    $unlinkedMatchCount = (int) ($usage['unlinked_matching_transactions'] ?? 0);
    $transactionsUrl = $isEdit
        ? route('transactions.index', ['vendor_id' => $vendor->id, 'all_dates' => 1])
        : null;
@endphp

<form
    class="bank-ws-form vendors-ws-form"
    method="POST"
    action="{{ $isEdit ? route('vendors.update', $vendor) : route('vendors.store') }}"
    data-mode="{{ $isEdit ? 'edit' : 'create' }}"
>
    @csrf
    @if ($isEdit)
        @method('PUT')
    @endif

    <div data-ws-form-errors class="hidden rounded-lg border border-red-200 bg-red-50 px-3 py-2.5 text-sm text-red-700 dark:border-red-900/50 dark:bg-red-950/40 dark:text-red-200"></div>

    @if ($isEdit && is_array($usage))
        <div class="bank-form-section">
            <p class="bank-form-section-title">{{ __('Central vendor record') }}</p>
            <p class="bank-form-section-desc">
                {{ __('Edits here update linked transactions everywhere.') }}
            </p>
            <dl class="mt-3 grid grid-cols-2 gap-3 text-sm">
                <div class="rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 dark:border-gray-700 dark:bg-gray-800/60">
                    <dt class="text-xs text-gray-500 dark:text-gray-400">{{ __('Linked') }}</dt>
                    <dd class="mt-0.5 text-lg font-semibold tabular-nums text-gray-900 dark:text-white">
                        @if ($linkedCount > 0)
                            <a href="{{ $transactionsUrl }}" class="text-indigo-600 hover:text-indigo-800 dark:text-indigo-400 dark:hover:text-indigo-300">{{ $linkedCount }}</a>
                        @else
                            {{ $linkedCount }}
                        @endif
                    </dd>
                </div>
                @if ($unlinkedMatchCount > 0)
                    <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 dark:border-amber-900 dark:bg-amber-950/30">
                        <dt class="text-xs text-amber-800 dark:text-amber-300">{{ __('Unlinked match') }}</dt>
                        <dd class="mt-0.5 text-lg font-semibold tabular-nums text-amber-800 dark:text-amber-200">{{ $unlinkedMatchCount }}</dd>
                    </div>
                @endif
            </dl>
            @if ($unlinkedMatchCount > 0)
                <button
                    type="button"
                    data-vendor-action="link-transactions"
                    data-vendor-id="{{ $vendor->id }}"
                    data-link-url="{{ route('vendors.link-transactions', $vendor) }}"
                    class="mt-3 inline-flex w-full items-center justify-center gap-1.5 rounded-lg bg-amber-600 px-3 py-2 text-sm font-semibold text-white hover:bg-amber-500"
                >
                    <x-lucide-link class="h-4 w-4" aria-hidden="true" />
                    {{ __('Link matching transactions') }}
                </button>
            @endif
        </div>
    @endif

    <div class="bank-form-section">
        <p class="bank-form-section-title">{{ $isEdit ? __('Edit vendor') : __('New vendor') }}</p>
        <p class="bank-form-section-desc">
            {{ __('Supplier details used when recording expenses and bills.') }}
        </p>

        <div class="bank-form-grid mt-4">
            <div class="bank-field bank-form-grid-full">
                <label for="vendor_name" class="bank-field-label">{{ __('Vendor name') }} <span class="text-red-500">*</span></label>
                <input
                    type="text"
                    id="vendor_name"
                    name="name"
                    required
                    maxlength="255"
                    class="bank-field-control"
                    value="{{ old('name', $vendor?->name) }}"
                    placeholder="{{ __('e.g. Acme Supplies Pty Ltd') }}"
                />
            </div>

            <div class="bank-field bank-form-grid-full">
                <label for="vendor_contact_name" class="bank-field-label">{{ __('Contact name') }}</label>
                <input
                    type="text"
                    id="vendor_contact_name"
                    name="contact_name"
                    maxlength="255"
                    class="bank-field-control"
                    value="{{ old('contact_name', $vendor?->contact_name) }}"
                />
            </div>

            <div class="bank-field">
                <label for="vendor_email" class="bank-field-label">{{ __('Email') }}</label>
                <input
                    type="email"
                    id="vendor_email"
                    name="email"
                    maxlength="255"
                    class="bank-field-control"
                    value="{{ old('email', $vendor?->email) }}"
                />
            </div>

            <div class="bank-field">
                <label for="vendor_phone" class="bank-field-label">{{ __('Phone') }}</label>
                <input
                    type="text"
                    id="vendor_phone"
                    name="phone"
                    maxlength="30"
                    class="bank-field-control"
                    value="{{ old('phone', $vendor?->phone) }}"
                />
            </div>

            <div class="bank-field bank-form-grid-full">
                <label for="vendor_abn" class="bank-field-label">{{ __('ABN') }}</label>
                <input
                    type="text"
                    id="vendor_abn"
                    name="abn"
                    maxlength="20"
                    class="bank-field-control"
                    value="{{ old('abn', $vendor?->formattedAbn() ?: $vendor?->abn) }}"
                    placeholder="{{ __('11 digits') }}"
                />
            </div>

            <div class="bank-field bank-form-grid-full">
                <label for="vendor_notes" class="bank-field-label">{{ __('Notes') }}</label>
                <textarea
                    id="vendor_notes"
                    name="notes"
                    rows="3"
                    class="bank-field-control"
                >{{ old('notes', $vendor?->notes) }}</textarea>
            </div>
        </div>
    </div>

    @if ($isEdit && $recentTransactions->isNotEmpty())
        <div class="bank-form-section">
            <div class="flex items-center justify-between gap-3">
                <p class="bank-form-section-title">{{ __('Recent linked transactions') }}</p>
                @if ($linkedCount > $recentTransactions->count())
                    <a href="{{ $transactionsUrl }}" class="text-xs font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400">
                        {{ __('View all') }}
                    </a>
                @endif
            </div>
            <ul class="mt-2 max-h-40 space-y-2 overflow-y-auto text-sm">
                @foreach ($recentTransactions as $tx)
                    <li class="rounded-lg border border-gray-100 dark:border-gray-800">
                        <a href="{{ route('transactions.show', $tx) }}" class="flex items-start justify-between gap-3 px-3 py-2 hover:bg-gray-50 dark:hover:bg-gray-800/60">
                            <div class="min-w-0">
                                <p class="truncate font-medium text-gray-900 dark:text-white">{{ $tx->description ?? '—' }}</p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">
                                    {{ $tx->date?->format('d M Y') ?? '—' }} · {{ $tx->businessEntity?->legal_name ?? '—' }}
                                </p>
                            </div>
                            <span class="shrink-0 tabular-nums text-gray-700 dark:text-gray-300">${{ number_format((float) $tx->amount, 2) }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="bank-form-actions">
        <button type="button" data-entity-panel-close class="bank-btn-secondary">{{ __('Cancel') }}</button>
        <button type="submit" data-ws-submit class="bank-btn-primary">
            {{ $isEdit ? __('Save changes') : __('Add vendor') }}
        </button>
    </div>
</form>

@if ($isEdit && $mergeCandidates->isNotEmpty())
    <div class="bank-form-section mt-4">
        <p class="bank-form-section-title">{{ __('Merge into another vendor') }}</p>
        <p class="bank-form-section-desc">
            {{ __('Move this vendor’s linked transactions onto another vendor, then remove this record.') }}
        </p>
        <div class="mt-3 flex flex-col gap-2 sm:flex-row">
            <label for="vendor_merge_target" class="sr-only">{{ __('Keep vendor') }}</label>
            <select
                id="vendor_merge_target"
                data-vendor-merge-target
                class="bank-field-control"
            >
                <option value="">{{ __('Select vendor to keep…') }}</option>
                @foreach ($mergeCandidates as $candidate)
                    <option value="{{ $candidate->id }}" data-vendor-name="{{ $candidate->name }}">{{ $candidate->name }}</option>
                @endforeach
            </select>
            <button
                type="button"
                data-vendor-action="merge"
                data-vendor-id="{{ $vendor->id }}"
                data-vendor-name="{{ $vendor->name }}"
                data-linked-count="{{ $linkedCount }}"
                class="inline-flex items-center justify-center rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200"
            >
                {{ __('Merge') }}
            </button>
        </div>
    </div>
@endif
