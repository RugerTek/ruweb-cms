<?php

namespace Tests\Feature\Odoo;

use App\Connectors\Odoo\OdooConnector;
use App\Connectors\Odoo\OdooErrorReason;
use App\Contracts\Connectors\OdooClient;
use App\Models\Connector;
use App\Models\Locale;
use App\Models\OdooLink;
use App\Models\OdooSyncCursor;
use App\Models\Product;
use App\Models\User;
use App\Services\Odoo\Catalog\OdooCatalogSync;
use App\Services\Products\ProductOperations;
use App\Support\SiteUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeOdooClient;
use Tests\TestCase;

/**
 * Catalog Odoo → site (plans: diseno-odoo.md §3 and §4.1, track B) against FakeOdooClient, the demo store «Tienda
 * Guaraní»: published remera with 6 variants (11), gorra (12), termo without stock (13), unpublished guampa (14), a
 * service (15) and an archived bombilla (16). No request reaches an Odoo.
 */
class OdooCatalogSyncTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'clave-api-odoo-1a2b3c4d';

    private FakeOdooClient $odoo;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cms.shop.currency' => 'PYG']);
        Locale::query()->updateOrCreate(['code' => 'es'], ['name' => 'Español', 'is_base' => true, 'is_active' => true, 'is_public' => true, 'sort_order' => 0]);
        $this->useShop('catalog');
        Storage::fake('public');
        $this->app->instance(OdooClient::class, $this->odoo = new FakeOdooClient);
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->connect();
    }

    public function test_first_run_imports_published_products_as_drafts_with_variants_prices_stock_and_images(): void
    {
        $result = $this->sync()->run();

        $this->assertSame('ok', $result['status']);
        $this->assertSame(3, $result['counts']['created']);
        $this->assertSame(3, $result['counts']['images']);
        $this->assertSame([], $result['errors']);
        $this->assertSame(3, Product::query()->count(), 'the unpublished guampa, the service and the archived bombilla stay in Odoo');

        $remera = $this->product(11);
        $this->assertSame(['Remera Básica Algodón', 'remera-basica-algodon', 'draft', 'REM-BAS'], [$remera->title, $remera->slug, $remera->status, $remera->sku]);
        $this->assertSame('Remera de algodón peinado 24/1, corte recto.', $remera->excerpt);
        $this->assertStringContainsString('Remera de algodón peinado', (string) $remera->description);
        $this->assertTrue($remera->has_variants);
        $this->assertTrue($remera->track_stock);
        $variants = $remera->variants->mapWithKeys(fn ($variant) => [$variant->sku => [$variant->name, $variant->attributes_json, $variant->price_amount->amount, $variant->stock]])->all();
        $this->assertSame([
            'REM-BAS-S-BLA' => ['S / Blanco', ['Talle' => 'S', 'Color' => 'Blanco'], 85000, 12],
            'REM-BAS-S-NEG' => ['S / Negro', ['Talle' => 'S', 'Color' => 'Negro'], 85000, 8],
            'REM-BAS-M-BLA' => ['M / Blanco', ['Talle' => 'M', 'Color' => 'Blanco'], 85000, 20],
            'REM-BAS-M-NEG' => ['M / Negro', ['Talle' => 'M', 'Color' => 'Negro'], 85000, 15],
            'REM-BAS-L-BLA' => ['L / Blanco', ['Talle' => 'L', 'Color' => 'Blanco'], 90000, 6],
            'REM-BAS-L-NEG' => ['L / Negro', ['Talle' => 'L', 'Color' => 'Negro'], 90000, 3],
        ], $variants);

        $gorra = $this->product(12);
        $this->assertSame(['GOR-TRK', 65000, 14, false], [$gorra->sku, $gorra->price_amount->amount, $gorra->stock, $gorra->has_variants]);
        $termo = $this->product(13);
        $this->assertSame([189000, 0, true], [$termo->price_amount->amount, $termo->stock, $termo->track_stock]);
        $this->assertNotNull($gorra->featuredImage(), 'image_1920 becomes the featured image');

        // Links: template ↔ product, product.product ↔ variant (or ↔ product when it has no variants), for orders.
        $this->assertSame($remera->variants->firstWhere('sku', 'REM-BAS-L-NEG')->id, $this->link('product.product', 106)->local_id);
        $this->assertSame([OdooLink::LOCAL_PRODUCT, $gorra->id], [$this->link('product.product', 121)->local_type, $this->link('product.product', 121)->local_id]);
        $this->assertNotNull($this->link('product.template', 11)->fingerprint);
        $this->assertSame(['total' => 6, 'done' => 6], $this->progress());
        $this->assertNull($remera->updated_by, 'the editorial author is no person');

        $this->assertSame([], $this->odoo->calls('create'), 'the catalog never writes in Odoo');
        $this->assertSame([], $this->odoo->calls('action_confirm'));
    }

    public function test_publish_on_import_publishes_new_products(): void
    {
        $this->connect(['publish_on_import' => true]);
        $this->sync()->run();

        $this->assertSame('published', $this->product(12)->status);
    }

    public function test_reading_everything_again_writes_nothing(): void
    {
        $this->sync()->run();
        $before = Product::query()->orderBy('id')->get(['id', 'updated_at', 'stock'])->toArray();
        $revisions = \DB::table('content_revisions')->count();
        $media = \DB::table('media')->count();

        $this->sync()->requestFull();
        $result = $this->sync()->run();

        $this->assertSame('ok', $result['status']);
        $this->assertSame(0, $result['counts']['created'] + $result['counts']['updated'] + $result['counts']['images'] + $result['counts']['stock_updated']);
        $this->assertSame(6, $result['counts']['unchanged']);
        $this->assertSame($before, Product::query()->orderBy('id')->get(['id', 'updated_at', 'stock'])->toArray());
        $this->assertSame($revisions, \DB::table('content_revisions')->count());
        $this->assertSame($media, \DB::table('media')->count());
        $this->assertNull($this->sync()->cursor(OdooSyncCursor::STREAM_RECONCILE)->full_requested_at);
    }

    public function test_later_changes_follow_through_template_variant_and_stock_cursors(): void
    {
        $this->sync()->run();
        $this->odoo->touch('product.template', 12, ['name' => 'Gorra Trucker Ñandutí Azul', 'list_price' => 70000.0]);
        $this->odoo->touch('product.product', 105, ['price_extra' => 7000.0]);
        $this->odoo->touch('stock.quant', 1, ['quantity' => 2.0]);
        $this->odoo->touch('stock.quant', 9, ['quantity' => 5.0]);

        $result = $this->sync()->run();

        $this->assertSame('ok', $result['status']);
        $this->assertSame(['Gorra Trucker Ñandutí Azul', 70000], [$this->product(12)->title, $this->product(12)->price_amount->amount]);
        $remera = $this->product(11);
        $this->assertSame(92000, $remera->variants->firstWhere('sku', 'REM-BAS-L-BLA')->price_amount->amount);
        $this->assertSame(85000, $remera->variants->firstWhere('sku', 'REM-BAS-S-BLA')->price_amount->amount);
        $this->assertSame(2, $remera->variants->firstWhere('sku', 'REM-BAS-S-BLA')->stock, 'a quant change moves the stock');
        $this->assertSame(5, $this->product(13)->stock);
        $this->assertSame('gorra-trucker-nanduti', $this->product(12)->slug, 'the address does not change with the name');
        $this->assertSame('2026-11-30 12:04:00', $this->sync()->cursor(OdooSyncCursor::STREAM_STOCK)->cursor_write_date, 'write_date stays the UTC text Odoo sent');
    }

    public function test_keep_manual_pairs_an_existing_product_by_sku_and_only_updates_price_and_stock(): void
    {
        $mine = app(ProductOperations::class)->save($this->admin, [
            'title' => 'Termo de la casa', 'slug' => 'termo', 'status' => 'published', 'sku' => 'TER-1L', 'price_amount' => 150000,
            'compare_at_price_amount' => 160000, 'description' => '<p>Texto propio</p>',
        ]);

        $result = $this->sync()->run();

        $this->assertSame(2, $result['counts']['created']);
        $mine->refresh();
        $this->assertSame(['Termo de la casa', 'published', '<p>Texto propio</p>'], [$mine->title, $mine->status, $mine->description]);
        $this->assertSame(189000, $mine->price_amount->amount);
        $this->assertNull($mine->compare_at_price_amount, 'a compare-at price below the new price is no discount');
        $this->assertSame([true, 0], [$mine->track_stock, $mine->stock]);
        $this->assertNull($mine->featuredImage(), 'its image stays the site\'s');
        $this->assertSame($mine->id, $this->link('product.template', 13)->local_id);
        $this->assertNull($this->link('product.template', 13)->fingerprint, 'paired by sku: content belongs to the site');

        $this->odoo->touch('product.template', 13, ['name' => 'Termo Nuevo', 'list_price' => 199000.0]);
        $this->sync()->run();
        $mine->refresh();
        $this->assertSame(['Termo de la casa', 199000], [$mine->title, $mine->price_amount->amount]);
    }

    public function test_keep_manual_stops_overwriting_content_edited_on_the_site(): void
    {
        $this->sync()->run();
        $gorra = $this->product(12);
        app(ProductOperations::class)->save($this->admin, ['title' => 'Gorra con texto propio'], $gorra, patch: true);

        $this->odoo->touch('product.template', 12, ['name' => 'Gorra Odoo', 'description_sale' => 'Otro texto', 'list_price' => 70000.0]);
        $result = $this->sync()->run();

        $gorra->refresh();
        $this->assertSame(['Gorra con texto propio', 70000], [$gorra->title, $gorra->price_amount->amount]);
        $this->assertSame(1, $result['counts']['edited_on_site']);
    }

    public function test_odoo_owner_overwrites_paired_products(): void
    {
        $this->connect(['product_owner' => 'odoo']);
        $mine = app(ProductOperations::class)->save($this->admin, ['title' => 'Termo de la casa', 'slug' => 'termo', 'status' => 'published', 'sku' => 'TER-1L', 'price_amount' => 150000]);

        $this->sync()->run();

        $mine->refresh();
        $this->assertSame(['Termo Acero Inoxidable 1 L', 'termo', 'published', 189000], [$mine->title, $mine->slug, $mine->status, $mine->price_amount->amount]);
        $this->assertNotNull($mine->featuredImage());
    }

    public function test_archived_or_unpublished_in_odoo_turns_the_product_into_a_draft_and_new_ones_come_in(): void
    {
        $this->connect(['publish_on_import' => true]);
        $this->sync()->run();
        $this->odoo->archive('product.template', 11);
        $this->odoo->touch('product.template', 12, ['is_published' => false]);
        $this->odoo->touch('product.template', 14, ['is_published' => true]);

        $result = $this->sync()->run();

        $this->assertSame(2, $result['counts']['drafted']);
        $this->assertSame(1, $result['counts']['created']);
        $this->assertSame('draft', $this->product(11)->status);
        $this->assertSame('draft', $this->product(12)->status);
        $this->assertSame('Guampa de Palo Santo', $this->product(14)->title);
        $this->assertSame(4, Product::query()->count(), 'nothing is deleted');
    }

    public function test_a_variant_gone_from_odoo_is_removed_with_its_link(): void
    {
        $this->sync()->run();
        $this->odoo->archive('product.product', 106);

        $this->sync()->run();

        $remera = $this->product(11);
        $this->assertCount(5, $remera->variants);
        $this->assertNull($remera->variants->firstWhere('sku', 'REM-BAS-L-NEG'));
        $this->assertNull(OdooLink::query()->where('odoo_model', 'product.product')->where('odoo_id', 106)->first());
    }

    public function test_a_variant_gone_from_odoo_but_in_a_cart_stays_without_stock(): void
    {
        $this->sync()->run();
        $remera = $this->product(11);
        $variant = $remera->variants->firstWhere('sku', 'REM-BAS-L-NEG');
        $cartId = \DB::table('carts')->insertGetId(['token' => str_repeat('a', 64), 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        \DB::table('cart_items')->insert(['cart_id' => $cartId, 'product_id' => $remera->id, 'variant_id' => $variant->id, 'line_key' => $remera->id.':'.$variant->id, 'quantity' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->odoo->archive('product.product', 106);

        $this->sync()->run();

        $remera = $this->product(11);
        $this->assertCount(6, $remera->variants);
        $this->assertSame(0, $remera->variants->firstWhere('id', $variant->id)->stock);
    }

    public function test_reconciliation_drafts_products_deleted_in_odoo(): void
    {
        $this->connect(['publish_on_import' => true]);
        $this->sync()->run();
        $this->odoo->forget('product.template', 13);
        $this->odoo->forget('product.product', 131);
        $this->odoo->forget('stock.quant', 9);

        $this->sync()->requestFull();
        $result = $this->sync()->run();

        $this->assertSame(1, $result['counts']['missing']);
        $this->assertSame('draft', $this->product(13)->status);
        $this->assertNotNull($this->link('product.template', 13)->missing_at);
    }

    public function test_a_run_cut_by_time_resumes_from_the_last_batch(): void
    {
        config(['cms.odoo.batch_size' => 2, 'cms.odoo.run_seconds' => 0]);

        $first = $this->sync()->run();
        $this->assertSame('partial', $first['status']);
        // A full batch leaves the records of its last second (the gorra's) for the next one.
        $this->assertSame(1, $first['counts']['created']);
        $cursor = $this->sync()->cursor(OdooSyncCursor::STREAM_TEMPLATES);
        $this->assertSame(['2026-11-20 10:05:00', 0, ['total' => 6, 'done' => 1]], [$cursor->cursor_write_date, $cursor->cursor_id, $this->progress()]);
        $this->assertTrue($this->sync()->due(), 'an unfinished run continues in the next minute');

        $runs = 1;
        $created = 1;
        do {
            $result = $this->sync()->run();
            $created += $result['counts']['created'];
            $runs++;
        } while ($result['status'] === 'partial' && $runs < 60);

        $this->assertSame('ok', $result['status']);
        $this->assertSame(3, $created);
        $this->assertSame(3, Product::query()->count());
        // Each template counted once, plus the bombilla read again once: the templates stream caught up in a run the
        // later streams left partial, so the next one read the OVERLAP_SECONDS behind its cursor (only it is that close).
        $this->assertSame(['total' => 6, 'done' => 7], $this->progress());
        // Every read of the templates stream starts after a different cursor (the last one is the end, read again
        // empty while the following streams finish).
        $domains = array_map(fn (array $call) => json_encode($call['args']['domain']), array_values(array_filter(
            $this->odoo->calls('search_read'), fn (array $call) => $call['model'] === 'product.template' && ($call['args']['order'] ?? null) === 'write_date asc, id asc')));
        $end = end($domains);
        $this->assertSame([], array_filter(array_count_values(array_filter($domains, fn (string $domain) => $domain !== $end)), fn (int $reads) => $reads > 1), 'no batch of templates is read twice');
    }

    public function test_more_products_than_a_batch_saved_in_the_same_second_are_all_read(): void
    {
        // Odoo stores write_date with microseconds and sends it cut to the second. Saved in the same second (an import,
        // a mass edit) in an order that is not the id's: the cursor must not loop over the first batch.
        config(['cms.odoo.batch_size' => 2]);
        foreach ([11 => '900000', 12 => '700000', 13 => '500000', 14 => '300000', 15 => '200000', 16 => '100000'] as $id => $micro) {
            $this->odoo->stamp('product.template', $id, '2026-11-29 18:00:00.'.$micro);
        }

        $result = $this->sync()->run();

        $this->assertSame('ok', $result['status']);
        $this->assertSame(3, $result['counts']['created']);
        $cursor = $this->sync()->cursor(OdooSyncCursor::STREAM_TEMPLATES);
        $this->assertSame(['2026-11-29 18:00:00', 16, ['total' => 6, 'done' => 6]], [$cursor->cursor_write_date, $cursor->cursor_id, $this->progress()]);

        // A later edit in Odoo, in another second, is still found.
        $this->odoo->touch('product.template', 12, ['list_price' => 70000.0]);
        $this->assertSame('ok', $this->sync()->run()['status']);
        $this->assertSame(70000, $this->product(12)->price_amount->amount);
    }

    public function test_a_save_committed_after_the_run_read_past_its_date_is_read_once_more(): void
    {
        $this->sync()->run();
        $cursor = $this->sync()->cursor(OdooSyncCursor::STREAM_TEMPLATES);
        $mark = $cursor->cursor_write_date.'#'.$cursor->cursor_id;
        // Odoo dates a save by the start of its transaction: the gorra (a lower id) shows up in the cursor's second
        // after the run read it.
        $this->assertLessThan($cursor->cursor_id, 12);
        $this->odoo->touch('product.template', 12, ['list_price' => 71000.0]);
        $this->odoo->stamp('product.template', 12, $cursor->cursor_write_date.'.400000');

        $this->assertSame('ok', $this->sync()->run()['status']);

        $this->assertSame(71000, $this->product(12)->price_amount->amount);
        $cursor = $this->sync()->cursor(OdooSyncCursor::STREAM_TEMPLATES);
        $this->assertSame([$mark, $mark], [$cursor->cursor_write_date.'#'.$cursor->cursor_id, $cursor->state_json['rewound']], 'read again once, back at the same cursor');
    }

    public function test_changing_what_the_catalog_brings_reads_every_product_again(): void
    {
        $this->connect(['price_source' => 'pricelist', 'pricelist_id' => 1]);
        $this->sync()->run();
        $this->assertNull(OdooLink::query()->where('odoo_model', 'product.template')->where('odoo_id', 14)->first(), 'the unpublished guampa stays out');

        // A fixed price changed in Odoo's pricelist moves no write_date of the product.
        $this->odoo->touch('product.pricelist.item', 1, ['fixed_price' => 61000.0]);
        $this->sync()->run();
        $this->assertSame(61000, $this->product(12)->price_amount->amount);

        // A wider filter saved in the panel or by MCP brings the products it now includes.
        $this->connect(['price_source' => 'pricelist', 'pricelist_id' => 1, 'product_filter' => 'all']);
        $this->sync()->run();
        $this->assertSame('Guampa de Palo Santo', $this->product(14)->title);
    }

    public function test_sync_requests_made_during_a_run_are_not_lost(): void
    {
        $this->sync()->run();
        $this->odoo->touch('product.template', 11, ['list_price' => 1000.0]);

        // «Sincronizar todo» while a batch is applied: the reset wins over the run's progress.
        $this->odoo->onCall = function (string $method, string $model) {
            if ($method === 'read' && $model === 'product.product') {
                $this->odoo->onCall = null;
                $this->sync()->requestFull();
            }
        };
        $this->assertSame('partial', $this->sync()->run()['status']);
        $this->assertNull($this->sync()->cursor(OdooSyncCursor::STREAM_TEMPLATES)->cursor_write_date);
        $this->assertNotNull($this->sync()->cursor(OdooSyncCursor::STREAM_RECONCILE)->full_requested_at);
        $this->assertSame('ok', $this->sync()->run()['status']);
        $this->assertNull($this->sync()->cursor(OdooSyncCursor::STREAM_RECONCILE)->full_requested_at);

        // «Sincronizar ahora» while a run goes on: still pending when it ends.
        $this->odoo->onCall = function (string $method, string $model) {
            if ($model === 'stock.quant') {
                $this->odoo->onCall = null;
                $this->travel(1)->seconds();
                $this->sync()->requestNow();
            }
        };
        $this->assertSame('ok', $this->sync()->run()['status']);
        $this->assertNotNull($this->sync()->cursor(OdooSyncCursor::STREAM_TEMPLATES)->requested_at);
        $this->assertTrue($this->sync()->due());
        $this->sync()->run();
        $this->assertNull($this->sync()->cursor(OdooSyncCursor::STREAM_TEMPLATES)->requested_at);
    }

    public function test_a_single_variant_product_is_paired_with_its_active_variant(): void
    {
        // The gorra's first variant in Odoo was archived when an attribute was removed; 121 is the one on sale.
        $old = $this->odoo->create('product.product', ['product_tmpl_id' => 12, 'name' => 'Gorra Trucker Ñandutí', 'default_code' => 'GOR-TRK-V1',
            'barcode' => false, 'price_extra' => 0.0, 'product_template_attribute_value_ids' => [], 'sale_ok' => true, 'image_variant_1920' => false]);
        $this->odoo->archive('product.product', $old);
        $this->odoo->touch('product.template', 12, ['product_variant_ids' => [$old, 121]]);

        $this->sync()->run();

        $gorra = $this->product(12);
        $this->assertSame([OdooLink::LOCAL_PRODUCT, $gorra->id], [$this->link('product.product', 121)->local_type, $this->link('product.product', 121)->local_id]);
        $this->assertNull(OdooLink::query()->where('odoo_model', 'product.product')->where('odoo_id', $old)->first(), 'orders never send the archived variant');
        $this->assertSame(14, $gorra->stock);
    }

    public function test_an_error_of_the_site_ends_the_run_as_failed_and_keeps_the_cursor(): void
    {
        Event::listen('eloquent.creating: '.Product::class, fn () => throw new \RuntimeException('disk full'));

        $result = $this->sync()->run();

        $this->assertSame('failed', $result['status']);
        $this->assertSame('unexpected', $result['errors'][0]['code']);
        $main = $this->sync()->cursor(OdooSyncCursor::STREAM_TEMPLATES);
        $this->assertSame(['failed', null, null, 0], [$main->last_status, $main->cursor_write_date, $main->requested_at, $main->consecutive_failures]);
        $this->assertFalse($this->sync()->due(), 'tried again in sync_every_minutes, not every minute');
        $this->assertSame(__('odoo_sync.error_unexpected'), OdooCatalogSync::errorMessage($result['errors'][0]));
    }

    public function test_a_reconciliation_cut_by_time_goes_on_from_where_it_stopped(): void
    {
        $this->sync()->run();
        $reconcile = $this->sync()->cursor(OdooSyncCursor::STREAM_RECONCILE);
        $reconcile->forceFill(['full_requested_at' => now(), 'state_json' => ['resume' => ['template' => 12, 'variant' => 0, 'templates_done' => false]]])->save();
        $before = count($this->odoo->calls());

        $this->assertSame('ok', $this->sync()->run()['status']);

        $checked = array_values(array_map(fn (array $call) => $call['args']['ids'], array_filter(array_slice($this->odoo->calls(), $before),
            fn (array $call) => $call['method'] === 'read' && $call['model'] === 'product.template' && $call['args']['fields'] === ['write_date'])));
        $this->assertSame([[13]], $checked, 'only the links after the last one checked by the pass that stopped');
        $reconcile->refresh();
        $this->assertSame([null, null, 'ok'], [$reconcile->state_json, $reconcile->full_requested_at, $reconcile->last_status]);

        $reconcile->forceFill(['state_json' => ['resume' => ['template' => 12]]])->save();
        $this->sync()->requestFull();
        $this->assertNull($reconcile->fresh()->state_json, '«Sincronizar todo» checks everything again');
    }

    public function test_a_product_drafted_by_the_sync_is_published_again_when_it_comes_back(): void
    {
        $this->connect(['publish_on_import' => true]);
        $this->sync()->run();
        app(ProductOperations::class)->unpublish($this->admin, $this->product(13));
        foreach ([12, 13] as $id) {
            $this->odoo->touch('product.template', $id, ['is_published' => false]);
        }
        $this->odoo->archive('product.template', 11);
        $this->sync()->run();
        $this->assertSame(['draft', 'draft', 'draft'], [$this->product(11)->status, $this->product(12)->status, $this->product(13)->status]);

        foreach ([12, 13] as $id) {
            $this->odoo->touch('product.template', $id, ['is_published' => true]);
        }
        $this->odoo->touch('product.template', 11, ['active' => true]);
        $this->sync()->run();

        $this->assertSame('published', $this->product(11)->status);
        $this->assertSame('published', $this->product(12)->status);
        $this->assertSame('draft', $this->product(13)->status, 'drafted on the site before: it stays a draft');
        $this->assertNull($this->link('product.template', 12)->drafted_at);
    }

    public function test_another_currency_imports_nothing(): void
    {
        config(['cms.shop.currency' => 'USD']);

        $result = $this->sync()->run();

        $this->assertSame('failed', $result['status']);
        $this->assertSame('currency', $result['errors'][0]['code']);
        $this->assertSame(0, Product::query()->count());
        $this->assertStringContainsString('PYG', OdooCatalogSync::errorMessage($result['errors'][0]));
    }

    public function test_odoo_not_answering_keeps_the_cursor_and_counts_the_failure(): void
    {
        $this->sync()->run();
        $this->odoo->touch('product.template', 12, ['list_price' => 70000.0]);
        $before = $this->sync()->cursor(OdooSyncCursor::STREAM_TEMPLATES)->cursor_write_date;
        $this->odoo->failWith(OdooErrorReason::Unreachable, '', 'product.template');

        $failed = $this->sync()->run();

        $this->assertSame('failed', $failed['status']);
        $main = $this->sync()->cursor(OdooSyncCursor::STREAM_TEMPLATES);
        $this->assertSame([1, $before], [$main->consecutive_failures, $main->cursor_write_date]);
        $this->assertSame(__('odoo.error_unreachable'), OdooCatalogSync::errorMessage($main->last_errors[0]));
        $this->assertStringNotContainsString(self::API_KEY, json_encode($main->toArray()));

        $this->assertSame('ok', $this->sync()->run()['status']);
        $this->assertSame(70000, $this->product(12)->price_amount->amount);
        $this->assertSame(0, $this->sync()->cursor(OdooSyncCursor::STREAM_TEMPLATES)->consecutive_failures);
    }

    public function test_fixed_prices_of_the_chosen_pricelist(): void
    {
        $this->connect(['price_source' => 'pricelist', 'pricelist_id' => 1]);

        $this->sync()->run();

        $this->assertSame(59000, $this->product(12)->price_amount->amount);
        $this->assertSame(189000, $this->product(13)->price_amount->amount, 'without a fixed price, the sales price');
    }

    public function test_every_item_of_a_long_pricelist_is_read(): void
    {
        $this->connect(['price_source' => 'pricelist', 'pricelist_id' => 1]);
        foreach (range(1, 1000) as $ignored) {
            $this->odoo->create('product.pricelist.item', ['pricelist_id' => 1, 'applied_on' => '1_product', 'product_tmpl_id' => 11, 'product_id' => false, 'compute_price' => 'fixed', 'fixed_price' => 99000.0, 'min_quantity' => 0.0]);
        }
        // Past the first 1000 items.
        $this->odoo->create('product.pricelist.item', ['pricelist_id' => 1, 'applied_on' => '1_product', 'product_tmpl_id' => 13, 'product_id' => false, 'compute_price' => 'fixed', 'fixed_price' => 150000.0, 'min_quantity' => 0.0]);

        $this->sync()->run();

        $this->assertSame(150000, $this->product(13)->price_amount->amount);
    }

    public function test_prices_from_a_pricelist_without_one_chosen_say_so(): void
    {
        $this->connect(['price_source' => 'pricelist', 'pricelist_id' => null]);

        $result = $this->sync()->run();

        $this->assertSame(65000, $this->product(12)->price_amount->amount);
        $this->assertSame('pricelist_unset', $result['errors'][0]['code']);
        $this->assertSame(__('odoo_sync.error_pricelist_unset'), OdooCatalogSync::errorMessage($result['errors'][0]));
    }

    public function test_a_pricelist_with_other_rules_falls_back_to_the_sales_price_with_a_warning(): void
    {
        $this->connect(['price_source' => 'pricelist', 'pricelist_id' => 1]);
        $this->odoo->touch('product.pricelist.item', 1, ['compute_price' => 'percentage']);

        $result = $this->sync()->run();

        $this->assertSame(65000, $this->product(12)->price_amount->amount);
        $this->assertSame('pricelist_rules', $result['errors'][0]['code']);
    }

    public function test_stock_of_the_chosen_warehouse(): void
    {
        $this->connect(['warehouse_id' => 2]);

        $this->sync()->run();

        $this->assertSame(4, $this->product(12)->stock);
        $variants = $this->product(11)->variants->pluck('stock', 'sku')->all();
        $this->assertSame(3, $variants['REM-BAS-L-NEG']);
        $this->assertSame(0, $variants['REM-BAS-S-BLA']);
    }

    public function test_stock_of_the_chosen_warehouse_on_odoo_16(): void
    {
        // Odoo 16 reads the warehouse from the context key `warehouse`, later versions from `warehouse_id`.
        $this->odoo->withVersion('16.0');
        $this->connect(['warehouse_id' => 2]);

        $this->sync()->run();

        $this->assertSame(4, $this->product(12)->stock);
    }

    public function test_without_the_inventory_app_stock_is_not_tracked(): void
    {
        $this->odoo->withModules(['base', 'product', 'sale', 'website', 'website_sale', 'utm']);

        $result = $this->sync()->run();

        $this->assertSame('ok', $result['status']);
        $this->assertFalse($this->product(12)->track_stock);
        $this->assertNull($this->product(12)->stock);
        $this->assertSame([], array_filter($this->odoo->calls(), fn (array $call) => $call['model'] === 'stock.quant'));
    }

    public function test_category_filter_without_a_category_stops_with_a_clear_error(): void
    {
        $this->connect(['product_filter' => 'category']);

        $result = $this->sync()->run();

        $this->assertSame('failed', $result['status']);
        $this->assertSame('filter_incomplete', $result['errors'][0]['code']);

        $this->connect(['product_filter' => 'category', 'product_filter_id' => 5]);
        $this->sync()->run();
        $this->assertSame(['Guampa de Palo Santo', 'Termo Acero Inoxidable 1 L'], Product::query()->orderBy('title')->pluck('title')->all());
    }

    public function test_a_sku_already_used_by_another_paired_product_is_skipped_and_listed(): void
    {
        $this->sync()->run();
        $this->odoo->touch('product.template', 14, ['is_published' => true]);
        $this->odoo->touch('product.product', 141, ['default_code' => 'TER-1L']);
        $this->odoo->touch('product.template', 14, ['default_code' => 'TER-1L']);

        $result = $this->sync()->run();

        $this->assertSame(1, $result['counts']['skipped']);
        $this->assertSame(['sku_taken', 14], [$result['errors'][0]['code'], $result['errors'][0]['odoo_id']]);
        $this->assertStringContainsString('Guampa de Palo Santo', OdooCatalogSync::errorMessage($result['errors'][0]));
        $this->assertSame(3, Product::query()->count());
    }

    public function test_names_descriptions_and_attributes_come_in_the_sites_language(): void
    {
        // Odoo keeps the source text in English and the Spanish one as a translation, like its demo data.
        $this->odoo->touch('product.template', 13, ['name' => 'Stainless Steel Flask 1 L', 'description_sale' => 'Double wall flask, keeps water cold for 24 h.']);
        $this->odoo->translate('product.template', 13, 'name', 'es_PY', 'Termo Acero Inoxidable 1 L')
            ->translate('product.template', 13, 'description_sale', 'es_PY', 'Termo de doble pared, mantiene el agua fría 24 h.');
        $this->odoo->touch('product.attribute', 1, ['name' => 'Size']);
        $this->odoo->translate('product.attribute', 1, 'name', 'es_PY', 'Talle');
        $this->odoo->touch('product.template.attribute.value', 4, ['name' => 'White']);
        $this->odoo->translate('product.template.attribute.value', 4, 'name', 'es_PY', 'Blanco');
        // «Probar conexión» found these active languages; the site's base language is Spanish.
        $this->languagesFoundByTheTest(['es_PY']);

        $result = $this->sync()->run();

        $this->assertSame('ok', $result['status']);
        $termo = $this->product(13);
        $this->assertSame('Termo Acero Inoxidable 1 L', $termo->title);
        $this->assertStringContainsString('Termo de doble pared', (string) $termo->description);
        $variant = $this->product(11)->variants->firstWhere('sku', 'REM-BAS-S-BLA');
        $this->assertSame('S / Blanco', $variant->name);
        $this->assertSame(['Talle' => 'S', 'Color' => 'Blanco'], $variant->attributes_json);
        foreach ($this->odoo->calls() as $call) {
            if (in_array($call['model'], ['product.template', 'product.product', 'product.template.attribute.value'], true) && in_array($call['method'], ['read', 'search_read'], true)
                && ! in_array($call['args']['fields'] ?? null, [['write_date'], ['image_1920']], true)) {
                $this->assertSame('es_PY', $call['args']['context']['lang'] ?? null, $call['method'].' '.$call['model'].' reads in the site language');
            }
        }
    }

    public function test_a_language_turned_off_in_odoo_since_the_test_reads_the_source_texts(): void
    {
        $this->odoo->touch('product.template', 13, ['name' => 'Stainless Steel Flask 1 L']);
        $this->odoo->translate('product.template', 13, 'name', 'es_PY', 'Termo Acero Inoxidable 1 L');
        $this->languagesFoundByTheTest(['es_PY']);
        // Sending an inactive language would make Odoo refuse every read.
        $this->odoo->touch('res.lang', 80, ['active' => false]);

        $result = $this->sync()->run();

        $this->assertSame('ok', $result['status']);
        $this->assertSame('Stainless Steel Flask 1 L', $this->product(13)->title);
    }

    public function test_never_tested_reads_without_a_language(): void
    {
        $this->sync()->run();

        $this->assertSame('Termo Acero Inoxidable 1 L', $this->product(13)->title);
        $this->assertSame([], array_filter($this->odoo->calls('search_read'), fn (array $call) => isset($call['args']['context']['lang'])));
    }

    public function test_a_product_turned_into_a_service_or_a_combo_in_odoo_becomes_a_draft(): void
    {
        $this->connect(['publish_on_import' => true]);
        $this->sync()->run();
        $this->assertSame('published', $this->product(13)->status);
        $this->odoo->touch('product.template', 13, ['type' => 'service', 'is_storable' => false]);
        $this->odoo->touch('product.template', 12, ['type' => 'combo', 'is_storable' => false]);

        $result = $this->sync()->run();

        $this->assertSame(2, $result['counts']['drafted']);
        $this->assertSame('draft', $this->product(13)->status);
        $this->assertSame('draft', $this->product(12)->status);
        $this->assertSame('published', $this->product(11)->status);
        $this->assertSame(3, Product::query()->count(), 'nothing is deleted');

        // Back to a good in Odoo: published again.
        $this->odoo->touch('product.template', 13, ['type' => 'consu', 'is_storable' => true]);
        $this->sync()->run();
        $this->assertSame('published', $this->product(13)->status);
    }

    /**
     * The `connection` row as a successful «Probar conexión» leaves it, with the active Odoo languages.
     *
     * @param  list<string>  $languages
     */
    private function languagesFoundByTheTest(array $languages): void
    {
        OdooSyncCursor::query()->updateOrCreate(['stream' => OdooSyncCursor::STREAM_CONNECTION], [
            'last_status' => OdooSyncCursor::STATUS_OK,
            'state_json' => ['version' => '19.0', 'major' => 19, 'minor' => 0, 'transport' => 'json2', 'uid' => FakeOdooClient::UID, 'modules' => $this->odoo->modules, 'languages' => $languages],
        ]);
    }

    private function sync(): OdooCatalogSync
    {
        return app(OdooCatalogSync::class);
    }

    /** @return array{total?: int, done?: int} the import progress the `templates` row keeps for the panel */
    private function progress(): array
    {
        return array_intersect_key((array) $this->sync()->cursor(OdooSyncCursor::STREAM_TEMPLATES)->state_json, array_flip(['total', 'done']));
    }

    private function product(int $templateId): Product
    {
        return Product::query()->with('variants')->findOrFail($this->link('product.template', $templateId)->local_id);
    }

    private function link(string $model, int $id): OdooLink
    {
        return OdooLink::query()->where('odoo_model', $model)->where('odoo_id', $id)->firstOrFail();
    }

    /** @param  array<string, mixed>  $settings */
    private function connect(array $settings = []): void
    {
        Connector::query()->updateOrCreate(['key' => OdooConnector::KEY], [
            'enabled' => true,
            'settings_json' => $settings + [
                'url' => 'https://tiendaguarani.odoo.com',
                'database' => 'tiendaguarani-main-123456',
                'login' => 'bot@tiendaguarani.com.py',
                'catalog_enabled' => true,
            ],
            'secrets' => [OdooConnector::SECRET_API_KEY => self::API_KEY],
            'bound_origin' => SiteUrl::origin(),
        ]);
    }
}
