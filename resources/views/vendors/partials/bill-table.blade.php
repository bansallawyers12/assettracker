@if ($bills->isEmpty())
    <p class="px-5 py-8 text-center text-sm text-gray-500 dark:text-gray-400">{{ $empty }}</p>
@else
    <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
            <thead class="bg-gray-50 dark:bg-gray-800/60">
                <tr>
                    <th scope="col" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300">{{ __('Date') }}</th>
                    <th scope="col" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300">{{ __('Bill') }}</th>
                    <th scope="col" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300">{{ __('Entity') }}</th>
                    <th scope="col" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300">{{ __('Due') }}</th>
                    <th scope="col" class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                @foreach ($bills as $bill)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                        <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-400">{{ $bill->date?->format('d/m/Y') ?? '—' }}</td>
                        <td class="px-4 py-3 text-sm">
                            <a href="{{ route('business-entities.transactions.edit', [$bill->business_entity_id, $bill]) }}" class="font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400 dark:hover:text-indigo-300">
                                {{ $bill->invoice_number ?: ($bill->description ?: __('Bill')) }}
                            </a>
                        </td>
                        <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-400">{{ $bill->businessEntity?->legal_name ?? '—' }}</td>
                        <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-400">{{ $bill->due_date?->format('d/m/Y') ?? '—' }}</td>
                        <td class="px-4 py-3 text-right text-sm tabular-nums text-gray-900 dark:text-gray-100">${{ number_format((float) ($bill->vendor_bill_amount ?? $bill->amount), 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
