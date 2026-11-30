<?php

// Odoo connector (App\Connectors\Odoo\OdooConnector, plans: diseno-odoo.md §7). Error texts follow
// App\Connectors\Odoo\OdooErrorReason.
return [
    'label' => 'Odoo',
    'description' => 'Bring your products, prices and stock from Odoo, and send your site\'s orders and enquiries to Odoo.',
    'requirement_credentials' => 'Not configured yet: enter your Odoo address, database, user and an API key.',
    'action_configure' => 'Set up',
    'feature_catalog' => 'Products, prices and stock',
    'feature_orders' => 'Website orders',
    'feature_leads' => 'Contact forms to the CRM',

    'error_not_configured' => 'The connection is not set up yet: address, database, user and API key.',
    'error_unreachable' => 'We could not reach your Odoo. Check the address (for example: https://mycompany.odoo.com).',
    'error_timeout' => 'Your Odoo took too long to answer. Try again in a few minutes.',
    'error_not_odoo' => 'That address has no Odoo API. Is it the address you use to open your Odoo?',
    'error_database_not_found' => 'That database does not exist in your Odoo. On Odoo.sh it is the branch name (for example: mycompany-main-1234567).',
    'error_invalid_credentials' => 'Wrong user or API key, or the key expired. Create a new one in Odoo: Preferences > Account Security > New API Key.',
    'error_api_not_in_plan' => 'Your Odoo plan does not include the external API. It needs the Custom plan, Odoo.sh or Odoo installed on your own server.',
    'error_unsupported_version' => 'Your Odoo version is too old: the connector works with Odoo 16 or later.',
    'error_missing_module' => 'The Odoo app this feature needs is not installed.',
    'error_access_denied' => 'The Odoo user is not allowed to do this. Check its access rights in Odoo.',
    'error_rejected' => 'Odoo rejected the data. Check the error detail.',
    'error_method_not_allowed' => 'The site does not do that operation in Odoo.',
    'error_bad_response' => 'Odoo answered something we did not expect. Try again in a few minutes.',
];
