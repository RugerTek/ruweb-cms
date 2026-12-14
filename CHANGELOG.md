# Changelog

Este changelog empieza **desde el primer snapshot funcional** del proyecto y se mantiene **por commit**.

- Esquema: **SemVer**; versiones previas a 1.0 siguen `0.MINOR.PATCH`.
- Regla práctica: **MINOR** para features/cambios funcionales, **PATCH** para fixes/docs/ajustes menores.
- Nota: el commit raíz `4c90c74` sólo creó `.gitignore`/`README` (scaffolding), por eso no se considera un “release” funcional.

## 1.9.0 - 2026-12-03

- **Lo delicado que hace soporte se ve y le llega a RügerTek** (decisión del 3-dic en `docs/decisiones.md`): crear un usuario, darle rol de administrador o el permiso de código personalizado, cambiar la configuración de correo y mandar un enlace para cambiar la contraseña quedan en `support_audit.actions` (nombres, correos y nombres de ajustes, nunca valores) y se leen en palabras en el aviso del inicio del cliente («Lo que hizo soporte: Creó el usuario Laura (laura@…)»), sin pedirle nada al cliente. Cada una se manda al momento a `RUWEB_SUPPORT_ALERT_EMAIL` (vacío: no se manda); el cambio de correo se avisa antes de guardarse, con la configuración vieja. Si el correo falla, la acción sigue y queda en el log.
- En modo soporte solo una sesión `desarrollo` puede dar el permiso de código personalizado: para `operacion` y `gerencia` la casilla no aparece y el pedido se rechaza (revisión de seguridad final, A1).
- Migración `support_audit.actions`.
- Arreglos sobre lo anterior (decisión del 3-dic en `docs/decisiones.md`): el cambio de correo se avisa venga de donde venga (se detecta en `SettingOperations::persist`, el guardado común de ajustes) y Ajustes, Encabezado y Pie guardan solo sus propios ajustes, así que ya no se puede cambiar el correo por esas pantallas sin aviso.
- El aviso a RügerTek sale siempre por el correo del servidor (`.env`: `RUWEB_SUPPORT_ALERT_MAILER`, si no `MAIL_MAILER`, si no `BREVO_API_KEY`), nunca por el de Ajustes > Correo, que soporte puede cambiar. Si el servidor no tiene correo real (log, array o el `127.0.0.1:2525` de ejemplo) queda como error en el log y en Actividad de soporte, no en silencio. Las webs que hostea RügerTek necesitan ese correo en su `.env`.
- El aviso del inicio compara cada acción por su hora con el momento en que el cliente lo cerró: lo que soporte hace después, aunque sea en la misma sesión, lo vuelve a mostrar.
- Las acciones delicadas se ven en Actividad de soporte (lista y detalle) y en `support_activity_list` (`actions`, sin valores).
- Revisión de Claude Ship sobre la 1.9.0: con `MAIL_MAILER=failover` el aviso a RügerTek ya no cae al `log` y queda como enviado cuando el SMTP del servidor falla (la copia del failover deja solo los correos que entregan); el error de un aviso oculta también la contraseña y la clave del `.env` cuando el panel usa las suyas; un aviso que sale no borra el último error del correo del sitio en Ajustes > Correo; el aviso del inicio muestra las acciones de una sesión vieja aunque haya más de 20 sesiones nuevas, y la lista de Actividad de soporte muestra una acción delicada aunque esté después de los primeros 5 cambios de la sesión.
- Integra `main` 1.6.1 y 1.6.2 (Odoo «Volver a emparejar», «Copiar enlace del pedido», estado del correo configurado por `.env`, búsqueda de productos para el bot de Amiba): esta versión trae todo lo de la 1.6.2 además del acceso de soporte (1.7.0–1.8.1).

## 1.8.1 - 2026-12-03

- Revisión de Claude Ship sobre la 1.8.0: el permiso de código personalizado sale del rol de cada sesión de soporte (antes quedaba en la cuenta compartida del operador y un pase de Desarrollo se lo daba a una sesión de Operación); restaurar una copia que trae usuarios cierra las sesiones de soporte abiertas (`end_reason = restored`); un restaurar rechazado a Operación o Desarrollo se lee «no disponible en modo soporte»; el rol `gerencia` tiene su nombre en Actividad de soporte; la ayuda de `support:issue-pass` lista `gerencia`.

## 1.8.0 - 2026-12-02

- **Soporte maneja los usuarios del cliente sin conocer nunca una contraseña** (reemplaza el bloqueo de usuarios de la 1.7.0, decisión del 1-dic en `docs/decisiones.md`): en modo soporte se crea un usuario sin los campos de contraseña y le llega un correo con un enlace para elegirla; el usuario queda con `created_by_support_operator` y `created_by_support_session_id` («Creado por soporte RügerTek (correo)» en Usuarios) y Actividad de soporte nombra al usuario creado. Sobre usuarios existentes soporte cambia nombre y rol y puede borrarlos, pero no fija contraseñas ni cambia el correo; «Enviar enlace para cambiar la contraseña» (`POST /admin/users/{user}/password-reset`, cualquier administrador) manda el enlace estándar al correo actual.
- `RUWEB_SUPPORT_CLIENT_CAN_DISABLE` (por defecto `true`): en `false`, para las webs que aloja y administra RügerTek, el cliente ve cada ingreso pero no puede apagar el acceso de soporte y el interruptor se ignora; RügerTek lo corta sacando la clave. `support_activity_list` lo informa en `meta.access.client_can_disable`.
- Sacar o rotar `RUWEB_SUPPORT_PUBLIC_KEYS` cierra en el acto las sesiones de soporte abiertas (`end_reason = keys_removed`), no a su vencimiento.
- Con `APP_ENV=production` y `RUWEB_SUPPORT_DEV_PRIVATE_KEY` cargada, el acceso de soporte queda apagado y se deja una línea crítica en el log (un `.env` de desarrollo copiado a producción no abre el admin).
- El interruptor de acceso se lee por `id` (orden de inserción) y no por `changed_at`.
- **Restaurar una copia en modo soporte es solo para Gerencia** (decisión del 2-dic): el pase acepta el rol `gerencia` y solo con ese rol `admin.developer-tools.restore` responde; con `operacion` o `desarrollo` sigue la página de bloqueo. Bajar y subir copias sigue bloqueado para todos.
- Nuevo `docs/decisiones.md` con las decisiones del 1-dic y 2-dic que aplican al sitio.

## 1.7.0 - 2026-12-01

- **Acceso de soporte RügerTek**: los operadores de RuWeb Cloud entran al admin de un sitio con un pase de un solo uso firmado con ES256 (la consola firma con una clave de Azure Key Vault no exportable; el sitio guarda solo la clave pública en `RUWEB_SUPPORT_PUBLIC_KEYS`, hasta dos para rotación). El pase vence en 30 s y exige un motivo; la sesión de soporte vence sola.
- Una cuenta de soporte por operador, oculta en la gestión de usuarios del cliente y sin ingreso por contraseña. Todo queda registrado (quién, cuándo, IP, páginas y nombres de campos cambiados, nunca valores) en **Actividad de soporte** y por MCP (`support_activity_list`).
- El administrador del cliente puede apagar el acceso (activado por defecto; el cambio queda registrado y cierra las sesiones abiertas) y ve en el inicio quién entró, cuándo y por qué.
- Comandos solo para desarrollo: `support:keypair` y `support:issue-pass`. Documentación en `docs/operations/support-access.md`, con la revisión de Ciberseguridad requerida antes de mergear.
- Revisión de seguridad previa a Ciberseguridad: el registro de soporte (sesiones, actividad, pases usados, historial del interruptor y avisos descartados) ya no viaja en los snapshots y una restauración no lo reescribe, así nadie puede borrarlo restaurando un archivo; un test exige que toda ruta del admin con sesión pase por el control y el registro de soporte (Odoo, tienda y correo incluidos); las acciones de Odoo, pedidos, pagos y Bancard se leen por nombre en Actividad de soporte («En el conector Odoo, cambió la conexión», «Reintentó enviar a Odoo el pedido «ORD-…»») y los pedidos se nombran por su número.
- Segunda revisión (Ciberseguridad): el pase entra por `POST /_ruweb/support/enter` con `t` en el cuerpo, enviado por una página de la consola, y nunca más en la URL (ni en logs del servidor o de Cloudflare ni en el historial); el sitio responde 303 al admin. Esa ruta, y solo esa, no lleva control CSRF (lo cubre el pase firmado, de un uso, con audiencia y vencimiento corto; un test lista las rutas sin CSRF). Un enlace viejo `GET …/enter?t=` responde 405 con «El acceso de soporte se inicia desde la consola», sin leer, consumir ni registrar el pase. `support:issue-pass` escribe una página local que hace ese POST.
- La barra de soporte muestra «Soporte RügerTek – {nombre} ({correo})» del operador.
- En modo soporte no se puede crear, editar (rol, correo, contraseña) ni borrar usuarios del cliente, ni crear claves MCP, un token nuevo del feed o enlaces de vista previa, además de lo que ya estaba bloqueado (contraseña, correo y 2FA propios): responde 403 «No disponible en modo soporte», queda registrado como intento y Actividad de soporte lo muestra «(no se aplicó: no disponible en modo soporte)». La lista de usuarios y su formulario se pueden ver, con el aviso y sin los botones de crear y borrar.
- `RUWEB_SUPPORT_PUBLIC_KEYS` acepta el JWK tal como lo imprime `az keyvault key show` (Azure CLI 2.90): `x`/`y` en base64 estándar o base64url, con o sin relleno, y los miembros privados en `null`; sigue exigiendo EC P-256, 32 bytes por coordenada, punto en la curva y que `d` no tenga valor. La doc recomienda el PEM.
- Prueba de punta a punta en navegador (consola local → pase por POST → admin): Actividad de soporte nombra con palabras los intentos bloqueados sobre la cuenta propia y la clave MCP («Cambió la contraseña de su usuario (no se aplicó: no disponible en modo soporte)», antes «PUT /admin/profile/password …»), y el detalle de una sesión en curso dice «Vence» (antes «Vencía»; «Venció» cuando ya venció).
- Revisión de código: el modo soporte tampoco puede descargar, subir ni restaurar copias del sitio (llevan las cuentas con sus contraseñas: una restauración podía dejar un administrador con una contraseña conocida después de la sesión). Una sesión que ya había vencido sin más pedidos se cierra como «Venció el tiempo» a su hora, no como «Se desactivó el acceso» ni «Entró otra sesión». Un formulario rechazado por validación queda como «no se aplicó» (422) y no como un cambio hecho. Dos primeros ingresos simultáneos del mismo operador ya no dan error 500. El aviso de «primeras N acciones» solo aparece si hay más de N; la pantalla de actividad carga solo la vista previa de cada sesión; la página «La sesión de soporte terminó» sale en el idioma del admin; restaurar `users` deja en nulo los usuarios a los que apuntaba el registro de soporte y vacía los avisos descartados.
## 1.6.2 - 2026-12-03

- **Chatbot Amiba: «Que el bot conozca tus productos».** El bot de Amiba puede buscar en el catálogo con una función de Amiba (`buscar_productos`, disparador HTTP), así deja de inventar productos. Búsqueda de solo lectura en `GET /api/amiba/products?q=…`: hasta 10 productos publicados del idioma base, con nombre, precio legible (`Gs. 85.000`, «desde …» con variantes, «Consultar precio» sin precio, precio anterior en oferta), si hay stock o no (nunca la cantidad), variantes, link e imagen; sin SKU, clientes, pedidos ni borradores. Busca en título, extracto, variantes, marca y categoría sin distinguir mayúsculas, acentos ni plurales.
- La clave es el token del conector, en el encabezado `X-Ruweb-Key` (sin `:`, que Amiba corta); nunca en la URL. Tolera lo que el modelo manda sin escapar: toma todo lo que viene después de `q=` (también un `&`), descarta UTF-8 roto, etiquetas y `{{…}}` sin reemplazar, y recorta a 100 caracteres; comillas, emojis o 1000 caracteres nunca dan error.
- Todas las negativas son JSON con un mensaje para el modelo que dice «No inventes productos, precios ni stock»: clave mala o conector apagado → 404, interruptor apagado → 403, catálogo apagado → 200 `shop_off`, demasiadas consultas → 429 (60 por minuto por sitio con la clave buena, 30 por minuto por IP con una mala; `cms.amiba_chat.products_*`), falla inesperada → 503.
- Panel (Conectores › Chatbot Amiba): interruptor «Que el bot consulte los productos», estado de lo que recibe Amiba, URL y nombre del encabezado para copiar, la clave solo al tocar «Mostrar clave» (pedida al servidor, nunca escrita en la página, queda en el log), «Generar otra clave», «Probar búsqueda» y la guía paso a paso para crear la función en Amiba con la descripción de la función, la del parámetro `consulta` y el texto sugerido para las instrucciones del agente, listos para copiar.
- MCP: `connectors_get`/`connectors_list` agregan `amiba_chat.products_search` (estado, URL, encabezado y textos sugeridos, nunca la clave), `connectors_update` cambia `products_search` y `connectors_rotate_token` rota la clave de `amiba_chat`. «Mostrar clave» y «Probar búsqueda» quedan sin herramienta, con la exención documentada en `docs/operations/mcp.md`.
- Documentación: `docs/operations/connectors.md#amiba-product-search` (cómo llama Amiba a una función, contrato, negativas, límites y lo que falta verificar con un bot real).
- **Revisión de Claude Ship:**
  - La búsqueda ya no pierde productos viejos en catálogos grandes: revisa todas las filas que deja pasar el filtro de SQL (de a 200, hasta 5000), no solo las 300 más nuevas; una palabra corta como «anana» dejaba pasar casi todo el catálogo. «no», «si» y «mas» ya no cuentan como palabras de búsqueda.
  - `more_url` lleva `?q=` solo si la búsqueda del catálogo encuentra ese texto; si no, es el catálogo completo (antes el bot podía mandar a una búsqueda vacía).
  - Una consulta sin palabras para buscar (solo emojis, una letra o un número suelto) sigue mostrando los productos más nuevos, pero la nota le dice al modelo que no son coincidencias.
  - Los productos con variantes muestran el precio anterior en oferta: `before_price_text` es el de la variante más barata y cada variante en oferta dice «(antes Gs. …)».
  - Una caída de la base de datos o del caché al buscar la clave o contar el límite responde el JSON 503 `unavailable`, no la página de error.

## 1.6.1 - 2026-12-03

- **Odoo: «Volver a emparejar».** Al guardar otra dirección o base de Odoo con vínculos existentes, el panel pregunta si es otro Odoo (re-emparejar) o el mismo (conservar). Botón «Volver a emparejar» en Estado, con confirmación y cantidades: borra los vínculos de productos, variantes y clientes y olvida el registro en Odoo de los pedidos y consultas enviados (no se reenvían), y vuelve a emparejar por SKU; no borra nada de la web ni escribe en Odoo. Rechaza si hay una sincronización o un envío a Odoo en curso. Queda registrado (fecha, quién, motivo). MCP: `odoo_rematch` (con `confirm: true`) y aviso `odoo_links_kept` en `connectors_update`.
- **Pedidos: «Copiar enlace del pedido»** en el detalle del pedido: copia el mismo enlace del correo de confirmación (se pide al servidor al hacer clic, el token no queda en la página), para mandarlo por WhatsApp cuando el correo no sale. Cada copia queda en el log.
- **Correo configurado en el servidor (.env):** Admin > Email, el Dashboard, `mail:test` y `cms_capabilities` muestran el estado real (SMTP host:puerto o Brevo por `BREVO_API_KEY`, sin secretos) en vez de «apagado»; el correo de prueba sale también con solo `.env`. La precedencia no cambia: gana el panel si está completo.
- **Revisión de Claude Ship:**
  - «Volver a emparejar» ya no borra el registro de los pedidos y consultas enviados: quedan «enviados» sin el id de la base anterior y marcados `previous_database`, así un pedido por transferencia o efectivo (que se encola al crearse y otra vez al marcarse pagado) no se manda a la nueva base. El pedido muestra «Se envió a la base de Odoo anterior (S00042)» sin «Abrir en Odoo», y la confirmación cuenta como enviados solo los que de verdad se enviaron (los en espera o con error se vuelven a mandar).
  - Re-emparejar y `odoo:send-outbox` comparten un lock (`OdooOutbox::LOCK`, tomado por cada envío): no se re-empareja mientras un pedido viaja a Odoo (sería guardado con el id de la base anterior) ni se envía durante el re-emparejado.
  - «Guardar y probar» con re-emparejado conserva el recordatorio de revisar lista de precios, almacén, producto de envío y equipos; el error del botón de re-emparejar aparece una sola vez (en Estado).
  - Correo por `.env`: `MAIL_MAILER=smtp` sin `MAIL_HOST` (Laravel completa `127.0.0.1:2525`) ya no cuenta como configurado; los errores ocultan también `MAIL_PASSWORD` y el usuario y la clave de `MAIL_URL`; el nombre de remitente «Laravel» (APP_NAME por defecto) no completa la tarea del Dashboard.
  - «Copiar enlace del pedido» queda sin herramienta MCP a propósito, con la exención y su motivo en `docs/operations/mcp.md` (el enlace es la llave del pedido y las claves MCP de solo lectura leen todos los pedidos).
- **Segunda revisión de Claude Ship:**
  - «Volver a emparejar» vacía también los ids de Odoo de Funciones (lista de precios, almacén, producto de envío, equipos y categoría o etiqueta del filtro): eran de la base anterior y la corrida del catálogo y los envíos arrancan en menos de un minuto. Los mensajes piden elegirlos de nuevo después de probar la conexión.
  - Guardar una dirección de Odoo después de haberla vaciado vuelve a preguntar si es otro Odoo cuando quedan vínculos de la base anterior.
  - Correo por `.env`: `MAIL_MAILER=failover` o `roundrobin` cuenta como configurado solo si alguno de sus mailers entrega (el `failover` de Laravel por defecto es el SMTP de ejemplo y después el log).
  - «Copiar enlace del pedido» admite hasta 30 pedidos por minuto por usuario.

## 1.6.0 - 2026-11-30

- Conector **Odoo** (Conectores › Gestión del negocio), con tres funciones que se prenden por separado: catálogo Odoo → web (productos, variantes, precios, stock por almacén e imágenes; filtro por publicados/categoría/etiqueta; «mantener lo cargado a mano» u «Odoo manda»; los productos nuevos entran como borrador), pedidos web → Odoo (`sale.order` con su cliente, en presupuesto o confirmado; al pagarse o, con transferencia/efectivo, al crearse) y formularios de contacto → CRM (`crm.lead` con fuente y medio).
- Conexión desde el panel: dirección, base, usuario y API key cifrada y atada al dominio (nunca se vuelve a mostrar), «Probar conexión» con versión, transporte (JSON-2 en Odoo 19+, XML-RPC antes), apps instaladas y permisos, y un mensaje claro por cada falla (plan sin API, base inexistente, clave vencida, versión < 16…). Lista blanca de modelo+método: la web nunca borra ni edita el catálogo de Odoo.
- Todo lo que va a Odoo pasa por una cola propia (`odoo_outbox`): si Odoo no responde, el pedido y la consulta se guardan igual y se reintentan (1, 5, 15, 60 y 240 min, hasta 8 intentos). El pedido muestra «Enviado (S00042)», pendiente o el error con «Reintentar»; el detalle del conector, los contadores y «Reintentar los que fallaron».
- Avisos en la tarjeta y en el detalle, sin depender del correo: API key por vencer (14 días antes) o vencida, «Odoo no responde» tras `cms.odoo.failing_runs_before_alert` sincronizaciones fallidas seguidas, envíos con error; «Importando: N de M» durante la primera importación.
- Comandos `odoo:sync-catalog` y `odoo:send-outbox`, programados cada minuto; tablas `odoo_links`, `odoo_sync_cursors` y `odoo_outbox`.
- Catálogo: lo que sale del filtro en Odoo pasa a borrador y, si estaba publicado, se vuelve a publicar cuando vuelve; los datos del pedido (entrega, pago, nota del cliente) van en una línea de nota del pedido, sin tocar los términos y condiciones de la empresa.
- Catálogo en el idioma del sitio: nombres, descripciones y variantes se leen con el `lang` de Odoo que corresponde al idioma base (es → es_PY, es_419, es_ES…), elegido entre los idiomas activos que guarda «Probar conexión»; si Odoo no tiene ese idioma activo, el panel avisa que llegarían en inglés. Servicios y combos no se traen nunca (ayuda bajo «Qué productos traer»): si un producto vinculado pasa a servicio o combo en Odoo, queda como borrador.
- La API key de Odoo vence en 3 meses como mucho en Odoo 18 y 19: el aviso de 14 días vale para todas las versiones. El producto de envío tiene que ir sin impuesto o con precio con impuesto incluido; si no, el pedido muestra «El total en Odoo es distinto».
- Si la última «Probar conexión» falló, el conector deja de verse «Conectado»: estado nuevo `failing` («Con error», en rojo) en la tarjeta, el detalle y MCP, con el motivo y la fecha de la última prueba buena. Cambiar solo el usuario, la API key o la forma de conexión conserva las listas de Funciones hasta la próxima prueba buena, y guardar Funciones nunca borra lo ya elegido.
- Las oportunidades del CRM y los pedidos se crean sin vendedor (`user_id` en falso): Odoo ya no pone al usuario de la integración (ni, en los pedidos, al vendedor del cliente, que con un usuario «solo sus documentos» hacía fallar el pedido); el equipo de ventas elegido se mantiene.
- En el pedido, mientras el envío a Odoo espera el próximo intento, los administradores tienen «Reintentar ahora» (también `odoo_retry` por MCP): lo manda en el próximo minuto sin sumar intentos.
- MCP: `connectors_list`/`connectors_get` devuelven `odoo_status` (conexión, resultado de la última prueba, idioma del catálogo, funciones, última corrida del catálogo, cola, días para vencer la key) sin la API key; `connectors_update` cambia también la conexión, con las mismas reglas que el panel, y `odoo_test`, `odoo_sync` y `odoo_retry` son «Probar conexión», «Sincronizar ahora/todo» y «Reintentar»; el requisito `odoo_credentials` dice si falta configurar, si falta probar, si funciona o si la última prueba falló.
- Documentación: `docs/operations/odoo.md` (requisitos, API key, funciones, idioma, cola, comandos, MCP, seguridad, lo ya confirmado contra Odoo 18 y 19 y lo que falta verificar en un Odoo real).
- Correcciones de la revisión: renovar la API key sin probar ya no trae el catálogo en inglés (se conservan los idiomas de la misma base); cuando un flujo del catálogo se pone al día, la corrida siguiente relee una vez los 5 minutos anteriores a su cursor, así un guardado en Odoo que terminó después de leerse no se pierde; cambiar el filtro, quién manda, el almacén, el idioma o un precio fijo de la lista (en el panel, por MCP o en Odoo) vuelve a leer todos los productos; se leen todos los ítems de la lista de precios (antes, los primeros 1000) y elegir «lista de precios» sin elegir cuál lo dice así; «Sincronizar todo» y «Sincronizar ahora» apretados durante una corrida ya no se pierden; un pedido cancelado en la web antes de llegar a Odoo no se crea allá (ni se confirma uno ya creado); una lista de opciones cortada en 200 o que el usuario no puede leer acepta el id escrito a mano.
- Con JSON-2 (Odoo 19+), «Probar conexión» comprueba que la API key sea del mismo usuario que el login (`res.users.context_get`); una key de otro usuario se rechaza como credenciales inválidas.

## 1.5.1 - 2026-11-30

- Fechas en la zona del sitio: la base sigue guardando UTC y el panel, el sitio público, el correo de contacto y los listados muestran la hora local (`App\Support\SiteTime`). Nuevo ajuste Ajustes › General «Zona horaria» (`site_timezone`, lista de zonas válidas, editable por MCP); su valor inicial sale de `APP_DISPLAY_TIMEZONE` (por defecto `America/Asuncion`) y una migración lo agrega a las instalaciones existentes sin tocar datos.
- Lo que se escribe en los formularios (publicación y vencimiento programados de páginas y entradas, vencimiento de claves MCP) se interpreta en la zona del sitio y se guarda en UTC; los valores con desplazamiento explícito (`Z`, `-03:00`) lo conservan. Las fechas sin desplazamiento enviadas por MCP a `content_publication` ahora también se leen en la zona del sitio. El calendario editorial y los filtros por día de los envíos usan el mes y el día locales.
- `TRUSTED_PROXIES` (vacío = ninguno, `*` o lista de IP/CIDR) habilita `X-Forwarded-*` de Cloudflare, túneles y balanceadores vía `config/trustedproxy.php` y `trustProxies` en `bootstrap/app.php`, compatible con `config:cache`; sin eso el admin detrás de un proxy HTTPS cargaba sin estilos.
- Correcciones de la revisión: `content_publication` por MCP convierte la fecha a UTC antes de validar que sea futura (una hora cercana escrita en la zona del sitio ya no se rechaza); una fecha como `01-12-2026` ya no se confunde con un desplazamiento y se guarda en la hora correcta; un snapshot con `created_at` inválido ya no rompe Herramientas de desarrollo (muestra «N/A»); el historial de versiones de código personalizado y la revisión de snapshots muestran la hora local; la lista de zonas se arma una vez por proceso. `.env.example` y la doc piden nombres de zona actuales (los alias viejos caen en `America/Asuncion`).
- Docs: `docs/concepts/time-zones.md`, despliegue en cPanel y droplet, ajustes, MCP y `.env.example`; pruebas `SiteTimezoneTest` (ida y vuelta del formulario) y `TrustedProxiesTest`.

## 1.5.0 - 2026-11-26

- Ajustes › Email: además de Brevo, cualquier servidor SMTP (servidor, puerto, cifrado TLS/SSL/ninguno, usuario, contraseña cifrada que nunca se vuelve a mostrar, remitente). «Enviar correo de prueba» usa lo guardado y muestra el error real del servidor sin secretos; el último error de envío queda visible hasta que sale un correo. Los sitios que ya enviaban con Brevo siguen igual.
- Vender sin correo: `CheckoutReadiness` ya no exige el envío de emails. Sin correo activo, Ajustes › Tienda, Pagos y envíos y Pedidos muestran un aviso; la página de confirmación muestra número de pedido, instrucciones de pago y el enlace sin prometer un email; los avisos de pedidos, Meta y formularios se omiten con una línea en el log y nunca bloquean.
- MCP: `cms_capabilities.mail` informa proveedor, estado y último error sin secretos; `settings_get`/`settings_list` siguen ocultando la clave de Brevo y la contraseña SMTP.
- Documentación: `docs/operations/email.md` y `docs/shop/checkout.md#sin-email`.

## 1.4.0 - 2026-11-26

- Tienda opcional (`shop.mode`: apagada, catálogo o venta online), apagada por defecto y activable desde el panel: productos con variantes, categorías, stock e imágenes; carrito, checkout como invitado y pedidos.
- Medios de pago: Bancard vPOS 2.0 (cobro, confirmación, anulación automática de cobros con monto distinto, devolución y «marcar como resuelto» con nota), transferencia y contra entrega. Envío fijo por zona y retiro gratis. El stock se descuenta al pagar; `CheckoutReadiness` impide vender sin medio de pago ni forma de entrega.
- Sección **Conectores**, siempre visible y agrupada por tipo: catálogo de Meta por feed XML con token (regeneración programada y al cambiar el dominio, imágenes JPEG para Meta), Pixel de Meta + API de Conversiones (eventos compartidos por `event_id`, datos de contacto con SHA-256), «Conectar con Facebook» (v2, a través de RugerTek Connect, que entrega el token al sitio por un POST firmado y no lo guarda; publicación incremental con `items_batch` y chequeo diario con aviso de reconexión) y chatbot de Amiba (nivel 1).
- MCP: herramientas de tienda, pedidos y conectores, sin devolver nunca tokens ni la URL del feed.
- Documentación: `docs/shop/*` y `docs/operations/{connectors,meta-pixel,ruweb-connect}.md`.

## 1.3.2 - 2026-10-11

- Las pruebas declaran el perfil requerido por los editores visuales y ejecutan los contratos compartidos en Full y Essential, sin imponer un perfil global ni depender de la elección local del proyecto.
- Los contratos de Git usan repositorios privados temporales; las verificaciones de assets usan fixtures de Vite y conservan la cobertura de convenciones, perfiles y aislamiento sin depender del historial ni del build local.
- Documentada la selección explícita de perfiles en pruebas y el requisito del ejecutable de Git para sus fixtures, incluso en copias del proyecto sin `.git`.

## 1.3.1 - 2026-10-11 (ba7537e)

- El chequeo de convenciones y el hook pre-commit rechazan nuevos editores visuales en Essential sin una justificación explícita por archivo; conservan los editores heredados y permiten los nuevos en Full.
- La detección distingue adiciones, cambios existentes e índice de Git; documentación, skill de revisión y pruebas cubren excepciones, renombres y formularios operativos.

## 1.3.0 - 2026-10-11 (a36a9de)

- `cms:install` pregunta por el perfil Full/Essential (también `--profile`), lo guarda en la configuración versionada y limpia los cachés de configuración y rutas.
- El administrador inicial y los usuarios nuevos requieren un nombre de usuario único y normalizado; el perfil permite cambiarlo sin borrarlo. El ingreso acepta nombre de usuario o email.
- La reinstalación y el seeder conservan las credenciales de una cuenta existente; pruebas de instalación y documentación cubren los nuevos requisitos.

## 1.2.0 - 2026-10-11 (3a3383e)

- MCP con paridad de Live Editor: `pages_update` / `posts_update` editan en vivo (administradores) con semántica de parche; `pages_delete` / `posts_delete`, `taxonomies_*`, `redirects_*`, `not_found_*`, `settings_reset`, `submissions_delete` y la elección de portada por `settings_update`. Panel y MCP comparten `TaxonomyOperations`, `RedirectOperations`, `PageOperations::delete` y `ContentDeletion` (los borrados limpian enlaces de menú y reportan traducciones en `warnings`).
- Seguridad y contenido: los menús rechazan enlaces `javascript:`/`data:` y neutralizan los antiguos; el menú público oculta destinos no publicados; los slugs de página exigen formato URL y no pueden empezar por rutas del sitio (y `administracion` ya no queda bloqueada); el texto enriquecido no admite imágenes externas; las escrituras MCP rechazan campos fuera del esquema del template.
- MCP explícito para agentes: `warnings` también para texto enriquecido; mensajes y rutas de error completos (bloques de composición, 404/403 sin texto, revisión ya decidida, idioma base); revisiones estables en menús y ajustes; `cms_schema` genera ejemplos válidos desde el esquema; `media_list` respeta `fields`; URLs de vista previa/subida con el origen del sitio.
- Historial: un guardado sin cambios ya no impide guardar el estado previo en la primera edición real (contenido sin historial conservaba solo el resultado); las redirecciones nuevas devuelven sus contadores.
- 404: las sondas `/.well-known/*` (clientes MCP buscando OAuth en cada conexión) reciben un 404 JSON mínimo y ya no llenan el monitor de 404.
- Docs y skills: nueva guía `docs/operations/mcp-surface.md`, regla 11 (todo es operable por MCP), perfil `essential` y pasos MCP en todas las skills de creación; `McpSurfaceContractTest` falla si una herramienta, colección o ajuste queda sin superficie MCP o sin documentar.

## 1.1.0 - 2026-10-10 (6906790)

- MCP: autenticación exclusivamente por API keys; se eliminan OAuth, sus rutas de autorización/token/discovery, modelos, configuración y tablas del starter.
- Panel MCP: conexión con URL y bearer key, sin client ID/secret ni conexiones OAuth en Perfil; login, usuarios, permisos, 2FA y recuperación permanecen operativos.
- Pruebas y documentación: contrato actualizado y aceptación HTTP aislada en full/essential para claves válidas, ausentes, inválidas, expiradas y revocadas, permisos, panel, 2FA y recuperación; los tokens OAuth anteriores requieren reemplazo por una API key.

## 1.0.1 - 2026-10-10 (697f997)

- MCP: los rechazos de permisos (alcance de la credencial, rol o permiso de Custom Code) responden HTTP 200 con JSON-RPC `-32003` y `error.data.reason`, en lugar de `-32603`/HTTP 403, que los clientes mostraban como fallo interno o de transporte. REST mantiene 403.
- Historial editorial: cada operación registra una única versión de su resultado (más el estado previo si faltaba); los guardados internos, medios y taxonomías ya no generan versiones intermedias.
- MCP: `pages_create_draft`, `pages_update_draft` y `content_propose` devuelven `warnings` (`markup_removed`) con el marcado HTML descartado por la sanitización, en lugar de un éxito silencioso.
- MCP: los errores de validación (`-32602`) nombran en `error.message` los campos a corregir, porque muchos clientes solo muestran el mensaje al agente; `error.data` conserva el detalle completo.
- MCP: `settings_update` con una clave inexistente responde «Setting not found.» (404) en lugar de presentarla como de solo lectura.
- Páginas y posts: reenviar el mismo contenido JSON con otro orden de claves (MySQL las reordena) ya no cuenta como cambio ni actualiza `updated_at`.
- Docs: contrato de rechazos, avisos de sanitización, versiones por operación y semántica de `revision` como huella de contenido (ciclo A → B → A).

## 1.0.0 - 2026-10-10 (9385e18)

- MCP valida argumentos requeridos, tipos JSON y límites anunciados antes del dispatcher; getters sin selector devuelven diagnósticos recuperables por campo en lugar de errores 500.
- Candidato final probado con PHP 8.3 real, recorridos acumulados y piloto Codex conectado desde el panel en ambos perfiles; guía de operación/recovery y criterios comparativos de SEO/rendimiento reproducibles.

## 0.54.2 - 2026-10-10 (2b65a27)

- Snapshots excluyen y limpian recibos operativos, credenciales y claims de notificación; conservan historial portable sin reactivar envíos, permisos ni código personalizado.
- Restauración valida nuevamente HTML, medios y uploads, e importa medios antes de contenido aunque el manifest antiguo declare otro orden; archivos manipulados con checksums válidos no eluden los controles.
- Corregido el overflow móvil de las pestañas de Developer tools; documentados actualización con limpieza de vistas, transición de perfiles y recuperación conjunta de código, base y archivos.
- E2E-10 aprobado con actualización real desde 0.47.0, instalación limpia, MySQL/HTTP/navegador, snapshots actuales/anteriores y rollback demostrado; suite de 542 pruebas y revisión independiente, con evidencia y límites explícitos.

## 0.54.1 - 2026-10-10 (14b2a78)

- Corregidos retorno y validación de Seguridad, conservación de ámbito/vencimiento de claves y estado de claves vencidas; credenciales de un solo uso y tokens OAuth se entregan sin caché.
- Corregida la exclusión CSRF del intercambio OAuth para Laravel 13; consentimiento conserva su protección, MCP anuncia la versión real, acepta ping y diagnostica tipos RPC inválidos sin alterar permisos ni errores legacy.
- Recuperación y operación documentadas con límites, revisiones y reintentos; E2E-09 real en full/essential verifica identidad, 2FA, OAuth del servidor, Codex con API key, revocación, recuperación, paridad y estado asíncrono.
- Fase 9 aceptada por decisión explícita del propietario con prueba real de Claude aplazada y no certificada; login OAuth de clientes sin certificar y gates de fases posteriores conservados.

## 0.54.0 - 2026-10-10 (45ae4aa)

- Gestor de Custom Code versionado para HTML/CSS/JavaScript en ambos perfiles, con operaciones compartidas panel/REST/MCP, permiso administrativo y scope específicos, propuestas separadas de la activación exacta, revisiones y auditoría.
- Destinos estables por entidad e idioma, inclusión/exclusión con prioridad de exclusión y diagnóstico de referencias eliminadas; una evaluación por documento conserva posiciones y orden, sin ejecutar código en admin ni previews ordinarias.
- Prueba ejecutable explícita en documento separado, diagnóstico de duplicaciones con integraciones dedicadas y apagado global por CLI/configuración independiente del frontend; snapshots conservan versiones inactivas sin recuperar permisos ni recibos.
- E2E-08 real sobre MySQL/HTTP/Chromium en full y essential verifica selección, ejecución única, permisos, concurrencia, borradores y recuperación de layout; evidencia responsive y huellas exactas, suite completa, regresiones y revisión independiente aprobadas.

## 0.53.0 - 2026-10-10 (c7a7f13)

- Páginas HTML y lienzo sobre la misma entidad Page conservan SEO, idioma, publicación, historial y previews; composición ordenada combina fragmentos, callouts y acordeones registrados sin convertirlos a controles visuales.
- Contrato DOM independiente del rich text conserva markup admitido y medios por ID, elimina ejecución editorial y limita complejidad; vocabulario CSS precompilado permite cambiar composición e interacción sin reconstruir assets.
- Operaciones compartidas saneadas, propuestas sobre publicado, huellas de copy por identidad estable, restauración y protección de medios históricos preservan permisos, revisiones y traducciones en ambos perfiles; el panel completo comunica compatibilidad y evita conversiones genéricas.
- E2E-07 sobre MySQL/HTTP/navegador reales verifica composición responsive, traducción inglesa distinta, ejecución editorial bloqueada, interacción sin rebuild, revisión/restauración y transición entre perfiles; regresiones de operación editorial y MCP quedan registradas con evidencia saneada.

## 0.52.0 - 2026-10-10 (b2df53a)

- Bandeja por MCP con búsqueda/listado/detalle, asignación, estados, notas y reintento de notificaciones mediante operaciones compartidas con el panel; formularios y campos siguen definidos por código, sin configurar destinos desde la bandeja.
- Seguimiento exclusivo de credenciales full y roles admin/editor en ambos perfiles, lecturas sin mutaciones, resultados acotados recuperables y diagnóstico de entrega sin secretos del transporte.
- Revisiones, recibos idempotentes y auditoría por actor protegen notas y reenvíos concurrentes; claims de entrega y fallos de cola después del commit conservan estados recuperables.
- E2E-06 en completo y esencial verifica anti-spam completo, MySQL/HTTP/navegador/worker reales, cuatro fallos, recuperación al buzón aislado y ausencia de entregas repetidas, con regresiones de formularios y MCP.

## 0.51.0 - 2026-10-10 (cabf2b0)

- Flujo editorial compartido entre panel y MCP: propuestas completas, revisión de una versión exacta, comentarios con autoría, historial/diff recuperable y restauración explícita como borrador o propuesta.
- Revisiones obligatorias y reintentos durables en operaciones editoriales nuevas protegen cambios concurrentes; un editor puede pedir revisión sin modificar lo publicado y sólo el administrador asignado aprueba.
- Previews revocables quedan fijadas a versiones inmutables con vencimiento y sin caché; la aprobación conserva programación/retiro y MCP permite configurar caducidad con permisos administrativos.
- E2E-05 en ambos perfiles con HTTP/MySQL y navegador anónimo, regresiones acumuladas y revisión independiente verifican conflictos de base, asociaciones actuales, roles, autoría y recuperación Unicode.

## 0.50.0 - 2026-10-10 (35494a6)

- Panel esencial operativo con búsqueda, estado real de publicación, historial/diff y preview autenticada para páginas, posts y colecciones registradas; la edición editorial continúa por agentes.
- Essential conserva cuentas, accesos MCP, ajustes e integraciones, biblioteca y bandeja, y bloquea editores especializados y herramientas avanzadas; su build no descarga Live Editor ni TinyMCE.
- Las pantallas de medios y ajustes se adaptan a móvil; los accesos de navegación y la barra pública respetan las capacidades sin cambiar datos ni permisos al volver a Full.
- E2E-04 prueba instalación, primer administrador, usuario/credencial y cliente real Codex Sol 6.1; regresiones acumuladas, cambio de perfil y revisión independiente cierran el carácter experimental del panel esencial.

## 0.49.0 - 2026-10-10 (d4c795f)

- MCP amplía descubrimiento, idiomas, traducciones, programación y previews con revisiones explícitas, reintentos de creación y respuestas acotadas; ambos perfiles comparten las mismas herramientas.
- Subidas multipart y metadatos de medios reutilizan el pipeline del panel, con permisos temporales, reintentos durables, borrado protegido y recuperación segura ante rollback.
- Posts, menús y ajustes comparten operaciones con identidad explícita; layout/contacto/SEO conservan una fila canónica y una allowlist validada sin secretos.
- El sitemap refleja publicación programada y cambios actuales; el header resuelve sus menús por ubicación e idioma, comprobado en E2E bilingüe real con MySQL y navegador.

## 0.48.0 - 2026-10-10 (448c6af)

- **Perfiles de administración:** configuración versionada `full`/`essential`, completo por defecto y diagnóstico explícito ante valores inválidos; el perfil esencial continúa experimental sin convertir datos ni permisos.
- **Descubrimiento común:** comando local y herramienta/endpoint MCP informan perfil, capacidades, esquemas y compatibilidad visual; ambos perfiles conservan el mismo catálogo y autorización por identidad/scope.
- **Entrega según perfil:** AGENTS, skills y convenciones exigen editores especializados sólo en completo; rutas, enlaces y assets distinguen el editor de los controles operativos compartidos.
- **Aceptación de fase 2:** dos agentes reales construyeron la misma sección en copias full/essential; MySQL, formularios HTTP, navegador, publicación, medios, caches y transiciones sin pérdida quedan documentados con fixture determinista y regresiones acumuladas.

## 0.47.2 - 2026-10-10 (59716ab)

- **Operaciones de páginas compartidas:** panel, REST y MCP delegan guardado y publicación en un servicio con validación común, identidad explícita, permisos, bloqueo y transacciones; se conservan parches y propuestas editoriales existentes.
- **Autoría y reintentos:** la sesión no reemplaza al actor de la operación en historial/revisiones, y un rollback no elimina el registro de un reintento confirmado; se cubren conflictos, slugs por idioma y rechazos sin mutación.
- **Aceptación de fase 1:** regresiones funcionales y E2E-00/01 sobre MySQL aislado verifican panel, MCP sin cookies, publicación pública y equivalencia REST.

## 0.47.1 - 2026-10-10 (0aa7236)

- **Errores de herramientas MCP:** los rechazos HTTP de los controladores se devuelven con `isError: true`, conservando el diagnóstico; se verifica el rechazo de ajustes no permitidos y recursos inexistentes sin mutación.
- **MCP, correcciones de fase 0:** se corrigen los esquemas de herramientas sin argumentos, la paginación explícita y estable y la identificación de idioma/grupo de traducción; la creación valida idiomas instalados y slugs por idioma.
- **Edición segura:** los parches de contenido conservan claves omitidas, reemplazan listas y permiten eliminar claves explícitamente; las escrituras se protegen con transacción y bloqueo. Se rechaza editar publicaciones por la herramienta de borradores para evitar despublicaciones accidentales.
- **Ajustes protegidos y regresiones:** MCP oculta valores de tipo contraseña; se añaden pruebas funcionales y un recorrido HTTP con MySQL aislado para descubrimiento, contenido, permisos, panel, publicación y formularios con cola y correo local.

## 0.47.0 - 2026-10-10 (f337e7d)

- **Seguridad de cuentas y acceso:** intercambio OAuth atómico y limitado, recuperación sin enumeración, confirmación del nuevo email y revocación de credenciales al cambiar identidad. Se incorporan segundo factor TOTP, códigos de recuperación, gestión de sesiones y claves MCP con nombre, permisos, vencimiento y revocación individual.
- **Formularios y seguimiento:** reCAPTCHA valida acción, puntuación y dominio; el token firmado vincula tiempo, formulario, página publicada e idioma. Las notificaciones salen por cola con reintentos y estados visibles; la bandeja añade responsables, estados, notas internas, filtros y reenvío manual.
- **Medios protegidos:** los SVG se validan estructuralmente antes de almacenarse y se bloquea la eliminación de archivos referenciados por contenido, ajustes traducidos, versiones o borradores recuperables. La biblioteca muestra sus usos y la limpieza de huérfanos comparte esas protecciones.
- **Historial y revisión editorial:** páginas y posts conservan versiones completas restaurables, diferencias y borradores de recuperación local y remota. Los editores proponen cambios sin alterar publicaciones; un administrador asignado revisa la versión exacta, con comentarios y protección frente a conflictos, también en MCP.
- **Programación y traducciones:** calendario y vencimiento de publicaciones, enlaces de vista previa revocables y temporales para versiones concretas, y comparación de cambios del idioma base con aprobación por campo, incluidas eliminaciones en listas.
- **Integración y operación:** snapshots conservan el historial y limpian credenciales, enlaces, borradores y entregas interrumpidas; se actualizan contratos, interfaz y etiquetas ES/EN, con pruebas de concurrencia OAuth, permisos, recuperación y flujos completos.

## 0.46.1 - 2026-10-10 (f0b5fab)

- Corregido el binding de modelos en las rutas MCP REST de medios, páginas, posts y menús: se autentica el token antes de resolver el registro y los IDs inexistentes devuelven 404. GET/PATCH de medios y las herramientas RPC admiten metadatos por `locale`, con fallback al texto base; las policies usan al propietario del token. Se añaden pruebas REST con token real para lectura, actualización, idiomas y permisos.

## 0.46.0 - 2026-10-06 (e7103ed)

- Alt y título traducibles por idioma para un mismo archivo: textos base compatibles con los medios existentes, traducciones por campo con fallback y sin duplicar imágenes.
- La librería incorpora un selector de idioma, conserva borradores al cambiar de idioma y guarda todas las traducciones juntas. Los errores mantienen los cambios y se confirma antes de descartarlos.
- Las imágenes públicas resuelven el alt por idioma y los selectores del Live Editor muestran los metadatos del idioma del contenido. La búsqueda incluye textos traducidos; las traducciones viajan en snapshots y registran revisiones del medio.
- Se documenta la diferencia entre elegir otra imagen por idioma y traducir sus metadatos, con pruebas de backend, restauración y borradores del editor.

## 0.45.1 - 2026-10-06 (ac57e53)

- Activar el correo sin una clave Brevo efectiva conserva el transporte configurado en `MAIL_MAILER`, evitando forzar Brevo con credenciales vacías. Se respeta la prioridad de la clave de Ajustes sobre la configuración del entorno y se ignoran claves que solo contienen espacios.
- Pruebas de selección de transporte y notificaciones sin `Mail::fake()` verifican el fallback local, la prioridad de claves y el registro de fallos sin marcar como notificado un envío fallido. Se actualiza el contrato de notificaciones.

## 0.45.0 - 2026-10-05 (ea594c6)

- El admin bar del frontend incorpora «Crear nuevo…» con Página y Post. El desplegable funciona con clic, táctil y teclado; cierra con Escape, clic fuera o al salir el foco, sin cargar el bundle del admin.
- Las colecciones se registran en `cms.collections` con modelo, etiqueta traducida y ruta de creación. El menú muestra solo rutas existentes y colecciones permitidas por la policy del usuario; el starter incluye únicamente el blog.
- Crear contenido desde el frontend conserva la URL de origen en el formulario, el editor y los cambios de idioma. Se mantienen las validaciones de retorno al mismo sitio y el admin bar sigue oculto en el preview.

## 0.44.0 - 2026-10-05 (164f7af)

- El login acepta nombre de usuario o email en un solo campo, con autocompletado de credenciales. Los envíos anteriores por email siguen funcionando y ambos identificadores comparten el límite de intentos por cuenta e IP.
- Username opcional y único, editable desde Perfil y desde Usuarios, normalizado a minúsculas. Las cuentas existentes conservan el acceso por email; el listado de usuarios muestra y busca también el username.
- Se mantienen contraseña, recordar sesión y recuperación por email. Se documentan los identificadores admitidos y se prueban acceso, validación, duplicados y bloqueo de intentos alternando ambos alias.

## 0.43.0 - 2026-10-05 (f6a4ebd)

- Los cuatro templates usan panel redimensionable, acordeones accesibles, confirmaciones con foco retenido y «Ver en vivo» en móvil. Los ítems repetidos mantienen identificadores únicos, etiquetas y avisos después de reordenarse.
- Los errores aparecen junto al campo y abren su pestaña y acordeones. «Sin cambios» habilita guardar una traducción revisada; el reordenado y la normalización inicial de TinyMCE no dan por revisado texto pendiente ni producen avisos falsos.
- Títulos con resaltado por selección y párrafos con presets mínimos de TinyMCE, sanitizados al guardar y renderizar. Las imágenes vacías muestran su placeholder sin asignarlo como contenido; se corrigen controles sin efecto y etiquetas sin traducir.
- Los CTA de portada incluyen destino semántico y apertura en otra pestaña. El selector compartido de enlaces incorpora búsqueda por título, insensible a acentos, navegación por teclado y estado sin resultados; la regla queda documentada para futuros editores.
- Se conserva el origen al cambiar de idioma o crear traducciones, se guardan correctamente los repetidores vacíos y se preservan las secciones inactivas y los datos hermanos al actualizar contenido.

## 0.42.0 - 2026-10-05 (faed2ee)

- El preview del Live Editor oculta el admin bar y su espacio superior; bloquea enlaces, ventanas nuevas y envíos de formularios sin interferir con acordeones o sliders. Se evita abrir otro editor dentro del preview y se permite refrescar `about:srcdoc`.
- Páginas y posts reservan el contenido en la base de datos mientras se editan, con renovación, liberación al salir y expiración a los dos minutos sin conexión. Otra sesión recibe un aviso con el nombre del editor; guardar o eliminar exige el token vigente.
- Si se pierde el bloqueo, se deshabilita guardar y se conservan los cambios locales y el aviso al salir. Las respuestas antiguas del preview no sustituyen la más reciente y los cambios hechos durante un guardado siguen pendientes.
- Los bloqueos temporales quedan fuera de los snapshots. Se documenta el contrato compartido y se agregan pruebas de exclusividad, expiración, navegación y recuperación del editor.

## 0.41.0 - 2026-09-13 (5c96887)

- Nuevas pestañas **Redirecciones** y **Monitor 404** en Developer tools (solo admins) con las reglas 301/302 del sitio y los 404 que las alimentan. Un sitio que reemplaza a otro hereda sus enlaces: los marcadores, los backlinks y las URLs indexadas del sitio viejo tienen que aterrizar en la URL nueva y no en un 404. Va en Developer tools y no en el menú principal porque es una herramienta de migración, no contenido del día a día. Las reglas y el monitor son pestañas separadas: una se edita, la otra se consulta.
- La importación CSV queda plegada en un acordeón —se usa una sola vez, al migrar— para que el alta manual, que es el caso frecuente, ocupe el ancho completo. El acordeón se abre solo si la subida vuelve con error.
- Las reglas se resuelven en un único punto (`App\Support\RedirectResolver`) desde dos entradas: el middleware `redirects` sobre las rutas públicas —para que una regla gane sobre una URL que todavía resuelve— y el render de `NotFoundHttpException` en `bootstrap/app.php` para las rutas que ya no existen. Sólo `GET`/`HEAD`, sólo reglas activas, y las rutas de `cms.redirects.ignore_paths` (panel, `mcp`, OAuth, `storage`, `build`, `/up`) quedan fuera.
- `source_path` se guarda siempre normalizado (barra inicial, sin barra final, sin query ni fragmento), así que pegar la URL absoluta del sitio viejo crea la misma regla que escribir la ruta. La query string entrante se arrastra al destino cuando la regla no trae una propia, para no perder los parámetros de campaña en el 301.
- Se rechazan las reglas que hacen bucle: origen igual al destino, y destino cuya ruta ya redirige de vuelta al origen. La portada no se redirige desde esta pantalla.
- Monitor 404: una fila por ruta inexistente con contador, referencia y última visita, y una acción **Redirigir** que precarga el formulario con esa ruta. Ese es el flujo previsto tras una migración: publicar, esperar tráfico y redirigir lo que efectivamente lo recibe. Se apaga con `CMS_MONITOR_NOT_FOUND=false`.
- Importación masiva por CSV (`source_path`, `target_url`, `status_code`, `is_active`), con detección de delimitador, actualización de las filas existentes y resumen de creadas/actualizadas/omitidas en vez de abortar ante una fila inválida. Incluye descarga del CSV de ejemplo.
- Nuevo bloque `cms.redirects` en el registro (`status_codes`, `monitor_not_found`, `ignore_paths`, `per_page`): agregar un código de estado o excluir un prefijo de ruta es una sola línea de configuración.
- El bloque de Migración de Developer tools estaba en un `@else`, así que se renderizaba en cualquier pestaña que no fuera Sistema. Pasa a `@elseif` y cada pestaña muestra sólo lo suyo.
- Documentación canónica nueva en `docs/operations/redirects.md`, enlazada desde `docs/README.md`, `docs/content/seo.md` y la tabla de ruteo de `AGENTS.md`. Tests en `RedirectsTest`: resolución, normalización, precedencia sobre una página publicada, exclusión del panel, bucles rechazados, importación CSV, separación de pestañas y precarga del formulario desde un 404.

## 0.40.1 - 2026-09-13 (2bc173d)

- `.gitignore` ignoraba `.claude/` entero, así que el symlink `.claude/skills` no viajaba en el repositorio: un clon nuevo dejaba a Codex con sus skills y a Claude Code sin ninguno. Ahora se ignora el contenido de `.claude/` salvo ese symlink.
- `DocsReferencesTest` verifica que ambos agentes encuentren los skills en un clon limpio: que `.claude/skills` resuelva a `.agents/skills` y que esté trackeado por git.
- La descripción de `check-translations` pone el síntoma al frente (una clave cruda visible en el admin, un label sin traducir), que es como se pide el arreglo en la práctica.

## 0.40.0 - 2026-09-13 (3ffab81)

- La documentación pasa a estar escrita para agentes: `AGENTS.md` en la raíz (leído por Claude Code y Codex, con `CLAUDE.md` como symlink) reúne comandos, reglas duras del repo y una tabla de ruteo tarea → skill → doc, de modo que un clon nuevo no necesita que nadie le indique qué archivo leer.
- Los `docs/` se reorganizan en `concepts/`, `content/`, `admin/` y `operations/`, con `docs/README.md` como mapa de qué decide cada documento. Contenido reescrito contra el código: se eliminan los bloques `Purpose` y `Scope Boundary`, las reglas quedan en forma verificable y la regla de placeholders, que estaba repetida en ocho archivos, vive sólo en `docs/content/images.md`.
- Los prompts de `docs/skills/` y el skill suelto de changelog se convierten en 12 skills reales bajo `.agents/skills/` (symlinkeado a `.claude/skills/`), que ambos agentes activan solos por su descripción: `create-page`, `create-template`, `create-section`, `create-collection`, `create-form`, `create-config`, `create-layout-field`, `update-content`, `translate-content`, `check-translations`, `review-conventions` y `changelog-version`.
- Nuevo comando `php artisan cms:check-conventions` con las reglas deterministas de la documentación: throttle y anti-spam en formularios, partials y traducción de cada formulario registrado, paridad `lang/es`↔`lang/en`, templates registrados sin vista, imágenes hardcodeadas en templates, URLs absolutas en seeders y sincronía entre `VERSION` y el changelog. Acepta `--staged` y `--since`.
- Hooks versionados en `.githooks/` (`composer setup` los activa): **pre-commit** corre `php -l` sobre lo staged más `cms:check-conventions --staged`, y **post-commit** completa el SHA de la entrada de changelog que quedó sin él, dejando el cambio para el commit siguiente sin hacer `amend`.
- Las descripciones de los skills se validaron con sesiones frías reales (`claude -p` en modo solo-lectura, pedidos naturales sin mencionar archivos): 21 de 22 corridas eligieron el skill correcto, incluidos dos controles negativos que no debían disparar ninguno. El único fallo, un label crudo del admin que se iba a `grep` en vez de a `check-translations`, se corrigió poniendo el síntoma al frente de la descripción y se reverificó con tres fraseos.
- Nuevos tests `ConventionsTest` y `DocsReferencesTest`: el repo debe cumplir sus propias reglas, y todo link o ruta citada en la documentación y en los skills tiene que resolver.

## 0.39.0 - 2026-09-15 (8c5303f)

- Nuevas pantallas **Header** y **Footer** en el admin (solo admins) que centralizan todo lo editable de cada región: el logo compartido, el botón de llamada a la acción del header, el texto y la línea de copyright del footer, y tarjetas de acceso directo hacia el menú de la ubicación correspondiente y hacia Ajustes > Contacto. El código de ambas regiones se versiona; el cliente edita solo datos.
- Nueva pestaña **Contacto** en Ajustes con teléfono, WhatsApp, email, dirección, coordenadas y un repeater de redes sociales: el cliente agrega solo las redes que tiene, eligiéndolas de un catálogo central (`App\Support\SocialNetworks`) con íconos incluidos. Agregar una red nueva es una sola entrada en el catálogo.
- Nuevo tipo de setting `social_links` y helper `App\Support\BusinessContact` como único punto de lectura de los datos del negocio (enlaces `tel:`, `mailto:`, `wa.me` y mapa derivados en un solo lugar), más el componente `<x-social-links>`.
- El footer público muestra logo, texto, menú de la ubicación `footer`, datos de contacto, redes y copyright con `{year}` y `{site}`; el header muestra el botón opcional. Los bloques vacíos no se renderizan.
- El botón del header es condicional (interruptor "Mostrar botón") y su destino usa el selector semántico de la guía UI/UX: páginas publicadas del sitio, opción Personalizado con URL manual, y "abrir en pestaña nueva". Partial reutilizable `admin.partials._link-destination` y resolutor `App\Support\LinkDestination`.
- Footer: texto bajo el logo en texto enriquecido y crédito de desarrollo opcional (interruptor + texto enriquecido con enlace, que puede abrir en otra pestaña). Nuevo tipo de setting `rich_text`, sanitizado al guardar.
- Ubicación del negocio con un mapa (Leaflet + OpenStreetMap, sin API key): el cliente suelta o arrastra el pin y las coordenadas se completan solas. Nuevo tipo de setting `map_point` y configuración en `cms.maps`.
- El ítem Ajustes del sidebar abre siempre la pestaña General.
- La admin bar pública suma el desplegable **Editar layout** con accesos a Header y Footer, solo CSS.
- El renderizado de campos de settings se extrae a un partial compartido y el guardado a un trait común, para que un mismo setting se vea y valide igual en cualquier pantalla.
- Documentación canónica nueva en `docs/layout-header-footer.md`, skill `docs/skills/create-layout-field.md` y ajustes en `docs/settings.md`, `docs/menu-guide.md`, `docs/live-editor-ui-ux.md` y `docs/index.md`.

## 0.38.1 - 2026-09-14 (76da042)

- Las opciones del motivo en el editor de contacto se listan como filas planas con el input, los controles de orden y el botón de borrar, sin acordeón por opción. La regla queda escrita en la guía de UI/UX del editor para los repeaters de un solo campo.

## 0.38.0 - 2026-09-14 (4093739)

- Módulo de formularios públicos con la página de contacto como implementación de referencia: los campos y el comportamiento viven en el código, y el Live Editor solo edita etiquetas, texto del botón, mensaje de éxito, opciones del motivo y notificaciones.
- Nuevo menú Envíos en el admin con una pestaña por formulario, contador de no leídos, filtros por estado, búsqueda y rango de fechas, y una pantalla de detalle con los metadatos de cada envío.
- Capa anti-spam compartida por todos los formularios: honeypot con tiempo mínimo de envío, límite por IP y Google reCAPTCHA v3 configurable desde la nueva sección Seguridad de los ajustes.
- Notificación por email de cada envío, activable desde la sección del formulario en el editor, a través del sistema de correo existente con Brevo.
- Repeater genérico para listas de opciones administrables en el editor.
- Documentación canónica en `docs/forms.md` y skill `docs/skills/create-form.md` para crear formularios nuevos.

## 0.37.4 - 2026-09-13 (06d828b)

- Restaurar un snapshot conserva el `.gitignore` de `storage/app/public`, que antes quedaba borrado al reemplazar los uploads.

## 0.37.3 - 2026-09-13 (68c3818)

- Se corrige un error 500 en la pantalla de revisión de snapshots cuando había riesgos que mostrar; el test del flujo de subida ahora renderiza al menos un riesgo.

## 0.37.2 - 2026-09-13 (423c581)

- El modo mantenimiento durante un restore se controla con `cms.snapshots.maintenance_mode` y queda apagado en tests, que antes ponían el sitio local en 503 mientras corría la suite.

## 0.37.1 - 2026-09-13 (bd8f225)

- La carpeta base del módulo de snapshots se configura con `cms.snapshots.root` (`CMS_SNAPSHOTS_ROOT`), y los tests la apuntan a un directorio temporal aislado. La suite ya no borra los snapshots reales de `storage/app/private/snapshots` del desarrollador.

## 0.37.0 - 2026-09-13 (edb6070)

- Cada cambio de contenido (páginas, posts, media, settings, menús, taxonomías, idiomas) deja una revisión con hash en la tabla `content_revisions`, sin payload, para poder comparar copias entre instalaciones.
- Al inspeccionar un snapshot, el sistema dice si contiene todos los cambios del destino (avance limpio) o lista los cambios que se perderían y exige aceptar el riesgo; ya no hace falta comparar copias a mano.
- Las revisiones se podan solas: se conservan 90 días o al menos 10 mil filas, lo que sea mayor, desde `snapshot:prune`.
- El panel de sistema muestra la cantidad de revisiones y la cabeza actual.

## 0.36.0 - 2026-09-13 (6bd363d)

- Los enlaces e imágenes del editor que apuntan al propio sitio se guardan como rutas relativas a la raíz, y las variantes responsive construyen su URL al renderizar; el contenido ya no queda atado al dominio donde se creó.
- Al restaurar un snapshot de otro dominio, las URLs guardadas se reescriben al dominio de la instalación destino, tanto en texto como en columnas JSON. `snapshot:restore` acepta `--url-from` y `--url-to` para forzarlo.
- Nuevo comando `cms:rewrite-url --from --to` para reescribir el dominio en una base viva, con `--dry-run`.
- Los enlaces personalizados del menú también se normalizan a relativos si apuntan al propio sitio.

## 0.35.0 - 2026-09-13 (01a383a)

- La versión de la aplicación vive en el archivo `VERSION` y se expone como `config('cms.version')`; el panel de sistema y el nombre del archivo descargado la muestran.
- Cada snapshot guarda la versión, la lista de migraciones aplicadas y las columnas de cada tabla en su manifest.
- Al inspeccionar, un snapshot de una versión más nueva, con migraciones desconocidas o con columnas que el destino no tiene se bloquea; uno más viejo se puede restaurar aceptando el riesgo y viendo qué migraciones se saltaría.
- Un test verifica que `VERSION` coincide con la última entrada versionada del changelog.

## 0.34.0 - 2026-09-13 (c362291)

- Restaurar un snapshot ahora pasa por una inspección previa: el panel muestra un resumen y los riesgos detectados, y cada advertencia se acepta por separado antes de tocar nada.
- Nuevo comando `snapshot:inspect` y `snapshot:restore` imprime el mismo reporte, pide confirmación por riesgo en modo interactivo y acepta `--accept=<clave>` o `--yes` para scripts.
- Un snapshot ya no reemplaza la tabla `migrations` del destino, que antes quedaba desfasada al restaurar una copia más vieja.
- Nuevo comando `snapshot:prune`, programado a diario y disponible como botón en Developer Tools, que borra subidas pendientes y carpetas de trabajo viejas y conserva solo los 3 pre-backups más recientes.
- Documentación canónica del módulo en `docs/snapshots.md`.

## 0.33.1 - 2026-09-13 (859e04c)

- Se corrige el mensaje de confirmación al quitar un logo, que mostraba barras invertidas alrededor del nombre.

## 0.33.0 - 2026-09-13 (aa32f13)

- El contenido de los posts se edita con un editor WYSIWYG (TinyMCE) en lugar de un textarea plano, con títulos, listas, citas, enlaces, tablas y bloques de código.
- Insertar una imagen abre directamente la media library: no se piden URLs ni se suben archivos pegados.
- El HTML se sanea en el servidor con una allowlist antes de guardarse, venga del formulario, de la API MCP o de un seeder.
- El blog público pasa a renderizar el HTML del post; el contenido plano anterior se sigue mostrando igual que antes.
- Se instala el plugin de tipografía de Tailwind, que las vistas ya asumían al usar `prose` sin que estuviera presente.

## 0.32.0 - 2026-09-13 (08ca037)

- El botón de refrescar caché pasa a estar también dentro del panel de administración, además de la barra pública, visible solo para administradores.
- Cualquier formulario marcado con `data-confirm` se confirma con el modal compartido en lugar del diálogo nativo del navegador.

## 0.31.0 - 2026-09-13 (b4ddf20)

- Salir del editor con cambios sin guardar ahora abre un aviso con `Seguir editando` y `Salir sin guardar`, en vez de dejar que se pierdan en silencio.
- El modal compartido de confirmación pasa a aceptar título, mensaje, etiquetas y tono, así que sirve para cualquier acción que necesite confirmarse.

## 0.30.0 - 2026-09-13 (e64500d)

- La sección de features de la home suma un carrusel de logos en bucle infinito, responsive y con pausa al pasar el cursor.
- El carrusel se administra con un repeater: cada logo es un acordeón propio con su imagen de la media library, su nombre, y controles para ordenar y quitar.
- Quitar un logo pide confirmación en un modal compartido en lugar de borrarse de una, y el cambio se aplica al guardar la página.
- La home de ejemplo llega con cuatro logos usando el placeholder cuadrado.

## 0.29.1 - 2026-09-13 (6da34fe)

- `docs/image-strategy.md` documenta los tres placeholders, con qué orientación corresponde a cada tipo de slot y cómo se siembran y reparan.
- Las guías de páginas, contenido, plantillas, colecciones, blog, settings, multilenguaje, MCP y los skills apuntan a esa convención donde hablan de campos de imagen.
- Se incorpora `docs/live-editor-ui-ux.md`, el contrato de UI/UX del Live Editor que hasta ahora existía sin versionar.

## 0.29.0 - 2026-09-13 (893c81f)

- Una instalación nueva siembra tres imágenes placeholder (horizontal, cuadrada y vertical) en la media library, con su versión WebP y sus variantes responsive.
- Nuevo comando `cms:placeholders` que siembra los placeholders y restaura sus archivos cuando el registro existe pero el archivo no, como pasa al clonar el repo con `storage/app/public` vacío.
- La home de ejemplo llega con su imagen destacada y su hero completos, en vez de marcos vacíos.
- `composer setup` ahora corre `storage:link` y `db:seed`, así que un clon queda usable sin pasos manuales.
- `cms:install` avisa al terminar si faltan los assets compilados, que hasta ahora dejaban el sitio devolviendo 500 sin explicación.

## 0.28.0 - 2026-09-13 (5bb8038)

- La media library suma un campo `Enlace` con botón para copiar la URL pública del archivo al portapapeles.
- Nuevo filtro por fecha que lista solo los meses que tienen archivos y se combina con los filtros de tipo y búsqueda.
- Cuando un filtro no devuelve resultados se muestra un estado propio con acción para limpiar filtros, en vez del mensaje de biblioteca vacía.

## 0.27.0 - 2026-05-17 (b071d5b)

- La URL de login del admin pasa a vivir en la raíz del sitio y se resuelve dinámicamente desde Settings.
- El acceso no autenticado a `/admin` ahora devuelve una 404 pública sin exponer la ruta real de login.
- La validación de `admin_login_path` rechaza colisiones con locales y slugs de páginas del locale base.
- La configuración de login se crea y reconstruye automáticamente cuando falta, incluyendo soporte para route cache.
- Los tests de admin y smoke cubren el nuevo flujo de login público y la reconstrucción de rutas en caliente.

## 0.26.0 - 2026-05-17 (033179f)

- Nueva setting `URL de login` en Administración para mover el acceso al panel fuera de `/admin/login`.
- El acceso no autenticado a rutas protegidas de `/admin` ahora responde `404` y ya no revela la URL de login personalizada.
- La ruta de login activa pasa a resolverse de forma dinámica en redirects, emails y enlaces internos del admin.
- La checklist del dashboard ahora marca como pendiente la personalización de la URL de login hasta que se configure.
- Validación endurecida para rechazar segmentos reservados incluso si llegan con mayúsculas o formatos equivalentes.

## 0.25.0 - 2026-05-17 (808ba6e)

- Sidebar admin reordenado y simplificado: `Posts` agrupa categorías y `Archivos` agrupa salud de media; `Perfil` se mueve al footer del usuario.
- Checklist del dashboard ampliado con tareas de branding: favicon, logo del sitio e imagen para compartir por defecto.

## 0.24.0 - 2026-05-17 (ae7beac)

- Centro de control editorial reorganizado en tabs separadas para completitud de contenido y traducciones pendientes/desactualizadas.
- Dashboard admin reemplazado por métricas accionables de foto destacada, SEO title, SEO description y traducciones pendientes, con cobertura por idioma cuando aplica.
- Modelo SEO de Pages y Posts unificado en SEO title y SEO description, reutilizados para meta, Open Graph y Twitter.
- Live editor simplificado para editar sólo SEO Title y SEO Description, eliminando campos OG duplicados.
- Migración agregada para normalizar metadata SEO existente y limpiar claves `og_*` persistidas.
- Contratos MCP, documentación y tests actualizados para el nuevo flujo editorial y SEO.

## 0.23.0 - 2026-05-17 (eae84d2)

- Dashboard admin corregido para contar sólo Pages y Posts del locale base, evitando duplicar traducciones en los totales.
- Nueva tabla de checklist de setup inicial con pendientes arriba, completadas opcionales abajo y enlaces directos a Analytics y Email.
- Checks de arranque agregados para Google Tag ID, Meta Pixel, Search Console, email sending y soporte HTTP/2.
- Listado de taxonomías alineado con Pages y Posts mostrando badges y acciones de traducción por idioma.
- Cobertura de tests agregada para los nuevos contadores y el comportamiento del checklist del dashboard.

## 0.22.0 - 2026-05-15 (8783ad5)

- Sistema multilenguaje extendido a Pages, Posts, Taxonomies, Menus y Settings con locales instalables, grupos de traducción y fingerprints por campo.
- Admin actualizado con gestión de idiomas, control editorial de traducciones, badges por locale y acciones de crear/editar traducciones en los listados principales.
- Frontend público alineado al locale activo en navegación, blog, SEO, sitemap y settings localizados, con copy público traducible por idioma.
- Contrato y documentación de multilanguage actualizados para reflejar el comportamiento real del código y cubrir el flujo esperado para agentes.
- Cobertura de tests agregada para rutas públicas localizadas, remaps de traducciones, menús localizados y detección de contenido desfasado.

## 0.21.0 - 2026-05-04 (f6ceba3)

- La pantalla de `Profile` fue refactorizada para usar tabs separadas de Información y Seguridad.
- Información de cuenta simplificada a `Full name`, `Email` y `Role` de solo lectura.
- Cambio de contraseña movido a una tab de Seguridad dedicada con una UI más ordenada.
- La gestión de `MCP API Key` se mueve desde `/admin/profile` a `/admin/claude-mcp`.

## 0.20.0 - 2026-05-04 (d968920)

- Nueva sección admin `Developer tools` con tabs de diagnóstico del sistema y migración entre entornos.
- Exportación portable de snapshots `.appbackup` con `manifest`, `checksums`, dump JSONL por tabla y `uploads` públicos.
- Restore seguro con validación de ZIP, checksums, tablas compatibles, pre-backup automático, maintenance mode y rollback de uploads.
- Nuevos comandos Artisan `snapshot:create` y `snapshot:restore` para operar backups grandes por CLI.
- Documentación de deploy actualizada para separar flujo de código por Git y datos dinámicos por snapshots.

## 0.19.2 - 2026-04-28 (7bcb7ae)

- Completado el seguimiento por commit del changelog resolviendo el SHA pendiente de la entrada anterior.

## 0.19.1 - 2026-04-28 (c2a9737)

- Protegida la suite de tests contra config cache local, limpiando `bootstrap/cache` antes de bootear PHPUnit.
- Evitado que `RefreshDatabase` pueda correr contra la base MySQL local cuando existe `config.php` generado por `php artisan optimize`.

## 0.19.0 - 2026-04-28 (ac38c2b)

- Agregado botón de refresco de caché de Laravel en la admin bar pública, visible solo para admins.
- Corregido el idioma de la admin bar pública para que use `admin_locale` también fuera de rutas `/admin`.
- Actualizado `.env.example` para alinearlo con las variables reales de OAuth, mail e imágenes del proyecto.
- Actualizado `reqs.md` para reflejar la nueva capacidad de refresco de caché y el comportamiento de localización del admin bar.

## 0.18.0 - 2026-04-28 (448cb32)

- Agregadas acciones de borrado directo en las tablas de Pages y Posts del admin.
- Cada fila ahora expone la convención completa de acciones: abrir si existe detail público, editar y borrar con confirmación.
- Skill y documentación de colecciones actualizadas para exigir esta convención en nuevos listados admin.

## 0.17.0 - 2026-04-28 (dd27976)

- Tema de acento del sistema cambiado de verde esmeralda a azul `sky-600`.
- Botones, tabs activas, focus states, badges y enlaces del admin fueron alineados al nuevo color de acento.
- Ajustado el glow del login y otros acentos derivados para mantener coherencia visual con el nuevo tema.

## 0.16.3 - 2026-04-28 (63266b4)

- Documentación de arquitectura y guías alineada con las capacidades reales del sitio actual.
- Referencias a comportamientos no implementados fueron ajustadas para evitar desfasajes entre docs y producto.

## 0.16.2 - 2026-04-28 (9a9ef3f)

- Rebrand del starter desde Flaxt a Rüweb en configuración, textos visibles, seeders y documentación.
- Defaults de instalación actualizados para usar `ruweb-cms` y `admin@ruweb.local` en lugar de los valores anteriores.
- Prefijo de API keys MCP y nombre expuesto por el servidor MCP alineados con la nueva identidad del proyecto.

## 0.16.1 - 2026-04-28 (f43a785)

- Starter público simplificado para usar únicamente `favicon.ico` por defecto.
- Eliminadas referencias rotas a variantes de favicon que ya no existen en `public`.
- El favicon configurado desde Settings ahora publica el MIME correcto según el archivo real subido por el admin.
- Limpieza de assets públicos sobrantes del starter, incluyendo el logo no utilizado.

## 0.16.0 - 2026-04-27 (5370c6c)

- Contrato editorial común para Pages y Posts mediante interfaces `Publishable`, `Seoable`, `Mediable` y `Previewable`.
- Trait compartido para la regla de publicación estándar (`status = published` y `published_at <= now()`).
- SEO público actualizado para consumir entidades `Seoable` sin depender del tipo concreto de contenido.
- Documentación del contrato editorial y guías enlazadas para nuevas colecciones.
- Cobertura de tests para contratos, publicación y metadata SEO de Pages y Posts.

## 0.15.1 - 2026-04-27 (e080e07)

- Live editor: eliminado auto-guardado en localStorage; los cambios solo persisten al guardar explícitamente.
- Live editor: aviso nativo del navegador al intentar salir con cambios pendientes.

## 0.15.0 - 2026-04-27 (d6e3a46)

- Paginación por páginas en el modal de la media library, reemplazando el infinite scroll anterior.

## 0.14.0 - 2026-04-27 (97bf5c5)

- Configuración SEO consolidada en la tab General de Settings (antes dispersa en tab propia).
- Test de email movido a un controller dedicado.

## 0.13.0 - 2026-04-27 (a3e38d2)

- Alertas del panel admin estandarizadas visualmente.
- La tab activa en Settings persiste entre recargas de página.

## 0.12.2 - 2026-04-27 (0538ecd)

- Scrollbars del live editor estilizados para coincidir con el tema oscuro.

## 0.12.1 - 2026-04-21 (b86aec6)

- Documentación del warning de persistencia de `content_json` en el live editor.

## 0.12.0 - 2026-04-17 (15f3f67)

- Sistema de email transaccional con Brevo: transport HTTP API propio (sin paquetes externos), solo requiere pegar una API key en el admin para funcionar.
- Tab **Email** en Settings con API key cifrada, from address/name, master switch, acordeón de instrucciones paso a paso y botón "Enviar email de prueba".
- Password reset completo desde el panel admin (flujo forgot → email → reset con vistas propias).
- Welcome email al crear usuarios: el nuevo usuario recibe sus credenciales por email y su cuenta queda verificada de inmediato.
- `User` implementa `MustVerifyEmail`; backfill automático en seeder para usuarios existentes.
- Comando `php artisan mail:test {email}` para verificar la configuración desde CLI.
- Documentación actualizada: `settings.md` (nuevo tipo `password` y grupo `email`), `architecture.md` (nuevos directorios `app/Mail/`, `emails/`), `maintenance.md` (comando `mail:test`).

## 0.11.0 - 2026-04-17 (4483642)
- Panel de analytics rediseñado con navegación por tabs (Google tag / Meta Pixel / Search Console) con indicador de estado de configuración por tab.
- Botón "Guardar cambios" promovido al header para visibilidad inmediata sin scroll.
- UI estandarizada en los tres tabs: mismo patrón de campo + resumen + acordeón "Cómo configurarlo" colapsado por defecto.
- Añadidas guías paso a paso para Google tag y Meta Pixel, equivalentes a las que ya tenía Search Console.
- Eliminadas cajas anidadas redundantes (valor guardado, meta tag generado, acordeón DNS).
- Tono de avisos informativos cambiado de warning amber a gris neutral.

## 0.10.0 - 2026-04-16 (6d4e0c9)
- Nueva sección `Analytics` en el admin para centralizar configuración de Google tag, Meta Pixel y Search Console.
- El frontend público ahora inyecta automáticamente Google tag, Meta Pixel y el meta tag de verificación de Search Console a partir de IDs/tokens normalizados.
- Validación y copy del panel unificadas para pedir solo IDs/tokens, sin aceptar snippets HTML/JS pegados.
- Documentación SEO actualizada para reflejar la nueva inyección centralizada de analytics y verificación.
- Cobertura de tests agregada para acceso admin, validación de inputs, renderizado público y defaults de settings.

## 0.9.3 - 2026-04-16 (9a9049b)
- Skill del changelog actualizada para versionar el commit actual sin depender de un SHA previo.
- Nuevo flujo: el siguiente commit completa el SHA faltante de la entrada anterior y crea una nueva entrada sin SHA.
- `Unreleased` queda reservado solo para trabajo todavía no committeado.

## 0.9.2 - 2026-04-16 (dfd5374)
- Fix en subidas múltiples: el lote ahora se valida completo antes de persistir archivos o registros.
- Fix en el live editor: publicar ya no deja el estado `published` pegado si el guardado falla.
- Ajustado el pipeline de media para tratar GIF como raster soportado en dimensiones y health metrics, sin variantes ni conversión.

## 0.9.1 - 2026-04-16 (765bc58)
- Agregado `CHANGELOG.md` inicial con historial desde `0.0.0` hasta `0.9.0`.
- Agregada skill de repo para estandarizar bumps y formato del changelog.

## 0.9.0 - 2026-04-14 (a53af7c)
- Pipeline de optimización de imágenes.
- Dashboard de “media health” para detectar/seguir issues del media.

## 0.8.0 - 2026-04-14 (7807dd3)
- Motor del live editor estandarizado.
- Modo de preview para tablet.

## 0.7.0 - 2026-04-14 (36b84a3)
- Infinite scroll en la media library.
- Subidas multi-archivo en la media library.

## 0.6.2 - 2026-04-14 (f7c2f99)
- Previews de media en admin con `object-contain` para mejor encuadre.

## 0.6.1 - 2026-04-14 (69d7724)
- Fix a drag & drop uploads en media.
- Remoción de previews de imágenes en el flujo de subida.

## 0.6.0 - 2026-04-14 (f6f55ff)
- Limpieza de settings: removidos social/footer.
- Logo del admin enlaza al homepage.

## 0.5.0 - 2026-04-14 (c477a46)
- Localización de settings del admin y mensajes de media (ES/EN).

## 0.4.0 - 2026-04-14 (fddc796)
- Homepage configurable vía settings.
- Seeding y traducciones del admin para homepage.

## 0.3.2 - 2026-04-14 (fee7e77)
- README: instrucciones de deploy/local setup.

## 0.3.1 - 2026-04-05 (9cd3641)
- Docs: guía de Git para workflow de proyecto con cliente.

## 0.3.0 - 2026-04-05 (87ef959)
- Generación dinámica de `sitemap.xml`.
- Guía SEO asociada.

## 0.2.0 - 2026-04-05 (1dae4e7)
- Admin bar estilo WordPress para usuarios autenticados.

## 0.1.0 - 2026-04-04 (73a42b0)
- OAuth 2.0 + PKCE para custom connector de `claude.ai`.

## 0.0.1 - 2026-04-04 (ae14124)
- Fix deploy cPanel: pin de PHP 8.3 (platform) y ajuste de `siteName` en vistas de auth.

## 0.0.0 - 2026-04-04 (e89c18f)
- Base Laravel + Vite (estructura, config, dependencias).
- Admin panel con auth, perfiles y control de acceso (policies/roles).
- Módulos CMS: Pages, Posts/Blog, Media, Menús, Taxonomías y Settings.
- Media library con modelo de Media + relación “mediables” para adjuntar media a contenido.
- API/MCP: servidor/controladores + registry de tools + middleware de API key para exponer capacidades del CMS.
- Comandos CLI: instalación del CMS, reset de password y auditoría de media huérfano.
- DB: migraciones y seeders (admin user, settings, menús).
- Documentación inicial (arquitectura, modelo de contenido, guías de colecciones/plantillas/menús/settings/taxonomías, mantenimiento).
