<?php

namespace App\Modules\Merchant\Application\Handlers;

use App\Models\ApiKey;
use App\Modules\Merchant\Application\Commands\CreateApiKeyCommand;
use Illuminate\Support\Str;

final class CreateApiKeyHandler
{
    /**
     * @return array{
     *     id: string,
     *     name: string,
     *     mode: string,
     *     key_prefix: string,
     *     secret_key: string,
     *     status: string,
     *     created_at: ?string
     * }
     */
    public function handle(CreateApiKeyCommand $command): array
    {
        $plainSecret = sprintf('pf_%s_%s', $command->mode, bin2hex(random_bytes(24)));
        $keyPrefix = substr($plainSecret, 0, 16);
        $keyHash = hash('sha256', $plainSecret);

        $apiKey = ApiKey::query()->create([
            'id' => 'key_'.Str::lower((string) Str::ulid()),
            'merchant_id' => $command->merchantId,
            'name' => $command->name,
            'mode' => $command->mode,
            'key_prefix' => $keyPrefix,
            'key_hash' => $keyHash,
            'status' => 'ACTIVE',
        ]);

        return [
            'id' => $apiKey->id,
            'name' => $apiKey->name,
            'mode' => $apiKey->mode,
            'key_prefix' => $apiKey->key_prefix,
            'secret_key' => $plainSecret,
            'status' => $apiKey->status,
            'created_at' => $apiKey->created_at?->toIso8601String(),
        ];
    }
}
