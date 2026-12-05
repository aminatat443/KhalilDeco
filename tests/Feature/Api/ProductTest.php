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
        $table->text('description')->nullable();
        $table->text('specifications')->nullable();
        $table->text('usage_instructions')->nullable();
        $table->unsignedInteger('price');
        $table->unsignedInteger('old_price')->nullable();
        $table->unsignedInteger('stock')->default(0);
        $table->boolean('is_new')->default(false);
        $table->boolean('is_promo')->default(false);
        $table->boolean('is_featured')->default(false);
        $table->boolean('is_active')->default(true);
        $table->timestamps();
    });

    Schema::create('product_images', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('product_id');
        $table->unsignedBigInteger('product_variant_id')->nullable();
        $table->string('url')->nullable();
        $table->string('alt')->nullable();
        $table->unsignedInteger('sort_order')->default(0);
        $table->timestamps();
    });

    Schema::create('product_variants', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('product_id');
        $table->unsignedBigInteger('color_id')->nullable();
        $table->unsignedBigInteger('size_id')->nullable();
        $table->unsignedInteger('price')->nullable();
        $table->unsignedInteger('stock')->default(0);
        $table->string('sku')->nullable();
        $table->timestamps();
    });

    Schema::create('attributes', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('slug');
        $table->string('type')->default('select');
        $table->integer('sort_order')->default(0);
        $table->timestamps();
    });

    Schema::create('attribute_values', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('attribute_id');
        $table->string('value');
        $table->string('color_code')->nullable();
        $table->integer('sort_order')->default(0);
        $table->timestamps();
    });

    Schema::create('product_variant_attribute_value', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('product_variant_id');
        $table->unsignedBigInteger('attribute_value_id');
        $table->timestamps();
    });

    Schema::create('reviews', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('product_id');
        $table->unsignedBigInteger('user_id');
        $table->unsignedTinyInteger('rating');
        $table->text('comment')->nullable();
        $table->boolean('is_approved')->default(false);
        $table->text('admin_reply')->nullable();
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

    Schema::create('settings', function (Blueprint $table) {
        $table->id();
        $table->string('shop_phone')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('settings');
    Schema::dropIfExists('promotions');
    Schema::dropIfExists('reviews');
    Schema::dropIfExists('product_variant_attribute_value');
    Schema::dropIfExists('attribute_values');
    Schema::dropIfExists('attributes');
    Schema::dropIfExists('product_variants');
    Schema::dropIfExists('product_images');
    Schema::dropIfExists('products');
    Schema::dropIfExists('categories');
});

test('product API returns the product details and inventory data', function () {
    $category = Category::create(['name' => 'Décoration', 'slug' => 'decoration']);
    $product = Product::create([
        'category_id' => $category->id,
        'name' => 'Vase décoratif',
        'slug' => 'vase-decoratif',
        'description' => 'Description du vase.',
        'specifications' => 'Céramique',
        'price' => 18000,
        'stock' => 4,
        'is_active' => true,
    ]);

    $this->getJson('/api/products/vase-decoratif')
        ->assertOk()
        ->assertJsonPath('product.slug', 'vase-decoratif')
        ->assertJsonPath('product.category.slug', 'decoration')
        ->assertJsonPath('product.effectivePrice', 18000)
        ->assertJsonPath('product.inStock', true)
        ->assertJsonPath('product.description', 'Description du vase.')
        ->assertJsonStructure(['product' => ['images', 'attributes', 'variants'], 'reviews', 'relatedProducts']);
});
