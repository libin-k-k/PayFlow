<?php

namespace App\Modules\Orders\Application\Handlers;

use App\Models\Order;
use App\Modules\Orders\Application\Commands\CreateOrderCommand;
use Illuminate\Support\Str;
use RuntimeException;

final class CreateOrderHandler
{
    /**
     * @return array<string, mixed>
     */
    public function handle(CreateOrderCommand $command): array
    {
        $exists = Order::query()
            ->where('merchant_id', $command->merchantId)
            ->where('merchant_order_id', $command->merchantOrderId)
            ->exists();

        if ($exists) {
            throw new RuntimeException('ORDER_ALREADY_EXISTS');
        }

        $order = Order::query()->create([
            'id' => 'ord_'.Str::lower((string) Str::ulid()),
            'merchant_id' => $command->merchantId,
            'merchant_order_id' => $command->merchantOrderId,
            'amount_minor' => $command->amountMinor,
            'currency' => strtoupper($command->currency),
            'status' => 'CREATED',
            'customer_email' => $command->customerEmail,
            'description' => $command->description,
        ]);

        return $this->formatOrder($order);
    }

    /**
     * @return array<string, mixed>
     */
    public function formatOrder(Order $order): array
    {
        return [
            'id' => $order->id,
            'merchant_order_id' => $order->merchant_order_id,
            'amount_minor' => $order->amount_minor,
            'currency' => $order->currency,
            'status' => $order->status,
            'customer_email' => $order->customer_email,
            'description' => $order->description,
            'created_at' => $order->created_at?->toIso8601String(),
        ];
    }
}
