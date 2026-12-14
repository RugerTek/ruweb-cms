<?php

namespace App\Services\Mail;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The site's outgoing email, as Admin > Email configures it (docs/operations/email.md). One place answers which
 * provider sends (`mail_provider`: Brevo with an API key, or any SMTP server), whether sending is on and complete,
 * which Laravel mailer to use, and the last delivery error. Every sender of the site (order and connector notices,
 * contact form, test email) asks here, and none of them may block a feature when email is off or fails: they log
 * and go on (Fabrizio's rule, «RuWeb hosteada/autohosteada y correo»).
 *
 * Where the configuration comes from (source()): `panel` when the provider chosen in Admin > Email is complete, else
 * `server` when the deployment's .env can send on its own (BREVO_API_KEY, or MAIL_MAILER smtp/sendmail/ses/… with
 * what it needs), else none. The panel always wins over .env; the switch `mail_enabled` gates both.
 *
 * Secrets (the Brevo key and the SMTP password) are `password` settings, stored encrypted, never returned to a form
 * or through MCP; summary() reports only whether they are set. Error messages are scrubbed of both before storing.
 */
final class MailSettings
{
    public const PROVIDER_BREVO = 'brevo';

    public const PROVIDER_SMTP = 'smtp';

    public const PROVIDERS = [self::PROVIDER_BREVO, self::PROVIDER_SMTP];

    /** Settings rows of Admin > Email: whoever saves one of them changes where the site's email goes. */
    public const SETTING_KEYS = ['mail_enabled', 'mail_provider', 'brevo_api_key', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password', 'mail_from_address', 'mail_from_name'];

    /** Write-only settings: never shown, and an empty value keeps the stored one. */
    public const SECRET_KEYS = ['brevo_api_key', 'smtp_password'];

    /** `tls` = STARTTLS required, `ssl` = implicit TLS (smtps, usually port 465), `none` = plain connection. */
    public const ENCRYPTIONS = ['tls', 'ssl', 'none'];

    /** Seconds an SMTP connection may wait, so a wrong host fails the test email instead of hanging the panel. */
    public const SMTP_TIMEOUT = 15;

    public const SOURCE_PANEL = 'panel';

    public const SOURCE_SERVER = 'server';

    /** .env mailers that do not deliver anything: they never count as «configured on the server». */
    private const NON_DELIVERING_MAILERS = ['', 'log', 'array'];

    /** Laravel's placeholder sender (config/mail.php): a site still using it has no real sender. */
    private const PLACEHOLDER_FROM = 'hello@example.com';

    /** Laravel's default APP_NAME, which MAIL_FROM_NAME falls back to: not a real sender name either. */
    private const PLACEHOLDER_FROM_NAME = 'Laravel';

    /**
     * The SMTP server config/mail.php fills in without MAIL_HOST/MAIL_PORT (also .env.example's values): nothing
     * listens there, so it never counts as «configured on the server». A local server on a real port does.
     */
    private const PLACEHOLDER_SMTP = ['127.0.0.1', 2525];

    /** Config key where apply() keeps the .env values it overwrites, so the screen can still describe them. */
    private const SERVER_SNAPSHOT = 'mail.ruweb_server';

    /** Config key where apply() keeps the .env `smtp` mailer whole (credentials included) before the panel's replaces it. */
    private const SERVER_SMTP = 'mail.ruweb_server_smtp';

    /** Prefix of the mailers alertMailer() registers from the .env values, apart from the ones the panel rewrites. */
    public const SERVER_MAILER_PREFIX = 'ruweb_server_';

    private const LAST_ERROR_KEY = 'mail:last_error';

    private const ERROR_MAX = 500;

    public function provider(): string
    {
        $provider = (string) Setting::get('mail_provider', self::PROVIDER_BREVO);

        return in_array($provider, self::PROVIDERS, true) ? $provider : self::PROVIDER_BREVO;
    }

    /** The «Activar envío de emails» switch. */
    public function enabled(): bool
    {
        return (bool) Setting::get('mail_enabled', false);
    }

    /** Email can connect: the provider chosen in the panel is complete, or the server's .env can send on its own. */
    public function configured(): bool
    {
        return $this->source() !== null;
    }

    /** The provider chosen in Admin > Email is complete with panel values: the Brevo key, or the SMTP host and port. */
    public function panelConfigured(): bool
    {
        return $this->provider() === self::PROVIDER_SMTP
            ? $this->smtpHost() !== '' && $this->smtpPort() > 0
            : trim((string) $this->setting('brevo_api_key')) !== '';
    }

    /** `panel`, `server` (.env) or null: where the email that goes out is configured. The panel wins. */
    public function source(): ?string
    {
        if ($this->panelConfigured()) {
            return self::SOURCE_PANEL;
        }

        return $this->server() !== null ? self::SOURCE_SERVER : null;
    }

    /**
     * What the deployment's .env sends with when the panel provider is incomplete, as mailer() resolves it: with Brevo
     * chosen (the default) BREVO_API_KEY comes first, otherwise MAIL_MAILER. Null when .env cannot deliver (log,
     * array, SMTP without a host or with Laravel's placeholder 127.0.0.1:2525, Brevo without a key, or a failover or
     * roundrobin mailer none of whose mailers can: Laravel's default failover is that placeholder SMTP, then the log).
     * Host and port only; never a user, password or key.
     *
     * @return array{mailer: string, host: string|null, port: int|null}|null
     */
    public function server(): ?array
    {
        $env = $this->serverConfig();
        if ($this->provider() === self::PROVIDER_BREVO && $env['brevo_key']) {
            return ['mailer' => self::PROVIDER_BREVO, 'host' => null, 'port' => null];
        }

        return $this->delivering($env['default'], $env);
    }

    /**
     * $mailer as server() reports it, or null when it cannot deliver. A failover or roundrobin mailer delivers when one
     * of its mailers does, and is reported as itself.
     *
     * @param  array{default: string, smtp_host: string, smtp_port: int|null, brevo_key: bool, from_address: string}  $env
     * @param  list<string>  $seen  mailers already resolved (a failover listing itself)
     * @return array{mailer: string, host: string|null, port: int|null}|null
     */
    private function delivering(string $mailer, array $env, array $seen = []): ?array
    {
        if (in_array($mailer, self::NON_DELIVERING_MAILERS, true) || in_array($mailer, $seen, true)
            || in_array(config("mail.mailers.$mailer.transport"), self::NON_DELIVERING_MAILERS, true)) {
            return null;
        }
        if ($mailer === self::PROVIDER_SMTP) {
            $placeholder = [$env['smtp_host'], $env['smtp_port']] === self::PLACEHOLDER_SMTP;

            return $env['smtp_host'] !== '' && ! $placeholder ? ['mailer' => $mailer, 'host' => $env['smtp_host'], 'port' => $env['smtp_port']] : null;
        }
        if ($mailer === self::PROVIDER_BREVO) {
            return $env['brevo_key'] ? ['mailer' => $mailer, 'host' => null, 'port' => null] : null;
        }
        if (in_array(config("mail.mailers.$mailer.transport"), ['failover', 'roundrobin'], true)) {
            foreach ((array) config("mail.mailers.$mailer.mailers", []) as $child) {
                if ($this->delivering((string) $child, $env, [...$seen, $mailer]) !== null) {
                    return ['mailer' => $mailer, 'host' => null, 'port' => null];
                }
            }

            return null;
        }

        return ['mailer' => $mailer, 'host' => null, 'port' => null];
    }

    /**
     * Laravel mailer for RügerTek's own alerts (the sensitive support actions, docs/operations/support-access.md#sensitive-actions):
     * always the deployment's .env, never Admin > Email, which a support operator can change to a server of their
     * own. RUWEB_SUPPORT_ALERT_MAILER names it; empty, MAIL_MAILER, then Brevo with BREVO_API_KEY. The `smtp` and
     * `brevo` mailers are registered again as `ruweb_server_*` with the .env values, since the panel rewrites them.
     * Null when .env cannot deliver (log, array, Laravel's placeholder SMTP 127.0.0.1:2525, Brevo without a key).
     */
    public function alertMailer(): ?string
    {
        $env = $this->serverConfig();
        $chosen = trim((string) config('cms.support_access.alert_mailer'));
        foreach ($chosen !== '' ? [$chosen] : [$env['default'], self::PROVIDER_BREVO] as $mailer) {
            if ($this->delivering($mailer, $env) !== null) {
                return $this->serverMailer($mailer);
            }
        }

        return null;
    }

    /** The .env sender (MAIL_FROM_ADDRESS) for alertMailer(), or null while it is empty or Laravel's placeholder. */
    public function serverFromAddress(): ?string
    {
        $address = trim((string) $this->serverConfig()['from_address']);

        return $address !== '' && strcasecmp($address, self::PLACEHOLDER_FROM) !== 0 ? $address : null;
    }

    /**
     * $mailer with the .env values only: a copy for the mailers the panel rewrites (also inside failover/roundrobin).
     * A failover or roundrobin copy keeps only the mailers that deliver: a `log` or `array` one (Laravel's default
     * failover ends in `log`) would take an alert the real server refused and count it as sent.
     *
     * @param  list<string>  $seen  mailers already copied (a failover listing itself)
     */
    private function serverMailer(string $mailer, array $seen = []): string
    {
        $name = self::SERVER_MAILER_PREFIX.$mailer;
        if ($mailer === self::PROVIDER_SMTP) {
            config(["mail.mailers.$name" => config(self::SERVER_SMTP) ?? config('mail.mailers.smtp')]);
        } elseif ($mailer === self::PROVIDER_BREVO) {
            // `server_only`: the transport takes BREVO_API_KEY, never the panel's key (BrevoMailServiceProvider).
            config(["mail.mailers.$name" => ['transport' => 'brevo', 'key' => config('mail.mailers.brevo.key'), 'server_only' => true]]);
        } elseif (in_array(config("mail.mailers.$mailer.transport"), ['failover', 'roundrobin'], true)) {
            $env = $this->serverConfig();
            $seen = [...$seen, $mailer];
            $children = [];
            foreach ((array) config("mail.mailers.$mailer.mailers", []) as $child) {
                if ($this->delivering((string) $child, $env, $seen) !== null) {
                    $children[] = $this->serverMailer((string) $child, $seen);
                }
            }
            config(["mail.mailers.$name" => ['mailers' => $children] + (array) config("mail.mailers.$mailer")]);
        } else {
            return $mailer;
        }
        Mail::purge($name);

        return $name;
    }

    /** Short, secret-free name of the .env mailer: «SMTP mail.example.com:587», «Brevo (BREVO_API_KEY)», «ses». */
    public function serverLabel(): ?string
    {
        $server = $this->server();

        return match ($server['mailer'] ?? null) {
            null => null,
            self::PROVIDER_SMTP => 'SMTP '.$server['host'].($server['port'] ? ':'.$server['port'] : ''),
            self::PROVIDER_BREVO => 'Brevo (BREVO_API_KEY)',
            default => $server['mailer'],
        };
    }

    /**
     * Sender of every email: the panel's, else MAIL_FROM_ADDRESS. Null while neither is set or .env still has
     * Laravel's placeholder.
     */
    public function fromAddress(): ?string
    {
        $address = trim((string) Setting::get('mail_from_address'));
        if ($address === '') {
            $address = trim((string) config(self::SERVER_SNAPSHOT.'.from_address', config('mail.from.address')));
        }

        return $address !== '' && strcasecmp($address, self::PLACEHOLDER_FROM) !== 0 ? $address : null;
    }

    /**
     * Sender name of every email: the panel's, else MAIL_FROM_NAME (which falls back to APP_NAME). Null while neither
     * is set or it is still Laravel's default «Laravel».
     */
    public function fromName(): ?string
    {
        $name = trim((string) Setting::get('mail_from_name'));
        if ($name === '') {
            $name = trim((string) config('mail.from.name'));
        }

        return $name !== '' && strcasecmp($name, self::PLACEHOLDER_FROM_NAME) !== 0 ? $name : null;
    }

    /** Email goes out: switched on and complete. When false, customers and administrators get no email at all. */
    public function active(): bool
    {
        return $this->enabled() && $this->configured();
    }

    /**
     * Laravel mailer every site email uses: `smtp` or `brevo` when the chosen provider is complete, otherwise the
     * deployment's default (MAIL_MAILER), so an .env-only setup keeps working.
     */
    public function mailer(): string
    {
        if ($this->provider() === self::PROVIDER_SMTP) {
            return $this->panelConfigured() ? self::PROVIDER_SMTP : (string) config('mail.default');
        }

        return $this->brevoKey() !== '' ? self::PROVIDER_BREVO : (string) config('mail.default');
    }

    /** Effective Brevo key: the panel setting, else BREVO_API_KEY (config mail.mailers.brevo.key). */
    public function brevoKey(): string
    {
        $key = trim((string) $this->setting('brevo_api_key'));

        return $key !== '' ? $key : trim((string) config('mail.mailers.brevo.key'));
    }

    /**
     * Point Laravel at the panel settings: the SMTP mailer from `smtp_*` when SMTP is chosen and complete, the default
     * mailer when sending is on, and the sender. Called on boot (App\Providers\BrevoMailServiceProvider) and again
     * before a test email, so a change saved in this request is used. A missing settings table keeps the .env values.
     */
    public function apply(): void
    {
        try {
            if (! Schema::hasTable('settings')) {
                return;
            }
            if (config(self::SERVER_SNAPSHOT) === null) {
                config([self::SERVER_SNAPSHOT => $this->serverConfig(), self::SERVER_SMTP => config('mail.mailers.smtp')]);
            }
            if ($this->provider() === self::PROVIDER_SMTP && $this->panelConfigured()) {
                config(['mail.mailers.smtp' => $this->smtpConfig()]);
                Mail::purge(self::PROVIDER_SMTP);
            }
            if ($this->active()) {
                config(['mail.default' => $this->mailer()]);
            }
            $fromAddress = trim((string) Setting::get('mail_from_address'));
            $fromName = trim((string) Setting::get('mail_from_name'));
            if ($fromAddress !== '') {
                config(['mail.from.address' => $fromAddress]);
            }
            if ($fromName !== '') {
                config(['mail.from.name' => $fromName]);
            }
        } catch (Throwable) {
            // Settings not migrated yet (installer, first deploy): keep the .env values.
        }
    }

    /**
     * Laravel's `smtp` mailer config from the panel. `tls` requires STARTTLS, `ssl` connects with TLS from the start,
     * `none` never upgrades the connection.
     *
     * @return array<string, mixed>
     */
    public function smtpConfig(): array
    {
        $encryption = $this->smtpEncryption();
        $username = trim((string) Setting::get('smtp_username'));
        $password = (string) $this->setting('smtp_password');

        return [
            'transport' => 'smtp',
            'scheme' => $encryption === 'ssl' ? 'smtps' : 'smtp',
            'host' => $this->smtpHost(),
            'port' => $this->smtpPort(),
            'username' => $username !== '' ? $username : null,
            'password' => $password !== '' ? $password : null,
            'timeout' => self::SMTP_TIMEOUT,
            'auto_tls' => $encryption === 'none' ? 'false' : 'true',
            'require_tls' => $encryption === 'tls' ? 'true' : 'false',
            'local_domain' => config('mail.mailers.smtp.local_domain'),
        ];
    }

    public function smtpHost(): string
    {
        return trim((string) Setting::get('smtp_host'));
    }

    public function smtpPort(): int
    {
        $port = (int) Setting::get('smtp_port');

        return $port >= 1 && $port <= 65535 ? $port : 0;
    }

    public function smtpEncryption(): string
    {
        $encryption = (string) Setting::get('smtp_encryption', 'tls');

        return in_array($encryption, self::ENCRYPTIONS, true) ? $encryption : 'tls';
    }

    /** Remember a delivery failure (test email, queued email, contact notification) without its secrets. */
    public function recordError(Throwable|string $error): void
    {
        $message = $this->scrub($error instanceof Throwable ? $error->getMessage() : $error);
        try {
            Cache::forever(self::LAST_ERROR_KEY, ['message' => $message, 'at' => now()->toIso8601String(), 'provider' => $this->provider()]);
        } catch (Throwable) {
            // The cache store is down too: the failure is already in the log.
        }
    }

    /** An email went out: the last error no longer describes the current state. */
    public function clearError(): void
    {
        try {
            Cache::forget(self::LAST_ERROR_KEY);
        } catch (Throwable) {
            // Nothing to clear when the cache store is unavailable.
        }
    }

    /** @return array{message: string, at: string, provider: string}|null */
    public function lastError(): ?array
    {
        try {
            $error = Cache::get(self::LAST_ERROR_KEY);
        } catch (Throwable) {
            return null;
        }

        return is_array($error) && isset($error['message'], $error['at']) ? $error + ['provider' => $this->provider()] : null;
    }

    /**
     * Remove the configured secrets from a message (some servers echo credentials back) and shorten it: the panel's
     * SMTP password and Brevo key, BREVO_API_KEY, MAIL_PASSWORD and the user and password inside MAIL_URL (as written
     * and decoded). The .env ones count even when the panel's replace them: RügerTek's alerts still use them.
     */
    public function scrub(string $message): string
    {
        foreach ($this->secrets() as $secret) {
            if (strlen($secret) >= 4) {
                $message = str_replace($secret, '[oculto]', $message);
            }
        }

        return mb_substr(trim($message), 0, self::ERROR_MAX);
    }

    /**
     * Every mail secret a delivery error could echo, longest first (so a password inside the URL is hidden whole).
     *
     * @return list<string>
     */
    private function secrets(): array
    {
        // BREVO_API_KEY apart from brevoKey(), which is the panel's key when it has one; the .env `smtp` mailer apart
        // from the one in use, which apply() replaces with the panel's (alertMailer() sends with both .env ones).
        $secrets = [(string) $this->setting('smtp_password'), $this->brevoKey(), (string) config('mail.mailers.brevo.key')];
        foreach (['mail.mailers.smtp', self::SERVER_SMTP] as $smtp) {
            $secrets[] = (string) config("$smtp.password");
            $url = (string) config("$smtp.url");
            $parts = $url !== '' ? parse_url($url) : false;
            if (is_array($parts)) {
                foreach (['user', 'pass'] as $part) {
                    $value = (string) ($parts[$part] ?? '');
                    array_push($secrets, $value, rawurldecode($value));
                }
                if (isset($parts['user']) || isset($parts['pass'])) {
                    $secrets[] = $url;
                }
            }
        }
        $secrets = array_values(array_unique(array_filter($secrets, fn (string $secret): bool => $secret !== '')));
        usort($secrets, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $secrets;
    }

    /**
     * Email state for MCP (cms_capabilities.mail) and the panel: provider, switches and the last error, never a
     * secret (only whether the Brevo key and the SMTP password are set).
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return [
            'provider' => $this->provider(),
            'enabled' => $this->enabled(),
            'configured' => $this->configured(),
            'active' => $this->active(),
            'source' => $this->source(),
            'panel_configured' => $this->panelConfigured(),
            'server' => $this->server() === null ? null : $this->server() + ['label' => $this->serverLabel()],
            'from_address' => $this->fromAddress(),
            'brevo' => ['key_configured' => $this->brevoKey() !== ''],
            'smtp' => [
                'host' => $this->smtpHost() ?: null,
                'port' => $this->smtpPort() ?: null,
                'encryption' => $this->smtpEncryption(),
                'username_configured' => trim((string) Setting::get('smtp_username')) !== '',
                'password_configured' => (string) $this->setting('smtp_password') !== '',
            ],
            'last_error' => $this->lastError(),
            'guide' => 'docs/operations/email.md',
        ];
    }

    /**
     * The .env mail values, as they were before apply() wrote the panel's over them (non-secret, except whether
     * BREVO_API_KEY is set).
     *
     * @return array{default: string, smtp_host: string, smtp_port: int|null, brevo_key: bool, from_address: string}
     */
    private function serverConfig(): array
    {
        $snapshot = config(self::SERVER_SNAPSHOT);
        if (is_array($snapshot)) {
            return $snapshot;
        }
        $url = (string) config('mail.mailers.smtp.url');
        $host = trim((string) ($url !== '' ? parse_url($url, PHP_URL_HOST) : config('mail.mailers.smtp.host')));
        $port = (int) ($url !== '' ? parse_url($url, PHP_URL_PORT) : config('mail.mailers.smtp.port'));

        return [
            'default' => (string) config('mail.default'),
            'smtp_host' => $host,
            'smtp_port' => $port >= 1 && $port <= 65535 ? $port : null,
            'brevo_key' => trim((string) config('mail.mailers.brevo.key')) !== '',
            'from_address' => trim((string) config('mail.from.address')),
        ];
    }

    /** A setting that may not exist yet (sites migrated before it) or whose encrypted value cannot be read. */
    private function setting(string $key): mixed
    {
        try {
            return Setting::get($key);
        } catch (Throwable) {
            return null;
        }
    }
}
