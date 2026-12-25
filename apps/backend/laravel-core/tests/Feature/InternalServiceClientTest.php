<?php

namespace Tests\Feature;

use App\Shared\Exceptions\UpstreamServiceUnavailableException;
use App\Shared\Infrastructure\InternalServiceClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InternalServiceClientTest extends TestCase
{
    private const SECRET = 'core_test_secret_0123456789abcdef0123';

    /**
     * Same inputs and output as TestSignatureMatchesCrossLanguageVector in
     * apps/services/payment-orchestrator/tests/service_auth_test.go.
     */
    private const CROSS_LANGUAGE_SIGNATURE = '7e27162a3dc6c9ad9dcb1084ed509b42a471df4299d32f86d499499962dae903';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'payflow.internal.laravel_secret' => self::SECRET,
            'payflow.internal.services.orchestrator' => 'http://orchestrator.test',
            'payflow.internal.services.webhook' => 'http://webhook.test',
            'payflow.internal.services.risk' => 'http://risk.test',
        ]);
    }

    public function test_signature_matches_go_service_vector(): void
    {
        $signature = $this->client()->sign(
            self::SECRET,
            'POST',
            '/v1/payments/process?x=1',
            'laravel-core',
            '1767225600',
            'nonce-123',
            '{"id":"pay_1"}',
        );

        $this->assertSame(self::CROSS_LANGUAGE_SIGNATURE, $signature);
    }

    public function test_signed_post_sends_the_exact_body_that_was_signed(): void
    {
        Http::fake(['risk.test/*' => Http::response(['decision' => 'approve'], 200)]);

        $payload = ['merchant_id' => 'mch_01', 'amount_minor' => 10000, 'currency' => 'INR'];
        $response = $this->client()->post('risk', '/v1/evaluate', $payload);

        $this->assertSame(200, $response['status']);
        $this->assertSame('approve', $response['body']['decision']);

        Http::assertSent(function (HttpRequest $request) use ($payload): bool {
            $timestamp = $request->header('X-PayFlow-Service-Timestamp')[0] ?? '';
            $nonce = $request->header('X-PayFlow-Service-Nonce')[0] ?? '';
            $signature = $request->header('X-PayFlow-Service-Signature')[0] ?? '';
            $body = json_encode($payload, JSON_THROW_ON_ERROR);

            $expected = hash_hmac('sha256', implode("\n", [
                'POST',
                '/v1/evaluate',
                'laravel-core',
                $timestamp,
                $nonce,
                hash('sha256', $body),
            ]), self::SECRET);

            return $request->url() === 'http://risk.test/v1/evaluate'
                && $request->body() === $body
                && $request->header('X-PayFlow-Service-Id')[0] === 'laravel-core'
                && hash_equals($expected, $signature);
        });
    }

    public function test_signed_get_includes_query_in_the_signed_request_uri(): void
    {
        Http::fake(['orchestrator.test/*' => Http::response(['providers' => []], 200)]);

        $this->client()->get('orchestrator', '/v1/providers/status', ['verbose' => 'yes']);

        Http::assertSent(function (HttpRequest $request): bool {
            $timestamp = $request->header('X-PayFlow-Service-Timestamp')[0] ?? '';
            $nonce = $request->header('X-PayFlow-Service-Nonce')[0] ?? '';
            $signature = $request->header('X-PayFlow-Service-Signature')[0] ?? '';

            $expected = hash_hmac('sha256', implode("\n", [
                'GET',
                '/v1/providers/status?verbose=yes',
                'laravel-core',
                $timestamp,
                $nonce,
                hash('sha256', ''),
            ]), self::SECRET);

            return hash_equals($expected, $signature);
        });
    }

    public function test_requests_are_refused_when_secret_is_missing(): void
    {
        config(['payflow.internal.laravel_secret' => null]);
        Http::fake();

        $this->expectUpstreamFailure(fn () => $this->client()->get('orchestrator', '/v1/providers/status'));
        Http::assertNothingSent();
    }

    public function test_requests_are_refused_when_secret_is_placeholder_or_short(): void
    {
        Http::fake();

        foreach (['change-me-run-openssl-rand-hex-32', 'too-short'] as $weakSecret) {
            config(['payflow.internal.laravel_secret' => $weakSecret]);

            $this->expectUpstreamFailure(
                fn () => $this->client()->get('orchestrator', '/v1/providers/status'),
                UpstreamServiceUnavailableException::class,
            );
        }

        Http::assertNothingSent();
    }

    public function test_unauthorized_upstream_answer_is_reported_as_unavailable(): void
    {
        Http::fake(['orchestrator.test/*' => Http::response(['code' => 'UNAUTHORIZED'], 401)]);

        $this->expectUpstreamFailure(
            fn () => $this->client()->get('orchestrator', '/v1/providers/status'),
            UpstreamServiceUnavailableException::class,
        );
    }

    public function test_connection_failure_is_reported_as_unavailable(): void
    {
        Http::fake(fn () => throw new ConnectionException('connection refused'));

        $this->expectUpstreamFailure(
            fn () => $this->client()->get('webhook', '/v1/webhooks/dlq'),
            UpstreamServiceUnavailableException::class,
        );
    }

    public function test_redirects_from_internal_services_are_not_followed(): void
    {
        Http::fake(['webhook.test/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/'])]);

        $response = $this->client()->get('webhook', '/v1/webhooks/dlq');

        $this->assertSame(302, $response['status']);
        Http::assertSentCount(1);
    }

    private function client(): InternalServiceClient
    {
        return app(InternalServiceClient::class);
    }

    private function expectUpstreamFailure(callable $callback): void
    {
        try {
            $callback();
        } catch (UpstreamServiceUnavailableException $e) {
            $this->assertInstanceOf(UpstreamServiceUnavailableException::class, $e);

            return;
        }

        $this->fail('Expected UpstreamServiceUnavailableException to be thrown.');
    }
}
