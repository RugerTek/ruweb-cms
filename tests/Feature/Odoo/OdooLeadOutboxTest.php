<?php

namespace Tests\Feature\Odoo;

use App\Connectors\Odoo\OdooConnector;
use App\Connectors\Odoo\OdooErrorReason;
use App\Contracts\Connectors\OdooClient;
use App\Events\Forms\SubmissionReceived;
use App\Listeners\Odoo\QueueLeadForOdoo;
use App\Models\Connector;
use App\Models\ContactSubmission;
use App\Models\Locale;
use App\Models\OdooOutboxEntry;
use App\Models\Page;
use App\Services\Forms\FormToken;
use App\Services\Odoo\Outbox\OdooLeadSender;
use App\Services\Odoo\Outbox\OdooOutbox;
use App\Support\SiteUrl;
use Database\Seeders\ContactPageSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeOdooClient;
use Tests\TestCase;

/**
 * Contact form → Odoo CRM `crm.lead` through the outbox (plans: diseno-odoo.md §4.3, track C), against FakeOdooClient:
 * the form never waits for Odoo nor fails because of it.
 */
class OdooLeadOutboxTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'clave-api-odoo-1a2b3c4d';

    private FakeOdooClient $odoo;

    private Page $page;

    protected function setUp(): void
    {
        parent::setUp();
        Locale::query()->firstOrCreate(['code' => 'es'], ['name' => 'Español', 'is_base' => true, 'is_active' => true, 'is_public' => true, 'sort_order' => 0]);
        $this->seed([SettingsSeeder::class, ContactPageSeeder::class]);
        $this->page = Page::where('slug', 'contacto')->firstOrFail();
        RateLimiter::clear('forms');
        Mail::fake();
        $this->app->instance(OdooClient::class, $this->odoo = new FakeOdooClient);
    }

    public function test_listener_is_discovered_once(): void
    {
        $ours = array_filter(
            Event::getRawListeners()[SubmissionReceived::class] ?? [],
            fn ($listener) => is_string($listener) && str_starts_with($listener, QueueLeadForOdoo::class),
        );
        $this->assertCount(1, $ours);
    }

    public function test_a_submission_becomes_a_lead_with_source_medium_and_team(): void
    {
        $this->connect(['leads_team_id' => 2]);

        $this->submit()->assertRedirect('/contacto#contact-form')->assertSessionHas('contact_form_sent');
        $submission = ContactSubmission::query()->sole();
        $entry = OdooOutboxEntry::query()->sole();
        $this->assertSame([OdooOutboxEntry::KIND_LEAD, $submission->id, 'contact#'.$submission->id], [$entry->kind, $entry->local_id, $entry->reference]);
        $this->assertSame([], $this->odoo->calls(), 'the visitor never waits for Odoo');

        $this->artisan('odoo:send-outbox')->expectsOutput('Odoo outbox: 1 sent, 0 to retry later, 0 failed.')->assertSuccessful();

        $lead = $this->odoo->created('crm.lead')[0];
        $this->assertSame('Consulta web: Presupuesto para 20 termos', $lead['name']);
        $this->assertSame(['Ana Pérez', 'ana@example.com', '0981 555 444', 2, 1], [$lead['contact_name'], $lead['email_from'], $lead['phone'], $lead['team_id'], $lead['medium_id']]);
        $sent = array_values(array_filter($this->odoo->calls('create'), fn (array $call) => $call['model'] === 'crm.lead'))[0]['args']['values'];
        $this->assertArrayNotHasKey('type', $sent, 'Odoo decides lead or opportunity');
        $this->assertFalse($sent['user_id'], 'no salesperson: never the integration user');
        $this->assertSame([false, 2], [$lead['user_id'], $lead['team_id']], 'the chosen team stays');
        $this->assertArrayNotHasKey('partner_id', $lead, 'no partner is created for a lead');
        $this->assertStringContainsString('Necesito 20 termos grabados con el logo &lt;b&gt;de la empresa&lt;/b&gt;.', $lead['description']);
        $this->assertStringContainsString('Enviado desde: '.$this->page->url(), $lead['description']);
        $this->assertStringContainsString(OdooLeadSender::marker($submission->id), $lead['description']);
        $source = $this->odoo->created('utm.source')[0];
        $this->assertSame('Sitio web '.parse_url(SiteUrl::origin(), PHP_URL_HOST), $source['name']);
        $this->assertSame($source['id'], $lead['source_id']);
        $this->assertSame([], $this->odoo->created('res.partner'));

        $entry->refresh();
        $this->assertSame([OdooOutboxEntry::STATUS_SENT, 'crm.lead', $lead['id']], [$entry->status, $entry->odoo_model, $entry->odoo_id]);

        // A second lead reuses the source.
        RateLimiter::clear('forms');
        $this->submit(['email' => 'beto@example.com', 'subject' => '']);
        app(OdooOutbox::class)->run();
        $this->assertCount(1, $this->odoo->created('utm.source'));
        $this->assertSame('Consulta web: Necesito 20 termos grabados con el logo <b>de…', $this->odoo->created('crm.lead')[1]['name']);
    }

    public function test_the_partner_is_set_when_the_email_already_belongs_to_one_and_the_source_comes_from_the_panel(): void
    {
        $this->connect(['lead_source' => 'Search engine']);
        $this->submit(['email' => 'COMPRAS@delta.com.py']);

        app(OdooOutbox::class)->run();

        $lead = $this->odoo->created('crm.lead')[0];
        $this->assertSame([8, 1], [$lead['partner_id'], $lead['source_id']]);
        $this->assertSame([], $this->odoo->created('utm.source'));
    }

    public function test_the_form_is_answered_while_odoo_is_down_and_the_lead_goes_later(): void
    {
        $this->connect();
        $this->odoo->failWith(OdooErrorReason::Unreachable)->failWith(OdooErrorReason::Unreachable);

        $this->submit()->assertRedirect('/contacto#contact-form')->assertSessionHas('contact_form_sent');
        $this->assertSame(1, ContactSubmission::query()->count());

        $this->assertSame(['sent' => 0, 'retrying' => 1, 'failed' => 0], app(OdooOutbox::class)->run());
        $this->travel(2)->minutes();
        $this->assertSame(['sent' => 0, 'retrying' => 1, 'failed' => 0], app(OdooOutbox::class)->run());
        $this->travel(6)->minutes();
        $this->assertSame(['sent' => 1, 'retrying' => 0, 'failed' => 0], app(OdooOutbox::class)->run());
        $this->assertCount(1, $this->odoo->created('crm.lead'));
    }

    public function test_a_broken_queue_never_breaks_the_form(): void
    {
        $this->connect();
        // The outbox table cannot be written: the visitor still gets the success answer.
        Schema::drop('odoo_outbox');

        $this->submit()->assertRedirect('/contacto#contact-form')->assertSessionHas('contact_form_sent');
        $this->assertSame(1, ContactSubmission::query()->count());
    }

    public function test_a_lead_already_in_odoo_is_paired_not_created_again(): void
    {
        $this->connect();
        $this->submit();
        $submission = ContactSubmission::query()->sole();
        $existing = $this->odoo->create('crm.lead', ['name' => 'Consulta', 'email_from' => 'ana@example.com', 'description' => '<p>Hola '.OdooLeadSender::marker($submission->id).'</p>', 'active' => false]);
        // Another submission's mark must not match (#1 vs #12).
        $this->odoo->create('crm.lead', ['name' => 'Otra', 'email_from' => 'ana@example.com', 'description' => '<p>'.OdooLeadSender::marker($submission->id * 10 + 2).'</p>']);

        app(OdooOutbox::class)->run();

        $this->assertCount(2, $this->odoo->created('crm.lead'));
        $this->assertSame($existing, OdooOutboxEntry::query()->sole()->odoo_id);
    }

    public function test_only_the_chosen_forms_and_only_with_leads_on(): void
    {
        $this->submit();
        $this->assertSame(0, OdooOutboxEntry::query()->count(), 'connector not active');

        $this->connect(['leads_enabled' => false]);
        RateLimiter::clear('forms');
        $this->submit();
        $this->assertSame(0, OdooOutboxEntry::query()->count(), 'leads off');

        $this->connect(['lead_forms' => 'quote,newsletter']);
        RateLimiter::clear('forms');
        $this->submit();
        $this->assertSame(0, OdooOutboxEntry::query()->count(), 'contact is not one of the chosen forms');

        $this->connect(['lead_forms' => 'quote,contact']);
        RateLimiter::clear('forms');
        $this->submit();
        $this->assertSame(1, OdooOutboxEntry::query()->count());
    }

    public function test_honeypot_hits_are_never_queued(): void
    {
        $this->connect();

        $this->submit(['website' => 'http://spam.example'])->assertSessionHas('contact_form_sent');

        $this->assertSame(0, ContactSubmission::query()->count());
        $this->assertSame(0, OdooOutboxEntry::query()->count());
    }

    public function test_without_the_crm_app_it_fails_with_a_clear_reason_and_no_key(): void
    {
        $this->connect();
        $this->odoo->withModules(['base', 'product', 'sale', 'utm']);
        $this->submit();

        $this->assertSame(['sent' => 0, 'retrying' => 0, 'failed' => 1], app(OdooOutbox::class)->run());
        $entry = OdooOutboxEntry::query()->sole();
        $this->assertSame('missing_module', $entry->error_reason);
        $this->assertStringNotContainsString(self::API_KEY, (string) $entry->error_detail);
    }

    /** @param array<string, mixed> $overrides */
    private function submit(array $overrides = []): TestResponse
    {
        $this->travel(-10)->seconds();
        $token = app(FormToken::class)->issue($this->page->id, 'contact', 'es');
        $this->travelBack();

        return $this->from('/contacto')->post(route('forms.contact.store'), array_merge([
            'page_id' => $this->page->id,
            'name' => 'Ana Pérez',
            'email' => 'ana@example.com',
            'phone' => '0981 555 444',
            'subject' => 'Presupuesto para 20 termos',
            'message' => 'Necesito 20 termos grabados con el logo <b>de la empresa</b>.',
            'website' => '',
            '_form_token' => $token,
        ], $overrides));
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
                'leads_enabled' => true,
            ],
            'secrets' => [OdooConnector::SECRET_API_KEY => self::API_KEY],
            'bound_origin' => SiteUrl::origin(),
        ]);
    }
}
