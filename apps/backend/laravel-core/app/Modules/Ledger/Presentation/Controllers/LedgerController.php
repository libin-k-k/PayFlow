<?php

namespace App\Modules\Ledger\Presentation\Controllers;

use App\Http\Controllers\Controller;
use App\Models\LedgerEntry;
use App\Modules\Ledger\Application\Services\LedgerService;
use App\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LedgerController extends Controller
{
    public function balance(Request $request, LedgerService $ledger): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');
        $merchant = $request->attributes->get('authenticated_merchant');

        return ApiResponse::success(
            $ledger->merchantBalance($merchantId, (string) $merchant->currency),
            $request,
        );
    }

    public function entries(Request $request): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        $items = LedgerEntry::query()
            ->with(['account:id,code,name,account_type', 'transaction:id,reference_type,reference_id,description'])
            ->where('merchant_id', $merchantId)
            ->orderByDesc('created_at')
            ->limit(100)
            ->get()
            ->map(fn (LedgerEntry $entry) => [
                'id' => $entry->id,
                'ledger_transaction_id' => $entry->ledger_transaction_id,
                'account_code' => $entry->account?->code,
                'account_name' => $entry->account?->name,
                'direction' => $entry->direction,
                'amount_minor' => $entry->amount_minor,
                'currency' => $entry->currency,
                'reference_type' => $entry->transaction?->reference_type,
                'reference_id' => $entry->transaction?->reference_id,
                'description' => $entry->transaction?->description,
                'created_at' => $entry->created_at?->toIso8601String(),
            ])
            ->values();

        return ApiResponse::success(['items' => $items], $request);
    }
}
