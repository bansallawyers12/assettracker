<?php

namespace App\Http\Controllers\Dev;

use App\Http\Controllers\Controller;
use App\Models\BusinessEntity;
use Illuminate\View\View;

class NavigationSampleController extends Controller
{
    public function show(): View
    {
        $entities = BusinessEntity::query()
            ->operationalEntities()
            ->orderBy('legal_name')
            ->get(['id', 'legal_name', 'entity_type']);

        return view('dev.navigation-sample', [
            'entities' => $entities,
        ]);
    }
}
