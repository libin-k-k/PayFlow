<?php

namespace App\Shared\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ApiResponse
{
    public static function success(mixed $data, Request $request, int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $data,
            'meta' => [
                'request_id' => $request->attributes->get('request_id'),
            ],
        ], $status);
    }

    public static function error(
        string $code,
        string $message,
        Request $request,
        int $status = 400,
        ?array $details = null,
    ): JsonResponse {
        $error = [
            'code' => $code,
            'message' => $message,
        ];

        if ($details !== null) {
            $error['details'] = $details;
        }

        return response()->json([
            'success' => false,
            'error' => $error,
            'meta' => [
                'request_id' => $request->attributes->get('request_id'),
            ],
        ], $status);
    }
}
