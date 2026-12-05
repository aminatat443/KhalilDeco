<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\Review;
use App\Models\Setting;
use App\Services\ProductService;
use App\Services\PromotionService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    public function __construct(
        private readonly ProductService $products,
        private readonly PromotionService $promotions,
    ) {
    }

    public function show(Request $request, Product $product): JsonResponse
    {
        if ($request->bearerToken() && ! $request->user('sanctum')) {
            abort(401, 'Votre session a expiré. Reconnectez-vous.');
        }

        $product->load([
            'images' => fn ($query) => $query->orderBy('sort_order'),
            'variants.attributeValues.attribute',
            'variants.images' => fn ($query) => $query->orderBy('sort_order'),
            'category',
        ]);

        $selectorAttributes = $product->variants
            ->flatMap(fn ($variant) => $variant->attributeValues)
            ->groupBy('attribute_id')
            ->map(function ($values) {
                $attribute = $values->first()->attribute;

                return [
                    'id' => $attribute->id,
                    'name' => $attribute->name,
                    'type' => $attribute->type,
                    'sortOrder' => $attribute->sort_order,
                    'values' => $values->unique('id')->sortBy('sort_order')->values()->map(fn ($value) => [
                        'id' => $value->id,
                        'value' => $value->value,
                        'colorCode' => $value->color_code,
                    ])->values(),
                ];
            })
            ->sortBy('sortOrder')
            ->values();

        $galleryImages = fn ($images) => $images->map(fn ($image) => [
            'main' => $this->imageUrl($image->url, 800, 560),
            'thumb' => $this->imageUrl($image->url, 160, 160),
            'alt' => $image->alt ?? $product->name,
        ])->values();

        $reviews = $product->reviews()
            ->where('is_approved', true)
            ->with('user:id,name')
            ->latest()
            ->get();
        $user = $request->user('sanctum');
        $myReview = $user
            ? $product->reviews()->where('user_id', $user->id)->first()
            : null;

        return response()->json([
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'description' => $product->description,
                'specifications' => $product->specifications,
                'usageInstructions' => $product->usage_instructions,
                'price' => $product->price,
                'effectivePrice' => $this->promotions->effectivePrice($product),
                'oldPrice' => $product->old_price,
                'stock' => $product->stock,
                'isNew' => $product->is_new,
                'isPromo' => $product->is_promo,
                'category' => [
                    'name' => $product->category->name,
                    'slug' => $product->category->slug,
                ],
                'images' => $galleryImages($product->images),
                'favoriteImage' => $this->imageUrl($product->images->first()?->url, 500, 625),
                'attributes' => $selectorAttributes,
                'variants' => $product->variants->map(fn ($variant) => [
                    'id' => $variant->id,
                    'stock' => $variant->stock,
                    'values' => $variant->attributeValues->pluck('id')->values(),
                    'images' => $galleryImages($variant->images),
                ])->values(),
                'hasVariantImages' => $product->variants->contains(fn ($variant) => $variant->images->isNotEmpty()),
                'inStock' => $this->products->isInStock($product),
            ],
            'reviews' => $reviews->map(fn (Review $review) => [
                'id' => $review->id,
                'name' => $review->user->name,
                'initials' => Str::of($review->user->name)->explode(' ')->map(fn ($part) => mb_substr($part, 0, 1))->take(2)->join(''),
                'rating' => $review->rating,
                'comment' => $review->comment,
                'adminReply' => $review->admin_reply,
            ]),
            'rating' => $product->displayRating($reviews->isNotEmpty() ? round($reviews->avg('rating'), 1) : null),
            'reviewCount' => $product->displayReviewsCount($reviews->count()),
            'averageRating' => $reviews->isNotEmpty() ? round($reviews->avg('rating'), 1) : null,
            'myReview' => $myReview ? [
                'id' => $myReview->id,
                'rating' => $myReview->rating,
                'comment' => $myReview->comment,
                'isApproved' => $myReview->is_approved,
                'createdAt' => $myReview->created_at->toISOString(),
                'canEdit' => $user->can('update', $myReview),
            ] : null,
            'relatedProducts' => $this->relatedProducts($product)->map(fn (Product $related) => $this->productCard($related)),
            'navigation' => $this->navigation(),
            'whatsappPhone' => Setting::query()->whereKey(1)->value('shop_phone'),
        ]);
    }

    public function storeReview(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        $user = $request->user();
        $existing = $product->reviews()->where('user_id', $user->id)->first();

        if ($existing && ! $user->can('update', $existing)) {
            return response()->json([
                'message' => 'Le délai de 30 minutes pour modifier votre avis est dépassé.',
            ], 422);
        }

        $product->reviews()->updateOrCreate(
            ['user_id' => $user->id],
            ['rating' => $data['rating'], 'comment' => $data['comment'] ?? null, 'is_approved' => false]
        );

        return response()->json([
            'message' => 'Merci pour votre avis ! Il sera visible après modération.',
        ]);
    }

    public function destroyReview(Request $request, Product $product): JsonResponse
    {
        $review = $product->reviews()->where('user_id', $request->user()->id)->firstOrFail();

        if (! $request->user()->can('delete', $review)) {
            abort(403);
        }

        $review->delete();

        return response()->json(['message' => 'Votre avis a été supprimé.']);
    }

    private function navigation()
    {
        return Category::query()
            ->whereNull('parent_id')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->with(['children' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order')])
            ->get()
            ->map(fn (Category $category) => [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
                'children' => $category->children->map(fn (Category $child) => [
                    'id' => $child->id,
                    'name' => $child->name,
                    'slug' => $child->slug,
                ]),
            ]);
    }

    private function relatedProducts(Product $product, int $limit = 12): Collection
    {
        $base = fn () => Product::query()
            ->where('is_active', true)
            ->where('id', '!=', $product->id)
            ->with(['images' => fn ($query) => $query->orderBy('sort_order')])
            ->withCount('variants')
            ->withRatings();

        $related = $base()->where('category_id', $product->category_id)->inRandomOrder()->take($limit)->get();

        if ($related->count() < $limit && $product->category?->parent_id) {
            $siblingCategoryIds = $product->category->parent->children()->pluck('id');
            $related = $related->concat(
                $base()->whereIn('category_id', $siblingCategoryIds)
                    ->whereNotIn('id', $related->pluck('id'))
                    ->inRandomOrder()
                    ->take($limit - $related->count())
                    ->get()
            );
        }

        if ($related->count() < $limit) {
            $related = $related->concat(
                $base()->whereNotIn('id', $related->pluck('id'))
                    ->inRandomOrder()
                    ->take($limit - $related->count())
                    ->get()
            );
        }

        return $related;
    }

    private function productCard(Product $product): array
    {
        return [
            'id' => $product->id,
            'name' => $product->name,
            'slug' => $product->slug,
            'price' => $product->price,
            'oldPrice' => $product->old_price,
            'image' => $this->imageUrl($product->images->first()?->url, 500, 625),
            'rating' => $product->displayRating(
                $product->reviews_avg_rating !== null ? (float) $product->reviews_avg_rating : null
            ),
            'reviewCount' => $product->displayReviewsCount((int) $product->reviews_count),
        ];
    }

    private function imageUrl(?string $image, int $width, int $height): ?string
    {
        $image = img_url($image, $width, $height);

        if (! $image || preg_match('~^(https?:)?//~i', $image) === 1) {
            return $image;
        }

        return url($image);
    }
}
