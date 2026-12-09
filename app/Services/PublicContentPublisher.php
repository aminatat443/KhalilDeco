<?php

namespace App\Services;

use App\Http\Controllers\Api\StorefrontController;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class PublicContentPublisher
{
    public const CONTENT_KEY = 'public-content.json';

    public function isConfigured(): bool
    {
        $disk = config('filesystems.disks.r2');

        return filled($disk['bucket'] ?? null)
            && filled($disk['url'] ?? null)
            && filled($disk['endpoint'] ?? null)
            && filled($disk['key'] ?? null)
            && filled($disk['secret'] ?? null);
    }

    public function publish(bool $uploadMedia = true, bool $overwriteMedia = false, bool $allowShrink = false): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        $images = ProductImage::query()
            ->whereHas('product', fn ($query) => $query->where('is_active', true))
            ->get();
        $imageUrls = [];

        foreach ($images as $image) {
            $key = $this->imageKey($image);
            $imageUrls[$image->id] = Storage::disk('r2')->url($key);
        }

        $products = Product::query()
            ->where('is_active', true)
            ->with(['category', 'images' => fn ($query) => $query->orderBy('sort_order')])
            ->withCount('variants')
            ->withSum('variants as variants_stock', 'stock')
            ->withRatings()
            ->latest()
            ->get();

        $productContent = $products->mapWithKeys(function (Product $product) use ($imageUrls) {
            $images = $product->images
                ->map(fn (ProductImage $image) => [
                    'main' => $imageUrls[$image->id] ?? null,
                    'thumb' => $imageUrls[$image->id] ?? null,
                    'alt' => $image->alt ?? $product->name,
                ])
                ->filter(fn (array $image) => $image['main'] !== null)
                ->values();
            $primaryImage = $images->first()['main'] ?? null;

            return [$product->slug => [
                'product' => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'slug' => $product->slug,
                    'description' => $product->description,
                    'specifications' => $product->specifications,
                    'usageInstructions' => $product->usage_instructions,
                    'price' => $product->price,
                    'effectivePrice' => $product->price,
                    'oldPrice' => $product->old_price,
                    'stock' => 0,
                    'isNew' => $product->is_new,
                    'isPromo' => $product->is_promo,
                    'category' => [
                        'id' => $product->category?->id,
                        'name' => $product->category?->name ?? '',
                        'slug' => $product->category?->slug ?? '',
                    ],
                    'images' => $images,
                    'favoriteImage' => $primaryImage,
                    'attributes' => [],
                    'variants' => [],
                    'hasVariantImages' => false,
                    'inStock' => (int) ($product->variants_count > 0 ? $product->variants_stock : $product->stock) > 0,
                ],
                'reviews' => [],
                'rating' => $product->displayRating(
                    $product->reviews_avg_rating !== null ? (float) $product->reviews_avg_rating : null
                ),
                'reviewCount' => $product->displayReviewsCount((int) $product->reviews_count),
                'averageRating' => $product->reviews_avg_rating !== null
                    ? round((float) $product->reviews_avg_rating, 1)
                    : null,
                'myReview' => null,
                'relatedProducts' => [],
            ]];
        });

        $home = app(StorefrontController::class)->home()->getData(true);
        $cardsBySlug = $products->mapWithKeys(function (Product $product) use ($imageUrls) {
            $image = $product->images->first();

            return [$product->slug => [
                'id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'price' => $product->price,
                'oldPrice' => $product->old_price,
                'image' => $image ? ($imageUrls[$image->id] ?? null) : null,
                'inStock' => (int) ($product->variants_count > 0 ? $product->variants_stock : $product->stock) > 0,
                'rating' => $product->displayRating(
                    $product->reviews_avg_rating !== null ? (float) $product->reviews_avg_rating : null
                ),
                'reviewCount' => $product->displayReviewsCount((int) $product->reviews_count),
            ]];
        });

        foreach (['newProducts', 'promoProducts'] as $collection) {
            $home[$collection] = collect($home[$collection] ?? [])
                ->map(fn (array $product) => $cardsBySlug[$product['slug']] ?? $product)
                ->all();
        }

        foreach ($home['editorials'] ?? [] as $slug => $editorial) {
            $home['editorials'][$slug] = collect($editorial)
                ->map(fn (array $product) => $cardsBySlug[$product['slug']] ?? $product)
                ->all();
        }

        $primaryImagesBySlug = $products->mapWithKeys(function (Product $product) use ($imageUrls) {
            $image = $product->images->first();

            return [$product->slug => $image ? ($imageUrls[$image->id] ?? null) : null];
        });

        $home['heroSlides'] = collect($home['heroSlides'] ?? [])
            ->map(function (array $slide) use ($primaryImagesBySlug) {
                $slide['image'] = $primaryImagesBySlug[$slide['slug']] ?? $slide['image'];

                return $slide;
            })
            ->all();

        $content = [
            'version' => 1,
            'generatedAt' => now()->toIso8601String(),
            'home' => $home,
            'products' => $productContent,
        ];
        $json = json_encode($content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        if (! $allowShrink && $this->wouldCauseCatastrophicShrink($content)) {
            Log::warning('Publication R2 ignorée : le catalogue semble incomplet.', [
                'products' => count($content['products']),
                'categories' => count($content['home']['navigation'] ?? []),
            ]);

            return false;
        }

        if ($uploadMedia) {
            foreach ($images as $image) {
                $key = $this->imageKey($image);
                if ($overwriteMedia || ! Storage::disk('r2')->exists($key)) {
                    $this->uploadImage($image, $key);
                }
            }
        }

        if (! Storage::disk('r2')->put(self::CONTENT_KEY, $json, [
            'visibility' => 'public',
            'ContentType' => 'application/json; charset=utf-8',
            'CacheControl' => 'no-cache, no-store, must-revalidate',
        ])) {
            throw new RuntimeException('Impossible de publier public-content.json dans Cloudflare R2.');
        }

        return true;
    }

    private function wouldCauseCatastrophicShrink(array $content): bool
    {
        $disk = Storage::disk('r2');
        if (! $disk->exists(self::CONTENT_KEY)) {
            return false;
        }

        try {
            $previous = json_decode($disk->get(self::CONTENT_KEY), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('Le snapshot public existant dans R2 est invalide.', previous: $exception);
        }

        $previousProductCount = count($previous['products'] ?? []);
        $nextProductCount = count($content['products'] ?? []);
        $previousCategoryCount = count($previous['home']['navigation'] ?? []);
        $nextCategoryCount = count($content['home']['navigation'] ?? []);

        return ($previousProductCount >= 5 && $nextProductCount < $previousProductCount / 2)
            || ($previousCategoryCount >= 3 && $nextCategoryCount < $previousCategoryCount / 2);
    }

    public function publishImage(ProductImage $image): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        if (! $image->product()->where('is_active', true)->exists()) {
            return $this->publish(false);
        }

        $key = $this->imageKey($image);
        if (! Storage::disk('r2')->exists($key)) {
            $this->uploadImage($image, $key);
        }

        return $this->publish(false);
    }

    private function imageKey(ProductImage $image): string
    {
        $extension = strtolower(pathinfo((string) parse_url($image->url ?? '', PHP_URL_PATH), PATHINFO_EXTENSION));
        $extension = preg_match('/^[a-z0-9]{1,8}$/', $extension) ? $extension : 'jpg';

        return "media/products/{$image->product_id}/{$image->id}.{$extension}";
    }

    private function uploadImage(ProductImage $image, string $key): void
    {
        $contents = $this->imageContents($image);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: 'application/octet-stream';

        if (! Storage::disk('r2')->put($key, $contents, [
            'visibility' => 'public',
            'ContentType' => $mime,
            'CacheControl' => 'public, max-age=31536000, immutable',
        ])) {
            throw new RuntimeException("Impossible de transférer l'image produit {$image->id} vers R2.");
        }
    }

    private function imageContents(ProductImage $image): string
    {
        if ($image->public_id) {
            return Storage::disk('cloudinary')->get($image->public_id);
        }

        $path = (string) parse_url($image->url ?? '', PHP_URL_PATH);
        if (preg_match('~/(?:storage/)?products/(.+)$~', $path, $matches)) {
            $relativePath = 'products/'.rawurldecode(basename($matches[1]));
            if (Storage::disk('public')->exists($relativePath)) {
                return Storage::disk('public')->get($relativePath);
            }
        }

        if (preg_match('~^https?://~i', $image->url ?? '') !== 1) {
            throw new RuntimeException("L'image produit {$image->id} n'a pas de source lisible.");
        }

        return Http::timeout(30)->get($image->url)->throw()->body();
    }
}
