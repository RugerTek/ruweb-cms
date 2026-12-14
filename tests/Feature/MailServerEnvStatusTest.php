<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\Mail\MailSettings;
use App\Support\SettingDefaults;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Admin > Email shows where the email that goes out is configured (docs/operations/email.md#where-it-is-configured):
 * only the server's .env, only the panel, both (the panel wins) or neither, without showing a secret, and the test
 * email works with an .env-only setup.
 */
class MailServerEnvStatusTest extends TestCase
{
    use RefreshDatabase;

    private const ENV_PASSWORD = 'env-smtp-secreto-987';

    private const ENV_BREVO_KEY = 'xkeysib-env-secreto-654';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (SettingDefaults::all() as $setting) {
            Setting::updateOrCreate(['key' => $setting['key']], $setting);
        }
        Setting::clearCache();
        config(['mail.default' => 'log', 'mail.mailers.brevo.key' => '', 'mail.mailers.smtp.url' => null]);
        $this->admin = User::factory()->create(['role' => 'admin', 'email' => 'admin@example.com']);
    }

    /** What a deployment with MAIL_MAILER=smtp and its MAIL_* values in .env looks like. */
    private function envSmtp(string $host = 'smtp.servidor.test'): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => $host,
            'mail.mailers.smtp.port' => 587,
            'mail.mailers.smtp.username' => 'env-usuario@servidor.test',
            'mail.mailers.smtp.password' => self::ENV_PASSWORD,
            'mail.from.address' => 'ventas@servidor.test',
        ]);
    }

    /** @param  array<string, string>  $settings */
    private function save(array $settings): void
    {
        $this->actingAs($this->admin)->put(route('admin.email.update'), ['settings' => $settings])->assertSessionHasNoErrors();
        Setting::clearCache();
    }

    public function test_only_env_smtp_shows_the_server_setup_and_sends_the_test_email(): void
    {
        $this->envSmtp();
        $mail = app(MailSettings::class);

        // Switch off: configured on the server, but nothing goes out (every sender checks the switch).
        $this->assertSame(MailSettings::SOURCE_SERVER, $mail->source());
        $this->assertTrue($mail->configured());
        $this->assertFalse($mail->active());
        $this->actingAs($this->admin)->get(route('admin.email.index'))->assertOk()
            ->assertSee('data-mail-source="server"', false)
            ->assertSee('data-mail-status="disabled"', false)
            ->assertSee(__('admin.email_status_server_off', ['server' => 'SMTP smtp.servidor.test:587']))
            ->assertDontSee(self::ENV_PASSWORD)
            ->assertDontSee('env-usuario@servidor.test');

        $this->save(['mail_enabled' => '1']);
        $this->assertTrue($mail->active());
        $this->assertSame('smtp', $mail->mailer());
        $this->actingAs($this->admin)->get(route('admin.email.index'))->assertOk()
            ->assertSee('data-mail-status="active"', false)
            ->assertSee(__('admin.email_status_active_server', ['server' => 'SMTP smtp.servidor.test:587']))
            ->assertSee(__('admin.email_status_server_fallback'))
            ->assertDontSee(self::ENV_PASSWORD);

        Mail::fake();
        $this->actingAs($this->admin)->post(route('admin.email.test'), ['test_email' => 'yo@example.com'])
            ->assertSessionHas('success', __('admin.email_test_success', ['email' => 'yo@example.com']));
        $this->assertSame('smtp.servidor.test', config('mail.mailers.smtp.host'), 'The .env SMTP server is left as it is.');

        $summary = $mail->summary();
        $this->assertSame(['mailer' => 'smtp', 'host' => 'smtp.servidor.test', 'port' => 587, 'label' => 'SMTP smtp.servidor.test:587'], $summary['server']);
        $this->assertFalse($summary['panel_configured']);
        $this->assertSame('ventas@servidor.test', $summary['from_address']);
        $this->assertStringNotContainsString(self::ENV_PASSWORD, json_encode($summary, JSON_THROW_ON_ERROR));
    }

    public function test_only_env_brevo_key_shows_brevo_on_the_server_without_the_key(): void
    {
        config(['mail.mailers.brevo.key' => self::ENV_BREVO_KEY]);
        $this->save(['mail_enabled' => '1']);
        $mail = app(MailSettings::class);

        $this->assertSame(MailSettings::SOURCE_SERVER, $mail->source());
        $this->assertSame('brevo', $mail->mailer());
        $this->actingAs($this->admin)->get(route('admin.email.index'))->assertOk()
            ->assertSee('data-mail-source="server"', false)
            ->assertSee(__('admin.email_status_active_server', ['server' => 'Brevo (BREVO_API_KEY)']))
            ->assertDontSee(self::ENV_BREVO_KEY);
        $this->assertStringNotContainsString(self::ENV_BREVO_KEY, json_encode($mail->summary(), JSON_THROW_ON_ERROR));
    }

    public function test_only_the_panel_shows_the_panel_provider_and_no_server_note(): void
    {
        $this->save(['mail_enabled' => '1', 'mail_provider' => 'smtp', 'smtp_host' => 'smtp.panel.test', 'smtp_port' => '587']);
        $mail = app(MailSettings::class);

        $this->assertSame(MailSettings::SOURCE_PANEL, $mail->source());
        $this->assertNull($mail->server());
        $this->actingAs($this->admin)->get(route('admin.email.index'))->assertOk()
            ->assertSee('data-mail-source="panel"', false)
            ->assertSee(__('admin.email_status_active', ['provider' => __('admin.email_provider_smtp')]))
            ->assertDontSee('data-mail-server-overridden', false);
    }

    public function test_with_both_the_panel_wins_and_the_screen_says_so(): void
    {
        $this->envSmtp('smtp.servidor.test');
        $this->save(['mail_enabled' => '1', 'mail_provider' => 'smtp', 'smtp_host' => 'smtp.panel.test', 'smtp_port' => '2525', 'smtp_password' => 'panel-secreto']);
        $mail = app(MailSettings::class);

        $this->assertSame(MailSettings::SOURCE_PANEL, $mail->source());
        $this->assertSame('smtp', $mail->mailer());

        // The test email rebuilds the smtp mailer from the panel; the screen still describes the .env server.
        Mail::fake();
        $this->actingAs($this->admin)->post(route('admin.email.test'), ['test_email' => 'yo@example.com'])->assertSessionHas('success');
        $this->assertSame('smtp.panel.test', config('mail.mailers.smtp.host'));
        $this->actingAs($this->admin)->get(route('admin.email.index'))->assertOk()
            ->assertSee('data-mail-source="panel"', false)
            ->assertSee(__('admin.email_status_active', ['provider' => __('admin.email_provider_smtp')]))
            ->assertSee(__('admin.email_status_server_overridden', ['server' => 'SMTP smtp.servidor.test:587']))
            ->assertDontSee(self::ENV_PASSWORD)
            ->assertDontSee('panel-secreto');

        // A Brevo key in the panel also beats an .env SMTP server.
        $this->save(['mail_provider' => 'brevo', 'brevo_api_key' => 'xkeysib-panel']);
        $this->assertSame(MailSettings::SOURCE_PANEL, $mail->source());
        $this->assertSame('brevo', $mail->mailer());
    }

    public function test_with_neither_the_screen_stays_off_and_the_test_email_is_refused(): void
    {
        $this->save(['mail_enabled' => '1']);
        $mail = app(MailSettings::class);

        $this->assertNull($mail->source());
        $this->assertNull($mail->server(), 'MAIL_MAILER=log delivers nothing.');
        $this->assertFalse($mail->active());
        $this->actingAs($this->admin)->get(route('admin.email.index'))->assertOk()
            ->assertSee('data-mail-source="none"', false)
            ->assertSee('data-mail-status="incomplete"', false);
        $this->actingAs($this->admin)->post(route('admin.email.test'), ['test_email' => 'yo@example.com'])
            ->assertSessionHas('error', __('admin.email_test_no_key'));

        // SMTP in .env without a host is not a setup either.
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '']);
        $this->assertNull($mail->source());
    }

    public function test_the_console_test_email_names_the_env_server(): void
    {
        $this->envSmtp();
        Mail::fake();

        $this->artisan('mail:test', ['email' => 'yo@example.com'])
            ->expectsOutputToContain('SMTP smtp.servidor.test:587 (.env)')
            ->assertSuccessful();
    }

    public function test_the_dashboard_task_counts_an_env_setup_with_a_real_sender(): void
    {
        $this->envSmtp();
        $this->save(['mail_enabled' => '1']);
        $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()
            ->assertDontSee(__('admin.dashboard_task_email_description'));

        // Laravel's placeholder sender is not a real one.
        config(['mail.from.address' => 'hello@example.com']);
        $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSee(__('admin.dashboard_task_email_description'));
    }

    public function test_env_smtp_with_laravels_placeholder_host_is_not_a_setup(): void
    {
        // MAIL_MAILER=smtp without MAIL_HOST: config/mail.php fills in 127.0.0.1:2525 (also .env.example's values).
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 2525, 'mail.ruweb_server' => null]);
        $mail = app(MailSettings::class);
        $this->assertNull($mail->server(), 'nothing listens there: every email would fail');
        $this->assertNull($mail->source());

        // A mail server on the same machine on a real port is a setup.
        config(['mail.mailers.smtp.port' => 25]);
        $this->assertSame(['mailer' => 'smtp', 'host' => '127.0.0.1', 'port' => 25], $mail->server());
    }

    public function test_env_failover_counts_only_when_one_of_its_mailers_delivers(): void
    {
        // MAIL_MAILER=failover with Laravel's default chain: the placeholder SMTP, then the log. Every email ends in the log.
        config(['mail.default' => 'failover', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 2525, 'mail.ruweb_server' => null]);
        $mail = app(MailSettings::class);
        $this->assertNull($mail->server(), 'a failover that can only reach the log sends nothing');
        $this->assertNull($mail->source());

        // With a real SMTP server first in the chain it is a setup, named as the failover mailer.
        config(['mail.mailers.smtp.host' => 'smtp.servidor.test', 'mail.mailers.smtp.port' => 587]);
        $this->assertSame(['mailer' => 'failover', 'host' => null, 'port' => null], $mail->server());

        // A chain that lists itself never loops.
        config(['mail.mailers.failover.mailers' => ['failover', 'log']]);
        $this->assertNull($mail->server());
    }

    public function test_errors_never_show_the_env_smtp_password_nor_the_credentials_of_mail_url(): void
    {
        $this->envSmtp();
        $mail = app(MailSettings::class);
        $scrubbed = $mail->scrub('535 Authentication failed for env-usuario@servidor.test with '.self::ENV_PASSWORD);
        $this->assertStringNotContainsString(self::ENV_PASSWORD, $scrubbed);

        config(['mail.mailers.smtp.url' => 'smtp://usuario-url:clave%2Burl-secreta@smtp.servidor.test:587']);
        $scrubbed = $mail->scrub('Connection could not be established with smtp://usuario-url:clave%2Burl-secreta@smtp.servidor.test:587 (clave+url-secreta)');
        $this->assertStringNotContainsString('clave%2Burl-secreta', $scrubbed);
        $this->assertStringNotContainsString('clave+url-secreta', $scrubbed);
        $this->assertStringNotContainsString('usuario-url:', $scrubbed);

        $mail->recordError(new \RuntimeException('Failed with '.self::ENV_PASSWORD));
        $this->assertStringNotContainsString(self::ENV_PASSWORD, $mail->lastError()['message']);
    }

    public function test_the_dashboard_task_does_not_take_laravels_placeholder_sender_name(): void
    {
        $this->envSmtp();
        $this->save(['mail_enabled' => '1', 'mail_from_name' => '']);

        // APP_NAME left as Laravel's default: MAIL_FROM_NAME falls back to it, and every email would say «Laravel».
        config(['mail.from.name' => 'Laravel']);
        $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSee(__('admin.dashboard_task_email_description'));

        config(['mail.from.name' => 'Tienda Guaraní']);
        $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()
            ->assertDontSee(__('admin.dashboard_task_email_description'));
    }
}
