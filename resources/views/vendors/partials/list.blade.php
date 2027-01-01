@php
    $tableSort ??= \App\Support\TableSort::resolve(request(), ['name', 'email', 'phone', 'abn', 'transactions', 'owed'], 'name', 'asc');
    $unlinkedGroups ??= collect();
    $searchQuery ??= '';
    $sortQuery = array_filter([
        'q' => $searchQuery !== '' ? $searchQuery : null,
    ]);
    $showContact = $vendors->contains(fn ($vendor) => filled($vendor->contact_name));
    $showEmail = $vendors->contains(fn ($vendor) => filled($vendor->email));
    $showPhone = $vendors->contains(fn ($vendor) => filled($vendor->phone));
@endphp

@if ($vendors->isEmpty())
    <div class="px-6 py-16 text-center">
        <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-indigo-100 dark:bg-indigo-950/50">
            <x-lucide-building-2 class="h-7 w-7 text-indigo-500 dark:text-indigo-400" aria-hidden="true" />
        </div>
        @if ($searchQuery !== '')
            <p class="mt-4 text-sm font-semibold text-gray-900 dark:text-white">{{ __('No matching vendors') }}</p>
            <p class="mx-auto mt-1.5 max-w-sm text-sm text-gray-500 dark:text-gray-400">
                {{ __('Try a different name, contact, email, phone, or ABN.') }}
            </p>
        @else
            <p class="mt-4 text-sm font-semibold text-gray-900 dark:text-white">{{ __('No vendors yet') }}</p>
            <p class="mx-auto mt-1.5 max-w-sm text-sm text-gray-500 dark:text-gray-400">
                {{ __('Add vendors here first, then select them when creating transactions.') }}
            </p>
            @can('create', \App\Models\BusinessEntity::class)
                <button
                    type="button"
                    data-vendor-action="create"
                    class="mt-6 inline-flex items-center gap-2 rounded-xl bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-indigo-500"
                >
                    <x-lucide-plus class="h-4 w-4" aria-hidden="true" />
                    {{ __('Add vendor') }}
                </button>
            @endcan
        @endif
    </div>
@else
    <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
            <thead class="bg-gray-50 dark:bg-gray-800/60">
                <tr>
                    <x-sortable-table-header :label="__('Name')" column="name" :sort="$tableSort->column" :order="$tableSort->order" route="vendors.index" :query="$sortQuery" class="sticky left-0 z-10 bg-gray-50 px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-600 dark:bg-gray-800 dark:text-gray-300" />
                    @if ($showContact)
                        <th scope="col" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300">{{ __('Contact') }}</th>
                    @endif
                    @if ($showEmail)
                        <x-sortable-table-header :label="__('Email')" column="email" :sort="$tableSort->column" :order="$tableSort->order" route="vendors.index" :query="$sortQuery" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300" />
                    @endif
                    @if ($showPhone)
                        <x-sortable-table-header :label="__('Phone')" column="phone" :sort="$tableSort->column" :order="$tableSort->order" route="vendors.index" :query="$sortQuery" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300" />
                    @endif
                    <x-sortable-table-header :label="__('ABN')" column="abn" :sort="$tableSort->column" :order="$tableSort->order" route="vendors.index" :query="$sortQuery" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300" />
                    <x-sortable-table-header :label="__('Transactions')" column="transactions" :sort="$tableSort->column" :order="$tableSort->order" route="vendors.index" :query="$sortQuery" align="right" class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300" />
                    <x-sortable-table-header :label="__('You owe')" column="owed" :sort="$tableSort->column" :order="$tableSort->order" route="vendors.index" :query="$sortQuery" align="right" class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300" />
                    <th scope="col" class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                @foreach ($vendors as $vendor)
                    @php
                        $linkedCount = (int) ($vendor->transactions_count ?? 0);
                    @endphp
                    <tr class="transition-colors hover:bg-gray-50 dark:hover:bg-gray-800/60">
                        <td class="sticky left-0 z-10 bg-white px-4 py-3 text-sm font-medium text-gray-900 dark:bg-gray-900 dark:text-gray-100">
                            <a href="{{ route('vendors.show', $vendor) }}" class="text-indigo-600 hover:text-indigo-800 dark:text-indigo-400 dark:hover:text-indigo-300">
                                {{ $vendor->name }}
                            </a>
                        </td>
                        @if ($showContact)
                            <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-400">{{ $vendor->contact_name ?: '—' }}</td>
                        @endif
                        @if ($showEmail)
                            <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-400">{{ $vendor->email ?: '—' }}</td>
                        @endif
                        @if ($showPhone)
                            <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-400">{{ $vendor->phone ?: '—' }}</td>
                        @endif
                        <td class="px-4 py-3 font-mono text-sm text-gray-600 dark:text-gray-400">{{ $vendor->formattedAbn() ?: '—' }}</td>
                        <td class="px-4 py-3 text-right text-sm tabular-nums text-gray-900 dark:text-gray-100">
                            @if ($linkedCount > 0)
                                <a
                                    href="{{ route('transactions.index', ['vendor_id' => $vendor->id, 'all_dates' => 1]) }}"
                                    class="font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400 dark:hover:text-indigo-300"
                                >
                                    {{ $linkedCount }}
                                </a>
                            @else
                                {{ $linkedCount }}
                            @endif
                            @php
                                $unlinkedForVendor = $unlinkedGroups->first(fn ($g) => strcasecmp($g->label, $vendor->name) === 0);
                            @endphp
                            @if ($unlinkedForVendor)
                                <span class="block text-xs text-amber-600 dark:text-amber-400" title="{{ __('Unlinked transactions with matching name') }}">
                                    +{{ (int) $unlinkedForVendor->transaction_count }} unlinked
                                </span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right text-sm tabular-nums {{ ((float) ($vendor->amount_owed ?? 0)) > 0 ? 'font-semibold text-gray-900 dark:text-gray-100' : 'text-gray-500 dark:text-gray-400' }}">
                            ${{ number_format((float) ($vendor->amount_owed ?? 0), 2) }}
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap text-right text-sm">
                            @can('create', \App\Models\BusinessEntity::class)
                                @include('vendors.partials.row-actions', ['vendor' => $vendor, 'linkedCount' => $linkedCount])
                            @endcan
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div class="border-t border-gray-200 bg-gray-50 px-4 py-3 text-xs text-gray-500 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400">
        {{ $vendors->count() }} {{ Str::plural('vendor', $vendors->count()) }}
        @if ($searchQuery !== '')
            {{ __('matching') }} “{{ $searchQuery }}”
        @endif
    </div>
@endif
