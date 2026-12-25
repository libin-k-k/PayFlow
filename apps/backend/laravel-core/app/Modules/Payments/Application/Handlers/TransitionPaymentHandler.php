<?php

namespace App\Modules\Payments\Application\Handlers;

use App\Models\Payment;
use App\Models\PaymentStatusHistory;
use App\Modules\Ledger\Application\Services\LedgerService;
use App\Modules\Payments\Application\Commands\TransitionPaymentCommand;
use App\Modules\Payments\Domain\Enums\PaymentStatus;
use App\Modules\Payments\Domain\PaymentStateMachine;
use App\Shared\Infrastructure\OutboxService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class TransitionPaymentHandler
{
    public function __construct(
        private readonly PaymentStateMachine $stateMachine,
        private readonly CreatePaymentHandler $formatter,
        private readonly LedgerService $ledger,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(TransitionPaymentCommand $command): array
    {
        return DB::transaction(function () use ($command): array {
            $payment = Payment::query()
                ->with('order:id,merchant_order_id')
                ->where('merchant_id', $command->merchantId)
                ->where('id', $command->paymentId)
                ->lockForUpdate()
                ->first();

            if ($payment === null) {
                throw new RuntimeException('PAYMENT_NOT_FOUND');
            }

            $fromStatus = PaymentStatus::from($payment->status);
            $this->stateMachine->assertCanTransition($fromStatus, $command->toStatus);

            $updates = [
                'status' => $command->toStatus->value,
            ];

            if ($command->providerReference !== null && $command->providerReference !== '') {
                $updates['provider_reference'] = $command->providerReference;
            }

            if ($command->toStatus === PaymentStatus::CAPTURED && $payment->captured_at === null) {
                $updates['captured_at'] = now();
            }

            $payment->forceFill($updates)->save();

            PaymentStatusHistory::query()->create([
                'id' => 'psh_'.Str::lower((string) Str::ulid()),
                'payment_id' => $payment->id,
                'merchant_id' => $command->merchantId,
                'from_status' => $fromStatus->value,
                'to_status' => $command->toStatus->value,
                'reason' => $command->reason,
                'created_at' => now(),
            ]);

            if ($command->toStatus === PaymentStatus::CAPTURED) {
                $this->ledger->postPaymentCapture($payment);
            }

            $formatted = $this->formatter->formatPayment($payment);

            $this->outbox->record(
                merchantId: $command->merchantId,
                eventType: 'payment.'.strtolower($command->toStatus->value),
                aggregateType: 'payment',
                aggregateId: $payment->id,
                payload: $formatted,
            );

            return $formatted;
        });
    }
}
