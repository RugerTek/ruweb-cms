<?php

namespace Tests\Feature;

use App\Connectors\ConnectorRegistry;
use App\Models\Locale;
use App\Models\McpApiKey;
use App\Models\Media;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Taxonomy;
use App\Models\User;
use App\Services\Connectors\ConnectorOperations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/**
 * «Que el bot consulte los productos» (docs/operations/connectors.md#amiba-product-search): the read-only product
 * search an Amiba function calls (`GET /api/amiba/products?q=…`, header `X-Ruweb-Key`). Amiba renders the model's
 * text into the URL without escaping, so the query is read tolerantly from the raw query string; every refusal is
 * JSON that tells the model not to make anything up.
 */
class AmibaProductSearchTest extends TestCase
{
    use RefreshDatabase;

    private const HANDLE = '0192f7c4-1a2b-7c3d-8e4f-0123456789ab';

    private const PATH = '/api/amiba/products';

    private User $admin;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        Locale::updateOrCreate(['code' => 'es'], ['name' => 'Español', 'is_base' => true, 'is_active' => true, 'is_public' => true, 'sort_order' => 0]);
        Locale::updateOrCreate(['code' => 'en'], ['name' => 'English', 'is_base' => false, 'is_active' => true, 'is_public' => true, 'sort_order' => 1]);
        Setting::updateOrCreate(['key' => 'site_name'], ['value' => 'Vivero Demo', 'type' => 'string', 'group' => 'general']);
        Setting::clearCache();
        $this->useShop('catalog');
        $this->admin = User::factory()->create(['role' => 'admin']);
        $operations = app(ConnectorOperations::class);
        $operations->updateSettings($this->admin, 'amiba_chat', ['handle' => self::HANDLE, 'products_search' => true], null);
        $operations->activate($this->admin, 'amiba_chat');
        $this->key = (string) app(ConnectorRegistry::class)->record('amiba_chat')->plainToken();
        RateLimiter::clear('amiba-products:amiba_chat');
    }

    /** A request as Amiba sends it: the raw query string exactly as given (nothing re-encoded), the key with a leading space. */
    private function ask(string $rawQuery = '', ?string $key = null, string $ip = '20.1.2.3'): TestResponse
    {
        $headers = $key === '' ? [] : ['X-Ruweb-Key' => ' '.($key ?? $this->key)];

        return $this->flushHeaders()
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->withHeaders($headers)
            ->get(self::PATH.($rawQuery === '' ? '' : '?'.$rawQuery));
    }

    private function product(array $attributes): Product
    {
        return Product::create($attributes + [
            'title' => 'Producto',
            'slug' => 'producto-'.uniqid(),
            'status' => 'published',
            'published_at' => now()->subHour(),
            'locale' => 'es',
        ]);
    }

    private function assertRefusal(TestResponse $response, int $status): void
    {
        $response->assertStatus($status)->assertHeader('Content-Type', 'application/json');
        $this->assertSame([], $response->json('products'));
        $this->assertStringContainsString('No inventes', (string) $response->json('message'));
        $this->assertStringNotContainsString($this->key, $response->getContent());
    }

    public function test_the_key_is_required_in_the_header_and_trimmed(): void
    {
        $this->product(['title' => 'Monstera deliciosa', 'slug' => 'monstera', 'price_amount' => 85000]);

        $this->assertRefusal($this->ask('q=monstera', ''), 404);
        $this->assertRefusal($this->ask('q=monstera', str_repeat('a', 48)), 404);
        // The key in the URL is not accepted: it would end up in access logs.
        $this->assertRefusal($this->ask('key='.$this->key.'&q=monstera', ''), 404);

        $response = $this->ask('q=monstera')->assertOk()->assertHeader('Content-Type', 'application/json')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertSame(['ok', 'Vivero Demo', 'monstera', 1], [$response->json('status'), $response->json('site'), $response->json('query'), $response->json('total')]);
        $this->assertSame('Monstera deliciosa', $response->json('products.0.name'));
        $this->assertEmpty($response->headers->getCookies(), 'No session or cookie for a machine call.');
    }

    public function test_a_connector_turned_off_or_a_rotated_key_answers_404(): void
    {
        $old = $this->key;
        $new = app(ConnectorOperations::class)->rotateToken($this->admin, 'amiba_chat');
        $this->assertRefusal($this->ask('q=x', $old), 404);
        $this->ask('q=x', $new)->assertOk();

        app(ConnectorOperations::class)->deactivate($this->admin, 'amiba_chat');
        $this->assertRefusal($this->ask('q=x', $new), 404);
    }

    public function test_the_switch_off_answers_403_and_says_not_to_invent(): void
    {
        $revision = app(ConnectorOperations::class)->revision(app(ConnectorRegistry::class)->record('amiba_chat'));
        app(ConnectorOperations::class)->updateSettings($this->admin, 'amiba_chat', ['products_search' => false], $revision);

        $response = $this->ask('q=monstera');
        $this->assertRefusal($response, 403);
        $this->assertSame('products_search_off', $response->json('status'));
    }

    public function test_the_shop_turned_off_answers_clearly(): void
    {
        $this->product(['title' => 'Monstera', 'slug' => 'monstera', 'price_amount' => 85000]);
        $this->useShop('off');

        $response = $this->ask('q=monstera')->assertOk();
        $this->assertSame(['shop_off', []], [$response->json('status'), $response->json('products')]);
        $this->assertStringContainsString('No inventes', (string) $response->json('message'));
        $this->assertStringNotContainsString('Monstera', $response->getContent());
    }

    public function test_only_live_products_of_the_base_language(): void
    {
        $live = $this->product(['title' => 'Helecho vivo', 'slug' => 'helecho']);
        $this->product(['title' => 'Helecho borrador', 'slug' => 'helecho-b', 'status' => 'draft', 'published_at' => null]);
        $this->product(['title' => 'Helecho futuro', 'slug' => 'helecho-f', 'published_at' => now()->addDay()]);
        $this->product(['title' => 'Helecho vencido', 'slug' => 'helecho-v', 'expires_at' => now()->subMinute()]);
        $this->product(['title' => 'Helecho fern', 'slug' => 'fern', 'locale' => 'en', 'translation_group_id' => $live->translation_group_id]);

        $response = $this->ask('q=helecho')->assertOk();
        $this->assertSame(['Helecho vivo'], array_column($response->json('products'), 'name'));
        $this->assertSame(1, $response->json('total'));

        // Empty query: the latest live products, still no drafts.
        $this->assertSame(['Helecho vivo'], array_column($this->ask('q=')->assertOk()->json('products'), 'name'));
        $this->assertSame(['Helecho vivo'], array_column($this->ask()->assertOk()->json('products'), 'name'));
    }

    public function test_a_product_has_readable_prices_stock_without_quantities_variants_link_and_image(): void
    {
        $image = Media::create(['filename' => 'monstera.jpg', 'original_filename' => 'monstera.jpg', 'path' => 'media/2026/12/monstera.jpg', 'mime_type' => 'image/jpeg', 'extension' => 'jpg', 'size' => 1000, 'disk' => 'public']);
        $monstera = $this->product(['title' => 'Monstera deliciosa', 'slug' => 'monstera-deliciosa', 'has_variants' => true, 'track_stock' => true, 'stock' => 0,
            'excerpt' => '<p>Planta de interior de hojas grandes. '.str_repeat('Muy linda. ', 40).'</p>']);
        $monstera->attachMedia($image->id, 'featured_image');
        $monstera->variants()->create(['name' => 'Chica', 'price_amount' => 85000, 'stock' => 37, 'order' => 1]);
        $monstera->variants()->create(['name' => 'Mediana', 'price_amount' => 120000, 'stock' => 0, 'order' => 2]);
        $this->product(['title' => 'Maceta sin precio', 'slug' => 'maceta', 'track_stock' => true, 'stock' => 0]);
        $this->product(['title' => 'Maceta en oferta', 'slug' => 'maceta-oferta', 'price_amount' => 200000, 'compare_at_price_amount' => 250000, 'track_stock' => true, 'stock' => 3, 'allow_backorder' => false]);
        $this->product(['title' => 'Maceta por encargo', 'slug' => 'maceta-encargo', 'price_amount' => 50000, 'track_stock' => true, 'stock' => 0, 'allow_backorder' => true]);

        $response = $this->ask('q=monstera')->assertOk();
        $product = $response->json('products.0');
        $this->assertSame(['name', 'price', 'currency', 'price_text', 'before_price_text', 'available', 'stock_text', 'variants', 'summary', 'url', 'image'], array_keys($product));
        $this->assertSame([85000, 'PYG', 'desde Gs. 85.000', null, true, 'Hay stock'], [$product['price'], $product['currency'], $product['price_text'], $product['before_price_text'], $product['available'], $product['stock_text']]);
        $this->assertSame(['Chica - Gs. 85.000', 'Mediana - Gs. 120.000 (sin stock)'], $product['variants']);
        $this->assertSame('http://localhost:8000/productos/monstera-deliciosa', $product['url']);
        $this->assertStringStartsWith('http://localhost:8000/', (string) $product['image']);
        $this->assertStringEndsWith('monstera.jpg', (string) $product['image']);
        $this->assertStringStartsWith('Planta de interior de hojas grandes.', $product['summary']);
        $this->assertLessThanOrEqual(200, mb_strlen($product['summary']));
        $this->assertStringNotContainsString('<p>', $product['summary']);
        $this->assertSame('http://localhost:8000/productos?q=monstera', $response->json('more_url'));
        $this->assertStringContainsString('No inventes', (string) $response->json('note'));
        // Never the quantity in stock.
        $this->assertStringNotContainsString('37', $response->getContent());
        $this->assertArrayNotHasKey('stock', $product);

        $byName = collect($this->ask('q=maceta')->assertOk()->json('products'))->keyBy('name');
        $this->assertSame([null, 'Consultar precio', false, 'Sin stock', []], [$byName['Maceta sin precio']['price'], $byName['Maceta sin precio']['price_text'], $byName['Maceta sin precio']['available'], $byName['Maceta sin precio']['stock_text'], $byName['Maceta sin precio']['variants']]);
        $this->assertSame([200000, 'Gs. 200.000', 'Gs. 250.000', true], [$byName['Maceta en oferta']['price'], $byName['Maceta en oferta']['price_text'], $byName['Maceta en oferta']['before_price_text'], $byName['Maceta en oferta']['available']]);
        $this->assertTrue($byName['Maceta por encargo']['available']);
        $this->assertNull($byName['Maceta sin precio']['image']);

        // With variants, the previous price is the cheapest variant's, and each variant on sale says so.
        $sale = $this->product(['title' => 'Helecho en oferta', 'slug' => 'helecho-oferta', 'has_variants' => true]);
        $sale->variants()->create(['name' => 'Chico', 'price_amount' => 85000, 'compare_at_price_amount' => 100000, 'order' => 1]);
        $sale->variants()->create(['name' => 'Grande', 'price_amount' => 150000, 'order' => 2]);
        $onSale = $this->ask('q=helecho')->assertOk()->json('products.0');
        $this->assertSame(['desde Gs. 85.000', 'Gs. 100.000'], [$onSale['price_text'], $onSale['before_price_text']]);
        $this->assertSame(['Chico - Gs. 85.000 (antes Gs. 100.000)', 'Grande - Gs. 150.000'], $onSale['variants']);
    }

    public function test_the_limit_is_five_by_default_and_ten_at_most(): void
    {
        foreach (range(1, 12) as $i) {
            $this->product(['title' => 'Cactus '.$i, 'slug' => 'cactus-'.$i, 'published_at' => now()->subMinutes(100 - $i)]);
        }

        $this->assertCount(5, $this->ask('q=cactus')->json('products'));
        $this->assertSame(12, $this->ask('q=cactus')->json('total'));
        $this->assertCount(10, $this->ask('limit=50&q=cactus')->json('products'));
        $this->assertCount(3, $this->ask('limit=3&q=cactus')->json('products'));
        $this->assertCount(5, $this->ask('limit=abc&q=cactus')->json('products'));
        // The limit written after the text (Amiba's other order) is understood and not searched for.
        $response = $this->ask('q=cactus&limit=2');
        $this->assertSame(['cactus', 2], [$response->json('query'), count($response->json('products'))]);
        // Empty query: the latest published first.
        $this->assertSame('Cactus 12', $this->ask('q=')->json('products.0.name'));
    }

    public function test_the_search_ignores_case_accents_plurals_and_finds_brands_categories_and_variants(): void
    {
        $this->product(['title' => 'Jabón de coco', 'slug' => 'jabon']);
        $planta = $this->product(['title' => 'Planta colgante', 'slug' => 'planta']);
        $marca = $this->product(['title' => 'Tierra fértil', 'slug' => 'tierra']);
        $brand = Taxonomy::create(['type' => 'brand', 'name' => 'Huertá', 'slug' => 'huerta', 'locale' => 'es']);
        $marca->taxonomies()->attach($brand->id);
        $category = Taxonomy::create(['type' => 'category', 'name' => 'Suculentas', 'slug' => 'suculentas', 'locale' => 'es']);
        $planta->taxonomies()->attach($category->id);
        $variante = $this->product(['title' => 'Maceta', 'slug' => 'maceta', 'has_variants' => true]);
        $variante->variants()->create(['name' => 'Terracota', 'price_amount' => 10000, 'order' => 1]);

        $names = fn (string $raw) => array_column($this->ask($raw)->assertOk()->json('products'), 'name');
        $this->assertSame(['Jabón de coco'], $names('q=JABON'));
        $this->assertSame(['Jabón de coco'], $names('q=jab%C3%B3n'));
        $this->assertSame(['Planta colgante'], $names('q=plantas'));
        $this->assertSame(['Tierra fértil'], $names('q=huerta'));
        $this->assertSame(['Planta colgante'], $names('q=suculenta'));
        $this->assertSame(['Maceta'], $names('q=terracota'));
        // Several words: what matches more words comes first, without asking for all of them.
        $this->assertSame('Planta colgante', $names('q=planta%20de%20interior%20colgante')[0]);

        $none = $this->ask('q=bicicleta')->assertOk();
        $this->assertSame(['no_results', [], 0], [$none->json('status'), $none->json('products'), $none->json('total')]);
        // Without results, more_url is the whole catalog, not an empty search page.
        $this->assertSame('http://localhost:8000/productos', $none->json('more_url'));
        $this->assertStringContainsString('No inventes', (string) $none->json('message'));

        // The catalog's own search looks for the text as typed: `?q=` only when it finds something there.
        $this->assertSame('http://localhost:8000/productos?q=jab%C3%B3n', $this->ask('q=jab%C3%B3n')->json('more_url'));
        $this->assertSame('http://localhost:8000/productos', $this->ask('q=plantas')->json('more_url'));
    }

    /** A short word lets almost every row through the SQL prefilter: an old product is still found behind newer ones. */
    public function test_an_old_product_is_found_in_a_large_catalog(): void
    {
        $this->product(['title' => 'Ananá en almíbar', 'slug' => 'anana', 'published_at' => now()->subYear()]);
        $now = now();
        DB::table('products')->insert(array_map(fn (int $i) => [
            'title' => 'Cono de regalo '.$i, 'slug' => 'cono-'.$i, 'locale' => 'es', 'status' => 'published',
            'published_at' => $now->copy()->subMinutes($i), 'created_at' => $now, 'updated_at' => $now,
        ], range(1, 400)));

        $response = $this->ask('q=anana')->assertOk();
        $this->assertSame(['ok', 1, 'Ananá en almíbar'], [$response->json('status'), $response->json('total'), $response->json('products.0.name')]);
        // `no` says nothing about a product: it is not searched for (it is in «cono», and in most titles).
        $response = $this->ask('q=anana%20no')->assertOk();
        $this->assertSame([1, 'Ananá en almíbar'], [$response->json('total'), $response->json('products.0.name')]);
    }

    /** What the model may send, unescaped by Amiba: the answer is always JSON, never a 500. */
    public function test_raw_text_from_the_model_never_breaks_the_search(): void
    {
        $this->product(['title' => 'Jabón de coco', 'slug' => 'jabon']);
        $this->product(['title' => 'Monstera', 'slug' => 'monstera']);

        $cases = [
            'quotes' => ['q="monstera"', 'Monstera'],
            'single quotes' => ["q='monstera'", 'Monstera'],
            'ampersand' => ['q=jab%C3%B3n%20&%20coco', 'Jabón de coco'],
            'ampersand raw' => ['q=jabon & coco', 'Jabón de coco'],
            'hash' => ['q=monstera%20%231', 'Monstera'],
            'plus' => ['q=jabon+coco', 'Jabón de coco'],
            'emoji' => ['q=%F0%9F%8C%BF%20monstera%20%F0%9F%AA%B4', 'Monstera'],
            'raw emoji' => ['q=🌿 monstera', 'Monstera'],
            'unrendered placeholder' => ['q={{parameters.consulta}}', null],
            'broken utf-8' => ['q=%C3%20monstera', 'Monstera'],
            'lonely percent' => ['q=50%%20monstera', 'Monstera'],
            'array' => ['q[]=monstera', null],
            'html' => ['q=<script>alert(1)</script>monstera', 'Monstera'],
            'sql' => ["q=monstera' OR 1=1 --", 'Monstera'],
            'like wildcards' => ['q=%25%25%25_', null],
        ];
        foreach ($cases as $label => [$raw, $first]) {
            $response = $this->ask($raw);
            $response->assertOk()->assertHeader('Content-Type', 'application/json');
            $this->assertContains($response->json('status'), ['ok', 'no_results'], $label);
            $this->assertLessThanOrEqual(100, mb_strlen((string) $response->json('query')), $label);
            $this->assertTrue(mb_check_encoding((string) $response->json('query'), 'UTF-8'), $label);
            if ($first !== null) {
                $this->assertSame($first, $response->json('products.0.name'), $label);
            }
        }

        // The text after an unescaped `&` is still part of the search, not another parameter.
        $this->assertSame('jabón & coco', $this->ask('q=jab%C3%B3n%20&%20coco')->json('query'));
        $this->assertSame('monstera #1', $this->ask('q=monstera%20%231')->json('query'));

        // 1000 characters: cut to 100, still answered.
        $long = $this->ask('q=monstera%20'.str_repeat('a', 1000))->assertOk();
        $this->assertSame(100, mb_strlen($long->json('query')));
        $this->assertSame('Monstera', $long->json('products.0.name'));

        // Empty, blanks only: the latest products.
        $this->assertCount(2, $this->ask('q=%20%20%20')->assertOk()->json('products'));

        // Nothing searchable (an emoji, a lone number): the newest products, and the note says they are not matches.
        foreach (['q=%F0%9F%8C%B9', 'q=4'] as $raw) {
            $latest = $this->ask($raw)->assertOk();
            $this->assertSame(['ok', 2], [$latest->json('status'), count($latest->json('products'))], $raw);
            $this->assertStringContainsString('no coincidencias', (string) $latest->json('note'), $raw);
        }
        $this->assertStringNotContainsString('no coincidencias', (string) $this->ask('q=monstera')->json('note'));
    }

    /** A failure before the search (the key lookup, the limiter's cache) is the JSON refusal too, never an HTML page. */
    public function test_a_failure_before_the_search_is_still_the_json_refusal(): void
    {
        RateLimiter::shouldReceive('tooManyAttempts')->andThrow(new RuntimeException('cache down'));

        $response = $this->ask('q=monstera');
        $this->assertRefusal($response, 503);
        $this->assertSame('unavailable', $response->json('status'));
    }

    public function test_requests_per_minute_are_limited_per_connector_and_wrong_keys_per_ip(): void
    {
        config(['cms.amiba_chat.products_per_minute' => 3, 'cms.amiba_chat.products_invalid_key_per_minute' => 2]);

        foreach (range(1, 3) as $i) {
            // Every Amiba conversation comes from the same few addresses: the limit is the connector's, not the IP's.
            $this->ask('q=x', null, '20.1.2.'.$i)->assertOk();
        }
        $limited = $this->ask('q=x', null, '20.9.9.9');
        $this->assertRefusal($limited, 429);
        $this->assertSame('rate_limited', $limited->json('status'));
        $this->assertNotNull($limited->headers->get('Retry-After'));

        $this->assertRefusal($this->ask('q=x', 'wrong', '10.0.0.1'), 404);
        $this->assertRefusal($this->ask('q=x', 'wrong', '10.0.0.1'), 404);
        $this->assertRefusal($this->ask('q=x', 'wrong', '10.0.0.1'), 429);
        $this->assertRefusal($this->ask('q=x', 'wrong', '10.0.0.2'), 404);
    }

    public function test_the_answer_carries_no_customer_data_nor_private_fields(): void
    {
        $this->product(['title' => 'Monstera', 'slug' => 'monstera', 'sku' => 'SKU-SECRETO', 'price_amount' => 85000, 'track_stock' => true, 'stock' => 12]);

        $response = $this->ask('q=monstera')->assertOk();
        $this->assertSame(['status', 'site', 'query', 'total', 'products', 'more_url', 'note'], array_keys($response->json()));
        foreach (['SKU-SECRETO', '"12"', 'admin', 'draft', 'email', 'token'] as $private) {
            $this->assertStringNotContainsString($private, $response->getContent());
        }
    }

    public function test_the_panel_switch_url_key_on_demand_test_and_guide(): void
    {
        $this->product(['title' => 'Monstera', 'slug' => 'monstera', 'price_amount' => 85000]);
        $show = route('admin.connectors.show', ['connector' => 'amiba_chat']);

        $page = $this->actingAs($this->admin)->get($show)->assertOk()
            ->assertSee('data-amiba-products', false)
            ->assertSee('Que el bot consulte los productos')
            ->assertSee('http://localhost:8000/api/amiba/products?q={{parameters.consulta}}')
            ->assertSee('X-Ruweb-Key')
            ->assertSee('buscar_productos')
            ->assertSee('nunca inventes productos ni precios')
            ->assertSee('usá siempre la función');
        // The key is not in the page: it is asked for on demand.
        $this->assertStringNotContainsString($this->key, $page->getContent());

        $key = $this->actingAs($this->admin)->postJson(route('admin.connectors.amiba-chat.products.key', ['connector' => 'amiba_chat']))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame($this->key, $key->json('key'));

        $this->actingAs($this->admin)->post(route('admin.connectors.amiba-chat.products.test', ['connector' => 'amiba_chat']), ['query' => 'monstera'])
            ->assertRedirect($show)
            ->assertSessionHas('amiba_products_test', fn (array $result) => $result['ok'] === true && $result['count'] === 1 && $result['names'] === ['Monstera']);

        // Switching it off from the panel keeps the widget settings.
        $this->actingAs($this->admin)->put(route('admin.connectors.amiba-chat.products.update', ['connector' => 'amiba_chat']), [])
            ->assertRedirect($show)->assertSessionHasNoErrors();
        $settings = app(ConnectorRegistry::class)->settings('amiba_chat');
        $this->assertSame([false, self::HANDLE], [$settings['products_search'], $settings['handle']]);
        $this->ask('q=monstera')->assertForbidden();
        $this->actingAs($this->admin)->post(route('admin.connectors.amiba-chat.products.test', ['connector' => 'amiba_chat']), ['query' => 'monstera'])
            ->assertSessionHas('amiba_products_test', fn (array $result) => $result['ok'] === false && $result['status'] === 'products_search_off');

        $this->actingAs($this->admin)->put(route('admin.connectors.amiba-chat.products.update', ['connector' => 'amiba_chat']), ['products_search' => '1'])
            ->assertSessionHasNoErrors();
        $this->ask('q=monstera')->assertOk();

        // «Generar otra clave»: the previous one stops at once.
        $this->actingAs($this->admin)->post(route('admin.connectors.rotate', ['connector' => 'amiba_chat']))
            ->assertRedirect($show)->assertSessionHas('success', __('amiba_chat.products_key_rotated'));
        $this->ask('q=monstera')->assertNotFound();
    }

    public function test_the_panel_explains_what_is_missing(): void
    {
        $show = route('admin.connectors.show', ['connector' => 'amiba_chat']);
        $this->useShop('off');
        $this->actingAs($this->admin)->get($show)->assertOk()->assertSee(__('amiba_chat.products_needs_catalog'));

        $this->useShop('catalog');
        app(ConnectorOperations::class)->deactivate($this->admin, 'amiba_chat');
        $this->actingAs($this->admin)->get($show)->assertOk()->assertSee(__('amiba_chat.products_needs_active'));
    }

    public function test_editors_cannot_see_the_key_switch_or_test(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);
        $this->actingAs($editor)->postJson(route('admin.connectors.amiba-chat.products.key', ['connector' => 'amiba_chat']))->assertForbidden();
        $this->actingAs($editor)->put(route('admin.connectors.amiba-chat.products.update', ['connector' => 'amiba_chat']), [])->assertForbidden();
        $this->actingAs($editor)->post(route('admin.connectors.amiba-chat.products.test', ['connector' => 'amiba_chat']), ['query' => 'x'])->assertForbidden();
        $this->assertTrue(app(ConnectorRegistry::class)->settings('amiba_chat')['products_search']);

        // The routes belong to the Amiba chatbot only.
        $this->actingAs($this->admin)->postJson(route('admin.connectors.amiba-chat.products.key', ['connector' => 'meta']))->assertNotFound();
    }

    public function test_mcp_switches_it_shows_the_url_and_rotates_without_ever_returning_the_key(): void
    {
        $token = McpApiKey::issue($this->admin, 'Amiba', 'full', null);
        $rpc = function (string $tool, array $args = []) use ($token): array {
            $response = $this->flushHeaders()->withToken($token)->postJson('/mcp/rpc', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]);
            $response->assertOk()->assertJsonMissingPath('error');
            $this->assertStringNotContainsString($this->key, $response->getContent());

            return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR)['data'];
        };

        $data = $rpc('connectors_get', ['connector' => 'amiba_chat']);
        $this->assertContains('products_search', $data['setting_keys']);
        $search = $data['amiba_chat']['products_search'];
        $this->assertSame([true, true, 'http://localhost:8000/api/amiba/products?q={{parameters.consulta}}', 'X-Ruweb-Key', 'buscar_productos'],
            [$search['enabled'], $search['answering'], $search['url'], $search['key_header'], $search['amiba_function']['name']]);
        $this->assertStringContainsString('admin', $search['key_location']);

        $off = $rpc('connectors_update', ['connector' => 'amiba_chat', 'expected_revision' => $data['revision'], 'settings' => ['products_search' => false]]);
        $this->assertSame([false, false], [$off['settings']['products_search'], $off['amiba_chat']['products_search']['answering']]);
        $this->ask('q=x')->assertForbidden();

        $rotated = $rpc('connectors_rotate_token', ['connector' => 'amiba_chat', 'expected_revision' => $off['revision']]);
        $this->assertArrayHasKey('rotated_at', $rotated);
        $this->ask('q=x')->assertNotFound();
    }
}
