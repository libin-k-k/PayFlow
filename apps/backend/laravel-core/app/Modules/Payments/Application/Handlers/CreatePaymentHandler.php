<?php

namespace App\Modules\Payments\Application\Handlers;

use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentStatusHistory;
use App\Modules\Payments\Application\Commands\CreatePaymentCommand;
use App\Modules\Payments\Application\DTOs\CreatePaymentResult;
use App\Modules\Payments\Domain\Enums\PaymentStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class CreatePaymentHandler
{
    public function handle(CreatePaymentCommand $command): CreatePaymentResult
    {
        $requestHash = hash('sha256', json_encode([
            'order_id' => $command->orderId,
            'payment_method' => strtoupper($command->paymentMethod),
            'provider_name' => strtolower($command->providerName),
        ], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($command, $requestHash): CreatePaymentResult {
            $existingKey = IdempotencyKey::query()
                ->where('merchant_id', $command->merchantId)
                ->where('idempotency_key', $command->idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existingKey !== null) {
                if (! hash_equals($existingKey->request_hash, $requestHash)) {
                    throw new RuntimeException('IDEMPOTENCY_CONFLICT');
                }

                return new CreatePaymentResult(
                    data: $existingKey->response_body,
                    httpStatus: $existingKey->response_status,
                    replayed: true,
                );
            }

            $order = Order::query()
                ->where('merchant_id', $command->merchantId)
                ->where('id', $command->orderId)
                ->first();

            if ($order === null) {
                throw new RuntimeException('ORDER_NOT_FOUND');
            }

            $paymentId = 'pay_'.Str::lower((string) Str::ulid());
            $payment = Payment::query()->create([
                'id' => $paymentId,
                'merchant_id' => $command->merchantId,
                'order_id' => $order->id,
                'payment_reference' => 'pf_pay_'.Str::lower(Str::random(14)),
                'amount_minor' => $order->amount_minor,
                'fee_minor' => 0,
                'currency' => $order->currency,
                'status' => PaymentStatus::CREATED->value,
                'payment_method' => strtoupper($command->paymentMethod),
                'provider_name' => strtolower($command->providerName),
            ]);

            PaymentStatusHistory::query()->create([
                'id' => 'psh_'.Str::lower((string) Str::ulid()),
                'payment_id' => $payment->id,
                'merchant_id' => $command->merchantId,
                'from_status' => null,
                'to_status' => PaymentStatus::CREATED->value,
                'reason' => 'Payment created',
                'created_at' => now(),
            ]);

            $payload = $this->formatPayment($payment, $order);

            IdempotencyKey::query()->create([
                'id' => 'idk_'.Str::lower((string) Str::ulid()),
                'merchant_id' => $command->merchantId,
                'idempotency_key' => $command->idempotencyKey,
                'request_hash' => $requestHash,
                'resource_type' => 'payment',
                'resource_id' => $payment->id,
                'response_status' => 201,
                'response_body' => $payload,
                'expires_at' => now()->addHours(24),
            ]);

            return new CreatePaymentResult(
                data: $payload,
                httpStatus: 201,
                replayed: false,
            );
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function formatPayment(Payment $payment, ?Order $order = null): array
    {
        $resolvedOrder = $order ?? $payment->order;

        return [
            'id' => $payment->id,
            'payment_reference' => $payment->payment_reference,
            'order_id' => $payment->order_id,
            'merchant_order_id' => $resolvedOrder?->merchant_order_id,
            'amount_minor' => $payment->amount_minor,
            'fee_minor' => $payment->fee_minor,
            'currency' => $payment->currency,
            'status' => $payment->status,
            'payment_method' => $payment->payment_method,
            'provider_name' => $payment->provider_name,
            'provider_reference' => $payment->provider_reference,
            'captured_at' => $payment->captured_at?->toIso8601String(),
            'created_at' => $payment->created_at?->toIso8601String(),
        ];
    }
}
