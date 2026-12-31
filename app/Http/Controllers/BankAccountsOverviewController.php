<?php

namespace App\Http\Controllers;

use App\Models\BusinessEntity;
use App\Services\BankAccountsOverviewService;
use App\Support\WorkingEntityScope;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BankAccountsOverviewController extends Controller
{
    public function __construct(private BankAccountsOverviewService $overview) {}

    public function show(Request $request, WorkingEntityScope $workingEntity): View
    {
        $this->authorize('viewAny', BusinessEntity::class);

        $holder = $this->holderFromRequest($request, $workingEntity);
        $selectedEntity = $workingEntity->selectedEntity();
        $holderKey = $selectedEntity !== null ? 'entity:'.$selectedEntity->id : null;

        $overview = $this->overview->overview(
            $holder,
            keepHolderWithoutAccounts: $holder !== null && $holder === $holderKey
        );

        if ($holderKey !== null && $overview['selectedHolder'] === $holderKey) {
            $optionKeys = array_column($overview['holderOptions'], 'key');
            if (! in_array($holderKey, $optionKeys, true)) {
                array_unshift($overview['holderOptions'], [
                    'key' => $holderKey,
                    'label' => $selectedEntity->legal_name,
                    'type' => 'Entity',
                ]);
            }
        }

        return view('bank-accounts.overview', $overview);
    }

    private function holderFromRequest(Request $request, WorkingEntityScope $workingEntity): ?string
    {
        if (! $request->exists('holder')) {
            return $workingEntity->selectedBankHolderKey();
        }

        $holder = $request->query('holder');
        $holder = is_string($holder) ? $holder : '';

        if ($holder === '') {
            $workingEntity->forget();

            return null;
        }

        if (preg_match('/^entity:(\d+)$/', $holder, $matches) === 1) {
            $workingEntity->remember((int) $matches[1]);

            return $workingEntity->selectedBankHolderKey() ?? $holder;
        }

        // A person or other holder is not an entity, so the header returns to All entities.
        $workingEntity->forget();

        return $holder;
    }
}
