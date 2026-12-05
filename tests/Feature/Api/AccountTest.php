<?php

use App\Enums\Role;
use App\Http\Middleware\CheckBlockedIp;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductReturn;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->withoutMiddleware(CheckBlockedIp::class);

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->timestamp('email_verified_at')->nullable();
        $table->string('password');
        $table->rememberToken();
        $table->string('role')->default('client');
        $table->unsignedBigInteger('role_id')->nullable();
        $table->boolean('is_active')->default(true);
        $table->timestamp('last_login_at')->nullable();
        $table->timestamps();
    });

    Schema::create('personal_access_tokens', function (Blueprint $table) {
        $table->id();
        $table->morphs('tokenable');
        $table->text('name');
        $table->string('token', 64)->unique();
        $table->text('abilities')->nullable();
        $table->timestamp('last_used_at')->nullable();
        $table->timestamp('expires_at')->nullable()->index();
        $table->timestamps();
    });

    Schema::create('addresses', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->string('label')->nullable();
        $table->string('full_name');
        $table->string('phone');
        $table->string('region');
        $table->string('city');
        $table->string('quartier')->nullable();
        $table->string('address');
        $table->string('instructions')->nullable();
        $table->boolean('is_default')->default(false);
        $table->timestamps();
    });

    Schema::create('orders', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->string('customer_name')->nullable();
        $table->string('customer_email');
        $table->string('customer_phone');
        $table->string('order_number');
        $table->string('status');
        $table->string('payment_method')->nullable();
        $table->string('payment_status')->nullable();
        $table->unsignedInteger('subtotal')->default(0);
        $table->unsignedInteger('delivery_fee')->default(0);
        $table->unsignedInteger('discount')->default(0);
        $table->unsignedInteger('total')->default(0);
        $table->string('delivery_zone')->nullable();
        $table->boolean('is_in_store')->default(false);
        $table->string('delivery_address')->nullable();
        $table->string('delivery_quartier')->nullable();
        $table->string('delivery_city')->nullable();
        $table->string('delivery_region')->nullable();
        $table->text('admin_notes')->nullable();
        $table->timestamps();
    });

    Schema::create('order_items', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('order_id');
        $table->string('product_name');
        $table->string('variant_label')->nullable();
        $table->unsignedInteger('quantity')->default(1);
        $table->unsignedInteger('subtotal')->default(0);
        $table->timestamps();
    });

    Schema::create('returns', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('order_item_id');
        $table->string('reason')->nullable();
        $table->string('status');
        $table->string('description')->nullable();
        $table->timestamps();
    });

    Schema::create('payments', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('order_id');
        $table->string('provider')->nullable();
        $table->string('gateway')->nullable();
        $table->string('transaction_id')->nullable();
        $table->unsignedInteger('amount')->default(0);
        $table->string('status');
        $table->text('raw_response')->nullable();
        $table->timestamp('paid_at')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('payments');
    Schema::dropIfExists('returns');
    Schema::dropIfExists('order_items');
    Schema::dropIfExists('orders');
    Schema::dropIfExists('addresses');
    Schema::dropIfExists('personal_access_tokens');
    Schema::dropIfExists('users');
});

test('authenticated account API returns profile and stores the default address', function () {
    $user = User::create([
        'name' => 'Test Client',
        'email' => 'client@example.com',
        'password' => 'password',
        'role' => Role::Client,
        'is_active' => true,
    ]);
    $token = $user->createToken('test')->plainTextToken;

    $this->withToken($token)
        ->getJson('/api/account')
        ->assertOk()
        ->assertJsonPath('user.name', 'Test Client')
        ->assertJsonPath('user.isStaff', false)
        ->assertJsonPath('recentOrders', []);

    $this->withToken($token)
        ->putJson('/api/account/address', [
            'full_name' => 'Test Client',
            'phone' => '770000000',
            'region' => 'Dakar',
            'city' => 'Dakar',
            'address' => 'Rue 1',
        ])
        ->assertOk()
        ->assertJsonPath('message', 'Votre adresse de livraison a été enregistrée.');

    $this->assertDatabaseHas('addresses', [
        'user_id' => $user->id,
        'phone' => '770000000',
        'is_default' => true,
    ]);

    $order = Order::create([
        'user_id' => $user->id,
        'customer_email' => 'client@example.com',
        'customer_phone' => '770000000',
        'order_number' => 'KD-1001',
        'status' => 'livree',
        'total' => 12000,
    ]);
    $item = OrderItem::create([
        'order_id' => $order->id,
        'product_name' => 'Vase décoratif',
        'quantity' => 1,
    ]);
    ProductReturn::create([
        'order_item_id' => $item->id,
        'status' => 'demandee',
        'description' => 'Article endommagé',
    ]);

    $this->withToken($token)
        ->getJson('/api/account/returns')
        ->assertOk()
        ->assertJsonPath('returns.0.productName', 'Vase décoratif')
        ->assertJsonPath('returns.0.orderNumber', 'KD-1001')
        ->assertJsonPath('returns.0.status', 'Demandé')
        ->assertJsonPath('returns.0.description', 'Article endommagé');
});

test('authenticated customer can browse only their orders and submit a return from the API', function () {
    $customer = User::create([
        'name' => 'Client',
        'email' => 'client@example.com',
        'password' => 'password',
        'role' => Role::Client,
        'is_active' => true,
    ]);
    $outsider = User::create([
        'name' => 'Autre client',
        'email' => 'other@example.com',
        'password' => 'password',
        'role' => Role::Client,
        'is_active' => true,
    ]);
    $token = $customer->createToken('test')->plainTextToken;
    $order = Order::create([
        'user_id' => $customer->id,
        'customer_name' => 'Client',
        'customer_email' => $customer->email,
        'customer_phone' => '770000000',
        'order_number' => 'KD-2001',
        'status' => 'livree',
        'payment_method' => 'cod',
        'payment_status' => 'paid',
        'subtotal' => 12000,
        'delivery_fee' => 1000,
        'total' => 13000,
        'delivery_city' => 'Dakar',
        'delivery_region' => 'Dakar',
    ]);
    $item = OrderItem::create([
        'order_id' => $order->id,
        'product_name' => 'Lampe artisanale',
        'variant_label' => 'Naturel',
        'quantity' => 1,
        'subtotal' => 12000,
    ]);
    Order::create([
        'user_id' => $outsider->id,
        'customer_email' => $outsider->email,
        'customer_phone' => '770000001',
        'order_number' => 'KD-2002',
        'status' => 'recue',
        'total' => 5000,
    ]);

    $this->withToken($token)
        ->getJson('/api/account/orders')
        ->assertOk()
        ->assertJsonCount(1, 'orders')
        ->assertJsonPath('orders.0.orderNumber', 'KD-2001')
        ->assertJsonPath('orders.0.canRequestReturn', true)
        ->assertJsonPath('pagination.total', 1);

    $this->withToken($token)
        ->getJson("/api/account/orders/{$order->id}")
        ->assertOk()
        ->assertJsonPath('order.items.0.productName', 'Lampe artisanale')
        ->assertJsonPath('order.items.0.variantLabel', 'Naturel')
        ->assertJsonPath('order.paymentMethod', 'À la livraison')
        ->assertJsonPath('order.canRequestOrderReturn', true)
        ->assertJsonPath('order.invoiceUrl', fn ($url) => str_contains($url, '/commandes/'.$order->id.'/facture'));

    $this->withToken($token)
        ->getJson("/api/account/orders/{$order->id}/status")
        ->assertOk()
        ->assertJsonPath('status', 'livree')
        ->assertJsonPath('payment_status', 'paid');

    $this->withToken($token)
        ->postJson('/api/account/returns', [
            'order_item_id' => $item->id,
            'reason' => 'defaut',
            'description' => 'La lampe ne fonctionne pas.',
        ])
        ->assertCreated()
        ->assertJsonPath('status', 'demandee');

    $this->withToken($token)
        ->getJson("/api/account/orders/{$order->id}")
        ->assertOk()
        ->assertJsonPath('order.items.0.return.status', 'Demandé')
        ->assertJsonPath('order.items.0.canRequestReturn', false);

    $this->withToken($token)
        ->getJson('/api/account/orders/'.$outsider->orders()->value('id'))
        ->assertForbidden();

    $outsiderOrderId = $outsider->orders()->value('id');
    $this->withToken($token)
        ->postJson("/api/account/orders/{$outsiderOrderId}/payment/retry")
        ->assertForbidden();

    $returnOrder = Order::create([
        'user_id' => $customer->id,
        'customer_email' => $customer->email,
        'customer_phone' => '770000000',
        'order_number' => 'KD-2003',
        'status' => 'livree',
        'payment_method' => 'cod',
        'payment_status' => 'paid',
        'total' => 10000,
    ]);
    foreach (['Tapis', 'Coussin'] as $name) {
        OrderItem::create([
            'order_id' => $returnOrder->id,
            'product_name' => $name,
            'quantity' => 1,
            'subtotal' => 5000,
        ]);
    }

    $this->withToken($token)
        ->postJson("/api/account/orders/{$returnOrder->id}/return", [
            'reason' => 'description',
            'description' => 'Ne correspond pas à la description.',
        ])
        ->assertCreated()
        ->assertJsonPath('message', 'Votre demande de retour a bien été enregistrée.');

    $this->assertDatabaseCount('returns', 3);

    $this->withToken($token)
        ->postJson("/api/account/orders/{$returnOrder->id}/return", [
            'reason' => 'description',
        ])
        ->assertStatus(409);
});
