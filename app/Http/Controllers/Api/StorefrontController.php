<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StorefrontController extends Controller
{
    public function contact(): JsonResponse
    {
        return response()->json([
            'whatsappPhone' => Setting::current()->shop_phone ?: '76 932 19 02',
        ]);
    }

    public function home(): JsonResponse
    {
        $universes = Category::query()
            ->whereNull('parent_id')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        $navigation = Category::query()
            ->whereNull('parent_id')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->with(['children' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order')])
            ->get();

        $newProducts = $this->productsQuery()
            ->where('is_new', true)
            ->latest()
            ->take(8)
            ->get();

        $promoProducts = $this->productsQuery()
            ->where('is_promo', true)
            ->latest()
            ->take(8)
            ->get();

        $editorials = $universes->mapWithKeys(function (Category $universe) {
            $categoryIds = $universe->children()->pluck('id')->push($universe->id);

            return [
                $universe->slug => $this->productsQuery()
                    ->whereIn('category_id', $categoryIds)
                    ->latest()
                    ->take(4)
                    ->get()
                    ->map(fn (Product $product) => $this->productCard($product)),
            ];
        });

        $heroSlides = $this->productsQuery()
            ->whereHas('images')
            ->orderByDesc('is_featured')
            ->orderByDesc('is_promo')
            ->orderByDesc('is_new')
            ->latest()
            ->take(6)
            ->get()
            ->map(fn (Product $product) => [
                'image' => $this->imageUrl($product->images->first()?->url, 1200, 700, 'fit'),
                'name' => $product->name,
                'price' => $product->price,
                'slug' => $product->slug,
            ]);

        return response()->json([
            'universes' => $universes->map(fn (Category $category) => $this->category($category)),
            'navigation' => $navigation->map(fn (Category $category) => $this->category($category)),
            'newProducts' => $newProducts->map(fn (Product $product) => $this->productCard($product)),
            'promoProducts' => $promoProducts->map(fn (Product $product) => $this->productCard($product)),
            'editorials' => $editorials,
            'heroSlides' => $heroSlides,
            'whatsappPhone' => Setting::query()->whereKey(1)->value('shop_phone'),
        ]);
    }

    public function suggestions(Request $request): JsonResponse
    {
        $term = trim((string) $request->input('q'));

        if ($term === '') {
            return response()->json(['products' => []]);
        }

        $products = Product::query()
            ->where('is_active', true)
            ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($term).'%'])
            ->with(['images' => fn ($query) => $query->orderBy('sort_order')])
            ->latest()
            ->take(6)
            ->get()
            ->map(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'price' => $product->price,
                'image' => $this->imageUrl($product->images->first()?->url, 240, 240),
                'slug' => $product->slug,
            ]);

        return response()->json(['products' => $products]);
    }

    public function search(Request $request): JsonResponse
    {
        $query = Product::query()
            ->where('is_active', true)
            ->with(['images' => fn ($builder) => $builder->orderBy('sort_order')])
            ->withCount('variants')
            ->withRatings();

        if ($request->filled('q')) {
            $term = mb_strtolower((string) $request->input('q'));
            $query->whereRaw('LOWER(name) LIKE ?', ['%'.$term.'%']);
        }

        if ($request->boolean('nouveautes')) {
            $query->where('is_new', true);
        }

        if ($request->boolean('promotions')) {
            $query->where('is_promo', true);
        }

        if ($request->filled('prix_min')) {
            $query->where('price', '>=', (int) $request->input('prix_min'));
        }

        if ($request->filled('prix_max')) {
            $query->where('price', '<=', (int) $request->input('prix_max'));
        }

        match ($request->input('tri')) {
            'prix_croissant' => $query->orderBy('price'),
            'prix_decroissant' => $query->orderByDesc('price'),
            default => $query->latest(),
        };

        $products = $query->paginate(20)->withQueryString();

        return response()->json([
            'query' => $request->input('q'),
            'products' => $products->getCollection()
                ->map(fn (Product $product) => $this->productCard($product)),
            'count' => $products->total(),
            'currentPage' => $products->currentPage(),
            'lastPage' => $products->lastPage(),
            'priceFloor' => 0,
            'priceCeil' => 500000,
            'navigation' => Category::query()
                ->whereNull('parent_id')
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->with(['children' => fn ($builder) => $builder->where('is_active', true)->orderBy('sort_order')])
                ->get()
                ->map(fn (Category $category) => $this->category($category)),
            'whatsappPhone' => Setting::query()->whereKey(1)->value('shop_phone'),
        ]);
    }

    public function catalog(Request $request, Category $category): JsonResponse
    {
        $subCategories = $category->children()->orderBy('name')->get(['id', 'name', 'slug']);
        $categoryIds = $subCategories->pluck('id')->push($category->id);
        $navigation = Category::query()
            ->whereNull('parent_id')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->with(['children' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order')])
            ->get();

        $query = $this->productsQuery()
            ->whereIn('category_id', $categoryIds);

        if ($request->filled('categories') && $subCategories->isNotEmpty()) {
            $selected = collect((array) $request->input('categories'))
                ->filter(fn ($id) => is_numeric($id))
                ->map(fn ($id) => (int) $id)
                ->intersect($subCategories->pluck('id'));

            if ($selected->isNotEmpty()) {
                $query->whereIn('category_id', $selected);
            }
        }

        if ($request->filled('prix_min')) {
            $query->where('price', '>=', (int) $request->input('prix_min'));
        }

        if ($request->filled('prix_max')) {
            $query->where('price', '<=', (int) $request->input('prix_max'));
        }

        if ($request->boolean('nouveautes')) {
            $query->where('is_new', true);
        }

        if ($request->boolean('promotions')) {
            $query->where('is_promo', true);
        }

        match ($request->input('tri')) {
            'prix_croissant' => $query->orderBy('price'),
            'prix_decroissant' => $query->orderByDesc('price'),
            'nouveautes' => $query->orderByDesc('is_new')->latest(),
            default => $query->latest(),
        };

        $products = $query->paginate(20)->withQueryString();

        return response()->json([
            'category' => [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
                'parent' => $category->parent()->first(['id', 'name', 'slug']),
            ],
            'navigation' => $navigation->map(fn (Category $item) => $this->category($item)),
            'subCategories' => $subCategories,
            'products' => $products->getCollection()
                ->map(fn (Product $product) => $this->productCard($product)),
            'count' => $products->total(),
            'currentPage' => $products->currentPage(),
            'lastPage' => $products->lastPage(),
            'perPage' => $products->perPage(),
            'priceFloor' => 0,
            'priceCeil' => 500000,
            'whatsappPhone' => Setting::query()->whereKey(1)->value('shop_phone'),
        ]);
    }

    private function productsQuery()
    {
        return Product::query()
            ->where('is_active', true)
            ->with(['images' => fn ($query) => $query->orderBy('sort_order')])
            ->withCount('variants')
            ->withRatings();
    }

    private function category(Category $category): array
    {
        return [
            'id' => $category->id,
            'name' => $category->name,
            'slug' => $category->slug,
            'children' => $category->relationLoaded('children')
                ? $category->children->map(fn (Category $child) => [
                    'id' => $child->id,
                    'name' => $child->name,
                    'slug' => $child->slug,
                ])->values()
                : [],
        ];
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

    private function imageUrl(?string $image, int $width, ?int $height = null, string $crop = 'fill'): ?string
    {
        $image = img_url($image, $width, $height, $crop);

        if (! $image || preg_match('~^(https?:)?//~i', $image) === 1) {
            return $image;
        }

        return url($image);
    }
}
