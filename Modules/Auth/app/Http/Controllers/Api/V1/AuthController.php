<?php

namespace Modules\Auth\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Auth\Http\Requests\Api\V1\LoginRequest;
use Modules\Auth\Http\Resources\UserResource;
use Modules\Auth\Services\ApiTokenManager;

class AuthController extends Controller
{
    public function __construct(private ApiTokenManager $tokens) {}

    /**
     * Sign in with an email, username or phone number and a password or PIN.
     * The support team's PIN is for the web only, where its use is tracked.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::findByIdentifier($request->validated('login'));
        $authType = $user?->verifySecret($request->validated('password'));

        if (! in_array($authType, ['password', 'pin'], true)) {
            throw ValidationException::withMessages([
                'login' => 'ইউজারনেম, ইমেইল, ফোন অথবা পাসওয়ার্ড/পিন সঠিক নয় / The login details or password/PIN are incorrect.',
            ]);
        }

        if (! empty($user->email) && $user->isShopOwner() && ! $user->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'দোকান অ্যাক্সেস করার পূর্বে আপনার ইমেইল ভেরিফাই করা আবশ্যক। / Verify your email address before signing in.',
                'code' => 'email_unverified',
            ], 403);
        }

        $this->selectOnlyShop($user);

        $issued = $this->tokens->issue($user, $request->validated('device_name'));

        return response()->json([
            'data' => [
                'token' => $issued['token'],
                'token_type' => 'Bearer',
                'expires_at' => $issued['expires_at']->toIso8601String(),
                'user' => new UserResource($user->fresh()),
            ],
        ]);
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    /**
     * Sign this device out.
     */
    public function logout(Request $request): JsonResponse
    {
        $this->tokens->revoke($request->bearerToken());

        return response()->json(['message' => 'সফলভাবে লগআউট হয়েছে / Signed out.']);
    }

    /**
     * Like the web sign-in: a shop user with a single active shop works in it.
     * With several shops the app lets the user pick one.
     */
    private function selectOnlyShop(User $user): void
    {
        if ($user->isSuperAdmin() || $user->isCompanyLevelUser()) {
            return;
        }

        $shops = $user->activeShops()->get();

        if ($shops->count() === 1 && $user->shop_id !== $shops->first()->id) {
            $user->forceFill(['shop_id' => $shops->first()->id])->save();
        }
    }
}
