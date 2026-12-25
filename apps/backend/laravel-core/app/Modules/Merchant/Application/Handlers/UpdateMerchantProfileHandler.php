<?php

namespace App\Modules\Merchant\Application\Handlers;

use App\Models\Merchant;
use App\Modules\Merchant\Application\Commands\UpdateMerchantProfileCommand;

final class UpdateMerchantProfileHandler
{
    /**
     * @return array{
     *     id: string,
     *     code: string,
     *     business_name: string,
     *     legal_name: string,
     *     email: string,
     *     status: string,
     *     kyc_status: string,
     *     currency: string,
     *     settlement_cycle: string,
     *     updated_at: ?string
     * }
     */
    public function handle(UpdateMerchantProfileCommand $command): array
    {
        $merchant = Merchant::query()->findOrFail($command->merchantId);

        $merchant->forceFill([
            'business_name' => $command->businessName,
            'email' => $command->email,
        ])->save();

        return [
            'id' => $merchant->id,
            'code' => $merchant->code,
            'business_name' => $merchant->business_name,
            'legal_name' => $merchant->legal_name,
            'email' => $merchant->email,
            'status' => $merchant->status,
            'kyc_status' => $merchant->kyc_status,
            'currency' => $merchant->currency,
            'settlement_cycle' => $merchant->settlement_cycle,
            'updated_at' => $merchant->updated_at?->toIso8601String(),
        ];
    }
}
