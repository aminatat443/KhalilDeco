<?php

use App\Http\Middleware\CheckBlockedIp;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentAttempt;
use App\Models\Product;
use App\Services\OrderService;
use App\Services\PayTechService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->withoutMiddleware(CheckBlockedIp::class);
    config([
        'services.paytech.key' => null,
        'services.paytech.secret' => null,
    ]);

    Schema::create('categories', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('parent_id')->nullable();
        $table->string('name');
        $table->string('slug')->unique();
        $table->boolean('is_active')->default(true);
        $table->unsignedInteger('sort_order')->default(0);
        $table->timestamps();
    });

    Schema::create('products', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('category_id');
        $table->string('name');
        $table->string('slug')->unique();
        $table->decimal('price', 12, 2);
        $table->decimal('old_price', 12, 2)->nullable();
        $table->unsignedInteger('stock')->default(0);
        $table->boolean('is_active')->default(true);
        $table->timestamps();
    });

    Schema::create('product_images', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('product_id');
        $table->unsignedBigInteger('product_variant_id')->nullable();
        $table->unsignedInteger('sort_order')->default(0);
        $table->string('url')->nullable();
        $table->timestamps();
    });

    Schema::create('product_variants', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('product_id');
        $table->decimal('price', 12, 2)->nullable();
        $table->unsignedInteger('stock')->default(0);
        $table->timestamps();
    });

    Schema::create('promotions', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('product_id')->nullable();
        $table->unsignedBigInteger('category_id')->nullable();
        $table->boolean('is_active')->default(false);
        $table->timestamp('starts_at')->nullable();
        $table->timestamp('ends_at')->nullable();
        $table->string('type')->default('percentage');
        $table->unsignedInteger('value')->default(0);
        $table->timestamps();
    });

    Schema::create('deliveries', function (Blueprint $table) {
        $table->id();
        $table->string('zone');
        $table->unsignedInteger('fee')->default(0);
        $table->string('estimated_days')->default('1-2 jours');
        $table->boolean('is_active')->default(true);
        $table->timestamps();
    });

    Schema::create('coupons', function (Blueprint $table) {
        $table->id();
        $table->string('code')->unique();
        $table->string('type');
        $table->unsignedInteger('value');
        $table->unsignedInteger('min_amount')->nullable();
        $table->unsignedInteger('usage_limit')->nullable();
        $table->timestamp('starts_at')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->boolean('is_active')->default(true);
        $table->timestamps();
    });

    Schema::create('coupon_usages', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('coupon_id');
        $table->unsignedBigInteger('order_id');
        $table->unsignedBigInteger('user_id')->nullable();
        $table->timestamps();
    });

    Schema::create('guest_carts', function (Blueprint $table) {
        $table->id();
        $table->string('token_hash', 64)->unique();
        $table->json('items');
        $table->timestamp('expires_at')->index();
        $table->timestamps();
    });

    Schema::create('orders', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->unsignedBigInteger('address_id')->nullable();
        $table->unsignedBigInteger('coupon_id')->nullable();
        $table->unsignedBigInteger('delivery_id')->nullable();
        $table->string('order_number');
        $table->string('customer_name');
        $table->string('customer_phone');
        $table->string('customer_email');
        $table->string('delivery_region');
        $table->string('delivery_city');
        $table->string('delivery_quartier')->nullable();
        $table->string('delivery_address')->default('');
        $table->text('delivery_instructions')->nullable();
        $table->unsignedInteger('subtotal')->default(0);
        $table->unsignedInteger('delivery_fee')->default(0);
        $table->unsignedInteger('discount')->default(0);
        $table->unsignedInteger('total')->default(0);
        $table->string('payment_method');
        $table->string('payment_status')->default('pending');
        $table->string('status')->default('recue');
        $table->text('admin_notes')->nullable();
        $table->timestamps();
    });

    Schema::create('order_items', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('order_id');
        $table->unsignedBigInteger('product_id')->nullable();
        $table->unsignedBigInteger('product_variant_id')->nullable();
        $table->string('product_name');
        $table->string('variant_label')->nullable();
        $table->string('sku')->nullable();
        $table->unsignedInteger('unit_price')->default(0);
        $table->unsignedInteger('quantity')->default(1);
        $table->unsignedInteger('subtotal')->default(0);
        $table->timestamps();
    });

    Schema::create('payment_attempts', function (Blueprint $table) {
        $table->id();
        $table->string('reference')->unique();
        $table->string('customer_name');
        $table->string('customer_phone');
        $table->string('customer_email');
        $table->unsignedBigInteger('user_id')->nullable();
        $table->unsignedBigInteger('guest_cart_id')->nullable();
        $table->unsignedBigInteger('api_cart_user_id')->nullable();
        $table->string('payment_method');
        $table->unsignedInteger('subtotal');
        $table->unsignedInteger('discount')->default(0);
        $table->unsignedInteger('amount');
        $table->json('cart_snapshot');
        $table->json('delivery_snapshot');
        $table->unsignedBigInteger('coupon_id')->nullable();
        $table->string('status');
        $table->text('raw_response')->nullable();
        $table->unsignedBigInteger('order_id')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('payment_attempts');
    Schema::dropIfExists('order_items');
    Schema::dropIfExists('orders');
    Schema::dropIfExists('guest_carts');
    Schema::dropIfExists('coupon_usages');
    Schema::dropIfExists('coupons');
    Schema::dropIfExists('deliveries');
    Schema::dropIfExists('promotions');
    Schema::dropIfExists('product_variants');
    Schema::dropIfExists('product_images');
    Schema::dropIfExists('products');
    Schema::dropIfExists('categories');
});

function addCheckoutCartItem(): array
{
    $category = Category::create(['name' => 'Décoration', 'slug' => 'decoration']);
    $product = Product::create([
        'category_id' => $category->id,
        'name' => 'Vase',
        'slug' => 'vase',
        'price' => 12000,
        'stock' => 10,
        'is_active' => true,
    ]);
    $delivery = Delivery::create([
        'zone' => 'Dakar',
        'fee' => 1000,
        'estimated_days' => '1-2 jours',
        'is_active' => true,
    ]);
    $token = test()->getJson('/api/cart')->json('guest_cart_token');
    test()->withHeader('X-Guest-Cart', $token)
        ->postJson('/api/cart/items', ['product_id' => $product->id, 'quantity' => 2])
        ->assertOk();

    return [$token, $delivery];
}

test('checkout API returns the active delivery options and server-calculated basket', function () {
    [$token, $delivery] = addCheckoutCartItem();

    $this->withHeader('X-Guest-Cart', $token)
        ->getJson('/api/checkout')
        ->assertOk()
        ->assertJsonPath('cart.count', 2)
        ->assertJsonPath('cart.subtotal', 24000)
        ->assertJsonPath('deliveries.0.id', $delivery->id)
        ->assertJsonPath('deliveries.0.fee', 1000)
        ->assertJsonPath('paymentMethods.cod', true)
        ->assertJsonPath('paymentMethods.wave', false);
});

test('checkout coupon endpoint validates coupon and calculates the server-side discount', function () {
    [$token, $delivery] = addCheckoutCartItem();
    Coupon::create([
        'code' => 'DECO10',
        'type' => 'percentage',
        'value' => 10,
        'is_active' => true,
    ]);

    $this->withHeader('X-Guest-Cart', $token)
        ->postJson('/api/checkout/coupon', [
            'coupon_code' => 'DECO10',
            'delivery_id' => $delivery->id,
        ])
        ->assertOk()
        ->assertJsonPath('couponCode', 'DECO10')
        ->assertJsonPath('discount', 2400)
        ->assertJsonPath('deliveryFee', 1000)
        ->assertJsonPath('total', 22600);

    $this->withHeader('X-Guest-Cart', $token)
        ->postJson('/api/checkout/coupon', [
            'coupon_code' => 'INEXISTANT',
            'delivery_id' => $delivery->id,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.coupon_code.0', 'Ce code promo est introuvable.');
});

test('checkout rejects an item that ran out of stock after it was added to the cart', function () {
    [$token, $delivery] = addCheckoutCartItem();
    Product::query()->update(['stock' => 0]);

    $this->withHeader('X-Guest-Cart', $token)
        ->postJson('/api/checkout', [
            'customer_name' => 'Client',
            'customer_phone' => '770000000',
            'customer_email' => 'client@example.com',
            'delivery_region' => 'Dakar',
            'delivery_city' => 'Dakar',
            'delivery_address' => 'Rue 1',
            'delivery_id' => $delivery->id,
            'payment_method' => 'cod',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('stock_unavailable', true)
        ->assertJsonPath('message', 'Le stock de Vase est épuisé.');
});

test('checkout API places a guest cash-on-delivery order and clears its server cart', function () {
    [$token, $delivery] = addCheckoutCartItem();
    $order = Order::create([
        'order_number' => 'KH-000001',
        'customer_name' => 'Client',
        'customer_phone' => '770000000',
        'customer_email' => 'client@example.com',
        'delivery_region' => 'Dakar',
        'delivery_city' => 'Dakar',
        'delivery_address' => 'Rue 1',
        'subtotal' => 24000,
        'delivery_fee' => 1000,
        'total' => 25000,
        'payment_method' => 'cod',
        'payment_status' => 'pending',
        'status' => 'recue',
    ]);
    OrderItem::create([
        'order_id' => $order->id,
        'product_name' => 'Vase',
        'unit_price' => 12000,
        'quantity' => 2,
        'subtotal' => 24000,
    ]);
    $service = Mockery::mock(OrderService::class);
    $service->shouldReceive('createFromCart')->once()->andReturn($order);
    $service->shouldReceive('notifyPlaced')->once();
    $this->app->instance(OrderService::class, $service);

    $this->withHeader('X-Guest-Cart', $token)
        ->postJson('/api/checkout', [
            'customer_name' => 'Client',
            'customer_phone' => '770000000',
            'customer_email' => 'client@example.com',
            'delivery_region' => 'Dakar',
            'delivery_city' => 'Dakar',
            'delivery_address' => 'Rue 1',
            'delivery_id' => $delivery->id,
            'payment_method' => 'cod',
        ])
        ->assertCreated()
        ->assertJsonPath('order.orderNumber', 'KH-000001')
        ->assertJsonPath('order.total', 25000)
        ->assertJsonPath('clear_guest_cart_token', true);

    $this->assertDatabaseMissing('guest_carts', ['token_hash' => hash('sha256', $token)]);
});

test('manual confirmation keeps the order received when stock is insufficient', function () {
    $category = Category::withoutEvents(fn () => Category::create(['name' => 'Décoration', 'slug' => 'decoration']));
    $product = Product::withoutEvents(fn () => Product::create([
        'category_id' => $category->id,
        'name' => 'Vase',
        'slug' => 'vase',
        'price' => 12000,
        'stock' => 0,
        'is_active' => true,
    ]));
    $order = Order::create([
        'order_number' => 'KH-000001',
        'customer_name' => 'Client',
        'customer_phone' => '770000000',
        'customer_email' => 'client@example.com',
        'delivery_region' => 'Dakar',
        'delivery_city' => 'Dakar',
        'delivery_address' => 'Rue 1',
        'subtotal' => 12000,
        'total' => 12000,
        'payment_method' => 'cod',
        'payment_status' => 'pending',
        'status' => 'recue',
    ]);
    OrderItem::create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_name' => $product->name,
        'unit_price' => 12000,
        'quantity' => 1,
        'subtotal' => 12000,
    ]);

    expect(app(OrderService::class)->confirm($order, cancelOnInsufficientStock: false))->toBeFalse()
        ->and($order->fresh()->status)->toBe('recue')
        ->and($product->fresh()->stock)->toBe(0);
});

test('PayTech return URLs route the independent frontend back to payment verification', function () {
    config([
        'services.paytech.key' => 'test-key',
        'services.paytech.secret' => 'test-secret',
        'services.paytech.success_url' => null,
        'services.paytech.cancel_url' => null,
    ]);
    Http::fake([
        'paytech.sn/api/payment/request-payment' => Http::response([
            'success' => 1,
            'redirect_url' => 'https://paytech.example/checkout',
        ]),
    ]);
    $attempt = PaymentAttempt::create([
        'reference' => 'ATT-TESTREF01',
        'customer_name' => 'Client',
        'customer_phone' => '770000000',
        'customer_email' => 'client@example.com',
        'payment_method' => 'wave',
        'subtotal' => 24000,
        'discount' => 0,
        'amount' => 25000,
        'cart_snapshot' => [],
        'delivery_snapshot' => [],
        'status' => 'pending',
    ]);

    $result = app(PayTechService::class)->createPayment($attempt, frontendReturn: true);

    expect($result['success'])->toBeTrue()
        ->and($result['redirect_url'])->toBe('https://paytech.example/checkout');
    Http::assertSent(fn ($request) => str_contains($request['success_url'], 'frontend=1')
        && str_contains($request['cancel_url'], 'frontend=1'));
});
