<?php

namespace App\Services\Odoo\Catalog;

use App\Models\Locale;
use App\Models\OdooLink;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Products\ProductOperations;
use App\Support\RichTextSanitizer;
use App\Support\ShopModule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * One Odoo `product.template` (with its `product.product` variants) into one site product (diseno-odoo.md §3.1–3.7).
 *
 * Pairing: the stored OdooLink; otherwise the first time a product of the site whose sku equals the Odoo internal
 * reference (`default_code`: variant = variant, single-variant template = product); otherwise a new product, created as
 * a draft unless the «publish on import» setting is on. Never by name.
 *
 * Who owns what (`product_owner`): a product the connector created keeps following Odoo in everything until someone
 * edits it on the site (its OdooLink fingerprint stops matching the stored values); a product paired by sku keeps its
 * texts, images and status (its link has no fingerprint, which is how it is told apart). Both always get Odoo's prices
 * and stock. With `odoo` («Odoo manda») every linked product follows Odoo in everything. Products of the site without a
 * link are never touched.
 *
 * Writes go through ProductOperations with OdooCatalogSync::actor() (editorial history and revisions, no person as
 * author); stock goes through OdooStockSync with the query builder, like StockLedger: it is not an editorial change.
 * A template that left the filter (archived, not for sale, unpublished in Odoo, outside the chosen category) turns the
 * product into a draft: it is never deleted, orders point at it. When the connector drafted a published product (its
 * link keeps `drafted_at`), the product is published again once the template is back in the filter (if it is still a
 * draft); a product that was already a draft when its template left stays one.
 *
 * @phpstan-import-type CatalogContext from OdooCatalogSync
 */
final class OdooProductMapper
{
    public const TEMPLATE = 'product.template';

    public const VARIANT = 'product.product';

    public const ATTRIBUTE_VALUE = 'product.template.attribute.value';

    /** Template fields the catalog asks for; the ones this Odoo does not have are dropped (fields_get). */
    public const TEMPLATE_FIELDS = ['name', 'default_code', 'description_sale', 'list_price', 'sale_ok', 'active', 'type', 'is_storable',
        'categ_id', 'is_published', 'product_variant_ids', 'write_date'];

    public const VARIANT_FIELDS = ['product_tmpl_id', 'default_code', 'barcode', 'lst_price', 'price_extra',
        'product_template_attribute_value_ids', 'qty_available', 'active', 'write_date'];

    public const OUTCOME_CREATED = 'created';

    public const OUTCOME_UPDATED = 'updated';

    public const OUTCOME_UNCHANGED = 'unchanged';

    public const OUTCOME_DRAFTED = 'drafted';

    public function __construct(
        private readonly ProductOperations $products,
        private readonly OdooStockSync $stock,
        private readonly RichTextSanitizer $sanitizer,
    ) {}

    /**
     * Applies one template. $variants are its `product.product` records (any order, archived ones included), $values
     * the attribute values by id (`name`, `attribute_id`). Returns what happened and whether the product's content
     * (texts, image) follows Odoo, which tells OdooImageImporter whether to touch its image.
     *
     * @param  array<string, mixed>  $template
     * @param  list<array<string, mixed>>  $variants
     * @param  array<int, array<string, mixed>>  $values
     * @param  CatalogContext  $context
     * @return array{outcome: string, product: Product|null, owns_content: bool, edited_on_site: bool}
     *
     * @throws OdooCatalogProblem when the template cannot be mapped (sku taken by another product, invalid values)
     */
    public function apply(array $template, array $variants, array $values, bool $inFilter, array $context): array
    {
        $templateId = (int) $template['id'];
        $link = OdooLink::query()->where('odoo_model', self::TEMPLATE)->where('odoo_id', $templateId)->first();
        $product = $link?->local_id !== null ? Product::query()->find($link->local_id) : null;
        $active = array_values(array_filter($variants, fn (array $variant) => ($variant['active'] ?? true) !== false));
        usort($active, fn (array $a, array $b) => $a['id'] <=> $b['id']);
        $nothing = ['outcome' => self::OUTCOME_UNCHANGED, 'product' => $product, 'owns_content' => false, 'edited_on_site' => false];

        // Deleted on the site on purpose: it is not brought back.
        if ($link !== null && $product === null) {
            return ['product' => null] + $nothing;
        }
        if (! $inFilter || $active === []) {
            if ($product === null) {
                return $nothing;
            }
            $this->touchLink($link, $template);
            if ($product->status === 'draft') {
                return $nothing;
            }
            $this->draft($link, $product);

            return ['outcome' => self::OUTCOME_DRAFTED, 'product' => $product->fresh()] + $nothing;
        }

        $adopted = false;
        if ($link === null) {
            $product = $this->matchBySku($template, $active);
            $adopted = $product !== null;
        }
        $desired = $this->desired($template, $active, $values, $context);

        if ($product === null) {
            $product = $this->create($desired, $context);
            $this->saveLinks($product, $template, $desired, true);

            return ['outcome' => self::OUTCOME_CREATED, 'product' => $product, 'owns_content' => true, 'edited_on_site' => false];
        }

        // A link without fingerprint is a product paired by sku: its content stays the site's (unless «Odoo manda»).
        $byConnector = ! $adopted && $link?->fingerprint !== null;
        $editedOnSite = $byConnector && $this->fingerprint($product) !== $link->fingerprint;
        $ownsContent = $context['owner'] === 'odoo' || ($byConnector && ! $editedOnSite);
        $patch = $ownsContent ? $this->contentPatch($product, $desired) : $this->pricePatch($product, $desired);
        $outcome = self::OUTCOME_UNCHANGED;
        if ($patch !== []) {
            try {
                $product = $this->products->save(OdooCatalogSync::actor(), $patch, $product, patch: true);
            } catch (ValidationException $exception) {
                throw OdooCatalogProblem::invalid($exception);
            }
            $outcome = self::OUTCOME_UPDATED;
        }
        // Back in the filter after the connector drafted it: published again if it is still a draft.
        if ($link?->drafted_at !== null && $product->status === 'draft') {
            $product = $this->products->publish(OdooCatalogSync::actor(), $product);
            $outcome = self::OUTCOME_UPDATED;
        }
        // Edited on the site (keep_manual): the old fingerprint stays, so it keeps counting as edited.
        $this->saveLinks($product, $template, $desired, $byConnector ? ($ownsContent ? true : $link->fingerprint) : null);
        if ($ownsContent && $desired['has_variants'] && $desired['track_stock']) {
            $this->emptyUnpaired($product);
        }
        if ($this->stock->apply($product->fresh(), $desired, $context)) {
            $outcome = $outcome === self::OUTCOME_UNCHANGED ? self::OUTCOME_UPDATED : $outcome;
        }

        return ['outcome' => $outcome, 'product' => $product->fresh(), 'owns_content' => $ownsContent, 'edited_on_site' => $editedOnSite && $context['owner'] !== 'odoo'];
    }

    /**
     * The template left the catalog (or Odoo): the product becomes a draft. A published one is marked on its link
     * (`drafted_at`) so it is published again when the template comes back.
     */
    public function draft(OdooLink $link, Product $product): void
    {
        $wasPublished = $product->status === 'published';
        $this->products->unpublish(OdooCatalogSync::actor(), $product);
        if ($wasPublished) {
            $link->forceFill(['drafted_at' => now()])->save();
        }
    }

    /**
     * Hash of the values of a product that the connector writes as content (not prices, stock or status): stored in
     * the OdooLink after each write, so a later difference means someone edited it on the site.
     */
    public function fingerprint(Product $product): string
    {
        $product->unsetRelation('variants');
        $variants = $product->variants->map(fn (ProductVariant $variant) => [$variant->sku, $variant->name, $variant->attributes_json])->all();

        return hash('sha256', json_encode([
            $product->title, $product->excerpt, $product->description, $product->sku, (bool) $product->has_variants,
            $product->featuredImage()?->id, $variants,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * What Odoo says this product is. Variant rows carry the `product.product` id in `odoo_id`; a single-variant
     * template carries the id of its active variant in `variant_odoo_id`.
     *
     * @param  array<string, mixed>  $template
     * @param  list<array<string, mixed>>  $active
     * @param  array<int, array<string, mixed>>  $values
     * @param  CatalogContext  $context
     * @return array{title: string, excerpt: string|null, description: string|null, sku: string|null, has_variants: bool, track_stock: bool, price_amount: int, stock: int|null, variant_odoo_id: int|null, variants: list<array{odoo_id: int, sku: string|null, name: string, attributes_json: array<string, string>|null, price_amount: int, stock: int|null}>}
     */
    public function desired(array $template, array $active, array $values, array $context): array
    {
        $text = trim(str_replace("\r\n", "\n", (string) ($template['description_sale'] ?: '')));
        $tracks = $context['stock'] && $this->storable($template);
        $hasVariants = count($active) > 1;
        $rows = [];
        foreach ($active as $variant) {
            $names = [];
            foreach ((array) ($variant['product_template_attribute_value_ids'] ?: []) as $valueId) {
                $value = $values[$valueId] ?? null;
                if ($value !== null) {
                    $names[is_array($value['attribute_id'] ?? null) ? (string) $value['attribute_id'][1] : (string) $valueId] = (string) $value['name'];
                }
            }
            $rows[] = [
                'odoo_id' => (int) $variant['id'],
                'sku' => $this->code($variant['default_code'] ?? null),
                'name' => Str::limit($names === [] ? (string) $template['name'] : implode(' / ', $names), 250, ''),
                'attributes_json' => $names === [] ? null : $names,
                'price_amount' => $this->price($template, $variant, $context),
                'stock' => $tracks ? OdooStockSync::units($variant['qty_available'] ?? 0) : null,
            ];
        }
        $sku = $hasVariants ? $this->code($template['default_code'] ?? null) : ($rows[0]['sku'] ?? $this->code($template['default_code'] ?? null));
        if ($hasVariants && $sku !== null && in_array($sku, array_column($rows, 'sku'), true)) {
            $sku = null;
        }

        return [
            'title' => Str::limit(trim((string) $template['name']), 250, ''),
            'excerpt' => $text === '' ? null : Str::limit(preg_replace('/\s+/u', ' ', $text), 497),
            'description' => $text === '' ? null : $this->sanitizer->sanitize('<p>'.nl2br(e($text), false).'</p>'),
            'sku' => $sku,
            'has_variants' => $hasVariants,
            'track_stock' => $tracks,
            'price_amount' => $hasVariants ? min(array_column($rows, 'price_amount')) : $rows[0]['price_amount'],
            'stock' => $hasVariants || ! $tracks ? null : $rows[0]['stock'],
            'variant_odoo_id' => $hasVariants ? null : $rows[0]['odoo_id'],
            'variants' => $hasVariants ? $rows : [],
        ];
    }

    /**
     * Price of one variant in whole units of the shop currency: a fixed price of the chosen pricelist (variant first,
     * then template) or the sales price (`lst_price` = template `list_price` + the variant's `price_extra`).
     *
     * @param  array<string, mixed>  $template
     * @param  array<string, mixed>  $variant
     * @param  CatalogContext  $context
     */
    private function price(array $template, array $variant, array $context): int
    {
        $fixed = $context['fixed_prices']['variant'][(int) $variant['id']] ?? $context['fixed_prices']['template'][(int) $template['id']] ?? null;
        $amount = $fixed ?? ($variant['lst_price'] ?? null) ?? ((float) ($template['list_price'] ?? 0) + (float) ($variant['price_extra'] ?? 0));

        return max(0, (int) round((float) $amount));
    }

    /** Odoo ≥ 18 has `is_storable`; before, storable products have `type` = product. */
    private function storable(array $template): bool
    {
        return array_key_exists('is_storable', $template) ? $template['is_storable'] === true : ($template['type'] ?? null) === 'product';
    }

    private function code(mixed $value): ?string
    {
        $code = is_string($value) ? trim($value) : '';

        return $code === '' ? null : Str::limit($code, 100, '');
    }

    /**
     * A site product with the Odoo internal reference as sku, not linked to another template yet.
     *
     * @param  array<string, mixed>  $template
     * @param  list<array<string, mixed>>  $active
     */
    private function matchBySku(array $template, array $active): ?Product
    {
        $codes = array_values(array_filter(array_map(fn (array $variant) => $this->code($variant['default_code'] ?? null), $active)));
        $product = null;
        if (count($active) === 1) {
            $own = array_values(array_filter([$codes[0] ?? null, $this->code($template['default_code'] ?? null)]));
            $product = $own === [] ? null : Product::query()->where('locale', Locale::baseCode())->whereIn('sku', $own)->orderBy('id')->first();
        }
        if ($product === null && $codes !== []) {
            $productId = ProductVariant::query()->whereIn('sku', $codes)->orderBy('id')->value('product_id');
            $product = $productId !== null ? Product::query()->find($productId) : null;
        }
        if ($product === null) {
            return null;
        }
        $taken = OdooLink::query()->where('odoo_model', self::TEMPLATE)->where('local_type', OdooLink::LOCAL_PRODUCT)->where('local_id', $product->id)->exists();
        if ($taken) {
            throw OdooCatalogProblem::skuTaken((string) ($codes[0] ?? $template['default_code']));
        }

        return $product;
    }

    /**
     * @param  array<string, mixed>  $desired
     * @param  CatalogContext  $context
     */
    private function create(array $desired, array $context): Product
    {
        $input = [
            'title' => $desired['title'],
            'slug' => $this->slug($desired['title']),
            'status' => $context['publish'] ? 'published' : 'draft',
            'excerpt' => $desired['excerpt'],
            'description' => $desired['description'],
            'sku' => $desired['sku'],
            'price_amount' => $desired['price_amount'],
            'has_variants' => $desired['has_variants'],
            'track_stock' => $desired['track_stock'],
            'stock' => $desired['stock'],
            'variants' => array_map(fn (array $row) => ['id' => null] + array_diff_key($row, ['odoo_id' => true]), $desired['variants']),
        ];
        if (! $desired['has_variants']) {
            unset($input['variants']);
        }
        try {
            return $this->products->save(OdooCatalogSync::actor(), $input);
        } catch (ValidationException $exception) {
            throw OdooCatalogProblem::invalid($exception);
        }
    }

    /**
     * Content and prices, only with the keys that differ from the stored product.
     *
     * @param  array<string, mixed>  $desired
     * @return array<string, mixed>
     */
    private function contentPatch(Product $product, array $desired): array
    {
        $patch = [];
        foreach (['title', 'excerpt', 'description', 'sku'] as $key) {
            if ($product->{$key} !== $desired[$key]) {
                $patch[$key] = $desired[$key];
            }
        }
        if ((bool) $product->has_variants !== $desired['has_variants']) {
            $patch['has_variants'] = $desired['has_variants'];
        }
        if ((bool) $product->track_stock !== $desired['track_stock']) {
            $patch['track_stock'] = $desired['track_stock'];
            if (! $desired['has_variants']) {
                $patch['stock'] = $desired['stock'] ?? $product->stock;
            }
        }
        $patch += $this->priceOf($product, $desired['price_amount'], $product->price_amount?->amount, $product->compare_at_price_amount?->amount);

        if ($desired['has_variants']) {
            $links = $this->variantLinks($product);
            $existing = $product->variants()->get()->keyBy('id');
            $rows = [];
            $kept = [];
            foreach ($desired['variants'] as $row) {
                $current = isset($links[$row['odoo_id']]) ? $existing->get($links[$row['odoo_id']]) : null;
                $current ??= $row['sku'] !== null ? $existing->first(fn (ProductVariant $variant) => $variant->sku === $row['sku'] && ! in_array($variant->id, $kept, true)) : null;
                if ($current !== null) {
                    $kept[] = $current->id;
                }
                $rows[] = $this->variantRow($current, $row, $desired['track_stock']);
            }
            // Variants gone from Odoo: removed, unless a cart holds them (they stay with no stock).
            foreach ($existing as $variant) {
                if (! in_array($variant->id, $kept, true) && DB::table('cart_items')->where('variant_id', $variant->id)->exists()) {
                    $rows[] = $this->variantRow($variant, null, $desired['track_stock']);
                }
            }
            if ($this->rowsDiffer($existing->values()->all(), $rows) || array_key_exists('has_variants', $patch) || array_key_exists('track_stock', $patch)) {
                $patch['variants'] = $rows;
            }
        }

        return $patch;
    }

    /**
     * Prices only, for products whose content belongs to the site: the product price, and the variants of the site
     * paired with an Odoo variant (by link or sku). The list of variants itself is not changed.
     *
     * @param  array<string, mixed>  $desired
     * @return array<string, mixed>
     */
    private function pricePatch(Product $product, array $desired): array
    {
        if (! $product->has_variants) {
            return $this->priceOf($product, $desired['price_amount'], $product->price_amount?->amount, $product->compare_at_price_amount?->amount);
        }
        $links = $this->variantLinks($product);
        $bySku = collect($desired['variants'])->filter(fn (array $row) => $row['sku'] !== null)->keyBy('sku');
        $byOdoo = collect($desired['variants'])->keyBy('odoo_id');
        $existing = $product->variants()->get();
        $rows = [];
        foreach ($existing as $variant) {
            $odooId = array_search($variant->id, $links, true);
            $match = ($odooId !== false ? $byOdoo->get($odooId) : null) ?? ($variant->sku !== null ? $bySku->get($variant->sku) : null);
            $rows[] = $this->variantRow($variant, $match === null ? null : ['price_amount' => $match['price_amount']], (bool) $product->track_stock);
        }

        return $this->rowsDiffer($existing->all(), $rows) ? ['variants' => $rows] : [];
    }

    /**
     * `price_amount` when it changed; a compare-at price that would no longer be above it is cleared (it would not
     * be a discount any more and the product could not be saved).
     *
     * @return array<string, int|null>
     */
    private function priceOf(Product $product, int $price, ?int $current, ?int $compareAt): array
    {
        if ($current === $price) {
            return [];
        }

        return ['price_amount' => $price] + ($compareAt !== null && $compareAt <= $price ? ['compare_at_price_amount' => null] : []);
    }

    /**
     * A variant row for ProductOperations: the stored values, overwritten by Odoo's when $odoo is given. The stock of
     * an existing variant is left as stored (OdooStockSync writes it), a new one starts with Odoo's.
     *
     * @param  array<string, mixed>|null  $odoo
     * @return array<string, mixed>
     */
    private function variantRow(?ProductVariant $current, ?array $odoo, bool $tracks): array
    {
        $price = $odoo['price_amount'] ?? $current?->price_amount?->amount;
        $compareAt = $current?->compare_at_price_amount?->amount;

        return [
            'id' => $current?->id,
            'sku' => $odoo !== null && array_key_exists('sku', $odoo) ? $odoo['sku'] : $current?->sku,
            'name' => $odoo['name'] ?? $current?->name,
            'attributes_json' => $odoo !== null && array_key_exists('attributes_json', $odoo) ? $odoo['attributes_json'] : $current?->attributes_json,
            'price_amount' => $price,
            'compare_at_price_amount' => $compareAt !== null && $price !== null && $compareAt <= $price ? null : $compareAt,
            'stock' => $current !== null ? ($current->stock ?? ($tracks ? 0 : null)) : ($odoo['stock'] ?? ($tracks ? 0 : null)),
            'weight_grams' => $current?->weight_grams,
        ];
    }

    /**
     * @param  list<ProductVariant>  $existing
     * @param  list<array<string, mixed>>  $rows
     */
    private function rowsDiffer(array $existing, array $rows): bool
    {
        $stored = array_map(fn (ProductVariant $variant) => $this->comparable($this->variantRow($variant, null, false)), $existing);
        $wanted = array_map(fn (array $row) => $this->comparable($row), $rows);

        return $stored !== $wanted;
    }

    /** @return list<mixed> */
    private function comparable(array $row): array
    {
        return [$row['id'], $row['sku'], $row['name'], json_encode($row['attributes_json'], JSON_UNESCAPED_UNICODE), $row['price_amount'], $row['compare_at_price_amount']];
    }

    /**
     * Odoo `product.product` id => site variant id of $product.
     *
     * @return array<int, int>
     */
    private function variantLinks(Product $product): array
    {
        $variantIds = $product->variants()->pluck('id')->all();
        if ($variantIds === []) {
            return [];
        }

        return OdooLink::query()->where('odoo_model', self::VARIANT)->where('local_type', OdooLink::LOCAL_VARIANT)->whereIn('local_id', $variantIds)
            ->pluck('local_id', 'odoo_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Stores the template link and one link per `product.product`: with the variant of the site, or with the product
     * itself when it has no variants (orders send `product.product` ids). $fingerprint: true stores the current one,
     * a string keeps that one, null leaves the link without (a product paired by sku: its content is the site's).
     *
     * @param  array<string, mixed>  $template
     * @param  array<string, mixed>  $desired
     */
    private function saveLinks(Product $product, array $template, array $desired, bool|string|null $fingerprint): void
    {
        $product = $product->fresh();
        OdooLink::query()->updateOrCreate(
            ['odoo_model' => self::TEMPLATE, 'odoo_id' => (int) $template['id']],
            [
                'local_type' => OdooLink::LOCAL_PRODUCT,
                'local_id' => $product->id,
                'odoo_write_date' => $template['write_date'] ?? null,
                'fingerprint' => $fingerprint === true ? $this->fingerprint($product) : (is_string($fingerprint) ? $fingerprint : null),
                'missing_at' => null,
                'drafted_at' => null,
            ],
        );

        $pairs = [];
        if (! $product->has_variants) {
            // The active variant: `product_variant_ids` also lists archived ones (read with active_test false).
            $single = (int) ($desired['variant_odoo_id'] ?? $desired['variants'][0]['odoo_id'] ?? 0);
            if ($single > 0) {
                $pairs[$single] = [OdooLink::LOCAL_PRODUCT, $product->id];
            }
        } else {
            $variants = $product->variants()->get();
            $links = $this->variantLinks($product);
            foreach ($desired['variants'] as $row) {
                $match = $links[$row['odoo_id']] ?? null;
                $variant = $match !== null ? $variants->firstWhere('id', $match) : null;
                $variant ??= $row['sku'] !== null ? $variants->firstWhere('sku', $row['sku']) : null;
                $variant ??= $variants->first(fn (ProductVariant $candidate) => $candidate->name === $row['name'] && ! in_array([OdooLink::LOCAL_VARIANT, $candidate->id], $pairs, true));
                if ($variant !== null) {
                    $pairs[$row['odoo_id']] = [OdooLink::LOCAL_VARIANT, $variant->id];
                }
            }
        }

        $templateVariantIds = array_map('intval', array_merge((array) ($template['product_variant_ids'] ?: []), array_column($desired['variants'], 'odoo_id')));
        OdooLink::query()->where('odoo_model', self::VARIANT)->whereIn('odoo_id', $templateVariantIds)->whereNotIn('odoo_id', array_keys($pairs))->delete();
        foreach ($pairs as $odooId => [$type, $localId]) {
            OdooLink::query()->where('odoo_model', self::VARIANT)->where('local_type', $type)->where('local_id', $localId)->where('odoo_id', '!=', $odooId)->delete();
            OdooLink::query()->updateOrCreate(['odoo_model' => self::VARIANT, 'odoo_id' => $odooId], ['local_type' => $type, 'local_id' => $localId, 'missing_at' => null]);
        }
    }

    /** Variants kept only because a cart holds them (gone from Odoo): nothing left to sell. */
    private function emptyUnpaired(Product $product): void
    {
        $paired = OdooLink::query()->select('local_id')->where('odoo_model', self::VARIANT)->where('local_type', OdooLink::LOCAL_VARIANT);
        ProductVariant::query()->where('product_id', $product->id)->whereNotIn('id', $paired)->where('stock', '!=', 0)
            ->toBase()->update(['stock' => 0, 'updated_at' => now()]);
    }

    /** @param  array<string, mixed>  $template */
    private function touchLink(OdooLink $link, array $template): void
    {
        $link->forceFill(['odoo_write_date' => $template['write_date'] ?? $link->odoo_write_date, 'missing_at' => null])->save();
    }

    /** A free slug for a new product of the base language. */
    private function slug(string $title): string
    {
        $base = Str::limit(Str::slug($title), 200, '') ?: 'producto';
        $reserved = array_merge(Locale::catalogCodes(), ShopModule::RESERVED_SLUGS);
        $slug = $base;
        for ($suffix = 2; in_array($slug, $reserved, true) || Product::query()->where('locale', Locale::baseCode())->where('slug', $slug)->exists(); $suffix++) {
            $slug = $base.'-'.$suffix;
        }

        return $slug;
    }
}
