<?php

namespace Tests\Feature\Odoo;

use App\Connectors\Odoo\OdooConnector;
use App\Connectors\Odoo\Transport\OdooHttpTransport;
use App\Contracts\Connectors\OdooClient;
use App\Models\Connector;
use App\Models\Locale;
use App\Models\McpApiKey;
use App\Models\OdooLink;
use App\Models\OdooOutboxEntry;
use App\Models\OdooSyncCursor;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Connectors\Odoo\OdooConnectionOperations;
use App\Services\Odoo\Catalog\OdooCatalogSync;
use App\Services\Odoo\Outbox\OdooOutbox;
use App\Support\SiteUrl;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Support\CheckoutFixtures;
use Tests\Support\FakeOdooClient;
use Tests\TestCase;

/**
 * «Volver a emparejar» (docs/operations/odoo.md, «Moving to another Odoo»): when the site moves to another Odoo
 * database, the ids of the previous one are forgotten (product, variant and customer links, the Odoo record of sent
 * orders and leads) and the catalog pairs again by internal reference. Site products and orders are never deleted.
 */
class OdooRematchTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = '0f9c2b7e4d1a8c3e5b6f7a9d0e1c2b3a4f5e6d7c';

    private const URL = 'https://tiendaguarani.odoo.com';

    private const DATABASE = 'tiendaguarani-main-123456';

    private FakeOdooClient $odoo;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cms.shop.currency' => 'PYG']);
        Locale::query()->updateOrCreate(['code' => 'es'], ['name' => 'Español', 'is_base' => true, 'is_active' => true, 'is_public' => true, 'sort_order' => 0]);
        $this->useShop('checkout');
        Storage::fake('public');
        OdooHttpTransport::resolveHostsUsing(fn (string $host): array => ['93.184.215.14']);
        $this->app->instance(OdooClient::class, $this->odoo = new FakeOdooClient);
        $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'Ana Admin']);
        Connector::query()->updateOrCreate(['key' => OdooConnector::KEY], [
            'enabled' => true,
            'settings_json' => ['url' => self::URL, 'database' => self::DATABASE, 'login' => 'bot@tiendaguarani.com.py', 'transport' => 'auto', 'catalog_enabled' => true],
            'secrets' => [OdooConnector::SECRET_API_KEY => self::API_KEY],
            'bound_origin' => SiteUrl::origin(),
        ]);
    }

    protected function tearDown(): void
    {
        OdooHttpTransport::resolveHostsUsing(null);
        parent::tearDown();
    }

    public function test_rematch_forgets_the_previous_odoo_and_pairs_the_same_products_again_by_internal_reference(): void
    {
        [$order, $sent, $failed, $lead] = $this->previousOdoo();
        $products = Product::query()->orderBy('id')->pluck('id')->all();

        // Before: the new Odoo's products cannot be paired, their references belong to products linked to old ids.
        $this->sync()->requestFull();
        $before = $this->sync()->run();
        $this->assertSame(0, $before['counts']['created']);
        $this->assertContains('sku_taken', array_column($before['errors'], 'code'));

        $counts = $this->operations()->rematch($this->admin);

        // Only what was really sent counts as «not sent again»: the failed order with an Odoo id is sent again.
        $this->assertSame(['products' => 3, 'customers' => 1, 'orders' => 1, 'leads' => 1, 'without_reference' => 0], $counts);
        $this->assertSame(0, OdooLink::query()->count(), 'every id of the previous Odoo is forgotten');
        foreach ([$sent, $lead] as $entry) {
            $entry->refresh();
            $this->assertSame([OdooOutboxEntry::STATUS_SENT, null, null, OdooOutbox::WARNING_PREVIOUS_DATABASE], [$entry->status, $entry->odoo_model, $entry->odoo_id, $entry->warning], 'a sent record stays sent, without its id in the previous Odoo');
        }
        $this->assertFalse($this->operations()->hasOdooIds(), 'nothing is paired with the previous Odoo any more');
        $failed->refresh();
        $this->assertSame([OdooOutboxEntry::STATUS_FAILED, null, null, null], [$failed->status, $failed->odoo_model, $failed->odoo_id, $failed->odoo_name]);
        $this->assertNotNull(Order::query()->find($order->id), 'orders of the site are never deleted');
        $this->assertSame($products, Product::query()->orderBy('id')->pluck('id')->all(), 'products of the site are never deleted');
        $this->assertNotNull($this->sync()->cursor(OdooSyncCursor::STREAM_RECONCILE)->full_requested_at, 'the whole catalog is read again');
        $this->assertNull($this->sync()->cursor(OdooSyncCursor::STREAM_TEMPLATES)->cursor_write_date);

        // Registered in the connector's activity.
        $activity = $this->operations()->lastRematch();
        $this->assertSame(['manual', 'Ana Admin'], [$activity['reason'], $activity['by']]);
        $this->assertSame($counts, $activity['counts']);

        // The next run pairs the same products by internal reference: nothing created twice, nothing lost.
        $after = $this->sync()->run();
        $this->assertSame([], $after['errors']);
        $this->assertSame(0, $after['counts']['created']);
        $this->assertSame($products, Product::query()->orderBy('id')->pluck('id')->all());
        $this->assertSame([11, 12, 13], OdooLink::query()->where('odoo_model', 'product.template')->orderBy('odoo_id')->pluck('odoo_id')->all());
        $this->assertNull(OdooLink::query()->where('odoo_model', 'product.template')->value('fingerprint'), 'paired by reference: only prices and stock follow Odoo');
    }

    public function test_rematch_empties_the_odoo_ids_of_the_feature_settings(): void
    {
        $this->previousOdoo();
        $ids = ['product_filter_id' => 7, 'pricelist_id' => 3, 'warehouse_id' => 2, 'shipping_product_id' => 41, 'orders_team_id' => 5, 'leads_team_id' => 6];
        $connector = Connector::query()->where('key', OdooConnector::KEY)->firstOrFail();
        $connector->settings_json = array_replace((array) $connector->settings_json, $ids + ['product_filter' => 'category', 'price_source' => 'pricelist']);
        $connector->save();

        $this->operations()->rematch($this->admin);

        // They are ids of the previous database (another category, price list or team, or none, in the new one): the
        // catalog run and the sends that start within a minute must not use them. The other settings stay.
        $settings = $this->settings();
        $this->assertSame(array_fill_keys(array_keys($ids), null), array_intersect_key($settings, $ids));
        $this->assertSame(['category', 'pricelist', true], [$settings['product_filter'], $settings['price_source'], $settings['catalog_enabled']]);
        $this->assertSame(self::DATABASE, $settings['database']);
    }

    public function test_an_address_cleared_before_still_asks_when_the_next_one_is_saved(): void
    {
        $this->previousOdoo();
        $links = OdooLink::query()->count();
        $this->saveConnection(['url' => '', 'database' => '', 'rematch' => 'keep'])->assertSessionHasNoErrors();
        $this->assertSame('', $this->settings()['url']);

        // The previous Odoo's ids are still there: another Odoo must not keep them unasked.
        $this->saveConnection(['url' => 'https://otra.odoo.com', 'database' => 'otra-main-1'])->assertSessionHasErrors('rematch');
        $this->assertSame('', $this->settings()['url']);
        $this->assertSame($links, OdooLink::query()->count());
    }

    public function test_products_without_internal_reference_are_counted_before_rematching(): void
    {
        $this->sync()->run();
        $gorra = Product::query()->where('sku', 'GOR-TRK')->firstOrFail();
        $gorra->forceFill(['sku' => null])->save();

        $this->assertSame(1, $this->operations()->rematchCounts()['without_reference']);
    }

    public function test_only_administrators_rematch_and_never_during_a_catalog_run(): void
    {
        $this->sync()->run();
        $editor = User::factory()->create(['role' => 'editor']);
        try {
            $this->operations()->rematch($editor);
            $this->fail('an editor cannot rematch');
        } catch (AuthorizationException) {
        }

        $lock = Cache::lock(OdooCatalogSync::LOCK, 60);
        $this->assertTrue($lock->get());
        try {
            $this->operations()->rematch($this->admin);
            $this->fail('a running catalog sync would write ids of the old Odoo back');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('rematch', $exception->errors());
        } finally {
            $lock->release();
        }
        $this->assertSame(11, OdooLink::query()->count(), 'nothing forgotten');
    }

    public function test_saving_another_database_asks_whether_to_rematch(): void
    {
        $this->previousOdoo();
        $links = OdooLink::query()->count();

        // Another database without choosing: nothing saved, the form asks.
        $this->saveConnection(['database' => 'tiendaguarani-nueva-999'])->assertSessionHasErrors('rematch');
        $this->assertSame(self::DATABASE, $this->settings()['database']);
        $this->assertSame($links, OdooLink::query()->count());

        // The same database under a new address (or a copy): links kept.
        $this->saveConnection(['url' => 'https://erp.tiendaguarani.com.py', 'rematch' => 'keep'])->assertSessionHasNoErrors();
        $this->assertSame('https://erp.tiendaguarani.com.py', $this->settings()['url']);
        $this->assertSame($links, OdooLink::query()->count());
        $this->assertNull($this->operations()->lastRematch());

        // Another Odoo: links forgotten, recorded as a connection change.
        $this->saveConnection(['url' => 'https://otra.odoo.com', 'database' => 'otra-main-1', 'rematch' => 'rematch'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', __('odoo.rematch_done_connection'));
        $this->assertSame('otra-main-1', $this->settings()['database']);
        $this->assertSame(0, OdooLink::query()->count());
        $this->assertSame(['connection_changed', 'Ana Admin'], [$this->operations()->lastRematch()['reason'], $this->operations()->lastRematch()['by']]);
    }

    public function test_changing_only_the_user_or_the_key_or_a_first_connection_never_asks(): void
    {
        $this->previousOdoo();
        $this->saveConnection(['login' => 'otro@tiendaguarani.com.py', 'api_key' => str_repeat('a', 40)])->assertSessionHasNoErrors();
        $this->assertSame(12, OdooLink::query()->count());

        // No links yet: a new address is just the first connection.
        OdooLink::query()->delete();
        OdooOutboxEntry::query()->delete();
        $this->saveConnection(['url' => 'https://otra.odoo.com', 'database' => 'otra-main-1'])->assertSessionHasNoErrors();
        $this->assertSame('otra-main-1', $this->settings()['database']);
    }

    public function test_the_detail_offers_rematch_with_a_confirmation_and_shows_the_last_one(): void
    {
        $this->previousOdoo();

        $this->detail()->assertOk()->assertSee('data-odoo-rematch', false)
            ->assertSee(__('odoo.rematch_confirm', ['products' => 3, 'customers' => 1, 'orders' => 1, 'leads' => 1]), false)
            ->assertSee('name="rematch" value="rematch"', false)->assertSee('name="rematch" value="keep"', false);

        $editor = User::factory()->create(['role' => 'editor']);
        $this->actingAs($editor)->post(route('admin.connectors.odoo.rematch'))->assertForbidden();
        $this->assertSame(12, OdooLink::query()->count());

        $this->actingAs($this->admin)->post(route('admin.connectors.odoo.rematch'))
            ->assertRedirect(route('admin.connectors.show', ['connector' => 'odoo']).'#odoo-state')
            ->assertSessionHas('success', __('odoo.rematch_done'));
        $this->assertSame(0, OdooLink::query()->count());

        $this->detail()->assertSee('data-odoo-rematch-last', false)->assertSee('Ana Admin')
            ->assertDontSee('data-odoo-rematch-form', false);
    }

    public function test_mcp_rematch_needs_confirm_and_connectors_update_keeps_links_with_a_warning(): void
    {
        $this->previousOdoo();
        $this->withToken(McpApiKey::issue($this->admin, 'Odoo', 'full', null));

        $this->rpc('odoo_rematch')->assertOk()->assertJsonPath('error.code', -32602);
        $this->assertSame(12, OdooLink::query()->count());

        // Another database through MCP: saved, links kept as before, and a warning that points at odoo_rematch.
        $revision = $this->rpcData($this->rpc('connectors_get', ['connector' => 'odoo']))['data']['revision'];
        $update = $this->rpcData($this->rpc('connectors_update', ['connector' => 'odoo', 'expected_revision' => $revision, 'settings' => ['database' => 'otra-main-1']]));
        $this->assertSame('otra-main-1', $update['data']['settings']['database']);
        $this->assertSame(['odoo_links_kept'], array_column($update['warnings'] ?? [], 'code'));
        $this->assertSame(12, OdooLink::query()->count());
        $this->assertSame(12, $update['data']['odoo_status']['rematch']['links']);

        $data = $this->rpcData($this->rpc('odoo_rematch', ['confirm' => true]))['data'];
        $this->assertSame(3, $data['forgotten']['products']);
        $this->assertSame(0, OdooLink::query()->count());
        $this->assertSame([0, 'manual'], [$data['odoo_status']['rematch']['links'], $data['odoo_status']['rematch']['last']['reason']]);

        $this->withToken(McpApiKey::issue($this->admin, 'Odoo read', 'read-only', null));
        $this->rpc('odoo_rematch', ['confirm' => true])->assertOk()->assertJsonPath('error.code', -32003);
    }

    public function test_orders_sent_to_the_previous_odoo_are_not_sent_again_to_the_new_one(): void
    {
        $this->enableOrders();
        [$order, $sent] = $this->previousOdoo();
        $this->operations()->rematch($this->admin);

        // A bank transfer is queued when placed and again when the seller marks it paid: the second event comes now.
        $this->assertSame($sent->id, $this->outbox()->queueOrder($order)?->id, 'the order already went to Odoo');
        $this->assertSame(['sent' => 0, 'retrying' => 0, 'failed' => 0], $this->outbox()->run());
        $this->assertSame([], $this->odoo->created('sale.order'), 'nothing created in the new Odoo');

        // The order says where it went, without «Abrir en Odoo» (that id belongs to the previous database).
        $this->actingAs($this->admin)->get(route('admin.orders.show', $order))->assertOk()
            ->assertSee(__('odoo_outbox.warning_previous_database', ['name' => 'S00042']))
            ->assertDontSee(__('odoo_outbox.open_in_odoo'));

        // A later rematch counts nothing of it again.
        $this->assertSame(0, $this->operations()->rematchCounts()['orders']);
    }

    public function test_rematch_waits_for_an_order_being_sent_and_a_send_waits_for_the_rematch(): void
    {
        $this->enableOrders();
        $this->previousOdoo();
        $pending = OdooOutboxEntry::query()->create(['kind' => 'order', 'local_id' => 500, 'reference' => 'ORD-2026-000500']);

        // A send in progress (odoo:send-outbox holds the lock while it talks to Odoo): the rematch is refused.
        $lock = Cache::lock(OdooOutbox::LOCK, 60);
        $this->assertTrue($lock->get());
        try {
            $this->operations()->rematch($this->admin);
            $this->fail('the order being sent would save the id of the previous Odoo after the rematch');
        } catch (ValidationException $exception) {
            $this->assertSame([__('odoo.rematch_busy')], $exception->errors()['rematch']);
        }
        $this->assertSame(12, OdooLink::query()->count(), 'nothing forgotten');

        // The other way round: while the rematch holds the lock, the outbox sends nothing and the row stays pending.
        $calls = count($this->odoo->calls());
        try {
            $this->assertNull($this->outbox()->send($pending));
            $this->assertSame([OdooOutboxEntry::STATUS_PENDING, 0], [$pending->fresh()->status, $pending->fresh()->attempts]);
            $this->assertCount($calls, $this->odoo->calls(), 'nothing asked to Odoo');
        } finally {
            $lock->release();
        }
    }

    public function test_the_rematch_error_of_the_button_shows_once_in_estado(): void
    {
        $this->previousOdoo();
        $lock = Cache::lock(OdooCatalogSync::LOCK, 60);
        $this->assertTrue($lock->get());
        try {
            $this->actingAs($this->admin)->post(route('admin.connectors.odoo.rematch'))
                ->assertRedirect(route('admin.connectors.show', ['connector' => 'odoo']).'#odoo-state');
        } finally {
            $lock->release();
        }

        // Besides the page's error summary, once: next to the button, not in the connection form too.
        $html = $this->detail()->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '<p class="text-red-400 text-xs" role="alert">'.e(__('odoo.rematch_busy')).'</p>'));
    }

    public function test_save_and_test_with_a_rematch_still_reminds_to_check_the_features(): void
    {
        $this->previousOdoo();
        Http::fake(['*' => Http::failedConnection('cURL error 7: Failed to connect')]);

        // «Guardar y probar» redirects to the test: the reminder of the rematch travels with it, test ok or not.
        $this->saveConnection(['url' => 'https://otra.odoo.com', 'database' => 'otra-main-1', 'rematch' => 'rematch', 'then_test' => '1'])
            ->assertRedirect(route('admin.connectors.show', ['connector' => 'odoo']).'#odoo-test')
            ->assertSessionHasErrors('odoo_test')
            ->assertSessionHas('success', __('odoo.rematch_done_tested'));
        $this->assertSame(0, OdooLink::query()->count());
    }

    /**
     * The catalog imported from the current fake Odoo, then every link moved to ids of a «previous» Odoo, a customer
     * link, an order sent there, a failed one that got an Odoo id and a sent lead.
     *
     * @return array{0: Order, 1: OdooOutboxEntry, 2: OdooOutboxEntry, 3: OdooOutboxEntry}
     */
    private function previousOdoo(): array
    {
        $this->assertSame('ok', $this->sync()->run()['status']);
        OdooLink::query()->update(['odoo_id' => \DB::raw('odoo_id + 9000')]);
        OdooLink::query()->create(['odoo_model' => 'res.partner', 'odoo_id' => 9501, 'local_type' => OdooLink::LOCAL_PARTNER, 'local_key' => 'cliente@example.com']);
        $order = CheckoutFixtures::order();
        $sent = OdooOutboxEntry::query()->create(['kind' => 'order', 'local_id' => $order->id, 'reference' => $order->number, 'status' => 'sent', 'attempts' => 1, 'odoo_model' => 'sale.order', 'odoo_id' => 9042, 'odoo_name' => 'S00042', 'sent_at' => now()]);
        $failed = OdooOutboxEntry::query()->create(['kind' => 'order', 'local_id' => $order->id + 1, 'reference' => 'W-OTRO', 'status' => 'failed', 'attempts' => 1, 'error_reason' => 'rejected', 'odoo_model' => 'sale.order', 'odoo_id' => 9043, 'odoo_name' => 'S00043']);
        $lead = OdooOutboxEntry::query()->create(['kind' => 'lead', 'local_id' => 1, 'reference' => 'lead-1', 'status' => 'sent', 'attempts' => 1, 'odoo_model' => 'crm.lead', 'odoo_id' => 9077, 'sent_at' => now()]);
        $this->assertSame(12, OdooLink::query()->count());

        return [$order, $sent, $failed, $lead];
    }

    private function enableOrders(): void
    {
        $connector = Connector::query()->where('key', OdooConnector::KEY)->firstOrFail();
        $connector->settings_json = ['orders_enabled' => true] + (array) $connector->settings_json;
        $connector->save();
    }

    private function outbox(): OdooOutbox
    {
        return app(OdooOutbox::class);
    }

    private function operations(): OdooConnectionOperations
    {
        return app(OdooConnectionOperations::class);
    }

    private function sync(): OdooCatalogSync
    {
        return app(OdooCatalogSync::class);
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        return (array) Connector::query()->where('key', OdooConnector::KEY)->value('settings_json');
    }

    private function detail(): TestResponse
    {
        return $this->actingAs($this->admin)->get(route('admin.connectors.show', ['connector' => 'odoo']));
    }

    /** @param array<string, mixed> $input */
    private function saveConnection(array $input): TestResponse
    {
        return $this->actingAs($this->admin)->put(route('admin.connectors.odoo.connection'), $input + [
            'url' => $this->settings()['url'],
            'database' => $this->settings()['database'],
            'login' => $this->settings()['login'],
            'transport' => 'auto',
        ]);
    }

    /** @param array<string, mixed> $args */
    private function rpc(string $tool, array $args = []): TestResponse
    {
        return $this->postJson('/mcp/rpc', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]);
    }

    /** @return array<string, mixed> */
    private function rpcData(TestResponse $response): array
    {
        $response->assertOk()->assertJsonMissingPath('error');
        $this->assertFalse($response->json('result.isError'), (string) $response->json('result.content.0.text'));

        return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    }
}
