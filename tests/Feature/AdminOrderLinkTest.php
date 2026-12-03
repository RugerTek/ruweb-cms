<?php

namespace Tests\Feature;

use App\Events\Shop\OrderPlaced;
use App\Mail\Shop\OrderPlacedCustomer;
use App\Models\Locale;
use App\Models\McpApiKey;
use App\Models\Setting;
use App\Models\User;
use App\Support\SettingDefaults;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\CheckoutFixtures;
use Tests\TestCase;

/**
 * «Copiar enlace del pedido» in Admin > Orders: the panel hands out the very link of the confirmation email (for
 * WhatsApp when the email did not go out), only on request, never in the page HTML, and nothing more powerful.
 */
class AdminOrderLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        Locale::query()->updateOrCreate(['code' => 'es'], ['name' => 'Español', 'is_base' => true, 'is_active' => true, 'is_public' => true, 'sort_order' => 0]);
        Locale::query()->updateOrCreate(['code' => 'en'], ['name' => 'English', 'is_base' => false, 'is_active' => true, 'is_public' => true, 'sort_order' => 1]);
        $this->useCheckout();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->editor = User::factory()->create(['role' => 'editor']);
        Mail::fake();
    }

    public function test_detail_shows_the_copy_button_to_every_role_without_the_token_in_the_page(): void
    {
        $order = CheckoutFixtures::order();
        $token = $order->plainAccessToken();

        foreach (['full', 'essential'] as $profile) {
            $this->useAdminProfile($profile);
            foreach ([$this->admin, $this->editor] as $user) {
                $html = $this->actingAs($user)->get('/admin/orders/'.$order->id)->assertOk()
                    ->assertSee(__('order_link.copy'))
                    ->assertSee(__('order_link.help'))
                    ->assertSee(route('admin.orders.link', $order))
                    ->assertSee('data-order-link-status', false)
                    ->assertSee('aria-live="polite"', false)
                    ->assertSee('aria-describedby="order-link-help"', false)
                    ->getContent();
                $this->assertStringNotContainsString($token, $html);
            }
        }
    }

    public function test_the_link_is_the_one_of_the_confirmation_email_and_opens_the_order(): void
    {
        Setting::query()->firstOrCreate(['key' => 'mail_enabled'], SettingDefaults::for('mail_enabled'));
        Setting::set('mail_enabled', '1');

        foreach (['es', 'en'] as $locale) {
            Mail::fake();
            $order = CheckoutFixtures::order([], ['locale' => $locale]);
            OrderPlaced::dispatch($order);
            $mails = Mail::queued(OrderPlacedCustomer::class);
            $this->assertCount(1, $mails);
            $mailHtml = $mails->first()->render();

            $url = $this->actingAs($this->editor)->postJson(route('admin.orders.link', $order))
                ->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('expires', false)
                ->json('url');

            $this->assertSame(OrderPlacedCustomer::orderUrl($order), $url);
            $this->assertStringContainsString($url, $mailHtml);
            $this->assertSame(
                $locale === 'es'
                    ? route('shop.order.show', ['token' => $order->plainAccessToken()])
                    : route('localized.shop.order.show', ['locale' => 'en', 'token' => $order->plainAccessToken()]),
                $url,
            );

            // Anyone holding it, logged out, sees the order: exactly what the email gives, nothing more.
            auth()->logout();
            $this->get($url)->assertOk()->assertSee($order->number)->assertDontSee(route('admin.orders.show', $order));
        }
    }

    public function test_only_the_panel_hands_it_out_and_only_by_post(): void
    {
        $order = CheckoutFixtures::order();

        $this->post(route('admin.orders.link', $order))->assertNotFound(); // guests never learn the panel exists
        $this->actingAs($this->admin)->get(route('admin.orders.link', $order))->assertMethodNotAllowed();
        $this->postJson('/admin/orders/999999/link')->assertNotFound();

        $this->useShop('off');
        $this->postJson(route('admin.orders.link', $order))->assertNotFound();
    }

    public function test_a_session_cannot_collect_the_links_of_every_order(): void
    {
        $order = CheckoutFixtures::order();
        $this->actingAs($this->editor);
        for ($i = 0; $i < 30; $i++) {
            $this->postJson(route('admin.orders.link', $order))->assertOk();
        }

        $this->postJson(route('admin.orders.link', $order))->assertStatus(429)->assertJsonMissingPath('url');
    }

    public function test_an_order_whose_link_cannot_be_read_keeps_the_button_and_says_why(): void
    {
        $order = CheckoutFixtures::order();
        // Encrypted under another APP_KEY (a restored snapshot): the customer's link still works, the panel cannot rebuild it.
        DB::table('orders')->where('id', $order->id)->update(['access_token' => 'no-se-puede-descifrar']);

        $this->actingAs($this->admin)->get('/admin/orders/'.$order->id)->assertOk()
            ->assertSee(__('order_link.copy'))
            ->assertSee(__('order_link.unavailable'));

        $this->postJson(route('admin.orders.link', $order))
            ->assertStatus(409)
            ->assertJsonPath('url', null)
            ->assertJsonPath('message', __('order_link.unavailable'));
    }

    public function test_mcp_never_hands_out_the_link_and_the_exemption_is_documented(): void
    {
        $order = CheckoutFixtures::order();
        $token = $order->plainAccessToken();
        $this->withToken(McpApiKey::issue($this->admin, 'Orders', 'full', null));

        $tools = $this->postJson('/mcp/rpc', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk()->json('result.tools.*.name');
        $this->assertContains('orders_get', $tools);
        $this->assertSame([], array_values(array_filter($tools, fn (string $name): bool => str_contains($name, 'link') && str_starts_with($name, 'orders_'))));
        $read = $this->postJson('/mcp/rpc', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'orders_get', 'arguments' => ['order_id' => $order->id]]])->assertOk();
        $this->assertStringNotContainsString($token, $read->getContent());
        $this->assertStringNotContainsString((string) OrderPlacedCustomer::orderUrl($order), $read->getContent());

        // AGENTS.md hard rule 11: a panel action without a tool says why in docs/operations/mcp.md.
        $docs = (string) file_get_contents(base_path('docs/operations/mcp.md'));
        $section = substr($docs, (int) strpos($docs, '### Orders and payments'));
        $section = substr($section, 0, (int) strpos($section, "\n### ", 5));
        $this->assertStringContainsString('«Copiar enlace del pedido»', $section);
        $this->assertStringContainsString('no tool', substr($section, (int) strpos($section, '«Copiar enlace del pedido»'), 400));
    }
}
