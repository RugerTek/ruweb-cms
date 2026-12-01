<?php

namespace Tests\Feature\Odoo;

use App\Connectors\Odoo\OdooConnector;
use App\Connectors\Odoo\OdooErrorReason;
use App\Contracts\Connectors\OdooClient;
use App\Events\Shop\OrderPaid;
use App\Events\Shop\OrderPlaced;
use App\Http\Middleware\EnsureAccountSession;
use App\Http\Middleware\EnsureShopCatalog;
use App\Listeners\Odoo\QueueOrderForOdoo;
use App\Models\Connector;
use App\Models\Locale;
use App\Models\McpApiKey;
use App\Models\OdooLink;
use App\Models\OdooOutboxEntry;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Odoo\Outbox\OdooOutbox;
use App\Support\SiteUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\Support\CheckoutFixtures;
use Tests\Support\FakeOdooClient;
use Tests\TestCase;

/**
 * Web orders → Odoo `sale.order` through the outbox (plans: diseno-odoo.md §4.2, track C), against FakeOdooClient.
 * Events are dispatched by hand, as OrderMailTest does: the services that fire them belong to the checkout.
 */
class OdooOrderOutboxTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'clave-api-odoo-9f8e7d6c';

    private FakeOdooClient $odoo;

    private Product $termo;

    private Product $remera;

    protected function setUp(): void
    {
        parent::setUp();
        Locale::query()->updateOrCreate(['code' => 'es'], ['name' => 'Español', 'is_base' => true, 'is_active' => true, 'is_public' => true, 'sort_order' => 0]);
        $this->useCheckout();
        Mail::fake();
        $this->app->instance(OdooClient::class, $this->odoo = new FakeOdooClient);

        // A single-variant product (termo, product.product 131) and a product with variants (remera L negra, 106).
        $this->termo = CheckoutFixtures::product(['title' => 'Termo Acero Inoxidable 1 L', 'sku' => 'TER-1L', 'price_amount' => 189000]);
        OdooLink::create(['odoo_model' => 'product.template', 'odoo_id' => 13, 'local_type' => OdooLink::LOCAL_PRODUCT, 'local_id' => $this->termo->id]);
        OdooLink::create(['odoo_model' => 'product.product', 'odoo_id' => 131, 'local_type' => OdooLink::LOCAL_PRODUCT, 'local_id' => $this->termo->id]);
        $this->remera = CheckoutFixtures::productWithVariants([
            ['name' => 'L / Negro', 'sku' => 'REM-BAS-L-NEG', 'price_amount' => 90000, 'stock' => 3],
        ], ['title' => 'Remera Básica Algodón']);
        OdooLink::create(['odoo_model' => 'product.product', 'odoo_id' => 106, 'local_type' => OdooLink::LOCAL_VARIANT, 'local_id' => $this->remera->variants->first()->id]);
    }

    public function test_listener_is_discovered_once_for_placed_and_paid(): void
    {
        foreach ([OrderPlaced::class, OrderPaid::class] as $event) {
            $ours = array_filter(
                Event::getRawListeners()[$event] ?? [],
                fn ($listener) => is_string($listener) && str_starts_with($listener, QueueOrderForOdoo::class),
            );
            $this->assertCount(1, $ours, $event);
        }
    }

    public function test_a_paid_online_order_becomes_a_quotation_with_a_new_customer(): void
    {
        $this->connect();
        $order = CheckoutFixtures::order([[$this->termo, 2]], ['method' => 'bancard']);

        OrderPlaced::dispatch($order);
        $this->assertSame(0, OdooOutboxEntry::query()->count(), 'an online payment is not sent before it is paid');
        $this->assertSame([], $this->odoo->calls(), 'nothing reaches Odoo during the checkout');

        OrderPaid::dispatch($order, $order->payments->first());
        $entry = OdooOutboxEntry::query()->sole();
        $this->assertSame([OdooOutboxEntry::KIND_ORDER, $order->id, $order->number, OdooOutboxEntry::STATUS_PENDING], [$entry->kind, $entry->local_id, $entry->reference, $entry->status]);
        $this->assertSame([], $this->odoo->calls(), 'the payment webhook does not wait for Odoo');

        $this->artisan('odoo:send-outbox')->expectsOutput('Odoo outbox: 1 sent, 0 to retry later, 0 failed.')->assertSuccessful();

        $sale = $this->odoo->created('sale.order')[0];
        $partner = $this->odoo->created('res.partner')[0];
        $this->assertSame($order->number, $sale['client_order_ref']);
        $this->assertSame('Ruweb '.$order->number, $sale['origin']);
        $this->assertSame($partner['id'], $sale['partner_id']);
        $this->assertSame('draft', $sale['state'], 'quotation by default');
        $this->assertSame([], $this->odoo->calls('action_confirm'));
        $this->assertSame(['Ana Pérez', 'ana@example.com', '0981 123 456', 1, 185], [$partner['name'], $partner['email'], $partner['phone'], $partner['customer_rank'], $partner['country_id']]);
        $line = $this->odoo->records('sale.order.line')[$sale['order_line'][0]];
        $this->assertSame([131, 2, 189000, 'Termo Acero Inoxidable 1 L'], [$line['product_id'], $line['product_uom_qty'], $line['price_unit'], $line['name']]);
        $this->assertArrayNotHasKey('tax_ids', $line, 'Odoo applies the product taxes');
        $this->assertArrayNotHasKey('note', $sale, 'the company\'s terms and conditions stay');
        $note = $this->odoo->records('sale.order.line')[end($sale['order_line'])];
        $this->assertSame(['line_note', 0, 0], [$note['display_type'], $note['product_uom_qty'], $note['price_unit']]);
        $this->assertStringContainsString('retiro en el local', $note['name']);

        $entry->refresh();
        $this->assertSame(OdooOutboxEntry::STATUS_SENT, $entry->status);
        $this->assertSame(['sale.order', $sale['id'], $sale['name'], null], [$entry->odoo_model, $entry->odoo_id, $entry->odoo_name, $entry->warning]);
        $this->assertNotNull($entry->sent_at);
        $this->assertDatabaseHas('odoo_links', ['odoo_model' => 'res.partner', 'odoo_id' => $partner['id'], 'local_type' => 'partner', 'local_key' => 'ana@example.com']);
    }

    public function test_a_bank_transfer_is_sent_when_placed_unless_the_trigger_is_paid_only(): void
    {
        $this->connect();
        $order = CheckoutFixtures::order([[$this->remera, 1, $this->remera->variants->first()]]);

        OrderPlaced::dispatch($order);
        OrderPlaced::dispatch($order);
        $this->assertSame(1, OdooOutboxEntry::query()->count(), 'queued once');
        app(OdooOutbox::class)->run();

        $line = $this->odoo->records('sale.order.line')[$this->odoo->created('sale.order')[0]['order_line'][0]];
        $this->assertSame([106, 'Remera Básica Algodón - L / Negro', 90000], [$line['product_id'], $line['name'], $line['price_unit']]);

        // paid_only: a transfer waits until the seller marks it paid.
        $this->connect(['order_trigger' => 'paid_only']);
        $later = CheckoutFixtures::order([[$this->termo, 1]], ['method' => 'cod']);
        OrderPlaced::dispatch($later);
        $this->assertNull(app(OdooOutbox::class)->forOrder($later));
        OrderPaid::dispatch($later, $later->payments->first());
        $this->assertNotNull(app(OdooOutbox::class)->forOrder($later));
    }

    public function test_nothing_is_queued_while_the_connector_or_the_orders_feature_is_off(): void
    {
        $order = CheckoutFixtures::order([[$this->termo, 1]]);
        OrderPlaced::dispatch($order);
        $this->assertSame(0, OdooOutboxEntry::query()->count(), 'no connector row');

        $this->connect(['orders_enabled' => false]);
        OrderPlaced::dispatch($order);
        $this->assertSame(0, OdooOutboxEntry::query()->count(), 'feature off');

        $this->connect(['url' => '']);
        OrderPlaced::dispatch($order);
        $this->assertSame(0, OdooOutboxEntry::query()->count(), 'connection not configured');

        // Queued, then the feature is switched off: the row waits untouched.
        $this->connect();
        OrderPlaced::dispatch($order);
        $this->connect(['orders_enabled' => false]);
        $this->assertSame(['sent' => 0, 'retrying' => 0, 'failed' => 0], app(OdooOutbox::class)->run());
        $this->assertSame(OdooOutboxEntry::STATUS_PENDING, OdooOutboxEntry::query()->sole()->status);
        $this->assertSame([], $this->odoo->calls());
    }

    public function test_an_order_already_in_odoo_is_paired_not_created_again(): void
    {
        $this->connect();
        $order = CheckoutFixtures::order([[$this->termo, 1]]);
        // A previous attempt created it and the answer was lost.
        $existing = $this->odoo->create('sale.order', ['partner_id' => 8, 'client_order_ref' => $order->number, 'order_line' => [[0, 0, ['product_id' => 131, 'product_uom_qty' => 1, 'price_unit' => 189000]]]]);

        OrderPlaced::dispatch($order);
        app(OdooOutbox::class)->run();

        $this->assertCount(1, $this->odoo->created('sale.order'));
        $this->assertSame([], $this->odoo->created('res.partner'));
        $entry = OdooOutboxEntry::query()->sole();
        $this->assertSame([OdooOutboxEntry::STATUS_SENT, $existing], [$entry->status, $entry->odoo_id]);
    }

    public function test_an_existing_customer_is_reused_by_email_ignoring_case_and_never_edited(): void
    {
        $this->connect();
        $first = CheckoutFixtures::order([[$this->termo, 1]], ['customer_email' => ' compras@delta.com.py ', 'customer_name' => 'Otro nombre']);
        $second = CheckoutFixtures::order([[$this->termo, 1]], ['customer_email' => 'COMPRAS@delta.com.py']);
        OrderPlaced::dispatch($first);
        OrderPlaced::dispatch($second);

        app(OdooOutbox::class)->run();

        $sales = $this->odoo->created('sale.order');
        $this->assertSame([8, 8], array_column($sales, 'partner_id'));
        $this->assertSame([], $this->odoo->created('res.partner'));
        $this->assertSame('Comercial Delta S.A.', $this->odoo->records('res.partner')[8]['name']);
        $partnerSearches = array_filter($this->odoo->calls('search_read'), fn (array $call) => $call['model'] === 'res.partner');
        $this->assertCount(1, $partnerSearches, 'the second order uses the stored pair');
    }

    public function test_odoo_down_is_retried_with_growing_waits_until_it_answers(): void
    {
        $this->connect();
        $order = CheckoutFixtures::order([[$this->termo, 1]]);
        OrderPlaced::dispatch($order);
        $this->odoo->failWith(OdooErrorReason::Unreachable)->failWith(OdooErrorReason::Timeout);

        $this->freezeSecond();
        $this->assertSame(['sent' => 0, 'retrying' => 1, 'failed' => 0], app(OdooOutbox::class)->run());
        $entry = OdooOutboxEntry::query()->sole();
        $this->assertSame([OdooOutboxEntry::STATUS_PENDING, 1, 'unreachable'], [$entry->status, $entry->attempts, $entry->error_reason]);
        $this->assertTrue($entry->next_attempt_at->equalTo(now()->addMinute()));

        $calls = count($this->odoo->calls());
        app(OdooOutbox::class)->run();
        $this->assertCount($calls, $this->odoo->calls(), 'not before its time');

        $this->travel(61)->seconds();
        app(OdooOutbox::class)->run();
        $entry->refresh();
        $this->assertSame([2, 'timeout'], [$entry->attempts, $entry->error_reason]);
        $this->assertTrue($entry->next_attempt_at->equalTo(now()->addMinutes(5)));

        $this->travel(5)->minutes();
        $this->assertSame(['sent' => 1, 'retrying' => 0, 'failed' => 0], app(OdooOutbox::class)->run());
        $entry->refresh();
        $this->assertSame([OdooOutboxEntry::STATUS_SENT, null, null], [$entry->status, $entry->error_reason, $entry->next_attempt_at]);
        $this->assertCount(1, $this->odoo->created('sale.order'));
    }

    public function test_after_the_last_attempt_it_fails_and_retry_puts_it_back(): void
    {
        config(['cms.odoo.max_attempts' => 2]);
        $this->connect();
        $order = CheckoutFixtures::order([[$this->termo, 1]]);
        OrderPlaced::dispatch($order);
        $this->odoo->failWith(OdooErrorReason::BadResponse, 'Internal Server Error')->failWith(OdooErrorReason::BadResponse, 'Internal Server Error');

        app(OdooOutbox::class)->run();
        $this->travel(2)->minutes();
        $this->assertSame(['sent' => 0, 'retrying' => 0, 'failed' => 1], app(OdooOutbox::class)->run());
        $entry = OdooOutboxEntry::query()->sole();
        $this->assertSame([OdooOutboxEntry::STATUS_FAILED, 2, null], [$entry->status, $entry->attempts, $entry->next_attempt_at]);

        $this->artisan('odoo:send-outbox', ['--retry-failed' => true])->expectsOutput('Back in the queue: 1.')->assertSuccessful();
        $this->assertSame(OdooOutboxEntry::STATUS_SENT, $entry->refresh()->status);
    }

    public function test_data_errors_fail_at_once_without_retrying(): void
    {
        $this->connect();
        $unlinked = CheckoutFixtures::product(['title' => 'Mate de calabaza', 'sku' => 'MATE-01']);
        $order = CheckoutFixtures::order([[$this->termo, 1], [$unlinked, 1]]);
        OrderPlaced::dispatch($order);

        $this->assertSame(['sent' => 0, 'retrying' => 0, 'failed' => 1], app(OdooOutbox::class)->run());
        $entry = OdooOutboxEntry::query()->sole();
        $this->assertSame([OdooOutboxEntry::STATUS_FAILED, OdooOutbox::ERROR_UNLINKED_PRODUCT, 'Mate de calabaza (MATE-01)'], [$entry->status, $entry->error_reason, $entry->error_detail]);
        $this->assertSame([], $this->odoo->created('sale.order'), 'a product is never invented');

        // Odoo rejecting the values (a required field, a closed period…) is not retried either; the key never shows.
        $other = CheckoutFixtures::order([[$this->termo, 1]]);
        OrderPlaced::dispatch($other);
        $this->odoo->failWith(OdooErrorReason::Rejected, 'ValidationError: invalid apikey '.self::API_KEY, 'sale.order');
        app(OdooOutbox::class)->run();
        $failed = app(OdooOutbox::class)->forOrder($other);
        $this->assertSame([OdooOutboxEntry::STATUS_FAILED, 'rejected', 1], [$failed->status, $failed->error_reason, $failed->attempts]);
        $this->assertStringNotContainsString(self::API_KEY, (string) $failed->error_detail);
        $this->assertStringContainsString('[hidden]', (string) $failed->error_detail);
    }

    public function test_an_unlinked_item_is_found_by_its_sku_when_odoo_has_exactly_one(): void
    {
        $this->connect();
        $guampa = CheckoutFixtures::product(['title' => 'Guampa', 'sku' => 'GUA-PS', 'price_amount' => 45000]);
        OrderPlaced::dispatch(CheckoutFixtures::order([[$guampa, 3]]));

        app(OdooOutbox::class)->run();

        $line = $this->odoo->records('sale.order.line')[$this->odoo->created('sale.order')[0]['order_line'][0]];
        $this->assertSame([141, 3], [$line['product_id'], $line['product_uom_qty']]);
    }

    public function test_shipping_goes_as_a_product_line_or_a_note_and_a_different_total_is_a_warning(): void
    {
        $zone = CheckoutFixtures::shippingZone('Gran Asunción', 25000);

        // Without a shipping product: a note line, so Odoo's total lacks the shipping.
        $this->connect();
        $order = CheckoutFixtures::order([[$this->termo, 1]], ['zone' => $zone, 'notes' => 'Tocar timbre <2>']);
        OrderPlaced::dispatch($order);
        app(OdooOutbox::class)->run();
        $sale = $this->odoo->created('sale.order')[0];
        $note = $this->odoo->records('sale.order.line')[$sale['order_line'][1]];
        $this->assertSame(['line_note', 0, 0], [$note['display_type'], $note['product_uom_qty'], $note['price_unit']]);
        $this->assertStringContainsString('Gs. 25.000', $note['name']);
        $details = $this->odoo->records('sale.order.line')[$sale['order_line'][2]]['name'];
        $this->assertStringContainsString('Av. Mariscal López 1234, Asunción, Central (Portón verde)', $details);
        $this->assertStringContainsString('Tocar timbre <2>', $details, 'plain text: Odoo escapes it');
        $this->assertSame(OdooOutbox::WARNING_TOTAL_MISMATCH, app(OdooOutbox::class)->forOrder($order)->warning);

        // With the panel's shipping product (the service 151): totals match.
        $this->connect(['shipping_product_id' => 151]);
        $other = CheckoutFixtures::order([[$this->termo, 1]], ['zone' => $zone]);
        OrderPlaced::dispatch($other);
        app(OdooOutbox::class)->run();
        $sale = $this->odoo->created('sale.order')[1];
        $shipping = $this->odoo->records('sale.order.line')[$sale['order_line'][1]];
        $this->assertSame([151, 1, 25000], [$shipping['product_id'], $shipping['product_uom_qty'], $shipping['price_unit']]);
        $this->assertSame(214000, $sale['amount_total']);
        $this->assertNull(app(OdooOutbox::class)->forOrder($other)->warning);
    }

    public function test_confirm_in_odoo_and_sales_team_settings(): void
    {
        $this->connect(['confirm_orders' => true, 'orders_team_id' => 2]);
        $order = CheckoutFixtures::order([[$this->termo, 1]]);
        OrderPlaced::dispatch($order);
        $this->odoo->failWith(OdooErrorReason::Timeout, '', 'sale.order');
        // The first attempt dies at the idempotency search; the second creates and confirms.
        app(OdooOutbox::class)->run();
        $this->travel(2)->minutes();
        app(OdooOutbox::class)->run();

        $sale = $this->odoo->created('sale.order')[0];
        $this->assertSame(['sale', 2], [$sale['state'], $sale['team_id']]);
        $this->assertFalse($sale['user_id'], 'no salesperson: never the integration user, nor a customer\'s one');
        $this->assertCount(1, $this->odoo->calls('action_confirm'));
    }

    public function test_an_order_cancelled_on_the_site_before_it_was_sent_is_not_created_in_odoo(): void
    {
        $this->connect(['confirm_orders' => true]);
        $order = CheckoutFixtures::order([[$this->termo, 1]]);
        OrderPlaced::dispatch($order);
        // Odoo was down when it was placed; the seller cancels it before it comes back.
        $order->forceFill(['status' => Order::STATUS_CANCELLED, 'cancelled_at' => now()])->save();

        app(OdooOutbox::class)->run();

        $this->assertSame([], $this->odoo->created('sale.order'));
        $this->assertSame([], $this->odoo->created('res.partner'));
        $entry = OdooOutboxEntry::query()->sole();
        $this->assertSame([OdooOutboxEntry::STATUS_FAILED, OdooOutbox::ERROR_ORDER_CANCELLED], [$entry->status, $entry->error_reason]);

        // One a previous attempt already created is paired, but not confirmed (that would reserve stock).
        $this->odoo->create('sale.order', ['partner_id' => 8, 'client_order_ref' => $order->number, 'order_line' => []]);
        app(OdooOutbox::class)->retry($entry);
        app(OdooOutbox::class)->run();
        $this->assertSame(OdooOutboxEntry::STATUS_SENT, $entry->refresh()->status);
        $this->assertSame([], $this->odoo->calls('action_confirm'));
    }

    public function test_a_quotation_created_before_a_lost_confirmation_is_confirmed_on_the_next_attempt(): void
    {
        $this->connect(['confirm_orders' => true]);
        $order = CheckoutFixtures::order([[$this->termo, 1]]);
        $id = $this->odoo->create('sale.order', ['partner_id' => 8, 'client_order_ref' => $order->number, 'order_line' => []]);
        OrderPlaced::dispatch($order);

        app(OdooOutbox::class)->run();

        $this->assertSame('sale', $this->odoo->records('sale.order')[$id]['state']);
        $this->assertCount(1, $this->odoo->created('sale.order'));
    }

    public function test_a_row_left_sending_by_a_dead_run_goes_back_to_the_queue(): void
    {
        $this->connect();
        $order = CheckoutFixtures::order([[$this->termo, 1]]);
        OrderPlaced::dispatch($order);
        OdooOutboxEntry::query()->update(['status' => OdooOutboxEntry::STATUS_SENDING, 'last_attempt_at' => now()->subMinutes(3), 'attempts' => 1]);

        $this->assertSame(['sent' => 0, 'retrying' => 0, 'failed' => 0], app(OdooOutbox::class)->run(), 'a run may still be busy with it');
        $this->travel(OdooOutbox::STALE_SENDING_MINUTES)->minutes();
        $this->assertSame(['sent' => 1, 'retrying' => 0, 'failed' => 0], app(OdooOutbox::class)->run());
        $this->assertSame(2, OdooOutboxEntry::query()->sole()->attempts);
    }

    public function test_the_order_page_shows_the_odoo_state_and_admins_can_retry(): void
    {
        $this->registerRetryRoute();
        $admin = User::factory()->create(['role' => 'admin']);
        $editor = User::factory()->create(['role' => 'editor']);
        $this->connect();
        $sent = CheckoutFixtures::order([[$this->termo, 1]]);
        $failed = CheckoutFixtures::order([[CheckoutFixtures::product(['title' => 'Mate', 'sku' => 'MATE-01']), 1]]);
        $quiet = CheckoutFixtures::order([[$this->termo, 1]], ['method' => 'bancard']);
        OrderPlaced::dispatch($sent);
        OrderPlaced::dispatch($failed);
        app(OdooOutbox::class)->run();
        $name = app(OdooOutbox::class)->forOrder($sent)->odoo_name;

        $this->actingAs($admin)->get(route('admin.orders.show', $sent))->assertOk()
            ->assertSee('data-odoo-status="sent"', false)->assertSee(__('odoo_outbox.sent_as', ['name' => $name]))
            ->assertSee(__('odoo_outbox.quotation_help'))
            ->assertSee('https://tiendaguarani.odoo.com/web#id='.app(OdooOutbox::class)->forOrder($sent)->odoo_id.'&amp;model=sale.order', false)
            ->assertDontSee(self::API_KEY);
        $this->actingAs($admin)->get(route('admin.orders.show', $quiet))->assertOk()->assertDontSee('data-odoo-status', false);

        $this->actingAs($admin)->get(route('admin.orders.show', $failed))->assertOk()
            ->assertSee('data-odoo-status="failed"', false)->assertSee('data-odoo-error="unlinked_product"', false)
            ->assertSee('Mate (MATE-01)')->assertSee(route('admin.orders.odoo-retry', $failed));
        $this->actingAs($editor)->get(route('admin.orders.show', $failed))->assertOk()
            ->assertSee('data-odoo-status="failed"', false)->assertDontSee(route('admin.orders.odoo-retry', $failed));
        $this->actingAs($editor)->post(route('admin.orders.odoo-retry', $failed))->assertForbidden();

        $this->actingAs($admin)->post(route('admin.orders.odoo-retry', $failed))
            ->assertRedirect(route('admin.orders.show', $failed))->assertSessionHas('success', __('odoo_outbox.retry_queued'));
        $entry = app(OdooOutbox::class)->forOrder($failed);
        $this->assertSame([OdooOutboxEntry::STATUS_PENDING, 0], [$entry->status, $entry->attempts]);
        $this->actingAs($admin)->get(route('admin.orders.show', $failed))->assertSee('data-odoo-status="pending"', false)
            ->assertSee(__('odoo_outbox.next_attempt_soon'));
        // Retrying something that is not failed changes nothing.
        $this->actingAs($admin)->post(route('admin.orders.odoo-retry', $sent))->assertSessionHas('error', __('odoo_outbox.retry_not_failed'));
        $this->assertSame(OdooOutboxEntry::STATUS_SENT, app(OdooOutbox::class)->forOrder($sent)->status);
    }

    public function test_retry_now_brings_a_waiting_order_forward_without_adding_an_attempt(): void
    {
        $this->registerRetryRoute();
        $admin = User::factory()->create(['role' => 'admin']);
        $editor = User::factory()->create(['role' => 'editor']);
        $this->connect();
        $order = CheckoutFixtures::order([[$this->termo, 1]]);
        OrderPlaced::dispatch($order);
        $this->odoo->failWith(OdooErrorReason::Unreachable);
        $this->freezeSecond();
        app(OdooOutbox::class)->run();
        $entry = app(OdooOutbox::class)->forOrder($order);
        $this->assertSame([OdooOutboxEntry::STATUS_PENDING, 1], [$entry->status, $entry->attempts]);
        $this->assertTrue($entry->next_attempt_at->isFuture());

        $this->actingAs($editor)->get(route('admin.orders.show', $order))->assertOk()
            ->assertSee('data-odoo-status="pending"', false)->assertDontSee(__('odoo_outbox.retry_now'));
        $this->actingAs($editor)->post(route('admin.orders.odoo-retry', $order))->assertForbidden();
        $this->actingAs($admin)->get(route('admin.orders.show', $order))->assertOk()
            ->assertSee('data-odoo-retry="now"', false)->assertSee(__('odoo_outbox.retry_now'));

        $this->actingAs($admin)->post(route('admin.orders.odoo-retry', $order))
            ->assertRedirect(route('admin.orders.show', $order))->assertSessionHas('success', __('odoo_outbox.retry_queued'));
        $entry->refresh();
        $this->assertSame([OdooOutboxEntry::STATUS_PENDING, 1, 'unreachable'], [$entry->status, $entry->attempts, $entry->error_reason], 'no attempt added nor reset');
        $this->assertFalse($entry->next_attempt_at->isFuture());
        $this->actingAs($admin)->get(route('admin.orders.show', $order))->assertDontSee('data-odoo-retry=', false)
            ->assertSee(__('odoo_outbox.next_attempt_soon'));
        // Already due: nothing to bring forward.
        $this->actingAs($admin)->post(route('admin.orders.odoo-retry', $order))->assertSessionHas('error', __('odoo_outbox.retry_not_failed'));

        // Same operation through MCP odoo_retry, then the scheduler sends it without waiting the minute.
        $entry->forceFill(['next_attempt_at' => now()->addMinutes(5)])->save();
        $this->withToken(McpApiKey::issue($admin, 'Odoo', 'full', null));
        $data = json_decode((string) $this->postJson('/mcp/rpc', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'odoo_retry', 'arguments' => ['order_id' => $order->id]]])->assertOk()->json('result.content.0.text'), true)['data'];
        $this->assertSame([1, null], [$data['queued'], $data['message']]);
        $this->assertSame(['sent' => 1, 'retrying' => 0, 'failed' => 0], app(OdooOutbox::class)->run());
        $this->assertSame([OdooOutboxEntry::STATUS_SENT, 2], [$entry->refresh()->status, $entry->attempts]);
    }

    public function test_mcp_retries_one_order_or_every_failed_sending(): void
    {
        $this->connect();
        $failed = CheckoutFixtures::order([[CheckoutFixtures::product(['title' => 'Mate', 'sku' => 'MATE-01']), 1]]);
        $other = CheckoutFixtures::order([[CheckoutFixtures::product(['title' => 'Yerba', 'sku' => 'YER-01']), 1]]);
        OrderPlaced::dispatch($failed);
        OrderPlaced::dispatch($other);
        app(OdooOutbox::class)->run();
        $status = fn (Order $order) => app(OdooOutbox::class)->forOrder($order)->status;
        $this->assertSame([OdooOutboxEntry::STATUS_FAILED, OdooOutboxEntry::STATUS_FAILED], [$status($failed), $status($other)]);
        $this->withToken(McpApiKey::issue(User::factory()->create(['role' => 'admin']), 'Odoo', 'full', null));
        $retry = fn (array $args = []) => json_decode((string) $this->postJson('/mcp/rpc', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'odoo_retry', 'arguments' => $args]])->assertOk()->json('result.content.0.text'), true)['data'];

        $this->assertSame(1, $retry(['order_id' => $failed->id])['queued']);
        $this->assertSame([OdooOutboxEntry::STATUS_PENDING, OdooOutboxEntry::STATUS_FAILED], [$status($failed), $status($other)]);
        $this->assertSame([0, __('odoo_outbox.retry_not_failed')], array_values(array_intersect_key($retry(['order_id' => $failed->id]), ['queued' => 1, 'message' => 1])));
        $this->assertSame(1, $retry()['queued']);
        $this->assertSame(OdooOutboxEntry::STATUS_PENDING, $status($other));
    }

    public function test_variant_links_are_used_before_the_sku(): void
    {
        $this->connect();
        // Same SKU as another Odoo product: the stored pair wins.
        $variant = $this->remera->variants->first();
        ProductVariant::query()->whereKey($variant->id)->update(['sku' => 'TER-1L']);
        $order = CheckoutFixtures::order([[$this->remera, 1, $variant->fresh()]]);
        OrderPlaced::dispatch($order);

        app(OdooOutbox::class)->run();

        $line = $this->odoo->records('sale.order.line')[$this->odoo->created('sale.order')[0]['order_line'][0]];
        $this->assertSame(106, $line['product_id']);
        $this->assertSame(Order::STATUS_PENDING, $order->fresh()->status, 'sending never changes the order');
    }

    /** @param array<string, mixed> $settings */
    private function connect(array $settings = []): void
    {
        Connector::query()->updateOrCreate(['key' => OdooConnector::KEY], [
            'enabled' => true,
            'settings_json' => $settings + [
                'url' => 'https://tiendaguarani.odoo.com',
                'database' => 'tiendaguarani-main-123456',
                'login' => 'bot@tiendaguarani.com.py',
                'orders_enabled' => true,
            ],
            'secrets' => [OdooConnector::SECRET_API_KEY => self::API_KEY],
            'bound_origin' => SiteUrl::origin(),
        ]);
    }

    /** routes/odoo-outbox-admin.php is required from routes/shop-checkout-admin.php by the seam track; mounted here the same way. */
    private function registerRetryRoute(): void
    {
        if (Route::has('admin.orders.odoo-retry')) {
            return;
        }
        Route::middleware(['web', 'auth', 'role:admin,editor', EnsureAccountSession::class, 'admin.locale', EnsureShopCatalog::class])
            ->prefix('admin')->name('admin.')->group(base_path('routes/odoo-outbox-admin.php'));
        app('router')->getRoutes()->refreshNameLookups();
        app('router')->getRoutes()->refreshActionLookups();
    }
}
