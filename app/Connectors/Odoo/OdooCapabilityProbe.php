<?php

namespace App\Connectors\Odoo;

use App\Contracts\Connectors\OdooClient;

/**
 * "Test connection" (plans: diseno-odoo.md §2.4): version, who the API key belongs to, which Odoo apps are installed,
 * whether the user can read what each feature needs, warnings the owner should know before turning a feature on
 * (a company currency other than the shop's), the active languages (the catalog is read in the site's), and the lists the feature settings offer (categories, warehouses,
 * pricelists, sales teams, service products for shipping). Works with any OdooClient, so the tests run it on
 * Tests\Support\FakeOdooClient.
 */
final class OdooCapabilityProbe
{
    /** The Odoo apps the features ask for (OdooFeature), by technical name. */
    public const MODULES = ['product', 'stock', 'sale', 'sale_management', 'crm', 'website_sale'];

    /** Plan B when the user cannot read `ir.module.module`: a model each app brings. */
    public const MARKER_MODELS = ['product.template' => 'product', 'stock.quant' => 'stock', 'sale.order' => 'sale', 'crm.lead' => 'crm'];

    /** The model each feature reads first: the user must at least be able to read it. */
    public const FEATURE_MODELS = ['catalog' => 'product.template', 'orders' => 'sale.order', 'leads' => 'crm.lead'];

    /** Most options listed per setting. */
    public const CHOICES_LIMIT = 200;

    /**
     * @throws OdooException UnsupportedVersion before logging in, or whatever the client throws
     */
    public function probe(OdooClient $client, OdooTransport $transport, ?OdooServerInfo $server = null): OdooCapabilities
    {
        $server ??= $client->serverInfo();
        if (! $server->supported()) {
            throw new OdooException(OdooErrorReason::UnsupportedVersion, $server->version);
        }
        $identity = $client->identity();

        return new OdooCapabilities($server, $transport, $identity, $this->installedModules($client));
    }

    /** @return list<string> installed modules among MODULES */
    public function installedModules(OdooClient $client): array
    {
        try {
            $rows = $client->searchRead('ir.module.module', [['name', 'in', self::MODULES], ['state', '=', 'installed']], ['name'], 0);

            return $this->sorted(array_map(fn (array $row): string => (string) ($row['name'] ?? ''), $rows));
        } catch (OdooException $exception) {
            if ($exception->reason !== OdooErrorReason::AccessDenied) {
                throw $exception;
            }
        }

        $modules = [];
        $rows = $client->searchRead('ir.model', [['model', 'in', array_keys(self::MARKER_MODELS)]], ['model'], 0);
        foreach ($rows as $row) {
            $module = self::MARKER_MODELS[(string) ($row['model'] ?? '')] ?? null;
            if ($module !== null) {
                $modules[] = $module;
            }
        }
        if (in_array('product', $modules, true) && array_key_exists('is_published', $client->fieldsGet('product.template', ['type']))) {
            $modules[] = 'website_sale';
        }

        return $this->sorted($modules);
    }

    /**
     * Codes of the active languages (`res.lang`), to read the catalog in the site's language (OdooLanguage). Every
     * user can read them; an Odoo that does not answer them leaves the list empty (names come in the source language).
     *
     * @return list<string>
     */
    public function languages(OdooClient $client): array
    {
        try {
            $rows = $client->searchRead('res.lang', [['active', '=', true]], ['code'], 0, 0, 'id asc');
        } catch (OdooException $exception) {
            if ($exception->reason->retryable()) {
                throw $exception;
            }

            return [];
        }
        $codes = array_values(array_unique(array_filter(array_map(fn (array $row) => is_string($row['code'] ?? null) ? $row['code'] : '', $rows))));
        sort($codes);

        return $codes;
    }

    /**
     * Features whose apps are installed but whose main model the user cannot read (record rules or missing groups).
     * Creating orders and leads cannot be tried without creating them: a missing create right shows on the first send.
     *
     * @return list<string> OdooFeature values
     */
    public function deniedFeatures(OdooClient $client, OdooCapabilities $capabilities): array
    {
        $denied = [];
        foreach (OdooFeature::cases() as $feature) {
            if (! $capabilities->supports($feature)) {
                continue;
            }
            try {
                $client->searchCount(self::FEATURE_MODELS[$feature->value], [['id', '=', 0]]);
            } catch (OdooException $exception) {
                if (! in_array($exception->reason, [OdooErrorReason::AccessDenied, OdooErrorReason::MissingModule], true)) {
                    throw $exception;
                }
                $denied[] = $feature->value;
            }
        }

        return $denied;
    }

    /**
     * Things to tell before turning features on. `currency`: the company sells in another currency than the shop
     * (`cms.shop.currency`): the catalog will not import prices.
     *
     * @return array<string, string> warning => detail (the Odoo currency)
     */
    public function warnings(OdooClient $client, OdooCapabilities $capabilities): array
    {
        if (! $capabilities->supports(OdooFeature::Catalog)) {
            return [];
        }
        try {
            $company = $client->searchRead('res.company', [], ['currency_id'], 1, 0, 'id asc')[0] ?? null;
        } catch (OdooException) {
            return [];
        }
        $currency = is_array($company['currency_id'] ?? null) ? (string) ($company['currency_id'][1] ?? '') : '';
        $shopCurrency = strtoupper((string) config('cms.shop.currency', 'PYG'));

        return $currency !== '' && strtoupper($currency) !== $shopCurrency ? ['currency' => $currency] : [];
    }

    /**
     * Options of the feature settings, read once per test so the panel never calls Odoo while it renders. A list the
     * user cannot read is simply empty (the setting then takes an id).
     *
     * @return array<string, array<int, string>> setting => [Odoo id => label]
     */
    public function choices(OdooClient $client, OdooCapabilities $capabilities): array
    {
        $lists = [];
        if ($capabilities->supports(OdooFeature::Catalog)) {
            $lists['categories'] = ['product.category', [], 'complete_name'];
            $lists['tags'] = ['product.tag', [], 'name'];
            $lists['pricelists'] = ['product.pricelist', [], 'name'];
            if ($capabilities->has('stock')) {
                $lists['warehouses'] = ['stock.warehouse', [], 'name'];
            }
        }
        if ($capabilities->supports(OdooFeature::Orders) || $capabilities->supports(OdooFeature::Leads)) {
            $lists['teams'] = ['crm.team', [], 'name'];
        }
        if ($capabilities->supports(OdooFeature::Orders)) {
            $lists['shipping_products'] = ['product.product', [['type', '=', 'service'], ['sale_ok', '=', true]], 'name'];
        }

        $choices = [];
        foreach ($lists as $name => [$model, $domain, $field]) {
            $choices[$name] = [];
            try {
                foreach ($client->searchRead($model, $domain, [$field], self::CHOICES_LIMIT, 0, 'id asc') as $row) {
                    if (is_int($row['id'] ?? null)) {
                        $choices[$name][$row['id']] = mb_substr(is_string($row[$field] ?? null) ? $row[$field] : '#'.$row['id'], 0, 120);
                    }
                }
            } catch (OdooException $exception) {
                if ($exception->reason->retryable()) {
                    throw $exception;
                }
            }
        }

        return $choices;
    }

    /**
     * @param  list<string>  $modules
     * @return list<string>
     */
    private function sorted(array $modules): array
    {
        $modules = array_values(array_unique(array_filter($modules, fn (string $module): bool => in_array($module, self::MODULES, true))));
        sort($modules);

        return $modules;
    }
}
