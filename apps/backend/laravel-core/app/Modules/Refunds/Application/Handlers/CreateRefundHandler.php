<?php

namespace App\Modules\Refunds\Application\Handlers;

use App\Models\Payment;
use App\Models\Refund;
use App\Modules\Ledger\Application\Services\LedgerService;
use App\Modules\Payments\Domain\Enums\PaymentStatus;
use App\Modules\Refunds\Application\Commands\CreateRefundCommand;
use App\Shared\Infrastructure\OutboxService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class CreateRefundHandler
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(CreateRefundCommand $command): array
    {
        return DB::transaction(function () use ($command): array {
            $payment = Payment::query()
                ->where('merchant_id', $command->merchantId)
                ->where('id', $command->paymentId)
                ->lockForUpdate()
                ->first();

            if ($payment === null) {
                throw new RuntimeException('PAYMENT_NOT_FOUND');
            }

            if ($payment->status !== PaymentStatus::CAPTURED->value) {
                throw new RuntimeException('PAYMENT_NOT_CAPTURED');
            }

            $alreadyRefundedMinor = (int) Refund::query()
                ->where('payment_id', $payment->id)
                ->whereIn('status', ['CREATED', 'PROCESSING', 'SUCCEEDED'])
                ->sum('amount_minor');

            if ($alreadyRefundedMinor + $command->amountMinor > $payment->amount_minor) {
                throw new RuntimeException('REFUND_AMOUNT_EXCEEDS_AVAILABLE');
            }

            $now = now();
            $refund = Refund::query()->create([
                'id' => 'rfd_'.Str::lower((string) Str::ulid()),
                'merchant_id' => $command->merchantId,
                'payment_id' => $payment->id,
                'refund_reference' => 'pf_rfd_'.Str::lower(Str::random(14)),
                'amount_minor' => $command->amountMinor,
                'currency' => $payment->currency,
                'status' => 'SUCCEEDED',
                'reason' => $command->reason,
                'processed_at' => $now,
            ]);

            $this->ledger->postRefund($refund);

            $formatted = $this->formatRefund($refund);

            $this->outbox->record(
                merchantId: $command->merchantId,
                eventType: 'refund.succeeded',
                aggregateType: 'refund',
                aggregateId: $refund->id,
                payload: $formatted,
            );

            return $formatted;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function formatRefund(Refund $refund): array
    {
        return [
            'id' => $refund->id,
            'payment_id' => $refund->payment_id,
            'refund_reference' => $refund->refund_reference,
            'amount_minor' => $refund->amount_minor,
            'currency' => $refund->currency,
            'status' => $refund->status,
            'reason' => $refund->reason,
            'processed_at' => $refund->processed_at?->toIso8601String(),
            'created_at' => $refund->created_at?->toIso8601String(),
        ];
    }
}
