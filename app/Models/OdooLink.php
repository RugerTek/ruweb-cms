<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One record of the client's Odoo paired with one of the site (diseno-odoo.md §3.1): a `product.template` with a
 * product, a `product.product` with a variant (or with the product when the template has a single variant), a
 * `res.partner` with a normalized customer email (`local_key`). `fingerprint` hashes the values the site last received
 * from Odoo, so a later manual edit on the site can be told apart; `image_hash` avoids downloading an unchanged image;
 * `drafted_at` marks a published product the connector turned into a draft (published again when its template comes
 * back to the catalog).
 *
 * @property string $odoo_model
 * @property int $odoo_id
 * @property string $local_type
 * @property int|null $local_id
 * @property string|null $local_key
 */
class OdooLink extends Model
{
    public const LOCAL_PRODUCT = 'product';

    public const LOCAL_VARIANT = 'product_variant';

    public const LOCAL_PARTNER = 'partner';

    protected $fillable = [
        'odoo_model',
        'odoo_id',
        'local_type',
        'local_id',
        'local_key',
        'odoo_write_date',
        'fingerprint',
        'image_hash',
        'missing_at',
        'drafted_at',
    ];

    protected function casts(): array
    {
        return [
            'odoo_id' => 'integer',
            'local_id' => 'integer',
            'missing_at' => 'datetime',
            'drafted_at' => 'datetime',
        ];
    }
}
