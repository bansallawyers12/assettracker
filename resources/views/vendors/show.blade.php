<x-app-layout>
    <div class="py-8">
        <div class="w-full space-y-6 px-4 sm:px-6 lg:px-8">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div class="min-w-0">
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        <a href="{{ route('vendors.index') }}" class="hover:text-indigo-600 dark:hover:text-indigo-400">{{ __('Vendors') }}</a>
                    </p>
                    <h1 class="mt-1 text-3xl font-bold text-gray-900 dark:text-gray-100">{{ $vendor->name }}</h1>
                    <div class="mt-2 flex flex-wrap gap-4 text-sm text-gray-600 dark:text-gray-400">
                        @if ($vendor->contact_name)
                            <span>{{ $vendor->contact_name }}</span>
                        @endif
                        @if ($vendor->email)
                            <span>{{ $vendor->email }}</span>
                        @endif
                        @if ($vendor->phone)
                            <span>{{ $vendor->phone }}</span>
                        @endif
                    </div>
                    @if (! empty($workingEntityName))
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('Showing bills for :entity.', ['entity' => $workingEntityName]) }}</p>
                    @endif
                </div>
                <div class="flex flex-wrap gap-2">
                    <a href="{{ route('financial-reports.aged-payables', ['vendor_id' => $vendor->id]) }}" class="inline-flex items-center rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800">
                        {{ __('Aged payables') }}
                    </a>
                    @can('create', \App\Models\BusinessEntity::class)
                        <a href="{{ route('vendors.index', ['panel' => 'edit', 'vendor' => $vendor->id]) }}" class="inline-flex items-center rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500">
                            {{ __('Edit vendor') }}
                        </a>
                    @endcan
                </div>
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <div class="rounded-xl border border-gray-200 bg-white px-4 py-4 dark:border-gray-700 dark:bg-gray-900">
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('You owe') }}</p>
                    <p class="mt-1 text-2xl font-bold tabular-nums text-gray-900 dark:text-white">${{ number_format($amountOwed, 2) }}</p>
                </div>
                <div class="rounded-xl border border-gray-200 bg-white px-4 py-4 dark:border-gray-700 dark:bg-gray-900">
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Unpaid bills') }}</p>
                    <p class="mt-1 text-2xl font-bold tabular-nums text-gray-900 dark:text-white">{{ $unpaidBills->count() }}</p>
                </div>
                <div class="rounded-xl border border-gray-200 bg-white px-4 py-4 dark:border-gray-700 dark:bg-gray-900">
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Paid bills') }}</p>
                    <p class="mt-1 text-2xl font-bold tabular-nums text-gray-900 dark:text-white">{{ $paidBills->count() }}</p>
                </div>
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xs dark:border-gray-700 dark:bg-gray-900">
                <div class="border-b border-gray-100 px-5 py-4 dark:border-gray-800">
                    <h2 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Unpaid bills') }}</h2>
                </div>
                @include('vendors.partials.bill-table', ['bills' => $unpaidBills, 'empty' => __('No unpaid bills for this vendor.')])
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xs dark:border-gray-700 dark:bg-gray-900">
                <div class="border-b border-gray-100 px-5 py-4 dark:border-gray-800">
                    <h2 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Paid bills') }}</h2>
                </div>
                @include('vendors.partials.bill-table', ['bills' => $paidBills, 'empty' => __('No paid bills for this vendor.')])
            </div>
        </div>
    </div>
</x-app-layout>
