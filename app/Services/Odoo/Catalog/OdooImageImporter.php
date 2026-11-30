<?php

namespace App\Services\Odoo\Catalog;

use App\Contracts\Connectors\OdooClient;
use App\Models\OdooLink;
use App\Models\Product;
use App\Services\Media\MediaOperations;
use App\Services\Products\ProductOperations;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Main image of the products the catalog brings (diseno-odoo.md §3.4): the template's `image_1920` (base64) becomes a
 * file of the media library through MediaOperations (the same pipeline as an upload: WebP, sizes) and the product's
 * featured image. Images are heavy, so they are read apart from the product data, `image_batch_size` templates per call,
 * and only when they changed: the sha256 of the base64 Odoo sent last time is kept in the template's OdooLink
 * (`image_hash`). Larger than `cms.odoo.image_max_bytes` or not an image the library accepts: skipped with a warning.
 * Only for products whose content follows Odoo (OdooProductMapper): a product paired by sku or edited on the site
 * keeps its image. An image removed in Odoo is left on the site. Variant images are out of v1.
 */
final class OdooImageImporter
{
    /** Image types Odoo stores in `image_1920` and their extension. */
    private const TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    public function __construct(
        private readonly OdooClient $client,
        private readonly MediaOperations $media,
        private readonly ProductOperations $products,
        private readonly OdooProductMapper $mapper,
    ) {}

    /**
     * @param  array<int, Product>  $products  template id => product whose content follows Odoo
     * @return array{imported: int, problems: list<array{odoo_id: int, problem: OdooCatalogProblem}>}
     */
    public function import(array $products): array
    {
        $result = ['imported' => 0, 'problems' => []];
        $size = max(1, (int) config('cms.odoo.image_batch_size', 5));
        foreach (array_chunk(array_keys($products), $size) as $ids) {
            foreach ($this->client->read(OdooProductMapper::TEMPLATE, $ids, ['image_1920']) as $record) {
                $templateId = (int) $record['id'];
                try {
                    if ($this->importOne($templateId, $products[$templateId], $record['image_1920'] ?? false)) {
                        $result['imported']++;
                    }
                } catch (OdooCatalogProblem $problem) {
                    $result['problems'][] = ['odoo_id' => $templateId, 'problem' => $problem];
                }
            }
        }

        return $result;
    }

    private function importOne(int $templateId, Product $product, mixed $base64): bool
    {
        if (! is_string($base64) || $base64 === '') {
            return false;
        }
        $link = OdooLink::query()->where('odoo_model', OdooProductMapper::TEMPLATE)->where('odoo_id', $templateId)->first();
        $hash = hash('sha256', $base64);
        if ($link === null || $link->image_hash === $hash) {
            return false;
        }
        $limit = (int) config('cms.odoo.image_max_bytes', 5 * 1024 * 1024);
        if ((int) floor(strlen($base64) * 3 / 4) > $limit + 2) {
            throw new OdooCatalogProblem('image_too_large', ['max' => (int) round($limit / 1048576)]);
        }
        $binary = base64_decode($base64, true);
        $mime = $binary === false ? null : (new \finfo(FILEINFO_MIME_TYPE))->buffer($binary);
        if ($binary === false || ! isset(self::TYPES[$mime])) {
            throw new OdooCatalogProblem('image_type');
        }

        $path = tempnam(sys_get_temp_dir(), 'odoo-image-');
        try {
            file_put_contents($path, $binary);
            $file = new UploadedFile($path, 'odoo-'.$templateId.'.'.self::TYPES[$mime], $mime, null, true);
            $actor = OdooCatalogSync::actor();
            $media = $this->media->upload($actor, ['file' => $file, 'title' => $product->title, 'alt' => $product->title])[0];
            $product = $this->products->save($actor, ['featured_image' => $media->id], $product, patch: true);
        } catch (ValidationException $exception) {
            throw OdooCatalogProblem::invalid($exception);
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        // The product stays «following Odoo»: its fingerprint includes the new image.
        $link->forceFill(['image_hash' => $hash, 'fingerprint' => $link->fingerprint !== null ? $this->mapper->fingerprint($product->fresh()) : null])->save();

        return true;
    }
}
