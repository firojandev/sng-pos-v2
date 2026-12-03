<?php

namespace Modules\Shop\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The mobile API works inside the user's active shop. The JSON counterpart of
 * the web group's EnsureSubscriptionActive, EnsureShopEmailIsVerified and
 * SetPermissionsShopScope: an active shop must be selected, its subscription
 * usable and a shop owner's email verified; permissions are then scoped to
 * that shop.
 */
class EnsureApiShopContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $shop = $user?->shop;

        if (! $shop || $shop->status !== 'active' || ! $user->belongsToShop($shop)) {
            return $this->deny('shop_required', 'একটি সক্রিয় দোকান নির্বাচন করুন। / Select an active shop first.');
        }

        if (! empty($user->email) && $user->isShopOwner() && ! $user->hasVerifiedEmail()) {
            return $this->deny('email_unverified', 'দোকান অ্যাক্সেস করার পূর্বে আপনার ইমেইল ভেরিফাই করা আবশ্যক। / Verify your email address before using the shop.');
        }

        $subscription = $shop->billingSubscription();

        if ($subscription && ! $subscription->isUsable()) {
            return $this->deny('subscription_inactive', 'আপনার সাবস্ক্রিপশন সক্রিয় নেই। / Your subscription is not active.');
        }

        setPermissionsTeamId($shop->id);

        return $next($request);
    }

    private function deny(string $code, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code], Response::HTTP_FORBIDDEN);
    }
}
