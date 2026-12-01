<?php

namespace App\Contracts\Connectors;

/**
 * A connector whose connection with an external service the administrator checks from the panel (Odoo: «Probar
 * conexión»). ConnectorRegistry::status() reports `failing` instead of `connected` while failing() is true, so an
 * active connector whose last check failed never shows as connected.
 */
interface CheckedConnector extends Connector
{
    /** The last check of the connection failed (and no successful check came after it). */
    public function failing(): bool;
}
