<?php

namespace App\Connectors\Odoo;

/**
 * How the site talks to Odoo (setting `transport`). Auto picks JSON-2 on 19.0+ and XML-RPC before; XML-RPC and JSON-RPC
 * are removed in Odoo 22 (fall 2028) and Odoo Online 21.1 (winter 2027).
 */
enum OdooTransport: string
{
    case Auto = 'auto';
    case XmlRpc = 'xmlrpc';
    case Json2 = 'json2';
}
