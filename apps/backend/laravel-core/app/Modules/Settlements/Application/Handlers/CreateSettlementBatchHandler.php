<?php

namespace App\Modules\Settlements\Application\Handlers;

use App\Models\LedgerTransaction;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Settlement;
use App\Models\SettlementItem;
use App\Modules\Ledger\Application\Services\LedgerService;
use App\Modules\Payments\Domain\Enums\PaymentStatus;
use App\Shared\Infrastructure\OutboxService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class CreateSettlementBatchHandler
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(string $merchantId, string $currency): array
    {
        return DB::transaction(function () use ($merchantId, $currency): array {
            $eligiblePayments = Payment::query()
                ->where('merchant_id', $merchantId)
                ->where('status', PaymentStatus::CAPTURED->value)
                ->where('currency', strtoupper($currency))
                ->whereNotExists(function ($query): void {
                    $query->select(DB::raw(1))
                        ->from('settlement_items')
                        ->whereColumn('settlement_items.payment_id', 'payments.id');
                })
                ->lockForUpdate()
                ->get();

            if ($eligiblePayments->isEmpty()) {
                throw new RuntimeException('NO_ELIGIBLE_PAYMENTS');
            }

            $grossTotal = 0;
            $feeTotal = 0;
            $netTotal = 0;
            $itemRows = [];

            foreach ($eligiblePayments as $payment) {
                $hasCaptureJournal = LedgerTransaction::query()
                    ->where('idempotency_key', 'capture:'.$payment->id)
                    ->exists();

                if (! $hasCaptureJournal) {
                    throw new RuntimeException('CAPTURE_LEDGER_MISSING');
                }

                $refundedMinor = (int) Refund::query()
                    ->where('payment_id', $payment->id)
                    ->where('status', 'SUCCEEDED')
                    ->sum('amount_minor');

                $itemNet = max(0, $payment->amount_minor - $payment->fee_minor - $refundedMinor);

                $grossTotal += $payment->amount_minor;
                $feeTotal += $payment->fee_minor;
                $netTotal += $itemNet;

                $itemRows[] = [
                    'payment_id' => $payment->id,
                    'gross_amount_minor' => $payment->amount_minor,
                    'fee_amount_minor' => $payment->fee_minor,
                    'refunded_amount_minor' => $refundedMinor,
                    'net_amount_minor' => $itemNet,
                ];
            }

            $now = now();
            $settlement = Settlement::query()->create([
                'id' => 'stl_'.Str::lower((string) Str::ulid()),
                'merchant_id' => $merchantId,
                'batch_reference' => 'pf_stl_'.Str::lower(Str::random(12)),
                'gross_amount_minor' => $grossTotal,
                'fee_amount_minor' => $feeTotal,
                'net_amount_minor' => $netTotal,
                'currency' => strtoupper($currency),
                'status' => 'SETTLED',
                'payout_reference' => 'pf_payout_'.Str::lower(Str::random(12)),
                'settled_at' => $now,
            ]);

            foreach ($itemRows as $row) {
                SettlementItem::query()->create([
                    'id' => 'sti_'.Str::lower((string) Str::ulid()),
                    'settlement_id' => $settlement->id,
                    'merchant_id' => $merchantId,
                    'payment_id' => $row['payment_id'],
                    'gross_amount_minor' => $row['gross_amount_minor'],
                    'fee_amount_minor' => $row['fee_amount_minor'],
                    'refunded_amount_minor' => $row['refunded_amount_minor'],
                    'net_amount_minor' => $row['net_amount_minor'],
                    'created_at' => $now,
                ]);
            }

            if ($settlement->net_amount_minor > 0) {
                $this->ledger->postSettlementPayout($settlement);
            }

            $formatted = [
                'id' => $settlement->id,
                'batch_reference' => $settlement->batch_reference,
                'gross_amount_minor' => $settlement->gross_amount_minor,
                'fee_amount_minor' => $settlement->fee_amount_minor,
                'net_amount_minor' => $settlement->net_amount_minor,
                'currency' => $settlement->currency,
                'status' => $settlement->status,
                'payout_reference' => $settlement->payout_reference,
                'items_count' => count($itemRows),
                'settled_at' => $settlement->settled_at?->toIso8601String(),
                'created_at' => $settlement->created_at?->toIso8601String(),
            ];

            $this->outbox->record(
                merchantId: $merchantId,
                eventType: 'settlement.settled',
                aggregateType: 'settlement',
                aggregateId: $settlement->id,
                payload: $formatted,
            );

            return $formatted;
        });
    }
}
