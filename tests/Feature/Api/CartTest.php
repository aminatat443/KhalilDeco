<?php

use App\Http\Middleware\CheckBlockedIp;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->withoutMiddleware(CheckBlockedIp::class);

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

    Schema::create('guest_carts', function (Blueprint $table) {
        $table->id();
        $table->string('token_hash', 64)->unique();
        $table->json('items');
        $table->timestamp('expires_at')->index();
        $table->timestamps();
    });

    Schema::create('cart_handoffs', function (Blueprint $table) {
        $table->id();
        $table->string('token_hash', 64)->unique();
        $table->unsignedBigInteger('guest_cart_id')->nullable();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->json('items');
        $table->string('destination', 16)->default('checkout');
        $table->timestamp('expires_at')->index();
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('cart_handoffs');
    Schema::dropIfExists('guest_carts');
    Schema::dropIfExists('promotions');
    Schema::dropIfExists('product_variants');
    Schema::dropIfExists('product_images');
    Schema::dropIfExists('products');
    Schema::dropIfExists('categories');
});

test('guest cart uses an opaque token and server-calculated prices', function () {
    $category = Category::create(['name' => 'Décoration', 'slug' => 'decoration']);
    $product = Product::create([
        'category_id' => $category->id,
        'name' => 'Vase',
        'slug' => 'vase',
        'price' => 12000,
        'stock' => 10,
        'is_active' => true,
    ]);

    $initial = $this->getJson('/api/cart')->assertOk()->assertJsonPath('count', 0);
    $token = $initial->json('guest_cart_token');
    expect($token)->toBeString()->toHaveLength(64);

    $this->withHeader('X-Guest-Cart', $token)
        ->postJson('/api/cart/items', ['product_id' => $product->id, 'quantity' => 2, 'price' => 1])
        ->assertOk()
        ->assertJsonPath('count', 2)
        ->assertJsonPath('subtotal', 24000)
        ->assertJsonPath('items.0.unit_price', 12000)
        ->assertJsonPath('items.0.slug', 'vase')
        ->assertJsonMissingPath('guest_cart_token');

    $this->withHeader('X-Guest-Cart', $token)
        ->getJson('/api/cart')
        ->assertOk()
        ->assertJsonPath('count', 2)
        ->assertJsonPath('subtotal', 24000);

    $handoff = $this->withHeader('X-Guest-Cart', $token)
        ->postJson('/api/cart/handoff', ['destination' => 'checkout'])
        ->assertOk()
        ->assertJsonStructure(['url']);

    $handoffUrl = $handoff->json('url');
    expect($handoffUrl)->toContain('/panier/transfert/');
    preg_match('~/panier/transfert/([^/?]+)~', $handoffUrl, $matches);

    config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
    $this->get('/panier/transfert/'.$matches[1])
        ->assertRedirect(route('checkout.index'))
        ->assertSessionHas('cart', [$product->id.':0' => 2]);

    $this->get('/panier/transfert/'.$matches[1])->assertNotFound();

    $cartHandoff = $this->withHeader('X-Guest-Cart', $token)
        ->postJson('/api/cart/handoff', ['destination' => 'cart'])
        ->assertOk();
    preg_match('~/panier/transfert/([^/?]+)~', $cartHandoff->json('url'), $cartMatches);

    $this->get('/panier/transfert/'.$cartMatches[1])
        ->assertRedirect(route('cart.index'))
        ->assertSessionHas('cart', [$product->id.':0' => 2]);
});

test('guest cart rejects products with no available stock', function () {
    $category = Category::create(['name' => 'Décoration', 'slug' => 'decoration']);
    $product = Product::create([
        'category_id' => $category->id,
        'name' => 'Vase',
        'slug' => 'vase',
        'price' => 12000,
        'stock' => 0,
        'is_active' => true,
    ]);

    $token = $this->getJson('/api/cart')->json('guest_cart_token');

    $this->withHeader('X-Guest-Cart', $token)
        ->postJson('/api/cart/items', ['product_id' => $product->id])
        ->assertUnprocessable()
        ->assertJsonPath('stock_unavailable', true)
        ->assertJsonPath('message', 'Le stock de Vase est épuisé.');
});
