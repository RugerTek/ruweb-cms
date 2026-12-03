<?php

/*
 * Odoo outbox: web orders and contact form leads sent to Odoo (App\Services\Odoo\Outbox, plans: diseno-odoo.md §4.2–4.3).
 * The order panel block (admin/orders/_odoo-status) and the texts written into Odoo (order note, lead), in the site's
 * default language.
 */

return [
    // Order panel block.
    'heading' => 'Odoo',
    'status_pending' => 'Waiting to be sent',
    'status_sending' => 'Sending',
    'status_sent' => 'Sent',
    'status_failed' => 'Could not be sent',
    'next_attempt' => 'Next attempt: :time',
    'next_attempt_soon' => 'It is sent within the next minute.',
    'attempts' => 'Attempts: :count',
    'sent_as' => 'In Odoo: :name',
    'sent_at' => 'Sent on :date',
    'quotation_help' => 'It stays a quotation in Odoo until you confirm it there.',
    'confirmed_help' => 'Confirmed in Odoo when sent.',
    'open_in_odoo' => 'Open in Odoo',
    'warning_total_mismatch' => 'The total in Odoo differs from the website (taxes, or shipping without a product). Check it in Odoo.',
    'warning_previous_database' => 'Sent to the previous Odoo database (:name), before pairing again: it is not sent to the new one.',
    'retry' => 'Retry',
    'retry_help' => 'Puts it back in the queue; it is sent within the next minute.',
    'retry_queued' => 'Done: the order is sent to Odoo again within the next minute.',
    'retry_not_failed' => 'This order has nothing to retry in Odoo.',
    'retry_now' => 'Retry now',
    'retry_now_help' => 'If Odoo answers again, skip the wait: it is sent within the next minute.',

    // Why a sending failed (error_reason: OdooErrorReason values and OdooOutbox::ERROR_*).
    'error_not_configured' => 'The connection with Odoo is not configured yet.',
    'error_unreachable' => 'We could not reach Odoo. It is retried automatically.',
    'error_timeout' => 'Odoo took too long to answer. It is retried automatically.',
    'error_not_odoo' => 'The configured address has no Odoo API.',
    'error_database_not_found' => 'The configured database does not exist on that Odoo.',
    'error_invalid_credentials' => 'Odoo rejected the user or the API key (it may have expired).',
    'error_api_not_in_plan' => 'The Odoo plan does not include the external API.',
    'error_unsupported_version' => 'This Odoo version is not supported by the connector.',
    'error_missing_module' => 'The Sales (or CRM) app is not installed in Odoo.',
    'error_access_denied' => 'The Odoo user is not allowed to create this.',
    'error_rejected' => 'Odoo rejected the data.',
    'error_method_not_allowed' => 'The connector does not allow that operation in Odoo.',
    'error_bad_response' => 'Odoo answered with an error. It is retried automatically.',
    'error_unlinked_product' => 'A product is not linked with Odoo: :detail. Link it (same SKU in Odoo, or sync the catalog) and retry.',
    'error_missing_record' => 'The record no longer exists on the website.',
    'error_order_cancelled' => 'The order was cancelled on the site before it reached Odoo: it is not created there.',
    'error_unexpected' => 'Unexpected error while sending.',
    'error_detail' => 'Odoo said: :detail',

    // Written into Odoo.
    'shipping_line' => 'Shipping :zone',
    'note_order' => 'Web order :number',
    'note_delivery_pickup' => 'Delivery: store pickup',
    'note_delivery_delivery' => 'Delivery: home delivery',
    'note_zone' => 'zone :zone, cost :amount',
    'note_payment' => 'Payment: :method (:status)',
    'note_customer' => 'Customer: :name · :email · :phone',
    'note_customer_notes' => 'Customer note: :notes',
    'lead_name' => 'Web enquiry: :topic',
    'lead_phone' => 'Phone: :phone',
    'lead_page' => 'Sent from: :page',
    'lead_received' => 'Received on the website on :date',
    'lead_source_default' => 'Website :host',
];
