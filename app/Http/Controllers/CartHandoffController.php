<?php

namespace App\Http\Controllers;

use App\Models\CartHandoff;
use App\Services\CartService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class CartHandoffController extends Controller
{
    public function __invoke(string $token, CartService $cart): RedirectResponse
    {
        $destination = DB::transaction(function () use ($token, $cart) {
            $handoff = CartHandoff::query()
                ->where('token_hash', hash('sha256', $token))
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->firstOrFail();

            $items = collect($handoff->items)->mapWithKeys(function (array $item) {
                $key = (int) $item['product_id'].':'.((int) ($item['variant_id'] ?? 0));

                return [$key => (int) $item['quantity']];
            })->all();

            $destination = $handoff->destination;
            $guestCartId = $handoff->guest_cart_id;
            $userId = $handoff->user_id;
            $handoff->delete();
            $cart->replace($items, $guestCartId, $userId);

            return $destination;
        });

        return redirect()->route($destination === 'cart' ? 'cart.index' : 'checkout.index');
    }
}
