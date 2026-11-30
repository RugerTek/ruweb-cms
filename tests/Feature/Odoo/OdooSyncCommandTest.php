<?php

namespace Tests\Feature\Odoo;

use App\Connectors\Odoo\OdooConnector;
use App\Connectors\Odoo\OdooErrorReason;
use App\Contracts\Connectors\OdooClient;
use App\Models\Connector;
use App\Models\Locale;
use App\Models\OdooSyncCursor;
use App\Models\Product;
use App\Services\Odoo\Catalog\OdooCatalogSync;
use App\Support\SiteUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeOdooClient;
use Tests\TestCase;

/**
 * `odoo:sync-catalog` (plans: diseno-odoo.md §4.1, track B): scheduled every minute, it runs only when due, one run at
 * a time, and does nothing while the connector, the catalog function or the shop catalog is off.
 */
class OdooSyncCommandTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'clave-api-odoo-5e6f7a8b';

    private FakeOdooClient $odoo;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cms.shop.currency' => 'PYG']);
        Locale::query()->updateOrCreate(['code' => 'es'], ['name' => 'Español', 'is_base' => true, 'is_active' => true, 'is_public' => true, 'sort_order' => 0]);
        $this->useShop('catalog');
        Storage::fake('public');
        $this->app->instance(OdooClient::class, $this->odoo = new FakeOdooClient);
    }

    public function test_it_does_nothing_while_the_connector_or_its_catalog_is_off(): void
    {
        $this->artisan('odoo:sync-catalog')->expectsOutput('Odoo catalog: off (connector, catalog function or shop catalog disabled).')->assertSuccessful();

        $this->connect(['catalog_enabled' => false]);
        $this->artisan('odoo:sync-catalog --now')->expectsOutput('Odoo catalog: off (connector, catalog function or shop catalog disabled).')->assertSuccessful();

        $this->connect();
        $this->useShop('off');
        $this->artisan('odoo:sync-catalog --now')->assertSuccessful();

        $this->assertSame([], $this->odoo->calls());
        $this->assertSame(0, Product::query()->count());
    }

    public function test_it_runs_when_due_and_then_waits_for_the_interval(): void
    {
        $this->connect(['sync_every_minutes' => '30']);

        $this->artisan('odoo:sync-catalog')->expectsOutputToContain('Odoo catalog: ok (created=3')->assertSuccessful();
        $this->assertSame(3, Product::query()->count());

        $calls = count($this->odoo->calls());
        $this->artisan('odoo:sync-catalog')->expectsOutput('Odoo catalog: not due yet.')->assertSuccessful();
        $this->assertCount($calls, $this->odoo->calls(), 'not due: Odoo is not called');

        $this->travel(29)->minutes();
        $this->artisan('odoo:sync-catalog')->expectsOutput('Odoo catalog: not due yet.')->assertSuccessful();
        $this->travel(1)->minutes();
        $this->artisan('odoo:sync-catalog')->expectsOutputToContain('Odoo catalog: ok')->assertSuccessful();
    }

    public function test_sync_now_and_sync_everything_are_picked_up_by_the_next_minute(): void
    {
        $this->connect();
        $this->artisan('odoo:sync-catalog')->assertSuccessful();
        $this->odoo->touch('product.template', 12, ['list_price' => 70000.0]);

        app(OdooCatalogSync::class)->requestNow();
        $this->artisan('odoo:sync-catalog')->expectsOutputToContain('updated=1')->assertSuccessful();
        $this->assertNull(app(OdooCatalogSync::class)->cursor(OdooSyncCursor::STREAM_TEMPLATES)->requested_at);

        $this->artisan('odoo:sync-catalog --full')->expectsOutputToContain('unchanged=6')->assertSuccessful();
        $this->assertNull(app(OdooCatalogSync::class)->cursor(OdooSyncCursor::STREAM_RECONCILE)->full_requested_at);
    }

    public function test_a_failed_run_exits_with_an_error_and_a_safe_message(): void
    {
        $this->connect();
        $this->odoo->failWith(OdooErrorReason::InvalidCredentials, 'Invalid apikey');

        $this->artisan('odoo:sync-catalog')
            ->expectsOutput('Odoo catalog: failed')
            ->expectsOutput('- '.__('odoo.error_invalid_credentials'))
            ->doesntExpectOutputToContain(self::API_KEY)
            ->assertFailed();
    }

    public function test_one_run_at_a_time(): void
    {
        $this->connect();
        $lock = Cache::lock(OdooCatalogSync::LOCK, 60);
        $lock->get();

        $this->artisan('odoo:sync-catalog')->expectsOutput('Odoo catalog: another run is in progress.')->assertSuccessful();
        $this->assertSame([], $this->odoo->calls());

        $lock->release();
    }

    public function test_without_a_bound_odoo_client_it_is_off(): void
    {
        $this->connect();
        $this->app->offsetUnset(OdooClient::class);

        $this->artisan('odoo:sync-catalog --now')->expectsOutput('Odoo catalog: off (connector, catalog function or shop catalog disabled).')->assertSuccessful();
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
