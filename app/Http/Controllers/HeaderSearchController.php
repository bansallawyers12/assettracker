<?php

namespace App\Http\Controllers;

use App\Models\BusinessEntity;
use App\Support\HeaderSearchIndex;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HeaderSearchController extends Controller
{
    /**
     * Return header search matches for the typed query.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $this->authorize('viewAny', BusinessEntity::class);

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
        ]);

        return response()->json([
            'results' => HeaderSearchIndex::search((string) ($validated['q'] ?? '')),
        ]);
    }
}
