# Registro de decisiones de ruweb-cms

Qué se decidió, por qué y quién lo decidió para el motor de las webs. Lo más nuevo va arriba. Las decisiones de la consola y de la operación de RuWeb están en [ruweb-cloud/docs/decisiones.md](https://github.com/RugerTek/ruweb-cloud/blob/main/docs/decisiones.md); acá van las que se aplican en este repo.

**Cómo se usa:**
- Toda decisión entra acá **el mismo día**, en el mismo PR que la aplica o en uno de solo docs.
- Antes de cambiar algo que choca con una entrada, se habla con quien la tomó. Si cambia, la entrada vieja no se borra: se marca **Reemplazada por** con la fecha de la nueva.
- Cada entrada dice qué, por qué, quién decidió y dónde se aplica (PR o archivo).

---

## 3-dic-2026

### El aviso a RügerTek no depende del correo que soporte puede cambiar
- **Qué:**
  - El aviso de lo delicado sale por el correo del servidor (el que RügerTek pone al instalar), nunca por el de Ajustes > Correo. Si el servidor no tiene correo, queda anotado como error en Actividad de soporte y en el registro del servidor.
  - Cambiar el correo se avisa desde cualquier pantalla. Ajustes, Encabezado y Pie guardan solo sus propios datos.
  - Si el cliente cerró el aviso y soporte sigue haciendo cosas delicadas, el aviso vuelve a aparecer con esas cosas.
  - Actividad de soporte y la herramienta MCP muestran también lo delicado.
- **Por qué:** en la revisión de la integración aparecieron cuatro huecos. El correo se podía cambiar por otras pantallas sin aviso, y el aviso viajaba por el mismo correo que soporte puede cambiar. Además, lo hecho después de cerrar el aviso no se veía. No cambia lo que decidió Fabri: soporte sigue pudiendo hacer todo y el cliente no recibe alarmas.
- **Decidió:** Rubén (arreglar sobre #8).
- **Dónde:** `SettingOperations::persist`, `MailSettings::alertMailer`, `SupportNotices::since`, `docs/operations/support-access.md#server-mail-for-the-alerts`.

### Lo delicado que hace soporte se ve en el aviso del cliente y le llega por correo a RügerTek
- **Qué:**
  - Crear un usuario, darle rol de administrador o el permiso de código a medida, cambiar la configuración de correo y mandar un enlace para cambiar la contraseña quedan anotados en palabras.
  - El cliente los ve en el aviso que ya le aparece al entrar («Lo que hizo soporte: Creó el usuario Laura»), sin tener que hacer nada.
  - A RügerTek le llega un correo por cada una (`RUWEB_SUPPORT_ALERT_EMAIL`). El cambio de correo se avisa antes de guardarse.
  - Solo una sesión de Desarrollo puede dar el permiso de código a medida.
- **Por qué:** soporte puede quedarse con una cuenta cuya contraseña conoce: crea un administrador con un correo propio, o apunta el correo del sitio a un servidor suyo y manda un enlace. No se lo bloqueamos, porque RügerTek mantiene el control de las webs, pero el control lo llevamos nosotros. El cliente no es técnico y no queremos asustarlo con alertas ni darle trabajo: para él es un parte de servicio.
- **Decidió:** Fabri, sobre la pregunta de Rubén en la revisión final.
- **Dónde:** este PR (`SupportSensitiveActions`, `SupportActionAlert`, `docs/operations/support-access.md#sensitive-actions`).

## 2-dic-2026

### Restaurar una copia en modo soporte es solo para Gerencia
- **Qué:**
  - El pase de la consola lleva el rol `gerencia` cuando quien entra es de Gerencia.
  - En modo soporte, solo ese rol puede restaurar una copia que subió el cliente. Operación y Desarrollo ven la página de bloqueo.
  - Bajar y subir copias sigue bloqueado para todos en modo soporte.
- **Por qué:** restaurar reescribe el sitio entero y puede traer usuarios del cliente con sus contraseñas. Es una operación excepcional: la deja hacer quien responde por el cliente, y queda en el registro como cualquier otra acción de soporte.
- **Reemplaza:** el bloqueo total de restaurar en modo soporte de la 1.7.0 (entrada del 1-dic de abajo, en lo que hace a restaurar).
- **Decidió:** Fabri.
- **Dónde:** ruweb-cms#6 (`EnforceSupportSession::MANAGEMENT_ROUTES`, `SupportPassVerifier::ROLES`) y en la consola ruweb-cloud#49 (`SupportAccess::claimRole`).

## 1-dic-2026

### Soporte maneja los usuarios del cliente, pero nunca conoce una contraseña
- **Qué:**
  - El operador de soporte entra como administrador completo y puede crear usuarios, cambiarles el nombre o el rol y borrarlos.
  - Un usuario creado desde soporte no lleva contraseña: le llega a su correo un enlace para elegirla, y queda a nombre del operador y de la sesión de soporte que lo crearon (el cliente lo ve en Usuarios).
  - Sobre usuarios existentes, soporte no fija contraseñas ni cambia el correo. Puede mandarle el enlace de reseteo a su correo actual.
- **Por qué:** con el servicio administrado RügerTek opera las webs y no puede depender del cliente para eso. Pero un administrador con una contraseña que conoce el operador es una puerta que no vence, no figura como soporte y sigue andando si esa persona deja RügerTek o le roban la sesión.
- **Reemplaza:** el bloqueo de crear, editar y borrar usuarios en modo soporte de la 1.7.0.
- **Decidió:** Fabri, sobre la revisión de seguridad de ruweb-cms#2. Ver [la entrada de ruweb-cloud](https://github.com/RugerTek/ruweb-cloud/blob/main/docs/decisiones.md#soporte-nunca-conoce-una-contrase%C3%B1a).
- **Dónde:** ruweb-cms#6 (`UserController`, `StoreUserRequest`, `UpdateUserRequest`, `docs/operations/support-access.md#users`).

### El registro de soporte no viaja en las copias, y soporte no baja, sube ni restaura copias
- **Reemplazada en parte (2-dic):** restaurar pasa a estar permitido para Gerencia. Ver la entrada del 2-dic.
- **Qué:**
  - Las tablas `support_*` quedan afuera de las copias del sitio y una restauración no las reescribe.
  - En modo soporte no se puede descargar, subir ni restaurar una copia.
  - El interruptor de acceso se lee por `id`, no por fecha.
- **Por qué:**
  - El registro es nuestra prueba si un cliente dice que le rompimos algo: una copia editada a mano no lo puede borrar ni dejar el interruptor trabado.
  - Una copia trae las contraseñas cifradas de los usuarios: si soporte no conoce contraseñas, tampoco se lleva los hashes ni trae un administrador con una contraseña conocida.
- **Decidió:** Fabri (afuera de las copias, sin subir ni bajar); Rubén sumó la restauración en la 1.7.0. Ver [la entrada de ruweb-cloud](https://github.com/RugerTek/ruweb-cloud/blob/main/docs/decisiones.md#el-registro-de-soporte-no-viaja-en-las-copias-de-seguridad-y-soporte-no-sube-ni-baja-copias).
- **Dónde:** ruweb-cms#2 (`SnapshotService`, `EnforceSupportSession::BLOCKED_ROUTES`) y ruweb-cms#6 (`SupportAccessSwitch`).

### En las webs que hostea RügerTek, el cliente no puede apagar el acceso de soporte
- **Qué:**
  - Con `RUWEB_SUPPORT_CLIENT_CAN_DISABLE=false` el cliente sigue viendo quién entró, cuándo y por qué, pero no tiene el interruptor.
  - Solo RügerTek corta el acceso, sacando la clave pública del sitio (`RUWEB_SUPPORT_PUBLIC_KEYS`). Eso cierra en el acto las sesiones abiertas.
  - En las webs autohosteadas (el valor por defecto) el cliente conserva el interruptor.
- **Por qué:** "no está bueno que el cliente nos bloquee a nosotros mismos" (Fabri). En una autohosteada el servidor es del cliente y la decisión también.
- **Reemplaza:** lo dicho a Rubén el 26-nov ("cada web lo puede apagar").
- **Decidió:** Fabri. Ver [la entrada de ruweb-cloud](https://github.com/RugerTek/ruweb-cloud/blob/main/docs/decisiones.md#en-las-webs-que-hostea-r%C3%BCgertek-el-cliente-no-puede-apagar-el-acceso-de-soporte).
- **Dónde:** ruweb-cms#6 (`SupportAccessSwitch`, `SupportAccessKeys`, `config/cms.php`).
