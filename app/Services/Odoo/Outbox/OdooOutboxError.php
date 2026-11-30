<?php

namespace App\Services\Odoo\Outbox;

use RuntimeException;

/**
 * A failure of the site's own side while sending to Odoo that no retry fixes (OdooOutbox::ERROR_* reasons: a product
 * without its Odoo pair, the order deleted). Shown on the order with its translated reason; $detail names what is
 * missing (an SKU or a title), never anything secret.
 */
final class OdooOutboxError extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly string $detail = '')
    {
        parent::__construct('Odoo outbox: '.$reason);
    }
}
