<?php

namespace Tests\Feature\Odoo;

use App\Connectors\Odoo\OdooConnector;
use App\Connectors\Odoo\OdooException;
use App\Connectors\Odoo\Transport\OdooHttpTransport;
use App\Contracts\Connectors\OdooClient;
use App\Http\Requests\Public\CheckoutRequest;
use App\Models\ContactSubmission;
use App\Models\Locale;
use App\Models\OdooOutboxEntry;
use App\Models\OdooSyncCursor;
use App\Models\Order;
use App\Models\Page;
use App\Models\Product;
use App\Models\User;
use App\Services\Forms\FormToken;
use App\Services\Shop\CartService;
use Database\Seeders\ContactPageSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\FakeOdooClient;
use Tests\TestCase;

/**
 * The Odoo connector from end to end (docs/operations/odoo.md): the administrator connects and tests from the panel,
 * turns the three features on and syncs the catalog; a visitor buys an imported product with bank transfer and the
 * order shows «Enviado (S000xx)»; the contact form becomes a CRM lead. Nothing is bound by hand: the site resolves its
 * OdooClient from the saved connection (ConnectorServiceProvider → OdooClientFactory), so every call goes over the real
 * JSON-2 transport to an Odoo 19 simulated by FakeOdooClient behind Http::fake().
 */
class OdooEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://tiendaguarani.odoo.com';

    private const API_KEY = '0f9c2b7e4d1a8c3e5b6f7a9d0e1c2b3a4f5e6d7c';

    private FakeOdooClient $odoo;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Locale::query()->updateOrCreate(['code' => 'es'], ['name' => 'Español', 'is_base' => true, 'is_active' => true, 'is_public' => true, 'sort_order' => 0]);
        $this->seed([SettingsSeeder::class, ContactPageSeeder::class]);
        $this->useCheckout();
        $this->admin = User::factory()->create(['role' => 'admin']);
        RateLimiter::clear('forms');
        Mail::fake();
        OdooHttpTransport::resolveHostsUsing(fn (string $host): array => ['93.184.215.14']);
        $this->odoo = (new FakeOdooClient)->withVersion('19.0');
        $this->serveOdooOverJson2();
    }

    protected function tearDown(): void
    {
        OdooHttpTransport::resolveHostsUsing(null);
        parent::tearDown();
    }

    public function test_connect_sync_buy_and_send_the_order_and_the_enquiry_to_odoo(): void
    {
        $this->assertFalse($this->app->resolved(OdooClient::class));

        // 1. Connect and test: Automatic finds no XML-RPC on this Odoo 19 and picks JSON-2.
        $this->actingAs($this->admin)->put(route('admin.connectors.odoo.connection'), [
            'url' => self::URL.'/odoo', 'database' => 'tiendaguarani-main-1234567', 'login' => 'web@tiendaguarani.com.py',
            'transport' => 'auto', 'api_key' => self::API_KEY, 'then_test' => '1',
        ])->assertSessionHasNoErrors()->assertSessionHas('success', __('odoo.test_ok'));
        $this->assertSame('json2', OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->value('state_json')['transport']);
        $this->post(route('admin.connectors.activate', ['connector' => OdooConnector::KEY]))->assertSessionHasNoErrors();
        $this->put(route('admin.connectors.odoo.features'), [
            'catalog_enabled' => '1', 'product_filter' => 'published', 'product_owner' => 'keep_manual', 'price_source' => 'list_price',
            'sync_every_minutes' => '15', 'publish_on_import' => '1', 'orders_enabled' => '1', 'order_trigger' => 'placed_manual',
            'leads_enabled' => '1', 'lead_forms' => 'all', 'lead_source' => '',
        ])->assertSessionHasNoErrors()->assertSessionHas('success', __('odoo.features_saved'));
        $this->get(route('admin.connectors.index'))->assertOk()->assertSee('data-odoo-card="connected"', false);

        // 2. «Sincronizar ahora», then the scheduler minute.
        $this->post(route('admin.connectors.odoo.sync'))->assertSessionHas('success', __('odoo.sync_requested'));
        $this->artisan('odoo:sync-catalog')->assertSuccessful();
        $gorra = Product::query()->where('sku', 'GOR-TRK')->sole();
        $this->assertSame(['Gorra Trucker Ñandutí', 65000, 14, 'published'], [$gorra->title, $gorra->price_amount->amount, (int) $gorra->stock, $gorra->status]);
        $this->assertNull(Product::query()->where('sku', 'GUA-PS')->first(), 'not published on the website in Odoo');
        $this->get(route('admin.connectors.show', ['connector' => OdooConnector::KEY]))->assertOk()
            ->assertSee('data-odoo-catalog="ok"', false)->assertSee(__('odoo_sync.count_created'));
        auth()->logout();

        // 3. A visitor buys it with bank transfer: the checkout never waits for Odoo.
        $calls = count($this->odoo->calls());
        $response = $this->post(route('shop.cart.add'), ['product_id' => $gorra->id, 'quantity' => 2])->assertSessionHasNoErrors();
        $this->withCookie(CartService::COOKIE, $response->getCookie(CartService::COOKIE)->getValue());
        $this->post(route('shop.checkout.store'), $this->checkout())->assertSessionHasNoErrors()->assertRedirect();
        $order = Order::query()->sole();
        $this->assertSame($calls, count($this->odoo->calls()), 'nothing reaches Odoo during the checkout');
        $this->assertSame(OdooOutboxEntry::STATUS_PENDING, OdooOutboxEntry::query()->where('kind', OdooOutboxEntry::KIND_ORDER)->sole()->status);

        // 4. The contact form becomes a lead, also through the queue.
        $page = Page::where('slug', 'contacto')->firstOrFail();
        $this->from('/contacto')->post(route('forms.contact.store'), $this->contact($page))->assertSessionHas('contact_form_sent');
        $submission = ContactSubmission::query()->sole();

        // 5. The scheduler minute sends both.
        $this->artisan('odoo:send-outbox')->expectsOutput('Odoo outbox: 2 sent, 0 to retry later, 0 failed.')->assertSuccessful();
        $sale = $this->odoo->created('sale.order')[0];
        $this->assertSame([$order->number, 'draft'], [$sale['client_order_ref'], $sale['state']]);
        $line = $this->odoo->records('sale.order.line')[$sale['order_line'][0]];
        $this->assertSame([121, 2], [$line['product_id'], (int) $line['product_uom_qty']]);
        $lead = $this->odoo->created('crm.lead')[0];
        $this->assertSame(['Ana Pérez', 'ana@example.com'], [$lead['contact_name'], $lead['email_from']]);
        $this->assertStringContainsString('[Ruweb #'.$submission->id.']', $lead['description']);

        // 6. The order shows «Enviado (S000xx)» to the administrator; the card has nothing pending.
        $this->actingAs($this->admin)->get(route('admin.orders.show', $order))->assertOk()
            ->assertSee(__('odoo_outbox.status_sent'))->assertSee($sale['name'])->assertDontSee(__('odoo_outbox.retry'));
        $this->assertMatchesRegularExpression('/^S\d{5}$/', $sale['name']);
        $this->get(route('admin.connectors.show', ['connector' => OdooConnector::KEY]))->assertOk()
            ->assertSee(trans_choice('odoo.outbox_pending', 0, ['count' => 0]));

        // Every call carried the key only in the Authorization header, and went to the JSON-2 API of the saved Odoo.
        Http::assertNotSent(fn (Request $request) => str_contains($request->body(), self::API_KEY) || ! str_starts_with($request->url(), self::URL.'/'));
    }

    /**
     * An Odoo 19 at self::URL: `/web/version` answers 19.0, `/xmlrpc/*` does not exist and `/json/2/<model>/<method>`
     * runs the method on FakeOdooClient (Odoo's errors as Odoo's JSON-2 error body).
     */
    private function serveOdooOverJson2(): void
    {
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/web/version') {
                return Http::response(['server_version' => '19.0', 'server_version_info' => [19, 0, 0, 'final', 0, '']]);
            }
            if (preg_match('#^/json/2/([a-z0-9_.]+)/([a-z_]+)$#', $path, $match) !== 1) {
                return Http::response('Not Found', 404);
            }
            if ($request->header('Authorization')[0] !== 'bearer '.self::API_KEY) {
                return Http::response(['name' => 'werkzeug.exceptions.Unauthorized', 'message' => 'Invalid apikey'], 401);
            }
            [, $model, $method] = $match;
            $body = $request->data();
            $context = (array) ($body['context'] ?? []);

            try {
                $result = match (true) {
                    $model === 'res.users' && $method === 'context_get' => ['lang' => 'es_PY', 'tz' => 'America/Asuncion', 'uid' => FakeOdooClient::UID],
                    $model === 'res.users' && $method === 'search_read' => [['id' => FakeOdooClient::UID, 'name' => 'Bot Ruweb', 'login' => $body['domain'][0][2]]],
                    $method === 'search_read' => $this->odoo->searchRead($model, $body['domain'] ?? [], $body['fields'] ?? [], (int) ($body['limit'] ?? 80), (int) ($body['offset'] ?? 0), $body['order'] ?? null, $context),
                    $method === 'read' => $this->odoo->read($model, $body['ids'], $body['fields'] ?? [], $context),
                    $method === 'search_count' => $this->odoo->searchCount($model, $body['domain'] ?? [], $context),
                    $method === 'fields_get' => $this->odoo->fieldsGet($model, $body['attributes'] ?? ['type', 'string', 'relation']),
                    $method === 'create' => array_map(fn (array $values) => $this->odoo->create($model, $values, $context), $body['vals_list']),
                    default => $this->odoo->callMethod($model, $method, $body['ids'] ?? []),
                };
            } catch (OdooException $exception) {
                return Http::response(['name' => 'odoo.exceptions.UserError', 'message' => $exception->detail, 'arguments' => [], 'debug' => ''], 422);
            }

            return Http::response(json_encode($result, JSON_PRESERVE_ZERO_FRACTION), 200, ['Content-Type' => 'application/json']);
        });
    }

    /** @return array<string, mixed> */
    private function checkout(): array
    {
        $this->travel(-10)->seconds();
        $token = app(FormToken::class)->issue(CheckoutRequest::PAGE_ID, CheckoutRequest::FORM, 'es');
        $this->travelBack();

        return [
            'customer_name' => 'Ana Pérez',
            'customer_email' => 'ana@example.com',
            'customer_phone' => '0981 123 456',
            'delivery_method' => 'pickup',
            'payment_method' => 'bank_transfer',
            CheckoutRequest::HONEYPOT_FIELD => '',
            '_form_token' => $token,
        ];
    }

    /** @return array<string, mixed> */
    private function contact(Page $page): array
    {
        $this->travel(-10)->seconds();
        $token = app(FormToken::class)->issue($page->id, 'contact', 'es');
        $this->travelBack();

        return [
            'page_id' => $page->id,
            'name' => 'Ana Pérez',
            'email' => 'ana@example.com',
            'phone' => '0981 555 444',
            'subject' => 'Presupuesto para 20 gorras',
            'message' => 'Necesito 20 gorras con el logo de la empresa.',
            'website' => '',
            '_form_token' => $token,
        ];
    }
}
