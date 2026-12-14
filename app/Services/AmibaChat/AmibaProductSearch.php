<?php

namespace App\Services\AmibaChat;

use App\Connectors\AmibaChat\AmibaChatConnector;
use App\Connectors\ConnectorRegistry;
use App\Models\Connector;
use App\Models\Locale;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use App\Services\Connectors\ConnectorOperations;
use App\Support\ShopModule;
use App\Support\SiteUrl;
use App\ValueObjects\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * «Que el bot consulte los productos» (docs/operations/connectors.md#amiba-product-search): the read-only product
 * search an Amiba function calls through App\Http\Controllers\AmibaProductsController, and the panel's «Probar
 * búsqueda». Live products of the base language only (like the catalog feed), grouped by product, at most MAX_LIMIT,
 * with a readable price («Consultar precio» without one), in stock or not (never the quantity), variants, link and
 * image. Nothing about customers, orders or drafts; it writes nothing.
 *
 * Amiba renders the model's text into the URL without escaping (andromeda-api FunctionsTriggerService), so the text
 * is read from the raw query string (queryFromRaw(): everything after `q=`, `&` included) and cleaned (cleanQuery()):
 * whatever arrives is searched, cut to MAX_QUERY characters, and never ends in an error. Every refusal is a JSON body
 * whose message tells the model not to make products, prices or stock up (Amiba hands error bodies to the model and
 * lets it carry on).
 */
final class AmibaProductSearch
{
    public const MAX_QUERY = 100;

    public const DEFAULT_LIMIT = 5;

    public const MAX_LIMIT = 10;

    public const SUMMARY_MAX = 200;

    /** Variants listed per product; the rest is summarised as «y N más». */
    public const MAX_VARIANTS = 10;

    /** Answer statuses (`status` in the JSON body). */
    public const OK = 'ok';

    public const NO_RESULTS = 'no_results';

    public const SHOP_OFF = 'shop_off';

    public const SWITCH_OFF = 'products_search_off';

    public const NOT_FOUND = 'not_found';

    public const RATE_LIMITED = 'rate_limited';

    public const UNAVAILABLE = 'unavailable';

    /** state(): the connector is off (or was never activated), so no key opens the search. */
    public const CONNECTOR_OFF = 'connector_off';

    /** state(): a request with the right key gets products now. */
    public const ANSWERING = 'answering';

    /** Words of the query actually searched for. */
    private const MAX_WORDS = 8;

    /**
     * Prefiltered rows checked in PHP, newest first: the SQL prefilter is loose (a short word such as `anana` becomes
     * `%_____%`), so every row it lets through is read, in chunks of SCAN_CHUNK, up to this bound for huge catalogs.
     */
    private const SCAN_MAX = 5000;

    private const SCAN_CHUNK = 200;

    /** Words that say nothing about a product (Spanish and English), dropped before searching. */
    private const STOPWORDS = [
        'de', 'del', 'la', 'las', 'el', 'los', 'lo', 'un', 'una', 'unos', 'unas', 'y', 'o', 'en', 'con', 'sin', 'para',
        'no', 'si', 'mas', 'por', 'al', 'que', 'se', 'su', 'sus', 'mi', 'me', 'te', 'tu', 'es', 'son', 'hay', 'tienen', 'tenes', 'venden',
        'vendes', 'quiero', 'busco', 'precio', 'precios', 'cuanto', 'cuesta', 'sale', 'the', 'a', 'an', 'and', 'or', 'of',
        'for', 'with', 'in', 'to', 'do', 'you', 'have', 'sell', 'price',
    ];

    public function __construct(
        private readonly ConnectorRegistry $registry,
        private readonly ShopModule $shop,
    ) {}

    /** The connector row when $key opens the search: the connector on and its current token. */
    public function recordFor(string $key): ?Connector
    {
        if ($key === '' || ! $this->registry->has(AmibaChatConnector::KEY)) {
            return null;
        }
        $record = $this->registry->record(AmibaChatConnector::KEY);

        return $record !== null && $record->enabled && $record->matchesToken($key) ? $record : null;
    }

    /** Whether «Que el bot consulte los productos» is switched on (whatever the connector and shop state). */
    public function switchedOn(): bool
    {
        return $this->registry->has(AmibaChatConnector::KEY)
            && filter_var($this->registry->settings(AmibaChatConnector::KEY)['products_search'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** What a request with the right key would get now: ANSWERING, CONNECTOR_OFF, SWITCH_OFF or SHOP_OFF. */
    public function state(): string
    {
        return match (true) {
            ! $this->registry->has(AmibaChatConnector::KEY) || ! $this->registry->record(AmibaChatConnector::KEY)?->enabled => self::CONNECTOR_OFF,
            ! $this->switchedOn() => self::SWITCH_OFF,
            ! $this->shop->catalog() => self::SHOP_OFF,
            default => self::ANSWERING,
        };
    }

    /** Endpoint to paste in Amiba, with the function parameter as Amiba writes it (no secret in it). */
    public static function endpointTemplate(): string
    {
        return SiteUrl::origin().route('amiba.products', [], false).'?q={{parameters.'.AmibaChatConnector::FUNCTION_PARAMETER.'}}';
    }

    /** Messages in the site's base language: the model answers the site's customers. */
    public function useSiteLanguage(): void
    {
        $code = Locale::baseCode();
        if (is_dir(lang_path($code))) {
            App::setLocale($code);
        }
    }

    /**
     * The search text of a raw query string as Amiba sends it: everything after the first `q=` (an `&` or `#` the
     * model wrote is part of it), without a trailing `&limit=N` (when the URL puts the limit after the text). Empty
     * when there is no `q=`.
     */
    public static function queryFromRaw(string $rawQueryString): string
    {
        if (preg_match('/(?:^|&)q=(.*)$/s', $rawQueryString, $match) !== 1) {
            return '';
        }
        $value = preg_replace('/&limit=[^&]*$/', '', $match[1]) ?? $match[1];

        return self::cleanQuery(urldecode($value));
    }

    /**
     * Whatever arrived as text, made safe to search and to echo: valid UTF-8, no tags, control characters or unrendered
     * `{{…}}` placeholders, blanks collapsed, at most MAX_QUERY characters.
     */
    public static function cleanQuery(mixed $text): string
    {
        if (! is_string($text)) {
            return '';
        }
        $text = mb_scrub($text, 'UTF-8');
        $text = preg_replace('/\{\{.*?\}\}|<[^>]*>/su', ' ', $text) ?? '';
        $text = preg_replace('/[\p{Cc}\p{Cf}\p{Co}\p{Cn}]+/u', ' ', $text) ?? '';
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return trim(mb_substr($text, 0, self::MAX_QUERY));
    }

    /** `limit` as sent: 1 to MAX_LIMIT, DEFAULT_LIMIT for anything else. */
    public static function limitFrom(mixed $value): int
    {
        if (! is_string($value) && ! is_int($value)) {
            return self::DEFAULT_LIMIT;
        }
        $limit = filter_var($value, FILTER_VALIDATE_INT);

        return $limit === false || $limit < 1 ? self::DEFAULT_LIMIT : min($limit, self::MAX_LIMIT);
    }

    /**
     * The answer to a request already authenticated with the key: [HTTP status, JSON body].
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function answer(string $query, int $limit): array
    {
        if (! $this->switchedOn()) {
            return [403, $this->refusal(self::SWITCH_OFF)];
        }
        if (! $this->shop->catalog()) {
            return [200, ['status' => self::SHOP_OFF, 'site' => $this->siteName(), 'products' => [], 'message' => __('amiba_chat.api_shop_off')]];
        }

        return [200, $this->search($query, $limit)];
    }

    /**
     * Body of a refused request: the status, no products and what the model must do.
     *
     * @return array<string, mixed>
     */
    public function refusal(string $status): array
    {
        return ['status' => $status, 'products' => [], 'message' => __('amiba_chat.api_'.$status)];
    }

    /**
     * Products for $query (already cleaned): matching ones ranked by matched words, or the newest when it holds no
     * searchable word (then the note says they are the newest, not matches).
     *
     * @return array<string, mixed>
     */
    public function search(string $query, int $limit): array
    {
        $limit = max(1, min($limit, self::MAX_LIMIT));
        $words = $this->words($query);
        if ($words === []) {
            $products = $this->products()->with($this->relations())->latest('published_at')->latest('id')->limit($limit)->get();
            $total = $this->products()->count();
        } else {
            $ranked = $this->rank($words);
            $total = count($ranked);
            $products = $this->load(array_slice($ranked, 0, $limit));
        }

        $body = [
            'status' => $products->isEmpty() ? self::NO_RESULTS : self::OK,
            'site' => $this->siteName(),
            'query' => $query,
            'total' => $total,
            'products' => $products->map(fn (Product $product) => $this->present($product))->values()->all(),
            'more_url' => $this->moreUrl($query),
        ];

        return match (true) {
            $products->isEmpty() => $body + ['message' => __('amiba_chat.api_no_results', ['query' => $query])],
            $words === [] => $body + ['note' => __('amiba_chat.api_note_latest')],
            default => $body + ['note' => __('amiba_chat.api_note')],
        };
    }

    /**
     * «Probar búsqueda» of the panel: what the bot would get for $query now. Administrators only.
     *
     * @return array{ok: bool, status: string, count: int, total: int, names: list<string>, message: string}
     *
     * @throws AuthorizationException when the actor is not an administrator
     */
    public function test(User $actor, mixed $query): array
    {
        Gate::forUser($actor)->authorize(ConnectorOperations::ABILITY);
        $state = $this->state();
        if ($state !== self::ANSWERING) {
            return ['ok' => false, 'status' => $state, 'count' => 0, 'total' => 0, 'names' => [], 'message' => __('amiba_chat.products_state_'.$state)];
        }
        $body = $this->search(self::cleanQuery($query), self::DEFAULT_LIMIT);
        $names = array_column($body['products'], 'name');

        return [
            'ok' => true,
            'status' => $body['status'],
            'count' => count($names),
            'total' => (int) $body['total'],
            'names' => $names,
            'message' => $names === []
                ? __('amiba_chat.products_test_none', ['query' => $body['query']])
                : trans_choice('amiba_chat.products_test_found', (int) $body['total'], ['count' => (int) $body['total'], 'names' => implode(', ', $names)]),
        ];
    }

    /** Live products of the base language. */
    private function products(): Builder
    {
        return Product::query()->published()->where('locale', Locale::baseCode());
    }

    /** @return array<int|string, mixed> */
    private function relations(): array
    {
        return ['variants', 'media', 'brands', 'categories'];
    }

    /**
     * Searchable words: folded to lowercase ASCII, without stopwords, plural endings dropped (`plantas` → `planta`,
     * `flores` → `flor`), so a substring match finds both forms.
     *
     * @return list<string>
     */
    private function words(string $query): array
    {
        $words = [];
        foreach (preg_split('/[^a-z0-9]+/', self::fold($query), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (strlen($word) < 2 || in_array($word, self::STOPWORDS, true)) {
                continue;
            }
            if (strlen($word) > 4 && str_ends_with($word, 'es')) {
                $word = substr($word, 0, -2);
            } elseif (strlen($word) > 3 && str_ends_with($word, 's')) {
                $word = substr($word, 0, -1);
            }
            $words[$word] = true;
        }

        return array_slice(array_keys($words), 0, self::MAX_WORDS);
    }

    /**
     * Rows that may match any word in the title, excerpt, a variant name, a brand or a category. Vowels and `n` are
     * single-character wildcards in SQL (`jabon` → `%j_b__%`), so accents and `ñ` match on every database; rank()
     * then keeps only real matches.
     *
     * @param  list<string>  $words
     */
    private function candidates(array $words): Builder
    {
        $patterns = array_map(fn (string $word): string => '%'.strtr($word, ['a' => '_', 'e' => '_', 'i' => '_', 'o' => '_', 'u' => '_', 'n' => '_']).'%', $words);

        return $this->products()
            ->where(function (Builder $query) use ($patterns) {
                foreach ($patterns as $pattern) {
                    $query->orWhere('title', 'like', $pattern)
                        ->orWhere('excerpt', 'like', $pattern)
                        ->orWhereHas('variants', fn (Builder $variants) => $variants->where('name', 'like', $pattern))
                        ->orWhereHas('taxonomies', fn (Builder $terms) => $terms->whereIn('type', [Product::BRAND_TAXONOMY, Product::CATEGORY_TAXONOMY])->where('name', 'like', $pattern));
                }
            })
            ->with(['variants', 'brands', 'categories']);
    }

    /**
     * Ids of the candidates that really contain a word, most matched words first, then the best field (title 3,
     * variant, brand or category 2, excerpt 1), then the newest. Every candidate is checked, newest id first and in
     * chunks (only SCAN_MAX of them in a huge catalog), so an old product is not lost behind loosely matching rows.
     *
     * @param  list<string>  $words
     * @return list<int>
     */
    private function rank(array $words): array
    {
        $scored = [];
        $key = (new Product)->getQualifiedKeyName();
        $this->candidates($words)->lazyByIdDesc(self::SCAN_CHUNK, $key, 'id')->take(self::SCAN_MAX)->each(function (Product $product) use ($words, &$scored) {
            $fields = [
                3 => self::fold((string) $product->title),
                2 => self::fold($product->variants->pluck('name')->merge($product->brands->pluck('name'))->merge($product->categories->pluck('name'))->implode(' ')),
                1 => self::fold($this->plainText((string) $product->excerpt)),
            ];
            $matched = 0;
            $score = 0;
            foreach ($words as $word) {
                foreach ($fields as $weight => $text) {
                    if (str_contains($text, $word)) {
                        $matched++;
                        $score += $weight;
                        break;
                    }
                }
            }
            if ($matched > 0) {
                $scored[] = [$matched, $score, (int) $product->published_at?->getTimestamp(), (int) $product->id];
            }
        });
        usort($scored, fn (array $a, array $b): int => [$b[0], $b[1], $b[2], $b[3]] <=> [$a[0], $a[1], $a[2], $a[3]]);

        return array_column($scored, 3);
    }

    /**
     * The products of $ids, in that order, with what present() reads.
     *
     * @param  list<int>  $ids
     */
    private function load(array $ids): Collection
    {
        $products = $ids === [] ? new Collection : $this->products()->with($this->relations())->whereKey($ids)->get()->keyBy('id');

        return new Collection(array_values(array_filter(array_map(fn (int $id) => $products->get($id), $ids))));
    }

    /**
     * The public catalog, with `?q=` only when the catalog's own search (ShopController::index: the text as typed in
     * the title or excerpt) finds something: the word search here is looser, so `?q=` alone would often open an
     * empty page.
     */
    private function moreUrl(string $query): string
    {
        $url = SiteUrl::origin().'/'.$this->shop->path();
        if ($query === '') {
            return $url;
        }
        $like = '%'.addcslashes($query, '\\%_').'%';
        $found = $this->products()->where(fn (Builder $products) => $products->where('title', 'like', $like)->orWhere('excerpt', 'like', $like))->exists();

        return $found ? $url.'?q='.rawurlencode($query) : $url;
    }

    /** @return array<string, mixed> one product as the bot reads it */
    private function present(Product $product): array
    {
        $currency = (string) config('cms.shop.currency', 'PYG');
        $variants = [];
        $before = null;

        if (! $product->has_variants || $product->variants->isEmpty()) {
            [$current, $before] = $this->prices($product->price_amount, $product->compare_at_price_amount);
            $available = $this->available($product, $product->stock);
            $priceText = $current?->format() ?? __('amiba_chat.api_price_on_request');
        } else {
            $available = false;
            foreach ($product->variants as $index => $variant) {
                $variantAvailable = $this->available($product, $variant->stock);
                $available = $available || $variantAvailable;
                if ($index < self::MAX_VARIANTS) {
                    $variants[] = $this->variantText($product, $variant, $variantAvailable);
                }
            }
            if ($product->variants->count() > self::MAX_VARIANTS) {
                $variants[] = __('amiba_chat.api_more_variants', ['count' => $product->variants->count() - self::MAX_VARIANTS]);
            }
            // The «desde» price is the cheapest variant's, and so is the previous price when that variant is on sale.
            $priced = $product->variants->filter(fn (ProductVariant $variant) => $variant->price_amount !== null)
                ->sortBy(fn (ProductVariant $variant) => $variant->price_amount->amount)->values();
            $cheapest = $priced->first();
            [$current, $before] = $this->prices($cheapest?->price_amount, $cheapest?->compare_at_price_amount);
            $varies = $current !== null && ($priced->count() < $product->variants->count() || $priced->last()->price_amount->amount !== $current->amount);
            $priceText = match (true) {
                $current === null => __('amiba_chat.api_price_on_request'),
                $varies => __('amiba_chat.api_price_from', ['price' => $current->format()]),
                default => $current->format(),
            };
        }

        return [
            'name' => (string) $product->title,
            'price' => $current?->amount,
            'currency' => $current?->currency ?? $currency,
            'price_text' => $priceText,
            'before_price_text' => $before?->format(),
            'available' => $available,
            'stock_text' => $available ? __('amiba_chat.api_in_stock') : __('amiba_chat.api_out_of_stock'),
            'variants' => $variants,
            'summary' => $this->summary($product),
            'url' => $this->absolute($product->url()),
            'image' => $this->image($product),
        ];
    }

    private function variantText(Product $product, ProductVariant $variant, bool $available): string
    {
        $name = filled($variant->name) ? (string) $variant->name : (string) $product->title;
        [$price, $before] = $this->prices($variant->price_amount, $variant->compare_at_price_amount);
        $text = $name.' - '.($price?->format() ?? __('amiba_chat.api_price_on_request'));
        if ($before !== null) {
            $text = __('amiba_chat.api_variant_before', ['variant' => $text, 'price' => $before->format()]);
        }

        return $available ? $text : __('amiba_chat.api_variant_out_of_stock', ['variant' => $text]);
    }

    /**
     * What the customer pays now and, on sale, the previous price (a compare-at price above the current one).
     *
     * @return array{0: ?Money, 1: ?Money}
     */
    private function prices(?Money $price, ?Money $compareAt): array
    {
        if ($price !== null && $compareAt !== null && $compareAt->currency === $price->currency && $compareAt->amount > $price->amount) {
            return [$price, $compareAt];
        }

        return [$price, null];
    }

    /** The feed's rule (ShopProductSource): untracked or backorders allowed = available; otherwise stock above zero. */
    private function available(Product $product, ?int $stock): bool
    {
        return ! $product->track_stock || $product->allow_backorder || (int) $stock > 0;
    }

    private function summary(Product $product): string
    {
        foreach ([$product->excerpt, $product->description] as $text) {
            $plain = $this->plainText((string) $text);
            if ($plain !== '') {
                return mb_strlen($plain) > self::SUMMARY_MAX ? rtrim(mb_substr($plain, 0, self::SUMMARY_MAX - 1)).'…' : $plain;
            }
        }

        return '';
    }

    private function plainText(string $html): string
    {
        $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $plain = html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $plain) ?? $plain);
    }

    private function image(Product $product): ?string
    {
        $media = $product->featuredImage();

        return $media instanceof Media && $media->isImage() ? $this->absolute($media->url()) : null;
    }

    private function absolute(string $url): string
    {
        return preg_match('#^https?://#i', $url) === 1 ? $url : SiteUrl::origin().'/'.ltrim($url, '/');
    }

    private function siteName(): string
    {
        $name = trim((string) Setting::get('site_name'));

        return $name !== '' ? $name : (string) config('app.name');
    }

    private static function fold(string $text): string
    {
        return Str::lower(Str::ascii($text));
    }
}
