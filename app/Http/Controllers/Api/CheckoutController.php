<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Services\CartService;
use App\Services\OrderService;
use App\Services\PayTechService;
use App\Services\PromotionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use RuntimeException;

class CheckoutController extends Controller
{
    public function __construct(
        private readonly CartController $carts,
        private readonly CartService $cart,
        private readonly OrderService $orders,
        private readonly PayTechService $payTech,
        private readonly PromotionService $promotions,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $state = $this->carts->checkoutState($request);
        $user = $state['user'];
        $defaultAddress = $user?->addresses()->where('is_default', true)->first();
        $deliveries = Delivery::query()
            ->where('is_active', true)
            ->orderByRaw('(fee = 0) asc, fee asc')
            ->get();
        $matchedDelivery = $this->matchDelivery($defaultAddress, $deliveries);

        return $this->withCartMeta(response()->json([
            'cart' => $this->cart->summaryFor($state['items']),
            'deliveries' => $deliveries->map(fn (Delivery $delivery) => [
                'id' => $delivery->id,
                'zone' => $delivery->zone,
                'fee' => $delivery->fee,
                'estimatedDays' => $delivery->estimated_days,
            ]),
            'user' => $user ? [
                'name' => $user->name,
                'email' => $user->email,
            ] : null,
            'defaultAddress' => $defaultAddress ? [
                'full_name' => $defaultAddress->full_name,
                'phone' => $defaultAddress->phone,
                'region' => $defaultAddress->region,
                'city' => $defaultAddress->city,
                'quartier' => $defaultAddress->quartier,
                'address' => $defaultAddress->address,
                'instructions' => $defaultAddress->instructions,
            ] : null,
            'matchedDeliveryId' => $matchedDelivery?->id,
            'paymentMethods' => [
                'wave' => (bool) (config('services.paytech.key') && config('services.paytech.secret')),
                'orange_money' => (bool) (config('services.paytech.key') && config('services.paytech.secret')),
                'carte' => (bool) (config('services.paytech.key') && config('services.paytech.secret')),
                'cod' => true,
            ],
        ]), $state);
    }

    public function applyCoupon(Request $request): JsonResponse
    {
        $data = $request->validate([
            'coupon_code' => ['required', 'string', 'max:50'],
            'delivery_id' => ['nullable', 'integer', Rule::exists('deliveries', 'id')->where('is_active', true)],
        ]);
        $state = $this->carts->checkoutState($request);
        $summary = $this->cart->summaryFor($state['items']);

        if ($summary['count'] === 0) {
            return response()->json(['message' => 'Votre panier est vide.'], 422);
        }

        $coupon = Coupon::query()->where('code', $data['coupon_code'])->first();
        if (! $coupon) {
            return $this->couponError('Ce code promo est introuvable.', $state);
        }

        try {
            $discount = $this->promotions->couponDiscount($coupon, $summary['subtotal']);
        } catch (InvalidArgumentException $exception) {
            return $this->couponError($exception->getMessage(), $state);
        }

        $deliveryFee = isset($data['delivery_id'])
            ? (int) Delivery::query()->where('is_active', true)->findOrFail($data['delivery_id'])->fee
            : 0;

        return $this->withCartMeta(response()->json([
            'couponCode' => $coupon->code,
            'discount' => $discount,
            'subtotal' => $summary['subtotal'],
            'deliveryFee' => $deliveryFee,
            'total' => max(0, $summary['subtotal'] + $deliveryFee - $discount),
        ]), $state);
    }

    public function store(Request $request): JsonResponse
    {
        $state = $this->carts->checkoutState($request);
        $user = $state['user'];
        $data = $request->validate([
            'customer_name' => [$user ? 'nullable' : 'required', 'string', 'max:255'],
            'customer_phone' => ['required', 'string', 'max:30'],
            'customer_email' => [$user ? 'nullable' : 'required', 'email', 'max:255'],
            'delivery_region' => ['required', 'string', 'max:255'],
            'delivery_city' => ['required', 'string', 'max:255'],
            'delivery_quartier' => ['nullable', 'string', 'max:255'],
            'delivery_address' => ['nullable', 'string', 'max:500'],
            'delivery_instructions' => ['nullable', 'string', 'max:500'],
            'delivery_id' => ['required', 'integer', Rule::exists('deliveries', 'id')->where('is_active', true)],
            'payment_method' => ['required', Rule::in(['cod', 'wave', 'orange_money', 'carte'])],
            'coupon_code' => ['nullable', 'string', 'max:50'],
        ]);
        $summary = $this->cart->summaryFor($state['items']);

        if ($summary['count'] === 0) {
            return response()->json(['message' => 'Votre panier est vide.'], 422);
        }

        if (collect($summary['items'])->contains('needs_variant', true)) {
            return response()->json([
                'message' => 'Choisissez les options de chaque article avant de commander.',
            ], 422);
        }

        $items = $this->cart->itemsFor($state['items']);
        foreach ($items as $item) {
            $available = $item['variant']?->stock ?? $item['product']->stock;
            if ($item['quantity'] > $available) {
                $variantLabel = $item['variant']?->labelOrNull();
                $productLabel = $variantLabel
                    ? "{$item['product']->name} ({$variantLabel})"
                    : $item['product']->name;
                $message = $available > 0
                    ? "Stock insuffisant pour {$productLabel} : il reste {$available} article(s)."
                    : "Le stock de {$productLabel} est épuisé.";

                return $this->withCartMeta(response()->json([
                    'message' => $message,
                    'stock_unavailable' => true,
                ], 422), $state);
            }
        }

        if ($data['payment_method'] !== 'cod'
            && (! config('services.paytech.key') || ! config('services.paytech.secret'))) {
            return response()->json([
                'message' => 'Ce moyen de paiement est momentanément indisponible.',
            ], 422);
        }

        $deliveryZone = Delivery::query()->where('is_active', true)->findOrFail($data['delivery_id']);
        $coupon = null;
        if (! empty($data['coupon_code'])) {
            $coupon = Coupon::query()->where('code', $data['coupon_code'])->first();
            if (! $coupon) {
                return $this->couponError('Ce code promo est introuvable.', $state);
            }

            try {
                $this->promotions->couponDiscount($coupon, $summary['subtotal']);
            } catch (InvalidArgumentException $exception) {
                return $this->couponError($exception->getMessage(), $state);
            }
        }

        $customer = [
            'user_id' => $user?->id,
            'name' => $user?->name ?? $data['customer_name'],
            'phone' => $data['customer_phone'],
            'email' => $user?->email ?? $data['customer_email'],
        ];
        $delivery = [
            'region' => $data['delivery_region'],
            'city' => $data['delivery_city'],
            'quartier' => $data['delivery_quartier'] ?? null,
            'address' => $data['delivery_address'] ?? '',
            'instructions' => $data['delivery_instructions'] ?? null,
        ];
        if ($data['payment_method'] !== 'cod') {
            try {
                $attempt = $this->orders->createAttempt(
                    customer: $customer,
                    delivery: $delivery,
                    paymentMethod: $data['payment_method'],
                    deliveryZone: $deliveryZone,
                    coupon: $coupon,
                    guestCartId: $state['guest']?->id,
                    apiCartUserId: $user?->id,
                    cartItems: $items,
                );
            } catch (RuntimeException $exception) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            $result = $this->payTech->createPayment($attempt, frontendReturn: true);
            if (! $result['success']) {
                return response()->json([
                    'message' => 'Le paiement en ligne est momentanément indisponible. '.($result['message'] ?? ''),
                ], 503);
            }

            return response()->json([
                'redirectUrl' => $result['redirect_url'],
                'attemptReference' => $attempt->reference,
            ]);
        }

        try {
            $order = DB::transaction(function () use ($customer, $delivery, $deliveryZone, $coupon, $items, $state) {
                $created = $this->orders->createFromCart(
                    customer: $customer,
                    delivery: $delivery,
                    paymentMethod: 'cod',
                    deliveryZone: $deliveryZone,
                    coupon: $coupon,
                    cartItems: $items,
                    clearCart: false,
                );

                if ($state['user']) {
                    Cart::query()->where('user_id', $state['user']->id)->delete();
                } elseif ($state['guest']) {
                    $state['guest']->delete();
                }

                return $created;
            });
        } catch (InvalidArgumentException|RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        if ($user) {
            $user->addresses()->updateOrCreate(
                ['is_default' => true],
                [
                    'full_name' => $customer['name'],
                    'phone' => $customer['phone'],
                    'region' => $delivery['region'],
                    'city' => $delivery['city'],
                    'quartier' => $delivery['quartier'],
                    'address' => $delivery['address'],
                    'instructions' => $delivery['instructions'],
                ]
            );
            $this->orders->syncGuestOrders($user, $customer['phone']);
        }

        $this->orders->notifyPlaced($order);

        $response = response()->json([
            'order' => $this->receipt($order),
            'clear_guest_cart_token' => (bool) ($state['clearGuestToken'] || $state['guest']),
        ], 201);

        return $this->withCartMeta($response, $state);
    }

    public function attempt(string $reference): JsonResponse
    {
        $attempt = PaymentAttempt::query()
            ->where('reference', $reference)
            ->with('order.items')
            ->firstOrFail();

        return response()->json([
            'status' => $attempt->status,
            'isAccountOrder' => (bool) $attempt->user_id,
            'order' => $attempt->status === 'success' && $attempt->order
                ? $this->receipt($attempt->order)
                : null,
        ]);
    }

    private function receipt(Order $order): array
    {
        $order->loadMissing('items');

        return [
            'id' => $order->id,
            'orderNumber' => $order->order_number,
            'customerName' => $order->customer_name,
            'status' => Order::STATUS_LABELS[$order->status] ?? $order->status,
            'paymentMethod' => $order->paymentMethodLabel(),
            'paymentStatus' => $order->payment_status,
            'items' => $order->items->map(fn ($item) => [
                'productName' => $item->product_name,
                'variantLabel' => $item->variant_label,
                'quantity' => $item->quantity,
                'subtotal' => $item->subtotal,
            ]),
            'subtotal' => $order->subtotal,
            'deliveryFee' => $order->delivery_fee,
            'deliveryZone' => $order->delivery_zone,
            'discount' => $order->discount,
            'total' => $order->total,
            'deliveryAddress' => $order->delivery_address,
            'deliveryQuartier' => $order->delivery_quartier,
            'deliveryCity' => $order->delivery_city,
            'deliveryRegion' => $order->delivery_region,
            'invoiceUrl' => $order->invoiceUrl(),
        ];
    }

    private function matchDelivery($address, $deliveries): ?Delivery
    {
        if (! $address) {
            return null;
        }

        $haystack = mb_strtolower($address->city.' '.$address->region);

        return $deliveries->first(fn (Delivery $delivery) => $delivery->zone !== 'Dakar'
                && str_contains($haystack, mb_strtolower($delivery->zone)))
            ?? $deliveries->first(fn (Delivery $delivery) => str_contains($haystack, mb_strtolower($delivery->zone)));
    }

    private function couponError(string $message, array $state): JsonResponse
    {
        return $this->withCartMeta(response()->json([
            'message' => $message,
            'errors' => ['coupon_code' => [$message]],
        ], 422), $state);
    }

    private function withCartMeta(JsonResponse $response, array $state): JsonResponse
    {
        $data = $response->getData(true);

        if ($state['newToken']) {
            $data['guest_cart_token'] = $state['newToken'];
        }
        if ($state['clearGuestToken']) {
            $data['clear_guest_cart_token'] = true;
        }

        $response->setData($data);

        return $response;
    }
}
