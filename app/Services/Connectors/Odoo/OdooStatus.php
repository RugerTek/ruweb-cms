<?php

namespace App\Services\Connectors\Odoo;

use App\Connectors\ConnectorRegistry;
use App\Connectors\Odoo\OdooCapabilities;
use App\Connectors\Odoo\OdooConnector;
use App\Connectors\Odoo\OdooErrorReason;
use App\Connectors\Odoo\OdooFeature;
use App\Connectors\Odoo\OdooLanguage;
use App\Models\OdooLink;
use App\Models\OdooSyncCursor;
use App\Services\Odoo\Catalog\OdooCatalogSync;
use App\Services\Odoo\Outbox\OdooOutbox;

/**
 * One read-only picture of the Odoo connector for the card of the Connectors grid, the detail and the MCP tool
 * `odoo_status` (docs/operations/odoo.md): the last "Test connection" (version, transport, apps; when it failed, the
 * reason and when the last successful one was), each feature (switched
 * on, possible with the installed apps), the catalog run (the `templates` row of OdooCatalogSync: status, counts,
 * "Importing N of M", errors as texts, failures in a row), the outbox (OdooOutbox::counts()) and the days left on the API
 * key, and the links to Odoo ids with the last «Volver a emparejar» (`rematch`). Never calls Odoo and never contains
 * the API key, the URL with credentials nor raw Odoo answers.
 */
final class OdooStatus
{
    public function __construct(
        private readonly ConnectorRegistry $registry,
        private readonly OdooConnectionOperations $connection,
        private readonly OdooOutbox $outbox,
    ) {}

    /**
     * @return array{
     *     enabled: bool,
     *     connected: bool,
     *     tested_at: string|null,
     *     test: array{status: 'ok'|'failed'|null, reason: string|null, message: string|null, last_success_at: string|null},
     *     version: string|null,
     *     transport: string|null,
     *     modules: list<string>,
     *     language: string|null,
     *     features: array<string, array{enabled: bool, available: bool|null, missing_modules: list<string>}>,
     *     catalog: array{status: string|null, last_run_at: string|null, last_success_at: string|null, requested: bool, progress: array{done: int, total: int}|null, counts: array<string, int>, errors: list<string>, consecutive_failures: int, failing: bool},
     *     queue: array{pending: int, failed: int},
     *     api_key_saved: bool,
     *     api_key_expires_on: string|null,
     *     api_key_days_left: int|null,
     *     api_key_warning: 'expired'|'expiring'|null,
     *     rematch: array{links: int, last: array{at: string|null, reason: string, by: string|null, counts: array<string, int>}|null}
     * }
     */
    public function summary(): array
    {
        $settings = $this->registry->settings(OdooConnector::KEY);
        $connection = OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->first();
        $capabilities = OdooCapabilities::fromArray($connection?->state_json);
        $connected = $connection?->last_status === OdooSyncCursor::STATUS_OK && $capabilities !== null;
        $failed = $connection?->last_status === OdooSyncCursor::STATUS_FAILED;
        $reason = $failed ? (OdooErrorReason::tryFrom((string) ($connection->last_errors[0]['reason'] ?? '')) ?? OdooErrorReason::BadResponse) : null;
        $days = $this->connection->daysUntilExpiry();
        $expiresOn = (string) ($settings['api_key_expires_on'] ?? '');

        $features = [];
        foreach (OdooFeature::cases() as $feature) {
            $features[$feature->value] = [
                'enabled' => filter_var($settings[$feature->setting()] ?? false, FILTER_VALIDATE_BOOLEAN),
                'available' => $capabilities?->supports($feature),
                'missing_modules' => $capabilities?->missingFor($feature) ?? [],
            ];
        }

        return [
            'enabled' => (bool) $this->registry->record(OdooConnector::KEY)?->enabled,
            'connected' => $connected,
            'tested_at' => $connection?->last_finished_at?->toIso8601String(),
            'test' => [
                'status' => $failed ? 'failed' : ($connected ? 'ok' : null),
                'reason' => $reason?->value,
                'message' => $reason !== null ? __($reason->message()) : null,
                'last_success_at' => $connection?->last_success_at?->toIso8601String(),
            ],
            'version' => $capabilities?->server->version,
            'transport' => $capabilities?->transport->value,
            'modules' => $capabilities->installedModules ?? [],
            'language' => $capabilities !== null ? OdooLanguage::forSite() : null,
            'features' => $features,
            'catalog' => $this->catalog(),
            'queue' => $this->outbox->counts(),
            'api_key_saved' => $this->connection->apiKeyState() === 'saved',
            'api_key_expires_on' => $expiresOn !== '' ? $expiresOn : null,
            'api_key_days_left' => $days,
            'api_key_warning' => match (true) {
                $days === null => null,
                $days < 0 => 'expired',
                $days <= OdooConnectionOperations::EXPIRY_WARNING_DAYS => 'expiring',
                default => null,
            },
            'rematch' => ['links' => OdooLink::query()->count(), 'last' => $this->connection->lastRematch()],
        ];
    }

    /**
     * The catalog run as the `templates` row keeps it (OdooCatalogSync::finish()); `failing` once
     * `cms.odoo.failing_runs_before_alert` runs in a row could not reach Odoo.
     *
     * @return array{status: string|null, last_run_at: string|null, last_success_at: string|null, requested: bool, progress: array{done: int, total: int}|null, counts: array<string, int>, errors: list<string>, consecutive_failures: int, failing: bool}
     */
    public function catalog(): array
    {
        $row = OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_TEMPLATES)->first();
        $reconcile = OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_RECONCILE)->first();
        $state = (array) ($row?->state_json ?? []);
        $total = (int) ($state['total'] ?? 0);
        $done = min((int) ($state['done'] ?? 0), $total);
        $importing = in_array($row?->last_status, [OdooSyncCursor::STATUS_PARTIAL, OdooSyncCursor::STATUS_RUNNING], true);
        $failures = (int) ($row?->consecutive_failures ?? 0);

        return [
            'status' => $row?->last_status,
            'last_run_at' => $row?->last_finished_at?->toIso8601String(),
            'last_success_at' => $row?->last_success_at?->toIso8601String(),
            'requested' => $row?->requested_at !== null || $reconcile?->full_requested_at !== null,
            'progress' => $importing && $total > 0 ? ['done' => $done, 'total' => $total] : null,
            'counts' => array_map('intval', array_filter((array) ($row?->last_counts ?? []), 'is_numeric')),
            'errors' => array_values(array_map(
                fn (array $error) => OdooCatalogSync::errorMessage($error),
                array_filter((array) ($row?->last_errors ?? []), 'is_array'),
            )),
            'consecutive_failures' => $failures,
            'failing' => $failures >= max(1, (int) config('cms.odoo.failing_runs_before_alert', 5)),
        ];
    }
}
