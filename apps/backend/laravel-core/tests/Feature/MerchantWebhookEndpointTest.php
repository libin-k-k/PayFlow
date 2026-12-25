<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\MerchantWebhookEndpoint;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

class MerchantWebhookEndpointTest extends TestCase
{
    use RefreshDatabase;

    private int $webhookSyncStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        config([
            'payflow.internal.laravel_secret' => 'core_test_secret_0123456789abcdef0123',
            'payflow.internal.services.webhook' => 'http://webhook.test',
        ]);
        Http::fake(function () {
            return Http::response(['status' => 'ACTIVE'], $this->webhookSyncStatus);
        });
    }

    public function test_merchant_can_register_endpoint_and_secret_is_shown_once(): void
    {
        Passport::actingAs($this->merchantUser('merchant@acme.test'), ['*'], 'api');

        $created = $this->putJson('/api/v1/merchant/webhook-endpoint', [
            'url' => 'https://hooks.acme.test/payflow',
        ])->assertCreated()
            ->assertJsonPath('data.url', 'https://hooks.acme.test/payflow')
            ->assertJsonPath('data.secret_configured', true);

        $secret = $created->json('data.secret');
        $this->assertIsString($secret);
        $this->assertStringStartsWith('whsec_', $secret);

        $shown = $this->getJson('/api/v1/merchant/webhook-endpoint')
            ->assertOk()
            ->assertJsonPath('data.url', 'https://hooks.acme.test/payflow')
            ->assertJsonMissingPath('data.secret');

        $this->assertStringNotContainsString($secret, $shown->getContent());
        $this->assertStringNotContainsString('secret_encrypted', $shown->getContent());
    }

    public function test_merchant_cannot_read_another_merchants_endpoint(): void
    {
        $acme = Merchant::query()->where('code', 'mch_acme_01')->firstOrFail();
        MerchantWebhookEndpoint::query()->create([
            'id' => 'mwe_acme_only',
            'merchant_id' => $acme->id,
            'url' => 'https://hooks.acme.test/payflow',
            'secret_encrypted' => 'encrypted',
            'status' => 'ACTIVE',
        ]);

        Passport::actingAs($this->merchantUser('merchant@nova.test'), ['*'], 'api');

        $this->getJson('/api/v1/merchant/webhook-endpoint')
            ->assertOk()
            ->assertJsonPath('data', null);
    }

    public function test_production_rejects_http_webhook_urls(): void
    {
        Passport::actingAs($this->merchantUser('merchant@acme.test'), ['*'], 'api');
        $this->app->instance('env', 'production');

        try {
            $this->putJson('/api/v1/merchant/webhook-endpoint', [
                'url' => 'http://hooks.acme.test/payflow',
            ])->assertUnprocessable();
        } finally {
            $this->app->instance('env', 'testing');
        }
    }

    public function test_create_rolls_back_when_webhook_engine_sync_fails(): void
    {
        $this->webhookSyncStatus = 503;
        Passport::actingAs($this->merchantUser('merchant@acme.test'), ['*'], 'api');

        $this->putJson('/api/v1/merchant/webhook-endpoint', [
            'url' => 'https://hooks.acme.test/payflow',
        ])
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'WEBHOOK_ENGINE_UNAVAILABLE');

        $this->assertDatabaseCount('merchant_webhook_endpoints', 0);
    }

    public function test_update_restores_previous_url_when_webhook_engine_sync_fails(): void
    {
        Passport::actingAs($this->merchantUser('merchant@acme.test'), ['*'], 'api');
        $this->putJson('/api/v1/merchant/webhook-endpoint', [
            'url' => 'https://hooks.acme.test/payflow',
        ])->assertCreated();

        $this->webhookSyncStatus = 503;

        $this->putJson('/api/v1/merchant/webhook-endpoint', [
            'url' => 'https://hooks.acme.test/updated',
        ])
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'WEBHOOK_ENGINE_UNAVAILABLE');

        $this->getJson('/api/v1/merchant/webhook-endpoint')
            ->assertOk()
            ->assertJsonPath('data.url', 'https://hooks.acme.test/payflow');
    }

    public function test_rotate_restores_previous_secret_when_webhook_engine_sync_fails(): void
    {
        Passport::actingAs($this->merchantUser('merchant@acme.test'), ['*'], 'api');
        $this->putJson('/api/v1/merchant/webhook-endpoint', [
            'url' => 'https://hooks.acme.test/payflow',
        ])->assertCreated();

        $endpoint = MerchantWebhookEndpoint::query()->firstOrFail();
        $previousSecret = $endpoint->secret_encrypted;

        $this->webhookSyncStatus = 503;

        $this->postJson('/api/v1/merchant/webhook-endpoint/rotate-secret')
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'WEBHOOK_ENGINE_UNAVAILABLE');

        $this->assertSame($previousSecret, $endpoint->fresh()->secret_encrypted);
    }

    private function merchantUser(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }
}
