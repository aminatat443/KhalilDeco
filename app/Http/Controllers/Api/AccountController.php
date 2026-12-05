<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductReturn;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccountController extends Controller
{
    public function __construct(private readonly OrderService $orders)
    {
    }

    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $isStaff = $user->isStaffMember();

        $recentOrders = $isStaff
            ? collect()
            : $user->orders()->latest()->withCount('items')->with('items.returns')->take(3)->get();
        $defaultAddress = $isStaff
            ? null
            : $user->addresses()->where('is_default', true)->first();

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'isStaff' => $isStaff,
            ],
            'defaultAddress' => $defaultAddress ? [
                'full_name' => $defaultAddress->full_name,
                'phone' => $defaultAddress->phone,
                'region' => $defaultAddress->region,
                'city' => $defaultAddress->city,
                'quartier' => $defaultAddress->quartier,
                'address' => $defaultAddress->address,
                'instructions' => $defaultAddress->instructions,
            ] : null,
            'recentOrders' => $recentOrders->map(function (Order $order) {
                $returnInfo = $order->returnStatusInfo();

                return [
                    'id' => $order->id,
                    'orderNumber' => $order->order_number,
                    'createdAt' => $order->created_at->format('d/m/Y'),
                    'itemsCount' => $order->items_count,
                    'total' => $order->total,
                    'status' => $returnInfo['label'] ?? (Order::STATUS_LABELS[$order->status] ?? $order->status),
                    'tone' => $returnInfo['tone'] ?? (Order::STATUS_TONES[$order->status] ?? 'neutral'),
                ];
            }),
        ]);
    }

    public function updateAddress(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_if($user->isStaffMember(), 403);

        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:30'],
            'region' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:255'],
            'quartier' => ['nullable', 'string', 'max:255'],
            'address' => ['required', 'string', 'max:500'],
            'instructions' => ['nullable', 'string', 'max:500'],
        ]);

        $user->addresses()->updateOrCreate(['is_default' => true], $data);
        $this->orders->syncGuestOrders($user, $data['phone']);

        return response()->json(['message' => 'Votre adresse de livraison a été enregistrée.']);
    }

    public function returns(Request $request): JsonResponse
    {
        $returns = ProductReturn::query()
            ->whereHas('orderItem.order', fn ($query) => $query->where('user_id', $request->user()->id))
            ->with('orderItem.order')
            ->latest()
            ->get();

        return response()->json([
            'returns' => $returns->map(fn (ProductReturn $return) => [
                'id' => $return->id,
                'productName' => $return->orderItem->product_name,
                'orderNumber' => $return->orderItem->order->order_number,
                'requestedAt' => $return->created_at->format('d/m/Y'),
                'status' => ProductReturn::STATUS_LABELS[$return->status] ?? $return->status,
                'tone' => ProductReturn::STATUS_TONES[$return->status] ?? 'neutral',
                'description' => $return->description,
            ]),
        ]);
    }

    public function orders(Request $request): JsonResponse
    {
        $orders = $request->user()->orders()
            ->latest()
            ->withCount('items')
            ->with('items.returns')
            ->paginate(10);

        return response()->json([
            'orders' => $orders->getCollection()->map(fn (Order $order) => $this->orderSummary($order)),
            'pagination' => [
                'currentPage' => $orders->currentPage(),
                'lastPage' => $orders->lastPage(),
                'total' => $orders->total(),
            ],
        ]);
    }

    public function order(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->user_id === $request->user()->id, 403);

        $order->load(['items.returns', 'payments']);
        $latestPayment = $order->payments->sortByDesc('created_at')->first();
        $returnInfo = $order->returnStatusInfo();
        $returnWindowOpen = $order->created_at->diffInDays(now()) <= 7;

        return response()->json([
            'order' => [
                ...$this->orderSummary($order),
                'createdAtTime' => $order->created_at->format('d/m/Y à H:i'),
                'statusKey' => $order->status,
                'adminNoteExpired' => str_contains((string) $order->admin_notes, 'Délai de paiement'),
                'latestPaymentStatus' => $latestPayment?->status,
                'invoiceUrl' => $order->invoiceUrl(),
                'items' => $order->items->map(fn (OrderItem $item) => [
                    'id' => $item->id,
                    'productName' => $item->product_name,
                    'variantLabel' => $item->variant_label,
                    'quantity' => $item->quantity,
                    'subtotal' => $item->subtotal,
                    'return' => $item->returns->first() ? [
                        'status' => ProductReturn::STATUS_LABELS[$item->returns->first()->status] ?? $item->returns->first()->status,
                    ] : null,
                    'canRequestReturn' => $order->status !== 'annulee'
                        && $returnWindowOpen
                        && $item->returns->isEmpty(),
                ]),
                'subtotal' => $order->subtotal,
                'deliveryFee' => $order->delivery_fee,
                'deliveryZone' => $order->delivery_zone,
                'discount' => $order->discount,
                'isInStore' => $order->is_in_store,
                'deliveryAddress' => $order->delivery_address,
                'deliveryQuartier' => $order->delivery_quartier,
                'deliveryCity' => $order->delivery_city,
                'deliveryRegion' => $order->delivery_region,
                'paymentMethod' => $order->paymentMethodLabel(),
                'paymentStatus' => $order->payment_status,
                'canRetryPayment' => $order->status === 'en_attente_paiement'
                    && $order->payment_status !== 'paid'
                    && $order->payment_method !== 'cod',
                'canRequestOrderReturn' => ! $order->hasAnyReturn()
                    && $order->status !== 'annulee'
                    && $returnWindowOpen,
                'returnStatus' => $returnInfo,
            ],
        ]);
    }

    public function orderStatus(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->user_id === $request->user()->id, 403);

        return response()->json([
            'status' => $order->status,
            'payment_status' => $order->payment_status,
        ]);
    }

    private function orderSummary(Order $order): array
    {
        $returnInfo = $order->returnStatusInfo();

        return [
            'id' => $order->id,
            'orderNumber' => $order->order_number,
            'createdAt' => $order->created_at->format('d/m/Y'),
            'itemsCount' => $order->items_count ?? $order->items->count(),
            'total' => $order->total,
            'status' => $returnInfo['label'] ?? (Order::STATUS_LABELS[$order->status] ?? $order->status),
            'tone' => $returnInfo['tone'] ?? (Order::STATUS_TONES[$order->status] ?? 'neutral'),
            'canRetryPayment' => $order->status === 'en_attente_paiement'
                && $order->payment_status !== 'paid'
                && $order->payment_method !== 'cod',
            'canRequestReturn' => ! $order->hasAnyReturn()
                && $order->status !== 'annulee'
                && $order->created_at->diffInDays(now()) <= 7,
        ];
    }

    public function destroy(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->tokens()->delete();
        $user->delete();

        return response()->json(['message' => 'Votre compte a été supprimé.']);
    }
}
