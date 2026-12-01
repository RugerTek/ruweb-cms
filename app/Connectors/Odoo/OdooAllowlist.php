<?php

namespace App\Connectors\Odoo;

/**
 * The model + method pairs the site may call in Odoo (plans: diseno-odoo.md §9). Both transports check it before
 * building a request, so a bug or a crafted setting can never make the site delete records in Odoo nor write its
 * catalog: the site reads products, stock, prices and lookups; it creates only customers, sales orders, CRM leads and
 * UTM sources, and it confirms sales orders. No `write`, no `unlink`, nothing else.
 */
final class OdooAllowlist
{
    /** Methods that only read. */
    public const READ_METHODS = ['search_read', 'read', 'search_count', 'fields_get'];

    /** Models the site may read. */
    public const READ_MODELS = [
        // Catalog.
        'product.template', 'product.product', 'product.category', 'product.tag', 'product.attribute',
        'product.attribute.value', 'product.template.attribute.value', 'product.template.attribute.line',
        'product.pricelist', 'product.pricelist.item', 'stock.quant', 'stock.warehouse', 'account.tax',
        // Company, currency, places.
        'res.company', 'res.currency', 'res.country', 'res.country.state', 'res.lang',
        // "Test connection": who the API key belongs to and which apps are installed.
        'res.users', 'ir.module.module', 'ir.model', 'ir.model.data',
        // Orders and leads: look up before creating (idempotency) and their options.
        'res.partner', 'sale.order', 'crm.team', 'crm.lead', 'crm.tag', 'utm.source', 'utm.medium',
    ];

    /** Models the site may create records in. */
    public const CREATE_MODELS = ['res.partner', 'sale.order', 'crm.lead', 'utm.source'];

    /** Business methods the site may call: model => methods. */
    public const CALL_METHODS = [
        'sale.order' => ['action_confirm'],
        // Read-only: JSON-2 has no login step, and this returns the uid the API key belongs to.
        'res.users' => ['context_get'],
    ];

    public static function allows(string $model, string $method): bool
    {
        if (in_array($method, self::READ_METHODS, true)) {
            return in_array($model, self::READ_MODELS, true);
        }
        if ($method === 'create') {
            return in_array($model, self::CREATE_MODELS, true);
        }

        return in_array($method, self::CALL_METHODS[$model] ?? [], true);
    }

    /** @throws OdooException (MethodNotAllowed) before any request when the pair is not listed */
    public static function check(string $model, string $method): void
    {
        if (! self::allows($model, $method)) {
            throw new OdooException(OdooErrorReason::MethodNotAllowed, $model.'.'.$method);
        }
    }
}
