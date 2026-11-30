<?php

namespace App\Contracts\Connectors;

use App\Connectors\Odoo\OdooCredentials;
use App\Connectors\Odoo\OdooException;
use App\Connectors\Odoo\OdooIdentity;
use App\Connectors\Odoo\OdooServerInfo;

/**
 * The calls the Odoo connector makes (plans: diseno-odoo.md §6): catalog Odoo → site, orders and contact form leads
 * site → Odoo. One interface for both transports Odoo offers: XML-RPC (`/xmlrpc/2/common` and `/xmlrpc/2/object`, every
 * version, deprecated in 19.0 and removed in Odoo 22) and JSON-2 (`/json/2/<model>/<method>`, 19.0+). That is why every
 * method takes named arguments and there is no positional `execute_kw`: JSON-2 only accepts named ones.
 *
 * Calls use the credentials stored in the `odoo` connector row unless usingCredentials() bound others (the panel tests
 * new ones before saving them). Implementations check an allowlist of model + method before building a request (the
 * site never deletes in Odoo nor writes its catalog), never put the API key in an exception, log or message, and run
 * with the timeouts of `cms.odoo`. Replaced in tests by Tests\Support\FakeOdooClient.
 *
 * Domains use Odoo's prefix notation: `[['sale_ok', '=', true], '|', ['categ_id', 'child_of', 4], ['id', 'in', [1, 2]]]`.
 * Many2one values come back as `[id, display_name]` (or false), x2many values as lists of ids, Datetime values as UTC
 * strings `Y-m-d H:i:s` and Binary values (images) as base64 strings.
 *
 * @throws OdooException from every call; its reason tells unreachable, rejected credentials, a plan without the
 *                       external API, a missing module, a validation error… apart
 */
interface OdooClient
{
    /** A client bound to $credentials instead of the stored ones ("Test connection" before saving). */
    public function usingCredentials(OdooCredentials $credentials): self;

    /** `common.version` (no authentication): the server version, read before choosing the transport. */
    public function serverInfo(): OdooServerInfo;

    /** Authenticates and returns who the API key belongs to (XML-RPC `common.authenticate`; JSON-2 `res.users`). */
    public function identity(): OdooIdentity;

    /**
     * `search_read`.
     *
     * @param  list<mixed>  $domain
     * @param  list<string>  $fields
     * @param  array<string, mixed>  $context  e.g. `['active_test' => false]` or `['warehouse' => 1]`
     * @return list<array<string, mixed>> every record carries `id`
     */
    public function searchRead(string $model, array $domain, array $fields, int $limit = 80, int $offset = 0, ?string $order = null, array $context = []): array;

    /**
     * `read` of known ids; ids that no longer exist are simply missing from the result.
     *
     * @param  list<int>  $ids
     * @param  list<string>  $fields
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    public function read(string $model, array $ids, array $fields, array $context = []): array;

    /**
     * `search_count`.
     *
     * @param  list<mixed>  $domain
     * @param  array<string, mixed>  $context
     */
    public function searchCount(string $model, array $domain, array $context = []): int;

    /**
     * `fields_get`: the fields this database has on $model (names change between versions: `tax_id` → `tax_ids`).
     *
     * @param  list<string>  $attributes
     * @return array<string, array<string, mixed>> field name => attributes
     */
    public function fieldsGet(string $model, array $attributes = ['type', 'string', 'relation']): array;

    /**
     * `create` of one record; returns its id. x2many values use Odoo's command lists (`[[0, 0, {...}]]`).
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $context
     */
    public function create(string $model, array $values, array $context = []): int;

    /**
     * A public business method on records (`sale.order` `action_confirm`), run in one Odoo transaction.
     *
     * @param  list<int>  $ids
     */
    public function callMethod(string $model, string $method, array $ids): mixed;
}
