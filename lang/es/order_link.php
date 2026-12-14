<?php

/*
 * «Copiar enlace del pedido» in Admin > Orders > order (resources/views/admin/orders/_link.blade.php).
 */

return [
    'title' => 'Enlace del pedido para el cliente',
    'copy' => 'Copiar enlace del pedido',
    'copy_aria' => 'Copiar enlace del pedido :number',
    'help' => 'Es el mismo enlace del email de confirmación: sirve para mandárselo al cliente por WhatsApp si el email no le llegó. No vence: quien lo tenga ve el pedido y puede pagarlo, así que mandalo solo al cliente.',
    'copying' => 'Copiando…',
    'copied' => 'Copiado. Ya podés pegar el enlace en WhatsApp.',
    'manual' => 'No se pudo copiar solo: el enlace quedó seleccionado abajo, copialo con Ctrl+C (o mantené presionado en el celular).',
    'field' => 'Enlace del pedido',
    'failed' => 'No se pudo obtener el enlace. Recargá la página e intentá de nuevo.',
    'unavailable' => 'Este pedido no tiene un enlace para copiar: se guardó con otra clave de la web (por ejemplo, al restaurar una copia de otro servidor). El enlace que el cliente recibió por email sigue funcionando.',
];
