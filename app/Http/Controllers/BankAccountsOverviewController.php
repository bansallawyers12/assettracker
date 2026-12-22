<?php

namespace App\Http\Controllers;

use App\Models\BusinessEntity;
use App\Services\BankAccountsOverviewService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BankAccountsOverviewController extends Controller
{
    public function __construct(private BankAccountsOverviewService $overview) {}

    public function show(Request $request): View
    {
        $this->authorize('viewAny', BusinessEntity::class);

        return view('bank-accounts.overview', $this->overview->overview(
            $request->query('holder')
        ));
    }
}
