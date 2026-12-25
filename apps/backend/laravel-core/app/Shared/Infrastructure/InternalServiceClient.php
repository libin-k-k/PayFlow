<?php

namespace App\Shared\Infrastructure;

use App\Shared\Exceptions\UpstreamServiceUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Sends HMAC-signed requests to the internal Go processing services.
 *
 * The canonical string must match internal/security/auth.go in each Go service:
 * method, request URI, service id, timestamp, nonce, and the SHA-256 of the body,
 * joined with newlines. Browsers never call this client directly; the admin API
 * is the only caller.
 */
final class InternalServiceClient
{
    public const SERVICE_ID = 'laravel-core';

    private const MIN_SECRET_LENGTH = 32;

    /**
     * @param  array<string, scalar|null>  $query
     * @return array{status: int, body: array<string, mixed>}
     */
    public function get(string $service, string $path, array $query = []): array
    {
        $requestUri = $path;
        if ($query !== []) {
            $requestUri .= '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        return $this->send('GET', $service, $requestUri, '');
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @return array{status: int, body: array<string, mixed>}
     */
    public function post(string $service, string $path, ?array $body = null): array
    {
        $raw = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR);

        return $this->send('POST', $service, $path, $raw);
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @return array{status: int, body: array<string, mixed>}
     */
    public function put(string $service, string $path, ?array $body = null): array
    {
        $raw = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR);

        return $this->send('PUT', $service, $path, $raw);
    }

    public function sign(
        string $secret,
        string $method,
        string $requestUri,
        string $serviceId,
        string $timestamp,
        string $nonce,
        string $body,
    ): string {
        $canonical = implode("\n", [
            $method,
            $requestUri,
            $serviceId,
            $timestamp,
            $nonce,
            hash('sha256', $body),
        ]);

        return hash_hmac('sha256', $canonical, $secret);
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function send(string $method, string $service, string $requestUri, string $rawBody): array
    {
        $secret = $this->secret();
        $url = $this->baseUrl($service).$requestUri;

        $timestamp = (string) time();
        $nonce = Str::lower(bin2hex(random_bytes(16)));
        $signature = $this->sign($secret, $method, $requestUri, self::SERVICE_ID, $timestamp, $nonce, $rawBody);

        try {
            $response = Http::acceptJson()
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'X-PayFlow-Service-Id' => self::SERVICE_ID,
                    'X-PayFlow-Service-Timestamp' => $timestamp,
                    'X-PayFlow-Service-Nonce' => $nonce,
                    'X-PayFlow-Service-Signature' => $signature,
                ])
                ->connectTimeout(2)
                ->timeout(5)
                ->withoutRedirecting()
                ->send($method, $url, ['body' => $rawBody]);
        } catch (ConnectionException $e) {
            Log::warning('internal service unreachable', [
                'service' => $service,
                'operation' => $method,
                'path' => strtok($requestUri, '?'),
                'result' => 'UNREACHABLE',
            ]);

            throw new UpstreamServiceUnavailableException('Internal service unreachable.', 0, $e);
        }

        if (in_array($response->status(), [401, 403], true)) {
            // The signing secret is out of sync between Laravel and the Go service.
            Log::error('internal service rejected signed request', [
                'service' => $service,
                'operation' => $method,
                'path' => strtok($requestUri, '?'),
                'result' => 'AUTH_REJECTED',
                'status' => $response->status(),
            ]);

            throw new UpstreamServiceUnavailableException('Internal service rejected the signed request.');
        }

        $decoded = $response->json();

        return [
            'status' => $response->status(),
            'body' => is_array($decoded) ? $decoded : [],
        ];
    }

    private function secret(): string
    {
        $secret = (string) config('payflow.internal.laravel_secret', '');

        if (strlen($secret) < self::MIN_SECRET_LENGTH || str_starts_with(strtolower($secret), 'change-me')) {
            Log::error('internal service secret is missing or weak', ['service' => 'laravel-core']);

            throw new UpstreamServiceUnavailableException('Internal service secret is not configured.');
        }

        return $secret;
    }

    private function baseUrl(string $service): string
    {
        $url = config("payflow.internal.services.{$service}");

        if (! is_string($url) || $url === '') {
            throw new InvalidArgumentException("Unknown internal service [{$service}].");
        }

        return rtrim($url, '/');
    }
}
