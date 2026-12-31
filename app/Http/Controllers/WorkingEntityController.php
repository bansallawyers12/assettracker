<?php

namespace App\Http\Controllers;

use App\Models\BusinessEntity;
use App\Support\WorkingEntityScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class WorkingEntityController extends Controller
{
    public function update(Request $request, WorkingEntityScope $scope): RedirectResponse
    {
        $this->authorize('viewAny', BusinessEntity::class);

        $validated = $request->validate([
            'entity_id' => ['nullable', 'integer'],
        ]);

        $entityId = isset($validated['entity_id']) ? (int) $validated['entity_id'] : null;

        if ($entityId === 0) {
            $entityId = null;
        }

        if (! $scope->remember($entityId)) {
            return back()->with('error', 'That entity is not available.');
        }

        return back();
    }
}
