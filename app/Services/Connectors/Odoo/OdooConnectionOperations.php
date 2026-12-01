<?php

namespace App\Services\Connectors\Odoo;

use App\Connectors\ConnectorRegistry;
use App\Connectors\Odoo\OdooCapabilities;
use App\Connectors\Odoo\OdooCapabilityProbe;
use App\Connectors\Odoo\OdooClientFactory;
use App\Connectors\Odoo\OdooConnector;
use App\Connectors\Odoo\OdooCredentials;
use App\Connectors\Odoo\OdooErrorReason;
use App\Connectors\Odoo\OdooException;
use App\Connectors\Odoo\OdooFeature;
use App\Connectors\Odoo\OdooLanguage;
use App\Connectors\Odoo\OdooTransport;
use App\Connectors\Odoo\Transport\OdooHttpTransport;
use App\Models\Connector;
use App\Models\Locale;
use App\Models\OdooSyncCursor;
use App\Models\Order;
use App\Models\User;
use App\Services\Connectors\ConnectorOperations;
use App\Services\Odoo\Catalog\OdooCatalogSync;
use App\Services\Odoo\Outbox\OdooOutbox;
use App\Support\SiteUrl;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Panel operations of the Odoo connector that the generic ConnectorOperations does not cover (plans: diseno-odoo.md
 * §7 and §9): the connection (URL, database, login, transport and the API key, a secret encrypted in
 * Connector::$secrets and bound to SiteUrl::origin(); never returned, shown, sent to MCP or logged), "Test connection"
 * (stores the OdooCapabilities found in the `connection` row of `odoo_sync_cursors`, without secrets), "Sync now" /
 * "Sync everything" requests for the catalog runs and "Retry failed" / "Retry" (one order) for the outbox. Administrators
 * only (`manage-connectors`). Ordinary settings (features and their options) go through
 * ConnectorOperations::updateSettings(). The panel and MCP (`connectors_update`, `odoo_*`) both use these operations.
 */
final class OdooConnectionOperations
{
    /** Settings of the connection form; changing one forgets the last test (it was about another Odoo). */
    public const CONNECTION_SETTINGS = ['url', 'database', 'login', 'transport', 'api_key_expires_on'];

    /** Odoo API keys are 40 hex characters; this only rejects what clearly is not one (spaces, a URL, a script). */
    public const API_KEY_PATTERN = '/^[\x21-\x7E]{16,255}$/';

    /** Days before `api_key_expires_on` the panel starts warning. */
    public const EXPIRY_WARNING_DAYS = 14;

    /**
     * Feature settings that hold an Odoo id, with the list of the last test they are picked from
     * (OdooCapabilityProbe::choices()). `product_filter_id` depends on `product_filter`: see choiceList().
     */
    public const CHOICE_SETTINGS = [
        'product_filter_id' => null,
        'pricelist_id' => 'pricelists',
        'warehouse_id' => 'warehouses',
        'shipping_product_id' => 'shipping_products',
        'orders_team_id' => 'teams',
        'leads_team_id' => 'teams',
    ];

    /** The list `product_filter_id` is picked from, by `product_filter`. */
    public const FILTER_CHOICES = ['category' => 'categories', 'tag' => 'tags'];

    public function __construct(
        private readonly ConnectorRegistry $registry,
        private readonly ConnectorOperations $operations,
        private readonly OdooClientFactory $factory,
        private readonly OdooCapabilityProbe $probe,
    ) {}

    /**
     * Save the connection settings and, when typed, a new API key (an empty key keeps the saved one). The URL is
     * reduced to its origin (`https://acme.odoo.com/odoo/sales` → `https://acme.odoo.com`).
     *
     * @param  array<string, mixed>  $input  url, database, login, transport, api_key_expires_on
     *
     * @throws AuthorizationException when the actor is not an administrator
     * @throws ValidationException on an invalid setting, a URL that is not https or a malformed API key
     */
    public function saveConnection(User $actor, array $input, #[SensitiveParameter] string $apiKey = '', ?string $expectedRevision = null): Connector
    {
        $this->authorize($actor);
        $settings = [];
        foreach (self::CONNECTION_SETTINGS as $name) {
            $settings[$name] = trim((string) ($input[$name] ?? ''));
        }
        $settings['url'] = $this->normalizeUrl($settings['url']);
        $settings['transport'] = $settings['transport'] === '' ? OdooTransport::Auto->value : $settings['transport'];
        $apiKey = trim($apiKey);
        if ($apiKey !== '' && preg_match(self::API_KEY_PATTERN, $apiKey) !== 1) {
            throw ValidationException::withMessages(['api_key' => __('odoo.error_api_key_format')]);
        }

        return DB::transaction(function () use ($actor, $settings, $apiKey, $expectedRevision) {
            $before = $this->registry->settings(OdooConnector::KEY);
            $connector = $this->operations->updateSettings($actor, OdooConnector::KEY, $settings, $expectedRevision);
            $changed = array_intersect_key($before, array_flip(['url', 'database', 'login', 'transport'])) !== array_intersect_key($connector->settings_json ?? [], array_flip(['url', 'database', 'login', 'transport']));
            $sameDatabase = array_intersect_key($before, array_flip(['url', 'database'])) === array_intersect_key($connector->settings_json ?? [], array_flip(['url', 'database']));
            if ($apiKey !== '') {
                $connector->secrets = [OdooConnector::SECRET_API_KEY => $apiKey];
                $connector->bound_origin = SiteUrl::origin();
                $connector->save();
                $changed = true;
            }
            if ($changed) {
                $this->forgetTest(keepChoices: $sameDatabase);
            }

            return $connector;
        });
    }

    /**
     * Remove the API key: nothing reaches Odoo any more and the card says "Not configured yet".
     *
     * @throws AuthorizationException when the actor is not an administrator
     */
    public function forgetApiKey(User $actor): void
    {
        $this->authorize($actor);
        DB::transaction(function () {
            $connector = Connector::query()->where('key', OdooConnector::KEY)->lockForUpdate()->first();
            if ($connector === null) {
                return;
            }
            $connector->secrets = null;
            $connector->bound_origin = null;
            $connector->save();
            $this->forgetTest();
        });
    }

    /** Whether an API key is saved and usable on this site; `unusable` when saved under another origin or APP_KEY. */
    public function apiKeyState(): string
    {
        $record = $this->registry->record(OdooConnector::KEY);

        return match (true) {
            $record?->secret(OdooConnector::SECRET_API_KEY) !== null => 'saved',
            (bool) $record?->secretsUnusable() => 'unusable',
            default => 'missing',
        };
    }

    /**
     * "Test connection" with the saved connection: version, transport (Auto falls back to XML-RPC when JSON-2 does
     * not answer), user, installed apps, denied features, warnings and the options of the feature settings. The
     * result (success or failure) is stored in the `connection` row and returned; it never throws for Odoo failures.
     *
     * @throws AuthorizationException when the actor is not an administrator
     */
    public function test(User $actor): OdooSyncCursor
    {
        $this->authorize($actor);
        $row = $this->connectionRow();
        $row->last_started_at = now();
        $credentials = $this->factory->storedCredentials();

        try {
            if ($credentials === null) {
                throw new OdooException(OdooErrorReason::NotConfigured);
            }
            $state = $this->probe($credentials);
        } catch (OdooException $exception) {
            $row->last_finished_at = now();
            $row->last_status = OdooSyncCursor::STATUS_FAILED;
            $row->consecutive_failures = (int) $row->consecutive_failures + 1;
            $row->last_errors = [['reason' => $exception->reason->value, 'detail' => $this->clean($exception->detail, $credentials)]];
            $row->save();

            return $row;
        }

        $row->state_json = $state;
        $row->last_finished_at = now();
        $row->last_success_at = now();
        $row->last_status = OdooSyncCursor::STATUS_OK;
        $row->consecutive_failures = 0;
        $row->last_errors = null;
        $row->save();

        return $row;
    }

    /** What the last successful test found; null while never tested (or the connection changed since). */
    public function capabilities(): ?OdooCapabilities
    {
        $row = OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->first();

        return OdooCapabilities::fromArray($row?->state_json);
    }

    /**
     * The options of the feature settings read by the last test (setting list => [Odoo id => label]); null while
     * never tested or since the connection changed. Read from the database only: nothing here calls Odoo.
     *
     * @return array<string, array<int, string>>|null
     */
    public function choices(): ?array
    {
        $state = OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->value('state_json');
        $choices = is_array($state) ? ($state['choices'] ?? null) : null;

        return is_array($choices) ? array_map(fn ($list): array => is_array($list) ? $list : [], $choices) : null;
    }

    /** The list of the last test $setting is picked from (null: not an id setting, or a catalog filter without one). */
    public static function choiceList(string $setting, ?string $productFilter): ?string
    {
        if ($setting === 'product_filter_id') {
            return self::FILTER_CHOICES[(string) $productFilter] ?? null;
        }

        return self::CHOICE_SETTINGS[$setting] ?? null;
    }

    /**
     * Whether a list of the last test may be missing options, so its setting takes any Odoo id typed by hand: empty
     * (the user cannot read that model) or cut at OdooCapabilityProbe::CHOICES_LIMIT (more records than are listed).
     *
     * @param  array<int, string>  $options
     */
    public static function openList(array $options): bool
    {
        return $options === [] || count($options) >= OdooCapabilityProbe::CHOICES_LIMIT;
    }

    /**
     * Every Odoo id in $settings must be one of the options of the last test, any positive id when that list is open
     * (openList()), or the value already saved (an option Odoo no longer lists is kept, never lost). An empty value
     * always passes. A list the last test did not read at all (never tested, or the feature's app is missing) takes
     * nothing new.
     *
     * @param  array<string, mixed>  $settings  the settings being saved
     * @param  array<string, mixed>  $current  the saved settings
     *
     * @throws ValidationException (the setting) with an id outside the list
     */
    public function checkChoices(array $settings, array $current): void
    {
        $choices = $this->choices() ?? [];
        $filter = (string) ($settings['product_filter'] ?? $current['product_filter'] ?? '');
        $errors = [];
        foreach (array_keys(self::CHOICE_SETTINGS) as $setting) {
            $value = $settings[$setting] ?? null;
            if (! array_key_exists($setting, $settings) || $value === null || $value === '') {
                continue;
            }
            if ((string) $value === (string) ($current[$setting] ?? '')) {
                continue;
            }
            $list = self::choiceList($setting, $filter);
            $options = $list !== null && is_array($choices[$list] ?? null) ? $choices[$list] : null;
            if ($options === null || preg_match('/^\d+$/', (string) $value) !== 1 || (int) $value < 1
                || (! array_key_exists((int) $value, $options) && ! self::openList($options))) {
                $errors[$setting] = __('odoo.error_choice_unknown');
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** The `connection` row (unsaved while never tested). */
    public function connectionRow(): OdooSyncCursor
    {
        return OdooSyncCursor::query()->firstOrNew(['stream' => OdooSyncCursor::STREAM_CONNECTION]);
    }

    /**
     * "Sync now" (OdooCatalogSync::requestNow(): the next scheduler minute runs the catalog) or, with $full, "Sync
     * everything" (OdooCatalogSync::requestFull(): every product read again, then the reconciliation that finds products
     * deleted or archived in Odoo). The same path as `odoo:sync-catalog --full`.
     *
     * @throws AuthorizationException when the actor is not an administrator
     */
    public function requestSync(User $actor, bool $full = false): void
    {
        $this->authorize($actor);
        // Resolved here, not in the constructor: building the sync builds the OdooClient (no call to Odoo is made).
        $sync = app(OdooCatalogSync::class);
        DB::transaction(fn () => $full ? $sync->requestFull() : $sync->requestNow());
    }

    /**
     * "Retry failed": every failed outbox row (orders and leads) goes back to the queue with its attempts reset
     * (OdooOutbox::retryFailed(), the same as `odoo:send-outbox --retry-failed`).
     *
     * @return int rows queued again
     *
     * @throws AuthorizationException when the actor is not an administrator
     */
    public function retryFailed(User $actor): int
    {
        $this->authorize($actor);

        return app(OdooOutbox::class)->retryFailed();
    }

    /**
     * "Retry" on one order whose sending to Odoo failed: back to the queue with its attempts reset; "Retry now" on one
     * waiting for its next attempt (Odoo is back): due at once, its attempts kept (OdooOutbox::retry()). The scheduler
     * sends it within a minute; nothing calls Odoo here. False when the order has nothing to retry.
     *
     * @throws AuthorizationException when the actor is not an administrator
     */
    public function retryOrder(User $actor, Order $order): bool
    {
        $this->authorize($actor);
        $outbox = app(OdooOutbox::class);
        $entry = $outbox->forOrder($order);

        return $entry !== null && $outbox->retry($entry);
    }

    /** Days until the API key expires as the administrator noted it; null without a date. Negative when expired. */
    public function daysUntilExpiry(): ?int
    {
        $date = (string) ($this->registry->settings(OdooConnector::KEY)['api_key_expires_on'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return null;
        }

        return (int) now()->startOfDay()->diffInDays(Carbon::createFromFormat('Y-m-d', $date)->startOfDay(), false);
    }

    /**
     * @return array<string, mixed> OdooCapabilities::toArray() plus `denied`, `warnings`, `choices`, `languages` (active
     *                              Odoo codes), `lang` (the one for the site's base language, OdooLanguage) and `fallback`
     *
     * @throws OdooException
     */
    private function probe(OdooCredentials $credentials): array
    {
        $setting = OdooTransport::tryFrom((string) ($this->registry->settings(OdooConnector::KEY)['transport'] ?? '')) ?? OdooTransport::Auto;
        [$client, $server, $transport] = $this->factory->detect($credentials, $setting);
        $fallback = false;
        try {
            $capabilities = $this->probe->probe($client, $transport, $server);
        } catch (OdooException $exception) {
            // JSON-2 can be turned off on a 19.0+ server: Auto then keeps using XML-RPC while it exists.
            if ($setting !== OdooTransport::Auto || $transport !== OdooTransport::Json2 || $exception->reason !== OdooErrorReason::NotOdoo) {
                throw $exception;
            }
            $client = $this->factory->client(OdooTransport::XmlRpc, $credentials);
            $capabilities = $this->probe->probe($client, OdooTransport::XmlRpc, $server);
            $fallback = true;
        }

        $languages = $this->probe->languages($client);
        $lang = OdooLanguage::pick(Locale::baseCode(), $languages);
        $warnings = $this->probe->warnings($client, $capabilities);
        if ($lang === null && $capabilities->supports(OdooFeature::Catalog)) {
            // The catalog would come in Odoo's source language (English): the owner activates the site's in Odoo.
            $warnings['language'] = (string) (Locale::catalog()[Locale::baseCode()] ?? Locale::baseCode());
        }

        return $capabilities->toArray() + [
            'denied' => $this->probe->deniedFeatures($client, $capabilities),
            'warnings' => $warnings,
            'choices' => $this->probe->choices($client, $capabilities),
            'languages' => $languages,
            'lang' => $lang,
            'fallback' => $fallback,
        ];
    }

    /**
     * Forget the last test: it described another Odoo, user or key. With $keepChoices (same address and database, only
     * the user, key or transport changed) what belongs to the database stays: the lists of the feature selects, so a
     * new key that fails the test does not empty them, and the active languages, so the catalog keeps reading in the
     * site's language (OdooLanguage::forSite()) instead of overwriting names in English after a key is renewed. The
     * next successful test replaces them.
     */
    private function forgetTest(bool $keepChoices = false): void
    {
        $row = OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->first();
        $kept = $keepChoices && is_array($row?->state_json) ? array_intersect_key($row->state_json, array_flip(['choices', 'languages', 'lang'])) : [];
        OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->update([
            'state_json' => $kept === [] ? null : json_encode($kept),
            'last_status' => null,
            'last_errors' => null,
            'consecutive_failures' => 0,
            'updated_at' => now(),
        ]);
    }

    /**
     * The origin of a pasted Odoo address, or '' when empty.
     *
     * @throws ValidationException (`url`) when it is not an http(s) address, or http outside development
     */
    private function normalizeUrl(string $url): string
    {
        if ($url === '') {
            return '';
        }
        if (! str_contains($url, '://')) {
            $url = 'https://'.$url;
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($parts === false || $host === '' || isset($parts['user']) || isset($parts['pass']) || ! in_array($scheme, ['http', 'https'], true)) {
            throw ValidationException::withMessages(['url' => __('odoo.error_url_invalid')]);
        }
        if ($scheme === 'http' && ! OdooHttpTransport::insecureAllowed()) {
            throw ValidationException::withMessages(['url' => __('odoo.error_url_https')]);
        }

        return $scheme.'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /** Odoo's detail without the API key (the client already removes it; a second pass costs nothing). */
    private function clean(string $detail, ?OdooCredentials $credentials): string
    {
        $key = $credentials?->apiKey() ?? '';

        return $key === '' ? $detail : str_replace($key, '[hidden]', $detail);
    }

    private function authorize(User $actor): void
    {
        Gate::forUser($actor)->authorize(ConnectorOperations::ABILITY);
    }
}
