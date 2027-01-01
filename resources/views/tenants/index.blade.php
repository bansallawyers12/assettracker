<x-app-layout>
    <div class="py-8">
        <div class="w-full space-y-6 px-4 sm:px-6 lg:px-8">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="min-w-0">
                    <h1 class="text-3xl font-bold text-gray-900 dark:text-gray-100">{{ __('Tenants') }}</h1>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                        {{ __('Search tenants across properties. Open a row to edit the tenant on the property.') }}
                    </p>
                    @if (! empty($workingEntityName))
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('Showing tenants for :entity.', ['entity' => $workingEntityName]) }}</p>
                    @endif
                </div>
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xs dark:border-gray-700 dark:bg-gray-900">
                <div class="flex flex-col gap-3 border-b border-gray-100 px-5 py-4 dark:border-gray-800 lg:flex-row lg:items-center lg:justify-between">
                    <div>
                        <h2 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Tenant directory') }}</h2>
                        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ __('Search by name, email, property, or lease.') }}</p>
                    </div>
                    <form method="GET" action="{{ route('tenants.index') }}" class="flex min-w-0 flex-1 items-center gap-2 lg:max-w-md lg:flex-none">
                        @if (request('sort'))
                            <input type="hidden" name="sort" value="{{ request('sort') }}">
                        @endif
                        @if (request('order'))
                            <input type="hidden" name="order" value="{{ request('order') }}">
                        @endif
                        <label for="tenants_search" class="sr-only">{{ __('Search tenants') }}</label>
                        <input
                            id="tenants_search"
                            type="search"
                            name="q"
                            value="{{ $searchQuery }}"
                            placeholder="{{ __('Name, email, property, lease') }}"
                            class="block w-full min-w-[16rem] rounded-md border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                        >
                        <button type="submit" class="inline-flex items-center justify-center rounded-md bg-indigo-600 px-3 py-2 text-xs font-semibold text-white hover:bg-indigo-500">
                            {{ __('Search') }}
                        </button>
                    </form>
                </div>

                @php
                    $sortQuery = array_filter([
                        'q' => $searchQuery !== '' ? $searchQuery : null,
                    ]);
                @endphp

                @if ($tenants->isEmpty())
                    <div class="px-6 py-16 text-center">
                        <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-indigo-100 dark:bg-indigo-950/50">
                            <x-lucide-users class="h-7 w-7 text-indigo-500 dark:text-indigo-400" aria-hidden="true" />
                        </div>
                        @if ($searchQuery !== '')
                            <p class="mt-4 text-sm font-semibold text-gray-900 dark:text-white">{{ __('No matching tenants') }}</p>
                            <p class="mx-auto mt-1.5 max-w-sm text-sm text-gray-500 dark:text-gray-400">
                                {{ __('Try a different name, email, property, or lease.') }}
                            </p>
                        @else
                            <p class="mt-4 text-sm font-semibold text-gray-900 dark:text-white">{{ __('No tenants yet') }}</p>
                            <p class="mx-auto mt-1.5 max-w-sm text-sm text-gray-500 dark:text-gray-400">
                                {{ __('Add a tenant on a property. They will appear here.') }}
                            </p>
                            <a href="{{ route('assets.index') }}" class="mt-6 inline-flex items-center gap-2 rounded-xl bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-indigo-500">
                                {{ __('Open Assets') }}
                            </a>
                        @endif
                    </div>
                @else
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                            <thead class="bg-gray-50 dark:bg-gray-800/60">
                                <tr>
                                    <x-sortable-table-header :label="__('Name')" column="name" :sort="$tableSort->column" :order="$tableSort->order" route="tenants.index" :query="$sortQuery" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300" />
                                    <x-sortable-table-header :label="__('Email')" column="email" :sort="$tableSort->column" :order="$tableSort->order" route="tenants.index" :query="$sortQuery" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300" />
                                    <x-sortable-table-header :label="__('Property')" column="property" :sort="$tableSort->column" :order="$tableSort->order" route="tenants.index" :query="$sortQuery" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300" />
                                    <th scope="col" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300">{{ __('Lease') }}</th>
                                    <x-sortable-table-header :label="__('They owe')" column="owed" :sort="$tableSort->column" :order="$tableSort->order" route="tenants.index" :query="$sortQuery" align="right" class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300" />
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                                @foreach ($tenants as $tenant)
                                    @php
                                        $asset = $tenant->asset;
                                        $lease = $tenant->directory_lease;
                                        $propertyUrl = $asset
                                            ? route('business-entities.assets.show', [$asset->business_entity_id, $asset->id]).'#tab_tenants'
                                            : null;
                                        $owed = (float) ($tenant->amount_owed ?? 0);
                                    @endphp
                                    <tr class="transition-colors hover:bg-gray-50 dark:hover:bg-gray-800/60">
                                        <td class="px-4 py-3 text-sm font-medium text-gray-900 dark:text-gray-100">
                                            @if ($propertyUrl)
                                                <a href="{{ $propertyUrl }}" class="text-indigo-600 hover:text-indigo-800 dark:text-indigo-400 dark:hover:text-indigo-300">
                                                    {{ $tenant->name }}
                                                </a>
                                            @else
                                                {{ $tenant->name }}
                                            @endif
                                            @if ($tenant->move_out_date?->isBefore(today()))
                                                <span class="mt-0.5 block text-xs text-gray-500 dark:text-gray-400">{{ __('Moved out') }}</span>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-400">{{ $tenant->email ?: '—' }}</td>
                                        <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-400">
                                            {{ $asset?->name ?: '—' }}
                                            @if ($asset?->businessEntity)
                                                <span class="mt-0.5 block text-xs text-gray-500 dark:text-gray-400">{{ $asset->businessEntity->legal_name }}</span>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-400">
                                            @if ($lease)
                                                ${{ number_format((float) $lease->rental_amount, 2) }}
                                                {{ $lease->payment_frequency ? ' / '.strtolower($lease->payment_frequency) : '' }}
                                            @elseif ($tenant->rent_amount !== null)
                                                ${{ number_format((float) $tenant->rent_amount, 2) }}
                                                {{ $tenant->rent_frequency ? ' / '.strtolower($tenant->rent_frequency) : '' }}
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 text-right text-sm tabular-nums {{ $owed > 0 ? 'font-semibold text-gray-900 dark:text-gray-100' : 'text-gray-500 dark:text-gray-400' }}">
                                            ${{ number_format($owed, 2) }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if ($tenants->hasPages())
                        <div class="border-t border-gray-200 px-4 py-3 dark:border-gray-700">
                            {{ $tenants->links() }}
                        </div>
                    @endif
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
