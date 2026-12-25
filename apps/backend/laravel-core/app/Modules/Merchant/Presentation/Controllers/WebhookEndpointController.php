<?php

namespace App\Modules\Merchant\Presentation\Controllers;

use App\Http\Controllers\Controller;
use App\Models\MerchantWebhookEndpoint;
use App\Modules\Merchant\Presentation\Requests\UpsertWebhookEndpointRequest;
use App\Shared\Infrastructure\WebhookEndpointSync;
use App\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

class WebhookEndpointController extends Controller
{
    public function __construct(
        private readonly WebhookEndpointSync $sync,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $endpoint = $this->endpointFor($request);

        return ApiResponse::success($this->format($endpoint), $request);
    }

    public function upsert(UpsertWebhookEndpointRequest $request): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');
        $endpoint = MerchantWebhookEndpoint::query()->where('merchant_id', $merchantId)->first();
        $plainSecret = null;
        $previousUrl = $endpoint?->url;
        $previousStatus = $endpoint?->status;

        if ($endpoint === null) {
            $plainSecret = $this->newSecret();
            $endpoint = MerchantWebhookEndpoint::query()->create([
                'id' => 'mwe_'.Str::lower((string) Str::ulid()),
                'merchant_id' => $merchantId,
                'url' => $request->validated('url'),
                'secret_encrypted' => Crypt::encryptString($plainSecret),
                'status' => 'ACTIVE',
            ]);
        } else {
            $endpoint->forceFill([
                'url' => $request->validated('url'),
                'status' => 'ACTIVE',
            ])->save();
        }

        if (! $this->sync->push($endpoint)) {
            if ($plainSecret !== null) {
                $endpoint->delete();
            } else {
                $endpoint->forceFill([
                    'url' => $previousUrl,
                    'status' => $previousStatus,
                ])->save();
            }

            return $this->syncFailed($request);
        }

        $data = $this->format($endpoint);
        if ($plainSecret !== null) {
            $data['secret'] = $plainSecret;
        }

        return ApiResponse::success($data, $request, $endpoint->wasRecentlyCreated ? 201 : 200);
    }

    public function rotateSecret(Request $request): JsonResponse
    {
        $endpoint = $this->endpointFor($request);
        if ($endpoint === null) {
            return ApiResponse::error(
                'WEBHOOK_ENDPOINT_NOT_FOUND',
                'No webhook endpoint is configured.',
                $request,
                404,
            );
        }

        $plainSecret = $this->newSecret();
        $previousSecret = $endpoint->secret_encrypted;
        $endpoint->forceFill([
            'secret_encrypted' => Crypt::encryptString($plainSecret),
        ])->save();

        if (! $this->sync->push($endpoint)) {
            $endpoint->forceFill([
                'secret_encrypted' => $previousSecret,
            ])->save();

            return $this->syncFailed($request);
        }

        $data = $this->format($endpoint);
        $data['secret'] = $plainSecret;

        return ApiResponse::success($data, $request);
    }

    private function syncFailed(Request $request): JsonResponse
    {
        return ApiResponse::error(
            'WEBHOOK_ENGINE_UNAVAILABLE',
            'The webhook engine could not register this endpoint. Try again.',
            $request,
            503,
        );
    }

    private function endpointFor(Request $request): ?MerchantWebhookEndpoint
    {
        return MerchantWebhookEndpoint::query()
            ->where('merchant_id', (string) $request->attributes->get('authenticated_merchant_id'))
            ->first();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function format(?MerchantWebhookEndpoint $endpoint): ?array
    {
        if ($endpoint === null) {
            return null;
        }

        return [
            'id' => $endpoint->id,
            'url' => $endpoint->url,
            'status' => $endpoint->status,
            'secret_configured' => true,
            'updated_at' => $endpoint->updated_at?->toIso8601String(),
        ];
    }

    private function newSecret(): string
    {
        return 'whsec_'.bin2hex(random_bytes(24));
    }
}
