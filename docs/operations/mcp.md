# MCP Integration

> The agent-facing surface: a JSON-RPC MCP server and a parallel REST API, both under `/mcp` behind the
> `mcp.auth` middleware, sharing the same business rules as the admin.

## Contents

- Surfaces And Authentication
- MCP Server Protocol
- Tools
- REST Endpoints
- Writable Settings Allowlist
- Adding A Tool

## Surfaces And Authentication

| Surface | Base | Use |
|---|---|---|
| MCP server (JSON-RPC 2.0) | `POST /mcp/rpc` | Agents and MCP clients |
| REST API | `/mcp/*` | Direct integrations and scripts |

Both are registered in `bootstrap/app.php` with the `mcp` prefix and middleware group. The group runs
`AuthenticateMcpApiKey` first, then `EnforceMcpScopes` and `Illuminate\Routing\Middleware\SubstituteBindings`, so REST parameters
`{page}`, `{post}`, `{media}` and `{menu}` resolve persisted records. Missing records return 404 only after
valid authentication; missing or invalid tokens return 401. `{key}` for settings remains a plain string.
Policies evaluate the user resolved from the token on both REST and JSON-RPC, independently of any browser
session.

```http
Authorization: Bearer <token>
```

- **Named API keys** for system-to-system use. Each integration has its own hashed key, name, optional
  expiration and scope. The MCP screen displays plaintext only immediately after creation and supports
  individual revocation. Existing keys migrate as full-access keys without changing their value. The
  legacy rotation helper still rotates its prior key; creating a named key preserves other integrations.
  Revoked or expired migrated keys cannot fall back to legacy authentication.
- Scopes apply to both REST and JSON-RPC: `read-only` permits reads; `draft-only` also permits creating and
  updating page/post drafts; `full` permits operations within the owner's role. Draft-only keys cannot
  publish, unpublish an existing published row, delete or reset anything, edit published content live, or mutate
  media, settings, menus, taxonomies or redirects. Draft status is checked
  under a row lock within the mutation transaction, so concurrent publishing cannot bypass the scope.
  Unknown future RPC tools are denied for restricted keys until explicitly classified.
- API keys are the sole authentication method. Legacy OAuth tokens are rejected, and authorization,
  token exchange and OAuth discovery endpoints are unavailable. Replace old OAuth integrations with named keys.

Start with [connect and recover agent access](agent-access.md) for the panel-to-client workflow, compatibility
and recovery procedures. See [account security](../admin/account-security.md) for second-factor enforcement and
credential revocation on password or identity changes.

`mcp` is reserved for the API.

## MCP Server Protocol

JSON-RPC 2.0 with `initialize`, `tools/list` and `tools/call`:

```json
{ "jsonrpc": "2.0", "id": 1, "method": "tools/call",
  "params": { "name": "pages_list", "arguments": { "status": "draft" } } }
```

Clients discover the tool list through `tools/list` rather than hardcoding it.

A controller response with HTTP status >= 400 becomes a tool result with `isError: true` and retains
its diagnostic in `content`. The RPC envelope may still use HTTP 200: clients must inspect `error`
and `result.isError`, not only transport status. Successful controller responses set `isError: false`.
REST keeps its original HTTP status (for example, 422 for a setting outside the writable allowlist, 404 for a
key that does not exist).

Permission refusals — credential scope, account role, custom-code permission or a draft-only edit of a
published record — answer HTTP 200 with JSON-RPC `error.code: -32003` and `error.data.reason`
(`scope_denied` or `forbidden`), plus `scope`, `tool` and, for custom code, `required_scope` and
`required_account_permission`. They are answers, not failures: `-32603` is reserved for real server errors,
and HTTP 200 lets clients relay the refusal to the agent instead of reporting a failed transport. REST keeps
HTTP 403.

Writes that store composition HTML (`pages_create_draft`, `pages_update_draft`, `content_propose`) add
top-level `warnings` when sanitization discarded submitted markup: `code: markup_removed`, the `field`, and
`removed` entries such as `<script>`, `p[onclick]` or `.unknown-class`. The write still succeeds with the
sanitized fragment; reread it before relying on the stored markup.

## Tools

Defined in `app/Mcp/ToolRegistry.php`:

| Group | Tools |
|---|---|
| Discovery | `cms_capabilities`, `cms_schema`, `locales_list` |
| Content / languages | `content_translate`, `content_translation_changes`, `content_translation_acknowledge`, `content_publication`, `content_preview`, `content_preview_revoke`, `content_read_field`, `locales_configure` |
| History and review | `content_versions`, `content_version`, `content_diff`, `content_restore`, `content_propose`, `content_review_request`, `content_review_decide`, `content_review_comment`, `content_reviews` |
| Pages | `pages_list`, `pages_get`, `pages_create_draft`, `pages_update_draft`, `pages_update`, `pages_publish`, `pages_delete` |
| Posts | `posts_list`, `posts_get`, `posts_create_draft`, `posts_update_draft`, `posts_update`, `posts_publish`, `posts_delete` |
| Shop catalog (only while the shop catalog is on) | `products_list`, `products_get`, `products_create_draft`, `products_update_draft`, `products_update`, `products_publish`, `products_delete` |
| Orders and payments (catalog on, while selling or while orders exist) | `orders_list`, `orders_get`, `orders_transition`, `orders_note`, `payments_confirm`, `payments_fail`, `payments_refund` |
| Payment methods and shipping (catalog on; administrator only) | `payment_methods_list`, `payment_methods_update`, `shipping_zones_list`, `shipping_zones_update` |
| Connectors (administrator only) | `connectors_list`, `connectors_get`, `connectors_preview`, `connectors_update`, `connectors_rotate_token`, `odoo_test`, `odoo_sync`, `odoo_retry`, `odoo_rematch` |
| Support activity (administrator only, read-only) | `support_activity_list` |
| Taxonomies | `taxonomies_list`, `taxonomies_get`, `taxonomies_create`, `taxonomies_update`, `taxonomies_translate`, `taxonomies_delete` |
| Media | `media_list`, `media_get`, `media_update_metadata`, `media_authorize_upload`, `media_usages`, `media_delete` |
| Settings | `settings_list`, `settings_get`, `settings_update`, `settings_update_batch`, `settings_reset` |
| Menus | `menus_list`, `menus_get`, `menus_create`, `menus_update`, `menus_sync_items`, `menus_delete` |
| Redirects and 404s | `redirects_list`, `redirects_create`, `redirects_update`, `redirects_delete`, `not_found_list`, `not_found_forget` |
| Form inbox | `submissions_list`, `submissions_get`, `submissions_assign`, `submissions_set_status`, `submissions_add_note`, `submissions_retry_notification`, `submissions_delete` |
| Custom code | `custom_code_list`, `custom_code_get`, `custom_code_destinations`, `custom_code_save`, `custom_code_activate`, `custom_code_deactivate`, `custom_code_evaluate` |

`tests/Feature/McpSurfaceContractTest.php` fails when a registered tool is missing from this table, has no
dispatcher handler or is a read that restricted credentials cannot call. Keeping the MCP surface complete when a
feature is added is a checklist of its own: [mcp-surface.md](mcp-surface.md).

The surface mirrors the Live Editor. `*_create_draft` and `*_update_draft` only touch drafts. `pages_update` /
`posts_update` patch a record in place like the Live Editor: drafts for anyone with the role, and published
content live (it stays published) **for administrators only**; editors change published content through
`content_propose`, and `content_review_request` / `content_review_decide` apply that exact proposal. Publishing is
its own call and republishing keeps the original `published_at`; no edit ever silently unpublishes a record.
`pages_delete` / `posts_delete` remove a record permanently: menu links to it are removed and its translations
kept, both listed in `warnings`; the base-language homepage cannot be deleted until another page is chosen with
`settings_update` (`homepage_translation_group_id`). Every write runs inside a transaction with a row lock and
records one restorable version of its result.

### Shop catalog

With the optional shop module off (the default; an administrator switches it in Settings > Shop or with
`settings_update` on `shop_mode`) the `products_*` tools are not listed, calling one answers `-32601` and the
`/mcp/products` REST routes answer 404. With `catalog` or `checkout` they
behave like the post tools over `App\Services\Products\ProductOperations`, the operation the panel uses
([../shop/catalog.md](../shop/catalog.md)):

- `revision` comes from `ProductOperations::revision()`: the editorial fingerprint plus the variant list, so a
  change to one variant also makes an older `expected_revision` stale (`-32009`, nothing written).
- Prices are integers in `cms.shop.currency` (`150000`, never `"150.000"`); `null` is a product without a public
  price. `price_amount` of a product with variants is ignored by the catalog: each variant carries its own.
- `variants` is the whole list: rows with `id` are kept and updated, rows without one are created and stored
  rows missing from the list are deleted. `has_variants: true` needs at least one; `false` removes them.
- Commerce fields (`sku`, prices, stock, weight, dimensions, variants) live on the base-language row; sending them
  for a translation is a `-32602`. `sku` is unique across products and variants.
- `products_create_draft` accepts `operation_key`; draft-only credentials may call it and `products_update_draft`
  (drafts only). `products_update` (live edit) is full scope; publishing and deleting are administrator-only.
  Scheduling, expiry and unpublishing use `content_publication` (`type: products`).
- `categories` (ids of `category` terms from `taxonomies_list`, base language of the product, up to 20) replaces
  the product's list; `[]` empties it and omitting the key keeps it. `brands` works the same way.
- `products_delete` removes the variants with the product and reports removed menu links and kept translations
  in `warnings`.

REST mirror (`routes/mcp-shop.php`): `GET /mcp/products`, `GET /mcp/products/{product}`,
`POST /mcp/products/drafts`, `PATCH /mcp/products/{product}/draft`, `PATCH /mcp/products/{product}`,
`POST /mcp/products/{product}/publish`, `DELETE /mcp/products/{product}`.

`menus_sync_items` item types derive from `MenuOperations::linkableTypes()`: `custom_link`, `page`, `post`,
`taxonomy` and, while the catalog is on, `product` (`linkable_id` = product id). With the catalog off, product items
the menu already stores (as `menus_get` returns them) are kept when sent back; a new one is a `-32602`.

### Orders and payments

Selling online follows the panel (`app/Http/Controllers/McpOrderController.php`). The `orders_*` and `payments_*`
tools exist while the catalog is on **and** the shop sells (`checkout`) or already has orders, like the "Orders"
sidebar entry, so orders placed before selling was turned off stay manageable. `payment_methods_*` and
`shipping_zones_*` exist with the catalog on, so an agent can complete what `settings_update` on `shop_mode` reports
as missing before selling. With the shop off none is listed, calling one answers `-32601` and the REST routes
answer 404. Writes go through `App\Services\Shop\OrderOperations` and `PaymentOperations`, the operations the panel
uses; `App\Policies\OrderPolicy` decides the role.

- **Never returned**: the order access token, its hash or the order page URL (only the customer email carries
  them), payment method keys (Bancard public and private keys) and provider payloads (a Bancard notification
  carries its md5 token and `security_information`). Payment events show only `type`, `token_valid`,
  `status_before` and `created_at`.
- `orders_list {status?, payment_method?, from?, to?, search?, page?, per_page?}` and `orders_get {order_id}`: any
  CMS role. Amounts are integers in `currency`. `revision` covers status, internal notes, stock shortfall and every
  attempt's status; `payments_*` take the revision **of the order**.
- `orders_transition {order_id, expected_revision, status}` with `fulfilled` (any CMS role), `cancelled`, `paid`
  (confirms the pending manual attempt) or `refunded` (through the provider) — administrator for the last three.
  Cancelling a pending order whose online attempt reached the provider asks the provider first: paid there → the
  payment is applied (the order becomes paid) and the cancellation is refused (`-32602`, refund instead); not paid →
  cancelled at the provider. Repeating the current status is a no-op; an impossible move is `-32602`.
- `orders_note {order_id, expected_revision, internal_notes}` replaces the internal notes (any CMS role).
- `payments_confirm` / `payments_fail {payment_id, expected_revision}`: manual methods only (bank transfer, cash on
  delivery), administrator. `payments_refund {payment_id, expected_revision, manual?}`: through the provider, or
  `manual: true` once the money was returned by hand; when Bancard already settled the transaction the error says
  so and nothing changes.
- `payment_methods_list` / `payment_methods_update {method, expected_revision, enabled?, sort_order?, settings?,
  credentials?}`: administrator. `settings` patches the public fields (`setting_keys`; `null` removes one; unknown
  keys are ignored and reported in `warnings`). Bancard takes `credentials {environment, public_key, private_key}`
  of one environment: stored encrypted and bound to this site's origin, write-only (responses say only
  `credentials.<environment>.configured`). An enabled method must stay complete and, while selling, no change may
  leave the checkout without a payment method or delivery option (`CheckoutReadiness::guard()`, as in the panel):
  either is `-32602` with nothing saved. The Bancard
  environment (test or production) is switched only in the panel, which asks for confirmation.
- `shipping_zones_list` / `shipping_zones_update {expected_revision, zones?, pickup_enabled?, pickup_address?}`:
  administrator. `zones` is the whole list (rows with `id` updated, without one created, missing ones deleted and
  reported in `warnings`; orders keep the name and price they copied); list order is the display order.
- Reads (`orders_list`, `orders_get`, `payment_methods_list`, `shipping_zones_list`) are allowed to read-only and
  draft-only credentials (still with the role above); every write needs full scope.
- Charges Bancard collected for an attempt already failed or expired, or for another amount, are reversed
  automatically when MCP applies a provider answer too (`StrayChargeOperations::apply()`); `orders_get` shows the
  outcome as payment events `late_payment_reversed`, `late_payment_review` and `late_payment_resolved`. Marking a
  charge in review as resolved is a panel action, with no tool
  ([../shop/payments.md](../shop/payments.md#stray-charges-late-payment-and-another-amount)).
- «Copiar enlace del pedido» (order detail) is a panel action with no tool, on purpose (exemption to the rule of
  [mcp-surface.md](mcp-surface.md)). The link is the order's access token: whoever has it sees the customer's data
  and can pay the order, it never expires, and it is meant for a person to paste into WhatsApp. Through MCP any CMS
  role with a read-only key reads orders (`orders_list`, `orders_get`), so a tool would let any agent key collect a
  working link for every order; the orders tools promise above never to return it. The panel hands it out one order
  at a time, by POST, to a signed-in user, at most 30 a minute (`throttle:30,1`), and logs each copy. An agent that
  needs the customer to get the order asks
  a person to copy the link in the panel.

REST mirror (`routes/mcp-shop-checkout.php`): `GET /mcp/orders`, `GET /mcp/orders/{order}`,
`POST /mcp/orders/{order}/transition`, `POST /mcp/orders/{order}/note`, `POST /mcp/payments/{payment}/confirm`,
`POST /mcp/payments/{payment}/fail`, `POST /mcp/payments/{payment}/refund`, `GET /mcp/payment-methods`,
`PATCH /mcp/payment-methods/{method}`, `GET /mcp/shipping-zones`, `PATCH /mcp/shipping-zones`.

### Connectors

Admin > Connectors ([connectors.md](connectors.md)) exists on every site, so the `connectors_*` tools are always
listed, whatever the shop mode. All of them require an administrator account (an editor gets `-32003`); writes go
through `App\Services\Connectors\ConnectorOperations`, the operation the panel uses.

- **The feed token and the feed URL are secret and never appear in any MCP or REST response**, like transport
  credentials ([mcp-surface.md](mcp-surface.md)). The administrator copies the URL from the panel
  (`/admin/connectors/{key}`); responses only say where (`feed_url_location`).
- `connectors_list` and `connectors_get` return `status` (`available`, `needs_action`, `connected`,
  `needs_reconnect`: Meta rejected the «Connect with Facebook» connection and an administrator must connect again,
  `failing`: active but the last connection test failed, the reason in `odoo_status.test`), the
  requirements (an unmet `shop_catalog` one carries `resolution`: `settings_update` on `shop_mode` with
  `catalog`), effective `settings`, `defaults`, `setting_keys`, the last feed totals (`last_item_count`,
  `last_skipped_count`), `last_meta_fetched_at`, the last fetch by any client and `revision`.
- `connectors_preview {connector, limit?}` walks the catalog through the connector without writing anything (no
  counters either): `included`, `skipped`, the first `limit` (default 20, max 100) included items as the connector
  checks them (`price_amount` in `currency`; `null` `brand`/`availability` mean the connector default), every
  skip reason in `skipped_reasons` and notices that do not skip in `notices` (each list bounded to 200, with
  `*_total`). With the catalog off it answers zeros plus the unmet requirement.
- `connectors_update {connector, expected_revision, enabled?, settings?}` patches settings (validated with the
  connector rules; unknown keys are ignored and reported in `warnings` as `unknown_setting`) and/or switches the
  connector on or off, in one transaction: a stale revision is `-32009` and an activation refused by an unmet
  requirement is `-32602`, with nothing saved. Deactivating keeps settings and the URL.
- `connectors_rotate_token {connector, expected_revision}` makes the previous URL stop working at once and answers
  only `rotated_at` and the new `revision`. For `amiba_chat` it rotates the key of its product search (answers
  `key_location` instead of `feed_url_location`). Connectors without a token (`bancard`, `meta_pixel`, `odoo`) answer
  `-32602` (REST: 404); `connectors_preview` answers that for every connector without a feed, `amiba_chat` included.
- `meta` also returns `meta_connection` in `connectors_list` and `connectors_get`
  ([connectors.md](connectors.md#connect-with-facebook-v2)): `mode` (`manual` or `connected`), `connected`,
  `needs_reconnect`, `business_id`, `catalog` (`id`, `name`), `product_feed_id`, `connected_at`, `token_ends_in` (last
  4 characters), `last_error` (panel language; for example Meta not answering for several days) and
  `connect_location`. **Connecting, choosing the catalog and disconnecting happen only in the admin panel** (they
  need the administrator's Facebook login); no tool does them and the Graph token never appears in any response.
- `meta_pixel` ([meta-pixel.md](meta-pixel.md)) has `setting_keys` `pixel_id` and `test_event_code`, and an extra
  `conversions_api` block: `token_configured` (a usable Conversions API token is saved), `token_needs_reentry`
  (one is saved but was entered under another origin or `APP_KEY`), `token_location`, `graph_api_version` and
  `events`. **The access token is set only in the panel and never appears in any response**; an `access_token`
  sent in `settings` is ignored and reported as `unknown_setting`.
- `amiba_chat` ([connectors.md](connectors.md#amiba-chatbot-card)) has `setting_keys` `handle` and `hide_on_checkout`,
  and an `amiba_chat` block in `connectors_list` and `connectors_get`: `handle` (public: it is in the HTML of every
  page), `on_public_pages`, `hide_on_checkout`, `loader_url`, `site_origin` (the exact line to add to the widget's
  allowed origins in Amiba), `allowed_origin_hint` and `test_location`. `connectors_update` accepts the handle alone or
  the snippet pasted from Amiba (only the handle is kept; anything else is `-32602`). The test against Amiba's API runs
  only in the panel. The `products_search` setting switches the product search an Amiba function calls
  ([connectors.md](connectors.md#amiba-product-search)); the block's `products_search` reports `enabled`, `answering`
  (a request with the key gets products now), `state` (`answering`, `connector_off`, `products_search_off`,
  `shop_off`), `url` (with `{{parameters.consulta}}`), `method`, `key_header` (`X-Ruweb-Key`), `key_location` and
  `amiba_function` (`name`, `description`, `parameter`, `parameter_description`, `agent_instructions`: the texts the
  panel suggests). **The key is never returned**; `connectors_rotate_token` rotates it. «Mostrar clave» and «Probar
  búsqueda» are panel actions with no tool, on purpose (exemption to the rule of [mcp-surface.md](mcp-surface.md)):
  the first hands out the secret, which MCP never returns, like the feed URL; the second only previews public catalog
  data that `products_list`/`products_get` already read.
- `odoo` ([odoo.md](odoo.md#mcp)) has an `odoo_status` block in `connectors_list` and `connectors_get`: `enabled`,
  `connected`, `tested_at`, `version`, `transport`, `modules`, `language` (Odoo code the catalog is read in, or null),
  `features` (per feature `enabled`, `available`, `missing_modules`), `catalog` (`status`, `last_run_at`, `last_success_at`, `requested`, `progress`, `counts`,
  `errors`, `consecutive_failures`, `failing`), `queue` (`pending`, `failed`), `api_key_saved`, `api_key_expires_on`,
  `api_key_days_left`, `api_key_warning`, `api_key_location` and `rematch` (`links`, and `last`: the last «Volver a
  emparejar» with `at`, `reason`, `by`, `counts`). Read-only: nothing is asked to Odoo. **The API key is
  saved only in the panel and never appears in any response.** `connectors_update` changes the features and their
  settings, and the connection (`url`, `database`, `login`, `transport`, `api_key_expires_on`) through the panel's
  operation: the URL is reduced to its https origin and the last test is forgotten; another address or database keeps
  the links to the previous Odoo and answers the warning `odoo_links_kept`. `odoo` has no feed, so
  `connectors_preview` and `connectors_rotate_token` answer `-32602`. The card's actions are tools of their own:
  `odoo_test` («Probar conexión»: asks Odoo now and answers `ok`, `error` with `reason` and `message`, never Odoo's raw
  answer, and `odoo_status`), `odoo_sync {full?}` («Sincronizar ahora», or «Sincronizar todo» with `full`; the
  scheduler runs it within a minute), `odoo_retry {order_id?}` («Reintentar» of one order, or every failed order and
  contact form; answers `queued`) and `odoo_rematch {confirm: true}` («Volver a emparejar» after moving to another Odoo
  database: forgets every Odoo id, empties the Odoo ids of the feature settings (pick them again with
  `connectors_update` after `odoo_test`) and pairs the catalog again by internal reference; orders and contact forms
  already sent stay sent and are not sent again; deletes nothing of the site; `-32602` while a catalog run or a send to Odoo
  is going on; answers `forgotten`).
- `connectors_list`, `connectors_get` and `connectors_preview` are allowed to read-only and draft-only credentials
  (still administrator only); `connectors_update`, `connectors_rotate_token` and the `odoo_*` tools need full scope.

REST mirror: `GET /mcp/connectors`, `GET /mcp/connectors/{connector}`, `GET /mcp/connectors/{connector}/preview`,
`PATCH /mcp/connectors/{connector}`, `POST /mcp/connectors/{connector}/rotate-token`, `POST /mcp/connectors/odoo/test`,
`POST /mcp/connectors/odoo/sync`, `POST /mcp/connectors/odoo/retry`, `POST /mcp/connectors/odoo/rematch`.

### Support activity

Read-only mirror of Admin > Actividad de soporte ([support-access.md](support-access.md)): every RügerTek support
session, why and what it changed. Administrator only (an editor gets `-32003`); any credential scope may call it. There
is no tool to change or delete the record or to turn support access on or off (that switch is panel-only, for the
client's administrators), and support accounts cannot use MCP keys at all.

- `support_activity_list {limit?, session_id?}` without `session_id` answers the latest `limit` sessions (default 20,
  max 50), newest first: `operator_email`, `operator_name`, `role`, `reason`, `ticket`, `issuer`, `ip`, `started_at`,
  `expires_at`, `ended_at`, `end_reason` (`exit`, `logout`, `expired`, `replaced`, `disabled`), `state` (`active`, `expired`, `ended`),
  `duration_minutes`, `page_views_count` and `changes` (bounded to 50, `changes_truncated`). Each entry has `kind`
  (`change` or `page_view`), `method`, `route_name`, `path` (never the query string), `subject_type`, `subject_id`,
  `subject_label`, `changed_fields` (the NAMES of the submitted fields; values are never recorded), `status`, a
  readable `summary` and `actions`: the [sensitive actions](support-access.md#sensitive-actions) of that request
  (`action`, `name`, `email`, `admin`, `fields` with setting names, `alert` = `sent`, `failed` or `no_server_mail` for
  the mail to RügerTek, and `text` in words; never a value or a secret), an empty list for most entries. With `session_id` it answers that session with every entry, page views included (bounded to 500,
  `entries_truncated`); an unknown id is `-32602`. `meta.retention_days` says how long records are kept;
  `meta.access` (`allowed`, `client_can_disable`, `changed_by`, `changed_at`) whether the site currently allows support access and whether its administrators may turn it off (false on sites RügerTek hosts).

REST mirror: `GET /mcp/support-activity`.

### Partial content edits

`pages_update_draft.content_json` is a patch, not a full replacement. Omitted map keys survive;
nonempty objects merge recursively, lists replace in full (including `[]` to clear a list), and `null`
removes the corresponding key. At the patch root, `{}`/`[]` are a no-op. PHP decodes nested empty
objects and empty lists identically: use `null` to remove a group, not an empty object. Never send a
stale full document when changing one field. For example, `{"meta":{"description":"New copy"}}`
keeps the SEO title and every section. `{"meta":{"description":null}}` removes just the description.
`posts_update_draft.meta_json` follows the same patch rules; top-level `meta_json: null` clears all SEO.
Scalar post content is replaced only when explicitly supplied. Concurrent patches serialize under a row
lock; an optional `expected_revision` from the latest read prevents stale writes to the same record.

### Locales and pagination

Page/post responses include `locale` and `translation_group_id`. Creation accepts an installed `locale`,
defaulting to the base language, and slug uniqueness is scoped to that language. A new record creates
its own translation group. `content_translate` creates an associated draft for another installed active locale; retries return that existing group/locale record.
Changing an existing record's locale is not supported by draft update.

`pages_list`, `posts_list` and `media_list` accept `page` (integer >= 1) and `per_page` (1–100).
Walk through `meta.last_page`; `meta.total` is the full count. Ordering is newest creation first with
ID descending as a tie-breaker. This is offset pagination over a stable inventory, not a snapshot
across concurrent inserts/deletes. Both REST and RPC use the explicitly supplied page.

Zero-argument tools must serialize `inputSchema.properties` as an object (`{}`), never an array (`[]`); every
schema must remain valid.
After a schema change, reconnect the client and open a fresh session to verify its discovered catalog. `template_key` enumerates `config('cms.templates')`, so an agent cannot invent a template.

Setting an image field with no real asset: select the placeholder matching the slot's aspect ratio by its
`placeholder_key` instead of inventing a URL or leaving the field empty
([../content/images.md](../content/images.md)).

## REST Endpoints

`routes/mcp.php` mirrors the tools: `GET /mcp/pages`, `GET /mcp/pages/{page}`, `POST /mcp/pages/drafts`,
`PATCH /mcp/pages/{page}/draft`, `PATCH /mcp/pages/{page}` (live edit), `DELETE /mcp/pages/{page}`,
`POST /mcp/pages/{page}/publish`, the same shape for posts, plus `/mcp/media`, `/mcp/settings/{key}`,
`POST /mcp/settings/reset`, `/mcp/menus` including `PUT /mcp/menus/{menu}/items`, `/mcp/taxonomies`
(`POST /mcp/taxonomies/{taxonomy}/translations`), `/mcp/redirects`, `GET /mcp/not-found`,
`POST /mcp/not-found/forget` and `/mcp/connectors` ([Connectors](#connectors)).

Media detail is `GET /mcp/media/{media}`. Update metadata with `PATCH /mcp/media/{media}` or the compatible
`PATCH /mcp/media/{media}/metadata` route. Both accept optional `locale` (query string or JSON body on PATCH)
for an active language. Omitting it edits/reads base text. Secondary alt/title overrides live in
`media_translations`; blank fields inherit base text, and clearing both removes the override. Omitted fields
stay intact. `media_list`, `media_get` and `media_update_metadata` expose the same optional locale via RPC.
Media responses return resolved `alt`/`title` plus the canonical per-language `metadata` map. See
[../content/images.md](../content/images.md#localized-metadata).

Keep REST and MCP aligned in authentication, authorization, serialization and validation — they adapt
the same shared operations used by the panel. Every operation receives its actor explicitly.

## Writable Settings Allowlist

Password-type settings are always returned with `value: null` and `redacted: true`, including for
administrators, through list/get on both REST and RPC. Other settings return `redacted: false`.
An absent secret value in a response is not evidence that the setting is unconfigured.

`config('cms.mcp.settings_writable_keys')` is enforced, not documentation: today `homepage_translation_group_id`
(a translation group whose base-language page is published, the same choice as the panel), `site_name`,
`site_description`, `site_favicon`, `admin_login_path`, `contact_phone`, `contact_whatsapp`, `contact_email`,
`contact_address`, `footer_tagline`, `footer_copyright`, `site_timezone` (a PHP time zone identifier; dates are
stored in UTC and naive date-times sent to `content_publication` are read in this zone,
[../concepts/time-zones.md](../concepts/time-zones.md)), plus the existing public layout/SEO fields:
`site_logo`, `default_social_image`, `header_cta_enabled`, `header_cta_label`, `header_cta_page`,
`header_cta_url`, `header_cta_new_tab`, `contact_location`, `contact_social_links`, `footer_credit_enabled`,
`footer_credit`, and `shop_mode` (the shop module switch: `off`, `catalog` or `checkout`, refused with `422` on
`mode` above the `cms.shop.mode` limit or while checkout is not delivered; `settings_reset` turns the shop off,
nothing is deleted, see [../shop/catalog.md](../shop/catalog.md)). This does not include email transport, analytics, credentials, profile or arbitrary configuration. Arbitrary keys are rejected and unknown keys
report `Setting not found.`. `cms.mcp.per_page` defaults listing pagination to 20.

`settings_reset {keys, locale?, expected_revisions?}` restores allowlisted keys to their starter value from
`App\Support\SettingDefaults` (the same list `SettingsSeeder` installs). Without `locale` it resets the value and
removes every localized override; with a non-base locale it only removes that override so the base value applies.
The homepage has no starter value and cannot be reset. A setting's `revision` ignores timestamps: rewriting the same
value keeps it.

## Adding A Tool

Follow [mcp-surface.md](mcp-surface.md): it lists every file a new tool touches (shared operation, controller,
`ToolRegistry`, `McpServerController::resolveHandler`, `EnforceMcpScopes`, `routes/mcp.php`, tests, this doc) and
the conventions each write must keep (revision, operation key, warnings, error codes).

## Deployment discovery

Call `cms_capabilities` (or `GET /mcp/capabilities`) before development work. Its secret-free manifest is
identical to `php artisan cms:capabilities`: selected profile, rollout stability, schemas, structured block
support, section visual compatibility and the outgoing email state (`mail`: provider, on/complete, last error,
never a secret; [email.md](email.md#mcp)). The tool catalog is identical for full and essential, and this
read is available to read-only and draft-only scopes. Profiles never grant account/credential permissions.
See [administration profiles](../concepts/admin-profiles.md).

## Phase 3 operational contract

`cms_schema` accepts `type: pages|posts` and the registered `template_key` for pages, and returns the exact
schema, locale flags, translation rules and a draft example generated from the schema itself (it saves as-is;
`McpAgentOutcomeTest` checks every template). Bearer page writes may only add paths the template schema declares;
send `null` to remove a legacy key. Registered collections are reported by capabilities; only the shipped Post
collection currently registers MCP operations. Adding another collection requires its schema, explicit operations
and policy in code — see [mcp-surface.md](mcp-surface.md#a-new-collection); there is no arbitrary model/table
dispatch.

`locales_configure` (admin/full scope) installs only a code from the existing catalog and patches installed
activation/publication flags atomically. The base locale always stays active/public. No locale records or content
are deleted, and no configuration file is written. The panel uses the same locale operations.

### Revisions and retries

Pages, posts, menus, settings and media expose `revision`. Send it as `expected_revision` when changing a record;
legacy callers may omit it. The transaction locks and rereads the record before checking. REST returns 409 with
cause, field, expected/current revision and recovery; RPC returns `error.code: -32009` for this conflict.
A revision is a fingerprint of the editorial content, not a counter: it guarantees a write applies to exactly
the content the caller read. Content that returns to an earlier state (A → B → A) has A's revision again, so a
caller still holding A writes without conflict — safely, since nothing it read has changed.
Legacy validation/authorization envelopes remain compatible. Never retry stale replacement content blindly:
read the current record and merge the intended change.

`operation_key` on page/post/menu creation binds actor, operation and canonical input. Creation and its receipt
commit together; concurrent/lost-response retries return the same record identity, with current content. Different
input under the same key returns 409. Receipts survive process restarts. Translation creation is naturally
idempotent on source group + target locale. Publication, metadata and complete menu sync are state-setting writes;
optimistic revisions distinguish stale input. Preview links are expiring bearer capabilities; keep their URLs private.

### Translation, associations and scheduling

Call `content_translate {type,id,locale}`, then patch the new draft through the existing draft tool with translated
copy, slug, SEO and media IDs. The new row keeps the group, media and source hashes and remaps post taxonomies to
available target-locale terms. `categories` on post drafts accepts category IDs from the post language.
`content_translation_changes` returns pages of 100 fields (`page`), immutable source hashes and explicit
before/after text ranges (256 characters by default). Select `field`, `offset` and `length` (at most 8192) to review
long text completely; `source_id` permits focused source reads. `content_translation_acknowledge` requires the
reviewed `base_hash`; source changes or stale revisions reject the acknowledgement without loss. These edits
operate on drafts. Published changes use the proposal/review operations below.

`content_publication {type,id,action,published_at?,expected_revision?}` accepts `schedule` or `unpublish` for
admin/full credentials. Scheduling requires a future instant and an expiry later than publication when present.
Public routes, hreflang and sitemap use the same time-dependent publication query. `content_preview` creates a
1–168 hour URL using the existing noindex preview renderer with the content locale.

### Binary media transfer

Call `media_authorize_upload`, then POST multipart to its `upload_url` with `file`, `ticket`, optional `alt`/`title`
and the **same bearer credential**. Do not place base64 files in tool arguments. Tickets authorize one asset,
expire after 10 minutes and bind both actor and credential. An identical retry returns the existing asset; changed
bytes/metadata conflict. Direct `POST /mcp/media/uploads` also accepts validated batches without a ticket.
Validation, SVG sanitization, optimization and responsive variants use the panel pipeline. Batch failure rolls back
rows and removes newly stored files, including enclosing receipt rollback; deletion removes files only after commit.
URL import is not implemented. `media_usages` lists existing references with page/per_page (1–100) and total metadata; `media_delete` rejects used assets including
drafts, scheduled/localized content, settings and restorable editorial versions.

### Layout and bounded reads

`settings_update_batch {settings,locale?,expected_revisions?}` / `PATCH /mcp/settings` atomically writes only the
reviewed public allowlist. Typed validation and normalization are shared with the panel. Locale overrides apply only
to existing localized keys; contact data remains global. CTA page/custom URI are mutually exclusive; custom URLs on the current site are normalized to root-relative paths by the same panel/MCP write path. Media slots
accept IDs, and rich text is sanitized. Secret values remain redacted on every read.

Menu writes share operations with the panel, validate target language, reject cycles and stale revisions, and
paginate list results (1–100 rows). A menu with items cannot change language; create its localized counterpart and
remap targets. Public header/footer resolve the canonical menu location in the current locale.

Page/post detail and list records bound editorial strings to 8192 bytes and aggregate nested payloads to a budget.
`truncated_fields` and recovery are explicit; original data and revision remain intact. Oversized JSON keys are
reported by hash instead of echoing unbounded names. `fields` on page/post reads selects allowed output fields.
`content_read_field {type,id,field,offset,length}` retrieves string character ranges (up to 8192) or structured item
ranges (up to 100). Recheck revision between reads. Never submit a clipped read as replacement content. REST paths
for generic content operations are `/mcp/content/{type}/{id}/translation`, `/translation-changes`,
`/translation-acknowledge`, `/publication`, `/preview` and `/field`.


## Editorial operation contract (phase 5)

The catalog is identical in `full` and `essential`. Generic editorial operations resolve only `pages` and
`posts`; callers cannot submit PHP model names or database table names. `EditorialOperations` owns the shared
rules for the panel and cookie-free bearer transports. Every operation receives its acting `User` explicitly.

Read-only credentials may call `content_versions`, `content_version`, `content_diff` and `content_reviews`.
These reads never capture history or issue preview links. Draft-only credentials additionally may propose changes
to published content, request review, comment, restore **as a proposal**, issue exact previews and revoke their
own links. Draft-only cannot decide a review, publish, schedule, expire or withdraw publication, nor restore
published content directly as a draft. Full credentials retain the account's role restrictions: only the assigned
administrator decides a review; only administrators alter publication. An administrator may revoke any link.
Legacy draft-update tools still reject published content even with an administrator/full credential.

`content_propose {type,id,changes,expected_revision,operation_key}` validates the same page/post editorial
fields as the existing draft operations, including media IDs, language-specific taxonomies, sanitation and
partial JSON merging. Proposals are immutable complete versions; public content and associations stay intact.
Publication status, publication/expiry dates, locale identity and authorship cannot be patched in `changes`.

`content_review_request` requires `version_id` and `reviewer_id` for the selected exact version. The request
records its author and the proposal's original live base fingerprint. A proposal whose original base already changed cannot request a fresh review against the new base. `content_review_comment` requires `review_id` and `body`;
`content_review_decide` requires `review_id` and `state: approved|changes_requested`. Approval rereads and locks
both the content and review, rejects a changed base, then applies that exact proposal with its associations.
It preserves the current publication status, scheduled date and expiry. Further proposals cannot silently replace
the requested version. Authors of proposals, requests, decisions/comments and committed versions remain traceable.

`content_restore {type,id,version_id,mode,expected_revision,operation_key}` makes its effect explicit:
`proposal` creates a historical-content proposal while preserving the live publication; `draft` replaces the
record with a historical draft and therefore intentionally withdraws a live publication. The latter is the
existing panel restore behavior, and requires an administrator on published records. Neither mode silently
republishes. Available media and taxonomy associations are retained; deleted associations are skipped. Historical
copy is validated against today's schema and uniqueness rules before application. Review and publish explicitly
when the restored draft is ready.

All new editorial mutations except preview issuance require a 64-character `expected_revision` and a durable
`operation_key`. The actor/content/key receipt commits atomically with the result. Identical retries return the
original result even after the base changes; different input under the same key fails with 409. Re-read before
starting another operation. Preview issuance retains optional revision compatibility with phase 3 and creates a
new link on each retry; revoke any unwanted retry link. Active human edit leases reject MCP content application
with 423 rather than silently overwriting a person editing in the panel. Missing inputs return field-level 422
validation diagnostics; stale bases return 409 / RPC `-32009`, with recovery instructions.

`content_preview` accepts optional `version_id`, `hours` (1–168, default 1) and `expected_revision`. It pins the
selected proposal or persisted baseline to an immutable version, so later edits cannot change the preview's
copy or associations. Output includes `link.id`, the exact version and confidential `url`/`preview_url`.
`content_preview_revoke {type,id,link_id,expected_revision,operation_key}` revokes that capability immediately.
The anonymous renderer checks revocation and expiry on every request, uses no-store/private and noindex headers,
and suppresses analytics, editor assets, forms and the admin bar. Token hashes are never returned, URLs are not
stored in operation receipts, and links remain excluded from snapshots.

Each write operation records one version of its result, plus the prior state when history lacked it; internal
saves, media and taxonomy writes within the operation never appear as intermediate versions. History is read
through bounded pages; version/diff field ranges recover long text without clipping revision or
version fingerprints. Never feed a clipped value back as replacement content. REST reads use
`GET /mcp/content/{type}/{id}/{versions|version|diff|reviews}`. Writes use POST with
`propose`, `review-request`, `review-decide`, `review-comment`, `restore`, `preview`, or `preview-revoke`.

`content_publication` additionally accepts `action: expire` and required `expires_at` (future datetime or null
to clear retirement). This administrator/full operation sets retirement without editing content; dates must follow
publication. Public pages, posts and sitemap honor expiry even before the minute scheduler materializes a draft.

The migration adds `editorial_versions.base_fingerprint` and the new `editorial_operation_receipts` table. Existing proposals without a known base are rejected for new review requests/approval: read current content and create a fresh proposal/review instead. Ordinary version history and restoration remain available. `editorial_operation_receipts` contains actor-scoped retry results, not preview URLs/tokens.
Operation receipts are installation-local: snapshots exclude them and restore clears local receipts, even
when an archive supplies those tables. Editorial versions/reviews remain portable content; see
[snapshots.md](snapshots.md) and [update-recovery.md](update-recovery.md).


## Submission follow-up (phase 6)

`submissions_list {form,search?,status?,workflow?,assignee?,notification?,from?,to?,page?,per_page?}` searches the code-owned form inbox. `form` enumerates registered `cms.forms` keys; no arbitrary model/table name is accepted. Search is limited to 200 characters, pages to 100 records. `assignee` is a user ID or `unassigned`; `status: new|read` follows `read_at`, independently of `workflow: new|in_progress|resolved`.

`submissions_get {form,id,notes_page?,field?,offset?,length?}` reads one record and authored notes in pages of 20. Visitor text is bounded to 8192 characters, with `truncated_fields` hashes and complete character length; use `field/offset/length` to recover it. Always reread the revision before editing follow-up. Reads never mark a record read or reserve mail; the human panel detail still explicitly marks it read. Transport tokens, claims, recipients and raw exception strings are excluded from MCP responses. User attribution contains only ID, name and role.

`submissions_assign {assigned_to}` assigns an administrator/editor or clears with null; `submissions_set_status {workflow_status}` changes follow-up state; `submissions_add_note {body}` appends an internal note (nonblank, at most 5000 characters); `submissions_retry_notification` requests a delivery retry. All four require `form`, `id`, current 64-character `expected_revision` and a durable `operation_key`. Account administrators and editors may operate the inbox, but **only full-scope credentials permit follow-up and retry**. Read-only and draft-only credentials may read within those account roles; editorial credentials do not gain notification or workflow permissions. Both profiles expose the same tools. Visitor fields, form fields/validation and notification destinations cannot be changed by these tools.

Panel and transports delegate to `SubmissionOperations` with an explicit actor. Row locks reject stale revisions; actor-scoped receipts serialize identical retries and return their original result. Changing input with an existing key conflicts. Workflow, assignment, notes and retry requests record their actor in `submission_events`; notes also retain their author. Internal notes never enter public pages or outgoing mail. `submission_operation_receipts` is installation-local and excluded from snapshots. `submission_events` history travels with submissions, with valid destination actors or null; restored delivery claims/generations are cleared and pending deliveries become failed, requiring explicit review/retry. See [snapshots.md](snapshots.md).

Retry atomically reserves only failed/skipped delivery generations. Pending and sent generations cannot enqueue again; query the latest delivery state after worker processing. Mail remains controlled by the existing enabled flag, page notification configuration and deployed transport. Delivery uses the real queue with four attempts and backoff; no MCP tool configures a transport or recipient. A provider accepting mail before a connection/worker failure cannot guarantee exactly-once delivery. Failed deliveries expose state/attempts without leaking transport exceptions; repair transport/configuration through its authorized operational path, reread revision and request a retry.

REST mirrors these tools at `GET /mcp/submissions/{form}`, `GET /mcp/submissions/{form}/{id}` and `POST /mcp/submissions/{form}/{id}/{assign|set-status|add-note|retry-notification}`. Missing records return 404, invalid input 422, stale/different retry inputs 409 (RPC `-32009`). Correct the named field or reread and merge before starting a new operation; retry a lost response with the exact same input/key.

Role and scope denials follow the permission refusal contract above: HTTP 200 with `error.code: -32003`, the explicit authorization message and `error.data.reason`; REST returns HTTP 403. Acceptance checks the exact code/message and unchanged data, rather than treating an arbitrary error as an authorization pass. This replaced the legacy `-32603` / RPC HTTP 403 envelopes, which clients reported as internal or transport failures.


## Trusted Custom Code (phase 8)

`custom_code_list`, `custom_code_get`, `custom_code_destinations`, `custom_code_evaluate`,
`custom_code_save`, `custom_code_activate` and `custom_code_deactivate` are identical in both profiles.
They require an administrator with explicit `can_manage_custom_code` and a separate `custom-code`
credential; existing full editorial keys/tokens are denied without mutation. REST mirrors these at
`GET/POST /mcp/custom-code`, `GET/PATCH /mcp/custom-code/{id}`, `GET /mcp/custom-code/destinations`,
`POST /mcp/custom-code/evaluate`, and `POST /mcp/custom-code/{id}/{activate|deactivate}`.
Get supports `versions_page` (20 per page) or an exact `version_id`; active_version is returned separately.

Save creates a complete immutable proposal; activate requires the exact reviewed `version_id` plus current
`expected_revision` and durable `operation_key`. All writes require operation_key, and edits/deactivation
also require revision. Retries recover the original result; changed input or stale revision returns 409 /
RPC -32009. Evaluate takes a stable `target` reference and optional proposal `version_id`, and never executes
code. Account and scope denials return RPC -32003 with `required_scope` / `required_account_permission`
(REST 403). Read the full
[Custom Code contract](custom-code.md) before writing code, evaluating locale/group rules or recovering a frontend.
