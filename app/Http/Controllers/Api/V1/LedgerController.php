<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Ledger\Services\LedgerService;
use App\Http\Controllers\Controller;
use App\Models\LedgerAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LedgerController extends Controller
{
    public function __construct(
        private readonly LedgerService $ledger,
    ) {}

    public function accounts(): JsonResponse
    {
        $accounts = LedgerAccount::all()->map(fn ($account) => [
            'id'          => $account->id,
            'object'      => 'ledger_account',
            'code'        => $account->code,
            'name'        => $account->name,
            'type'        => $account->type->value,
            'description' => $account->description,
            'is_system'   => $account->is_system,
            'created_at'  => $account->created_at?->timestamp,
        ]);

        return response()->json([
            'object'      => 'list',
            'data'        => $accounts,
            'total_count' => $accounts->count(),
        ]);
    }

    public function entries(Request $request, LedgerAccount $ledgerAccount): JsonResponse
    {
        $entries = $ledgerAccount->entries()
            ->orderByDesc('created_at')
            ->paginate(50);

        $items = collect($entries->items())->map(fn ($entry) => [
            'id'             => $entry->id,
            'object'         => 'ledger_entry',
            'transaction_id' => $entry->transaction_id,
            'type'           => $entry->type->value,
            'amount'         => $entry->amount,
            'currency'       => strtolower($entry->currency),
            'description'    => $entry->description,
            'reference_type' => $entry->reference_type,
            'reference_id'   => $entry->reference_id,
            'created_at'     => $entry->created_at->timestamp,
        ]);

        return response()->json([
            'object'      => 'list',
            'account'     => [
                'id'      => $ledgerAccount->id,
                'code'    => $ledgerAccount->code,
                'name'    => $ledgerAccount->name,
            ],
            'data'        => $items,
            'total_count' => $entries->total(),
            'has_more'    => $entries->hasMorePages(),
        ]);
    }

    public function balances(Request $request): JsonResponse
    {
        $currency = strtoupper($request->query('currency', 'USD'));
        $balances = $this->ledger->getAllBalances($currency);

        return response()->json([
            'object'   => 'ledger_balances',
            'currency' => strtolower($currency),
            'accounts' => array_values($balances),
        ]);
    }
}
