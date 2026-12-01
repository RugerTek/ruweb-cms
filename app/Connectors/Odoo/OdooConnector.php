<?php

namespace App\Connectors\Odoo;

use App\Connectors\ConnectorAction;
use App\Connectors\ConnectorCategory;
use App\Connectors\ConnectorRegistry;
use App\Connectors\ConnectorRequirement;
use App\Contracts\Connectors\CheckedConnector;
use App\Models\OdooSyncCursor;
use Illuminate\Validation\Rule;

/**
 * Odoo (`cms.connectors.odoo`, plans: diseno-odoo.md): the client's Odoo is the source of truth of products, prices and
 * stock (catalog: Odoo → site), receives the site's orders as `sale.order` with their `res.partner` and its contact form
 * submissions as CRM `crm.lead` (site → Odoo, through the `odoo_outbox` queue, so a site never waits for Odoo). Each of
 * the three features (OdooFeature) has its own switch; the external API only exists on Odoo's Custom plan, Odoo.sh and
 * on-premise.
 *
 * Settings (validated by rules(), editable from the panel and MCP): the connection (`url`, `database`, `login`,
 * `transport`, `api_key_expires_on`) and the options of each feature. The API key is a secret: it is stored encrypted
 * in Connector::$secrets under SECRET_API_KEY, bound to the site origin, and never shown, returned by MCP or logged.
 * The panel detail is App\Http\Controllers\Admin\OdooConnectorController (connection, "Test connection", features);
 * the client comes from OdooClientFactory::make() (XML-RPC or JSON-2, behind OdooAllowlist).
 */
class OdooConnector implements CheckedConnector
{
    public const KEY = 'odoo';

    /** Requirement: URL, database, login and API key saved. */
    public const REQUIREMENT_CREDENTIALS = 'odoo_credentials';

    /** Name of the API key in Connector::$secrets. */
    public const SECRET_API_KEY = 'api_key';

    /** Which products the catalog brings (always `sale_ok` and active). */
    public const PRODUCT_FILTERS = ['published', 'category', 'tag', 'all'];

    /** keep_manual: products already loaded on the site keep their texts and images; odoo: Odoo overwrites them. */
    public const PRODUCT_OWNERS = ['keep_manual', 'odoo'];

    public const PRICE_SOURCES = ['list_price', 'pricelist'];

    public const SYNC_INTERVALS = ['15', '30', '60'];

    /** paid_only: only paid orders; placed_manual: also orders placed with a manual method (bank transfer, cash). */
    public const ORDER_TRIGGERS = ['paid_only', 'placed_manual'];

    /** `all`, or a comma separated list of `cms.forms` keys. */
    public const LEAD_FORMS_PATTERN = '/^(all|[a-z0-9_]+(,[a-z0-9_]+)*)$/';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'odoo.label';
    }

    public function description(): string
    {
        return 'odoo.description';
    }

    public function icon(): string
    {
        return 'admin.connectors.icons.odoo';
    }

    public function category(): ConnectorCategory
    {
        return ConnectorCategory::Management;
    }

    /**
     * The connection: until it is saved the card says "Not configured yet". Once saved, the message (read by MCP,
     * which lists met requirements too) says whether the last «Probar conexión» worked, failed or is still to do.
     */
    public function requirements(): array
    {
        $registry = app(ConnectorRegistry::class);
        $settings = $registry->settings(self::KEY);
        $met = trim((string) ($settings['url'] ?? '')) !== ''
            && trim((string) ($settings['database'] ?? '')) !== ''
            && trim((string) ($settings['login'] ?? '')) !== ''
            && $registry->record(self::KEY)?->secret(self::SECRET_API_KEY) !== null;
        $message = match (true) {
            ! $met => 'odoo.requirement_credentials',
            $this->failing() => 'odoo.requirement_credentials_failing',
            $this->lastTest() === OdooSyncCursor::STATUS_OK => 'odoo.requirement_credentials_met',
            default => 'odoo.requirement_credentials_untested',
        };

        return [new ConnectorRequirement(
            self::REQUIREMENT_CREDENTIALS,
            $met,
            $message,
            $met ? null : new ConnectorAction('admin.connectors.show', 'odoo.action_configure', null, 'GET'),
        )];
    }

    /** The last «Probar conexión» could not connect (OdooConnectionOperations::test()); a later success clears it. */
    public function failing(): bool
    {
        return $this->lastTest() === OdooSyncCursor::STATUS_FAILED;
    }

    /** `last_status` of the `connection` row: ok, failed, or null while never tested (or the connection changed). */
    private function lastTest(): ?string
    {
        return OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->value('last_status');
    }

    public function defaults(): array
    {
        return [
            'url' => '',
            'database' => '',
            'login' => '',
            'transport' => OdooTransport::Auto->value,
            'api_key_expires_on' => '',
            'catalog_enabled' => false,
            'product_filter' => 'published',
            'product_filter_id' => null,
            'product_owner' => 'keep_manual',
            'price_source' => 'list_price',
            'pricelist_id' => null,
            'warehouse_id' => null,
            'sync_every_minutes' => '15',
            'publish_on_import' => false,
            'orders_enabled' => false,
            'order_trigger' => 'placed_manual',
            'confirm_orders' => false,
            'shipping_product_id' => null,
            'orders_team_id' => null,
            'leads_enabled' => false,
            'lead_forms' => 'all',
            'lead_source' => '',
            'leads_team_id' => null,
        ];
    }

    public function rules(): array
    {
        $id = ['nullable', 'integer', 'min:1'];

        return [
            'url' => ['nullable', 'string', 'max:255', 'url:http,https'],
            'database' => ['nullable', 'string', 'max:128', 'regex:/^[A-Za-z0-9_.-]+$/'],
            'login' => ['nullable', 'string', 'max:255'],
            'transport' => ['required', Rule::in(array_column(OdooTransport::cases(), 'value'))],
            'api_key_expires_on' => ['nullable', 'date_format:Y-m-d'],
            'catalog_enabled' => ['boolean'],
            'product_filter' => ['required', Rule::in(self::PRODUCT_FILTERS)],
            'product_filter_id' => $id,
            'product_owner' => ['required', Rule::in(self::PRODUCT_OWNERS)],
            'price_source' => ['required', Rule::in(self::PRICE_SOURCES)],
            'pricelist_id' => $id,
            'warehouse_id' => $id,
            'sync_every_minutes' => ['required', Rule::in(self::SYNC_INTERVALS)],
            'publish_on_import' => ['boolean'],
            'orders_enabled' => ['boolean'],
            'order_trigger' => ['required', Rule::in(self::ORDER_TRIGGERS)],
            'confirm_orders' => ['boolean'],
            'shipping_product_id' => $id,
            'orders_team_id' => $id,
            'leads_enabled' => ['boolean'],
            'lead_forms' => ['required', 'string', 'max:255', 'regex:'.self::LEAD_FORMS_PATTERN],
            'lead_source' => ['nullable', 'string', 'max:120'],
            'leads_team_id' => $id,
        ];
    }
}
