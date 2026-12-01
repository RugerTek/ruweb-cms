<?php

namespace Tests\Feature\Odoo;

use App\Connectors\ConnectorRegistry;
use App\Connectors\ConnectorStatus;
use App\Connectors\Odoo\OdooConnector;
use App\Connectors\Odoo\OdooLanguage;
use App\Connectors\Odoo\Transport\OdooHttpTransport;
use App\Connectors\Odoo\Transport\XmlRpcCodec;
use App\Models\Connector;
use App\Models\OdooOutboxEntry;
use App\Models\OdooSyncCursor;
use App\Models\User;
use App\Services\Connectors\Odoo\OdooConnectionOperations;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Admin > Connectors > Odoo: connection with the encrypted API key, "Test connection", features, sync and retries. */
class OdooConnectionPanelTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://tiendaguarani.odoo.com';

    private const KEY = '0f9c2b7e4d1a8c3e5b6f7a9d0e1c2b3a4f5e6d7c';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        OdooHttpTransport::resolveHostsUsing(fn (string $host): array => ['93.184.215.14']);
    }

    protected function tearDown(): void
    {
        OdooHttpTransport::resolveHostsUsing(null);
        parent::tearDown();
    }

    private function detail(): TestResponse
    {
        return $this->actingAs($this->admin)->get(route('admin.connectors.show', ['connector' => 'odoo']));
    }

    /** @param array<string, mixed> $input */
    private function saveConnection(array $input = []): TestResponse
    {
        return $this->actingAs($this->admin)->put(route('admin.connectors.odoo.connection'), $input + [
            'url' => self::URL.'/odoo/sales',
            'database' => 'tiendaguarani-main-1234567',
            'login' => 'web@tiendaguarani.com.py',
            'transport' => 'auto',
            'api_key' => self::KEY,
        ]);
    }

    private static function xml(mixed $value): string
    {
        return '<?xml version="1.0"?><methodResponse><params><param>'.XmlRpcCodec::encodeValue($value).'</param></params></methodResponse>';
    }

    private static function fault(string $faultString): string
    {
        return '<?xml version="1.0"?><methodResponse><fault>'.XmlRpcCodec::encodeValue(['faultCode' => 1, 'faultString' => "Traceback (most recent call last):\n  File \"odoo/http.py\"\n".$faultString]).'</fault></methodResponse>';
    }

    /**
     * An Odoo over XML-RPC with the demo store's apps; $override answers a call first (null = default answer).
     *
     * @param  list<string>  $modules
     * @param  (Closure(string, Request): ?string)|null  $override  receives the methodName or the model
     * @param  bool  $json2Off  `/json/2` answers 404 (JSON-2 disabled on the server)
     */
    private function fakeOdoo(string $version = '17.0', array $modules = ['product', 'stock', 'sale', 'sale_management', 'crm', 'website_sale'], mixed $uid = 7, ?Closure $override = null, bool $json2Off = false): void
    {
        [$major, $minor] = array_map('intval', explode('.', $version));
        Http::swap(new HttpFactory(app(Dispatcher::class)));
        if ($json2Off) {
            Http::fake([self::URL.'/json/2/*' => Http::response('<html>Not Found</html>', 404)]);
        }
        Http::fake([
            self::URL.'/xmlrpc/2/common' => function (Request $request) use ($version, $major, $minor, $uid, $override) {
                $method = preg_match('#<methodName>([^<]+)</methodName>#', $request->body(), $match) === 1 ? $match[1] : '';
                $answer = $override ? $override($method, $request) : null;

                return Http::response($answer ?? match ($method) {
                    'version' => self::xml(['server_version' => $version, 'server_version_info' => [$major, $minor, 0, 'final', 0, '']]),
                    'authenticate' => self::xml($uid),
                    default => self::fault('Exception: unknown'),
                });
            },
            self::URL.'/xmlrpc/2/object' => function (Request $request) use ($modules, $override) {
                preg_match_all('#<param><value><string>([^<]*)</string></value></param>#', $request->body(), $strings);
                [$model, $method] = [$strings[1][2] ?? '', $strings[1][3] ?? ''];
                $answer = $override ? $override($model, $request) : null;

                return Http::response($answer ?? match (true) {
                    $model === 'ir.module.module' => self::xml(array_map(fn (string $name, int $id) => ['id' => $id, 'name' => $name], $modules, array_keys($modules))),
                    $model === 'res.users' => self::xml([['id' => 7, 'name' => 'Bot Ruweb', 'login' => 'web@tiendaguarani.com.py']]),
                    $model === 'res.company' => self::xml([['id' => 1, 'currency_id' => [1, 'PYG']]]),
                    $model === 'res.lang' => self::xml([['id' => 80, 'code' => 'es_PY']]),
                    $model === 'product.category' => self::xml([['id' => 4, 'complete_name' => 'All / Indumentaria']]),
                    $model === 'stock.warehouse' => self::xml([['id' => 1, 'name' => 'Depósito Central']]),
                    $method === 'search_count' => self::xml(0),
                    default => self::xml([]),
                });
            },
            self::URL.'/web/version' => Http::response(['version' => $version, 'version_info' => [$major, $minor, 0, 'final', 0, '']]),
        ]);
    }

    private function runConnectionTest(): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('admin.connectors.odoo.test'));
    }

    public function test_the_detail_starts_unconfigured_and_editors_are_kept_out(): void
    {
        $this->useShop('off', 'off');
        $this->assertSame(ConnectorStatus::NeedsAction, app(ConnectorRegistry::class)->status('odoo'));

        $this->detail()->assertOk()
            ->assertSee('data-odoo-detail', false)
            ->assertSee(__('odoo.requirement_credentials'))
            ->assertSee('data-odoo-key-status="missing"', false)
            ->assertSee('data-odoo-test-result="never"', false)
            ->assertSee(__('odoo.feature_needs_shop'))
            ->assertSee(route('admin.connectors.odoo.connection'), false);

        $editor = User::factory()->create(['role' => 'editor']);
        $this->actingAs($editor)->get(route('admin.connectors.show', ['connector' => 'odoo']))->assertForbidden();
        $this->actingAs($editor)->put(route('admin.connectors.odoo.connection'), ['url' => self::URL, 'api_key' => self::KEY])->assertForbidden();
        $this->actingAs($editor)->post(route('admin.connectors.odoo.test'))->assertForbidden();
        $this->actingAs($editor)->put(route('admin.connectors.odoo.features'), ['catalog_enabled' => '1'])->assertForbidden();
        $this->actingAs($editor)->post(route('admin.connectors.odoo.sync'))->assertForbidden();
        $this->actingAs($editor)->post(route('admin.connectors.odoo.retry'))->assertForbidden();
        $this->assertDatabaseMissing('connectors', ['key' => 'odoo']);

        $this->expectException(AuthorizationException::class);
        app(OdooConnectionOperations::class)->saveConnection($editor, ['url' => self::URL], self::KEY);
    }

    public function test_the_api_key_is_saved_encrypted_and_never_shown(): void
    {
        $this->saveConnection()->assertRedirect(route('admin.connectors.show', ['connector' => 'odoo']))->assertSessionHasNoErrors();

        $record = Connector::query()->where('key', 'odoo')->firstOrFail();
        $this->assertSame(self::URL, $record->settings_json['url']);
        $this->assertSame('tiendaguarani-main-1234567', $record->settings_json['database']);
        $this->assertSame(self::KEY, $record->secret(OdooConnector::SECRET_API_KEY));
        $this->assertSame(config('app.url'), $record->bound_origin);
        $raw = (array) DB::table('connectors')->where('key', 'odoo')->first();
        foreach ($raw as $column => $value) {
            $this->assertStringNotContainsString(self::KEY, (string) $value, $column);
        }
        $this->assertStringNotContainsString(self::KEY, json_encode($record->toArray()));
        $this->assertSame(ConnectorStatus::Available, app(ConnectorRegistry::class)->status('odoo'));

        $this->detail()->assertOk()
            ->assertSee('data-odoo-key-status="saved"', false)
            ->assertDontSee(self::KEY)
            ->assertDontSee(substr(self::KEY, -6));

        // Saving again without a key keeps it; typing one replaces it.
        $this->saveConnection(['api_key' => '', 'login' => 'otro@tiendaguarani.com.py'])->assertSessionHasNoErrors();
        $this->assertSame(self::KEY, $record->fresh()->secret(OdooConnector::SECRET_API_KEY));
        $this->saveConnection(['api_key' => 'a1b2c3d4e5f6a7b8c9d0a1b2c3d4e5f6a7b8c9d0'])->assertSessionHasNoErrors();
        $this->assertSame('a1b2c3d4e5f6a7b8c9d0a1b2c3d4e5f6a7b8c9d0', $record->fresh()->secret(OdooConnector::SECRET_API_KEY));

        // "Delete the saved API key".
        $this->saveConnection(['api_key' => '', 'forget_api_key' => '1'])->assertSessionHasNoErrors();
        $this->assertNull($record->fresh()->secrets);
        $this->assertSame(ConnectorStatus::NeedsAction, app(ConnectorRegistry::class)->status('odoo'));
    }

    public function test_bad_input_is_refused_without_echoing_the_key(): void
    {
        $this->saveConnection(['url' => 'http://tiendaguarani.odoo.com'])->assertSessionHasErrors(['url' => __('odoo.error_url_https')]);
        $this->assertNull(session()->getOldInput('api_key'));
        $this->saveConnection(['url' => 'https://user:secret@tiendaguarani.odoo.com'])->assertSessionHasErrors('url');
        $this->saveConnection(['api_key' => 'with spaces in it 1234'])->assertSessionHasErrors(['api_key' => __('odoo.error_api_key_format')]);
        $this->saveConnection(['database' => 'bad database!'])->assertSessionHasErrors('database');
        $this->saveConnection(['transport' => 'soap'])->assertSessionHasErrors('transport');
        $this->assertNull(Connector::query()->where('key', 'odoo')->first()?->secrets);

        // A copy restored on another domain asks for the key again.
        $this->saveConnection()->assertSessionHasNoErrors();
        config(['app.url' => 'https://copia.example.com']);
        $this->assertSame(ConnectorStatus::NeedsAction, app(ConnectorRegistry::class)->status('odoo'));
        $this->detail()->assertOk()->assertSee('data-odoo-key-status="unusable"', false);
    }

    public function test_test_connection_shows_version_user_and_features(): void
    {
        $this->saveConnection();
        $this->fakeOdoo('17.0', ['product', 'sale', 'sale_management']);

        $this->runConnectionTest()->assertRedirect(route('admin.connectors.show', ['connector' => 'odoo']).'#odoo-test')->assertSessionHas('success', __('odoo.test_ok'));

        $row = OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->firstOrFail();
        $this->assertSame(OdooSyncCursor::STATUS_OK, $row->last_status);
        $this->assertSame('xmlrpc', $row->state_json['transport']);
        $this->assertSame(['product', 'sale', 'sale_management'], $row->state_json['modules']);
        $this->assertSame('All / Indumentaria', $row->state_json['choices']['categories'][4]);
        $this->assertSame(['es_PY', 'es_PY'], [$row->state_json['languages'][0], $row->state_json['lang']], 'the catalog is read in the site language');
        $this->assertArrayNotHasKey('language', $row->state_json['warnings']);
        $this->assertStringNotContainsString(self::KEY, json_encode($row->toArray()));
        $this->assertSame(['transport' => 'xmlrpc'], ['transport' => app(OdooConnectionOperations::class)->capabilities()?->transport->value]);

        $this->detail()->assertOk()
            ->assertSee('data-odoo-test-result="ok"', false)
            ->assertSee('17.0')
            ->assertSee('Bot Ruweb')
            ->assertSee('data-odoo-feature="catalog" data-ok="1"', false)
            ->assertSee('data-odoo-feature="orders" data-ok="1"', false)
            ->assertSee('data-odoo-feature="leads" data-ok="0"', false)
            ->assertSee(__('odoo.test_missing_app', ['feature' => __('odoo.feature_leads'), 'app' => __('odoo.module_crm')]))
            ->assertSee(__('odoo.test_without_stock'))
            ->assertSee('All / Indumentaria')
            ->assertSee('data-odoo-lang', false)
            ->assertSee(__('odoo.field_product_filter_help'))
            ->assertDontSee(self::KEY);

        // Changing the address forgets the test (it was about another Odoo).
        $this->saveConnection(['url' => 'https://otra.odoo.com', 'api_key' => '']);
        $this->assertNull(app(OdooConnectionOperations::class)->capabilities());
        $this->detail()->assertSee('data-odoo-test-result="never"', false);
    }

    public function test_an_odoo_without_the_sites_language_warns_that_products_come_in_english(): void
    {
        $this->saveConnection();
        $this->fakeOdoo('18.0', override: fn (string $model) => $model === 'res.lang' ? self::xml([['id' => 30, 'code' => 'fr_FR']]) : null);

        $this->runConnectionTest()->assertSessionHas('success', __('odoo.test_ok'));

        $row = OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->firstOrFail();
        $this->assertSame(['fr_FR'], $row->state_json['languages']);
        $this->assertNull($row->state_json['lang']);
        $this->detail()->assertSee('data-odoo-warning="language"', false)->assertDontSee('data-odoo-lang', false);
    }

    public function test_odoo_19_goes_over_json2_and_falls_back_to_xmlrpc(): void
    {
        $this->saveConnection();
        Http::swap(new HttpFactory(app(Dispatcher::class)));
        Http::fake([
            self::URL.'/xmlrpc/2/common' => Http::response(self::xml(['server_version' => '19.0', 'server_version_info' => [19, 0, 0, 'final', 0, '']])),
            self::URL.'/json/2/res.users/context_get' => Http::response(['lang' => 'es_PY', 'tz' => 'America/Asuncion', 'uid' => 7]),
            self::URL.'/json/2/res.users/search_read' => Http::response([['id' => 7, 'name' => 'Bot Ruweb', 'login' => 'web@tiendaguarani.com.py']]),
            self::URL.'/json/2/ir.module.module/search_read' => Http::response([['id' => 1, 'name' => 'product'], ['id' => 2, 'name' => 'crm']]),
            self::URL.'/json/2/res.company/search_read' => Http::response([['id' => 1, 'currency_id' => [2, 'USD']]]),
            self::URL.'/json/2/*/search_count' => Http::response(0),
            self::URL.'/json/2/*' => Http::response([]),
        ]);
        $this->runConnectionTest()->assertSessionHasNoErrors();
        $this->assertSame('json2', app(OdooConnectionOperations::class)->capabilities()?->transport->value);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/json/2/') && $request->hasHeader('Authorization', 'bearer '.self::KEY));
        $this->detail()->assertSee('data-odoo-warning="currency"', false)->assertSee(__('odoo.transport_json2'));

        // JSON-2 turned off on that server: Auto keeps working over XML-RPC and says so.
        $this->fakeOdoo('19.0', json2Off: true);
        $this->runConnectionTest()->assertSessionHasNoErrors();
        $this->assertSame('xmlrpc', app(OdooConnectionOperations::class)->capabilities()?->transport->value);
        $this->detail()->assertSee(__('odoo.test_fallback_xmlrpc'));
    }

    public function test_failures_explain_what_to_fix(): void
    {
        // More tests than `throttle:6,1` lets an administrator run in a minute.
        $this->withoutMiddleware(ThrottleRequests::class);
        // Nothing saved yet.
        $this->runConnectionTest()->assertSessionHasErrors('odoo_test');
        $this->detail()->assertSee('data-odoo-reason="not_configured"', false)->assertSee(__('odoo.error_not_configured'));

        $this->saveConnection();
        $cases = [
            'invalid_credentials' => fn () => $this->fakeOdoo(uid: false),
            'database_not_found' => fn () => $this->fakeOdoo(override: fn (string $what) => $what === 'authenticate' ? self::fault('psycopg2.OperationalError: FATAL:  database "tiendaguarani-main-1234567" does not exist') : null),
            'api_not_in_plan' => fn () => $this->fakeOdoo(override: fn (string $what) => $what === 'res.users' ? self::fault('odoo.exceptions.AccessDenied: Access to the external API is only available on Custom Odoo pricing plans.') : null),
            'unsupported_version' => fn () => $this->fakeOdoo('15.0'),
            'not_odoo' => function () {
                Http::swap(new HttpFactory(app(Dispatcher::class)));
                Http::fake([self::URL.'/*' => Http::response('<html>Not Found</html>', 404)]);
            },
            'timeout' => function () {
                Http::swap(new HttpFactory(app(Dispatcher::class)));
                Http::fake([self::URL.'/*' => Http::failedConnection('cURL error 28: Operation timed out for '.self::URL)]);
            },
        ];
        foreach ($cases as $reason => $fake) {
            $fake();
            $this->runConnectionTest()->assertSessionHasErrors(['odoo_test' => __('odoo.test_failed')]);
            $row = OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->firstOrFail();
            $this->assertSame($reason, $row->last_errors[0]['reason']);
            $this->detail()->assertOk()
                ->assertSee('data-odoo-reason="'.$reason.'"', false)
                ->assertSee(__('odoo.error_'.$reason))
                ->assertDontSee(self::KEY)
                ->assertDontSee('Traceback');
        }
        // Saving the connection started the count again.
        $this->assertSame(count($cases), $row->consecutive_failures);
    }

    public function test_a_failed_test_is_never_shown_as_connected_and_keeps_what_was_chosen(): void
    {
        $this->saveConnection();
        $this->fakeOdoo();
        $this->runConnectionTest()->assertSessionHas('success', __('odoo.test_ok'));
        $this->actingAs($this->admin)->post(route('admin.connectors.activate', ['connector' => 'odoo']))->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put(route('admin.connectors.odoo.features'), [
            'product_filter' => 'category', 'product_filter_category_id' => '4', 'product_owner' => 'keep_manual', 'price_source' => 'list_price',
            'warehouse_id' => '1', 'sync_every_minutes' => '15', 'order_trigger' => 'placed_manual', 'lead_forms_all' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertSame(ConnectorStatus::Connected, app(ConnectorRegistry::class)->status('odoo'));
        $lastGood = OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->value('last_success_at');

        // «Guardar y probar» with a wrong key (only the key changes: same Odoo database).
        $this->travel(5)->minutes();
        $this->fakeOdoo(uid: false);
        $this->saveConnection(['api_key' => 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678', 'then_test' => '1']);
        $this->assertSame(ConnectorStatus::Failing, app(ConnectorRegistry::class)->status('odoo'));
        $this->assertSame([true, 'odoo.requirement_credentials_failing'], [app(OdooConnector::class)->requirements()[0]->met, app(OdooConnector::class)->requirements()[0]->message]);
        // The languages belong to the database too: the catalog keeps reading names in the site's language.
        $this->assertNotNull(OdooLanguage::forSite());

        $lastGoodText = __('odoo.last_success', ['date' => Carbon::parse($lastGood)->format('d/m/Y H:i')]);
        $grid = $this->actingAs($this->admin)->get(route('admin.connectors.index'))->assertOk()
            ->assertSee('data-status="failing"', false)
            ->assertSee(__('connectors.status_failing'))
            ->assertSee('data-odoo-card="test_failed" data-odoo-reason="invalid_credentials"', false)
            ->assertSee(__('odoo.card_test_failed', ['reason' => __('odoo.error_invalid_credentials')]))
            ->assertSee($lastGoodText)
            ->assertDontSee('data-odoo-card="connected"', false)
            ->getContent();
        $this->assertStringNotContainsString('>'.__('connectors.status_connected').'<', preg_replace('/\s+/', '', $grid));
        $html = $this->detail()->assertOk()
            ->assertSee('data-status="failing"', false)
            ->assertSee('data-odoo-card="test_failed"', false)
            ->assertSee('data-odoo-test-result="failed"', false)
            ->assertSee('data-odoo-last-success', false)
            ->assertSee($lastGoodText)
            // The lists of the last good test stay (same database): the selects are not emptied.
            ->assertDontSee(__('odoo.choices_untested'))
            ->assertSee('<option value="4" selected>All / Indumentaria</option>', false)
            ->assertDontSee(self::KEY)
            ->getContent();
        $this->assertStringNotContainsString('a1b2c3d4e5f60718293a4b5c6d7e8f9012345678', $html);

        // Saving «Funciones» in that state keeps what was chosen, even with the selects not sent at all.
        $this->actingAs($this->admin)->put(route('admin.connectors.odoo.features'), [
            'product_filter' => 'category', 'product_owner' => 'keep_manual', 'price_source' => 'list_price',
            'sync_every_minutes' => '15', 'order_trigger' => 'placed_manual', 'lead_forms_all' => '1',
        ])->assertSessionHasNoErrors();
        $settings = app(ConnectorRegistry::class)->settings('odoo');
        $this->assertSame([4, 1], [$settings['product_filter_id'], $settings['warehouse_id']]);

        // A good test brings it back.
        $this->fakeOdoo();
        $this->runConnectionTest()->assertSessionHas('success', __('odoo.test_ok'));
        $this->assertSame(ConnectorStatus::Connected, app(ConnectorRegistry::class)->status('odoo'));
        $this->actingAs($this->admin)->get(route('admin.connectors.index'))->assertSee('data-odoo-card="connected"', false)->assertDontSee('data-odoo-card="test_failed"', false);
        $this->assertSame('odoo.requirement_credentials_met', app(OdooConnector::class)->requirements()[0]->message);
    }

    public function test_activate_features_and_odoo_decides_needs_a_confirmation(): void
    {
        $this->saveConnection();
        $this->actingAs($this->admin)->post(route('admin.connectors.activate', ['connector' => 'odoo']))->assertSessionHasNoErrors();
        $this->assertSame(ConnectorStatus::Connected, app(ConnectorRegistry::class)->status('odoo'));
        // The category is one of the options of the last «Probar conexión».
        OdooSyncCursor::query()->create(['stream' => OdooSyncCursor::STREAM_CONNECTION, 'last_status' => OdooSyncCursor::STATUS_OK, 'state_json' => ['choices' => ['categories' => [4 => 'All / Indumentaria']]]]);

        $features = fn (array $input) => $this->actingAs($this->admin)->put(route('admin.connectors.odoo.features'), $input + [
            'product_filter' => 'category', 'product_filter_id' => '4', 'product_owner' => 'keep_manual', 'price_source' => 'list_price',
            'warehouse_id' => '', 'sync_every_minutes' => '30', 'order_trigger' => 'paid_only', 'lead_forms' => 'all', 'lead_source' => ' Sitio web ',
        ]);
        $features(['catalog_enabled' => '1', 'leads_enabled' => '1'])->assertSessionHasNoErrors();
        $settings = app(ConnectorRegistry::class)->settings('odoo');
        $this->assertTrue($settings['catalog_enabled']);
        $this->assertFalse($settings['orders_enabled']);
        $this->assertTrue($settings['leads_enabled']);
        $this->assertSame(4, $settings['product_filter_id']);
        $this->assertNull($settings['warehouse_id']);
        $this->assertSame('30', $settings['sync_every_minutes']);
        $this->assertSame('Sitio web', $settings['lead_source']);
        $this->assertSame(self::URL, $settings['url']);

        $features(['product_owner' => 'odoo'])->assertSessionHasErrors(['product_owner' => __('odoo.owner_confirm_required')]);
        $this->assertSame('keep_manual', app(ConnectorRegistry::class)->settings('odoo')['product_owner']);
        $features(['product_owner' => 'odoo', 'confirm_odoo_owner' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('odoo', app(ConnectorRegistry::class)->settings('odoo')['product_owner']);
        $features(['lead_forms' => 'contact;drop'])->assertSessionHasErrors('lead_forms');
        $features(['catalog_enabled' => '1', 'product_owner' => 'odoo'])->assertSessionHasNoErrors();

        $this->detail()->assertOk()->assertSee('data-odoo-sync', false);
    }

    public function test_sync_now_retry_failed_and_key_expiry(): void
    {
        $this->saveConnection(['api_key_expires_on' => now()->addDays(5)->format('Y-m-d')]);
        $this->detail()->assertSee('data-odoo-key-expiry', false)->assertSee(trans_choice('odoo.key_expires_soon', 5, ['count' => 5]));
        // The grid card warns too, not only the detail.
        $this->actingAs($this->admin)->get(route('admin.connectors.index'))->assertOk()
            ->assertSee('data-odoo-card="key_expiring"', false)->assertSee(trans_choice('odoo.key_expires_soon', 5, ['count' => 5]));

        // «Sincronizar ahora» / «Sincronizar todo» go through OdooCatalogSync::requestNow() / requestFull().
        $this->actingAs($this->admin)->post(route('admin.connectors.odoo.sync'))->assertSessionHas('success', __('odoo.sync_requested'));
        $this->assertNotNull(OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_TEMPLATES)->value('requested_at'));
        $this->assertNull(OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_RECONCILE)->value('full_requested_at'));
        OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_TEMPLATES)->update(['cursor_write_date' => '2026-11-30 10:00:00', 'cursor_id' => 9]);
        $this->actingAs($this->admin)->post(route('admin.connectors.odoo.sync'), ['full' => '1'])->assertSessionHas('success', __('odoo.sync_full_requested'));
        $this->assertNotNull(OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_RECONCILE)->value('full_requested_at'));
        $this->assertNull(OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_TEMPLATES)->value('cursor_write_date'));

        // The catalog state comes from the `templates` row: counts, «Importando: N de M», errors and the alert after
        // cms.odoo.failing_runs_before_alert failed runs in a row (on the detail and on the grid card).
        OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_TEMPLATES)->update([
            'last_status' => OdooSyncCursor::STATUS_PARTIAL, 'last_finished_at' => now(), 'state_json' => json_encode(['total' => 340, 'done' => 120]),
            'last_counts' => json_encode(['created' => 120, 'updated' => 0]), 'last_errors' => json_encode([['code' => 'currency', 'params' => ['odoo' => 'USD', 'site' => 'PYG'], 'odoo_id' => null, 'name' => null]]),
        ]);
        $this->detail()->assertSee(__('odoo_sync.progress', ['done' => 120, 'total' => 340]))->assertSee(__('odoo_sync.count_created').': 120')
            ->assertSee(__('odoo_sync.error_currency', ['odoo' => 'USD', 'site' => 'PYG']))->assertDontSee('data-odoo-catalog-failing', false);
        OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_TEMPLATES)->update(['last_status' => OdooSyncCursor::STATUS_FAILED, 'consecutive_failures' => 5]);
        $this->detail()->assertSee('data-odoo-catalog-failing', false)->assertSee(trans_choice('odoo.catalog_failing', 5, ['count' => 5]));
        $record = Connector::query()->where('key', OdooConnector::KEY)->firstOrFail();
        $record->forceFill(['enabled' => true, 'settings_json' => ['catalog_enabled' => true] + (array) $record->settings_json])->save();
        $this->actingAs($this->admin)->get(route('admin.connectors.index'))->assertSee('data-odoo-card="catalog_failing"', false);

        $failed = OdooOutboxEntry::query()->create(['kind' => 'order', 'local_id' => 1, 'reference' => 'ORD-2026-000001', 'status' => 'failed', 'attempts' => 8, 'error_reason' => 'rejected', 'error_detail' => 'Missing partner']);
        OdooOutboxEntry::query()->create(['kind' => 'lead', 'local_id' => 1, 'reference' => 'lead-1', 'status' => 'sent', 'attempts' => 1]);
        $this->detail()->assertSee('data-odoo-retry', false)->assertSee(trans_choice('odoo.outbox_failed', 1, ['count' => 1]));
        $this->actingAs($this->admin)->post(route('admin.connectors.odoo.retry'))->assertSessionHas('success', trans_choice('odoo.retry_queued', 1, ['count' => 1]));
        $failed->refresh();
        $this->assertSame(['pending', 0], [$failed->status, $failed->attempts]);
        $this->assertSame(1, OdooOutboxEntry::query()->where('status', 'sent')->count());
    }
}
