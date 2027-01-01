<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\EnsuresOperationalBusinessEntity;
use App\Models\BusinessEntity;
use App\Services\LedgerLockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class LedgerLockController extends Controller
{
    use EnsuresOperationalBusinessEntity;

    public function update(Request $request, BusinessEntity $businessEntity, LedgerLockService $locks): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $businessEntity);
        $this->ensureNotClosed($businessEntity);

        $data = $request->validate([
            'ledger_lock_date' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $locks->applyLock(
            $businessEntity,
            $request->user(),
            $data['ledger_lock_date'] ?? null,
            $data['reason'] ?? null
        );

        $lockDate = $businessEntity->fresh()->ledger_lock_date;
        $message = $lockDate
            ? 'Ledger locked up to and including '.$lockDate->format('j M Y').'.'
            : 'Ledger lock removed.';

        if ($request->expectsJson()) {
            return response()->json([
                'status' => true,
                'message' => $message,
                'ledger_lock_date' => $lockDate?->toDateString(),
            ]);
        }

        return back()->with('success', $message);
    }
}
