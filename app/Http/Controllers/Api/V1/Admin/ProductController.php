<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Concerns\HasSingleName;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ProductRequest;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductTranslation;
use App\Services\CatalogService;
use App\Services\HomeService;
use App\Services\ImageLibrary;
use App\Services\RestockNotifier;
use App\Services\WaitlistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    use HasSingleName;

    /** Mirrors the `sku` column width, leaving room for a `-2` collision suffix. */
    private const SKU_MAX = 60;

    public function __construct(
        private readonly ImageLibrary $images,
        private readonly WaitlistService $waitlist,
        private readonly RestockNotifier $restockNotifier,
        private readonly HomeService $homes,
        private readonly CatalogService $catalog,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Product::query()
            ->with(['translations', 'images', 'brand', 'categories', 'variants'])
            // Products the shop can sell lead the list; the paused ones sit
            // beneath them however recently they were edited.
            ->orderByDesc('is_available')
            // The bottle the owner just put back on the shelf leads the list,
            // ahead of whatever was merely touched last. NULL sorts last on a
            // descending order in both MySQL and SQLite, so products that have
            // never come back keep the edited-last order beneath them.
            ->orderByDesc('restocked_at')
            ->orderByDesc('updated_at');

        if ($search = trim((string) $request->query('search'))) {
            $query->search($search);
        }

        if ($request->filled('brand')) {
            $query->whereHas('brand', fn ($q) => $q->where('slug', $request->query('brand')));
        }

        if ($request->filled('category')) {
            $query->whereHas('categories', fn ($q) => $q->where('slug', $request->query('category')));
        }

        if ($request->has('active')) {
            $query->where('is_active', filter_var($request->query('active'), FILTER_VALIDATE_BOOLEAN));
        }

        return AdminProductResource::collection(
            $query->paginate((int) config('chamma.catalog.admin_per_page'))->withQueryString()
        );
    }

    public function show(Product $product): JsonResponse
    {
        $product->load(['translations', 'images', 'brand', 'categories', 'variants']);

        return response()->json(['product' => new AdminProductResource($product)]);
    }

    public function store(ProductRequest $request): JsonResponse
    {
        $product = DB::transaction(function () use ($request) {
            $product = Product::create($this->attributes($request));

            $this->syncTranslations($product, $request);
            $this->syncImages($product, $request, isNew: true);
            $this->syncCategories($product, $request);
            $this->syncVariants($product, $request);

            return $product;
        });

        // Refresh so column defaults that were not submitted (is_active and
        // friends) are reflected in the response.
        $product->refresh();

        $this->flushStorefrontCaches();

        return response()->json([
            'product' => new AdminProductResource($product->load(['translations', 'images', 'brand', 'categories', 'variants'])),
        ], 201);
    }

    public function update(ProductRequest $request, Product $product): JsonResponse
    {
        // Read before the write: whether this save is a restock depends on the
        // value that is about to be replaced.
        $wasAvailable = $product->in_stock;

        DB::transaction(function () use ($request, $product) {
            $product->update($this->attributes($request));

            $this->syncTranslations($product, $request);
            $this->syncImages($product, $request);
            $this->syncCategories($product, $request);
            $this->syncVariants($product, $request);
        });

        $this->announceRestock($product, $wasAvailable);
        $this->settleTheOrdersContaining($product);
        $this->flushStorefrontCaches();

        return response()->json([
            'product' => new AdminProductResource($product->fresh(['translations', 'images', 'brand', 'categories', 'variants'])),
        ]);
    }

    /**
     * The benefit of the delivered orders that contain this product follows
     * its purchase price.
     *
     * The cost of an order is settled when the sale happens, and the owner
     * rectifies a purchase price afterwards often enough — a supplier's
     * invoice, a price they had from memory — that the benefit they read on
     * the order has to follow the correction rather than keep the figure the
     * product had that day.
     *
     * Only the settled orders are touched: an order that has not been
     * delivered is settled when it is, and it reads the price as it stands
     * then.
     */
    private function settleTheOrdersContaining(Product $product): void
    {
        $orders = Order::query()
            ->where('status', OrderStatus::Delivered)
            ->whereHas('items', fn ($q) => $q->where('product_id', $product->id))
            ->pluck('id');

        if ($orders->isEmpty()) {
            return;
        }

        DB::table('order_items')
            ->whereIn('order_id', $orders)
            ->where('product_id', $product->id)
            ->update(['unit_cost' => (float) $product->cost_price]);
    }

    /**
     * Take a size off the list for good.
     *
     * A discontinued 100 ml is not a size the owner wants to keep choosing on
     * every order. Removing it here does not touch the orders that named it:
     * the line keeps the name it was written with, which is what the history
     * means.
     *
     * The size is named rather than numbered: an order remembers the name it
     * was sold under, not the row it came from, and the name is unique within
     * the product.
     */
    public function destroyVariant(Product $product, string $variant): JsonResponse
    {
        $model = $product->variants()->where('name', trim($variant))->first();

        if (! $model) {
            return response()->json(['message' => __('api.errors.not_found')], 404);
        }

        $model->delete();

        $this->flushStorefrontCaches();

        return response()->json([
            'product' => new AdminProductResource(
                $product->fresh(['translations', 'images', 'brand', 'categories', 'variants'])
            ),
        ]);
    }

    public function destroy(Product $product): JsonResponse
    {
        DB::transaction(function () use ($product) {
            // The gallery belongs to this product alone: uploaded filenames are
            // hashed and never shared, and a duplicate starts with no images.
            // The product itself is soft-deleted so order history keeps
            // referring to it — but leaving the files behind would keep bytes
            // (and their thumbnails) the shop can no longer reach.
            foreach ($product->images()->get() as $image) {
                $this->images->delete($image->path);
                $image->delete();
            }

            $product->delete();
        });

        $this->flushStorefrontCaches();

        return response()->json(['message' => 'deleted']);
    }

    public function restore(int $product): JsonResponse
    {
        $model = Product::withTrashed()->findOrFail($product);
        $model->restore();

        $this->flushStorefrontCaches();

        return response()->json(['product' => new AdminProductResource($model->load(['translations', 'images', 'brand', 'categories', 'variants']))]);
    }

    public function toggle(Product $product): JsonResponse
    {
        $product->update(['is_active' => ! $product->is_active]);

        $this->flushStorefrontCaches();

        return response()->json([
            'product' => new AdminProductResource($product->fresh(['translations', 'images', 'brand', 'categories', 'variants'])),
        ]);
    }

    /**
     * The other half of the pair: the product stays on the shelf, it is just
     * labelled out of stock until it is switched back.
     */
    /**
     * Out of stock, or back in it.
     *
     * Without a body it flips: the products list has a button that says
     * which way it will go. With one it sets the state — "mark this out of
     * stock" says what it means, and says it the same way twice.
     */
    public function toggleAvailability(Product $product, Request $request): JsonResponse
    {
        $wasAvailable = $product->in_stock;

        $available = $request->has('available')
            ? (bool) $request->boolean('available')
            : ! $product->is_available;

        $product->update(['is_available' => $available]);

        $this->announceRestock($product, $wasAvailable);
        $this->flushStorefrontCaches();

        return response()->json([
            'product' => new AdminProductResource($product->fresh(['translations', 'images', 'brand', 'categories', 'variants'])),
        ]);
    }

    /**
     * Every storefront read this write can change is cached: the homepage
     * payload (shelves, tiles, categories) and the listing bounds. One helper
     * so the six write paths cannot drift apart on which caches they drop.
     *
     * Bounds do not read stock or availability, so the availability toggle
     * over-flushes them — deliberately: two uniform calls are cheaper to keep
     * correct than six remembered subsets.
     */
    private function flushStorefrontCaches(): void
    {
        $this->homes->flush();
        $this->catalog->flush();
    }

    /**
     * Tell the owner that people were waiting on this, the moment it became
     * buyable again.
     *
     * Fires only on the unavailable -> available edge, not on every save of an
     * available product. Re-pricing a perfume that was never unavailable should
     * not re-send the same numbers, and an admin editing a product's description
     * once a week would otherwise turn into a weekly email to every customer on
     * the list.
     *
     * The same edge is what "came back to stock" means to the listings, so the
     * moment is recorded here before the waitlist is read: a product nobody was
     * waiting for is still a product that came back, and both the storefront's
     * default listing and the panel's products list lead with the one that came
     * back most recently.
     *
     * Uses `defer` for the same reason the order alert does: this runs after an
     * admin action has already been committed, so a slow or broken SMTP host
     * must not hold up the response the owner is waiting on. The notifier
     * swallows its own failures, and it leaves the entries outstanding either
     * way, so a failed alert costs the owner nothing except a retry.
     */
    private function announceRestock(Product $product, bool $wasAvailable): void
    {
        if ($wasAvailable || ! $product->in_stock) {
            return;
        }

        $product->forceFill(['restocked_at' => now()])->save();

        $waiting = $this->waitlist->pendingFor($product);

        if ($waiting->isEmpty()) {
            return;
        }

        defer(fn () => $this->restockNotifier->notifyRestocked($product, $waiting));
    }

    /**
     * Categories live on a pivot, so they are replaced rather than written as a
     * column.
     *
     * Only touched when the key is actually present. An admin bundle from
     * before this change never sends `category_ids`, and syncing on its absence
     * would quietly strip the categories off every product it saved while the
     * two halves of a deploy were on different versions.
     */
    private function syncCategories(Product $product, ProductRequest $request): void
    {
        if (! $request->has('category_ids')) {
            return;
        }

        $product->categories()->sync($request->validated('category_ids') ?? []);
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(ProductRequest $request): array
    {
        $data = $request->safe()->only([
            'brand_id', 'sku', 'slug', 'price', 'cost_price',
            'compare_at_price', 'stock', 'size', 'gender', 'gtin', 'has_variants',
            'is_active', 'is_available', 'is_featured',
        ]);

        $productId = $request->route('product')?->id;

        // The admin form no longer has a reference field. On create, derive one
        // from the name; on update, keep whatever the product already carries.
        if (blank($data['sku'] ?? null)) {
            unset($data['sku']);

            if ($productId === null) {
                $data['sku'] = $this->uniqueSku($request->validated()['name']);
            }
        }

        // A barcode the admin cleared: on create nothing to store, on update the
        // stored one is kept — the same "blank means unchanged" rule as the sku.
        if (blank($data['gtin'] ?? null)) {
            unset($data['gtin']);
        }

        foreach (['has_variants', 'is_active', 'is_available', 'is_featured'] as $flag) {
            // Coerce submitted checkboxes, but let the column default apply when
            // the admin says nothing, so a new product is not silently hidden.
            if ($request->exists($flag) && $request->input($flag) !== null) {
                $data[$flag] = $request->boolean($flag);
            } else {
                unset($data[$flag]);
            }
        }

        // `slug` is nullable, so it is simply absent from the validated array
        // when the admin leaves it blank. The URL then follows the single name,
        // which is what a shopper would type, and only falls back to the SKU.
        $data['slug'] = $this->uniqueSlug(
            $data['slug'] ?? $request->validated()['name'] ?? $data['sku'],
            $productId,
        );

        // These columns are NOT NULL with a default, and the request rules accept
        // null so a blank form field validates — write the column default rather
        // than letting a NULL reach the database.
        foreach (['gender' => 'unisex', 'rating' => 0, 'rating_count' => 0] as $field => $default) {
            if (array_key_exists($field, $data) && $data[$field] === null) {
                $data[$field] = $default;
            }
        }

        return $data;
    }

    /**
     * References stay ASCII, uppercase and stable, and are only ever generated.
     *
     * A name that transliterates to nothing (a purely non-Latin name) falls back
     * to a random code. Soft-deleted rows are checked too: their reference still
     * occupies the unique index, so reusing one would fail at the database.
     */
    private function uniqueSku(string $source, ?int $ignoreId = null): string
    {
        $base = Str::upper(Str::limit(Str::slug($source), self::SKU_MAX - 8, ''))
            ?: 'CHAMMA-'.Str::upper(Str::random(6));
        $sku = $base;
        $suffix = 2;

        while (Product::withTrashed()
            ->where('sku', $sku)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists()) {
            $sku = $base.'-'.$suffix++;
        }

        return $sku;
    }

    /**
     * Slugs stay ASCII and stable; localised slugs live on the translations.
     */
    private function uniqueSlug(string $source, ?int $ignoreId = null): string
    {
        $base = Str::slug($source) ?: 'product';
        $slug = $base;
        $suffix = 2;

        while (Product::withTrashed()
            ->where('slug', $slug)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    /**
     * One name, written across the translation rows, plus the copy for each
     * language that was actually filled in.
     *
     * Rows that already exist keep their own localized slug; only the fallback
     * row receives the single-language copy. A brand-new product gets a row per
     * language so every locale resolves, each with a slug derived from the name.
     */
    private function syncTranslations(Product $product, ProductRequest $request): void
    {
        $name = $request->validated()['name'];

        $this->syncCanonicalName(
            $product,
            $name,
            fn (string $locale) => [
                'slug' => $this->uniqueTranslationSlug(null, $name, $locale, $product->id),
                'description' => '',
            ],
        );

        $copy = [];
        foreach (['description', 'short_description', 'meta_title', 'meta_description'] as $field) {
            if ($request->exists($field)) {
                // The column is NOT NULL, so a cleared description is stored empty.
                $copy[$field] = $field === 'description' ? ($request->input($field) ?? '') : $request->input($field);
            }
        }

        $this->syncCanonicalCopy($product, $copy);

        $this->syncLocalizedCopy($product, $request->validated());
    }

    /**
     * Per-language copy, written to the row that actually serves that language.
     *
     * A locale is written only when the admin submitted a key for it, so a
     * language left blank keeps whatever it already had, and a language cleared
     * on purpose falls through to the others: `HasTranslations::translated()`
     * treats an empty value as missing rather than as copy to show.
     *
     * Only configured locales are considered, so a stray key in the payload
     * cannot create a translation row that no storefront URL would ever reach.
     */
    private function syncLocalizedCopy(Product $product, array $validated): void
    {
        $long = is_array($validated['descriptions'] ?? null) ? $validated['descriptions'] : [];
        $short = is_array($validated['short_descriptions'] ?? null) ? $validated['short_descriptions'] : [];

        foreach (array_keys(config('chamma.locales')) as $locale) {
            $copy = [];

            if (array_key_exists($locale, $long)) {
                // NOT NULL: a cleared description is stored empty, not null.
                $copy['description'] = is_string($long[$locale]) ? $long[$locale] : '';
            }

            if (array_key_exists($locale, $short)) {
                $copy['short_description'] = is_string($short[$locale]) ? $short[$locale] : null;
            }

            if ($copy === []) {
                continue;
            }

            $product->translations()->where('locale', $locale)->first()?->update($copy);
        }
    }

    private function uniqueTranslationSlug(?string $slug, string $name, string $locale, int $productId): string
    {
        $base = Str::slug($slug ?: $name) ?: 'produit';
        $candidate = $base;
        $suffix = 2;

        while (ProductTranslation::query()
            ->where('locale', $locale)
            ->where('slug', $candidate)
            ->where('product_id', '!=', $productId)
            ->exists()) {
            $candidate = $base.'-'.$suffix++;
        }

        return $candidate;
    }

    /**
     * Images: admin uploads (already stored paths) and/or generated artwork.
     */
    private function syncImages(Product $product, ProductRequest $request, bool $isNew = false): void
    {
        $paths = array_values(array_filter($request->input('images', []) ?? []));

        if ($isNew && $paths === [] && $request->filled('artwork.shape')) {
            $paths = $this->images->productGallery($product->slug, array_merge(
                ['label' => $product->brand?->name ?? config('chamma.name')],
                $request->input('artwork')
            ));
        }

        foreach ($request->input('remove_images', []) as $imageId) {
            $image = $product->images()->whereKey($imageId)->first();

            if ($image) {
                $this->images->delete($image->path);
                $image->delete();
            }
        }

        $existing = $product->images()->pluck('path')->all();

        foreach (array_diff($paths, $existing) as $index => $path) {
            $product->images()->create([
                'path' => $path,
                'alt' => $product->name(),
                'is_primary' => $index === 0 && ! $product->images()->exists(),
                'position' => $index,
            ]);
        }
    }

    private function syncVariants(Product $product, ProductRequest $request): void
    {
        $variants = $request->input('variants', []);
        if (! is_array($variants)) {
            $variants = [];
        }

        $product->variants()->delete();

        $position = 0;
        foreach ($variants as $variant) {
            $name = trim((string) ($variant['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $product->variants()->create([
                'name' => $name,
                'position' => $position++,
            ]);
        }
    }
}
