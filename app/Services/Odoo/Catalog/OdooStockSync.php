<?php

namespace App\Services\Odoo\Catalog;

use App\Contracts\Connectors\OdooClient;
use App\Models\OdooLink;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Builder;

/**
 * Stock of the site from Odoo (diseno-odoo.md §3.5): Odoo always wins, whoever owns the product's content. The units
 * are `qty_available` of each `product.product` (of the chosen warehouse, or of all of them), rounded down, never
 * below zero. Written with the query builder like App\Services\Shop\StockLedger: a stock change is not an editorial
 * change (no history, no revision, no publication lock).
 *
 * `write_date` of `product.product` does not move when its stock does (it is computed from `stock.quant`), so stock has
 * its own stream: OdooCatalogSync reads the quants changed since the cursor and calls refresh() with their products.
 * Between two runs the site sells with its own number; the next run overwrites it with Odoo's (accepted risk R4).
 *
 * @phpstan-import-type CatalogContext from OdooCatalogSync
 */
final class OdooStockSync
{
    public function __construct(private readonly OdooClient $client) {}

    /** Units the site shows for an Odoo quantity (floats in Odoo, kept or not reserved). */
    public static function units(mixed $quantity): int
    {
        return max(0, (int) floor((float) $quantity));
    }

    /**
     * After a template was applied: stock tracking on for storable products when Odoo has the Inventory app, and the
     * units of the product (no variants) or of each paired variant. Returns whether anything changed.
     *
     * @param  array<string, mixed>  $desired  OdooProductMapper::desired()
     * @param  CatalogContext  $context
     */
    public function apply(Product $product, array $desired, array $context): bool
    {
        if (! $context['stock'] || ! $desired['track_stock']) {
            return false;
        }
        $changed = false;
        if (! $product->track_stock) {
            Product::query()->whereKey($product->id)->toBase()->update(['track_stock' => true, 'updated_at' => now()]);
            $changed = true;
        }
        if (! $product->has_variants) {
            $units = $desired['has_variants'] ? null : $desired['stock'];

            return $this->write(Product::query()->whereKey($product->id), $product->stock, $units) || $changed;
        }

        $links = OdooLink::query()->where('odoo_model', OdooProductMapper::VARIANT)->where('local_type', OdooLink::LOCAL_VARIANT)
            ->whereIn('local_id', $product->variants()->pluck('id'))->pluck('local_id', 'odoo_id');
        foreach ($desired['variants'] as $row) {
            $variantId = $links[$row['odoo_id']] ?? null;
            $variant = $variantId !== null ? ProductVariant::query()->find($variantId) : null;
            if ($variant !== null) {
                $changed = $this->write(ProductVariant::query()->whereKey($variant->id), $variant->stock, $row['stock']) || $changed;
            }
        }

        return $changed;
    }

    /**
     * Reads the current stock of these `product.product` ids and writes it on the paired product or variant (only on
     * products that track stock). Returns how many rows changed.
     *
     * @param  list<int>  $productIds
     * @param  CatalogContext  $context
     */
    public function refresh(array $productIds, array $context): int
    {
        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        if (! $context['stock'] || $productIds === []) {
            return 0;
        }
        $links = OdooLink::query()->where('odoo_model', OdooProductMapper::VARIANT)->whereIn('odoo_id', $productIds)->get()->keyBy('odoo_id');
        if ($links->isEmpty()) {
            return 0;
        }
        $records = $this->client->read(OdooProductMapper::VARIANT, $links->keys()->all(), ['qty_available'], OdooCatalogSync::stockContext($context));

        $changed = 0;
        foreach ($records as $record) {
            $link = $links->get((int) $record['id']);
            $units = self::units($record['qty_available'] ?? 0);
            if ($link->local_type === OdooLink::LOCAL_VARIANT) {
                $variant = ProductVariant::query()->with('product')->find($link->local_id);
                if ($variant?->product?->track_stock && $this->write(ProductVariant::query()->whereKey($variant->id), $variant->stock, $units)) {
                    $changed++;
                }

                continue;
            }
            $product = Product::query()->find($link->local_id);
            if ($product !== null && $product->track_stock && ! $product->has_variants && $this->write(Product::query()->whereKey($product->id), $product->stock, $units)) {
                $changed++;
            }
        }

        return $changed;
    }

    /** @param  Builder<Product>|Builder<ProductVariant>  $query */
    private function write($query, ?int $current, ?int $units): bool
    {
        if ($units === null || $current === $units) {
            return false;
        }
        $query->toBase()->update(['stock' => $units, 'updated_at' => now()]);

        return true;
    }
}
