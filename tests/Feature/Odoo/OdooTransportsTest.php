<?php

namespace Tests\Feature\Odoo;

use App\Connectors\Odoo\OdooAllowlist;
use App\Connectors\Odoo\OdooCapabilityProbe;
use App\Connectors\Odoo\OdooClientFactory;
use App\Connectors\Odoo\OdooCredentials;
use App\Connectors\Odoo\OdooErrorReason;
use App\Connectors\Odoo\OdooException;
use App\Connectors\Odoo\OdooFeature;
use App\Connectors\Odoo\OdooTransport;
use App\Connectors\Odoo\Transport\Json2OdooClient;
use App\Connectors\Odoo\Transport\OdooHttpTransport;
use App\Connectors\Odoo\Transport\XmlRpcCodec;
use App\Connectors\Odoo\Transport\XmlRpcOdooClient;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeOdooClient;
use Tests\TestCase;

/**
 * The two Odoo transports against Http::fake (shapes of the answers of Odoo 17/18 over XML-RPC and Odoo 19 over
 * JSON-2), the allowlist, the address guard, the transport choice and the capability probe on FakeOdooClient.
 */
class OdooTransportsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://tiendaguarani.odoo.com';

    private const KEY = '0f9c2b7e4d1a8c3e5b6f7a9d0e1c2b3a4f5e6d7c';

    protected function setUp(): void
    {
        parent::setUp();
        OdooHttpTransport::resolveHostsUsing(fn (string $host): array => ['93.184.215.14']);
    }

    protected function tearDown(): void
    {
        OdooHttpTransport::resolveHostsUsing(null);
        parent::tearDown();
    }

    /** Http::fake() adds stubs to the ones already there (the first match wins): start from a clean factory. */
    private static function fake(array|Closure|null $stubs = null): void
    {
        Http::swap(new HttpFactory(app(Dispatcher::class)));
        Http::fake($stubs);
    }

    private function credentials(string $url = self::URL): OdooCredentials
    {
        return new OdooCredentials($url, 'tiendaguarani-main-1234567', 'web@tiendaguarani.com.py', self::KEY);
    }

    private static function xml(mixed $value): string
    {
        return '<?xml version="1.0"?><methodResponse><params><param>'.XmlRpcCodec::encodeValue($value).'</param></params></methodResponse>';
    }

    private static function fault(string $faultString): string
    {
        return '<?xml version="1.0"?><methodResponse><fault>'.XmlRpcCodec::encodeValue(['faultCode' => 1, 'faultString' => $faultString]).'</fault></methodResponse>';
    }

    private static function methodName(Request $request): string
    {
        return preg_match('#<methodName>([^<]+)</methodName>#', $request->body(), $match) === 1 ? $match[1] : '';
    }

    /**
     * An XML-RPC Odoo: `version` and `authenticate` on /common, $object answers execute_kw on /object.
     *
     * @param  Closure(Request): string  $object
     */
    private function fakeXmlRpc(Closure $object, string $version = '17.0', mixed $uid = 7): void
    {
        [$major, $minor] = array_map('intval', explode('.', $version));
        self::fake([
            self::URL.'/xmlrpc/2/common' => fn (Request $request) => Http::response(match (self::methodName($request)) {
                'version' => self::xml(['server_version' => $version, 'server_version_info' => [$major, $minor, 0, 'final', 0, ''], 'server_serie' => $version, 'protocol_version' => 1]),
                'authenticate' => self::xml($uid),
                default => self::fault('unknown'),
            }),
            self::URL.'/xmlrpc/2/object' => fn (Request $request) => Http::response($object($request)),
            self::URL.'/web/version' => Http::response(['version' => $version, 'version_info' => [$major, $minor, 0, 'final', 0, '']]),
        ]);
    }

    private function assertReason(OdooErrorReason $reason, Closure $call): OdooException
    {
        try {
            $call();
        } catch (OdooException $exception) {
            $this->assertSame($reason, $exception->reason, $exception->detail);
            $this->assertStringNotContainsString(self::KEY, $exception->getMessage().$exception->detail);
            $this->assertStringNotContainsString('tiendaguarani.odoo.com', $exception->getMessage().$exception->detail);

            return $exception;
        }
        $this->fail('Expected '.$reason->value);
    }

    public function test_xmlrpc_reads_the_version_logs_in_and_runs_execute_kw(): void
    {
        $this->fakeXmlRpc(fn (Request $request) => str_contains($request->body(), '<string>search_count</string>') ? self::xml(1) : self::xml([
            ['id' => 12, 'name' => 'Remera Ñandutí', 'default_code' => 'REM-01', 'list_price' => 150000.0, 'categ_id' => [4, 'All / Indumentaria'], 'write_date' => '2026-11-30 14:05:00'],
        ]));
        $client = new XmlRpcOdooClient($this->credentials());

        $server = $client->serverInfo();
        $this->assertSame(['17.0', 17, 0, false], [$server->version, $server->major, $server->minor, $server->saas]);
        $this->assertFalse($server->hasJson2());

        $records = $client->searchRead('product.template', [['sale_ok', '=', true]], ['name', 'default_code'], 50, 100, 'write_date asc, id asc', ['active_test' => false]);
        $this->assertSame('Remera Ñandutí', $records[0]['name']);
        $this->assertSame([4, 'All / Indumentaria'], $records[0]['categ_id']);

        Http::assertSent(function (Request $request) {
            if (! str_ends_with($request->url(), '/xmlrpc/2/object')) {
                return false;
            }
            $body = $request->body();

            return self::methodName($request) === 'execute_kw'
                && str_contains($body, '<string>tiendaguarani-main-1234567</string></value></param><param><value><int>7</int></value></param><param><value><string>'.self::KEY.'</string>')
                && str_contains($body, '<string>product.template</string></value></param><param><value><string>search_read</string>')
                && str_contains($body, '<name>limit</name><value><int>50</int></value>')
                && str_contains($body, '<name>offset</name><value><int>100</int></value>')
                && str_contains($body, '<name>order</name><value><string>write_date asc, id asc</string>')
                && str_contains($body, '<name>active_test</name><value><boolean>0</boolean>')
                && $request->hasHeader('User-Agent', 'Ruweb-CMS')
                && ! str_contains($request->url(), self::KEY);
        });
        // authenticate ran once: the uid is reused.
        $client->searchCount('product.template', []);
        $this->assertCount(1, collect(Http::recorded())->filter(fn (array $pair) => self::methodName($pair[0]) === 'authenticate'));
    }

    public function test_xmlrpc_identity_create_and_confirm(): void
    {
        $this->fakeXmlRpc(fn (Request $request) => match (true) {
            str_contains($request->body(), '<string>res.users</string>') => self::xml([['id' => 7, 'name' => 'Bot Ruweb', 'login' => 'web@tiendaguarani.com.py']]),
            str_contains($request->body(), '<string>create</string>') => self::xml(42),
            str_contains($request->body(), '<string>action_confirm</string>') => self::xml(true),
            default => self::fault('unexpected'),
        });
        $client = new XmlRpcOdooClient($this->credentials());

        $identity = $client->identity();
        $this->assertSame([7, 'Bot Ruweb', 'web@tiendaguarani.com.py'], [$identity->uid, $identity->name, $identity->login]);
        $this->assertSame(42, $client->create('sale.order', ['partner_id' => 3, 'order_line' => [[0, 0, ['product_id' => 12, 'product_uom_qty' => 2.0]]]]));
        $this->assertTrue($client->callMethod('sale.order', 'action_confirm', [42]));
    }

    public function test_xmlrpc_rejected_login_and_faults_become_reasons(): void
    {
        $this->fakeXmlRpc(fn () => self::fault('x'), uid: false);
        $this->assertReason(OdooErrorReason::InvalidCredentials, fn () => (new XmlRpcOdooClient($this->credentials()))->identity());

        $faults = [
            "Traceback (most recent call last):\n  File \"odoo/service/model.py\"\nodoo.exceptions.AccessDenied: Access Denied" => OdooErrorReason::InvalidCredentials,
            "Traceback\nodoo.exceptions.AccessError: You are not allowed to access 'Sales Order' (sale.order) records." => OdooErrorReason::AccessDenied,
            "Traceback\npsycopg2.OperationalError: connection to server failed: FATAL:  database \"tiendaguarani-main-1234567\" does not exist" => OdooErrorReason::DatabaseNotFound,
            "Traceback\nKeyError: 'crm.lead'" => OdooErrorReason::MissingModule,
            "Traceback\nodoo.exceptions.ValidationError: The operation cannot be completed: missing required field partner_id" => OdooErrorReason::Rejected,
            "Traceback\nodoo.exceptions.AccessDenied: Access to the external API is only available on Custom Odoo pricing plans." => OdooErrorReason::ApiNotInPlan,
            "Traceback\nRuntimeError: something odd with key ".self::KEY => OdooErrorReason::BadResponse,
        ];
        foreach ($faults as $faultString => $reason) {
            $this->fakeXmlRpc(fn () => self::fault($faultString));
            $exception = $this->assertReason($reason, fn () => (new XmlRpcOdooClient($this->credentials()))->searchRead('crm.lead', [], ['name']));
            $this->assertStringNotContainsString('Traceback', $exception->detail);
        }
        $this->assertStringContainsString('[hidden]', $exception->detail);
    }

    public function test_http_failures_become_reasons_without_the_url(): void
    {
        self::fake([self::URL.'/*' => Http::response('<html>Not Found</html>', 404)]);
        $this->assertReason(OdooErrorReason::NotOdoo, fn () => (new XmlRpcOdooClient($this->credentials()))->serverInfo());
        $this->assertReason(OdooErrorReason::NotOdoo, fn () => (new Json2OdooClient($this->credentials()))->serverInfo());

        self::fake([self::URL.'/*' => Http::response('', 302, ['Location' => 'https://evil.example/'])]);
        $this->assertReason(OdooErrorReason::NotOdoo, fn () => (new XmlRpcOdooClient($this->credentials()))->serverInfo());

        self::fake([self::URL.'/*' => Http::response('Bad gateway', 502)]);
        $this->assertReason(OdooErrorReason::BadResponse, fn () => (new XmlRpcOdooClient($this->credentials()))->serverInfo());

        self::fake([self::URL.'/*' => Http::response('<html>maintenance</html>', 200)]);
        $this->assertReason(OdooErrorReason::BadResponse, fn () => (new XmlRpcOdooClient($this->credentials()))->serverInfo());

        self::fake([self::URL.'/*' => Http::failedConnection('cURL error 28: Operation timed out after 20001 milliseconds for '.self::URL.'/xmlrpc/2/common')]);
        $this->assertReason(OdooErrorReason::Timeout, fn () => (new XmlRpcOdooClient($this->credentials()))->serverInfo());

        self::fake([self::URL.'/*' => Http::failedConnection('cURL error 7: Failed to connect to tiendaguarani.odoo.com port 443')]);
        $this->assertReason(OdooErrorReason::Unreachable, fn () => (new Json2OdooClient($this->credentials()))->serverInfo());
    }

    public function test_json2_identity_requires_the_key_to_belong_to_the_login(): void
    {
        $login = [['id' => 7, 'name' => 'Bot Ruweb', 'login' => 'web@tiendaguarani.com.py']];

        // The key belongs to the admin (uid 2), not to the integration user typed in the panel.
        self::fake([
            self::URL.'/json/2/res.users/context_get' => Http::response(['lang' => 'es_PY', 'tz' => 'America/Asuncion', 'uid' => 2]),
            self::URL.'/json/2/res.users/search_read' => Http::response($login),
        ]);
        $this->assertReason(OdooErrorReason::InvalidCredentials, fn () => (new Json2OdooClient($this->credentials()))->identity());

        // An answer without uid is not taken as a match.
        self::fake([
            self::URL.'/json/2/res.users/context_get' => Http::response(['lang' => 'es_PY']),
            self::URL.'/json/2/res.users/search_read' => Http::response($login),
        ]);
        $this->assertReason(OdooErrorReason::BadResponse, fn () => (new Json2OdooClient($this->credentials()))->identity());
    }

    public function test_json2_sends_named_arguments_with_the_key_in_the_header(): void
    {
        self::fake([
            self::URL.'/web/version' => Http::response(['version' => 'saas~19.1', 'version_info' => ['saas~19', 1, 0, 'final', 0, '']]),
            self::URL.'/json/2/res.users/context_get' => Http::response(['lang' => 'es_PY', 'tz' => 'America/Asuncion', 'uid' => 7]),
            self::URL.'/json/2/res.users/search_read' => Http::response([['id' => 7, 'name' => 'Bot Ruweb', 'login' => 'web@tiendaguarani.com.py']]),
            self::URL.'/json/2/product.product/read' => Http::response([['id' => 21, 'lst_price' => 165000.0, 'qty_available' => 3.0]]),
            self::URL.'/json/2/sale.order/create' => Http::response([42]),
            self::URL.'/json/2/sale.order/action_confirm' => Http::response('true'),
            self::URL.'/json/2/product.template/fields_get' => Http::response(['name' => ['type' => 'char', 'string' => 'Name'], 'is_published' => ['type' => 'boolean', 'string' => 'Is Published']]),
            self::URL.'/json/2/product.template/search_count' => Http::response(17),
        ]);
        $client = new Json2OdooClient($this->credentials());

        $server = $client->serverInfo();
        $this->assertSame([19, 1, true], [$server->major, $server->minor, $server->saas]);
        $this->assertTrue($server->hasJson2());
        $this->assertSame(7, $client->identity()->uid);
        $this->assertEquals(165000, $client->read('product.product', [21], ['lst_price', 'qty_available'], ['warehouse' => 1])[0]['lst_price']);
        $this->assertSame(42, $client->create('sale.order', ['partner_id' => 3]));
        $this->assertTrue($client->callMethod('sale.order', 'action_confirm', [42]));
        $this->assertArrayHasKey('is_published', $client->fieldsGet('product.template'));
        $this->assertSame(17, $client->searchCount('product.template', [['sale_ok', '=', true]]));
        $this->assertSame([], $client->read('product.product', [], ['name']));

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/json/2/product.product/read')
            && $request->hasHeader('Authorization', 'bearer '.self::KEY)
            && $request->hasHeader('X-Odoo-Database', 'tiendaguarani-main-1234567')
            && $request['ids'] === [21] && $request['fields'] === ['lst_price', 'qty_available'] && $request['context'] === ['warehouse' => 1]
            && ! str_contains($request->body(), self::KEY));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/json/2/sale.order/create') && $request['vals_list'] === [['partner_id' => 3]]);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/json/2/sale.order/action_confirm') && $request['ids'] === [42]);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/json/2/res.users/search_read') && $request['domain'] === [['login', '=', 'web@tiendaguarani.com.py']]);
    }

    public function test_json2_errors_become_reasons(): void
    {
        $error = fn (string $name, string $message, int $status) => Http::response(['name' => $name, 'message' => $message, 'arguments' => [$message], 'context' => [], 'debug' => "Traceback (most recent call last):\n  File \"/opt/odoo/http.py\"\nsecret ".self::KEY], $status);
        $cases = [
            [$error('werkzeug.exceptions.Unauthorized', 'Invalid apikey', 401), OdooErrorReason::InvalidCredentials],
            [$error('odoo.exceptions.AccessError', "You are not allowed to create 'Lead/Opportunity' (crm.lead) records.", 403), OdooErrorReason::AccessDenied],
            [$error('odoo.exceptions.ValidationError', 'Missing required fields on Lead: name', 422), OdooErrorReason::Rejected],
            [$error('werkzeug.exceptions.NotFound', 'The requested URL was not found on the server.', 404), OdooErrorReason::MissingModule],
            [$error('werkzeug.exceptions.NotFound', 'Database tiendaguarani-main-1234567 not found.', 404), OdooErrorReason::DatabaseNotFound],
            [$error('builtins.RuntimeError', 'boom', 500), OdooErrorReason::BadResponse],
            [Http::response('<html>Not Found</html>', 404), OdooErrorReason::NotOdoo],
        ];
        foreach ($cases as [$response, $reason]) {
            self::fake([self::URL.'/json/2/*' => $response]);
            $exception = $this->assertReason($reason, fn () => (new Json2OdooClient($this->credentials()))->create('crm.lead', ['name' => 'Consulta web']));
            $this->assertStringNotContainsString('Traceback', $exception->detail);
        }
    }

    public function test_the_allowlist_stops_writes_before_any_request(): void
    {
        self::fake();
        foreach ([new XmlRpcOdooClient($this->credentials()), new Json2OdooClient($this->credentials())] as $client) {
            $this->assertReason(OdooErrorReason::MethodNotAllowed, fn () => $client->create('product.template', ['name' => 'x']));
            $this->assertReason(OdooErrorReason::MethodNotAllowed, fn () => $client->callMethod('product.template', 'unlink', [1]));
            $this->assertReason(OdooErrorReason::MethodNotAllowed, fn () => $client->callMethod('sale.order', 'write', [1]));
            $this->assertReason(OdooErrorReason::MethodNotAllowed, fn () => $client->callMethod('res.partner', 'action_confirm', [1]));
            $this->assertReason(OdooErrorReason::MethodNotAllowed, fn () => $client->searchRead('res.users.apikeys', [], ['name']));
        }
        Http::assertNothingSent();

        $this->assertTrue(OdooAllowlist::allows('sale.order', 'action_confirm'));
        $this->assertTrue(OdooAllowlist::allows('product.product', 'search_read'));
        $this->assertFalse(OdooAllowlist::allows('product.product', 'write'));
        $this->assertFalse(OdooAllowlist::allows('sale.order', 'unlink'));
    }

    public function test_addresses_are_guarded(): void
    {
        self::fake();
        $this->assertReason(OdooErrorReason::NotConfigured, fn () => (new XmlRpcOdooClient)->serverInfo());
        $this->assertReason(OdooErrorReason::NotConfigured, fn () => (new Json2OdooClient(new OdooCredentials(self::URL, 'db', 'web', '')))->searchCount('product.template', []));
        $this->assertReason(OdooErrorReason::Unreachable, fn () => (new XmlRpcOdooClient($this->credentials('http://tiendaguarani.odoo.com')))->serverInfo());
        $this->assertReason(OdooErrorReason::Unreachable, fn () => (new XmlRpcOdooClient($this->credentials('https://10.0.0.5')))->serverInfo());
        $this->assertReason(OdooErrorReason::Unreachable, fn () => (new XmlRpcOdooClient($this->credentials('https://169.254.169.254')))->serverInfo());
        $this->assertReason(OdooErrorReason::Unreachable, fn () => (new XmlRpcOdooClient($this->credentials('https://user:pass@tiendaguarani.odoo.com')))->serverInfo());
        OdooHttpTransport::resolveHostsUsing(fn (string $host): array => ['127.0.0.1']);
        $this->assertReason(OdooErrorReason::Unreachable, fn () => (new Json2OdooClient($this->credentials()))->serverInfo());
        OdooHttpTransport::resolveHostsUsing(fn (string $host): array => []);
        $this->assertReason(OdooErrorReason::Unreachable, fn () => (new Json2OdooClient($this->credentials()))->serverInfo());
        Http::assertNothingSent();

        // Development: http and private addresses with cms.odoo.allow_http (honoured in local and testing only).
        config(['cms.odoo.allow_http' => true]);
        self::fake(['http://localhost:8069/web/version' => Http::response(['version' => '18.0', 'version_info' => [18, 0, 0, 'final', 0, '']])]);
        $this->assertSame(18, (new Json2OdooClient($this->credentials('http://localhost:8069')))->serverInfo()->major);
    }

    public function test_the_factory_picks_the_transport_by_version(): void
    {
        $factory = app(OdooClientFactory::class);

        $this->fakeXmlRpc(fn () => self::xml(true), '19.0');
        [$client, $server, $transport] = $factory->detect($this->credentials());
        $this->assertInstanceOf(Json2OdooClient::class, $client);
        $this->assertSame([19, OdooTransport::Json2], [$server->major, $transport]);

        $this->fakeXmlRpc(fn () => self::xml(true), '18.0');
        [$client, , $transport] = $factory->detect($this->credentials());
        $this->assertInstanceOf(XmlRpcOdooClient::class, $client);
        $this->assertSame(OdooTransport::XmlRpc, $transport);

        [$client, , $transport] = $factory->detect($this->credentials(), OdooTransport::Json2);
        $this->assertInstanceOf(Json2OdooClient::class, $client);

        // An Odoo without XML-RPC (removed in 22): /web/version decides.
        self::fake([
            self::URL.'/xmlrpc/*' => Http::response('Not Found', 404),
            self::URL.'/web/version' => Http::response(['version' => '22.0', 'version_info' => [22, 0, 0, 'final', 0, '']]),
        ]);
        [$client, $server, $transport] = $factory->detect($this->credentials());
        $this->assertSame([22, OdooTransport::Json2], [$server->major, $transport]);

        self::fake([self::URL.'/*' => Http::response('Not Found', 404)]);
        $this->assertReason(OdooErrorReason::NotOdoo, fn () => $factory->detect($this->credentials()));

        // Never tested and nothing stored: make() builds an XML-RPC client without credentials, without calling Odoo.
        self::fake();
        $this->assertInstanceOf(XmlRpcOdooClient::class, $factory->make());
        $this->assertNull($factory->storedCredentials());
        Http::assertNothingSent();
    }

    public function test_the_probe_reads_version_user_apps_access_and_choices(): void
    {
        $probe = app(OdooCapabilityProbe::class);
        $fake = (new FakeOdooClient)->usingCredentials($this->credentials());

        $capabilities = $probe->probe($fake, OdooTransport::Json2);
        $this->assertSame(19, $capabilities->server->major);
        $this->assertSame(['crm', 'product', 'sale', 'sale_management', 'stock', 'website_sale'], $capabilities->installedModules);
        $this->assertSame('web@tiendaguarani.com.py', $capabilities->identity->login);
        foreach (OdooFeature::cases() as $feature) {
            $this->assertTrue($capabilities->supports($feature));
        }
        $this->assertSame([], $probe->deniedFeatures($fake, $capabilities));
        $this->assertSame([], $probe->warnings($fake, $capabilities));
        $this->assertSame(['es_PY'], $probe->languages($fake), 'only the active languages');
        $choices = $probe->choices($fake, $capabilities);
        $this->assertSame('All / Indumentaria', $choices['categories'][4]);
        $this->assertNotEmpty($choices['warehouses']);
        $this->assertNotEmpty($choices['teams']);

        // Without CRM and Inventory; a user that cannot read sales orders.
        $fake = (new FakeOdooClient)->withModules(['base', 'product', 'sale'])->failWith(OdooErrorReason::AccessDenied, 'no', 'sale.order');
        $capabilities = $probe->probe($fake, OdooTransport::XmlRpc);
        $this->assertSame(['crm'], $capabilities->missingFor(OdooFeature::Leads));
        $this->assertFalse($capabilities->has('stock'));
        $this->assertSame(['orders'], $probe->deniedFeatures($fake, $capabilities));
        $this->assertArrayNotHasKey('warehouses', $probe->choices($fake, $capabilities));

        // Another currency than the shop's.
        config(['cms.shop.currency' => 'USD']);
        $this->assertSame(['currency' => 'PYG'], $probe->warnings(new FakeOdooClient, $probe->probe(new FakeOdooClient, OdooTransport::Json2)));

        // Older than 16: refused before logging in.
        $fake = (new FakeOdooClient)->withVersion('15.0');
        $this->assertReason(OdooErrorReason::UnsupportedVersion, fn () => $probe->probe($fake, OdooTransport::XmlRpc));
        $this->assertSame([], $fake->calls('authenticate'));
    }
}
