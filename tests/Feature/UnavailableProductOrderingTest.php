<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A product marked unavailable is still on the shelf — the shopper can find
 * it, see that it is out of stock and join the back-in-stock list — but it
 * must never interrupt what can actually be bought.
 *
 * So every endpoint that answers with products puts the available ones first
 * and the paused ones last, whatever else it sorts by. These pin that rule on
 * each read path, because they are separate queries that could each forget it.
 */
class UnavailableProductOrderingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A product with the translation row the storefront reads its name from.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function product(string $slug, array $overrides = []): Product
    {
        $product = Product::create(array_merge([
            'slug' => $slug,
            'sku' => strtoupper(str_replace('-', '', $slug)),
            'price' => 500,
            'stock' => 5,
            'is_active' => true,
            'is_available' => true,
        ], $overrides));

        $product->translations()->create([
            'locale' => 'fr',
            'slug' => $slug,
            'name' => ucfirst(str_replace('-', ' ', $slug)),
            'description' => 'Un parfum.',
        ]);

        return $product;
    }

    /**
     * @return array<int, int>
     */
    private function listingIds(string $url): array
    {
        return collect($this->getJson($url)->assertOk()->json('data'))
            ->pluck('id')
            ->all();
    }

    private function admin(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));
    }

    /**
     * The unavailable product is built to win each sort on its own terms:
     * lower price ascending, higher price descending, earlier name, newer
     * creation, newer id. Only asking availability first can put it last.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function sortProvider(): array
    {
        return [
            'default' => ['', []],
            'newest' => ['?sort=newest', []],
            'price ascending' => ['?sort=price_asc', ['price' => 100]],
            'price descending' => ['?sort=price_desc', ['price' => 900]],
            'name' => ['?sort=name', []],
        ];
    }

    /**
     * @param  array<string, mixed>  $unavailableOverrides
     */
    #[DataProvider('sortProvider')]
    public function test_unavailable_products_come_last_whatever_the_sort(
        string $query,
        array $unavailableOverrides,
    ): void {
        $available = $this->product('musc-blanc');
        $unavailable = $this->product('ambre-noir', array_merge(
            $unavailableOverrides,
            ['is_available' => false],
        ));

        $this->assertSame(
            [$available->id, $unavailable->id],
            $this->listingIds('/api/fr/products'.$query),
        );
    }

    public function test_search_puts_unavailable_matches_last(): void
    {
        $available = $this->product('oud-blanc');
        $unavailable = $this->product('oud-noir', ['is_available' => false]);

        $this->assertSame(
            [$available->id, $unavailable->id],
            $this->listingIds('/api/fr/search?q=oud'),
        );
    }

    public function test_offers_put_unavailable_products_last(): void
    {
        $available = $this->product('musc-blanc', [
            'price' => 400,
            'compare_at_price' => 500,
        ]);
        $unavailable = $this->product('ambre-noir', [
            'price' => 400,
            'compare_at_price' => 500,
            'is_available' => false,
        ]);

        $this->assertSame(
            [$available->id, $unavailable->id],
            $this->listingIds('/api/fr/offers'),
        );
    }

    public function test_a_brand_page_puts_unavailable_products_last(): void
    {
        $brand = Brand::create(['name' => 'Ibraq', 'slug' => 'ibraq']);

        $available = $this->product('musc-blanc', ['brand_id' => $brand->id]);
        $unavailable = $this->product('ambre-noir', [
            'brand_id' => $brand->id,
            'is_available' => false,
        ]);

        $this->assertSame(
            [$available->id, $unavailable->id],
            $this->listingIds('/api/fr/brands/ibraq'),
        );
    }

    public function test_a_category_page_puts_unavailable_products_last(): void
    {
        $category = Category::create(['slug' => 'parfums']);

        $available = $this->product('musc-blanc');
        $unavailable = $this->product('ambre-noir', ['is_available' => false]);

        $available->categories()->attach($category->id);
        $unavailable->categories()->attach($category->id);

        $this->assertSame(
            [$available->id, $unavailable->id],
            $this->listingIds('/api/fr/categories/parfums'),
        );
    }

    public function test_related_products_put_unavailable_siblings_last(): void
    {
        $brand = Brand::create(['name' => 'Ibraq', 'slug' => 'ibraq']);

        $main = $this->product('signature-oud', ['brand_id' => $brand->id]);
        $available = $this->product('musc-blanc', ['brand_id' => $brand->id]);
        // The paused sibling has sold more, so sales alone would put it first.
        $unavailable = $this->product('ambre-noir', [
            'brand_id' => $brand->id,
            'sales_count' => 50,
            'is_available' => false,
        ]);

        $related = collect(
            $this->getJson('/api/fr/products/'.$main->slug)
                ->assertOk()
                ->json('related'),
        )->pluck('id')->all();

        $this->assertSame([$available->id, $unavailable->id], $related);
    }

    public function test_the_product_feed_puts_unavailable_items_last(): void
    {
        config(['chamma.storefront_url' => 'https://chammastore.com']);

        $available = $this->product('musc-blanc');
        $unavailable = $this->product('ambre-noir', ['is_available' => false]);

        $xml = $this->get('/api/fr/products.xml')->assertOk()->getContent();

        $availableAt = strpos($xml, '<g:id>'.$available->id.'</g:id>');
        $unavailableAt = strpos($xml, '<g:id>'.$unavailable->id.'</g:id>');

        $this->assertIsInt($availableAt);
        $this->assertIsInt($unavailableAt);
        $this->assertLessThan($unavailableAt, $availableAt);
    }

    public function test_the_admin_products_list_puts_unavailable_products_last(): void
    {
        $this->admin();

        $available = $this->product('musc-blanc');
        $unavailable = $this->product('ambre-noir', ['is_available' => false]);

        $ids = collect($this->getJson('/api/admin/products')->assertOk()->json('data'))
            ->pluck('id')
            ->all();

        $this->assertSame([$available->id, $unavailable->id], $ids);
    }

    public function test_the_waitlist_product_filter_puts_unavailable_products_last(): void
    {
        $this->admin();

        $available = $this->product('musc-blanc');
        $unavailable = $this->product('ambre-noir', ['is_available' => false]);

        $ids = collect($this->getJson('/api/admin/waitlist')->assertOk()->json('products'))
            ->pluck('id')
            ->all();

        $this->assertSame([$available->id, $unavailable->id], $ids);
    }

    public function test_the_dashboard_low_stock_list_puts_unavailable_products_last(): void
    {
        $this->admin();

        $available = $this->product('musc-blanc', ['stock' => 2]);
        // Lower stock, so stock alone would put the paused product first.
        $unavailable = $this->product('ambre-noir', [
            'stock' => 1,
            'is_available' => false,
        ]);

        $ids = collect($this->getJson('/api/admin/dashboard')->assertOk()->json('low_stock_products'))
            ->pluck('id')
            ->all();

        $this->assertSame([$available->id, $unavailable->id], $ids);
    }
}
