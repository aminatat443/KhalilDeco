<?php

use App\Http\Middleware\CheckBlockedIp;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Setting;
use App\Services\PublicContentPublisher;
use Cloudinary\Cloudinary;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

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
        $table->decimal('price', 12, 2)->default(0);
        $table->decimal('old_price', 12, 2)->nullable();
        $table->unsignedInteger('stock')->default(0);
        $table->boolean('is_active')->default(true);
        $table->boolean('is_new')->default(false);
        $table->boolean('is_promo')->default(false);
        $table->boolean('is_featured')->default(false);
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
        $table->unsignedInteger('stock')->default(0);
        $table->timestamps();
    });

    Schema::create('reviews', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('product_id');
        $table->boolean('is_approved')->default(false);
        $table->unsignedTinyInteger('rating')->default(5);
        $table->timestamps();
    });

    Schema::create('settings', function (Blueprint $table) {
        $table->id();
        $table->string('shop_name')->default('KhalilShop');
        $table->string('shop_phone')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('reviews');
    Schema::dropIfExists('product_variants');
    Schema::dropIfExists('product_images');
    Schema::dropIfExists('products');
    Schema::dropIfExists('categories');
    Schema::dropIfExists('settings');
});

test('public storefront contact API returns the configured WhatsApp number', function () {
    Setting::create(['shop_phone' => '+221 77 123 45 67']);

    $this->getJson('/api/storefront/contact')
        ->assertOk()
        ->assertJsonPath('whatsappPhone', '+221 77 123 45 67');
});

test('public storefront contact API uses the default WhatsApp number when unset', function () {
    Setting::create(['shop_phone' => null]);

    $this->getJson('/api/storefront/contact')
        ->assertOk()
        ->assertJsonPath('whatsappPhone', '76 932 19 02');
});

test('product image URLs are built from the Cloudinary public ID stored in the database', function () {
    app()->instance(
        Cloudinary::class,
        new Cloudinary('cloudinary://key:secret@test-cloud')
    );

    $image = new ProductImage([
        'url' => 'http://localhost/storage/products/vase.jpg',
        'public_id' => 'products/vase',
    ]);

    expect(product_image_url($image, 500, 625))
        ->toContain('https://res.cloudinary.com/test-cloud/image/upload/')
        ->toContain('products/vase');
});

test('new Laravel settings persist the default WhatsApp number', function () {
    $this->getJson('/api/storefront/contact')
        ->assertOk()
        ->assertJsonPath('whatsappPhone', '76 932 19 02');

    $this->assertDatabaseHas('settings', [
        'id' => 1,
        'shop_phone' => '76 932 19 02',
    ]);
});

test('catalog API applies category and collection filters and returns product cards', function () {
    $category = Category::create(['name' => 'Décoration', 'slug' => 'decoration']);
    $subCategory = Category::create(['name' => 'Vases', 'slug' => 'vases', 'parent_id' => $category->id]);
    $outsideCategory = Category::create(['name' => 'Éclairage', 'slug' => 'eclairage']);

    Product::create([
        'category_id' => $subCategory->id,
        'name' => 'Vase récent',
        'slug' => 'vase-recent',
        'price' => 12000,
        'stock' => 4,
        'is_active' => true,
        'is_new' => true,
    ]);

    Product::create([
        'category_id' => $subCategory->id,
        'name' => 'Vase ancien',
        'slug' => 'vase-ancien',
        'price' => 9000,
        'is_active' => true,
    ]);

    Product::create([
        'category_id' => $outsideCategory->id,
        'name' => 'Lampe récente',
        'slug' => 'lampe-recente',
        'price' => 5000,
        'is_active' => true,
        'is_new' => true,
    ]);

    $this->getJson('/api/catalog/decoration?categories%5B%5D='.$subCategory->id.'&nouveautes=1&tri=prix_croissant')
        ->assertOk()
        ->assertJsonPath('category.slug', 'decoration')
        ->assertJsonPath('count', 1)
        ->assertJsonPath('currentPage', 1)
        ->assertJsonPath('products.0.slug', 'vase-recent')
        ->assertJsonPath('products.0.inStock', true)
        ->assertJsonStructure(['navigation', 'subCategories', 'priceFloor', 'priceCeil', 'whatsappPhone']);
});

test('search API applies the query and filters and returns paginated product cards', function () {
    $category = Category::create(['name' => 'Décoration', 'slug' => 'decoration']);

    Product::create([
        'category_id' => $category->id,
        'name' => 'Grand vase',
        'slug' => 'grand-vase',
        'price' => 18000,
        'is_active' => true,
        'is_promo' => true,
    ]);

    Product::create([
        'category_id' => $category->id,
        'name' => 'Petit vase',
        'slug' => 'petit-vase',
        'price' => 9000,
        'is_active' => true,
        'is_promo' => true,
    ]);

    Product::create([
        'category_id' => $category->id,
        'name' => 'Lampe',
        'slug' => 'lampe',
        'price' => 12000,
        'is_active' => true,
        'is_promo' => true,
    ]);

    $this->getJson('/api/search?q=VASE&promotions=1&prix_min=10000&tri=prix_croissant')
        ->assertOk()
        ->assertJsonPath('query', 'VASE')
        ->assertJsonPath('count', 1)
        ->assertJsonPath('currentPage', 1)
        ->assertJsonPath('products.0.slug', 'grand-vase')
        ->assertJsonPath('products.0.inStock', false)
        ->assertJsonStructure(['navigation', 'priceFloor', 'priceCeil', 'whatsappPhone']);
});

test('public content publisher copies product images to R2 and publishes a frontend snapshot', function () {
    $category = Category::create(['name' => 'Décoration', 'slug' => 'decoration']);
    $product = Product::create([
        'category_id' => $category->id,
        'name' => 'Vase',
        'slug' => 'vase',
        'price' => 12000,
        'is_active' => true,
        'is_featured' => true,
    ]);

    Storage::fake('public')->put('products/vase.jpg', 'image content');
    $image = ProductImage::create([
        'product_id' => $product->id,
        'url' => 'http://localhost/storage/products/vase.jpg',
        'sort_order' => 0,
    ]);

    config([
        'filesystems.disks.r2.bucket' => 'public-media',
        'filesystems.disks.r2.url' => 'https://media.example.test',
        'filesystems.disks.r2.endpoint' => 'https://account.r2.cloudflarestorage.com',
        'filesystems.disks.r2.key' => 'test-key',
        'filesystems.disks.r2.secret' => 'test-secret',
    ]);
    Storage::fake('r2');
    $imageKey = "media/products/{$product->id}/{$image->id}.jpg";
    Storage::disk('r2')->put($imageKey, 'stale image content');
    Storage::disk('r2')->put('public-content.json', json_encode([
        'products' => array_fill(0, 10, []),
        'home' => ['navigation' => [['slug' => 'one'], ['slug' => 'two'], ['slug' => 'three']]],
    ]));

    $publisher = app(PublicContentPublisher::class);
    expect($publisher->publish(overwriteMedia: true))->toBeFalse()
        ->and(Storage::disk('r2')->get($imageKey))->toBe('stale image content');

    expect($publisher->publish(overwriteMedia: true, allowShrink: true))->toBeTrue();
    Storage::disk('r2')->assertExists($imageKey);
    expect(Storage::disk('r2')->get($imageKey))->toBe('image content');

    $content = json_decode(Storage::disk('r2')->get('public-content.json'), true);

    expect($content['products']['vase']['product']['images'][0]['main'])
        ->toContain($imageKey)
        ->and($content['home']['heroSlides'][0]['image'])
        ->toContain($imageKey);
});
