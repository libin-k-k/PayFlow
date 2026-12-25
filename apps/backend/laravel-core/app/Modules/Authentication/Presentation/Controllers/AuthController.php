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
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpFoundation\Cookie;

class AuthController extends Controller
{
    /**
     * Roles that may sign in without a merchant link (control panel operators).
     */
    private const PLATFORM_ROLES = ['super_admin', 'platform_ops', 'platform_viewer'];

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
        if ($merchant === null && ! $user->hasAnyRole(self::PLATFORM_ROLES)) {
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
        ], $request)->withCookie($this->panelCookie($tokenResult->accessToken));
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

        return ApiResponse::success(['logged_out' => true], $request)
            ->withCookie($this->panelCookie('', -1));
    }

    private function panelCookie(string $token, int $minutes = 60 * 24 * 7): Cookie
    {
        return cookie(
            name: 'payflow_access_token',
            value: $token,
            minutes: $minutes,
            path: '/',
            secure: true,
            httpOnly: true,
            sameSite: 'none',
        );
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
            'permissions' => $this->permissionNames($user),
            'is_super_admin' => $user->hasRole('super_admin', 'api'),
        ];
    }

    /**
     * Super Admin bypasses Spatie checks, so every api-guard permission is listed for it.
     *
     * @return list<string>
     */
    private function permissionNames(User $user): array
    {
        if ($user->hasRole('super_admin', 'api')) {
            return Permission::query()
                ->where('guard_name', 'api')
                ->orderBy('name')
                ->pluck('name')
                ->values()
                ->all();
        }

        return $user->getAllPermissions()
            ->pluck('name')
            ->sort()
            ->values()
            ->all();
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
