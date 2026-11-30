<?php

// Catalog Odoo → site (App\Services\Odoo\Catalog\OdooCatalogSync, plans: diseno-odoo.md §4.1): run status, counts and
// the errors of a run, as the Odoo panel and `odoo:sync-catalog` show them.
return [
    'title' => 'Catalog from Odoo',
    'status_ok' => 'Synced',
    'status_partial' => 'Syncing: continues in the next minute',
    'status_running' => 'Syncing now',
    'status_failed' => 'The last sync failed',
    'status_never' => 'Not synced yet',
    'progress' => 'Importing: :done of :total',
    'count_created' => 'Created',
    'count_updated' => 'Updated',
    'count_unchanged' => 'Unchanged',
    'count_drafted' => 'Moved to draft',
    'count_skipped' => 'Skipped',
    'count_edited_on_site' => 'Edited on the site (only price and stock were updated)',
    'count_images' => 'New images',
    'count_stock_updated' => 'Stock updated',
    'count_missing' => 'Deleted in Odoo',
    'error_on_product' => '“:product”: :message',
    'error_odoo' => 'Odoo did not answer as expected. It will be tried again in the next sync.',
    'error_unknown' => 'This product could not be synced.',
    'error_unexpected' => 'The sync stopped because of an error on the site (it is in the log). It will be tried again in the next sync.',
    'error_currency' => 'Your Odoo sells in :odoo and the shop in :site: prices in another currency are not imported. Change the currency of the company or of the pricelist in Odoo.',
    'error_filter_incomplete' => 'You chose to bring products by category or tag, but did not choose which one.',
    'error_sku_taken' => 'The internal reference :sku already belongs to another site product linked to Odoo.',
    'error_invalid' => 'The site did not accept the values: :message',
    'error_image_too_large' => 'The image is larger than :max MB and was not imported.',
    'error_image_type' => 'The image is not PNG, JPG, WebP or GIF and was not imported.',
    'error_pricelist_missing' => 'The chosen pricelist no longer exists in Odoo: the sales price is used.',
    'error_pricelist_rules' => 'The pricelist has rules other than fixed prices (percentages, formulas, quantities or dates): the sales price is used.',
];
