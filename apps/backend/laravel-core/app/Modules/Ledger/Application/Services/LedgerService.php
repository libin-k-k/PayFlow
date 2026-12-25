<?php

namespace App\Modules\Ledger\Application\Services;

use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Settlement;
use App\Modules\Ledger\Domain\Exceptions\UnbalancedLedgerTransactionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class LedgerService
{
    public const DEFAULT_PLATFORM_FEE_BPS = 150; // 1.50%

    /**
     * @param  list<array{account_id: string, direction: 'DEBIT'|'CREDIT', amount_minor: int}>  $lines
     */
    public function postJournal(
        string $merchantId,
        string $referenceType,
        string $referenceId,
        string $idempotencyKey,
        string $currency,
        string $description,
        array $lines,
    ): LedgerTransaction {
        $debitTotal = 0;
        $creditTotal = 0;

        foreach ($lines as $line) {
            if ($line['amount_minor'] <= 0) {
                throw new InvalidArgumentException('Ledger entry amount_minor must be a positive integer.');
            }
            if ($line['direction'] === 'DEBIT') {
                $debitTotal += $line['amount_minor'];
            } elseif ($line['direction'] === 'CREDIT') {
                $creditTotal += $line['amount_minor'];
            } else {
                throw new InvalidArgumentException('Ledger entry direction must be DEBIT or CREDIT.');
            }
        }

        if ($debitTotal !== $creditTotal || $debitTotal === 0) {
            throw new UnbalancedLedgerTransactionException($debitTotal, $creditTotal);
        }

        return DB::transaction(function () use (
            $merchantId,
            $referenceType,
            $referenceId,
            $idempotencyKey,
            $currency,
            $description,
            $lines,
        ): LedgerTransaction {
            $existing = LedgerTransaction::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $now = now();
            $transaction = LedgerTransaction::query()->create([
                'id' => 'ltx_'.Str::lower((string) Str::ulid()),
                'merchant_id' => $merchantId,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'idempotency_key' => $idempotencyKey,
                'description' => $description,
                'currency' => strtoupper($currency),
                'posted_at' => $now,
                'created_at' => $now,
            ]);

            foreach ($lines as $line) {
                LedgerEntry::query()->create([
                    'id' => 'len_'.Str::lower((string) Str::ulid()),
                    'ledger_transaction_id' => $transaction->id,
                    'ledger_account_id' => $line['account_id'],
                    'merchant_id' => $merchantId,
                    'direction' => $line['direction'],
                    'amount_minor' => $line['amount_minor'],
                    'currency' => strtoupper($currency),
                    'created_at' => $now,
                ]);
            }

            return $transaction;
        });
    }

    public function postPaymentCapture(Payment $payment, int $feeBps = self::DEFAULT_PLATFORM_FEE_BPS): LedgerTransaction
    {
        $feeMinor = $payment->fee_minor > 0
            ? $payment->fee_minor
            : intdiv($payment->amount_minor * $feeBps, 10000);

        if ($payment->fee_minor !== $feeMinor) {
            $payment->forceFill(['fee_minor' => $feeMinor])->save();
        }

        $merchantNetMinor = $payment->amount_minor - $feeMinor;

        $clearingAccount = $this->ensureAccount(null, 'PROVIDER_CLEARING', 'Provider Clearing', 'ASSET', $payment->currency);
        $payableAccount = $this->ensureAccount($payment->merchant_id, 'MERCHANT_PAYABLE', 'Merchant Payable', 'LIABILITY', $payment->currency);
        $feeAccount = $this->ensureAccount(null, 'PLATFORM_FEE_REVENUE', 'Platform Fee Revenue', 'REVENUE', $payment->currency);

        $lines = [
            ['account_id' => $clearingAccount->id, 'direction' => 'DEBIT', 'amount_minor' => $payment->amount_minor],
            ['account_id' => $payableAccount->id, 'direction' => 'CREDIT', 'amount_minor' => $merchantNetMinor],
        ];

        if ($feeMinor > 0) {
            $lines[] = ['account_id' => $feeAccount->id, 'direction' => 'CREDIT', 'amount_minor' => $feeMinor];
        }

        return $this->postJournal(
            merchantId: $payment->merchant_id,
            referenceType: 'PAYMENT_CAPTURE',
            referenceId: $payment->id,
            idempotencyKey: 'capture:'.$payment->id,
            currency: $payment->currency,
            description: sprintf('Capture posting for payment %s', $payment->payment_reference),
            lines: $lines,
        );
    }

    public function postRefund(Refund $refund): LedgerTransaction
    {
        $clearingAccount = $this->ensureAccount(null, 'PROVIDER_CLEARING', 'Provider Clearing', 'ASSET', $refund->currency);
        $payableAccount = $this->ensureAccount($refund->merchant_id, 'MERCHANT_PAYABLE', 'Merchant Payable', 'LIABILITY', $refund->currency);

        return $this->postJournal(
            merchantId: $refund->merchant_id,
            referenceType: 'REFUND',
            referenceId: $refund->id,
            idempotencyKey: 'refund:'.$refund->id,
            currency: $refund->currency,
            description: sprintf('Refund reversal for %s', $refund->refund_reference),
            lines: [
                ['account_id' => $payableAccount->id, 'direction' => 'DEBIT', 'amount_minor' => $refund->amount_minor],
                ['account_id' => $clearingAccount->id, 'direction' => 'CREDIT', 'amount_minor' => $refund->amount_minor],
            ],
        );
    }

    public function postSettlementPayout(Settlement $settlement): LedgerTransaction
    {
        $payableAccount = $this->ensureAccount($settlement->merchant_id, 'MERCHANT_PAYABLE', 'Merchant Payable', 'LIABILITY', $settlement->currency);
        $payoutAccount = $this->ensureAccount(null, 'SETTLEMENT_CLEARING', 'Settlement Payout Clearing', 'ASSET', $settlement->currency);

        return $this->postJournal(
            merchantId: $settlement->merchant_id,
            referenceType: 'SETTLEMENT_PAYOUT',
            referenceId: $settlement->id,
            idempotencyKey: 'settlement:'.$settlement->id,
            currency: $settlement->currency,
            description: sprintf('Settlement payout for batch %s', $settlement->batch_reference),
            lines: [
                ['account_id' => $payableAccount->id, 'direction' => 'DEBIT', 'amount_minor' => $settlement->net_amount_minor],
                ['account_id' => $payoutAccount->id, 'direction' => 'CREDIT', 'amount_minor' => $settlement->net_amount_minor],
            ],
        );
    }

    /**
     * Recompute merchant payable balance directly from immutable ledger_entries.
     *
     * @return array{currency: string, credits_minor: int, debits_minor: int, available_balance_minor: int}
     */
    public function merchantBalance(string $merchantId, string $currency): array
    {
        $upperCurrency = strtoupper($currency);
        $account = LedgerAccount::query()
            ->where('scope_key', $merchantId)
            ->where('code', 'MERCHANT_PAYABLE')
            ->where('currency', $upperCurrency)
            ->first();

        if ($account === null) {
            return [
                'currency' => $upperCurrency,
                'credits_minor' => 0,
                'debits_minor' => 0,
                'available_balance_minor' => 0,
            ];
        }

        $credits = (int) LedgerEntry::query()
            ->where('ledger_account_id', $account->id)
            ->where('direction', 'CREDIT')
            ->sum('amount_minor');

        $debits = (int) LedgerEntry::query()
            ->where('ledger_account_id', $account->id)
            ->where('direction', 'DEBIT')
            ->sum('amount_minor');

        return [
            'currency' => $upperCurrency,
            'credits_minor' => $credits,
            'debits_minor' => $debits,
            'available_balance_minor' => $credits - $debits,
        ];
    }

    private function ensureAccount(
        ?string $merchantId,
        string $code,
        string $name,
        string $accountType,
        string $currency,
    ): LedgerAccount {
        $scopeKey = $merchantId ?? 'PLATFORM';
        $upperCurrency = strtoupper($currency);

        return LedgerAccount::query()->firstOrCreate(
            [
                'scope_key' => $scopeKey,
                'code' => $code,
                'currency' => $upperCurrency,
            ],
            [
                'id' => 'lac_'.Str::lower((string) Str::ulid()),
                'merchant_id' => $merchantId,
                'name' => $name,
                'account_type' => $accountType,
            ],
        );
    }
}
