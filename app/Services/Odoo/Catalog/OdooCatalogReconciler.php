<?php

namespace App\Services\Odoo\Catalog;

use App\Contracts\Connectors\OdooClient;
use App\Models\OdooLink;
use App\Models\Product;
use App\Services\Products\ProductOperations;

/**
 * Daily full check of the paired products (diseno-odoo.md §3.7), the part the `write_date` cursors cannot see:
 *
 * - a template deleted in Odoo (not even `read` with `active_test` false finds it): its product goes to draft and the
 *   link gets `missing_at` (it is kept: orders point at the product, and it comes back if the id reappears);
 * - a template that is no longer in the catalog filter (archived, not for sale, unpublished, moved out of the category):
 *   draft, like the incremental stream does;
 * - the stock of every paired `product.product` read again (quants that disappear do not move any cursor).
 *
 * Reads ids only (light calls) in batches of `cms.odoo.batch_size`, and stops at the run deadline: the next run starts
 * over (it is idempotent). Runs once a day or when the panel asks «Sincronizar todo».
 *
 * @phpstan-import-type CatalogContext from OdooCatalogSync
 */
final class OdooCatalogReconciler
{
    public function __construct(
        private readonly OdooClient $client,
        private readonly ProductOperations $products,
        private readonly OdooStockSync $stock,
    ) {}

    /**
     * @param  CatalogContext  $context
     * @return array{complete: bool, counts: array<string, int>}
     */
    public function reconcile(array $context, float $deadline): array
    {
        $counts = ['checked' => 0, 'missing' => 0, 'drafted' => 0, 'stock_updated' => 0];
        $size = max(1, (int) config('cms.odoo.batch_size', 50));

        $links = OdooLink::query()->where('odoo_model', OdooProductMapper::TEMPLATE)->where('local_type', OdooLink::LOCAL_PRODUCT)->orderBy('odoo_id')->get();
        foreach ($links->chunk($size) as $chunk) {
            if (microtime(true) >= $deadline) {
                return ['complete' => false, 'counts' => $counts];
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
                        $this->products->unpublish(OdooCatalogSync::actor(), $product);
                        $counts['drafted']++;
                    }
                }
            }
        }

        if ($context['stock']) {
            $variantIds = OdooLink::query()->where('odoo_model', OdooProductMapper::VARIANT)->orderBy('odoo_id')->pluck('odoo_id')->map(fn ($id) => (int) $id)->all();
            foreach (array_chunk($variantIds, $size) as $ids) {
                if (microtime(true) >= $deadline) {
                    return ['complete' => false, 'counts' => $counts];
                }
                $counts['stock_updated'] += $this->stock->refresh($ids, $context);
            }
        }

        return ['complete' => true, 'counts' => $counts];
    }
}
