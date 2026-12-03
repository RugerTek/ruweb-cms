# Docs Map

Every doc owns one decision. Open the one that matches the task; the rest stay out of context.
Repo-wide rules and the task → skill table live in [../AGENTS.md](../AGENTS.md).

## Concepts

| Doc | Owns |
|---|---|
| [concepts/admin-profiles.md](concepts/admin-profiles.md) | Profile discovery, delivery requirements, essential operational panel and transitions |
| [concepts/architecture.md](concepts/architecture.md) | What this starter is, its principles, the registry in `config/cms.php`, request flows, where new work goes |
| [concepts/content-model.md](concepts/content-model.md) | Shape of `content_json`: `meta`, `sections`, `is_visible`, media ids |
| [concepts/editorial-contract.md](concepts/editorial-contract.md) | `Publishable`, `Seoable`, `Mediable`, `Previewable` and which entity implements what |
| [concepts/multilanguage.md](concepts/multilanguage.md) | Locales, URL strategy, translation groups, editorial schema, fingerprints, localized settings, translation workflow |
| [concepts/time-zones.md](concepts/time-zones.md) | UTC storage, the site time zone, printing and accepting dates with `SiteTime` |

## Content

| Doc | Owns |
|---|---|
| [content/pages.md](content/pages.md) | The page entity: routing, publishing, page rules |
| [content/templates.md](content/templates.md) | Registering templates and sections, template views, editor partials |
| [content/composition.md](content/composition.md) | Safe HTML/canvas, typed blocks, registered components and precompiled styles |
| [content/updating-content.md](content/updating-content.md) | Changing stored content without losing sibling keys |
| [content/collections.md](content/collections.md) | Contract for a new collection type |
| [content/blog-example.md](content/blog-example.md) | The shipped blog, as a worked example only |
| [content/taxonomies.md](content/taxonomies.md) | Taxonomy terms, the `taxables` pivot, adding a type |
| [content/menus.md](content/menus.md) | Menus, locations, rendering, localized menus |
| [content/forms.md](content/forms.md) | Public forms: contract, anti-spam, submissions, admin, checklist |
| [content/images.md](content/images.md) | Placeholders, upload pipeline, variants, rendering contract |
| [content/seo.md](content/seo.md) | Sitemap, metadata, robots, global integrations |

## Admin

| Doc | Owns |
|---|---|
| [admin/editorial-workflow.md](admin/editorial-workflow.md) | Full versions, recovery drafts, reviews, calendar, shared preview links and granular source review |
| [admin/live-editor.md](admin/live-editor.md) | Editor shell, `initEditorEngine`, DOM and backend contract |
| [admin/live-editor-ui-ux.md](admin/live-editor-ui-ux.md) | What the client may edit, how it must look and behave, acceptance checklist |
| [admin/account-security.md](admin/account-security.md) | Profile identity verification, password recovery, two-factor authentication, session and connection revocation |
| [admin/settings.md](admin/settings.md) | Settings model, types, groups, adding a setting |
| [admin/layout.md](admin/layout.md) | Header, footer, business contact data, ownership map |
| [admin/rich-text.md](admin/rich-text.md) | TinyMCE presets, sanitisation, public rendering |
| [admin/translations.md](admin/translations.md) | `lang/` conventions and the parity rule |

## Operations

| Doc | Owns |
|---|---|
| [operations/snapshots.md](operations/snapshots.md) | `.appbackup` format, risks, restore, housekeeping |
| [operations/release-verification.md](operations/release-verification.md) | Frozen candidate contracts, final acceptance evidence, limitations and release artifact identity |
| [operations/update-recovery.md](operations/update-recovery.md) | Additive updates, profile transitions, legacy proposal recovery and coordinated code/database/files rollback |
| [operations/maintenance.md](operations/maintenance.md) | Operational commands |
| [operations/redirects.md](operations/redirects.md) | 301/302 rules for old paths, the 404 monitor, CSV import |
| [operations/custom-code.md](operations/custom-code.md) | Trusted browser snippets, exact destinations, dedicated permissions, activation and recovery |
| [operations/mcp.md](operations/mcp.md) | MCP auth, protocol, tools, REST, extension points |
| [operations/mcp-surface.md](operations/mcp-surface.md) | What every feature, collection, setting or tool must add so agents can operate it (both profiles) |
| [operations/meta-pixel.md](operations/meta-pixel.md) | Meta Pixel + Conversions API connector: events, deduplication, encrypted token bound to the domain, consent hook, test events, troubleshooting |
| [operations/connectors.md](operations/connectors.md) | Admin > Connectors: contracts, adding a connector or catalog source, the secret feed URL, Meta feed format, what the server and Cloudflare must allow, Commerce Manager guide, Connect with Facebook (v2: sync, instant changes, daily health check, revocation), the Bancard card, the Amiba chatbot card, the Odoo card |
| [operations/odoo.md](operations/odoo.md) | Odoo connector: requirements (Odoo 16+, Odoo.sh / on-premise / Custom plan), API key and its expiry, catalog Odoo → site, orders and CRM leads site → Odoo, the outbox and its retries, commands, MCP `odoo_status`, security |
| [operations/ruweb-connect.md](operations/ruweb-connect.md) | RugerTek Connect, the broker behind Connect with Facebook: site variables and the v1 HTTP contract |
| [operations/email.md](operations/email.md) | Outgoing email: Brevo or any SMTP server from Admin > Email, test email and last error, nothing depends on email going out |
| [operations/agent-access.md](operations/agent-access.md) | First MCP connection, client compatibility, key rotation and lost-access recovery |
| [operations/support-access.md](operations/support-access.md) | RügerTek support access: signed console pass (Ed25519), support accounts and sessions, what is recorded, Actividad de soporte, key rotation, local testing |
| [operations/deploy-cpanel.md](operations/deploy-cpanel.md) | cPanel deployment |
| [operations/deploy-droplet.md](operations/deploy-droplet.md) | Single-server deployment |
| [operations/git.md](operations/git.md) | Starting a project from the starter, git hooks |

## Shop

| Doc | Owns |
|---|---|
| [shop/catalog.md](shop/catalog.md) | Optional shop module: the Settings > Shop switch (off, catalog, checkout) capped by `shop.mode`, turning it on/off, what each mode adds, the requirements to sell online, showing the catalog on Meta |
| [shop/checkout.md](shop/checkout.md) | Selling online: cart, checkout and its anti-spam, the order page by token, order and payment states, stock taken on payment, emails, roles, scheduled clean-up |
| [shop/payments.md](shop/payments.md) | `PaymentProvider` contract, manual methods, Bancard vPOS 2.0 (verified facts, tokens, webhook, sweep, stray charges, keys), development fake, certification and sandbox checklist, known limits |
| [shop/shipping.md](shop/shipping.md) | Store pickup and delivery zones with a fixed price, what an order keeps of them |

## Skills

Workflows live in `.agents/skills/` (Codex) and are symlinked into `.claude/skills/` (Claude Code), so both
agents auto-trigger them from their description: `create-page`, `create-template`, `create-section`,
`create-collection`, `create-form`, `create-config`, `create-layout-field`, `update-content`,
`translate-content`, `check-translations`, `review-conventions`, `changelog-version`.
