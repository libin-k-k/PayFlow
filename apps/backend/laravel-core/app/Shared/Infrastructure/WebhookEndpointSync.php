<?php

namespace App\Shared\Infrastructure;

use App\Models\MerchantWebhookEndpoint;
use App\Shared\Exceptions\UpstreamServiceUnavailableException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pushes the Laravel-owned merchant webhook endpoint into the webhook engine.
 *
 * Laravel remains the source of truth. The engine stores the registered URL
 * and secret so dispatch can resolve them from endpoint_id.
 */
final class WebhookEndpointSync
{
    public function __construct(
        private readonly InternalServiceClient $internal,
    ) {}

    public function push(MerchantWebhookEndpoint $endpoint): bool
    {
        try {
            $secret = Crypt::decryptString($endpoint->secret_encrypted);
        } catch (Throwable) {
            Log::warning('webhook endpoint secret could not be decrypted', [
                'service' => 'laravel-core',
                'operation' => 'webhook_endpoint_sync',
                'endpoint_id' => $endpoint->id,
                'merchant_id' => $endpoint->merchant_id,
                'result' => 'DECRYPT_FAILED',
            ]);

            return false;
        }

        try {
            $response = $this->internal->put('webhook', '/v1/webhooks/endpoints/'.$endpoint->id, [
                'merchant_id' => $endpoint->merchant_id,
                'url' => $endpoint->url,
                'secret' => $secret,
                'status' => $endpoint->status,
            ]);
        } catch (UpstreamServiceUnavailableException) {
            Log::warning('webhook endpoint sync failed', [
                'service' => 'laravel-core',
                'operation' => 'webhook_endpoint_sync',
                'endpoint_id' => $endpoint->id,
                'merchant_id' => $endpoint->merchant_id,
                'result' => 'UNAVAILABLE',
            ]);

            return false;
        }

        $ok = in_array($response['status'], [200, 201], true);
        if (! $ok) {
            Log::warning('webhook endpoint sync rejected', [
                'service' => 'laravel-core',
                'operation' => 'webhook_endpoint_sync',
                'endpoint_id' => $endpoint->id,
                'merchant_id' => $endpoint->merchant_id,
                'result' => 'REJECTED',
                'status' => $response['status'],
            ]);
        }

        return $ok;
    }
}
