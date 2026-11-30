<?php

namespace App\Services\Odoo\Catalog;

use App\Contracts\Connectors\OdooClient;
use App\Models\OdooLink;
use App\Models\Product;

/**
 * Daily full check of the paired products (diseno-odoo.md §3.7), the part the `write_date` cursors cannot see:
 *
 * - a template deleted in Odoo (not even `read` with `active_test` false finds it): its product goes to draft and the
 *   link gets `missing_at` (it is kept: orders point at the product, and it comes back if the id reappears);
 * - a template that is no longer in the catalog filter (archived, not for sale, unpublished, moved out of the category):
 *   draft, like the incremental stream does (OdooProductMapper::draft(), published again when it comes back);
 * - the stock of every paired `product.product` read again (quants that disappear do not move any cursor).
 *
 * Reads ids only (light calls) in batches of `cms.odoo.batch_size`, in `odoo_id` order, and stops at the run deadline
 * returning where it stopped (`from`): the next run goes on from there, so a catalog too large for one run still
 * finishes the pass. Runs once a day or when the panel asks «Sincronizar todo» (which starts the pass over).
 *
 * @phpstan-import-type CatalogContext from OdooCatalogSync
 */
final class OdooCatalogReconciler
{
    public function __construct(
        private readonly OdooClient $client,
        private readonly OdooProductMapper $mapper,
        private readonly OdooStockSync $stock,
    ) {}

    /**
     * @param  CatalogContext  $context
     * @param  array<string, mixed>  $from  where a previous run stopped: `template` and `variant` (last odoo_id checked)
     *                                      and `templates_done`; empty to start the pass
     * @return array{complete: bool, counts: array<string, int>, from: array{template: int, variant: int, templates_done: bool}}
     */
    public function reconcile(array $context, float $deadline, array $from = []): array
    {
        $counts = ['checked' => 0, 'missing' => 0, 'drafted' => 0, 'stock_updated' => 0];
        $size = max(1, (int) config('cms.odoo.batch_size', 50));
        $from = ['template' => (int) ($from['template'] ?? 0), 'variant' => (int) ($from['variant'] ?? 0), 'templates_done' => (bool) ($from['templates_done'] ?? false)];

        if (! $from['templates_done']) {
            $links = OdooLink::query()->where('odoo_model', OdooProductMapper::TEMPLATE)->where('local_type', OdooLink::LOCAL_PRODUCT)
                ->where('odoo_id', '>', $from['template'])->orderBy('odoo_id')->get();
            foreach ($links->chunk($size) as $chunk) {
                if (microtime(true) >= $deadline) {
                    return ['complete' => false, 'counts' => $counts, 'from' => $from];
                }
                $ids = $chunk->pluck('odoo_id')->map(fn ($id) => (int) $id)->values()->all();
                $present = array_map(fn (array $record) => (int) $record['id'], $this->client->read(OdooProductMapper::TEMPLATE, $ids, ['write_date'], ['active_test' => false]));
                $inFilter = OdooCatalogSync::idsInFilter($this->client, $ids, $context);
                foreach ($chunk as $link) {
                    $counts['checked']++;
                    $gone = ! in_array((int) $link->odoo_id, $present, true);
                    if ($gone && $link->missing_at === null) {
                        $link->forceFill(['missing_at' => now()])->save();
                        $counts['missing']++;
                    } elseif (! $gone && $link->missing_at !== null) {
                        $link->forceFill(['missing_at' => null])->save();
                    }
                    if ($gone || ! in_array((int) $link->odoo_id, $inFilter, true)) {
                        $product = $link->local_id !== null ? Product::query()->find($link->local_id) : null;
                        if ($product !== null && $product->status !== 'draft') {
                            $this->mapper->draft($link, $product);
                            $counts['drafted']++;
                        }
                    }
                }
                $from['template'] = (int) $chunk->last()->odoo_id;
            }
            $from['templates_done'] = true;
        }

        if ($context['stock']) {
            $variantIds = OdooLink::query()->where('odoo_model', OdooProductMapper::VARIANT)->where('odoo_id', '>', $from['variant'])
                ->orderBy('odoo_id')->pluck('odoo_id')->map(fn ($id) => (int) $id)->all();
            foreach (array_chunk($variantIds, $size) as $ids) {
                if (microtime(true) >= $deadline) {
                    return ['complete' => false, 'counts' => $counts, 'from' => $from];
                }
                $counts['stock_updated'] += $this->stock->refresh($ids, $context);
                $from['variant'] = (int) end($ids);
            }
        }

        return ['complete' => true, 'counts' => $counts, 'from' => ['template' => 0, 'variant' => 0, 'templates_done' => false]];
    }
}
