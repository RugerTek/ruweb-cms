<?php

/*
 * Odoo outbox: web orders and contact form leads sent to Odoo (App\Services\Odoo\Outbox, plans: diseno-odoo.md §4.2–4.3).
 * The order panel block (admin/orders/_odoo-status) and the texts written into Odoo (order note, lead), in the site's
 * default language.
 */

return [
    // Order panel block.
    'heading' => 'Odoo',
    'status_pending' => 'Pendiente de envío',
    'status_sending' => 'Enviando',
    'status_sent' => 'Enviado',
    'status_failed' => 'Error al enviar',
    'next_attempt' => 'Próximo intento: :time',
    'next_attempt_soon' => 'Se envía en el próximo minuto.',
    'attempts' => 'Intentos: :count',
    'sent_as' => 'En Odoo: :name',
    'sent_at' => 'Enviado el :date',
    'quotation_help' => 'Queda como presupuesto en Odoo hasta que lo confirmes allá.',
    'confirmed_help' => 'Confirmado en Odoo al enviarse.',
    'open_in_odoo' => 'Abrir en Odoo',
    'warning_total_mismatch' => 'El total en Odoo es distinto al de la web (impuestos o envío sin producto). Revisalo en Odoo.',
    'warning_previous_database' => 'Se envió a la base de Odoo anterior (:name), antes de volver a emparejar: no se manda a la nueva.',
    'retry' => 'Reintentar',
    'retry_help' => 'Lo vuelve a poner en la cola; se envía en el próximo minuto.',
    'retry_queued' => 'Listo: el pedido se vuelve a enviar a Odoo en el próximo minuto.',
    'retry_not_failed' => 'Este pedido no tiene un envío a Odoo para reintentar.',
    'retry_now' => 'Reintentar ahora',
    'retry_now_help' => 'Si Odoo ya responde, no esperes al próximo intento: se envía en el próximo minuto.',

    // Why a sending failed (error_reason: OdooErrorReason values and OdooOutbox::ERROR_*).
    'error_not_configured' => 'Falta configurar la conexión con Odoo.',
    'error_unreachable' => 'No pudimos llegar a Odoo. Se reintenta solo.',
    'error_timeout' => 'Odoo tardó demasiado en responder. Se reintenta solo.',
    'error_not_odoo' => 'La dirección configurada no tiene la API de Odoo.',
    'error_database_not_found' => 'La base de datos configurada no existe en ese Odoo.',
    'error_invalid_credentials' => 'Odoo rechazó el usuario o la API key (puede haber vencido).',
    'error_api_not_in_plan' => 'El plan de Odoo no incluye la API externa.',
    'error_unsupported_version' => 'La versión de Odoo no es compatible con el conector.',
    'error_missing_module' => 'Falta instalar la app Ventas (o CRM) en Odoo.',
    'error_access_denied' => 'El usuario de Odoo no tiene permiso para crear esto.',
    'error_rejected' => 'Odoo rechazó los datos.',
    'error_method_not_allowed' => 'El conector no permite esa operación en Odoo.',
    'error_bad_response' => 'Odoo respondió con un error. Se reintenta solo.',
    'error_unlinked_product' => 'Hay un producto sin vincular con Odoo: :detail. Vinculalo (mismo SKU en Odoo o sincronizá el catálogo) y reintentá.',
    'error_missing_record' => 'El registro ya no existe en la web.',
    'error_order_cancelled' => 'El pedido se canceló en la web antes de llegar a Odoo: no se crea allá.',
    'error_unexpected' => 'Error inesperado al enviar.',
    'error_detail' => 'Odoo dijo: :detail',

    // Written into Odoo.
    'shipping_line' => 'Envío :zone',
    'note_order' => 'Pedido web :number',
    'note_delivery_pickup' => 'Entrega: retiro en el local',
    'note_delivery_delivery' => 'Entrega: envío a domicilio',
    'note_zone' => 'zona :zone, costo :amount',
    'note_payment' => 'Pago: :method (:status)',
    'note_customer' => 'Cliente: :name · :email · :phone',
    'note_customer_notes' => 'Nota del cliente: :notes',
    'lead_name' => 'Consulta web: :topic',
    'lead_phone' => 'Teléfono: :phone',
    'lead_page' => 'Enviado desde: :page',
    'lead_received' => 'Recibido en la web el :date',
    'lead_source_default' => 'Sitio web :host',
];
