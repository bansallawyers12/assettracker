<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center gap-4">
            <h2 class="text-3xl font-bold text-gray-900 dark:text-white">
                All Assets
            </h2>
            @if (! empty($workingEntityName))
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">Showing assets for {{ $workingEntityName }}.</p>
            @endif
            <div class="flex flex-wrap gap-3">
                <a href="{{ route('business-entities.index') }}" class="inline-flex items-center px-4 py-2 bg-green-600 hover:bg-green-700 text-white rounded-lg shadow-md transition-all duration-200 ease-in-out transform hover:scale-105">
                    <x-lucide-plus class="h-5 w-5 mr-2" />
                    Add New Asset
                </a>
                <a href="{{ route('dashboard') }}" class="inline-flex items-center px-4 py-2 bg-gray-300 hover:bg-gray-400 text-gray-700 rounded-lg shadow-md transition-all duration-200 ease-in-out transform hover:scale-105">
                    Back to Dashboard
                </a>
            </div>
        </div>
    </x-slot>

    <div class="py-8 bg-blue-50 dark:bg-blue-900 min-h-screen">
        <div class="w-full px-4 sm:px-6 lg:px-8">
            @if ($assets->isEmpty())
                <div class="bg-white dark:bg-gray-800 rounded-xl shadow-lg p-8 text-center">
                    <div class="mx-auto w-24 h-24 bg-gray-100 dark:bg-gray-700 rounded-full flex items-center justify-center mb-4">
                        <x-lucide-building-2 class="h-12 w-12 text-gray-400" />
                    </div>
                    <h3 class="text-lg font-medium text-gray-900 dark:text-gray-100 mb-2">No assets found</h3>
                    <p class="text-gray-500 dark:text-gray-400 mb-6">Add an asset from a business entity to see it here.</p>
                    <a href="{{ route('business-entities.index') }}" class="inline-flex items-center px-4 py-2 bg-green-600 hover:bg-green-700 text-white rounded-lg shadow-md transition-all duration-200 ease-in-out transform hover:scale-105">
                        <x-lucide-plus class="h-5 w-5 mr-2" />
                        Go to Entities
                    </a>
                </div>
            @else
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                    @foreach ($assets as $asset)
                        @php
                            $entity = $asset->businessEntity;
                            $entityId = $asset->business_entity_id;
                        @endphp
                        <div class="bg-white dark:bg-gray-800 rounded-xl shadow-lg hover:shadow-xl transition-all duration-200 ease-in-out transform hover:scale-105 border-l-4 border-indigo-500">
                            <div class="p-6">
                                <div class="flex items-start justify-between mb-4">
                                    <div class="flex-1 min-w-0">
                                        <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-1">
                                            {{ $asset->name }}
                                        </h3>
                                        <p class="text-sm text-indigo-600 dark:text-indigo-400 font-medium">
                                            {{ $asset->asset_type }}
                                        </p>
                                        @if($entity)
                                            <p class="text-xs text-gray-500 dark:text-gray-400 mt-1 truncate" title="{{ $entity->legal_name }}">
                                                {{ $entity->legal_name }}
                                            </p>
                                        @endif
                                    </div>
                                    <div class="flex space-x-2 shrink-0">
                                        <a href="{{ route('business-entities.assets.edit', [$entityId, $asset->id]) }}" class="text-gray-400 hover:text-indigo-600 transition-colors" aria-label="Edit {{ $asset->name }}">
                                            <x-lucide-pencil class="h-5 w-5" />
                                        </a>
                                    </div>
                                </div>

                                <div class="space-y-3 mb-4">
                                    @if($asset->acquisition_cost)
                                        <div class="flex justify-between">
                                            <span class="text-sm text-gray-500 dark:text-gray-400">Purchase Price</span>
                                            <span class="text-sm font-medium text-gray-900 dark:text-gray-100">${{ number_format($asset->acquisition_cost, 2) }}</span>
                                        </div>
                                    @endif

                                    @if($asset->current_value)
                                        <div class="flex justify-between">
                                            <span class="text-sm text-gray-500 dark:text-gray-400">Current Value</span>
                                            <span class="text-sm font-medium text-gray-900 dark:text-gray-100">${{ number_format($asset->current_value, 2) }}</span>
                                        </div>
                                    @endif

                                    @if($asset->acquisition_date)
                                        <div class="flex justify-between">
                                            <span class="text-sm text-gray-500 dark:text-gray-400">Settlement Date</span>
                                            <span class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ $asset->acquisition_date->format('d/m/Y') }}</span>
                                        </div>
                                    @endif

                                    @if($asset->address)
                                        <div class="flex justify-between">
                                            <span class="text-sm text-gray-500 dark:text-gray-400">Address</span>
                                            <span class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate ml-2">{{ Str::limit($asset->address, 20) }}</span>
                                        </div>
                                    @endif
                                </div>

                                @include('assets.partials.due-dates-card', ['asset' => $asset])

                                <div class="border-t border-gray-200 dark:border-gray-700 pt-4 mt-4">
                                    <div class="flex space-x-2">
                                        <a href="{{ route('business-entities.assets.show', [$entityId, $asset->id]) }}" class="flex-1 bg-indigo-600 hover:bg-indigo-700 text-white text-center py-2 px-3 rounded-lg text-sm font-medium transition-colors">
                                            View Details
                                        </a>
                                        <a href="{{ route('business-entities.assets.edit', [$entityId, $asset->id]) }}" class="flex-1 bg-gray-200 hover:bg-gray-300 text-gray-700 text-center py-2 px-3 rounded-lg text-sm font-medium transition-colors">
                                            Edit
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>

                @if($assets->hasPages())
                    <div class="mt-8">
                        {{ $assets->links() }}
                    </div>
                @endif
            @endif
        </div>
    </div>
</x-app-layout>
