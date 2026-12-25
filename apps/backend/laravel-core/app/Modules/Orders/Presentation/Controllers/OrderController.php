<?php

namespace App\Modules\Orders\Presentation\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Modules\Orders\Application\Commands\CreateOrderCommand;
use App\Modules\Orders\Application\Handlers\CreateOrderHandler;
use App\Modules\Orders\Presentation\Requests\CreateOrderRequest;
use App\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class OrderController extends Controller
{
    public function store(CreateOrderRequest $request, CreateOrderHandler $handler): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        try {
            $order = $handler->handle(new CreateOrderCommand(
                merchantId: $merchantId,
                merchantOrderId: (string) $request->validated('merchant_order_id'),
                amountMinor: (int) $request->validated('amount_minor'),
                currency: (string) $request->validated('currency'),
                customerEmail: $request->validated('customer_email'),
                description: $request->validated('description'),
            ));
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'ORDER_ALREADY_EXISTS') {
                return ApiResponse::error(
                    'ORDER_ALREADY_EXISTS',
                    'An order with this merchant_order_id already exists.',
                    $request,
                    409,
                );
            }

            throw $e;
        }

        return ApiResponse::success($order, $request, 201);
    }

    public function show(Request $request, string $id, CreateOrderHandler $handler): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        $order = Order::query()
            ->where('merchant_id', $merchantId)
            ->where('id', $id)
            ->first();

        if ($order === null) {
            return ApiResponse::error(
                'ORDER_NOT_FOUND',
                'Order was not found for this merchant.',
                $request,
                404,
            );
        }

        return ApiResponse::success($handler->formatOrder($order), $request);
    }
}
