@php
    $lockDate = $businessEntity->ledger_lock_date;
    $canLiftLock = auth()->user()?->appRole() === \App\Enums\AppRole::Administrator;
    $lockChanges = $businessEntity->relationLoaded('ledgerLockChanges')
        ? $businessEntity->ledgerLockChanges
        : $businessEntity->ledgerLockChanges()->with('user')->limit(5)->get();
@endphp

@unless ($businessEntity->isTenancyContactOnly())
    <div class="mb-4 rounded-lg border border-slate-200 bg-white px-4 py-3 dark:border-slate-700 dark:bg-gray-900" data-ledger-lock-panel>
        <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
            <div>
                <p class="text-sm font-medium text-gray-900 dark:text-gray-100">Ledger lock</p>
                @if ($lockDate)
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300" data-ledger-lock-date>
                        Locked up to and including {{ $lockDate->format('j M Y') }}. Drafts can still be saved.
                    </p>
                @else
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">No lock date. Set one after a BAS or year is lodged.</p>
                @endif
            </div>
            @can('update', $businessEntity)
                @unless ($businessEntity->isClosed())
                    <form method="POST" action="{{ route('business-entities.ledger-lock.update', $businessEntity) }}" class="flex flex-wrap items-end gap-2">
                        @csrf
                        <div class="flex flex-col gap-1">
                            <label for="ledger_lock_date" class="text-xs font-medium text-gray-600">Locked up to</label>
                            <x-date-input id="ledger_lock_date" name="ledger_lock_date"
                                   value="{{ old('ledger_lock_date', $lockDate?->toDateString()) }}"
                                   class="border border-gray-300 rounded-sm text-sm px-2 py-1.5 bg-white" />
                        </div>
                        <div class="flex flex-col gap-1">
                            <label for="ledger_lock_reason" class="text-xs font-medium text-gray-600">Reason</label>
                            <input id="ledger_lock_reason" type="text" name="reason" maxlength="255"
                                   value="{{ old('reason') }}"
                                   class="border border-gray-300 rounded-sm text-sm px-2 py-1.5 bg-white"
                                   placeholder="BAS lodged">
                        </div>
                        <button type="submit" class="inline-flex items-center bg-slate-800 hover:bg-slate-900 text-white text-sm font-medium rounded-sm px-3 py-1.5">
                            Save lock
                        </button>
                    </form>
                    @if ($lockDate && $canLiftLock)
                        <form method="POST" action="{{ route('business-entities.ledger-lock.update', $businessEntity) }}">
                            @csrf
                            <input type="hidden" name="ledger_lock_date" value="">
                            <input type="hidden" name="reason" value="Lock removed">
                            <button type="submit" class="inline-flex items-center border border-gray-300 bg-white text-gray-700 text-sm font-medium rounded-sm px-3 py-1.5">
                                Remove lock
                            </button>
                        </form>
                    @endif
                @endunless
            @endcan
        </div>
        @if ($lockChanges->isNotEmpty())
            <ul class="mt-3 space-y-1 text-xs text-gray-500">
                @foreach ($lockChanges as $change)
                    <li>
                        {{ $change->created_at?->format('j M Y') }}
                        · {{ $change->user?->name ?? 'Unknown' }}
                        · {{ $change->previous_lock_date?->toDateString() ?? 'none' }}
                        → {{ $change->new_lock_date?->toDateString() ?? 'none' }}
                        @if ($change->reason)
                            · {{ $change->reason }}
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
@endunless
