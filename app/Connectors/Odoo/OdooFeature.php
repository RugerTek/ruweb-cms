<?php

namespace App\Connectors\Odoo;

/**
 * The three things the connector does, each with its own switch in the panel and the Odoo apps (technical module names,
 * `ir.module.module`) it needs. Optional modules add to a feature without blocking it: without `stock` the catalog has no
 * stock, without `website_sale` it cannot filter by "published on the website".
 */
enum OdooFeature: string
{
    /** Products, variants, prices, stock and images: Odoo → site. */
    case Catalog = 'catalog';

    /** Paid (or placed, for manual payment methods) orders: site → Odoo `sale.order` with its `res.partner`. */
    case Orders = 'orders';

    /** Contact form submissions: site → Odoo CRM `crm.lead`. */
    case Leads = 'leads';

    /** @return list<string> */
    public function requiredModules(): array
    {
        return match ($this) {
            self::Catalog => ['product'],
            self::Orders => ['sale'],
            self::Leads => ['crm'],
        };
    }

    /** @return list<string> */
    public function optionalModules(): array
    {
        return match ($this) {
            self::Catalog => ['stock', 'website_sale'],
            self::Orders => ['stock'],
            self::Leads => [],
        };
    }

    /** Setting that turns the feature on (`catalog_enabled`). */
    public function setting(): string
    {
        return $this->value.'_enabled';
    }

    /** Translation key of its name (`odoo.feature_catalog`). */
    public function label(): string
    {
        return 'odoo.feature_'.$this->value;
    }
}
