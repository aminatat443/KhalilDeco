<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\CartHandoff;
use App\Models\GuestCart;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CartController extends Controller
{
    public function __construct(private readonly CartService $cart) {}

    public function show(Request $request): JsonResponse
    {
        return $this->response($this->state($request));
    }

    public function checkoutState(Request $request): array
    {
        return $this->state($request);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'variant_id' => ['nullable', 'integer'],
            'quantity' => ['nullable', 'integer', 'min:1'],
        ]);
        $product = Product::query()->where('is_active', true)->findOrFail($data['product_id']);
        $variant = null;

        if (isset($data['variant_id'])) {
            $variant = ProductVariant::query()
                ->where('product_id', $product->id)
                ->findOrFail($data['variant_id']);
        }

        $state = $this->state($request);
        $key = $product->id.':'.($variant?->id ?? 0);
        $quantity = ($state['items'][$key] ?? 0) + ($data['quantity'] ?? 1);

        if ($variant || ! $product->variants()->exists()) {
            $stockError = $this->stockError($product, $variant, $quantity, $variant?->stock ?? $product->stock);
            if ($stockError) {
                return $stockError;
            }
        }

        $state['items'][$key] = $quantity;
        $this->persist($state);

        return $this->response($state);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'variant_id' => ['nullable', 'integer'],
            'quantity' => ['required', 'integer', 'min:0'],
        ]);

        $state = $this->state($request);
        $key = $data['product_id'].':'.($data['variant_id'] ?? 0);

        if ($data['quantity'] === 0) {
            unset($state['items'][$key]);
        } else {
            $product = Product::query()->where('is_active', true)->findOrFail($data['product_id']);
            $variant = isset($data['variant_id'])
                ? ProductVariant::query()->where('product_id', $product->id)->findOrFail($data['variant_id'])
                : null;

            if ($variant || ! $product->variants()->exists()) {
                $stockError = $this->stockError($product, $variant, $data['quantity'], $variant?->stock ?? $product->stock);
                if ($stockError) {
                    return $stockError;
                }
            }

            $state['items'][$key] = $data['quantity'];
        }

        $this->persist($state);

        return $this->response($state);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'variant_id' => ['nullable', 'integer'],
        ]);

        $state = $this->state($request);
        unset($state['items'][$data['product_id'].':'.($data['variant_id'] ?? 0)]);
        $this->persist($state);

        return $this->response($state);
    }

    public function assignVariant(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'variant_id' => [
                'required',
                'integer',
                Rule::exists('product_variants', 'id')
                    ->where(fn ($query) => $query->where('product_id', $request->integer('product_id'))),
            ],
        ]);

        $product = Product::query()->where('is_active', true)->findOrFail($data['product_id']);
        $variant = ProductVariant::query()->where('product_id', $product->id)->findOrFail($data['variant_id']);
        $state = $this->state($request);
        $oldKey = $data['product_id'].':0';
        $newKey = $data['product_id'].':'.$data['variant_id'];
        $quantity = $state['items'][$oldKey] ?? 1;
        $quantity += $state['items'][$newKey] ?? 0;

        $stockError = $this->stockError($product, $variant, $quantity, $variant->stock);
        if ($stockError) {
            return $stockError;
        }

        unset($state['items'][$oldKey]);
        $state['items'][$newKey] = $quantity;
        $this->persist($state);

        return $this->response($state);
    }

    public function handoff(Request $request): JsonResponse
    {
        $data = $request->validate([
            'destination' => ['nullable', 'in:cart,checkout'],
        ]);
        $destination = $data['destination'] ?? 'checkout';
        $state = $this->state($request);
        $summary = $this->cart->summaryFor($state['items']);

        if ($destination === 'checkout' && $summary['count'] === 0) {
            return response()->json(['message' => 'Votre panier est vide.'], 422);
        }

        if ($destination === 'checkout' && collect($summary['items'])->contains('needs_variant', true)) {
            return response()->json([
                'message' => 'Choisissez les options de chaque article avant de commander.',
            ], 422);
        }

        CartHandoff::query()->where('expires_at', '<=', now())->delete();
        $token = Str::random(64);
        CartHandoff::create([
            'token_hash' => hash('sha256', $token),
            'guest_cart_id' => $state['guest']?->id,
            'user_id' => $state['user']?->id,
            'items' => $this->storedItems($state['items']),
            'destination' => $destination,
            'expires_at' => now()->addMinutes(5),
        ]);

        return response()->json([
            'url' => route('cart.transfer', ['token' => $token]),
        ]);
    }

    private function state(Request $request): array
    {
        $plainToken = $request->header('X-Guest-Cart');
        $guestCart = $plainToken
            ? GuestCart::query()->where('token_hash', hash('sha256', $plainToken))->where('expires_at', '>', now())->first()
            : null;
        $user = $request->user('sanctum');

        if ($request->bearerToken() && ! $user) {
            abort(401, 'Votre session a expiré. Reconnectez-vous.');
        }

        if ($user) {
            $persistedCart = Cart::query()->where('user_id', $user->id)->first();
            $items = $this->rawItems($persistedCart?->items ?? []);
            $clearGuestToken = filled($plainToken);

            if ($guestCart) {
                foreach ($this->rawItems($guestCart->items) as $key => $quantity) {
                    $items[$key] = ($items[$key] ?? 0) + $quantity;
                }

                $guestCart->delete();
                $this->persistUserCart($user, $items);
            }

            return [
                'items' => $items,
                'user' => $user,
                'guest' => null,
                'newToken' => null,
                'clearGuestToken' => $clearGuestToken,
            ];
        }

        if (! $guestCart) {
            if ($plainToken) {
                GuestCart::query()->where('token_hash', hash('sha256', $plainToken))->delete();
            }

            GuestCart::query()->where('expires_at', '<=', now())->delete();
            $plainToken = Str::random(64);
            $guestCart = GuestCart::create([
                'token_hash' => hash('sha256', $plainToken),
                'items' => [],
                'expires_at' => now()->addDays(30),
            ]);
        }

        return [
            'items' => $this->rawItems($guestCart->items),
            'user' => null,
            'guest' => $guestCart,
            'newToken' => $plainToken === $request->header('X-Guest-Cart') ? null : $plainToken,
            'clearGuestToken' => false,
        ];
    }

    private function persist(array $state): void
    {
        if ($state['user']) {
            $this->persistUserCart($state['user'], $state['items']);

            return;
        }

        $state['guest']->forceFill([
            'items' => $this->storedItems($state['items']),
            'expires_at' => now()->addDays(30),
        ])->save();
    }

    private function persistUserCart(User $user, array $items): void
    {
        if ($items === []) {
            Cart::query()->where('user_id', $user->id)->delete();

            return;
        }

        Cart::updateOrCreate(
            ['user_id' => $user->id],
            ['items' => $this->storedItems($items), 'reminded_at' => null]
        );
    }

    private function response(array $state): JsonResponse
    {
        $summary = $this->cart->summaryFor($state['items']);
        $summary['items'] = array_map(function (array $item) {
            if ($item['image'] && preg_match('~^(https?:)?//~i', $item['image']) !== 1) {
                $item['image'] = url($item['image']);
            }

            return $item;
        }, $summary['items']);

        if ($state['newToken']) {
            $summary['guest_cart_token'] = $state['newToken'];
        }

        if ($state['clearGuestToken']) {
            $summary['clear_guest_cart_token'] = true;
        }

        return response()->json($summary);
    }

    private function stockError(Product $product, ?ProductVariant $variant, int $quantity, int $available): ?JsonResponse
    {
        if ($quantity <= $available) {
            return null;
        }

        $variantLabel = $variant?->labelOrNull();
        $productLabel = $variantLabel ? "{$product->name} ({$variantLabel})" : $product->name;
        $message = $available > 0
            ? "Stock insuffisant pour {$productLabel} : il reste {$available} article(s)."
            : "Le stock de {$productLabel} est épuisé.";

        return response()->json([
            'message' => $message,
            'stock_unavailable' => true,
        ], 422);
    }

    private function rawItems(array $items): array
    {
        $cart = [];

        foreach ($items as $item) {
            if (! is_array($item) || ! isset($item['product_id'], $item['quantity'])) {
                continue;
            }

            $productId = (int) $item['product_id'];
            $variantId = isset($item['variant_id']) ? (int) $item['variant_id'] : 0;
            $quantity = (int) $item['quantity'];

            if ($productId > 0 && $quantity > 0) {
                $cart[$productId.':'.$variantId] = ($cart[$productId.':'.$variantId] ?? 0) + $quantity;
            }
        }

        return $cart;
    }

    private function storedItems(array $items): array
    {
        $stored = [];

        foreach ($items as $key => $quantity) {
            [$productId, $variantId] = array_map('intval', explode(':', $key, 2));
            if ($productId > 0 && $quantity > 0) {
                $stored[] = [
                    'product_id' => $productId,
                    'variant_id' => $variantId ?: null,
                    'quantity' => (int) $quantity,
                ];
            }
        }

        return $stored;
    }
}
