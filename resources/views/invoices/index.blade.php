<x-app-layout>
    @php
        $invoiceRoute = isset($businessEntity) ? 'business-entities.invoices.index' : 'invoices.index';
        $invoiceRouteParams = isset($businessEntity) ? ['business_entity' => $businessEntity->id] : [];
        $filterQuery = array_filter([
            'q' => $searchQuery ?? null,
            'status' => $statusFilter ?? null,
            'receivable' => ! empty($receivableOnly) ? 1 : null,
            'overdue' => ! empty($overdueOnly) ? 1 : null,
            'asset_id' => $assetIdFilter ?? null,
            'lease_id' => $leaseIdFilter ?? null,
            'entity_id' => $entityIdFilter ?? null,
        ], fn ($v) => $v !== null && $v !== '');
        $showQuery = $filterQuery;
        if (! isset($businessEntity)) {
            $showQuery['return_to'] = 'portfolio';
        }
        $statusBadge = function (string $status): string {
            return match ($status) {
                'draft' => 'bg-gray-100 text-gray-700 ring-gray-200 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700',
                'approved' => 'bg-sky-100 text-sky-900 ring-sky-300 dark:bg-sky-950/60 dark:text-sky-100 dark:ring-sky-700',
                'partial' => 'bg-amber-100 text-amber-900 ring-amber-300 dark:bg-amber-950/60 dark:text-amber-100 dark:ring-amber-700',
                'paid' => 'bg-emerald-100 text-emerald-900 ring-emerald-300 dark:bg-emerald-950/60 dark:text-emerald-100 dark:ring-emerald-700',
                'void' => 'bg-rose-100 text-rose-900 ring-rose-300 dark:bg-rose-950/60 dark:text-rose-100 dark:ring-rose-700',
                default => 'bg-gray-100 text-gray-700 ring-gray-200 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700',
            };
        };
        $colCount = isset($businessEntity) ? 6 : 7;
        $hasFilters = ! empty($filterQuery);
        $activeFilterCount = count($filterQuery);
        $clearUrl = isset($businessEntity)
            ? route('business-entities.invoices.index', $businessEntity)
            : route('invoices.index');
        $formAction = $clearUrl;
        $unpaidArUrl = isset($businessEntity)
            ? route('business-entities.invoices.index', [$businessEntity, 'receivable' => 1])
            : route('invoices.index', array_filter(['receivable' => 1, 'entity_id' => $entityIdFilter ?? null]));
        $overdueUrl = isset($businessEntity)
            ? route('business-entities.invoices.index', [$businessEntity, 'overdue' => 1])
            : route('invoices.index', array_filter(['overdue' => 1, 'entity_id' => $entityIdFilter ?? null]));
        $arSummary = $arSummary ?? ['count' => 0, 'overdue_count' => 0, 'total' => 0];
        $statusLocked = ! empty($receivableOnly) || ! empty($overdueOnly);
    @endphp

    <x-slot name="header">
        <div class="flex flex-col gap-4 lg:flex-row lg:flex-wrap lg:items-start lg:justify-between">
            <div class="min-w-0">
                @isset($businessEntity)
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        {{ $businessEntity->legal_name }}
                    </p>
                @else
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Portfolio</p>
                @endisset
                <h2 class="mt-1 text-2xl font-bold text-gray-900 dark:text-white">Invoices</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                    {{ $invoices->total() }} {{ \Illuminate\Support\Str::plural('invoice', $invoices->total()) }}
                    @if (! empty($overdueOnly))
                        · overdue
                    @elseif (! empty($receivableOnly))
                        · unpaid invoices
                    @elseif (! empty($statusFilter))
                        · {{ \App\Models\Invoice::$statuses[$statusFilter] ?? $statusFilter }}
                    @endif
                </p>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                    <a href="{{ $unpaidArUrl }}" class="font-medium text-amber-800 hover:underline dark:text-amber-200">{{ $arSummary['count'] }} unpaid</a>
                    ·
                    <a href="{{ $overdueUrl }}" class="font-medium text-rose-700 hover:underline dark:text-rose-300">{{ $arSummary['overdue_count'] }} overdue</a>
                    ·
                    <span class="tabular-nums">${{ number_format((float) $arSummary['total'], 2) }} unpaid</span>
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <a href="{{ $unpaidArUrl }}"
                   class="inline-flex items-center gap-1.5 rounded-lg px-3.5 py-2 text-sm font-medium transition-colors {{ ! empty($receivableOnly) && empty($overdueOnly) ? 'bg-amber-600 text-white shadow-xs hover:bg-amber-500' : 'border border-amber-200 bg-amber-50 text-amber-900 hover:bg-amber-100 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200 dark:hover:bg-amber-900/40' }}">
                    <x-lucide-circle-dollar-sign class="h-4 w-4" aria-hidden="true" />
                    Unpaid Invoices
                </a>
                @isset($businessEntity)
                    <a href="{{ route('business-entities.rent-invoices.index', $businessEntity) }}"
                       class="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3.5 py-2 text-sm font-medium text-gray-700 shadow-xs hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">
                        <x-lucide-calendar-clock class="h-4 w-4" aria-hidden="true" />
                        Rent Invoices
                    </a>
                    @unless ($businessEntity->isClosed() || $businessEntity->isInactive() || $businessEntity->isTenancyContactOnly())
                        <a href="{{ route('business-entities.invoices.create', $businessEntity) }}"
                           class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3.5 py-2 text-sm font-semibold text-white shadow-xs hover:bg-indigo-500">
                            <x-lucide-plus class="h-4 w-4" aria-hidden="true" />
                            New Invoice
                        </a>
                    @endunless
                @else
                    <a href="{{ route('invoices.create') }}"
                       class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3.5 py-2 text-sm font-semibold text-white shadow-xs hover:bg-indigo-500">
                        <x-lucide-plus class="h-4 w-4" aria-hidden="true" />
                        New Invoice
                    </a>
                @endisset
            </div>
        </div>
    </x-slot>

    <div
        class="py-8 w-full px-4 sm:px-6 lg:px-8"
        x-data="{ filtersOpen: {{ $hasFilters ? 'true' : 'false' }} }"
    >
        @if (session('success'))
            <div class="mb-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-800 dark:bg-green-900/30 dark:text-green-200">{{ session('success') }}</div>
        @endif

        @isset($businessEntity)
            @if ($businessEntity->isClosed())
                <div class="mb-4 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-900 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-100" role="status">
                    {{ __('This entity is closed. You can view invoices here; reopen the company from Edit company profile to create or change them.') }}
                </div>
            @elseif ($businessEntity->isInactive())
                <div class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100" role="status">
                    {{ __('This company is inactive. Invoices stay visible; mark the company active again before creating or editing.') }}
                </div>
            @elseif ($businessEntity->isTenancyContactOnly())
                <div class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100" role="status">
                    {{ __('Invoices are not used for tenancy or property-manager contacts.') }}
                </div>
            @endif
        @endisset

        <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xs dark:border-gray-800 dark:bg-gray-900">
            <div class="flex flex-col gap-3 border-b border-gray-200 px-4 py-3 sm:flex-row sm:items-center sm:justify-between dark:border-gray-800">
                <div class="min-w-0">
                    <h3 class="text-sm font-semibold text-gray-900 dark:text-white">Invoice List</h3>
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        @if ($invoices->total() === 0)
                            No matching invoices
                        @else
                            Showing {{ $invoices->firstItem() }}–{{ $invoices->lastItem() }} of {{ $invoices->total() }}
                        @endif
                        @if ($hasFilters)
                            <span class="text-indigo-600 dark:text-indigo-400"> · filtered</span>
                        @endif
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    @if ($hasFilters)
                        <div class="flex flex-wrap gap-1.5">
                            @if (! empty($searchQuery))
                                <span class="inline-flex items-center rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-medium text-gray-700 ring-1 ring-inset ring-gray-200 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700">
                                    {{ $searchQuery }}
                                </span>
                            @endif
                            @if (! empty($statusFilter) && empty($receivableOnly) && empty($overdueOnly))
                                <span class="inline-flex items-center rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-medium text-gray-700 ring-1 ring-inset ring-gray-200 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700">
                                    {{ \App\Models\Invoice::$statuses[$statusFilter] ?? $statusFilter }}
                                </span>
                            @endif
                            @if (! empty($receivableOnly))
                                <span class="inline-flex items-center rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-medium text-amber-900 ring-1 ring-inset ring-amber-200 dark:bg-amber-950/40 dark:text-amber-200 dark:ring-amber-800">
                                    Unpaid Invoices
                                </span>
                            @endif
                            @if (! empty($overdueOnly))
                                <span class="inline-flex items-center rounded-full bg-rose-50 px-2.5 py-0.5 text-xs font-medium text-rose-800 ring-1 ring-inset ring-rose-200 dark:bg-rose-950/40 dark:text-rose-200 dark:ring-rose-900">
                                    Overdue
                                </span>
                            @endif
                            @if (! empty($entityIdFilter) && isset($filterEntities))
                                @php $selectedEntity = collect($filterEntities)->firstWhere('id', (int) $entityIdFilter); @endphp
                                @if ($selectedEntity)
                                    <span class="inline-flex items-center rounded-full bg-indigo-50 px-2.5 py-0.5 text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200 dark:bg-indigo-950/40 dark:text-indigo-200 dark:ring-indigo-900">
                                        {{ $selectedEntity->legal_name }}
                                    </span>
                                @endif
                            @endif
                            @if (! empty($assetIdFilter) && isset($filterAssets))
                                @php $selectedAsset = collect($filterAssets)->firstWhere('id', (int) $assetIdFilter); @endphp
                                @if ($selectedAsset)
                                    <span class="inline-flex items-center rounded-full bg-indigo-50 px-2.5 py-0.5 text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200 dark:bg-indigo-950/40 dark:text-indigo-200 dark:ring-indigo-900">
                                        {{ $selectedAsset->name }}
                                    </span>
                                @endif
                            @endif
                        </div>
                    @endif
                    <button
                        type="button"
                        @click="filtersOpen = !filtersOpen"
                        class="inline-flex items-center gap-1.5 rounded-lg border px-3 py-2 text-sm font-medium shadow-xs transition-colors"
                        :class="filtersOpen || {{ $hasFilters ? 'true' : 'false' }}
                            ? 'border-indigo-200 bg-indigo-50 text-indigo-800 dark:border-indigo-800 dark:bg-indigo-950/40 dark:text-indigo-200'
                            : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-gray-800'"
                        :aria-expanded="filtersOpen.toString()"
                        aria-controls="invoice-filters-panel"
                    >
                        <x-lucide-filter class="h-4 w-4" aria-hidden="true" />
                        Filters
                        @if ($hasFilters)
                            <span class="inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-indigo-600 px-1.5 text-[10px] font-bold text-white">
                                {{ $activeFilterCount }}
                            </span>
                        @endif
                    </button>
                </div>
            </div>

            <div
                id="invoice-filters-panel"
                x-show="filtersOpen"
                x-cloak
                x-transition:enter="transition ease-out duration-150"
                x-transition:enter-start="opacity-0 -translate-y-1"
                x-transition:enter-end="opacity-100 translate-y-0"
                x-transition:leave="transition ease-in duration-100"
                x-transition:leave-start="opacity-100 translate-y-0"
                x-transition:leave-end="opacity-0 -translate-y-1"
                class="border-b border-gray-200 bg-gray-50/80 dark:border-gray-800 dark:bg-gray-800/40"
            >
                <form method="GET" action="{{ $formAction }}">
                    <div class="flex flex-wrap items-center gap-2 p-3 sm:gap-3">
                        <div class="flex min-w-[16rem] flex-1 items-center gap-2 sm:max-w-sm">
                            <label for="invoice_filter_q" class="shrink-0 text-xs font-medium text-gray-600 dark:text-gray-400">Search</label>
                            <input
                                id="invoice_filter_q"
                                type="search"
                                name="q"
                                value="{{ $searchQuery ?? '' }}"
                                placeholder="Number, customer, asset, entity"
                                class="w-full min-w-0 rounded-lg border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white"
                            />
                        </div>
                        <div class="flex min-w-[10rem] flex-1 items-center gap-2 sm:max-w-xs">
                            <label for="invoice_filter_status" class="shrink-0 text-xs font-medium text-gray-600 dark:text-gray-400">Status</label>
                            <select
                                id="invoice_filter_status"
                                name="status"
                                class="w-full min-w-0 rounded-lg border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white"
                                @disabled($statusLocked)
                            >
                                <option value="">All Statuses</option>
                                @foreach (\App\Models\Invoice::$statuses as $code => $label)
                                    <option value="{{ $code }}" @selected(($statusFilter ?? '') === $code)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        @unless(isset($businessEntity))
                            <div class="flex min-w-[10rem] flex-1 items-center gap-2 sm:max-w-xs">
                                <label for="invoice_filter_entity" class="shrink-0 text-xs font-medium text-gray-600 dark:text-gray-400">Entity</label>
                                <select
                                    id="invoice_filter_entity"
                                    name="entity_id"
                                    class="w-full min-w-0 rounded-lg border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white"
                                >
                                    <option value="">All Entities</option>
                                    @foreach ($filterEntities ?? [] as $entity)
                                        <option value="{{ $entity->id }}" @selected((int) ($entityIdFilter ?? 0) === (int) $entity->id)>{{ $entity->legal_name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endunless
                        @isset($businessEntity)
                            <div class="flex min-w-[10rem] flex-1 items-center gap-2 sm:max-w-xs">
                                <label for="invoice_filter_asset" class="shrink-0 text-xs font-medium text-gray-600 dark:text-gray-400">Asset</label>
                                <select
                                    id="invoice_filter_asset"
                                    name="asset_id"
                                    class="w-full min-w-0 rounded-lg border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white"
                                >
                                    <option value="">All Assets</option>
                                    @foreach ($filterAssets ?? [] as $asset)
                                        <option value="{{ $asset->id }}" @selected((int) ($assetIdFilter ?? 0) === (int) $asset->id)>{{ $asset->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endisset
                        <label class="inline-flex shrink-0 cursor-pointer items-center gap-2 rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300">
                            <input type="checkbox" name="receivable" value="1" @checked(! empty($receivableOnly)) class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                            Unpaid Invoices Only
                        </label>
                        <label class="inline-flex shrink-0 cursor-pointer items-center gap-2 rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300">
                            <input type="checkbox" name="overdue" value="1" @checked(! empty($overdueOnly)) class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                            Overdue
                        </label>
                        <button type="submit" class="inline-flex shrink-0 items-center gap-1.5 rounded-lg bg-indigo-600 px-3.5 py-2 text-sm font-semibold text-white shadow-xs hover:bg-indigo-500">
                            <x-lucide-check class="h-4 w-4" aria-hidden="true" />
                            Apply
                        </button>
                        @if ($hasFilters)
                            <a href="{{ $clearUrl }}" class="shrink-0 text-sm font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400">
                                Clear
                            </a>
                        @endif
                        <button
                            type="button"
                            @click="filtersOpen = false"
                            class="ml-auto rounded-lg p-1.5 text-gray-400 hover:bg-white hover:text-gray-700 dark:hover:bg-gray-900 dark:hover:text-gray-200"
                            aria-label="Hide filters"
                        >
                            <x-lucide-x class="h-4 w-4" aria-hidden="true" />
                        </button>
                    </div>

                    @if (! empty($overdueOnly))
                        <div class="border-t border-rose-100 bg-rose-50 px-4 py-2 text-xs text-rose-900 dark:border-rose-900/40 dark:bg-rose-950/30 dark:text-rose-200">
                            Showing unpaid invoices (approved or partial, remaining balance) that are past due.
                        </div>
                    @elseif (! empty($receivableOnly))
                        <div class="border-t border-amber-100 bg-amber-50 px-4 py-2 text-xs text-amber-900 dark:border-amber-900/40 dark:bg-amber-950/30 dark:text-amber-200">
                            Showing unpaid invoices (approved or partial, remaining balance).
                        </div>
                    @endif
                </form>
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50/90 dark:bg-gray-800/60">
                        <tr class="border-b border-gray-200 dark:border-gray-800">
                            <x-sortable-table-header :label="__('Number')" column="number" :sort="$tableSort->column" :order="$tableSort->order" :route="$invoiceRoute" :route-params="array_merge($invoiceRouteParams, $filterQuery)" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400" />
                            @unless(isset($businessEntity))
                                <x-sortable-table-header :label="__('Entity')" column="entity" :sort="$tableSort->column" :order="$tableSort->order" route="invoices.index" :route-params="$filterQuery" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400" />
                            @endunless
                            <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Asset') }}</th>
                            <x-sortable-table-header :label="__('Customer')" column="customer" :sort="$tableSort->column" :order="$tableSort->order" :route="$invoiceRoute" :route-params="array_merge($invoiceRouteParams, $filterQuery)" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400" />
                            <x-sortable-table-header :label="__('Due')" column="due" :sort="$tableSort->column" :order="$tableSort->order" :route="$invoiceRoute" :route-params="array_merge($invoiceRouteParams, $filterQuery)" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400" />
                            <x-sortable-table-header :label="__('Total')" column="total" :sort="$tableSort->column" :order="$tableSort->order" :route="$invoiceRoute" :route-params="array_merge($invoiceRouteParams, $filterQuery)" align="right" class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400" />
                            <x-sortable-table-header :label="__('Status')" column="status" :sort="$tableSort->column" :order="$tableSort->order" :route="$invoiceRoute" :route-params="array_merge($invoiceRouteParams, $filterQuery)" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400" />
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @forelse($invoices as $inv)
                            @php
                                $isOverdue = in_array($inv->status, ['approved', 'partial'], true) && $inv->due_date && $inv->due_date->isPast();
                                $invoiceShowUrl = route('business-entities.invoices.show', array_merge([$inv->business_entity_id, $inv], $showQuery));
                            @endphp
                            <tr class="transition-colors hover:bg-indigo-50/40 dark:hover:bg-indigo-950/20">
                                <td class="px-4 py-3.5 whitespace-nowrap">
                                    <a href="{{ $invoiceShowUrl }}" class="font-mono text-xs font-semibold text-indigo-700 hover:text-indigo-500 dark:text-indigo-300 dark:hover:text-indigo-200">
                                        {{ $inv->invoice_number }}
                                    </a>
                                    @if ($inv->is_posted)
                                        <span class="mt-1 block text-[10px] font-medium uppercase tracking-wide text-gray-400 dark:text-gray-500">Posted</span>
                                    @endif
                                </td>
                                @unless(isset($businessEntity))
                                    <td class="px-4 py-3.5 text-gray-700 dark:text-gray-300">{{ $inv->businessEntity->legal_name ?? '—' }}</td>
                                @endunless
                                <td class="px-4 py-3.5 max-w-[14rem]">
                                    @if ($inv->asset_id && ($beId = $inv->business_entity_id))
                                        <a href="{{ route('business-entities.assets.show', [$beId, $inv->asset_id]) }}#tab_invoices" class="line-clamp-2 text-sm text-indigo-600 hover:underline dark:text-indigo-400">{{ $inv->asset?->name ?? 'Property #'.$inv->asset_id }}</a>
                                    @else
                                        <span class="text-gray-400">—</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3.5 font-medium text-gray-900 dark:text-gray-100">{{ $inv->customer_name ?: '—' }}</td>
                                <td class="px-4 py-3.5 whitespace-nowrap {{ $isOverdue ? 'font-semibold text-rose-600 dark:text-rose-400' : 'text-gray-600 dark:text-gray-300' }}">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span>{{ $inv->due_date ? $inv->due_date->format('d/m/Y') : '—' }}</span>
                                        @if ($isOverdue)
                                            <span class="inline-flex rounded-full bg-rose-50 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-rose-700 ring-1 ring-inset ring-rose-200 dark:bg-rose-950/40 dark:text-rose-300 dark:ring-rose-900">Overdue</span>
                                        @endif
                                    </div>
                                </td>
                                <td class="px-4 py-3.5 whitespace-nowrap text-right font-semibold tabular-nums text-gray-900 dark:text-white">{{ number_format($inv->total_amount, 2) }}</td>
                                <td class="px-4 py-3.5">
                                    <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $statusBadge($inv->status) }}">
                                        {{ \App\Models\Invoice::$statuses[$inv->status] ?? ucfirst($inv->status) }}
                                    </span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $colCount }}" class="px-4 py-14 text-center">
                                    <div class="mx-auto flex max-w-sm flex-col items-center">
                                        <div class="mb-3 flex h-12 w-12 items-center justify-center rounded-full bg-gray-100 dark:bg-gray-800">
                                            <x-lucide-file-text class="h-6 w-6 text-gray-400" aria-hidden="true" />
                                        </div>
                                        <p class="text-sm font-semibold text-gray-900 dark:text-white">No Invoices Found</p>
                                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Try clearing filters{{ isset($businessEntity) ? ' or create a new invoice' : '' }}.</p>
                                        @isset($businessEntity)
                                            @unless ($businessEntity->isClosed() || $businessEntity->isInactive() || $businessEntity->isTenancyContactOnly())
                                                <a href="{{ route('business-entities.invoices.create', $businessEntity) }}" class="mt-4 inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3 py-2 text-xs font-semibold text-white hover:bg-indigo-500">
                                                    <x-lucide-plus class="h-3.5 w-3.5" aria-hidden="true" />
                                                    New Invoice
                                                </a>
                                            @endunless
                                        @endisset
                                    </div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($invoices->hasPages())
                <div class="border-t border-gray-200 px-4 py-3 dark:border-gray-800">
                    {{ $invoices->links() }}
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
