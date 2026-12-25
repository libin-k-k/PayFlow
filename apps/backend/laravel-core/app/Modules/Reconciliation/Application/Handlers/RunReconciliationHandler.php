<?php

namespace App\Modules\Reconciliation\Application\Handlers;

use App\Models\Payment;
use App\Models\ReconciliationRun;
use Illuminate\Support\Str;

final class RunReconciliationHandler
{
    /**
     * @param  list<array{provider_reference: string, amount_minor: int, status: string}>  $providerRecords
     * @return array<string, mixed>
     */
    public function handle(string $merchantId, string $providerName, array $providerRecords): array
    {
        $normalizedProvider = strtolower(trim($providerName));

        $payflowPayments = Payment::query()
            ->where('merchant_id', $merchantId)
            ->where('provider_name', $normalizedProvider)
            ->whereNotNull('provider_reference')
            ->get()
            ->keyBy('provider_reference');

        $seenReferences = [];
        $matched = 0;
        $mismatched = 0;
        $missingInPayflow = 0;
        $missingInProvider = 0;
        $discrepancies = [];

        foreach ($providerRecords as $record) {
            $ref = (string) $record['provider_reference'];
            $seenReferences[$ref] = true;

            /** @var Payment|null $payment */
            $payment = $payflowPayments->get($ref);
            if ($payment === null) {
                $missingInPayflow++;
                $discrepancies[] = [
                    'type' => 'MISSING_IN_PAYFLOW',
                    'provider_reference' => $ref,
                    'provider_amount_minor' => (int) $record['amount_minor'],
                    'provider_status' => strtoupper((string) $record['status']),
                ];

                continue;
            }

            $providerStatus = strtoupper((string) $record['status']);
            $providerAmount = (int) $record['amount_minor'];

            if ($payment->amount_minor !== $providerAmount) {
                $mismatched++;
                $discrepancies[] = [
                    'type' => 'AMOUNT_MISMATCH',
                    'payment_id' => $payment->id,
                    'provider_reference' => $ref,
                    'payflow_amount_minor' => $payment->amount_minor,
                    'provider_amount_minor' => $providerAmount,
                ];
            } elseif (strtoupper($payment->status) !== $providerStatus) {
                $mismatched++;
                $discrepancies[] = [
                    'type' => 'STATUS_MISMATCH',
                    'payment_id' => $payment->id,
                    'provider_reference' => $ref,
                    'payflow_status' => $payment->status,
                    'provider_status' => $providerStatus,
                ];
            } else {
                $matched++;
            }
        }

        foreach ($payflowPayments as $ref => $payment) {
            if (! isset($seenReferences[$ref])) {
                $missingInProvider++;
                $discrepancies[] = [
                    'type' => 'MISSING_IN_PROVIDER',
                    'payment_id' => $payment->id,
                    'provider_reference' => $ref,
                    'payflow_amount_minor' => $payment->amount_minor,
                    'payflow_status' => $payment->status,
                ];
            }
        }

        $status = count($discrepancies) === 0 ? 'MATCHED' : 'DISCREPANCIES_FOUND';

        $run = ReconciliationRun::query()->create([
            'id' => 'rec_'.Str::lower((string) Str::ulid()),
            'merchant_id' => $merchantId,
            'provider_name' => $normalizedProvider,
            'matched_count' => $matched,
            'mismatched_count' => $mismatched,
            'missing_in_provider_count' => $missingInProvider,
            'missing_in_payflow_count' => $missingInPayflow,
            'discrepancies' => $discrepancies,
            'status' => $status,
            'executed_at' => now(),
        ]);

        return $this->formatRun($run);
    }

    /**
     * @return array<string, mixed>
     */
    public function formatRun(ReconciliationRun $run): array
    {
        return [
            'id' => $run->id,
            'provider_name' => $run->provider_name,
            'matched_count' => $run->matched_count,
            'mismatched_count' => $run->mismatched_count,
            'missing_in_provider_count' => $run->missing_in_provider_count,
            'missing_in_payflow_count' => $run->missing_in_payflow_count,
            'discrepancies' => $run->discrepancies,
            'status' => $run->status,
            'executed_at' => $run->executed_at?->toIso8601String(),
        ];
    }
}
