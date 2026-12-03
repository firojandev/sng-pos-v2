<?php

namespace Modules\Shop\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Auth\Http\Resources\UserResource;

class ShopSelectionController extends Controller
{
    /**
     * Make one of the user's active shops the one they work in.
     */
    public function select(Request $request, int $shop): UserResource|JsonResponse
    {
        $user = $request->user();
        $selectedShop = $user->activeShops()->where('shops.id', $shop)->first();

        if (! $selectedShop) {
            return response()->json([
                'message' => 'এই দোকানে আপনার অ্যাক্সেস নেই। / You do not have access to this shop.',
                'code' => 'shop_forbidden',
            ], 403);
        }

        $user->forceFill(['shop_id' => $selectedShop->id])->save();

        return new UserResource($user->fresh());
    }
}
