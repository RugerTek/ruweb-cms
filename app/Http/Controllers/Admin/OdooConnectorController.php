<?php

namespace App\Http\Controllers\Admin;

use App\Connectors\ConnectorRegistry;
use App\Connectors\Odoo\OdooCapabilities;
use App\Connectors\Odoo\OdooConnector;
use App\Connectors\Odoo\OdooErrorReason;
use App\Connectors\Odoo\OdooFeature;
use App\Connectors\Odoo\OdooLanguage;
use App\Connectors\Odoo\OdooTransport;
use App\Exceptions\RevisionConflict;
use App\Http\Controllers\Controller;
use App\Models\Connector;
use App\Models\OdooSyncCursor;
use App\Services\Connectors\ConnectorOperations;
use App\Services\Connectors\Odoo\OdooConnectionOperations;
use App\Services\Connectors\Odoo\OdooStatus;
use App\Support\ShopModule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Admin > Connectors > Odoo (plans: diseno-odoo.md §7): connection with the API key (only ever shown as "saved"),
 * "Test connection" and its result, the three features with their options, and the state of the sync runs and the
 * outbox. ConnectorController::show() hands the card over to show(); the writes live in routes/connectors-admin-odoo.php
 * (`role:admin`). Never prints the API key, a URL with credentials nor raw Odoo answers.
 */
class OdooConnectorController extends Controller
{
    /** Feature settings the features form saves (booleans are read with Request::boolean()). */
    public const FEATURE_SETTINGS = [
        'catalog_enabled', 'product_filter', 'product_filter_id', 'product_owner', 'price_source', 'pricelist_id', 'warehouse_id',
        'sync_every_minutes', 'publish_on_import', 'orders_enabled', 'order_trigger', 'confirm_orders', 'shipping_product_id',
        'orders_team_id', 'leads_enabled', 'lead_forms', 'lead_source', 'leads_team_id',
    ];

    public const BOOLEAN_SETTINGS = ['catalog_enabled', 'publish_on_import', 'orders_enabled', 'confirm_orders', 'leads_enabled'];

    public function __construct(
        private readonly ConnectorRegistry $registry,
        private readonly ConnectorOperations $operations,
        private readonly OdooConnectionOperations $connection,
    ) {}

    /**
     * The detail, with the card built by ConnectorController::card().
     *
     * @param  array<string, mixed>  $card
     */
    public function show(array $card): View
    {
        $record = $card['record'];
        $row = OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->first();
        $capabilities = OdooCapabilities::fromArray($row?->state_json);
        $lastError = $row?->last_status === OdooSyncCursor::STATUS_FAILED ? ($row->last_errors[0] ?? null) : null;
        $reason = is_array($lastError) ? OdooErrorReason::tryFrom((string) ($lastError['reason'] ?? '')) : null;

        return view('admin.connectors.odoo', $card + [
            'settings' => $this->registry->settings(OdooConnector::KEY),
            'revision' => $this->operations->revision($record ?? new Connector(['key' => OdooConnector::KEY, 'enabled' => false])),
            'apiKeyState' => $this->connection->apiKeyState(),
            'expiresInDays' => $this->connection->daysUntilExpiry(),
            'transports' => array_column(OdooTransport::cases(), 'value'),
            'test' => [
                'tested' => $row?->last_status !== null,
                'ok' => $row?->last_status === OdooSyncCursor::STATUS_OK && $capabilities !== null,
                'at' => $row?->last_finished_at,
                'last_success_at' => $row?->last_success_at,
                'reason' => $reason,
                'detail' => is_array($lastError) ? (string) ($lastError['detail'] ?? '') : '',
                'capabilities' => $capabilities,
                'denied' => (array) ($row?->state_json['denied'] ?? []),
                'warnings' => (array) ($row?->state_json['warnings'] ?? []),
                'fallback' => (bool) ($row?->state_json['fallback'] ?? false),
                'lang' => OdooLanguage::forSite(),
            ],
            'choices' => $this->connection->choices(),
            'siteForms' => array_keys((array) config('cms.forms', [])),
            'features' => OdooFeature::cases(),
            'shopCatalog' => app(ShopModule::class)->catalog(),
            'shopCheckout' => app(ShopModule::class)->checkout(),
            'odooStatus' => app(OdooStatus::class)->summary(),
            'rematch' => [
                'paired' => $this->connection->hasOdooIds(),
                'counts' => $this->connection->rematchCounts(),
                'last' => $this->connection->lastRematch(),
            ],
        ]);
    }

    /**
     * Connection form: URL, database, login, transport, key expiry date and, when typed, a new API key. Another Odoo
     * database with paired records needs the `rematch` choice: `rematch` (forget the previous Odoo's ids and pair
     * again) or `keep` (a copy of the same database, or a new address of the same Odoo).
     */
    public function updateConnection(Request $request): RedirectResponse
    {
        $revision = $request->filled('expected_revision') ? (string) $request->input('expected_revision') : null;
        $rematch = match ($request->input('rematch')) {
            'rematch' => true,
            'keep' => false,
            default => null,
        };
        $input = $request->only(OdooConnectionOperations::CONNECTION_SETTINGS);
        try {
            $rematched = $rematch === true && $this->connection->changesDatabase($input) && $this->connection->hasOdooIds();
            $this->connection->saveConnection($request->user(), $input, (string) $request->input('api_key', ''), $revision, $rematch);
            if ($request->boolean('forget_api_key') && trim((string) $request->input('api_key', '')) === '') {
                $this->connection->forgetApiKey($request->user());
            }
        } catch (RevisionConflict) {
            return back()->withInput($request->except('api_key'))->withErrors(['expected_revision' => __('connectors.revision_conflict')]);
        } catch (ValidationException $exception) {
            return back()->withInput($request->except('api_key'))->withErrors($exception->errors());
        }

        if ($request->boolean('then_test')) {
            // The reminder of the rematch travels with the test's answer, ok or not.
            return $this->testAndRedirect($request, $rematched ? __('odoo.rematch_done_tested') : null);
        }

        return $this->detail()->with('success', __($rematched ? 'odoo.rematch_done_connection' : 'odoo.connection_saved'));
    }

    /** "Test connection" with the saved connection. */
    public function test(Request $request): RedirectResponse
    {
        return $this->testAndRedirect($request);
    }

    /** Features form: the three switches and their options. "Odoo decides" must be confirmed when chosen. */
    public function updateFeatures(Request $request): RedirectResponse
    {
        $settings = $request->only(self::FEATURE_SETTINGS);
        foreach (self::BOOLEAN_SETTINGS as $name) {
            $settings[$name] = $request->boolean($name);
        }
        // The category and the tag have a select each (the browser shows the one of the chosen filter): only the one of
        // the filter is saved; with «published» or «all» the saved id stays as it was.
        unset($settings['product_filter_id']);
        $filterList = OdooConnectionOperations::choiceList('product_filter_id', (string) $request->input('product_filter'));
        if ($filterList !== null) {
            $field = 'product_filter_'.($filterList === 'tags' ? 'tag' : 'category').'_id';
            if ($request->has($field)) {
                $settings['product_filter_id'] = $request->input($field);
            } elseif ($request->has('product_filter_id')) {
                $settings['product_filter_id'] = $request->input('product_filter_id');
            }
        }
        // A select left disabled (never tested) is not sent: the saved id stays.
        foreach (array_keys(OdooConnectionOperations::CHOICE_SETTINGS) as $name) {
            if (! array_key_exists($name, $settings)) {
                continue;
            }
            $value = $settings[$name];
            $settings[$name] = $value === null || $value === '' ? null : (is_string($value) && ctype_digit($value) ? (int) $value : $value);
        }
        $settings['lead_source'] = trim((string) ($settings['lead_source'] ?? ''));
        $current = $this->registry->settings(OdooConnector::KEY);
        try {
            if ($request->has('lead_forms') || $request->has('lead_forms_all')) {
                $settings['lead_forms'] = $this->leadForms($request, (string) ($current['lead_forms'] ?? 'all'));
            }
            $this->connection->checkChoices($settings, $current);
        } catch (ValidationException $exception) {
            return back()->withInput()->withErrors($exception->errors());
        }
        if (($settings['product_owner'] ?? null) === 'odoo' && ($current['product_owner'] ?? null) !== 'odoo' && ! $request->boolean('confirm_odoo_owner')) {
            return back()->withInput()->withErrors(['product_owner' => __('odoo.owner_confirm_required')]);
        }
        $revision = $request->filled('expected_revision') ? (string) $request->input('expected_revision') : null;

        try {
            $this->operations->updateSettings($request->user(), OdooConnector::KEY, $settings, $revision);
        } catch (RevisionConflict) {
            return back()->withInput()->withErrors(['expected_revision' => __('connectors.revision_conflict')]);
        } catch (ValidationException $exception) {
            return back()->withInput()->withErrors($exception->errors());
        }

        return $this->detail()->with('success', __('odoo.features_saved'));
    }

    /** "Sync now" (`full` = "Sync everything"). */
    public function sync(Request $request): RedirectResponse
    {
        $full = $request->boolean('full');
        $this->connection->requestSync($request->user(), $full);

        return $this->detail('odoo-state')->with('success', __($full ? 'odoo.sync_full_requested' : 'odoo.sync_requested'));
    }

    /** "Retry failed" of the outbox. */
    public function retry(Request $request): RedirectResponse
    {
        $count = $this->connection->retryFailed($request->user());

        return $this->detail('odoo-state')->with('success', trans_choice('odoo.retry_queued', $count, ['count' => $count]));
    }

    /**
     * «Volver a emparejar» (confirmed in the browser): forget the previous Odoo's ids and read the catalog again. Its
     * error goes under `rematch_action`, shown next to the button only (`rematch` belongs to the connection form).
     */
    public function rematch(Request $request): RedirectResponse
    {
        try {
            $this->connection->rematch($request->user());
        } catch (ValidationException $exception) {
            return $this->detail('odoo-state')->withErrors(['rematch_action' => $exception->errors()['rematch'] ?? array_merge(...array_values($exception->errors()))]);
        }

        return $this->detail('odoo-state')->with('success', __('odoo.rematch_done'));
    }

    /**
     * `lead_forms` in the format OdooOutbox reads: `all` («Todos los formularios») or the ticked `cms.forms` keys
     * separated by commas. A key no longer in `cms.forms` but already saved may stay ticked. A plain string (`all`,
     * `contact,quote`) is passed on as it came, for the setting's own rule.
     *
     * @throws ValidationException (`lead_forms`) with nothing ticked or a form the site does not have
     */
    private function leadForms(Request $request, string $saved): string
    {
        if ($request->boolean('lead_forms_all')) {
            return 'all';
        }
        $input = $request->input('lead_forms');
        if (is_string($input)) {
            return trim($input);
        }
        $ticked = array_values(array_unique(array_map('strval', array_filter((array) $input, 'is_scalar'))));
        $known = array_merge(array_keys((array) config('cms.forms', [])), $saved === 'all' ? [] : array_map('trim', explode(',', $saved)));
        if ($ticked === []) {
            throw ValidationException::withMessages(['lead_forms' => __('odoo.error_lead_forms_empty')]);
        }
        if (array_diff($ticked, $known) !== []) {
            throw ValidationException::withMessages(['lead_forms' => __('odoo.error_lead_forms_unknown')]);
        }

        return implode(',', $ticked);
    }

    /** @param  string|null  $notice  what the save before the test did and the admin must still read (a rematch) */
    private function testAndRedirect(Request $request, ?string $notice = null): RedirectResponse
    {
        $row = $this->connection->test($request->user());
        $redirect = $this->detail('odoo-test');

        if ($row->last_status === OdooSyncCursor::STATUS_OK) {
            return $redirect->with('success', trim(__('odoo.test_ok').' '.$notice));
        }
        $redirect->withErrors(['odoo_test' => __('odoo.test_failed')]);

        return $notice === null ? $redirect : $redirect->with('success', $notice);
    }

    private function detail(?string $fragment = null): RedirectResponse
    {
        $redirect = redirect()->route('admin.connectors.show', ['connector' => OdooConnector::KEY]);

        return $fragment === null ? $redirect : $redirect->withFragment($fragment);
    }
}
