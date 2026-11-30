<?php

namespace App\Services\Odoo\Catalog;

use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Why one Odoo record (or the whole catalog run) could not be applied to the site, as a translation key of
 * `lang/{locale}/odoo_sync.php` with its parameters: stored in `odoo_sync_cursors.last_errors` and translated when the
 * panel shows it (OdooCatalogSync::errorMessage()). Never carries Odoo credentials or raw responses.
 */
final class OdooCatalogProblem extends RuntimeException
{
    /** @param  array<string, string|int>  $params */
    public function __construct(public readonly string $key, public readonly array $params = [])
    {
        parent::__construct('Odoo catalog: '.$key);
    }

    /** The company (or the chosen pricelist) sells in another currency than the shop: no price is imported. */
    public static function currency(string $odoo, string $site): self
    {
        return new self('currency', ['odoo' => $odoo, 'site' => $site]);
    }

    /** «By category» or «by tag» without the category or tag chosen. */
    public static function filterIncomplete(): self
    {
        return new self('filter_incomplete');
    }

    /** The internal reference is the sku of a product already paired with another Odoo product. */
    public static function skuTaken(string $sku): self
    {
        return new self('sku_taken', ['sku' => $sku]);
    }

    /** The values do not pass the product validation of the site (a duplicated sku, a too long text…). */
    public static function invalid(ValidationException $exception): self
    {
        return new self('invalid', ['message' => mb_substr((string) collect($exception->errors())->flatten()->first(), 0, 200)]);
    }
}
