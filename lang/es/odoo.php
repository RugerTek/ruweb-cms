<?php

// Odoo connector (App\Connectors\Odoo\OdooConnector, plans: diseno-odoo.md §7). Error texts follow
// App\Connectors\Odoo\OdooErrorReason.
return [
    'label' => 'Odoo',
    'description' => 'Traé tus productos, precios y stock desde Odoo, y mandá a Odoo los pedidos y las consultas de tu sitio.',
    'requirement_credentials' => 'Falta configurar: cargá la dirección de tu Odoo, la base de datos, el usuario y una API key.',
    'action_configure' => 'Configurar',
    'feature_catalog' => 'Productos, precios y stock',
    'feature_orders' => 'Pedidos de la web',
    'feature_leads' => 'Formularios de contacto al CRM',

    'error_not_configured' => 'Falta configurar la conexión: dirección, base de datos, usuario y API key.',
    'error_unreachable' => 'No pudimos llegar a tu Odoo. Revisá la dirección (por ejemplo: https://miempresa.odoo.com).',
    'error_timeout' => 'Tu Odoo tardó demasiado en responder. Probá de nuevo en unos minutos.',
    'error_not_odoo' => 'Esa dirección no tiene la API de Odoo. ¿Es la dirección con la que entrás a tu Odoo?',
    'error_database_not_found' => 'Esa base de datos no existe en tu Odoo. En Odoo.sh es el nombre de la rama (por ejemplo: miempresa-main-1234567).',
    'error_invalid_credentials' => 'Usuario o API key incorrectos, o la clave venció. Creá una nueva en Odoo: Preferencias > Seguridad de la cuenta > Nueva clave API.',
    'error_api_not_in_plan' => 'Tu plan de Odoo no incluye la API externa. Hace falta el plan Personalizado, Odoo.sh u Odoo instalado en un servidor propio.',
    'error_unsupported_version' => 'Tu versión de Odoo es muy antigua: el conector funciona con Odoo 16 o posterior.',
    'error_missing_module' => 'Falta instalar en Odoo la app que necesita esta función.',
    'error_access_denied' => 'El usuario de Odoo no tiene permiso para esta operación. Revisá sus permisos en Odoo.',
    'error_rejected' => 'Odoo rechazó los datos. Revisá el detalle del error.',
    'error_method_not_allowed' => 'El sitio no hace esa operación en Odoo.',
    'error_bad_response' => 'Odoo respondió algo que no esperábamos. Probá de nuevo en unos minutos.',
];
