<?php

namespace Tests\Feature;

use App\Models\Payment;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DisputesAndAuditApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_dispute_lifecycle_records_audit_logs_and_outbox_events(): void
    {
        $this->seed(DatabaseSeeder::class);

        $token = (string) $this->postJson('/api/v1/auth/login', [
            'email' => 'merchant@acme.test',
            'password' => 'PayFlow@2026',
        ])->assertOk()->json('data.token');

        $capturedPayment = Payment::query()
            ->whereHas('merchant', fn ($q) => $q->where('code', 'mch_acme_01'))
            ->where('status', 'CAPTURED')
            ->firstOrFail();

        $created = $this->withToken($token)
            ->postJson('/api/v1/merchant/disputes', [
                'payment_id' => $capturedPayment->id,
                'reason' => 'Customer reported unauthorized charge',
                'evidence_notes' => 'Invoice and delivery proof attached.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'OPEN');

        $disputeId = (string) $created->json('data.id');

        $this->withToken($token)
            ->postJson("/api/v1/merchant/disputes/{$disputeId}/resolve", [
                'status' => 'WON',
                'evidence_notes' => 'Issuer accepted delivery proof.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'WON');

        $this->withToken($token)
            ->getJson('/api/v1/merchant/audit-logs')
            ->assertOk()
            ->assertJsonCount(2, 'data.items');

        $this->assertDatabaseHas('outbox_events', [
            'event_type' => 'dispute.won',
            'aggregate_type' => 'dispute',
            'aggregate_id' => $disputeId,
        ]);
    }
}
