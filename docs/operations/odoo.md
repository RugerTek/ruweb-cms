# Odoo connector

The Odoo connector (`odoo`, card in **Admin > Connectors > Business management**,
`App\Connectors\Odoo\OdooConnector`) links the site with the client's Odoo. It does three things, each with its own
switch:

| Feature | Direction | Who decides | When |
|---|---|---|---|
| **Products, prices and stock** (catalog) | Odoo → site | Odoo | every 15/30/60 minutes, or at once with «Sincronizar ahora» |
| **Website orders** | site → Odoo (`sale.order` + `res.partner`) | the site creates, Odoo follows | when the order is paid, or when it is placed with bank transfer / cash (setting) |
| **Contact forms to the CRM** | site → Odoo (`crm.lead`) | the site creates | right after the form is sent, without making the visitor wait |

Nothing of this ever runs during a visitor's request: the catalog and the outbox run from the scheduler (the cron that
calls `php artisan schedule:run` every minute, [deploy-cpanel.md](deploy-cpanel.md)). If Odoo is down, orders and
enquiries are saved on the site as always and sent later.

## Requirements

- **Odoo 16 or later** (18 and 19 recommended: tried on both, and the tests cover their field and transport differences). Older versions are refused by
  «Probar conexión» with «Your Odoo version is too old».
- **An Odoo with the external API**: Odoo.sh, Odoo installed on the client's own server (on-premise) or Odoo Online on
  the **Custom** plan. Odoo Online **Standard** and One App Free do not include the external API: the connector cannot
  work there and «Probar conexión» says so.
- Odoo apps per feature (detected by «Probar conexión», `ir.module.module`):

  | Feature | Required app | Optional |
  |---|---|---|
  | Catalog | `product` | `stock` (without it the site does not track stock), `website_sale` (filter «published on the website») |
  | Orders | `sale` (`sale_management` includes it) | `stock` (Odoo reserves stock when the order is confirmed) |
  | CRM | `crm` | — |

- The shop catalog turned on for the catalog feature, and the shop in `checkout` mode for orders to exist. The CRM
  feature works without the shop.

## Creating the Odoo user and the API key

1. In Odoo, create a user just for the website (for example «Sitio web»). Minimum rights:
   - Catalog: **Inventory / User** or **Sales / User** (it reads `product.*`, `stock.quant`, `stock.warehouse`).
   - Orders: **Sales / User: Own documents only** is enough to create quotations and customers.
   - CRM: **Sales / User** with the CRM app (it creates `crm.lead` and reads `utm.*`).
2. Sign in as that user: on the name (top right) > **My profile / Preferences > Account Security > New API Key**. Name it
   (for example «Website») and pick its duration. **Odoo asks for an expiry date and a key lasts three months at most**
   (checked on Odoo 18 and 19): write down the day it expires.
3. In the site: **Admin > Connectors > Odoo > Connection**: the Odoo address (only its origin is kept,
   `https://acme.odoo.com/odoo/sales` → `https://acme.odoo.com`), the database (on Odoo.sh the branch name, for example
   `acme-main-1234567`), the user's login, the API key and, optionally, **The API key expires on**. «Guardar y probar».
4. Activate the card and turn on the features you need.

The panel warns **14 days before the expiry date**, whatever the Odoo version (on the card of the Connectors grid and
on the detail), and again once it passed. Odoo does not tell the site when a key expires: the warning relies on the date the administrator types.
When the key is replaced, the new expiry date goes in the same form.

## «Probar conexión»

It reads `common.version` (no login), picks the transport, signs in, lists the installed apps, checks the access of the
user on each feature's models, reads the active languages (`res.lang`, see «Language» below) and the options of the
feature settings (categories, tags, warehouses, price lists, sales teams). The result is stored without secrets in the `connection` row of `odoo_sync_cursors` and shown as
✓/✗ per feature. Each failure has its own message (`App\Connectors\Odoo\OdooErrorReason`): address unreachable, not an
Odoo, database not found, wrong user or key (or expired), plan without API, version too old, app missing, access
denied.

The settings that hold an Odoo id (category or tag of the catalog filter, pricelist, warehouse, shipping product,
sales teams) are selects with the names of that last test; the panel never calls Odoo to show them. Never tested, the
select is disabled («Probá la conexión para ver las opciones»); an id saved earlier that Odoo no longer lists stays
selected as «#id (no encontrado en Odoo)». A new id must be one of the listed options (panel and MCP
`connectors_update`, `OdooConnectionOperations::checkChoices()`), except in a list that may be missing some: cut at
`OdooCapabilityProbe::CHOICES_LIMIT` (200) or empty because the user cannot read it. Those take any id, and the panel
shows a text field with the listed names as suggestions instead of a select. Saving «Funciones» never clears an id it did not
send: a disabled select is not submitted and the saved value stays. Changing the address or the database forgets the
lists (they belonged to another Odoo); changing only the user, the API key or the transport keeps them and the active
languages until the next successful test, so a new key that fails does not empty the selects and a renewed key saved
without testing does not bring the catalog back in English.

**When the last test failed** (wrong key, database misspelled, Odoo down…) the connector is no longer shown as
connected: an active connector's status is `failing` («Con error», red) on the card of the grid, at the top of the
detail and in MCP, with the reason (`OdooErrorReason`) and the date of the last successful test, if there was one
(«Última prueba buena»). A successful test brings it back to `connected`. The status comes from
`App\Contracts\Connectors\CheckedConnector`, which `OdooConnector` implements.

**Transport** (`transport` setting, «Automatic» by default): Odoo 19.0+ → **JSON-2** (`POST /json/2/<model>/<method>`,
key in the `Authorization` header; JSON-2 has no login step, so «Test connection» asks `res.users.context_get` for the
uid the key belongs to and refuses a key of another user than the login); older → **XML-RPC** (`/xmlrpc/2/object`, own codec without `ext-xmlrpc`). If JSON-2
is turned off on a 19+ server, «Automatic» falls back to XML-RPC and notes it. XML-RPC is removed in Odoo 22 (autumn
2028) and Odoo Online 21.1: sites on 19+ already use JSON-2.

## Features and their settings

### Products, prices and stock (Odoo → site)

`App\Services\Odoo\Catalog\OdooCatalogSync`, command `odoo:sync-catalog`.

- **Which products** (`product_filter`): always `sale_ok`, active and of type goods (`consu`), plus «published on the
  website» (`published`, needs `website_sale`), a category and its children (`category`), a tag (`tag`) or all (`all`).
  **Services and combos are left out on purpose** (the panel says so under the filter): a service is not shipped and a
  combo is a bundle Odoo prices from its parts, never sold as such on the website. A linked product that turns into a
  service or a combo in Odoo is outside the filter: it becomes a draft like an archived one, and is published again
  if it goes back to goods.
- **Language**: names, sales descriptions and attribute values come in the site's base language. Odoo answers
  translatable fields in the context `lang` and, without it, in its source language (English), whatever the API user's
  language. «Probar conexión» stores the active languages and each run sends the code of the site's base language
  (`App\Connectors\Odoo\OdooLanguage`: `es` → `es_PY`, else `es_419`, `es_ES` or any `es_*`). Odoo refuses a
  language that is not active («Invalid language code»), so when Odoo has none for the site the panel warns and the
  texts arrive in English; a language turned off after the test is checked at the start of each run and dropped. What
  the site writes in Odoo (the order's note line, the CRM lead) is already in the site's language.
- **Who decides** (`product_owner`):
  - `keep_manual` (default): products created by the connector are updated in full; products that already existed on
    the site and were matched by SKU (`default_code` = `sku`) only get **price and stock**. A product created by the
    connector and edited on the site afterwards keeps its texts and images (counted as «edited on the site»).
  - `odoo` («Odoo decides», asks for confirmation): every mapped field of the linked products is overwritten.
  - Site products without a match in Odoo are never touched; products are never matched by name.
- **Prices** (`price_source`): the sales price (`lst_price`, variant extras included) or a price list with fixed prices
  only, all of its items read (a list with percentages, formulas, quantities or dates, or none chosen, falls back to the
  sales price and says so). Prices are taken as **VAT included**. If Odoo sells in another currency than the shop
  (`cms.shop.currency`, PYG) no price is imported and the run fails with that message.
- **Warehouse** (`warehouse_id`): stock of one warehouse or of all; Odoo decides the stock (`floor(qty_available)`).
  Between two syncs the site sells with its own number and the next run overwrites it with Odoo's (the shop never
  refuses a payment for stock).
- **Every** 15, 30 or 60 minutes (`sync_every_minutes`), and **Publish on import** (`publish_on_import`, off: new
  products arrive as drafts so the owner reviews them).
- Variants: one site variant per active `product.product` («Size: M / Colour: Blue»); images: the template's
  `image_1920`, downloaded only when it changed, up to `cms.odoo.image_max_bytes`.
- Archived, no longer for sale, outside the filter or deleted in Odoo → **draft** on the site (never deleted: orders
  point to them). A product the sync turned from published into a draft is published again when it comes back to the
  filter; one that was already a draft stays one. Deletions are found by the daily reconciliation (on a large catalog
  it goes on over several runs) or «Sincronizar todo».
- Runs read in batches of `cms.odoo.batch_size` (50) after a `(write_date, id)` cursor saved after each batch, and
  stop after `cms.odoo.run_seconds` (40). Odoo sends `write_date` cut to the second, so a second holding more records
  than a batch (an import, a mass edit) is read by id. A large first import spreads over several minutes and the
  panel shows «Importando: 120 de 340». Writes go through `ProductOperations` with the system author «Odoo»; stock
  through the query builder like `StockLedger`. Odoo dates a record by the start of the transaction that saved it, so
  once a stream has caught up, the next run reads the last 5 minutes behind its cursor once more
  (`OdooCatalogSync::OVERLAP_SECONDS`): a save that finished after a run read past its date is not lost.
- Changing the filter, who decides, the warehouse, the language or a fixed price of the chosen pricelist (in the panel,
  by MCP or in Odoo) moves no `write_date`: the next run notices it and reads every product again, like «Sincronizar
  todo». A «Sincronizar todo» pressed while a run is going wins over that run's progress; a «Sincronizar ahora» pressed
  then stays pending for the next minute.

### Website orders (site → Odoo)

`App\Services\Odoo\Outbox\OdooOrderSender`, through the outbox.

- **When** (`order_trigger`): `placed_manual` (default) sends orders paid online once paid and orders with bank
  transfer or cash as soon as they are placed (the seller sees the quotation while waiting for the money);
  `paid_only` waits until every order is paid (a manual one when the seller marks it paid).
- **Confirm in Odoo** (`confirm_orders`, off): off leaves a **quotation**; on calls `action_confirm` (Odoo reserves
  stock and starts its deliveries and invoices).
- **Shipping product** (`shipping_product_id`): an Odoo service product for the shipping line; without it the cost is
  written in a note line and Odoo's total ends lower (the order shows «total differs»). **The shipping product must
  have no tax, or a tax-included price**: the site sends the shipping cost as it charged it (VAT included), and with
  a tax added on top Odoo's total is higher and the order shows «El total en Odoo es distinto».
- Delivery address, payment method and the customer's notes go in a last note line of the order (`line_note`), never in
  the order's `note`: since Odoo 16 that is the company's «Terms and conditions», printed on the quotation.
- **Sales team** (`orders_team_id`), optional.
- **No salesperson** (`user_id` sent as `false`): by default Odoo makes the customer's salesperson or, without one, the
  creator (the integration user) the salesperson. Neither is right for a web order, and with an integration user on
  «Sales / User: own documents only» a customer that has another salesperson even makes the order lines fail with an
  access error. Verified on Odoo 19: with `false` the order stays without salesperson after `action_confirm` and keeps
  its team; the seller assigns it in Odoo.
- Idempotent: before creating, it looks for a `sale.order` with `client_order_ref` = the site's order number. The
  customer is looked up by email (`=ilike`) and created only when missing (country `cms.odoo.country`, PY); an existing
  customer is never edited. Each line uses the linked `product.product`, or the only Odoo variant with the same SKU;
  otherwise the order fails with «product not linked». An order cancelled on the site while it waited in the queue is
  not created in Odoo (it fails with that reason); one a previous attempt already created is paired but not confirmed.

### Contact forms to the CRM (site → Odoo)

`App\Services\Odoo\Outbox\OdooLeadSender`, through the outbox. `App\Events\Forms\SubmissionReceived` is dispatched by
the contact form after it is saved (only submissions that passed reCAPTCHA).

- **Forms** (`lead_forms`): `all` («Todos los formularios», also forms added later) or the ticked `cms.forms` keys,
  stored separated by commas.
- **Source** (`lead_source`, default «Website <domain>», created in `utm.source` when missing; medium «Website») and
  **sales team** (`leads_team_id`).
- **No salesperson** (`user_id` sent as `false`): without it Odoo makes the integration user the salesperson of every
  lead. Verified on Odoo 19: the lead stays without salesperson and keeps the chosen team; the team only assigns one
  if the seller turned on Odoo's own lead assignment.
- The lead's description carries `[Ruweb #<id>]`, so a lead is never created twice.

## The outbox: retries and order states

Orders and leads wait in `odoo_outbox` (one row per order or submission). `odoo:send-outbox` sends up to
`cms.odoo.outbox_batch_size` (10) per run.

- Odoo unreachable, timeout or an unexpected answer → retried after **1, 5, 15, 60 and 240 minutes** (the last wait
  repeats; `cms.odoo.retry_minutes`) up to **8 attempts** (`cms.odoo.max_attempts`), then **failed**.
- Data errors (Odoo rejects the data, access denied, app missing, wrong key, product not linked) → **failed** at once:
  they need a person.
- Rows of a feature that is off stay pending and are sent when it is turned on.

On the order (**Admin > Orders > order**, administrators and editors see it):

| State | Shown |
|---|---|
| `pending` | «Waiting to be sent», the next attempt and, while it is later than now, **Reintentar ahora** (administrators): the order is due at once, keeping its attempts (use it when Odoo is back) |
| `sending` | «Sending» |
| `sent` | «Sent», the Odoo reference (`S00042`), «Open in Odoo», quotation or confirmed, and «total differs» when it applies |
| `failed` | «Could not be sent», the reason in plain words and **Reintentar** (administrators) |

The connector detail shows pending and failed sends with **Reintentar los que fallaron** (every failed order and lead
back to the queue; the same as `odoo:send-outbox --retry-failed`).

## Moving to another Odoo: «Volver a emparejar»

The site pairs its records with Odoo ids: products and variants (`product.template` / `product.product` in
`odoo_links`), customers (`res.partner` by email) and the orders and leads already sent (the Odoo record in
`odoo_outbox`). Those ids only mean something in the database they came from. When the site moves to **another Odoo
database** (another company, a new database, a migration that renumbered records), they must be forgotten; when it is
the **same database** under a new address, or a copy of it (staging and production share ids), they must stay.

- **Saving another address or database** in «Conexión» while records are paired asks which one it is (the form shows
  the choice; without it nothing is saved): «Es otro Odoo: volver a emparejar» or «Es el mismo Odoo: conservar los
  vínculos». A first connection, or a new user, key or transport, never asks. With «Guardar y probar» the reminder to
  pick the feature settings of the new database again comes with the test's result, ok or failed.
- **«Volver a emparejar»** (section «Estado» of the detail, confirmed in a dialog that lists what is forgotten) does the
  same at any time, for example after choosing «conservar» by mistake.

What it does (`OdooConnectionOperations::rematch()`, one transaction, holding the catalog run's lock and the outbox's
`OdooOutbox::LOCK`, which `odoo:send-outbox` holds while it sends each order or lead, so neither a run nor a send in
progress can write old ids or customer links back; refused with «Se está sincronizando el catálogo o enviando un
pedido» while either goes on, and a send waits for the rematch to finish):

| Record | What happens |
|---|---|
| Product, variant and customer links | Deleted. The next runs pair products again by **internal reference** (`default_code` = `sku`, never by name) and customers by email, as on a first import |
| Orders and leads already sent | Their outbox row stays `sent` without its Odoo id, marked `previous_database` (`warning`) and keeping its reference (`odoo_name`). They are **not sent again**, also when the order is queued once more (a bank transfer or cash order is queued when placed and again when the seller marks it paid). The order shows «Se envió a la base de Odoo anterior (S00042)» and no longer offers «Abrir en Odoo» (it would open another record in the new Odoo) |
| Orders and leads waiting or failed | Kept in the queue without their old Odoo id; when sent they are looked up by number in the new Odoo first. The confirmation dialog does not count them as «enviados»: they are sent again |
| Feature settings with an Odoo id | Emptied: catalog filter category or tag, price list, warehouse, shipping product, order and lead teams. Picked again in «Funciones» after a test |
| Catalog | «Sincronizar todo»: every cursor back to the start, then the reconciliation |
| Site products, orders, forms | **Never deleted**. Nothing is written in Odoo |

After it, products paired again by reference are treated as **paired by SKU**: they only receive price and stock (with
«Odoo manda», everything), so texts and images stay as the site has them. A linked product **without an internal
reference** cannot pair again: the new database brings it as a new draft. The dialog and the detail say how many there
are before confirming. The Odoo ids in the feature settings (price list, warehouse, shipping product, teams, filter
category or tag) are emptied too, because the catalog run and the sends start within a minute and those ids mean
other records, or none, in the new database: test the connection and pick them again in «Funciones». Until then a
category or tag filter stops the catalog («filtro incompleto»), a price list price source reports `pricelist_unset`
and uses the sales price, stock is the total of every warehouse, and orders and leads go without a team or shipping
product.

Each rematch is recorded as the connector's activity (the `rematch` row of `odoo_sync_cursors`: date, who, reason
`manual` or `connection_changed`, and the counts), shown in «Estado» as «Última vez» and in MCP as
`odoo_status.rematch.last`, and logged without secrets.

## Warnings in the panel

The card of the Connectors grid and the detail show, without depending on email
([email.md](email.md): no panel feature may depend on mail going out):

- the API key expiring within 14 days, or expired (any Odoo version: 18 and 19 both cap keys at three months);
- **Odoo does not answer** after `cms.odoo.failing_runs_before_alert` (5) catalog runs in a row that could not reach
  Odoo (the site keeps selling with what it last brought);
- sends to Odoo that failed.

## Commands

| Command | What it does |
|---|---|
| `php artisan odoo:sync-catalog` | Scheduled every minute (`withoutOverlapping`); runs when due (interval, «Sincronizar ahora», unfinished run). `--now` runs even if not due; `--full` reads everything again and reconciles. Prints counts and error texts, never credentials. |
| `php artisan odoo:send-outbox` | Scheduled every minute (`withoutOverlapping`); sends orders and leads that are due. `--retry-failed` first puts failed rows back in the queue. |

Both answer «off» and do nothing while the connector, the feature or the connection is missing. Scheduling lives in
`routes/console.php`; the client is bound lazily by `App\Providers\ConnectorServiceProvider` (no call to Odoo happens
when it is resolved).

## MCP

`connectors_list` and `connectors_get` return for `odoo` an `odoo_status` block ([mcp.md](mcp.md#connectors)):
`enabled`, `connected`, `tested_at`, `test` (`status` ok / failed / null when not tested since the connection changed,
`reason` and `message` of a failed test, `last_success_at`), `version`, `transport`, `modules`, `language` (the Odoo code the catalog is read
in, or null), `features` (`enabled`, `available`,
`missing_modules` per feature), `catalog` (`status`, `last_run_at`, `last_success_at`, `requested`, `progress`,
`counts`, `errors` as texts, `consecutive_failures`, `failing`), `queue` (`pending`, `failed`), `api_key_saved`,
`api_key_expires_on`, `api_key_days_left`, `api_key_warning`, `api_key_location` and `rematch` (`links`: paired
records, `last`: the last «Volver a emparejar» with `at`, `reason`, `by` and `counts`, or null). It is read-only and never asks
Odoo anything. `connectors_update` can change the features and their settings (validated by `rules()`) and the
connection (through `OdooConnectionOperations::saveConnection()`, like the panel), never the API key. Another address or
database there keeps the links to the previous Odoo (it may be a copy) and answers the warning `odoo_links_kept`. The card's
actions are the tools `odoo_test` («Probar conexión»), `odoo_sync {full?}` («Sincronizar ahora» / «Sincronizar todo»),
`odoo_retry {order_id?}` («Reintentar» one order or every failed sending; on an order still waiting for a later
attempt, «Reintentar ahora») and `odoo_rematch {confirm: true}` («Volver a emparejar», answers `forgotten`), with the
same operations as the panel. The `odoo_credentials` requirement says whether
the connection is missing, saved but not tested, working, or saved with a failed last test.
**Saving the API key exists only in the panel.**

## Security

- The API key is stored encrypted in `connectors.secrets`, bound to the site origin (a copy restored under another
  domain or `APP_KEY` asks for it again). It is never shown again, never sent to MCP, HTML, logs or exceptions
  (`App\Connectors\Odoo\OdooCredentials` hides it from dumps); Odoo's error texts are stored cut to 500 characters with
  the key replaced by `[hidden]`.
- `App\Connectors\Odoo\OdooAllowlist` is checked before every request: reads only on catalog, company, currency,
  country, user/app detection, partner, order, CRM and UTM models; `create` only on `res.partner`, `sale.order`,
  `crm.lead` and `utm.source`; the only business method is `sale.order.action_confirm`. **Never `unlink`, never `write`
  on products**: the site does not write Odoo's catalog.
- https only (http and private addresses only with `CMS_ODOO_ALLOW_HTTP` in `local`/`testing`), private, loopback and
  link-local addresses refused, redirects to another host not followed, XML with DOCTYPE/ENTITY refused (XXE), timeouts
  `cms.odoo.timeout` (20 s) and `cms.odoo.connect_timeout` (5 s).
- Administrators only: the detail, its actions and «Reintentar» on the order (editors get 403).

## To verify against a real Odoo ✱

The connector is built and tested against `tests/Support/FakeOdooClient.php` and recorded answers, and was tried
against Odoo 18 and 19 Community in Docker (2026-12-01). Confirmed there:

- `GET /web/version` answers on 19 (404 on 18, which is why «Automatic» asks `common.version` over XML-RPC first);
- a «Sales / User» can read `ir.module.module` (the plan B through `ir.model` stays for stricter users);
- field names: `product_tag_ids`, `type` (`consu`/`service`/`combo`) and `is_storable` on 18 and 19, `tax_id` (18) /
  `tax_ids` (19) on order lines, `image_variant_1920`;
- `=ilike` on `res.partner.email` (case-insensitive);
- `lang` in the context over XML-RPC (18) and JSON-2 (19), and the refusal of an inactive language;
- API keys with a mandatory expiry of three months at most on 18 and 19;
- JSON-2 `res.users/context_get` answers with the uid of the key's owner (19).

Still open ✱, before the first client on an Odoo.sh development branch (never production):

- the exact message of Odoo Online Standard without API (today matched as «plan without API» by text);
- JSON-2 on a 19 server: the 404 of a missing model and of JSON-2 turned off;
- the default `type` of `crm.lead` (with and without «Leads» turned on in the CRM settings) and the «Open in Odoo»
  URL on 17+ (`/odoo/sales/<id>`);
- prices with or without VAT in Odoo's default sales tax;
- a full import of a real catalog within `cms.odoo.run_seconds` on shared hosting.

## Files

| Part | Where |
|---|---|
| Connector, contracts, client, transports | `app/Connectors/Odoo/` |
| Panel operations and status | `app/Services/Connectors/Odoo/OdooConnectionOperations.php`, `app/Services/Connectors/Odoo/OdooStatus.php` |
| Catalog | `app/Services/Odoo/Catalog/OdooCatalogSync.php` and its mapper, stock, images and reconciler |
| Outbox | `app/Services/Odoo/Outbox/OdooOutbox.php`, `app/Listeners/Odoo/QueueOrderForOdoo.php`, `app/Listeners/Odoo/QueueLeadForOdoo.php` |
| Panel | `app/Http/Controllers/Admin/OdooConnectorController.php`, `resources/views/admin/connectors/odoo.blade.php`, `routes/connectors-admin-odoo.php`, `routes/odoo-outbox-admin.php` |
| Tables | `odoo_links`, `odoo_sync_cursors`, `odoo_outbox` (created on every site; turning the connector off deletes nothing) |
| Tests | `tests/Feature/Odoo/`, `tests/Unit/Odoo/`, `tests/Feature/Odoo/OdooEndToEndTest.php` |
