@php
    $assetModel = $asset ?? null;
    $selectedType = old('asset_type', $assetModel?->asset_type ?? 'Car');
    $isDepreciable = (bool) old(
        'is_depreciable',
        $assetModel
            ? ($assetModel->is_depreciable || $assetModel->asset_type === 'Car')
            : ($selectedType === 'Car')
    );
    $fieldClass = $fieldClass ?? 'mt-1 block w-full border-gray-300 rounded-md shadow-xs focus:ring-indigo-500 focus:border-indigo-500';
    $labelClass = $labelClass ?? 'block text-sm font-medium text-gray-700';
@endphp

<div class="mb-4 space-y-4" data-asset-disposal-fields>
    <div>
        <input type="hidden" name="is_depreciable" value="0">
        <label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
            <input type="checkbox"
                   name="is_depreciable"
                   id="{{ $idPrefix ?? '' }}is_depreciable"
                   value="1"
                   class="rounded border-gray-300 text-indigo-600 shadow-xs focus:ring-indigo-500"
                   @checked($isDepreciable)>
            Depreciable asset
        </label>
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Cars and other depreciable assets post monthly depreciation, then a disposal journal when sold.</p>
        @error('is_depreciable') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div>
            <label for="{{ $idPrefix ?? '' }}depreciation_method" class="{{ $labelClass }}">Depreciation Method</label>
            <select name="depreciation_method" id="{{ $idPrefix ?? '' }}depreciation_method" class="{{ $fieldClass }}">
                @foreach (\App\Models\Asset::$depreciationMethods as $value => $label)
                    <option value="{{ $value }}" @selected(old('depreciation_method', $assetModel?->depreciation_method ?? 'straight_line') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            @error('depreciation_method') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
        </div>
        <div>
            <label for="{{ $idPrefix ?? '' }}useful_life_years" class="{{ $labelClass }}">Useful Life (years)</label>
            <input type="number" min="1" max="100" name="useful_life_years" id="{{ $idPrefix ?? '' }}useful_life_years" value="{{ old('useful_life_years', $assetModel?->useful_life_years) }}" class="{{ $fieldClass }}">
            @error('useful_life_years') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
        </div>
        <div>
            <label for="{{ $idPrefix ?? '' }}residual_value" class="{{ $labelClass }}">Residual Value</label>
            <input type="number" step="0.01" min="0" name="residual_value" id="{{ $idPrefix ?? '' }}residual_value" value="{{ old('residual_value', $assetModel?->residual_value ?? 0) }}" class="{{ $fieldClass }}">
            @error('residual_value') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
        </div>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div>
            <label for="{{ $idPrefix ?? '' }}disposal_date" class="{{ $labelClass }}">Sale Date</label>
            <x-date-input name="disposal_date" id="{{ $idPrefix ?? '' }}disposal_date" value="{{ old('disposal_date', $assetModel?->disposal_date?->format('Y-m-d')) }}" class="{{ $fieldClass }}" />
            @error('disposal_date') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
        </div>
        <div>
            <label for="{{ $idPrefix ?? '' }}disposal_amount" class="{{ $labelClass }}">Sale Proceeds</label>
            <input type="number" step="0.01" min="0" name="disposal_amount" id="{{ $idPrefix ?? '' }}disposal_amount" value="{{ old('disposal_amount', $assetModel?->disposal_amount) }}" class="{{ $fieldClass }}">
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Required when a car or depreciable asset is Sold. Enter proceeds excluding GST. Record the cash on the bank transaction or invoice. The disposal journal clears cost and accumulated depreciation and posts the gain or loss.</p>
            @error('disposal_amount') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
        </div>
    </div>
</div>
