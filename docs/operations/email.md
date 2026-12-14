# Outgoing email

Admin > Email decides how the site sends email: **Brevo** with an API key, or **any SMTP server** (the hosting's
mailbox, Gmail/Google Workspace, Microsoft 365, Mailgun…). Every email of the site goes through the same choice:
order emails ([../shop/checkout.md](../shop/checkout.md)), contact form notifications
([../content/forms.md](../content/forms.md)), the Meta reconnect warning
([connectors.md](connectors.md)), the welcome email of a new user and the test email.

**No feature depends on email going out.** With email off, incomplete or failing, the site sells, receives
contact messages and keeps working: orders appear in Admin > Orders, messages in Admin > Submissions, and every
skipped or failed email leaves a line in the log. This is the rule for hosted RuWeb (RugerTek's Brevo, included) and
self-hosted RuWeb (the client's own SMTP) alike; a shop without email is described in
[../shop/checkout.md](../shop/checkout.md#sin-email).

| Piece | Where |
|---|---|
| State and configuration (provider, on/complete, mailer, last error, MCP summary) | `app/Services/Mail/MailSettings.php` |
| Panel screen and «Enviar correo de prueba» | `app/Http/Controllers/Admin/EmailController.php`, `resources/views/admin/email/index.blade.php` |
| Applying the settings on boot, Brevo transport, last-error tracking | `app/Providers/BrevoMailServiceProvider.php` |
| Test email from the console | `php artisan mail:test` (`app/Console/Commands/TestMail.php`) |
| Settings | `app/Support/SettingDefaults.php` (group `email`), `database/migrations/2026_11_26_000001_add_smtp_mail_settings.php` |
| Texts | `lang/es/admin.php`, `lang/en/admin.php` (`settings_fields.*`, `email_*`) |
| Tests | `tests/Feature/MailSmtpSettingsTest.php`, `tests/Feature/MailServerEnvStatusTest.php` (.env only, panel only, both, neither), `tests/Feature/CheckoutEndToEndTest.php` (a shop without email) |

## Settings

| Setting | Type | Meaning |
|---|---|---|
| `mail_enabled` | boolean | «Activar envío de emails». Off by default: nothing goes out. |
| `mail_provider` | `brevo` \| `smtp` | Starts as `brevo`, so sites that already sent with a Brevo key keep doing so. |
| `brevo_api_key` | password | Brevo API key. Empty falls back to `BREVO_API_KEY` (`mail.mailers.brevo.key`). |
| `smtp_host`, `smtp_port` | string, integer | Server and port (1–65535, 587 by default). Both required to turn sending on with SMTP. |
| `smtp_encryption` | `tls` \| `ssl` \| `none` | `tls`: STARTTLS required (usually 587). `ssl`: TLS from the start (smtps, usually 465). `none`: plain connection, never upgraded. |
| `smtp_username`, `smtp_password` | string, password | Empty username = the server does not authenticate. |
| `mail_from_address`, `mail_from_name` | string | Sender of every email; empty keeps `MAIL_FROM_*`. |

Secrets (`brevo_api_key`, `smtp_password`) are `password` settings ([../admin/settings.md](../admin/settings.md)):
stored encrypted with `APP_KEY`, never rendered back (the form shows «guardada» and an empty field keeps the stored
value) and never returned by MCP (`settings_get` / `settings_list` mask them).

Saving refuses turning sending on with SMTP while the server or the port is missing; saving SMTP **off** is allowed,
so it can be prepared first. The screen only writes the keys above (`EmailController::KEYS`).

## States

`MailSettings` answers, for every sender:

| Method | True when |
|---|---|
| `enabled()` | The switch is on. Senders check this one: off = skip and log. |
| `panelConfigured()` | The provider chosen in the panel is complete with panel values: the Brevo key, or SMTP host and port. |
| `configured()` | Email can connect: `panelConfigured()`, or the server's `.env` can send on its own (see below). |
| `active()` | Both. This is what the panel shows as «activo», what removes the shop warning and what makes the buyer's order page mention the email. |
| `mailer()` | `brevo` or `smtp` when the chosen provider is complete; otherwise the deployment's `MAIL_MAILER`, so a setup done only in `.env` keeps working. |

`apply()` runs on every boot (and again before a test email): it rebuilds Laravel's `smtp` mailer from the panel
when SMTP is chosen and complete (with a 15 s timeout, so a wrong host fails instead of hanging the panel), makes
the chosen mailer the default while sending is active, and sets the sender. Without the `settings` table
(installer, first deploy) it keeps the `.env` values.

## Where it is configured

`source()` says where the email that goes out is configured, and Admin > Email shows it (`data-mail-source`):

| Panel provider complete | `.env` can send | `source()` | Admin > Email shows | Sends with |
|---|---|---|---|---|
| no | no | `null` | off, or «activado pero falta completar» with the switch on | nothing (test email refused) |
| no | yes | `server` | «configurado en el servidor (.env): SMTP host:port / Brevo (BREVO_API_KEY)», on or off by the switch | the `.env` mailer |
| yes | no | `panel` | the panel provider | the panel provider |
| yes | yes | `panel` | the panel provider, plus a note that `.env` also has email and the panel wins | the panel provider |

**The panel always wins.** While its provider is incomplete the site falls back to `.env`, exactly as `mailer()`
resolves it: with Brevo chosen (the default) `BREVO_API_KEY` comes first, then `MAIL_MAILER`; with SMTP chosen,
`MAIL_MAILER`. `.env` counts as able to send when that mailer delivers: `smtp` with a `MAIL_HOST` (or `MAIL_URL`)
other than Laravel's placeholder `127.0.0.1:2525` (what `config/mail.php` fills in without `MAIL_HOST`/`MAIL_PORT`,
and `.env.example`'s values; a local server on a real port, such as `127.0.0.1:25`, counts),
`brevo` with a key, `failover` or `roundrobin` when one of their mailers counts (Laravel's default `failover` is the
placeholder `smtp` and then `log`, so it does not), or any other real transport (`sendmail`, `ses`…); `log` and
`array` never count.
**The switch gates both**: a `.env` setup with «Activar envío de emails» off still sends no order, contact or
connector email, and the screen says so. Only the host and port are shown (`server()`, `serverLabel()`); the `.env`
user, password and key never are. `apply()` keeps the `.env` values it overwrites under `mail.ruweb_server`, so the
screen still describes them when the panel replaces them.

The sender (`fromAddress()`) is the panel's, else `MAIL_FROM_ADDRESS`; Laravel's placeholder `hello@example.com`
counts as none. The same goes for the name (`fromName()`): the panel's, else `MAIL_FROM_NAME` (which falls back to
`APP_NAME`); Laravel's default «Laravel» counts as none. The Dashboard task «Configurar envío de email» is done when email is active and has a real sender,
from either place.

## Test email and errors

«Enviar correo de prueba» sends with the **saved** settings through the chosen provider, or through the `.env`
mailer while the panel is incomplete. On failure the panel shows
the provider's real error (connection refused, authentication failed, certificate…) with any secret replaced by
`[oculto]` (`scrub()`: the panel's SMTP password and Brevo key, `BREVO_API_KEY`, `MAIL_PASSWORD`, and the user and
password inside `MAIL_URL`, as written and decoded; the `.env` ones even while the panel's SMTP replaces them). The last failure of any email (test, queued order email, contact notification) is kept with its date and
provider and shown on Admin > Email until an email of the site goes out again (RügerTek's support alerts, which leave
by the `.env` mail, do not clear it). `php artisan mail:test` does the same from the console.

Common SMTP errors:

| Error | Usual cause |
|---|---|
| `Connection could not be established` / `Connection refused` / timeout | Wrong server or port, or the hosting blocks outgoing SMTP (try 587 ↔ 465, or ask the hosting). |
| `535 Authentication failed` | Wrong user or password; Gmail and Microsoft 365 need an app password. |
| Certificate / `STARTTLS` errors | Encryption does not match the port (587 → TLS, 465 → SSL). |
| `Sender address rejected` | The sender (`mail_from_address`) is not a mailbox of that account or domain. |

## MCP

`cms_capabilities` returns `mail`: provider, `enabled`, `configured`, `active`, `source` (`panel`, `server` or
null), `panel_configured`, `server` (the `.env` mailer, host, port and label, or null), sender address, whether the Brevo
key and the SMTP user and password are set (never their values), SMTP host, port and encryption, `last_error` and
this guide. The settings themselves are read and written with `settings_get` / `settings_update` like any other
setting, with secrets masked on read.

## Hosted and self-hosted

- **Hosted RuWeb:** RugerTek's Brevo key goes in `BREVO_API_KEY` (or the panel); the client only turns sending on
  and sets the sender. Admin > Email shows it as configured on the server.
- **Self-hosted:** the client picks **Servidor SMTP** and enters the data of their hosting or mail provider; no
  `.env` change is needed.

Order emails are queued (`QUEUE_CONNECTION`): with a real queue they need a running worker; with `sync` they are
sent during the request. Either way a failure is caught and logged and never undoes the order.
