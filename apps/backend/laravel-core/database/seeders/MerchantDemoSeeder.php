<?php

namespace Database\Seeders;

use App\Models\ApiKey;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Settlement;
use App\Models\User;
use App\Modules\Ledger\Application\Services\LedgerService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class MerchantDemoSeeder extends Seeder
{
    public function run(): void
    {
        $acme = Merchant::query()->updateOrCreate(
            ['code' => 'mch_acme_01'],
            [
                'id' => 'mch_01jpayflowacme0000000001',
                'business_name' => 'Acme Commerce Pvt Ltd',
                'legal_name' => 'Acme Commerce Private Limited',
                'email' => 'finance@acme.test',
                'status' => 'ACTIVE',
                'kyc_status' => 'VERIFIED',
                'currency' => 'INR',
                'settlement_cycle' => 'T+1',
            ],
        );

        $nova = Merchant::query()->updateOrCreate(
            ['code' => 'mch_nova_02'],
            [
                'id' => 'mch_01jpayflownova0000000002',
                'business_name' => 'Nova Digital Retail',
                'legal_name' => 'Nova Digital Retail LLP',
                'email' => 'ops@nova.test',
                'status' => 'ACTIVE',
                'kyc_status' => 'VERIFIED',
                'currency' => 'INR',
                'settlement_cycle' => 'T+2',
            ],
        );

        $acmeUser = User::query()->updateOrCreate(
            ['email' => 'merchant@acme.test'],
            [
                'name' => 'Ananya Menon',
                'password' => Hash::make('PayFlow@2026'),
                'email_verified_at' => now(),
            ],
        );

        $novaUser = User::query()->updateOrCreate(
            ['email' => 'merchant@nova.test'],
            [
                'name' => 'Karthik Subramanian',
                'password' => Hash::make('PayFlow@2026'),
                'email_verified_at' => now(),
            ],
        );

        $acme->users()->syncWithoutDetaching([$acmeUser->id => ['role' => 'owner']]);
        $nova->users()->syncWithoutDetaching([$novaUser->id => ['role' => 'owner']]);

        if (Role::query()->where('name', 'merchant_owner')->where('guard_name', 'api')->exists()) {
            $acmeUser->syncRoles(['merchant_owner']);
            $novaUser->syncRoles(['merchant_owner']);
        }

        $this->seedApiKeys($acme, $nova);
        $this->seedAcmeFinancials($acme);
        $this->seedNovaFinancials($nova);
        $this->seedLedgerPostings();
    }

    private function seedLedgerPostings(): void
    {
        $ledger = app(LedgerService::class);

        Payment::query()
            ->where('status', 'CAPTURED')
            ->orderBy('id')
            ->each(function (Payment $payment) use ($ledger): void {
                $ledger->postPaymentCapture($payment);
            });

        $novaSettlement = Settlement::query()->find('stl_01jpayflownova0000000001');
        if ($novaSettlement !== null && $novaSettlement->status === 'SETTLED' && $novaSettlement->net_amount_minor > 0) {
            $ledger->postSettlementPayout($novaSettlement);
        }
    }

    private function seedApiKeys(Merchant $acme, Merchant $nova): void
    {
        $keys = [
            [
                'id' => 'key_01jpayflowacme0000000001',
                'merchant_id' => $acme->id,
                'name' => 'Checkout Backend (Test)',
                'mode' => 'test',
                'key_prefix' => 'pf_test_acme_9a1f',
                'key_hash' => hash('sha256', 'seed-acme-test-key-01'),
                'status' => 'ACTIVE',
                'last_used_at' => now()->subMinutes(14),
                'revoked_at' => null,
            ],
            [
                'id' => 'key_01jpayflowacme0000000002',
                'merchant_id' => $acme->id,
                'name' => 'Production Billing API',
                'mode' => 'live',
                'key_prefix' => 'pf_live_acme_4c8e',
                'key_hash' => hash('sha256', 'seed-acme-live-key-02'),
                'status' => 'ACTIVE',
                'last_used_at' => now()->subHours(2),
                'revoked_at' => null,
            ],
            [
                'id' => 'key_01jpayflowacme0000000003',
                'merchant_id' => $acme->id,
                'name' => 'Legacy Mobile App Key',
                'mode' => 'test',
                'key_prefix' => 'pf_test_acme_1d0b',
                'key_hash' => hash('sha256', 'seed-acme-revoked-key-03'),
                'status' => 'REVOKED',
                'last_used_at' => now()->subDays(12),
                'revoked_at' => now()->subDays(10),
            ],
            [
                'id' => 'key_01jpayflownova0000000001',
                'merchant_id' => $nova->id,
                'name' => 'Nova Storefront API',
                'mode' => 'test',
                'key_prefix' => 'pf_test_nova_7b2c',
                'key_hash' => hash('sha256', 'seed-nova-test-key-01'),
                'status' => 'ACTIVE',
                'last_used_at' => now()->subHours(1),
                'revoked_at' => null,
            ],
        ];

        foreach ($keys as $key) {
            ApiKey::query()->updateOrCreate(['id' => $key['id']], $key);
        }
    }

    private function seedAcmeFinancials(Merchant $acme): void
    {
        $records = [
            [
                'order_id' => 'ord_01jpayflowacme0000000001',
                'merchant_order_id' => 'ACME-ORD-1001',
                'amount_minor' => 249900,
                'fee_minor' => 4998,
                'order_status' => 'PAID',
                'payment_id' => 'pay_01jpayflowacme0000000001',
                'payment_reference' => 'pf_pay_acme_1001',
                'payment_status' => 'CAPTURED',
                'payment_method' => 'UPI',
                'provider_name' => 'sim_upi_gateway',
                'provider_reference' => 'prov_upi_8841201',
                'customer_email' => 'rohit.sharma@example.test',
                'description' => 'Annual Pro Plan Subscription',
                'hours_ago' => 2,
            ],
            [
                'order_id' => 'ord_01jpayflowacme0000000002',
                'merchant_order_id' => 'ACME-ORD-1002',
                'amount_minor' => 129500,
                'fee_minor' => 2590,
                'order_status' => 'PAID',
                'payment_id' => 'pay_01jpayflowacme0000000002',
                'payment_reference' => 'pf_pay_acme_1002',
                'payment_status' => 'CAPTURED',
                'payment_method' => 'CARD',
                'provider_name' => 'sim_card_processor',
                'provider_reference' => 'prov_card_7741202',
                'customer_email' => 'priya.nair@example.test',
                'description' => 'Smart Home Hub Bundle',
                'hours_ago' => 5,
            ],
            [
                'order_id' => 'ord_01jpayflowacme0000000003',
                'merchant_order_id' => 'ACME-ORD-1003',
                'amount_minor' => 89900,
                'fee_minor' => 1798,
                'order_status' => 'AUTHORIZED',
                'payment_id' => 'pay_01jpayflowacme0000000003',
                'payment_reference' => 'pf_pay_acme_1003',
                'payment_status' => 'AUTHORIZED',
                'payment_method' => 'CARD',
                'provider_name' => 'sim_card_processor',
                'provider_reference' => 'prov_card_7741203',
                'customer_email' => 'vikram.rao@example.test',
                'description' => 'Mechanical Keyboard Order',
                'hours_ago' => 7,
            ],
            [
                'order_id' => 'ord_01jpayflowacme0000000004',
                'merchant_order_id' => 'ACME-ORD-1004',
                'amount_minor' => 54900,
                'fee_minor' => 0,
                'order_status' => 'PENDING',
                'payment_id' => 'pay_01jpayflowacme0000000004',
                'payment_reference' => 'pf_pay_acme_1004',
                'payment_status' => 'PENDING',
                'payment_method' => 'NETBANKING',
                'provider_name' => 'sim_netbank_switch',
                'provider_reference' => 'prov_nb_6641204',
                'customer_email' => 'deepa.k@example.test',
                'description' => 'Cloud Storage Add-on',
                'hours_ago' => 9,
            ],
            [
                'order_id' => 'ord_01jpayflowacme0000000005',
                'merchant_order_id' => 'ACME-ORD-1005',
                'amount_minor' => 350000,
                'fee_minor' => 7000,
                'order_status' => 'PAID',
                'payment_id' => 'pay_01jpayflowacme0000000005',
                'payment_reference' => 'pf_pay_acme_1005',
                'payment_status' => 'CAPTURED',
                'payment_method' => 'UPI',
                'provider_name' => 'sim_upi_gateway',
                'provider_reference' => 'prov_upi_8841205',
                'customer_email' => 'arjun.verma@example.test',
                'description' => 'Enterprise Seat Pack (10 users)',
                'hours_ago' => 14,
            ],
            [
                'order_id' => 'ord_01jpayflowacme0000000006',
                'merchant_order_id' => 'ACME-ORD-1006',
                'amount_minor' => 42000,
                'fee_minor' => 0,
                'order_status' => 'FAILED',
                'payment_id' => 'pay_01jpayflowacme0000000006',
                'payment_reference' => 'pf_pay_acme_1006',
                'payment_status' => 'FAILED',
                'payment_method' => 'CARD',
                'provider_name' => 'sim_card_processor',
                'provider_reference' => 'prov_card_7741206',
                'customer_email' => 'meera.iyer@example.test',
                'description' => 'Monthly Starter Plan',
                'hours_ago' => 20,
            ],
        ];

        foreach ($records as $row) {
            $timestamp = now()->subHours($row['hours_ago']);

            Order::query()->updateOrCreate(
                ['id' => $row['order_id']],
                [
                    'merchant_id' => $acme->id,
                    'merchant_order_id' => $row['merchant_order_id'],
                    'amount_minor' => $row['amount_minor'],
                    'currency' => 'INR',
                    'status' => $row['order_status'],
                    'customer_email' => $row['customer_email'],
                    'description' => $row['description'],
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ],
            );

            Payment::query()->updateOrCreate(
                ['id' => $row['payment_id']],
                [
                    'merchant_id' => $acme->id,
                    'order_id' => $row['order_id'],
                    'payment_reference' => $row['payment_reference'],
                    'amount_minor' => $row['amount_minor'],
                    'fee_minor' => $row['fee_minor'],
                    'currency' => 'INR',
                    'status' => $row['payment_status'],
                    'payment_method' => $row['payment_method'],
                    'provider_name' => $row['provider_name'],
                    'provider_reference' => $row['provider_reference'],
                    'captured_at' => $row['payment_status'] === 'CAPTURED' ? $timestamp : null,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ],
            );
        }

        $settlements = [
            [
                'id' => 'stl_01jpayflowacme0000000001',
                'merchant_id' => $acme->id,
                'batch_reference' => 'STL-ACME-20261224',
                'gross_amount_minor' => 729400,
                'fee_amount_minor' => 14588,
                'net_amount_minor' => 714812,
                'currency' => 'INR',
                'status' => 'PENDING',
                'payout_reference' => null,
                'settled_at' => null,
                'created_at' => now()->subHours(4),
                'updated_at' => now()->subHours(4),
            ],
            [
                'id' => 'stl_01jpayflowacme0000000002',
                'merchant_id' => $acme->id,
                'batch_reference' => 'STL-ACME-20261223',
                'gross_amount_minor' => 1185000,
                'fee_amount_minor' => 23700,
                'net_amount_minor' => 1161300,
                'currency' => 'INR',
                'status' => 'SETTLED',
                'payout_reference' => 'UTR20261223009812',
                'settled_at' => now()->subDay(),
                'created_at' => now()->subDays(2),
                'updated_at' => now()->subDay(),
            ],
        ];

        foreach ($settlements as $settlement) {
            Settlement::query()->updateOrCreate(['id' => $settlement['id']], $settlement);
        }
    }

    private function seedNovaFinancials(Merchant $nova): void
    {
        $timestamp = now()->subHours(3);

        Order::query()->updateOrCreate(
            ['id' => 'ord_01jpayflownova0000000001'],
            [
                'merchant_id' => $nova->id,
                'merchant_order_id' => 'NOVA-ORD-5001',
                'amount_minor' => 199900,
                'currency' => 'INR',
                'status' => 'PAID',
                'customer_email' => 'sanjay.m@example.test',
                'description' => 'Wireless Noise-Cancelling Headphones',
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
        );

        Payment::query()->updateOrCreate(
            ['id' => 'pay_01jpayflownova0000000001'],
            [
                'merchant_id' => $nova->id,
                'order_id' => 'ord_01jpayflownova0000000001',
                'payment_reference' => 'pf_pay_nova_5001',
                'amount_minor' => 199900,
                'fee_minor' => 3998,
                'currency' => 'INR',
                'status' => 'CAPTURED',
                'payment_method' => 'UPI',
                'provider_name' => 'sim_upi_gateway',
                'provider_reference' => 'prov_upi_995001',
                'captured_at' => $timestamp,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
        );

        Settlement::query()->updateOrCreate(
            ['id' => 'stl_01jpayflownova0000000001'],
            [
                'merchant_id' => $nova->id,
                'batch_reference' => 'STL-NOVA-20261224',
                'gross_amount_minor' => 199900,
                'fee_amount_minor' => 3998,
                'net_amount_minor' => 195902,
                'currency' => 'INR',
                'status' => 'SETTLED',
                'payout_reference' => 'UTR20261224004411',
                'settled_at' => now()->subHours(1),
                'created_at' => now()->subHours(6),
                'updated_at' => now()->subHours(1),
            ],
        );
    }
}
