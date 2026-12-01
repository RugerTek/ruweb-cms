<?php

namespace Tests\Feature;

use App\Connectors\Meta\Connect\MetaConnection;
use App\Connectors\Meta\Connect\MetaConnectionStore;
use App\Connectors\Meta\MetaCatalogConnector;
use App\Connectors\MetaPixel\MetaPixelConnector;
use App\Connectors\Odoo\OdooConnector;
use App\Connectors\Sources\ShopProductSource;
use App\Http\Controllers\McpServerController;
use App\Http\Middleware\EnforceMcpScopes;
use App\Models\Connector;
use App\Models\McpApiKey;
use App\Models\OdooOutboxEntry;
use App\Models\OdooSyncCursor;
use App\Models\User;
use App\Services\Connectors\ConnectorOperations;
use App\Services\Connectors\Odoo\OdooConnectionOperations;
use App\Services\Marketing\MetaPixel;
use App\Services\Marketing\MetaPixelOperations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeCatalogSource;
use Tests\TestCase;

/** connectors_* MCP tools and REST mirror (PLAN.md §4.9, stage 2 track 2D), over the fake connector of the P0. */
class McpConnectorsTest extends TestCase
{
    use RefreshDatabase;

    private const TOOLS = ['connectors_list', 'connectors_get', 'connectors_preview', 'connectors_update', 'connectors_rotate_token'];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeConnectors();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->as($this->admin);
    }

    private function as(User $user, string $scope = 'full'): void
    {
        $this->withToken(McpApiKey::issue($user, 'Connectors '.$scope, $scope, null));
    }

    private function rpc(string $tool, array $args = []): TestResponse
    {
        return $this->postJson('/mcp/rpc', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]);
    }

    private function rpcData(TestResponse $response): array
    {
        $response->assertOk()->assertJsonMissingPath('error');
        $this->assertFalse($response->json('result.isError'), (string) $response->json('result.content.0.text'));

        return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function revision(): string
    {
        return $this->rpcData($this->rpc('connectors_get', ['connector' => 'meta']))['data']['revision'];
    }

    private function activated(): Connector
    {
        $this->useShop('catalog');

        return app(ConnectorOperations::class)->activate($this->admin, 'meta');
    }

    public function test_the_tools_exist_whatever_the_shop_mode_and_follow_the_mcp_contract(): void
    {
        foreach (['off', 'catalog'] as $mode) {
            $this->useShop($mode);
            $tools = array_column($this->postJson('/mcp/rpc', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk()->json('result.tools'), 'name');
            $this->assertSame(self::TOOLS, array_values(array_intersect($tools, self::TOOLS)), "shop {$mode}");
        }
        $resolve = new \ReflectionMethod(McpServerController::class, 'resolveHandler');
        $this->assertSame([], array_values(array_filter(self::TOOLS, fn ($tool) => $resolve->invoke(app(McpServerController::class), $tool) === null)));
        $this->assertSame(['connectors_list', 'connectors_get'], array_values(array_intersect(self::TOOLS, EnforceMcpScopes::reads())));
        $doc = (string) file_get_contents(base_path('docs/operations/mcp.md'));
        $this->assertSame([], array_values(array_filter(self::TOOLS, fn ($tool) => ! str_contains($doc, '`'.$tool.'`'))));
        $this->rpc('connectors_get', ['connector' => 'nope'])->assertOk()->assertJsonPath('error.code', -32602);
        $this->getJson('/mcp/connectors/nope')->assertNotFound();
    }

    public function test_list_and_get_report_status_requirements_and_settings(): void
    {
        $this->useShop('off');
        $list = $this->rpcData($this->rpc('connectors_list'))['data'];
        $this->assertSame(['meta'], array_column($list, 'key'));
        $this->assertSame(['needs_action', false, 'shop_catalog'], [$list[0]['status'], $list[0]['enabled'], $list[0]['requirements'][0]['key']]);
        $this->assertStringContainsString('shop_mode', $list[0]['requirements'][0]['resolution']);

        $this->useShop('catalog');
        $data = $this->rpcData($this->rpc('connectors_get', ['connector' => 'meta']))['data'];
        $this->assertSame(['available', false, true, 'products'], [$data['status'], $data['enabled'], $data['requirements'][0]['met'], $data['source']]);
        $this->assertSame(['brand' => 'Default brand', 'condition' => 'new'], $data['settings']);
        $this->assertSame(['brand', 'condition'], $data['setting_keys']);
        $this->assertSame(app(ConnectorOperations::class)->revision(new Connector(['key' => 'meta', 'enabled' => false])), $data['revision']);
        $this->assertSame(0, Connector::count(), 'Reading never creates the row.');
    }

    public function test_an_administrator_activates_updates_previews_rotates_and_deactivates(): void
    {
        $this->useShop('catalog');
        app(FakeCatalogSource::class)->items = [
            FakeCatalogSource::item('p1'),
            FakeCatalogSource::item('p2', ['price' => null]),
            FakeCatalogSource::item('p3', ['brand' => null]),
        ];

        $updated = $this->rpcData($this->rpc('connectors_update', ['connector' => 'meta', 'expected_revision' => $this->revision(),
            'enabled' => true, 'settings' => ['brand' => 'Acme', 'bogus' => 1]]));
        $this->assertSame(['connected', true, 'Acme', 'new'], [$updated['data']['status'], $updated['data']['enabled'], $updated['data']['settings']['brand'], $updated['data']['settings']['condition']]);
        $this->assertSame([['code' => 'unknown_setting', 'field' => 'settings.bogus']], array_map(fn ($w) => ['code' => $w['code'], 'field' => $w['field']], $updated['warnings']));
        $record = Connector::where('key', 'meta')->firstOrFail();
        $this->assertTrue($record->enabled);
        $this->assertNotNull($record->token_hash);
        $this->assertSame(app(ConnectorOperations::class)->revision($record), $updated['data']['revision']);

        $preview = $this->rpcData($this->rpc('connectors_preview', ['connector' => 'meta', 'limit' => 1]))['data'];
        $this->assertSame([2, 1, true], [$preview['included'], $preview['skipped'], $preview['source_available']]);
        $this->assertSame(['p1'], array_column($preview['sample'], 'id'));
        $this->assertSame(150000, $preview['sample'][0]['price_amount']);
        $this->assertSame([['p2', 'missing_price']], array_map(fn ($w) => [$w['item_id'], $w['code']], $preview['skipped_reasons']));
        $this->assertSame(__('connectors.warning_missing_price'), $preview['skipped_reasons'][0]['message']);
        $this->assertSame(['p3', 'default_brand', false], [$preview['notices'][0]['item_id'], $preview['notices'][0]['code'], $preview['notices'][0]['skips']]);
        $this->assertNull($record->fresh()->last_item_count, 'Preview writes nothing.');

        $oldHash = $record->token_hash;
        $rotated = $this->rpcData($this->rpc('connectors_rotate_token', ['connector' => 'meta', 'expected_revision' => $updated['data']['revision']]))['data'];
        $this->assertNotSame($oldHash, $record->fresh()->token_hash);
        $this->assertSame($record->fresh()->token_rotated_at->toISOString(), $rotated['rotated_at']);
        $this->assertSame($this->revision(), $rotated['revision']);

        $off = $this->rpcData($this->rpc('connectors_update', ['connector' => 'meta', 'expected_revision' => $rotated['revision'], 'enabled' => false]))['data'];
        $this->assertSame(['available', false, 'Acme'], [$off['status'], $off['enabled'], $off['settings']['brand']]);
        $this->assertFalse($record->fresh()->enabled);
        $this->assertNotNull($record->fresh()->token_hash, 'Deactivating keeps the token.');
    }

    public function test_a_stale_revision_is_a_conflict_and_writes_nothing(): void
    {
        $stale = $this->revision();
        $this->activated();

        $this->rpc('connectors_update', ['connector' => 'meta', 'expected_revision' => $stale, 'settings' => ['brand' => 'Late']])
            ->assertOk()->assertJsonPath('error.code', -32009)->assertJsonPath('error.data.cause', 'revision_conflict');
        $hash = Connector::where('key', 'meta')->value('token_hash');
        $this->rpc('connectors_rotate_token', ['connector' => 'meta', 'expected_revision' => $stale])->assertOk()->assertJsonPath('error.code', -32009);
        $this->patchJson('/mcp/connectors/meta', ['expected_revision' => $stale, 'enabled' => false])->assertStatus(409);

        $record = Connector::where('key', 'meta')->firstOrFail();
        $this->assertSame([true, $hash, null], [$record->enabled, $record->token_hash, $record->settings_json]);
    }

    public function test_invalid_input_and_unmet_requirements_save_nothing(): void
    {
        $this->useShop('off');
        $revision = $this->revision();
        $this->rpc('connectors_update', ['connector' => 'meta', 'expected_revision' => $revision])->assertOk()->assertJsonPath('error.code', -32602);
        $this->rpc('connectors_update', ['connector' => 'meta'])->assertOk()->assertJsonPath('error.code', -32602);
        $this->rpc('connectors_update', ['connector' => 'meta', 'expected_revision' => $revision, 'settings' => ['condition' => 'broken']])
            ->assertOk()->assertJsonPath('error.code', -32602);
        // Settings valid, activation refused (catalog off): the whole call rolls back.
        $this->rpc('connectors_update', ['connector' => 'meta', 'expected_revision' => $revision, 'enabled' => true, 'settings' => ['brand' => 'Acme']])
            ->assertOk()->assertJsonPath('error.code', -32602);
        $this->rpc('connectors_rotate_token', ['connector' => 'meta', 'expected_revision' => $revision])->assertOk()->assertJsonPath('error.code', -32602);
        $this->assertSame(0, Connector::count());

        $preview = $this->rpcData($this->rpc('connectors_preview', ['connector' => 'meta']))['data'];
        $this->assertSame([0, 0, false, 'shop_catalog'], [$preview['included'], $preview['skipped'], $preview['source_available'], $preview['unmet_requirements'][0]['key']]);
        $this->rpc('connectors_preview', ['connector' => 'meta', 'limit' => 500])->assertOk()->assertJsonPath('error.code', -32602);
    }

    public function test_an_editor_is_refused_every_tool(): void
    {
        $this->activated();
        $revision = $this->revision();
        $this->as(User::factory()->create(['role' => 'editor']));
        foreach (['connectors_list' => [], 'connectors_get' => ['connector' => 'meta'], 'connectors_preview' => ['connector' => 'meta'],
            'connectors_update' => ['connector' => 'meta', 'expected_revision' => $revision, 'enabled' => false],
            'connectors_rotate_token' => ['connector' => 'meta', 'expected_revision' => $revision]] as $tool => $args) {
            $this->rpc($tool, $args)->assertOk()->assertJsonPath('error.code', -32003)->assertJsonPath('error.data.reason', 'forbidden');
        }
        $this->getJson('/mcp/connectors')->assertForbidden();
        $this->getJson('/mcp/connectors/meta/preview')->assertForbidden();
        $this->patchJson('/mcp/connectors/meta', ['expected_revision' => $revision, 'enabled' => false])->assertForbidden();
        $this->assertTrue(Connector::where('key', 'meta')->value('enabled'));
    }

    public function test_restricted_credentials_read_but_never_write(): void
    {
        $record = $this->activated();
        $revision = $this->revision();
        foreach (['read-only', 'draft-only'] as $scope) {
            $this->as($this->admin, $scope);
            foreach (['connectors_list' => [], 'connectors_get' => ['connector' => 'meta'], 'connectors_preview' => ['connector' => 'meta']] as $tool => $args) {
                $this->rpcData($this->rpc($tool, $args));
            }
            $this->getJson('/mcp/connectors/meta')->assertOk();
            $this->getJson('/mcp/connectors/meta/preview')->assertOk();
            $this->rpc('connectors_update', ['connector' => 'meta', 'expected_revision' => $revision, 'enabled' => false])
                ->assertOk()->assertJsonPath('error.code', -32003)->assertJsonPath('error.data.scope', $scope);
            $this->rpc('connectors_rotate_token', ['connector' => 'meta', 'expected_revision' => $revision])->assertOk()->assertJsonPath('error.code', -32003);
            $this->patchJson('/mcp/connectors/meta', ['expected_revision' => $revision, 'enabled' => false])->assertForbidden();
            $this->postJson('/mcp/connectors/meta/rotate-token', ['expected_revision' => $revision])->assertForbidden();
        }
        $fresh = $record->fresh();
        $this->assertSame([true, $record->token_hash], [$fresh->enabled, $fresh->token_hash]);
    }

    public function test_the_feed_token_and_url_never_appear_in_any_response(): void
    {
        $record = $this->activated();
        app(FakeCatalogSource::class)->items = [FakeCatalogSource::item('p1'), FakeCatalogSource::item('p2', ['price' => null])];
        $secrets = fn (Connector $connector) => array_filter([$connector->plainToken(), $connector->token_hash, $connector->feedUrl(), $connector->getRawOriginal('token')]);
        $this->assertCount(4, $secrets($record));
        $bodies = [];
        $call = function (string $tool, array $args) use (&$bodies): TestResponse {
            $response = $this->rpc($tool, ['connector' => 'meta'] + $args);
            $bodies[$tool.' '.count($bodies)] = $response->getContent();

            return $response;
        };

        $call('connectors_list', []);
        $call('connectors_get', []);
        $call('connectors_preview', []);
        $updated = $this->rpcData($call('connectors_update', ['expected_revision' => $this->revision(), 'settings' => ['brand' => 'Acme']]));
        $rotated = $this->rpcData($call('connectors_rotate_token', ['expected_revision' => $updated['data']['revision']]));
        $call('connectors_get', []);
        $call('connectors_update', ['expected_revision' => $rotated['data']['revision'], 'enabled' => false]);
        $call('connectors_update', ['expected_revision' => 'stale'.str_repeat('0', 59), 'enabled' => true]);
        foreach (['/mcp/connectors', '/mcp/connectors/meta', '/mcp/connectors/meta/preview'] as $url) {
            $bodies[$url] = $this->getJson($url)->assertOk()->getContent();
        }
        $bodies['rest rotate'] = $this->postJson('/mcp/connectors/meta/rotate-token', ['expected_revision' => $this->revision()])->assertOk()->getContent();
        $bodies['rest update'] = $this->patchJson('/mcp/connectors/meta', ['expected_revision' => $this->revision(), 'enabled' => true])->assertOk()->getContent();

        $current = Connector::where('key', 'meta')->firstOrFail();
        $all = [...$secrets($record), ...$secrets($current)];
        $this->assertCount(8, array_unique($all), 'Every rotation leaves a different token, hash and URL.');
        foreach ($bodies as $label => $body) {
            $decoded = str_replace('\\/', '/', (string) $body);
            foreach ($all as $secret) {
                $this->assertStringNotContainsString($secret, $decoded, "{$label} leaks a feed secret.");
            }
            $this->assertStringNotContainsString('/feeds/', $decoded, "{$label} leaks a feed URL.");
        }
    }

    public function test_the_meta_pixel_token_never_appears_and_it_has_no_feed_tools(): void
    {
        config(['cms.connectors.meta_pixel' => MetaPixelConnector::class]);
        $this->useShop('off');
        $token = 'EAABsbCS1iHgBOZCmcpSecretTokenValue0123456789QRST';
        app(MetaPixelOperations::class)->saveAccessToken($this->admin, $token);
        $ciphertext = (string) Connector::where('key', 'meta_pixel')->firstOrFail()->getRawOriginal('secrets');
        $this->assertNotSame('', $ciphertext);
        $get = fn () => $this->rpcData($this->rpc('connectors_get', ['connector' => 'meta_pixel']))['data'];
        $bodies = [];

        $before = $get();
        $this->assertSame(['needs_action', false, false, 'meta_pixel_id'], [$before['status'], $before['enabled'], $before['is_feed'], $before['requirements'][0]['key']]);
        $this->assertSame(['pixel_id', 'test_event_code'], $before['setting_keys']);
        $this->assertTrue($before['conversions_api']['token_configured']);
        $this->assertFalse($before['conversions_api']['token_needs_reentry']);
        $this->assertSame(MetaPixelConnector::EVENTS, $before['conversions_api']['events']);
        $this->assertNull($before['feed_url_location']);

        // The token is not a setting: sent through MCP it is ignored and the saved one stays.
        $response = $this->rpc('connectors_update', ['connector' => 'meta_pixel', 'expected_revision' => $before['revision'], 'enabled' => true,
            'settings' => ['pixel_id' => '123456789012345', 'test_event_code' => 'TEST12345', 'access_token' => 'EAAother']]);
        $bodies['rpc update'] = $response->getContent();
        $updated = $this->rpcData($response);
        $this->assertSame(['connected', true, '123456789012345', 'TEST12345'], [$updated['data']['status'], $updated['data']['enabled'], $updated['data']['settings']['pixel_id'], $updated['data']['settings']['test_event_code']]);
        $this->assertSame([['code' => 'unknown_setting', 'field' => 'settings.access_token']], array_map(fn ($w) => ['code' => $w['code'], 'field' => $w['field']], $updated['warnings']));
        $this->assertSame($token, app(MetaPixel::class)->accessToken());

        $list = $this->rpc('connectors_list');
        $bodies['rpc list'] = $list->getContent();
        $this->assertContains('meta_pixel', array_column($this->rpcData($list)['data'], 'key'));
        $bodies['rpc get'] = $this->rpc('connectors_get', ['connector' => 'meta_pixel'])->getContent();
        $bodies['rest list'] = $this->getJson('/mcp/connectors')->assertOk()->getContent();
        $bodies['rest get'] = $this->getJson('/mcp/connectors/meta_pixel')->assertOk()->getContent();
        $bodies['rest update'] = $this->patchJson('/mcp/connectors/meta_pixel', ['expected_revision' => $get()['revision'], 'enabled' => false])->assertOk()->getContent();
        foreach ($bodies as $label => $body) {
            foreach ([$token, $ciphertext, 'QRST'] as $secret) {
                $this->assertStringNotContainsString($secret, (string) $body, "{$label} leaks the Conversions API token.");
            }
        }

        // No feed: no token to rotate and nothing to preview.
        $revision = $get()['revision'];
        $this->postJson('/mcp/connectors/meta_pixel/rotate-token', ['expected_revision' => $revision])->assertNotFound();
        $this->getJson('/mcp/connectors/meta_pixel/preview')->assertNotFound();
        $this->rpc('connectors_rotate_token', ['connector' => 'meta_pixel', 'expected_revision' => $revision])->assertOk()->assertJsonPath('error.code', -32602);
        $this->rpc('connectors_preview', ['connector' => 'meta_pixel'])->assertOk()->assertJsonPath('error.code', -32602);
        $this->assertSame($revision, $get()['revision'], 'Nothing was written.');
    }

    public function test_the_meta_catalog_reports_its_facebook_connection_without_the_token(): void
    {
        config(['cms.connectors' => ['meta' => MetaCatalogConnector::class], 'cms.catalog_sources' => ['products' => ShopProductSource::class]]);
        $this->useShop('catalog');
        $get = fn () => $this->rpcData($this->rpc('connectors_get', ['connector' => 'meta']))['data']['meta_connection'];
        $this->assertSame(['manual', false, false, null], [$get()['mode'], $get()['connected'], $get()['needs_reconnect'], $get()['token_ends_in']]);

        $token = 'EAAFakeSystemUserTokenForMcp0123456789WXYZ';
        app(MetaConnectionStore::class)->save(
            MetaConnection::connected('1828876861482638', 'v27.0', ['catalog_management'], $this->admin->id)->withCatalog('1140865528694664', 'Tienda'),
            $token,
        );
        $meta = $get();
        $this->assertSame(['connected', true, '1828876861482638', ['id' => '1140865528694664', 'name' => 'Tienda'], 'WXYZ'], [$meta['mode'], $meta['connected'], $meta['business_id'], $meta['catalog'], $meta['token_ends_in']]);
        $this->assertStringContainsString('admin panel', $meta['connect_location']);
        $this->assertSame('connected', $this->rpcData($this->rpc('connectors_list'))['data'][0]['meta_connection']['mode']);
        foreach ([$this->rpc('connectors_get', ['connector' => 'meta']), $this->rpc('connectors_list'), $this->getJson('/mcp/connectors/meta')] as $response) {
            $this->assertStringNotContainsString($token, (string) $response->getContent());
        }

        app(MetaConnectionStore::class)->markNeedsReconnect('190/464');
        $this->assertSame([false, true, null], [$get()['connected'], $get()['needs_reconnect'], $get()['token_ends_in']]);
    }

    public function test_odoo_reports_its_status_without_the_api_key(): void
    {
        config(['cms.connectors' => ['odoo' => OdooConnector::class]]);
        $this->useShop('off');
        $get = fn () => $this->rpcData($this->rpc('connectors_get', ['connector' => 'odoo']))['data'];

        $before = $get()['odoo_status'];
        $this->assertSame([false, false, null, false, ['pending' => 0, 'failed' => 0], null], [$before['enabled'], $before['connected'], $before['catalog']['status'], $before['api_key_saved'], $before['queue'], $before['api_key_days_left']]);
        $this->assertNull($before['features']['catalog']['available']);
        $this->assertNull($before['language']);

        $key = '0f9c2b7e4d1a8c3e5b6f7a9d0e1c2b3a4f5e6d7c';
        app(OdooConnectionOperations::class)->saveConnection($this->admin, [
            'url' => 'https://tiendaguarani.odoo.com', 'database' => 'tiendaguarani-main-1234567', 'login' => 'web@tiendaguarani.com.py',
            'transport' => 'auto', 'api_key_expires_on' => now()->addDays(10)->format('Y-m-d'),
        ], $key);
        $ciphertext = (string) Connector::where('key', 'odoo')->firstOrFail()->getRawOriginal('secrets');
        OdooSyncCursor::query()->create(['stream' => OdooSyncCursor::STREAM_CONNECTION, 'last_status' => 'ok', 'last_finished_at' => now(), 'state_json' => [
            'version' => '19.0', 'major' => 19, 'minor' => 0, 'saas' => false, 'transport' => 'json2', 'uid' => 7, 'user_name' => 'Web', 'login' => 'web@tiendaguarani.com.py',
            'modules' => ['product', 'stock', 'sale', 'crm'], 'languages' => ['en_US', 'es_PY'],
        ]]);
        OdooSyncCursor::query()->create(['stream' => OdooSyncCursor::STREAM_TEMPLATES, 'last_status' => 'failed', 'last_finished_at' => now(), 'consecutive_failures' => 5,
            'last_counts' => ['created' => 3, 'updated' => 1], 'last_errors' => [['code' => 'odoo', 'params' => ['reason' => 'timeout', 'detail' => ''], 'odoo_id' => null, 'name' => null]]]);
        OdooOutboxEntry::query()->create(['kind' => 'order', 'local_id' => 1, 'reference' => 'ORD-2026-000001', 'status' => 'failed', 'attempts' => 8]);
        OdooOutboxEntry::query()->create(['kind' => 'lead', 'local_id' => 1, 'reference' => 'lead-1', 'status' => 'pending']);

        $odoo = $get()['odoo_status'];
        $this->assertSame([true, '19.0', 'json2', true, 10, 'expiring'], [$odoo['connected'], $odoo['version'], $odoo['transport'], $odoo['api_key_saved'], $odoo['api_key_days_left'], $odoo['api_key_warning']]);
        $this->assertSame('es_PY', $odoo['language'], 'the catalog language for the Spanish site');
        $this->assertSame(['enabled' => false, 'available' => true, 'missing_modules' => []], $odoo['features']['orders']);
        $this->assertSame(['failed', 5, true, ['created' => 3, 'updated' => 1]], [$odoo['catalog']['status'], $odoo['catalog']['consecutive_failures'], $odoo['catalog']['failing'], $odoo['catalog']['counts']]);
        $this->assertCount(1, $odoo['catalog']['errors']);
        $this->assertSame(['pending' => 1, 'failed' => 1], $odoo['queue']);
        $this->assertStringContainsString('admin panel', $odoo['api_key_location']);
        $this->assertSame('odoo_credentials', $get()['requirements'][0]['key']);
        $this->assertNotContains('api_key', $get()['setting_keys']);
        // The requirement says the real state, never «Not configured yet» once it is saved.
        $this->assertSame([true, __('odoo.requirement_credentials_met')], [$get()['requirements'][0]['met'], $get()['requirements'][0]['message']]);
        $this->assertSame(['ok', null, null], [$odoo['test']['status'], $odoo['test']['reason'], $odoo['test']['message']]);

        // A failed «Probar conexión»: never «connected», with the reason and the last good test.
        app(ConnectorOperations::class)->activate($this->admin, 'odoo');
        $this->assertSame('connected', $get()['status']);
        OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->update([
            'last_status' => 'failed', 'last_success_at' => '2026-11-30 10:00:00',
            'last_errors' => json_encode([['reason' => 'invalid_credentials', 'detail' => 'Access Denied']]),
        ]);
        $failing = $get();
        $this->assertSame(['failing', __('connectors.status_failing')], [$failing['status'], $failing['status_label']]);
        $this->assertSame([true, __('odoo.requirement_credentials_failing')], [$failing['requirements'][0]['met'], $failing['requirements'][0]['message']]);
        $this->assertFalse($failing['odoo_status']['connected']);
        $this->assertSame(['failed', 'invalid_credentials', __('odoo.error_invalid_credentials')], [$failing['odoo_status']['test']['status'], $failing['odoo_status']['test']['reason'], $failing['odoo_status']['test']['message']]);
        $this->assertStringStartsWith('2026-11-30T10:00:00', $failing['odoo_status']['test']['last_success_at']);
        $this->assertSame('failing', $this->rpcData($this->rpc('connectors_list'))['data'][0]['status']);
        OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->update(['last_status' => null]);
        $this->assertSame(['connected', __('odoo.requirement_credentials_untested')], [$get()['status'], $get()['requirements'][0]['message']]);

        $bodies = [
            $this->rpc('connectors_get', ['connector' => 'odoo'])->getContent(),
            $this->rpc('connectors_list')->getContent(),
            $this->getJson('/mcp/connectors/odoo')->assertOk()->getContent(),
            $this->getJson('/mcp/connectors')->assertOk()->getContent(),
        ];
        $this->assertSame(1, $this->rpcData($this->rpc('connectors_list'))['data'][0]['odoo_status']['queue']['failed']);
        foreach ($bodies as $body) {
            $this->assertStringNotContainsString($key, (string) $body);
            $this->assertStringNotContainsString($ciphertext, (string) $body);
        }
    }

    public function test_odoo_connection_settings_go_through_the_panel_operation(): void
    {
        config(['cms.connectors' => ['odoo' => OdooConnector::class]]);
        $this->useShop('off');
        $revision = fn () => $this->rpcData($this->rpc('connectors_get', ['connector' => 'odoo']))['data']['revision'];
        OdooSyncCursor::query()->create(['stream' => OdooSyncCursor::STREAM_CONNECTION, 'last_status' => 'ok', 'state_json' => ['version' => '19.0']]);

        $data = $this->rpcData($this->rpc('connectors_update', ['connector' => 'odoo', 'expected_revision' => $revision(), 'settings' => [
            'url' => 'acme.odoo.com/odoo/sales', 'database' => 'acme-main', 'login' => 'web@acme.com.py', 'sync_every_minutes' => '30',
        ]]))['data'];

        $this->assertSame(['https://acme.odoo.com', 'acme-main', 'web@acme.com.py', '30'], [$data['settings']['url'], $data['settings']['database'], $data['settings']['login'], $data['settings']['sync_every_minutes']]);
        $this->assertNull(OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->value('last_status'), 'the last test described another Odoo');

        $this->rpc('connectors_update', ['connector' => 'odoo', 'expected_revision' => $revision(), 'settings' => ['url' => 'http://acme.odoo.com']])
            ->assertOk()->assertJsonPath('error.code', -32602);
        $this->assertSame('https://acme.odoo.com', $this->rpcData($this->rpc('connectors_get', ['connector' => 'odoo']))['data']['settings']['url']);

        // Odoo ids must be options of the last «Probar conexión», like in the panel.
        OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->update(['state_json' => json_encode(['choices' => ['teams' => [5 => 'Mostrador']]])]);
        $this->rpc('connectors_update', ['connector' => 'odoo', 'expected_revision' => $revision(), 'settings' => ['leads_team_id' => 6]])
            ->assertOk()->assertJsonPath('error.code', -32602);
        $data = $this->rpcData($this->rpc('connectors_update', ['connector' => 'odoo', 'expected_revision' => $revision(), 'settings' => ['leads_team_id' => 5]]))['data'];
        $this->assertSame(5, $data['settings']['leads_team_id']);
    }

    public function test_odoo_card_actions_are_tools_with_the_panel_operations(): void
    {
        config(['cms.connectors' => ['odoo' => OdooConnector::class]]);
        $this->useShop('off');
        $odoo = ['odoo_test', 'odoo_sync', 'odoo_retry'];
        $tools = array_column($this->postJson('/mcp/rpc', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk()->json('result.tools'), 'name');
        $this->assertSame($odoo, array_values(array_intersect($tools, $odoo)));
        $this->assertSame([], array_values(array_intersect($odoo, EnforceMcpScopes::reads())));

        // «Probar conexión» without an API key: answered and stored, never thrown.
        $test = $this->rpcData($this->rpc('odoo_test'))['data'];
        $this->assertSame([false, 'not_configured', false], [$test['ok'], $test['error']['reason'], $test['odoo_status']['connected']]);
        $this->assertSame(OdooSyncCursor::STATUS_FAILED, OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->value('last_status'));

        $sync = $this->rpcData($this->rpc('odoo_sync', ['full' => true]))['data'];
        $this->assertSame([true, true], [$sync['requested'], $sync['full']]);
        $this->assertNotNull(OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_RECONCILE)->value('full_requested_at'));
        $this->postJson('/mcp/connectors/odoo/sync')->assertOk()->assertJsonPath('data.full', false);
        $this->assertNotNull(OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_TEMPLATES)->value('requested_at'));

        OdooOutboxEntry::query()->create(['kind' => 'lead', 'local_id' => 1, 'reference' => 'lead-1', 'status' => 'failed', 'attempts' => 8]);
        $this->assertSame(1, $this->rpcData($this->rpc('odoo_retry'))['data']['queued']);
        $this->assertSame(OdooOutboxEntry::STATUS_PENDING, OdooOutboxEntry::query()->value('status'));

        foreach (['read-only', 'draft-only'] as $scope) {
            $this->as($this->admin, $scope);
            foreach ($odoo as $tool) {
                $this->rpc($tool)->assertOk()->assertJsonPath('error.code', -32003);
            }
            $this->postJson('/mcp/connectors/odoo/retry')->assertForbidden();
        }
        $this->as(User::factory()->create(['role' => 'editor']));
        foreach ($odoo as $tool) {
            $this->rpc($tool)->assertOk()->assertJsonPath('error.code', -32003);
        }
        $this->postJson('/mcp/connectors/odoo/sync')->assertForbidden();
    }
}
