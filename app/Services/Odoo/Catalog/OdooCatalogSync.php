<?php

namespace App\Services\Odoo\Catalog;

use App\Connectors\ConnectorRegistry;
use App\Connectors\Odoo\OdooConnector;
use App\Connectors\Odoo\OdooErrorReason;
use App\Connectors\Odoo\OdooException;
use App\Connectors\Odoo\OdooLanguage;
use App\Contracts\Connectors\OdooClient;
use App\Models\OdooSyncCursor;
use App\Models\User;
use App\Support\ShopModule;
use Throwable;

/**
 * Catalog Odoo → site (diseno-odoo.md §4.1), run by `odoo:sync-catalog` from the scheduler (cron every minute on
 * cPanel). Each run reads, in order, until `cms.odoo.run_seconds` are spent:
 *
 * 1. `templates`: `product.template` changed since the cursor `(write_date, id)`, `cms.odoo.batch_size` per call,
 *    archived ones included (they must turn into drafts), each applied by OdooProductMapper with its variants;
 * 2. `variants`: `product.product` changed since its cursor (a new size, a price extra), whose templates are applied
 *    again (once per run);
 * 3. `stock`: `stock.quant` changed since its cursor → OdooStockSync::refresh() of their products (only with the
 *    Inventory app);
 * 4. `reconcile` once a day or on «Sincronizar todo»: OdooCatalogReconciler (deleted in Odoo, out of the filter, full
 *    stock).
 *
 * The cursor of a stream is saved after every batch: a run cut by the deadline (status `partial`) or by an error
 * resumes from the last batch without repeating work, and the next minute's run continues right away. Odoo stores
 * `write_date` with microseconds but sends it cut to the second, so the cursor is `(second, id)`: the records of that
 * second with a greater id are still to read. A full batch leaves the records of its last second for the next one (the
 * rest of that second may follow), and a second holding more than a batch (an import, a mass edit) is read by id. The
 * first run (empty cursors) is the full import, spread over as many runs as needed; the `templates` row keeps
 * `total`/`done` in `state_json` for the panel («Importando: 120 de 340»). Applying a record twice writes nothing the
 * second time, so once a stream caught up, the next run reads the OVERLAP_SECONDS behind its cursor again (once): Odoo
 * dates a record by the start of its transaction, and one committed after the run read past that date is not lost.
 *
 * Changing what the catalog brings (filter, who decides, warehouse, language, the pricelist's fixed prices) moves no
 * `write_date`: followShape() notices it and reads every product again. A «Sincronizar todo» pressed during a run
 * resets the cursors and wins over that run's progress (advance()); a «Sincronizar ahora» pressed during a run stays
 * pending for the next one.
 *
 * A record that cannot be applied is skipped and listed (at most MAX_ERRORS, translated by errorMessage()); Odoo not
 * answering, or a failure of the site itself (`unexpected`, logged), ends the run with `failed`, keeps every cursor and
 * is tried again in `sync_every_minutes`; retryable
 * failures in a row are counted in `consecutive_failures` of the `templates` row (`cms.odoo.failing_runs_before_alert`
 * tells the panel when to say Odoo does not answer). A company or pricelist currency other than `cms.shop.currency`
 * stops the run: no price is imported in another currency.
 *
 * Names, descriptions and attribute values are read in the site's base language (OdooLanguage: `lang` in the context
 * of every catalog read); without one Odoo answers them in its source language, English.
 *
 * The `templates` row is also the summary of the last run: status, counts and errors.
 *
 * @phpstan-type CatalogContext array{owner: string, publish: bool, stock: bool, website_sale: bool, warehouse: int|null, lang: string|null, filter: list<mixed>, template_fields: list<string>, variant_fields: list<string>, fixed_prices: array{template: array<int, float>, variant: array<int, float>}}
 */
final class OdooCatalogSync
{
    public const MAX_ERRORS = 20;

    /** Hours between two reconciliations when nobody asks for one. */
    public const RECONCILE_EVERY_HOURS = 24;

    /** Cache lock of the command: one run at a time even if the scheduler overlaps. */
    public const LOCK = 'odoo:sync-catalog';

    public const COUNTS = ['created', 'updated', 'unchanged', 'drafted', 'skipped', 'edited_on_site', 'images', 'stock_updated', 'missing'];

    /**
     * Seconds of `write_date` read again once after a stream caught up (stream()). Odoo stamps `write_date` with the
     * start of the transaction, so a record saved while a run read can show up later with a date the cursor already
     * passed: a long save, or two saves in the same second committed out of id order.
     */
    public const OVERLAP_SECONDS = 300;

    /** Items of the chosen pricelist read per call (fixedPrices() reads them all). */
    private const PRICELIST_PAGE = 1000;

    private const ORDER = 'write_date asc, id asc';

    /** `requested_at` of the `templates` row when this run started: a «Sincronizar ahora» after it stays pending. */
    private ?\DateTimeInterface $requestedAt = null;

    /** @var array<string, int> */
    private array $counts = [];

    /** @var list<array{code: string, params: array<string, string|int>, odoo_id: int|null, name: string|null}> */
    private array $errors = [];

    /** @var array<int, true> templates applied in this run */
    private array $processed = [];

    /** Whether this run already read a non-empty batch: every run makes progress, even with a deadline already past. */
    private bool $worked = false;

    private float $deadline = 0.0;

    /** @var array<string, mixed> context of the catalog reads of this run: archived records included, in the site's language */
    private array $read = ['active_test' => false];

    public function __construct(
        private readonly OdooClient $client,
        private readonly ConnectorRegistry $registry,
        private readonly ShopModule $shop,
        private readonly OdooProductMapper $mapper,
        private readonly OdooStockSync $stock,
        private readonly OdooImageImporter $images,
        private readonly OdooCatalogReconciler $reconciler,
    ) {}

    /**
     * The author of the catalog's product writes: an administrator that is not stored and cannot log in (no id), so
     * the editorial history and revisions show no person, and publication rules of editors do not apply.
     */
    public static function actor(): User
    {
        return (new User)->forceFill(['name' => 'Odoo', 'role' => 'admin']);
    }

    /** Connector active, catalog function on, connection saved and the shop catalog on. */
    public function enabled(): bool
    {
        $settings = $this->registry->settings(OdooConnector::KEY);

        return (bool) $this->registry->record(OdooConnector::KEY)?->enabled
            && filter_var($settings['catalog_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && $this->registry->unmet(OdooConnector::KEY) === []
            && $this->shop->catalog();
    }

    /** A pending «Sincronizar ahora» / «Sincronizar todo», an unfinished run, or `sync_every_minutes` since the last one. */
    public function due(): bool
    {
        if (! $this->enabled()) {
            return false;
        }
        $main = $this->cursor(OdooSyncCursor::STREAM_TEMPLATES);
        if ($main->requested_at !== null || $this->cursor(OdooSyncCursor::STREAM_RECONCILE)->full_requested_at !== null
            || $main->last_status === OdooSyncCursor::STATUS_PARTIAL || $main->last_started_at === null) {
            return true;
        }
        $minutes = (int) ($this->registry->settings(OdooConnector::KEY)['sync_every_minutes'] ?? 15) ?: 15;

        // A few seconds of slack: the cron fires at the start of each minute and runs take some seconds to start.
        return $main->last_started_at->copy()->addMinutes($minutes)->subSeconds(30)->lte(now());
    }

    /** «Sincronizar ahora»: the next scheduler minute runs the catalog. */
    public function requestNow(): void
    {
        $this->cursor(OdooSyncCursor::STREAM_TEMPLATES)->forceFill(['requested_at' => now()])->save();
    }

    /** «Sincronizar todo»: every product read again from the start, then the reconciliation. */
    public function requestFull(): void
    {
        foreach ([OdooSyncCursor::STREAM_TEMPLATES, OdooSyncCursor::STREAM_VARIANTS, OdooSyncCursor::STREAM_STOCK] as $stream) {
            $this->cursor($stream)->forceFill(['cursor_write_date' => null, 'cursor_id' => null])->save();
        }
        // A reconciliation cut halfway starts over: everything is checked again.
        $this->cursor(OdooSyncCursor::STREAM_RECONCILE)->forceFill(['full_requested_at' => now(), 'state_json' => null])->save();
    }

    public function cursor(string $stream): OdooSyncCursor
    {
        return OdooSyncCursor::query()->firstOrCreate(['stream' => $stream]);
    }

    /**
     * One run (the caller holds the lock and checked due()).
     *
     * @return array{status: string, counts: array<string, int>, errors: list<array<string, mixed>>}
     */
    public function run(): array
    {
        $this->deadline = microtime(true) + max(0, (int) config('cms.odoo.run_seconds', 40));
        $this->counts = array_fill_keys(self::COUNTS, 0);
        $this->errors = [];
        $this->processed = [];
        $this->worked = false;
        $main = $this->cursor(OdooSyncCursor::STREAM_TEMPLATES);
        $this->requestedAt = $main->requested_at;
        $main->forceFill(['last_started_at' => now(), 'last_status' => OdooSyncCursor::STATUS_RUNNING])->save();

        try {
            $context = $this->context();
            $this->read = ['active_test' => false] + OdooLanguage::context($context['lang']);
            $this->followShape($context);
            $status = $this->stream(OdooSyncCursor::STREAM_TEMPLATES, OdooProductMapper::TEMPLATE, $context['template_fields'], fn (array $batch) => $this->applyTemplates($batch, $context));
            if ($status === OdooSyncCursor::STATUS_OK) {
                $status = $this->stream(OdooSyncCursor::STREAM_VARIANTS, OdooProductMapper::VARIANT, ['product_tmpl_id', 'write_date'], function (array $batch) use ($context) {
                    $ids = array_values(array_diff(array_unique(array_map(fn (array $variant) => (int) $variant['product_tmpl_id'][0], $batch)), array_keys($this->processed)));
                    if ($ids !== []) {
                        $this->applyTemplates($this->client->read(OdooProductMapper::TEMPLATE, $ids, $context['template_fields'], $this->read), $context);
                    }
                });
            }
            if ($status === OdooSyncCursor::STATUS_OK && $context['stock']) {
                $status = $this->stream(OdooSyncCursor::STREAM_STOCK, 'stock.quant', ['product_id', 'write_date'], function (array $batch) use ($context) {
                    $ids = array_map(fn (array $quant) => (int) (is_array($quant['product_id']) ? $quant['product_id'][0] : $quant['product_id']), $batch);
                    $this->counts['stock_updated'] += $this->stock->refresh($ids, $context);
                });
            }
            if ($status === OdooSyncCursor::STATUS_OK && $this->reconcileDue()) {
                $status = $this->reconcile($context);
            }
        } catch (OdooException $exception) {
            $this->error('odoo', ['reason' => $exception->reason->value, 'detail' => mb_substr($exception->detail, 0, 200)]);

            return $this->finish($main, OdooSyncCursor::STATUS_FAILED, $exception->reason->retryable());
        } catch (OdooCatalogProblem $problem) {
            $this->error($problem->key, $problem->params);

            return $this->finish($main, OdooSyncCursor::STATUS_FAILED, false);
        } catch (Throwable $exception) {
            // A failure of the site (database, media, a product write): the run ends as failed instead of staying
            // «running», the batch's cursor is kept, and the next run is in `sync_every_minutes`, not every minute.
            report($exception);
            $this->error('unexpected');

            return $this->finish($main, OdooSyncCursor::STATUS_FAILED, false);
        }

        return $this->finish($main, $status, false);
    }

    /**
     * Text of a stored error in the current language.
     *
     * @param  array<string, mixed>  $error  an entry of `last_errors`
     */
    public static function errorMessage(array $error): string
    {
        $params = (array) ($error['params'] ?? []);
        if (($error['code'] ?? null) === 'odoo') {
            $reason = OdooErrorReason::tryFrom((string) ($params['reason'] ?? ''));

            return $reason !== null ? __($reason->message()) : __('odoo_sync.error_odoo');
        }
        $message = __('odoo_sync.error_'.($error['code'] ?? 'unknown'), $params);
        $name = $error['name'] ?? null;

        return is_string($name) && $name !== '' ? __('odoo_sync.error_on_product', ['product' => $name, 'message' => $message]) : $message;
    }

    /**
     * Context of the variant and stock reads: the chosen warehouse, archived records included, in the site's language.
     * Odoo 16 reads the warehouse from `warehouse`, later versions from `warehouse_id`; each ignores the other key, so
     * both are sent.
     *
     * @param  CatalogContext  $context
     * @return array<string, mixed>
     */
    public static function stockContext(array $context): array
    {
        return ['active_test' => false] + OdooLanguage::context($context['lang'] ?? null) + ($context['warehouse'] !== null ? ['warehouse' => $context['warehouse'], 'warehouse_id' => $context['warehouse']] : []);
    }

    /**
     * Which of these template ids the catalog brings: for sale, active, not a service or combo, and the filter chosen in
     * the panel (Odoo evaluates `child_of`).
     *
     * @param  list<int>  $ids
     * @param  CatalogContext  $context
     * @return list<int>
     */
    public static function idsInFilter(OdooClient $client, array $ids, array $context): array
    {
        if ($ids === []) {
            return [];
        }
        $records = $client->searchRead(OdooProductMapper::TEMPLATE, [['id', 'in', $ids], ...$context['filter']], ['write_date'], count($ids));

        return array_map(fn (array $record) => (int) $record['id'], $records);
    }

    /**
     * Settings and what this Odoo has, read once per run.
     *
     * @return CatalogContext
     */
    private function context(): array
    {
        $settings = $this->registry->settings(OdooConnector::KEY);
        $stock = $this->probe(fn () => $this->client->searchCount('stock.warehouse', []));
        $websiteSale = $this->probe(fn () => $this->client->searchCount(OdooProductMapper::TEMPLATE, [['is_published', '=', true]], ['active_test' => false]));

        $templateFields = array_values(array_intersect(OdooProductMapper::TEMPLATE_FIELDS, array_keys($this->client->fieldsGet(OdooProductMapper::TEMPLATE))));
        $variantFields = array_values(array_intersect(OdooProductMapper::VARIANT_FIELDS, array_keys($this->client->fieldsGet(OdooProductMapper::VARIANT))));
        $templateFields = $websiteSale ? $templateFields : array_values(array_diff($templateFields, ['is_published']));
        $variantFields = $stock ? $variantFields : array_values(array_diff($variantFields, ['qty_available']));

        $company = $this->client->searchRead('res.company', [], ['currency_id'], 1, 0, 'id asc')[0] ?? null;
        $this->checkCurrency($company['currency_id'] ?? false);

        $filter = [['sale_ok', '=', true], ['active', '=', true], ['type', 'not in', ['service', 'combo']]];
        $filterId = (int) ($settings['product_filter_id'] ?? 0);
        $filter = match ($settings['product_filter'] ?? 'published') {
            'published' => $websiteSale ? [...$filter, ['is_published', '=', true]] : $filter,
            'category' => $filterId > 0 ? [...$filter, ['categ_id', 'child_of', $filterId]] : throw OdooCatalogProblem::filterIncomplete(),
            'tag' => $filterId > 0 ? [...$filter, ['product_tag_ids', 'in', [$filterId]]] : throw OdooCatalogProblem::filterIncomplete(),
            default => $filter,
        };
        $warehouse = (int) ($settings['warehouse_id'] ?? 0);

        return [
            'lang' => $this->language(),
            'owner' => in_array($settings['product_owner'] ?? null, OdooConnector::PRODUCT_OWNERS, true) ? $settings['product_owner'] : 'keep_manual',
            'publish' => filter_var($settings['publish_on_import'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'stock' => $stock,
            'website_sale' => $websiteSale,
            'warehouse' => $stock && $warehouse > 0 ? $warehouse : null,
            'filter' => $filter,
            'template_fields' => $templateFields,
            'variant_fields' => $variantFields,
            'fixed_prices' => ($settings['price_source'] ?? 'list_price') === 'pricelist' ? $this->fixedPrices((int) ($settings['pricelist_id'] ?? 0)) : ['template' => [], 'variant' => []],
        ];
    }

    /**
     * What decides which products come and how (the filter, who decides, the warehouse, the language and the fixed
     * prices of the pricelist) changes no `write_date` in Odoo, whether it was changed in the panel, by MCP or in the
     * pricelist itself: when it differs from the one of the last run every product is read again (requestFull(), which
     * also drafts what left the filter). The first run only notes it; it reads everything anyway.
     *
     * @param  CatalogContext  $context
     */
    private function followShape(array $context): void
    {
        $prices = $context['fixed_prices'];
        ksort($prices['template']);
        ksort($prices['variant']);
        $shape = hash('sha256', (string) json_encode([$context['filter'], $context['owner'], $context['warehouse'], $context['lang'], $prices]));
        $row = $this->cursor(OdooSyncCursor::STREAM_TEMPLATES);
        $stored = $row->state_json['shape'] ?? null;
        if ($stored === $shape) {
            return;
        }
        if ($stored !== null) {
            $this->requestFull();
            $row->refresh();
        }
        $row->state_json = array_merge((array) $row->state_json, ['shape' => $shape]);
        $row->save();
    }

    /**
     * The Odoo language of the site found by the last «Probar conexión», if it is still active: Odoo fails every call
     * that names an inactive language, so a language turned off since then reads in the source language instead.
     */
    private function language(): ?string
    {
        $lang = OdooLanguage::forSite();
        if ($lang === null || $lang === OdooLanguage::SOURCE) {
            return $lang;
        }

        try {
            return $this->client->searchCount('res.lang', [['code', '=', $lang]]) > 0 ? $lang : null;
        } catch (OdooException $exception) {
            if ($exception->reason->retryable()) {
                throw $exception;
            }

            return null;
        }
    }

    /** True when the call works; false when the app is not installed or the user cannot read it. */
    private function probe(\Closure $call): bool
    {
        try {
            $call();

            return true;
        } catch (OdooException $exception) {
            if (in_array($exception->reason, [OdooErrorReason::MissingModule, OdooErrorReason::AccessDenied, OdooErrorReason::Rejected], true)) {
                return false;
            }

            throw $exception;
        }
    }

    private function checkCurrency(mixed $currency): void
    {
        $site = strtoupper((string) config('cms.shop.currency', 'PYG'));
        $odoo = is_array($currency) ? strtoupper(trim((string) ($currency[1] ?? ''))) : '';
        if ($odoo !== '' && $odoo !== $site) {
            throw OdooCatalogProblem::currency($odoo, $site);
        }
    }

    /**
     * Fixed prices of the chosen pricelist (v1, diseno-odoo.md §3.6). A list with any other kind of rule (percentage,
     * formula, quantities, dates) is not used: the sales price stays, with a warning.
     *
     * @return array{template: array<int, float>, variant: array<int, float>}
     */
    private function fixedPrices(int $pricelistId): array
    {
        $none = ['template' => [], 'variant' => []];
        if ($pricelistId <= 0) {
            $this->error('pricelist_unset');

            return $none;
        }
        $pricelist = $this->client->read('product.pricelist', [$pricelistId], ['currency_id'])[0] ?? null;
        if ($pricelist === null) {
            $this->error('pricelist_missing');

            return $none;
        }
        $this->checkCurrency($pricelist['currency_id'] ?? false);

        $wanted = ['applied_on', 'product_tmpl_id', 'product_id', 'compute_price', 'fixed_price', 'min_quantity', 'date_start', 'date_end'];
        $fields = array_values(array_intersect($wanted, array_keys($this->client->fieldsGet('product.pricelist.item'))));
        $prices = $none;
        // Every item, page by page: a product past the first page would otherwise keep its sales price unnoticed.
        for ($offset = 0; ; $offset += self::PRICELIST_PAGE) {
            $items = $this->client->searchRead('product.pricelist.item', [['pricelist_id', '=', $pricelistId]], $fields, self::PRICELIST_PAGE, $offset, 'id asc');
            foreach ($items as $item) {
                $simple = ($item['compute_price'] ?? null) === 'fixed' && (float) ($item['min_quantity'] ?? 0) <= 1
                    && empty($item['date_start']) && empty($item['date_end']);
                $target = match ($item['applied_on'] ?? null) {
                    '1_product' => ['template', $item['product_tmpl_id'] ?? false],
                    '0_product_variant' => ['variant', $item['product_id'] ?? false],
                    default => null,
                };
                if (! $simple || $target === null || ! is_array($target[1])) {
                    $this->error('pricelist_rules');

                    return $none;
                }
                $prices[$target[0]][(int) $target[1][0]] = (float) $item['fixed_price'];
            }
            if (count($items) < self::PRICELIST_PAGE) {
                return $prices;
            }
        }
    }

    /**
     * Reads one stream in batches from its cursor until it is empty (ok) or the deadline passes (partial).
     *
     * @param  list<string>  $fields
     */
    private function stream(string $stream, string $model, array $fields, \Closure $handle): string
    {
        $cursor = $this->cursor($stream);
        $size = max(1, (int) config('cms.odoo.batch_size', 50));
        $mark = self::mark($cursor);
        $state = (array) $cursor->state_json;
        if ($mark !== null && ($state['caught_up'] ?? null) === $mark && ($state['rewound'] ?? null) !== $mark) {
            // The last pass read everything up to this cursor: the OVERLAP_SECONDS before it are read once more, for
            // records committed after it with an earlier `write_date`. Only once per cursor, and never while a pass is
            // unfinished, so a large import always moves forward.
            $cursor->forceFill([
                'cursor_write_date' => self::shift(self::second($cursor->cursor_write_date), -self::OVERLAP_SECONDS),
                'cursor_id' => 0,
                'state_json' => array_merge($state, ['rewound' => $mark]),
            ]);
        }
        $cursor->forceFill(['last_started_at' => now(), 'last_status' => OdooSyncCursor::STATUS_RUNNING])->save();
        if ($stream === OdooSyncCursor::STREAM_TEMPLATES && $cursor->cursor_write_date === null) {
            $cursor->state_json = array_merge((array) $cursor->state_json, ['total' => $this->client->searchCount($model, [], ['active_test' => false]), 'done' => 0]);
            $cursor->save();
        }

        // A second that holds more records than a batch, read by id until it is done.
        $second = null;
        while (true) {
            if ($this->worked && microtime(true) >= $this->deadline) {
                $cursor->forceFill(['last_status' => OdooSyncCursor::STATUS_PARTIAL, 'last_finished_at' => now()])->save();

                return OdooSyncCursor::STATUS_PARTIAL;
            }
            if ($second !== null) {
                $from = $cursor->cursor_write_date === $second ? (int) $cursor->cursor_id : 0;
                $batch = $this->client->searchRead($model, self::inSecond($second, $from), $fields, $size, 0, 'id asc', $this->read);
                if ($batch !== [] && ! $this->advance($cursor, $stream, $handle, $batch, $second, (int) end($batch)['id'])) {
                    return $this->reset($cursor);
                }
                if ($batch === [] && $from === 0) {
                    // Odoo no longer finds the second it just listed (edited meanwhile): the deadline still ends the run.
                    $this->worked = true;
                }
                $second = count($batch) < $size ? null : $second;

                continue;
            }

            $batch = $this->client->searchRead($model, $this->after($cursor), $fields, $size, 0, self::ORDER, $this->read);
            if ($batch === []) {
                return $this->streamDone($cursor);
            }
            $last = self::second(end($batch)['write_date']);
            $inLast = array_filter($batch, fn (array $record) => self::second($record['write_date']) === $last);
            if (count($batch) < $size) {
                // Everything after the cursor: the records of the last second are all here.
                if (! $this->advance($cursor, $stream, $handle, $batch, $last, max(array_map(fn (array $record) => (int) $record['id'], $inLast)))) {
                    return $this->reset($cursor);
                }

                return $this->streamDone($cursor);
            }
            if (count($inLast) === count($batch)) {
                $second = $last;

                continue;
            }
            // The last second may go on in the next batch, in an order by id this one cannot tell: it is read there.
            if (! $this->advance($cursor, $stream, $handle, array_values(array_diff_key($batch, $inLast)), $last, 0)) {
                return $this->reset($cursor);
            }
        }
    }

    /**
     * Applies a batch and moves the cursor to `($second, $id)`. False when the cursor is no longer the one this batch
     * started from: «Sincronizar todo» (requestFull()) reset it meanwhile, and that reset wins over this run's progress.
     *
     * @param  list<array<string, mixed>>  $batch
     */
    private function advance(OdooSyncCursor $cursor, string $stream, \Closure $handle, array $batch, string $second, int $id): bool
    {
        $this->worked = true;
        $handle($batch);
        $values = ['cursor_write_date' => $second, 'cursor_id' => $id];
        if ($stream === OdooSyncCursor::STREAM_TEMPLATES) {
            $state = (array) $cursor->state_json;
            $values['state_json'] = array_merge($state, ['total' => (int) ($state['total'] ?? 0), 'done' => (int) ($state['done'] ?? 0) + count($batch)]);
        }
        $saved = OdooSyncCursor::query()->whereKey($cursor->getKey())
            ->where('cursor_write_date', $cursor->getOriginal('cursor_write_date'))
            ->where('cursor_id', $cursor->getOriginal('cursor_id'))
            ->update(array_merge($values, isset($values['state_json']) ? ['state_json' => json_encode($values['state_json'])] : [], ['updated_at' => now()]));
        if ($saved === 0) {
            return false;
        }
        $cursor->forceFill($values)->syncOriginal();

        return true;
    }

    /** The stream stops where a reset left it (its cursor, from the start): the next minute's run reads from there. */
    private function reset(OdooSyncCursor $cursor): string
    {
        $cursor->refresh()->forceFill(['last_status' => OdooSyncCursor::STATUS_PARTIAL, 'last_finished_at' => now()])->save();

        return OdooSyncCursor::STATUS_PARTIAL;
    }

    /** Caught up: the next run reads the overlap behind this cursor once (see stream()). */
    private function streamDone(OdooSyncCursor $cursor): string
    {
        $cursor->forceFill([
            'last_status' => OdooSyncCursor::STATUS_OK,
            'last_finished_at' => now(),
            'last_success_at' => now(),
            'state_json' => array_merge((array) $cursor->state_json, ['caught_up' => self::mark($cursor)]),
        ])->save();

        return OdooSyncCursor::STATUS_OK;
    }

    /** `second#id` of a cursor, null while it is empty. */
    private static function mark(OdooSyncCursor $cursor): ?string
    {
        return $cursor->cursor_write_date === null ? null : self::second($cursor->cursor_write_date).'#'.(int) $cursor->cursor_id;
    }

    /**
     * Records after the cursor `(second, id)`: from the next second on, and those of the cursor's second with a greater id.
     *
     * @return list<mixed>
     */
    private function after(OdooSyncCursor $cursor): array
    {
        if ($cursor->cursor_write_date === null) {
            return [];
        }
        $second = self::second($cursor->cursor_write_date);

        return ['|', ['write_date', '>=', self::nextSecond($second)], '&', '&', ['write_date', '>=', $second], ['write_date', '<', self::nextSecond($second)], ['id', '>', (int) $cursor->cursor_id]];
    }

    /**
     * The records of one second with an id above $after (read `id asc`).
     *
     * @return list<mixed>
     */
    private static function inSecond(string $second, int $after): array
    {
        return [['write_date', '>=', $second], ['write_date', '<', self::nextSecond($second)], ['id', '>', $after]];
    }

    /** `Y-m-d H:i:s` of a `write_date` as Odoo sends it (UTC, already cut to the second). */
    private static function second(mixed $writeDate): string
    {
        return substr((string) $writeDate, 0, 19);
    }

    private static function nextSecond(string $second): string
    {
        return self::shift($second, 1);
    }

    /** $second moved by $seconds (UTC, like Odoo's `write_date`). */
    private static function shift(string $second, int $seconds): string
    {
        return (new \DateTimeImmutable($second, new \DateTimeZone('UTC')))->modify(sprintf('%+d seconds', $seconds))->format('Y-m-d H:i:s');
    }

    /**
     * @param  list<array<string, mixed>>  $templates
     * @param  CatalogContext  $context
     */
    private function applyTemplates(array $templates, array $context): void
    {
        $templates = array_values(array_filter($templates, fn (array $template) => ! isset($this->processed[(int) $template['id']])));
        if ($templates === []) {
            return;
        }
        $ids = array_map(fn (array $template) => (int) $template['id'], $templates);
        $inFilter = self::idsInFilter($this->client, $ids, $context);

        $variantIds = array_values(array_unique(array_merge(...array_map(fn (array $template) => array_map('intval', (array) ($template['product_variant_ids'] ?: [])), $templates))));
        $variants = $variantIds === [] ? [] : $this->client->read(OdooProductMapper::VARIANT, $variantIds, $context['variant_fields'], self::stockContext($context));
        $byTemplate = [];
        foreach ($variants as $variant) {
            $byTemplate[(int) (is_array($variant['product_tmpl_id']) ? $variant['product_tmpl_id'][0] : $variant['product_tmpl_id'])][] = $variant;
        }
        $valueIds = array_values(array_unique(array_merge([], ...array_map(fn (array $variant) => array_map('intval', (array) ($variant['product_template_attribute_value_ids'] ?: [])), $variants))));
        $values = [];
        if ($valueIds !== []) {
            foreach ($this->client->read(OdooProductMapper::ATTRIBUTE_VALUE, $valueIds, ['name', 'attribute_id'], OdooLanguage::context($context['lang'])) as $value) {
                $values[(int) $value['id']] = $value;
            }
        }

        $withImages = [];
        foreach ($templates as $template) {
            $id = (int) $template['id'];
            $this->processed[$id] = true;
            try {
                $result = $this->mapper->apply($template, $byTemplate[$id] ?? [], $values, in_array($id, $inFilter, true), $context);
            } catch (OdooCatalogProblem $problem) {
                $this->counts['skipped']++;
                $this->error($problem->key, $problem->params, $id, (string) $template['name']);

                continue;
            }
            $this->counts[$result['outcome']]++;
            $this->counts['edited_on_site'] += $result['edited_on_site'] ? 1 : 0;
            if ($result['owns_content'] && $result['product'] !== null && in_array($id, $inFilter, true)) {
                $withImages[$id] = $result['product'];
            }
        }

        if ($withImages !== []) {
            $images = $this->images->import($withImages);
            $this->counts['images'] += $images['imported'];
            foreach ($images['problems'] as ['odoo_id' => $id, 'problem' => $problem]) {
                $this->error($problem->key, $problem->params, $id, $withImages[$id]->title);
            }
        }
    }

    private function reconcileDue(): bool
    {
        $row = $this->cursor(OdooSyncCursor::STREAM_RECONCILE);

        return $row->full_requested_at !== null || $row->last_success_at === null
            || $row->last_success_at->lte(now()->subHours(self::RECONCILE_EVERY_HOURS));
    }

    /** @param  CatalogContext  $context */
    private function reconcile(array $context): string
    {
        $row = $this->cursor(OdooSyncCursor::STREAM_RECONCILE);
        if ($this->worked && microtime(true) >= $this->deadline) {
            return OdooSyncCursor::STATUS_PARTIAL;
        }
        $requested = $row->full_requested_at;
        $row->forceFill(['last_started_at' => now(), 'last_status' => OdooSyncCursor::STATUS_RUNNING])->save();
        // A pass cut by the deadline goes on from where it stopped, so a large catalog finishes it over several runs.
        $from = (array) (($row->state_json ?? [])['resume'] ?? []);
        $result = $this->reconciler->reconcile($context, $this->worked ? $this->deadline : max($this->deadline, microtime(true) + 1), $from);
        $this->worked = true;
        $this->counts['drafted'] += $result['counts']['drafted'];
        $this->counts['missing'] += $result['counts']['missing'];
        $this->counts['stock_updated'] += $result['counts']['stock_updated'];
        $status = $result['complete'] ? OdooSyncCursor::STATUS_OK : OdooSyncCursor::STATUS_PARTIAL;
        // A «Sincronizar todo» pressed during the pass stays pending and starts the next pass over.
        $latest = $row->fresh()?->full_requested_at;
        $askedAgain = $latest !== null && ($requested === null || ! $latest->equalTo($requested));
        $row->forceFill(['last_status' => $status, 'last_finished_at' => now(), 'last_counts' => $result['counts'], 'state_json' => $result['complete'] || $askedAgain ? null : ['resume' => $result['from']]]
            + ($result['complete'] ? ['last_success_at' => now()] : [])
            + ($result['complete'] && ! $askedAgain ? ['full_requested_at' => null] : []))->save();

        return $status;
    }

    /** @param  array<string, string|int>  $params */
    private function error(string $code, array $params = [], ?int $odooId = null, ?string $name = null): void
    {
        if (count($this->errors) < self::MAX_ERRORS) {
            $this->errors[] = ['code' => $code, 'params' => $params, 'odoo_id' => $odooId, 'name' => $name];
        }
    }

    /** @return array{status: string, counts: array<string, int>, errors: list<array<string, mixed>>} */
    private function finish(OdooSyncCursor $main, string $status, bool $unreachable): array
    {
        $main->refresh();
        $failed = $status === OdooSyncCursor::STATUS_FAILED;
        $main->forceFill([
            'last_status' => $status,
            'last_finished_at' => now(),
            'last_counts' => $this->counts,
            'last_errors' => $this->errors,
            // An unfinished run keeps the request: the next minute continues it. So does a «Sincronizar ahora» pressed
            // while this run was going: what it was pressed for may be in a stream this run had already read.
            'requested_at' => $status === OdooSyncCursor::STATUS_PARTIAL || $this->askedDuringRun($main) ? $main->requested_at : null,
            'consecutive_failures' => $failed ? ($unreachable ? $main->consecutive_failures + 1 : $main->consecutive_failures) : 0,
        ] + ($failed ? [] : ['last_success_at' => now()]))->save();

        return ['status' => $status, 'counts' => $this->counts, 'errors' => $this->errors];
    }

    /** Whether the `requested_at` of $main (just refreshed) is a «Sincronizar ahora» from after this run started. */
    private function askedDuringRun(OdooSyncCursor $main): bool
    {
        return $main->requested_at !== null && ($this->requestedAt === null || ! $main->requested_at->equalTo($this->requestedAt));
    }
}
