<?php

namespace App\Modules\Authentication\Presentation\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\User;
use App\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Token;

class AuthController extends Controller
{
    public function __construct(
        private readonly ClientRepository $clients,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()
            ->with(['merchants', 'roles'])
            ->where('email', $validated['email'])
            ->first();

        if ($user === null || ! Hash::check($validated['password'], $user->password)) {
            return ApiResponse::error(
                'INVALID_CREDENTIALS',
                'The provided email or password is incorrect.',
                $request,
                401,
            );
        }

        $merchant = $user->merchants->first();
        if ($merchant === null && ! $user->hasRole('super_admin', 'api')) {
            return ApiResponse::error(
                'MERCHANT_NOT_ASSIGNED',
                'No merchant account is linked to this user.',
                $request,
                403,
            );
        }

        if ($merchant !== null && $merchant->status !== 'ACTIVE' && ! $user->hasRole('super_admin', 'api')) {
            return ApiResponse::error(
                'MERCHANT_SUSPENDED',
                'This merchant account is not active.',
                $request,
                403,
            );
        }

        $this->ensurePersonalAccessClientExists();

        $tokenResult = $user->createToken('payflow-api');

        return ApiResponse::success([
            'token' => $tokenResult->accessToken,
            'token_type' => 'Bearer',
            'user' => $this->formatUser($user, $merchant),
            'merchant' => $merchant ? $this->formatMerchant($merchant) : null,
        ], $request);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('api');
        $user->loadMissing(['merchants', 'roles']);
        $merchant = $user->merchants->first();

        return ApiResponse::success([
            'user' => $this->formatUser($user, $merchant),
            'merchant' => $merchant ? $this->formatMerchant($merchant) : null,
        ], $request);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user('api');
        $token = $user?->currentAccessToken();
        if ($token instanceof AccessToken || $token instanceof Token) {
            $token->revoke();
        }

        return ApiResponse::success(['logged_out' => true], $request);
    }

    private function ensurePersonalAccessClientExists(): void
    {
        $exists = Client::query()
            ->where('revoked', false)
            ->where(function ($query): void {
                $query->where('provider', 'users')->orWhereNull('provider');
            })
            ->get()
            ->contains(fn (Client $client): bool => $client->hasGrantType('personal_access'));

        if (! $exists) {
            $this->clients->createPersonalAccessGrantClient('PayFlow Personal Access Client', 'users');
        }
    }

    private function formatUser(User $user, ?Merchant $merchant): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->roles->first()?->name ?? ($merchant?->pivot->role ?? 'user'),
            'roles' => $user->getRoleNames()->values()->all(),
            'is_super_admin' => $user->hasRole('super_admin', 'api'),
        ];
    }

    private function formatMerchant(Merchant $merchant): array
    {
        return [
            'id' => $merchant->id,
            'code' => $merchant->code,
            'business_name' => $merchant->business_name,
            'currency' => $merchant->currency,
            'status' => $merchant->status,
            'kyc_status' => $merchant->kyc_status,
            'settlement_cycle' => $merchant->settlement_cycle,
        ];
    }
}
