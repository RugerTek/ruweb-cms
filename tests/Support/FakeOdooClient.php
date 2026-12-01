<?php

namespace Tests\Support;

use App\Connectors\Odoo\OdooCredentials;
use App\Connectors\Odoo\OdooErrorReason;
use App\Connectors\Odoo\OdooException;
use App\Connectors\Odoo\OdooIdentity;
use App\Connectors\Odoo\OdooServerInfo;
use App\Contracts\Connectors\OdooClient;

/**
 * An Odoo 19 database in memory for the Odoo connector tests (plans: diseno-odoo.md): a small Paraguayan store with
 * prices in PYG (no decimals), products with and without variants, stock in quants, an unpublished product, a service,
 * an archived product, one existing customer, sales teams, UTM medium/source and a public pricelist.
 *
 * It answers like Odoo does: Many2one values as `[id, name]` or false, x2many as lists of ids, `write_date` as UTC
 * `Y-m-d H:i:s` (cut to the second when it is stored with microseconds, see stamp()), archived records hidden unless
 * `active_test` is false, `qty_available` computed from `stock.quant` (optionally per warehouse: context key
 * `warehouse` before 17, `warehouse_id` since), `lst_price` = template `list_price` + the variant's `price_extra`.
 * Domains support the operators the connector uses (= != > >= < <= in, not in, like, ilike, =ilike, child_of) and the
 * `& | !` prefixes. Translatable values follow the context `lang` like Odoo: the source value (en_US) without it, the
 * translation set with translate() with it, and a `lang` that is not an active `res.lang` (en_US always passes) fails
 * the whole call with «Invalid language code». Active languages: es_PY.
 *
 * Tests change it with withVersion(), withModules(), failWith(), touch(), archive(), stamp() and translate(); they read
 * what the site did with records(), calls() and created().
 *
 * Bind it with `$this->app->instance(OdooClient::class, $fake = new FakeOdooClient)`.
 */
class FakeOdooClient implements OdooClient
{
    /** 1x1 transparent PNG, as Odoo returns `image_1920` (base64). */
    public const IMAGE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    public const UID = 7;

    public string $version = '19.0';

    /** @var list<string> */
    public array $modules = ['base', 'product', 'stock', 'sale', 'sale_management', 'website', 'website_sale', 'crm', 'utm'];

    public ?OdooCredentials $credentials = null;

    /**
     * Called before every call is answered, with (method, model): something that happens on the site while Odoo is
     * being read, such as a «Sincronizar todo» pressed in the middle of a run.
     */
    public ?\Closure $onCall = null;

    /** @var array<string, array<int, array<string, mixed>>> model => id => record */
    private array $db = [];

    /** @var list<array{method: string, model: string, args: array<string, mixed>}> */
    private array $calls = [];

    /** @var list<array{reason: OdooErrorReason, detail: string, model: string|null}> */
    private array $failures = [];

    private string $clock = '2026-11-30 12:00:00';

    /** @var array<string, array<int, array<string, array<string, string>>>> model => id => field => lang => value */
    private array $translations = [];

    public function __construct()
    {
        $this->seed();
    }

    // Test controls ----------------------------------------------------------------------------------------------

    public function withVersion(string $version): self
    {
        $this->version = $version;

        return $this;
    }

    /** @param list<string> $modules */
    public function withModules(array $modules): self
    {
        $this->modules = $modules;
        $this->installModules();

        return $this;
    }

    /** The next call (to $model, or any call when null) throws; queue several to fail several calls. */
    public function failWith(OdooErrorReason $reason, string $detail = '', ?string $model = null): self
    {
        $this->failures[] = ['reason' => $reason, 'detail' => $detail, 'model' => $model];

        return $this;
    }

    /**
     * Changes a record as a user would in Odoo: the values are merged and `write_date` moves forward.
     *
     * @param  array<string, mixed>  $values
     */
    public function touch(string $model, int $id, array $values = []): void
    {
        if (! isset($this->db[$model][$id])) {
            throw new OdooException(OdooErrorReason::Rejected, "Record {$model}({$id}) does not exist.");
        }
        $this->db[$model][$id] = array_replace($this->db[$model][$id], $values, ['write_date' => $this->tick()]);
    }

    public function archive(string $model, int $id): void
    {
        $this->touch($model, $id, ['active' => false]);
    }

    /**
     * Sets `write_date` as Odoo stores it, e.g. with microseconds (`2026-11-29 18:00:00.250000`): domains compare that
     * value, reads send it cut to the second, like Odoo.
     */
    public function stamp(string $model, int $id, string $writeDate): void
    {
        $this->db[$model][$id]['write_date'] = $writeDate;
    }

    /** The value of a translatable field in $lang, as a translation of it entered in Odoo. */
    public function translate(string $model, int $id, string $field, string $lang, string $value): self
    {
        $this->translations[$model][$id][$field][$lang] = $value;

        return $this;
    }

    /** Deletes a record (as `unlink` in Odoo would): it disappears even with `active_test` false. */
    public function forget(string $model, int $id): void
    {
        unset($this->db[$model][$id]);
    }

    /** @return array<int, array<string, mixed>> */
    public function records(string $model): array
    {
        return $this->db[$model] ?? [];
    }

    /** @return list<array{method: string, model: string, args: array<string, mixed>}> */
    public function calls(?string $method = null): array
    {
        return array_values(array_filter($this->calls, fn (array $call) => $method === null || $call['method'] === $method));
    }

    /** @return list<array<string, mixed>> records the site created in $model, in order */
    public function created(string $model): array
    {
        return array_values(array_filter($this->db[$model] ?? [], fn (array $record) => ($record['_created_by_site'] ?? false) === true));
    }

    // OdooClient ---------------------------------------------------------------------------------------------------

    public function usingCredentials(OdooCredentials $credentials): self
    {
        $this->credentials = $credentials;

        return $this;
    }

    public function serverInfo(): OdooServerInfo
    {
        $this->record('version', 'common', []);
        $saas = str_starts_with($this->version, 'saas~');
        [$major, $minor] = array_map('intval', explode('.', $saas ? substr($this->version, 5) : $this->version) + [1 => '0']);

        return new OdooServerInfo($this->version, $major, $minor, $saas);
    }

    public function identity(): OdooIdentity
    {
        $this->record('authenticate', 'common', []);

        return new OdooIdentity(self::UID, 'Bot Ruweb', $this->credentials?->login ?? 'ruweb@tiendaguarani.com.py');
    }

    public function searchRead(string $model, array $domain, array $fields, int $limit = 80, int $offset = 0, ?string $order = null, array $context = []): array
    {
        $this->record('search_read', $model, compact('domain', 'fields', 'limit', 'offset', 'order', 'context'));
        $this->assertLang($context);
        $records = $this->search($model, $domain, $context);
        $records = $this->sort($records, $order ?? 'id asc');

        return array_map(fn (array $record) => $this->project($model, $record, $fields, $context), array_slice($records, $offset, $limit > 0 ? $limit : null));
    }

    public function read(string $model, array $ids, array $fields, array $context = []): array
    {
        $this->record('read', $model, compact('ids', 'fields', 'context'));
        $this->assertLang($context);
        $this->assertModel($model);
        $result = [];
        foreach ($ids as $id) {
            if (isset($this->db[$model][$id])) {
                $result[] = $this->project($model, $this->db[$model][$id], $fields, $context);
            }
        }

        return $result;
    }

    public function searchCount(string $model, array $domain, array $context = []): int
    {
        $this->record('search_count', $model, compact('domain', 'context'));
        $this->assertLang($context);

        return count($this->search($model, $domain, $context));
    }

    public function fieldsGet(string $model, array $attributes = ['type', 'string', 'relation']): array
    {
        $this->record('fields_get', $model, compact('attributes'));
        $this->assertModel($model);
        $fields = [];
        foreach (self::FIELDS[$model] as $name => $type) {
            $fields[$name] = array_intersect_key(['type' => $type, 'string' => ucfirst(str_replace('_', ' ', $name))], array_flip($attributes));
        }

        return $fields;
    }

    public function create(string $model, array $values, array $context = []): int
    {
        $this->record('create', $model, compact('values', 'context'));
        $this->assertLang($context);
        $this->assertModel($model);
        $id = $this->nextId($model);
        $record = ['id' => $id, 'active' => true, 'create_date' => $this->tick(), 'write_date' => $this->clock, '_created_by_site' => true] + $values;

        if ($model === 'sale.order') {
            $lineIds = [];
            foreach ($values['order_line'] ?? [] as $command) {
                $lineIds[] = $this->create('sale.order.line', ['order_id' => $id] + ($command[2] ?? []));
            }
            $record['order_line'] = $lineIds;
            $record['name'] = sprintf('S%05d', $id);
            $record['state'] = 'draft';
            $record['currency_id'] = 1;
            $record['amount_total'] = array_sum(array_map(
                fn (int $lineId) => (int) round($this->db['sale.order.line'][$lineId]['product_uom_qty'] * $this->db['sale.order.line'][$lineId]['price_unit']),
                $lineIds,
            ));
        }
        if ($model === 'crm.lead') {
            $record += ['type' => 'opportunity', 'stage_id' => 1];
        }
        if (in_array($model, ['crm.lead', 'sale.order'], true) && ! array_key_exists('user_id', $values)) {
            // Like Odoo: without an explicit salesperson the creator (the integration user) becomes it.
            $record['user_id'] = self::UID;
        }
        $this->db[$model][$id] = $record;

        return $id;
    }

    public function callMethod(string $model, string $method, array $ids): mixed
    {
        $this->record($method, $model, compact('ids'));
        if ($model !== 'sale.order' || $method !== 'action_confirm') {
            throw new OdooException(OdooErrorReason::MethodNotAllowed, "{$model}.{$method}");
        }
        foreach ($ids as $id) {
            if (! isset($this->db[$model][$id])) {
                throw new OdooException(OdooErrorReason::Rejected, "Record does not exist or has been deleted. (Record: sale.order({$id},))");
            }
            $this->db[$model][$id]['state'] = 'sale';
            $this->db[$model][$id]['write_date'] = $this->tick();
        }

        return true;
    }

    // Internals ----------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $args */
    private function record(string $method, string $model, array $args): void
    {
        $this->calls[] = compact('method', 'model', 'args');
        if ($this->onCall !== null) {
            ($this->onCall)($method, $model);
        }
        foreach ($this->failures as $index => $failure) {
            if ($failure['model'] === null || $failure['model'] === $model) {
                unset($this->failures[$index]);
                $this->failures = array_values($this->failures);

                throw new OdooException($failure['reason'], $failure['detail']);
            }
        }
    }

    /**
     * Odoo refuses a context language that is not active (a ValidationError, 422 on JSON-2), except its source en_US.
     *
     * @param  array<string, mixed>  $context
     */
    private function assertLang(array $context): void
    {
        $lang = $context['lang'] ?? null;
        if ($lang === null || $lang === false || $lang === 'en_US') {
            return;
        }
        foreach ($this->db['res.lang'] ?? [] as $language) {
            if ($language['code'] === $lang && $language['active']) {
                return;
            }
        }

        throw new OdooException(OdooErrorReason::Rejected, 'Invalid language code: '.(is_scalar($lang) ? (string) $lang : '?'));
    }

    /**
     * The translation of $field in the context language, or null (the source value is used).
     *
     * @param  array<string, mixed>  $context
     */
    private function translated(string $model, int $id, string $field, array $context): ?string
    {
        $lang = $context['lang'] ?? null;

        return is_string($lang) ? ($this->translations[$model][$id][$field][$lang] ?? null) : null;
    }

    private function assertModel(string $model): void
    {
        if (! isset(self::FIELDS[$model])) {
            throw new OdooException(OdooErrorReason::MissingModule, "Object {$model} doesn't exist");
        }
        $owner = self::MODEL_MODULES[$model] ?? 'base';
        if (! in_array($owner, $this->modules, true)) {
            throw new OdooException(OdooErrorReason::MissingModule, "Object {$model} doesn't exist");
        }
    }

    /**
     * @param  list<mixed>  $domain
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    private function search(string $model, array $domain, array $context): array
    {
        $this->assertModel($model);
        $activeTest = ($context['active_test'] ?? true) !== false && ! $this->mentions($domain, 'active');
        $result = [];
        foreach ($this->db[$model] ?? [] as $record) {
            if ($activeTest && array_key_exists('active', $record) && $record['active'] === false) {
                continue;
            }
            if ($this->matches($model, $record, $domain)) {
                $result[] = $record;
            }
        }

        return $result;
    }

    /** @param list<mixed> $domain */
    private function mentions(array $domain, string $field): bool
    {
        foreach ($domain as $term) {
            if (is_array($term) && ($term[0] ?? null) === $field) {
                return true;
            }
        }

        return false;
    }

    /**
     * Prefix notation: terms are implicitly joined by `&`.
     *
     * @param  array<string, mixed>  $record
     * @param  list<mixed>  $domain
     */
    private function matches(string $model, array $record, array $domain): bool
    {
        $position = 0;
        $results = [];
        while ($position < count($domain)) {
            $results[] = $this->evaluate($model, $record, $domain, $position);
        }

        return ! in_array(false, $results, true);
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  list<mixed>  $domain
     */
    private function evaluate(string $model, array $record, array $domain, int &$position): bool
    {
        $term = $domain[$position++];

        return match ($term) {
            '&', '|' => (function () use ($term, $model, $record, $domain, &$position): bool {
                // Both operands are always read, so the position moves past them whatever the first one gave.
                $left = $this->evaluate($model, $record, $domain, $position);
                $right = $this->evaluate($model, $record, $domain, $position);

                return $term === '&' ? $left && $right : $left || $right;
            })(),
            '!' => ! $this->evaluate($model, $record, $domain, $position),
            default => $this->term($model, $record, $term),
        };
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array{0: string, 1: string, 2: mixed}  $term
     */
    private function term(string $model, array $record, array $term): bool
    {
        [$field, $operator, $value] = $term;
        $actual = $this->value($model, $record, $field, []);
        if (is_array($actual) && array_is_list($actual) && count($actual) === 2 && is_int($actual[0]) && is_string($actual[1])) {
            $actual = $actual[0];
        }

        if (is_array($actual)) {
            $wanted = is_array($value) ? $value : [$value];

            return match ($operator) {
                'in', '=' => array_intersect($actual, $wanted) !== [],
                'not in', '!=' => array_intersect($actual, $wanted) === [],
                default => throw new OdooException(OdooErrorReason::Rejected, "Invalid operator {$operator} on {$field}"),
            };
        }

        return match ($operator) {
            '=', 'child_of' => $actual === $value || ($actual === false && $value === null),
            '!=' => $actual !== $value,
            '>' => $actual > $value,
            '>=' => $actual >= $value,
            '<' => $actual < $value,
            '<=' => $actual <= $value,
            'in' => in_array($actual, (array) $value, true),
            'not in' => ! in_array($actual, (array) $value, true),
            'like' => is_string($actual) && str_contains($actual, trim((string) $value, '%')),
            'ilike' => is_string($actual) && str_contains(mb_strtolower($actual), mb_strtolower(trim((string) $value, '%'))),
            '=ilike' => is_string($actual) && mb_strtolower($actual) === mb_strtolower((string) $value),
            default => throw new OdooException(OdooErrorReason::Rejected, "Invalid operator {$operator} on {$field}"),
        };
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $context
     */
    private function value(string $model, array $record, string $field, array $context): mixed
    {
        if ($model === 'product.product') {
            $template = $this->db['product.template'][$record['product_tmpl_id']];
            if (in_array($field, ['qty_available', 'free_qty'], true)) {
                return in_array('stock', $this->modules, true) ? $this->quantity($record['id'], $this->warehouse($context), $field === 'free_qty') : 0.0;
            }
            if ($field === 'lst_price') {
                return (float) $template['list_price'] + (float) $record['price_extra'];
            }
            if ($field === 'product_tmpl_id') {
                return [$template['id'], $this->translated('product.template', $template['id'], 'name', $context) ?? $template['name']];
            }
            if ($field === 'name') {
                return $this->translated('product.template', $template['id'], 'name', $context) ?? $record['name'];
            }
            if (! array_key_exists($field, $record) && array_key_exists($field, $template)) {
                return $template[$field];
            }
        }
        if ($model === 'product.template') {
            if ($field === 'qty_available') {
                return array_sum(array_map(fn (int $variant) => $this->quantity($variant, $this->warehouse($context), false), $record['product_variant_ids']));
            }
            if ($field === 'product_variant_count') {
                return count(array_filter($record['product_variant_ids'], fn (int $id) => $this->db['product.product'][$id]['active'] ?? false));
            }
            if ($field === 'is_published' && ! in_array('website_sale', $this->modules, true)) {
                throw new OdooException(OdooErrorReason::Rejected, "Invalid field 'is_published' on model 'product.template'");
            }
        }

        $value = $record[$field] ?? false;
        $relation = self::MANY2ONE[$model][$field] ?? null;
        if ($relation !== null && is_int($value)) {
            return [$value, $this->translated($relation, $value, 'name', $context) ?? (string) ($this->db[$relation][$value]['display_name'] ?? $this->db[$relation][$value]['name'] ?? '')];
        }

        return $this->translated($model, (int) $record['id'], $field, $context) ?? $value;
    }

    /** The warehouse of a stock read: Odoo 16 reads the context key `warehouse`, 17 and later `warehouse_id`. */
    private function warehouse(array $context): mixed
    {
        $major = (int) (str_starts_with($this->version, 'saas~') ? substr($this->version, 5) : $this->version);

        return $context[$major >= 17 ? 'warehouse_id' : 'warehouse'] ?? null;
    }

    private function quantity(int $productId, mixed $warehouse, bool $free): float
    {
        $total = 0.0;
        foreach ($this->db['stock.quant'] ?? [] as $quant) {
            if ($quant['product_id'] !== $productId || ($warehouse !== null && $quant['warehouse_id'] !== $warehouse)) {
                continue;
            }
            $total += $quant['quantity'] - ($free ? $quant['reserved_quantity'] : 0.0);
        }

        return $total;
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  list<string>  $fields
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function project(string $model, array $record, array $fields, array $context): array
    {
        if ($fields === []) {
            $fields = array_keys(self::FIELDS[$model]);
        }
        $result = ['id' => $record['id']];
        foreach ($fields as $field) {
            if (! isset(self::FIELDS[$model][$field])) {
                throw new OdooException(OdooErrorReason::Rejected, "Invalid field '{$field}' on model '{$model}'");
            }
            $value = $this->value($model, $record, $field, $context);
            // Odoo keeps microseconds in the database and sends datetimes cut to the second.
            $result[$field] = self::FIELDS[$model][$field] === 'datetime' && is_string($value) ? substr($value, 0, 19) : $value;
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return list<array<string, mixed>>
     */
    private function sort(array $records, string $order): array
    {
        $keys = array_map(fn (string $part) => preg_split('/\s+/', trim($part)) + [1 => 'asc'], explode(',', $order));
        usort($records, function (array $a, array $b) use ($keys): int {
            foreach ($keys as [$field, $direction]) {
                $comparison = ($a[$field] ?? null) <=> ($b[$field] ?? null);
                if ($comparison !== 0) {
                    return strtolower($direction) === 'desc' ? -$comparison : $comparison;
                }
            }

            return 0;
        });

        return $records;
    }

    private function nextId(string $model): int
    {
        return max([0, ...array_keys($this->db[$model] ?? [])]) + 1;
    }

    /** Moves the clock one minute: every change gets a later `write_date`. */
    private function tick(): string
    {
        $this->clock = date('Y-m-d H:i:s', strtotime($this->clock.' UTC') + 60);

        return $this->clock;
    }

    /** Odoo fields the fake knows, per model (field => type); fields_get answers with these. */
    private const FIELDS = [
        'res.company' => ['name' => 'char', 'currency_id' => 'many2one'],
        'res.currency' => ['name' => 'char', 'symbol' => 'char', 'decimal_places' => 'integer'],
        'res.country' => ['name' => 'char', 'code' => 'char'],
        'res.lang' => ['name' => 'char', 'code' => 'char', 'active' => 'boolean'],
        'ir.module.module' => ['name' => 'char', 'state' => 'selection'],
        'product.category' => ['name' => 'char', 'complete_name' => 'char', 'parent_id' => 'many2one'],
        'product.tag' => ['name' => 'char'],
        'product.attribute' => ['name' => 'char'],
        'product.template.attribute.value' => ['name' => 'char', 'attribute_id' => 'many2one', 'price_extra' => 'float'],
        'product.template' => [
            'name' => 'char', 'default_code' => 'char', 'description_sale' => 'text', 'list_price' => 'float', 'sale_ok' => 'boolean',
            'active' => 'boolean', 'type' => 'selection', 'is_storable' => 'boolean', 'categ_id' => 'many2one', 'product_tag_ids' => 'many2many',
            'image_1920' => 'binary', 'is_published' => 'boolean', 'product_variant_ids' => 'one2many', 'product_variant_count' => 'integer',
            'qty_available' => 'float', 'currency_id' => 'many2one', 'write_date' => 'datetime',
        ],
        'product.product' => [
            'name' => 'char', 'product_tmpl_id' => 'many2one', 'default_code' => 'char', 'barcode' => 'char', 'lst_price' => 'float',
            'price_extra' => 'float', 'product_template_attribute_value_ids' => 'many2many', 'qty_available' => 'float', 'free_qty' => 'float',
            'active' => 'boolean', 'sale_ok' => 'boolean', 'image_variant_1920' => 'binary', 'write_date' => 'datetime',
        ],
        'stock.warehouse' => ['name' => 'char', 'code' => 'char'],
        'stock.quant' => ['product_id' => 'many2one', 'warehouse_id' => 'many2one', 'quantity' => 'float', 'reserved_quantity' => 'float', 'write_date' => 'datetime'],
        'product.pricelist' => ['name' => 'char', 'currency_id' => 'many2one', 'active' => 'boolean'],
        'product.pricelist.item' => ['pricelist_id' => 'many2one', 'applied_on' => 'selection', 'product_tmpl_id' => 'many2one', 'product_id' => 'many2one', 'compute_price' => 'selection', 'fixed_price' => 'float', 'min_quantity' => 'float'],
        'res.partner' => ['name' => 'char', 'email' => 'char', 'phone' => 'char', 'street' => 'char', 'city' => 'char', 'country_id' => 'many2one', 'vat' => 'char', 'customer_rank' => 'integer', 'is_company' => 'boolean', 'active' => 'boolean', 'comment' => 'html'],
        'crm.team' => ['name' => 'char', 'active' => 'boolean'],
        'sale.order' => ['name' => 'char', 'partner_id' => 'many2one', 'client_order_ref' => 'char', 'origin' => 'char', 'date_order' => 'datetime', 'pricelist_id' => 'many2one', 'team_id' => 'many2one', 'note' => 'html', 'state' => 'selection', 'amount_total' => 'monetary', 'currency_id' => 'many2one', 'order_line' => 'one2many', 'write_date' => 'datetime'],
        'sale.order.line' => ['order_id' => 'many2one', 'product_id' => 'many2one', 'name' => 'text', 'product_uom_qty' => 'float', 'price_unit' => 'float', 'tax_ids' => 'many2many', 'display_type' => 'selection'],
        'utm.source' => ['name' => 'char'],
        'utm.medium' => ['name' => 'char', 'active' => 'boolean'],
        'crm.lead' => ['name' => 'char', 'contact_name' => 'char', 'partner_name' => 'char', 'email_from' => 'char', 'phone' => 'char', 'description' => 'html', 'type' => 'selection', 'source_id' => 'many2one', 'medium_id' => 'many2one', 'team_id' => 'many2one', 'partner_id' => 'many2one', 'stage_id' => 'many2one', 'active' => 'boolean'],
    ];

    /** Module that brings each model; a model whose module is not installed does not exist. */
    private const MODEL_MODULES = [
        'product.category' => 'product', 'product.tag' => 'product', 'product.attribute' => 'product', 'product.template.attribute.value' => 'product',
        'product.template' => 'product', 'product.product' => 'product', 'product.pricelist' => 'product', 'product.pricelist.item' => 'product',
        'stock.warehouse' => 'stock', 'stock.quant' => 'stock', 'crm.team' => 'sale', 'sale.order' => 'sale', 'sale.order.line' => 'sale',
        'utm.source' => 'utm', 'utm.medium' => 'utm', 'crm.lead' => 'crm',
    ];

    /** Many2one fields answered as `[id, name]`: model => field => related model. */
    private const MANY2ONE = [
        'res.company' => ['currency_id' => 'res.currency'],
        'res.partner' => ['country_id' => 'res.country'],
        'product.category' => ['parent_id' => 'product.category'],
        'product.template.attribute.value' => ['attribute_id' => 'product.attribute'],
        'product.template' => ['categ_id' => 'product.category', 'currency_id' => 'res.currency'],
        'stock.quant' => ['product_id' => 'product.product', 'warehouse_id' => 'stock.warehouse'],
        'product.pricelist' => ['currency_id' => 'res.currency'],
        'product.pricelist.item' => ['pricelist_id' => 'product.pricelist', 'product_tmpl_id' => 'product.template', 'product_id' => 'product.product'],
        'sale.order' => ['partner_id' => 'res.partner', 'pricelist_id' => 'product.pricelist', 'team_id' => 'crm.team', 'currency_id' => 'res.currency'],
        'sale.order.line' => ['order_id' => 'sale.order', 'product_id' => 'product.product'],
        'crm.lead' => ['source_id' => 'utm.source', 'medium_id' => 'utm.medium', 'team_id' => 'crm.team', 'partner_id' => 'res.partner'],
    ];

    /** `ir.module.module` lists exactly the installed $modules, as Odoo would (the probe reads them from there). */
    private function installModules(): void
    {
        $this->db['ir.module.module'] = [];
        foreach (array_values($this->modules) as $index => $name) {
            $this->db['ir.module.module'][$index + 1] = ['id' => $index + 1, 'name' => $name, 'state' => 'installed'];
        }
    }

    /** The demo store «Tienda Guaraní» (Asunción). */
    private function seed(): void
    {
        $this->db['res.currency'] = [1 => ['id' => 1, 'name' => 'PYG', 'symbol' => '₲', 'decimal_places' => 0], 2 => ['id' => 2, 'name' => 'USD', 'symbol' => '$', 'decimal_places' => 2]];
        $this->db['res.company'] = [1 => ['id' => 1, 'name' => 'Tienda Guaraní S.A.', 'currency_id' => 1]];
        $this->db['res.country'] = [185 => ['id' => 185, 'name' => 'Paraguay', 'code' => 'PY']];
        // Like a fresh Odoo set up in Spanish (Paraguay): the source language en_US is not active.
        $this->db['res.lang'] = [1 => ['id' => 1, 'name' => 'English (US)', 'code' => 'en_US', 'active' => false], 80 => ['id' => 80, 'name' => 'Spanish (PY) / Español (PY)', 'code' => 'es_PY', 'active' => true]];
        $this->installModules();

        $this->db['product.category'] = [
            1 => ['id' => 1, 'name' => 'All', 'complete_name' => 'All', 'parent_id' => false],
            4 => ['id' => 4, 'name' => 'Indumentaria', 'complete_name' => 'All / Indumentaria', 'parent_id' => 1],
            5 => ['id' => 5, 'name' => 'Matería', 'complete_name' => 'All / Matería', 'parent_id' => 1],
            6 => ['id' => 6, 'name' => 'Servicios', 'complete_name' => 'All / Servicios', 'parent_id' => 1],
        ];
        $this->db['product.tag'] = [1 => ['id' => 1, 'name' => 'Web'], 2 => ['id' => 2, 'name' => 'Ofertas']];
        $this->db['product.attribute'] = [1 => ['id' => 1, 'name' => 'Talle'], 2 => ['id' => 2, 'name' => 'Color']];

        // Remera: 3 sizes × 2 colours = 6 variants; size L costs Gs. 5.000 more.
        $values = [];
        foreach ([[1, 'S', 1, 0.0], [2, 'M', 1, 0.0], [3, 'L', 1, 5000.0], [4, 'Blanco', 2, 0.0], [5, 'Negro', 2, 0.0]] as [$id, $name, $attribute, $extra]) {
            $values[$id] = ['id' => $id, 'name' => $name, 'attribute_id' => $attribute, 'price_extra' => $extra];
        }
        $this->db['product.template.attribute.value'] = $values;

        $templates = [
            [11, 'Remera Básica Algodón', 'REM-BAS', 'Remera de algodón peinado 24/1, corte recto.', 85000.0, 4, [1], true, true, '2026-11-20 10:00:00'],
            [12, 'Gorra Trucker Ñandutí', 'GOR-TRK', 'Gorra con malla trasera y bordado de ñandutí.', 65000.0, 4, [1, 2], true, true, '2026-11-20 10:05:00'],
            [13, 'Termo Acero Inoxidable 1 L', 'TER-1L', 'Termo de doble pared, mantiene el agua fría 24 h.', 189000.0, 5, [1], true, true, '2026-11-21 09:00:00'],
            [14, 'Guampa de Palo Santo', 'GUA-PS', 'Guampa artesanal de palo santo, con virola de alpaca.', 45000.0, 5, [], true, false, '2026-11-21 09:30:00'],
            [15, 'Grabado Láser Personalizado', 'SRV-GRAB', 'Grabado de nombre o logo sobre termo o guampa.', 25000.0, 6, [1], true, true, '2026-11-22 08:00:00'],
            [16, 'Bombilla de Alpaca', 'BOM-ALP', 'Bombilla de alpaca con filtro desmontable.', 55000.0, 5, [1], true, true, '2026-11-22 08:30:00'],
        ];
        foreach ($templates as [$id, $name, $code, $description, $price, $category, $tags, $saleOk, $published, $date]) {
            $this->db['product.template'][$id] = [
                'id' => $id, 'name' => $name, 'default_code' => $code, 'description_sale' => $description, 'list_price' => $price,
                'sale_ok' => $saleOk, 'active' => $id !== 16, 'type' => $id === 15 ? 'service' : 'consu', 'is_storable' => $id !== 15,
                'categ_id' => $category, 'product_tag_ids' => $tags, 'image_1920' => self::IMAGE, 'is_published' => $published,
                'product_variant_ids' => [], 'currency_id' => 1, 'write_date' => $date,
            ];
        }

        // Variants: id => [template, code, attribute values, price_extra, barcode].
        $variants = [
            101 => [11, 'REM-BAS-S-BLA', [1, 4], 0.0, '7840001000011'],
            102 => [11, 'REM-BAS-S-NEG', [1, 5], 0.0, '7840001000028'],
            103 => [11, 'REM-BAS-M-BLA', [2, 4], 0.0, '7840001000035'],
            104 => [11, 'REM-BAS-M-NEG', [2, 5], 0.0, '7840001000042'],
            105 => [11, 'REM-BAS-L-BLA', [3, 4], 5000.0, '7840001000059'],
            106 => [11, 'REM-BAS-L-NEG', [3, 5], 5000.0, '7840001000066'],
            121 => [12, 'GOR-TRK', [], 0.0, '7840001000103'],
            131 => [13, 'TER-1L', [], 0.0, '7840001000202'],
            141 => [14, 'GUA-PS', [], 0.0, '7840001000301'],
            151 => [15, 'SRV-GRAB', [], 0.0, false],
            161 => [16, 'BOM-ALP', [], 0.0, '7840001000509'],
        ];
        foreach ($variants as $id => [$template, $code, $attributeValues, $extra, $barcode]) {
            $names = array_map(fn (int $value) => $this->db['product.template.attribute.value'][$value]['name'], $attributeValues);
            $base = $this->db['product.template'][$template];
            $this->db['product.product'][$id] = [
                'id' => $id, 'product_tmpl_id' => $template, 'name' => $base['name'], 'display_name' => $base['name'].($names === [] ? '' : ' ('.implode(', ', $names).')'),
                'default_code' => $code, 'barcode' => $barcode, 'price_extra' => $extra, 'product_template_attribute_value_ids' => $attributeValues,
                'active' => $base['active'], 'sale_ok' => $base['sale_ok'], 'image_variant_1920' => false, 'write_date' => $base['write_date'],
            ];
            $this->db['product.template'][$template]['product_variant_ids'][] = $id;
        }

        $this->db['stock.warehouse'] = [1 => ['id' => 1, 'name' => 'Depósito Central', 'code' => 'CEN'], 2 => ['id' => 2, 'name' => 'Local Shopping del Sol', 'code' => 'SOL']];
        // Quants: [product, warehouse, quantity, reserved]. The termo is out of stock; one remera is only at the shop.
        $quants = [
            [101, 1, 12.0, 0.0], [102, 1, 8.0, 2.0], [103, 1, 20.0, 0.0], [104, 1, 15.0, 0.0], [105, 1, 6.0, 1.0],
            [106, 2, 3.0, 0.0], [121, 1, 10.0, 0.0], [121, 2, 4.0, 0.0], [131, 1, 0.0, 0.0], [141, 1, 30.0, 0.0], [161, 1, 25.0, 0.0],
        ];
        foreach ($quants as $index => [$product, $warehouse, $quantity, $reserved]) {
            $this->db['stock.quant'][$index + 1] = ['id' => $index + 1, 'product_id' => $product, 'warehouse_id' => $warehouse, 'quantity' => $quantity, 'reserved_quantity' => $reserved, 'write_date' => '2026-11-25 15:00:00'];
        }

        $this->db['product.pricelist'] = [1 => ['id' => 1, 'name' => 'Precio público (PYG)', 'currency_id' => 1, 'active' => true]];
        $this->db['product.pricelist.item'] = [1 => ['id' => 1, 'pricelist_id' => 1, 'applied_on' => '1_product', 'product_tmpl_id' => 12, 'product_id' => false, 'compute_price' => 'fixed', 'fixed_price' => 59000.0, 'min_quantity' => 0.0]];

        $this->db['res.partner'] = [
            1 => ['id' => 1, 'name' => 'Tienda Guaraní S.A.', 'email' => 'info@tiendaguarani.com.py', 'phone' => '+595 21 600 000', 'street' => 'Av. Mariscal López 1234', 'city' => 'Asunción', 'country_id' => 185, 'vat' => '80012345-6', 'customer_rank' => 0, 'is_company' => true, 'active' => true, 'comment' => false],
            8 => ['id' => 8, 'name' => 'Comercial Delta S.A.', 'email' => 'Compras@Delta.com.py', 'phone' => '+595 21 555 123', 'street' => 'Ruta Transchaco km 12', 'city' => 'Mariano Roque Alonso', 'country_id' => 185, 'vat' => '80098765-1', 'customer_rank' => 4, 'is_company' => true, 'active' => true, 'comment' => false],
        ];
        $this->db['crm.team'] = [1 => ['id' => 1, 'name' => 'Ventas', 'active' => true], 2 => ['id' => 2, 'name' => 'Sitio web', 'active' => true]];
        $this->db['utm.medium'] = [1 => ['id' => 1, 'name' => 'Website', 'active' => true], 2 => ['id' => 2, 'name' => 'Email', 'active' => true]];
        $this->db['utm.source'] = [1 => ['id' => 1, 'name' => 'Search engine']];
        $this->db['sale.order'] = [];
        $this->db['sale.order.line'] = [];
        $this->db['crm.lead'] = [];
    }
}
