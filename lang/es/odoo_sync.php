<?php

// Catalog Odoo → site (App\Services\Odoo\Catalog\OdooCatalogSync, plans: diseno-odoo.md §4.1): run status, counts and
// the errors of a run, as the Odoo panel and `odoo:sync-catalog` show them.
return [
    'title' => 'Catálogo desde Odoo',
    'status_ok' => 'Sincronizado',
    'status_partial' => 'Sincronizando: sigue en el próximo minuto',
    'status_running' => 'Sincronizando ahora',
    'status_failed' => 'La última sincronización falló',
    'status_never' => 'Todavía no se sincronizó',
    'progress' => 'Importando: :done de :total',
    'count_created' => 'Creados',
    'count_updated' => 'Actualizados',
    'count_unchanged' => 'Sin cambios',
    'count_drafted' => 'Pasados a borrador',
    'count_skipped' => 'Saltados',
    'count_edited_on_site' => 'Editados en la web (se actualizaron solo precio y stock)',
    'count_images' => 'Imágenes nuevas',
    'count_stock_updated' => 'Stock actualizado',
    'count_missing' => 'Borrados en Odoo',
    'error_on_product' => '«:product»: :message',
    'error_odoo' => 'Odoo no respondió como esperábamos. Se vuelve a intentar en la próxima sincronización.',
    'error_unknown' => 'No se pudo sincronizar este producto.',
    'error_unexpected' => 'La sincronización se cortó por un error de la web (quedó en el registro). Se vuelve a intentar en la próxima sincronización.',
    'error_currency' => 'Tu Odoo vende en :odoo y la tienda en :site: no importamos precios en otra moneda. Cambiá la moneda de la compañía o de la lista de precios en Odoo.',
    'error_filter_incomplete' => 'Elegiste traer productos por categoría o etiqueta, pero falta elegir cuál.',
    'error_sku_taken' => 'La referencia interna :sku ya es de otro producto de la web vinculado con Odoo.',
    'error_invalid' => 'La web no aceptó los datos: :message',
    'error_image_too_large' => 'La imagen pesa más de :max MB y no se importó.',
    'error_image_type' => 'La imagen no es PNG, JPG, WebP ni GIF y no se importó.',
    'error_pricelist_missing' => 'La lista de precios elegida ya no existe en Odoo: se usa el precio de venta.',
    'error_pricelist_rules' => 'La lista de precios tiene reglas que no son precios fijos (porcentajes, fórmulas, cantidades o fechas): se usa el precio de venta.',
];
