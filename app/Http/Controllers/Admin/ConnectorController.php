<?php

namespace App\Http\Controllers\Admin;

use App\Connectors\AmibaChat\AmibaChatConnector;
use App\Connectors\Bancard\BancardConnector;
use App\Connectors\ConnectorCategory;
use App\Connectors\ConnectorRegistry;
use App\Connectors\ConnectorStatus;
use App\Connectors\FeedResult;
use App\Connectors\Meta\Connect\MetaConnectionStore;
use App\Connectors\Meta\MetaCatalogConnector;
use App\Connectors\MetaPixel\MetaPixelConnector;
use App\Connectors\Odoo\OdooConnector;
use App\Contracts\Connectors\Connector as ConnectorContract;
use App\Contracts\Connectors\FeedConnector;
use App\Exceptions\RevisionConflict;
use App\Http\Controllers\Controller;
use App\Models\Connector;
use App\Services\AmibaChat\AmibaChat;
use App\Services\AmibaChat\AmibaChatOperations;
use App\Services\AmibaChat\AmibaChatTestResult;
use App\Services\AmibaChat\AmibaProductSearch;
use App\Services\Connectors\ConnectorOperations;
use App\Services\Marketing\MetaPixel;
use App\Services\Marketing\MetaPixelOperations;
use App\Support\AdminCapabilities;
use App\Support\ShopModule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Admin > Connectors (PLAN.md §4.1–4.4): the card grid and the detail of one connector. Thin over
 * ConnectorRegistry (read side) and ConnectorOperations (every write, shared with MCP). Routes live in
 * routes/connectors-admin.php under `role:admin`; the screen is operational, so Full and Essential render it alike.
 */
class ConnectorController extends Controller
{
    /** Items shown in the preview table and in "View XML" (PLAN.md §4.4). */
    public const PREVIEW_LIMIT = 20;

    /**
     * Official Meta help pages of the Commerce Manager guide (PLAN.md §4.6). A connector class may override any of
     * them with a public constant of the same name (MetaCatalogConnector keeps Meta's URLs, §4.4).
     */
    public const META_GUIDE_LINKS = [
        'COMMERCE_MANAGER_URL' => 'https://business.facebook.com/commerce_manager',
        'HELP_SCHEDULED_FEEDS_URL' => 'https://developers.facebook.com/documentation/ads-commerce/catalog/guides/scheduled-feeds/',
        'HELP_TROUBLESHOOT_URL' => 'https://business.facebook.com/business/help/2041876302542944',
    ];

    public function __construct(
        private readonly ConnectorRegistry $registry,
        private readonly ConnectorOperations $operations,
    ) {}

    /**
     * The grid, one group per ConnectorCategory (in the order of its cases) with the cards of that category; empty
     * groups are left out.
     */
    public function index(): View
    {
        $groups = [];
        foreach (ConnectorCategory::cases() as $category) {
            $groups[$category->value] = ['category' => $category, 'cards' => []];
        }
        foreach ($this->registry->all() as $key => $connector) {
            $groups[$connector->category()->value]['cards'][] = $this->card($key, $connector);
        }

        return view('admin.connectors.index', ['groups' => array_values(array_filter($groups, fn (array $group): bool => $group['cards'] !== []))]);
    }

    /**
     * The detail of a feed connector. Bancard publishes no feed: its keys, environment and switch live in Admin >
     * Payments and shipping, so its detail sends there (or back to the grid, whose card offers to turn the catalog on,
     * while that screen is not available).
     */
    public function show(string $connector): View|RedirectResponse
    {
        $definition = $this->registry->get($connector);
        if ($definition instanceof BancardConnector) {
            return app(ShopModule::class)->catalog()
                ? redirect()->route('admin.shop-payments.edit')->withFragment('bancard')
                : redirect()->route('admin.connectors.index');
        }
        if ($definition instanceof MetaPixelConnector) {
            return $this->showMetaPixel($connector, $definition);
        }
        if ($definition instanceof AmibaChatConnector) {
            return $this->showAmibaChat($connector, $definition);
        }
        if ($definition instanceof OdooConnector) {
            return app(OdooConnectorController::class)->show($this->card($connector, $definition));
        }
        $card = $this->card($connector, $definition, withPreview: true);
        $record = $card['record'];
        $feedUrl = $record?->feedUrl();

        return view('admin.connectors.show', $card + [
            'feedUrl' => $feedUrl,
            'tokenUnreadable' => $record?->token_hash !== null && $feedUrl === null,
            'fields' => $this->fields($definition),
            'settings' => $this->registry->settings($connector),
            'revision' => $this->operations->revision($record ?? new Connector(['key' => $connector, 'enabled' => false])),
            'currency' => (string) config('cms.shop.currency', 'PYG'),
            'xml' => $card['preview'] !== null && $definition instanceof FeedConnector ? $this->sampleDocument($definition, $card['preview'], $this->registry->settings($connector)) : null,
            'guideLinks' => $this->guideLinks($definition),
        ]);
    }

    public function activate(Request $request, string $connector): RedirectResponse
    {
        $this->operations->activate($request->user(), $connector);

        return redirect()->route('admin.connectors.show', ['connector' => $connector])->with('success', __('connectors.activated'));
    }

    public function deactivate(Request $request, string $connector): RedirectResponse
    {
        $this->operations->deactivate($request->user(), $connector);

        return redirect()->route('admin.connectors.show', ['connector' => $connector])->with('success', __('connectors.deactivated'));
    }

    public function updateSettings(Request $request, string $connector): RedirectResponse
    {
        $definition = $this->registry->get($connector);
        $settings = $request->only(array_keys($definition->defaults()));
        $revision = $request->filled('expected_revision') ? (string) $request->input('expected_revision') : null;

        try {
            $this->operations->updateSettings($request->user(), $connector, $settings, $revision);
        } catch (RevisionConflict) {
            return back()->withInput()->withErrors(['expected_revision' => __('connectors.revision_conflict')]);
        }

        return redirect()->route('admin.connectors.show', ['connector' => $connector])->with('success', __('connectors.settings_saved'));
    }

    public function rotateToken(Request $request, string $connector): RedirectResponse
    {
        $this->operations->rotateToken($request->user(), $connector);

        $message = match (true) {
            $connector === AmibaChatConnector::KEY => 'amiba_chat.products_key_rotated',
            self::metaKeepsFeedUrl($connector) => 'connectors.token_rotated_connected',
            default => 'connectors.token_rotated',
        };

        return redirect()->route('admin.connectors.show', ['connector' => $connector])->with('success', __($message));
    }

    /**
     * True when Ruweb itself hands the feed URL to Meta («Conectar con Facebook», working connection): regenerating
     * it updates the Meta feed on its own (ConnectorOperations::rotateToken → MetaCatalogSync::refreshFeedUrl), so
     * the panel must not ask to paste anything.
     */
    private static function metaKeepsFeedUrl(string $key): bool
    {
        if ($key !== MetaCatalogConnector::KEY) {
            return false;
        }
        $connection = app(MetaConnectionStore::class)->get();

        return $connection->isConnected() && ! $connection->needsReconnect();
    }

    /**
     * Meta Pixel settings form: pixel ID and test events code (ConnectorOperations::updateSettings(), the path MCP
     * uses too) and, when typed, a new Conversions API access token (MetaPixelOperations, encrypted). An empty token
     * field keeps the saved one; `forget_access_token` removes it.
     */
    public function updateMetaPixel(Request $request, string $connector, MetaPixelOperations $pixelOperations): RedirectResponse
    {
        $this->metaPixel($connector);
        $settings = ['pixel_id' => trim((string) $request->input('pixel_id')), 'test_event_code' => trim((string) $request->input('test_event_code'))];
        $revision = $request->filled('expected_revision') ? (string) $request->input('expected_revision') : null;
        $token = trim((string) $request->input('access_token'));

        try {
            DB::transaction(function () use ($request, $connector, $settings, $revision, $token, $pixelOperations) {
                $this->operations->updateSettings($request->user(), $connector, $settings, $revision);
                if ($token !== '') {
                    $pixelOperations->saveAccessToken($request->user(), $token);
                } elseif ($request->boolean('forget_access_token')) {
                    $pixelOperations->forgetAccessToken($request->user());
                }
            });
        } catch (RevisionConflict) {
            return back()->withInput($request->except('access_token'))->withErrors(['expected_revision' => __('connectors.revision_conflict')]);
        } catch (ValidationException $exception) {
            return back()->withInput($request->except('access_token'))->withErrors($exception->errors());
        }

        return redirect()->route('admin.connectors.show', ['connector' => $connector])->with('success', __('meta_pixel.saved'));
    }

    /** "Send test event": a PageView with the test events code, now, and what Meta answered. */
    public function sendMetaPixelTest(Request $request, string $connector, MetaPixelOperations $pixelOperations): RedirectResponse
    {
        $this->metaPixel($connector);
        try {
            $result = $pixelOperations->sendTestEvent($request->user(), $request->userAgent(), $request->ip());
        } catch (ValidationException $exception) {
            return back()->withErrors(['test_event' => $exception->validator->errors()->first()]);
        }
        $redirect = redirect()->route('admin.connectors.show', ['connector' => $connector]);

        return $result->ok
            ? $redirect->with('success', __('meta_pixel.test_sent', ['count' => (int) $result->eventsReceived]))
            : $redirect->withErrors(['test_event' => __('meta_pixel.test_failed', ['message' => $result->message === 'connection' ? __('meta_pixel.test_connection') : (string) $result->message])]);
    }

    /**
     * The Meta Pixel detail: status card, settings form (the access token only as "saved, ends in …"), test event
     * and the events the site sends.
     */
    private function showMetaPixel(string $connector, MetaPixelConnector $definition): View
    {
        $card = $this->card($connector, $definition);
        $record = $card['record'];
        $pixel = app(MetaPixel::class);
        $token = $pixel->accessToken();

        return view('admin.connectors.meta-pixel', $card + [
            'settings' => $this->registry->settings($connector),
            'revision' => $this->operations->revision($record ?? new Connector(['key' => $connector, 'enabled' => false])),
            'tokenSuffix' => $token === null ? null : substr($token, -4),
            'tokenUnusable' => (bool) $record?->secretsUnusable(),
            'events' => MetaPixelConnector::EVENTS,
            'shopOn' => app(ShopModule::class)->catalog(),
            'links' => [
                'events_manager' => MetaPixelConnector::EVENTS_MANAGER_URL,
                'access_token' => MetaPixelConnector::HELP_ACCESS_TOKEN_URL,
                'test_events' => MetaPixelConnector::HELP_TEST_EVENTS_URL,
                'deduplication' => MetaPixelConnector::HELP_DEDUPLICATION_URL,
            ],
        ]);
    }

    /** 404 unless $connector is the Meta Pixel. */
    private function metaPixel(string $connector): MetaPixelConnector
    {
        $definition = $this->registry->get($connector);
        abort_unless($definition instanceof MetaPixelConnector, 404);

        return $definition;
    }

    /**
     * Amiba chatbot settings form: the widget code (the handle alone or the whole snippet pasted from Amiba) and
     * "hide on the checkout", through ConnectorOperations::updateSettings() (the path MCP uses too).
     */
    public function updateAmibaChat(Request $request, string $connector): RedirectResponse
    {
        $this->amibaChat($connector);
        $settings = ['handle' => (string) $request->input('handle', ''), 'hide_on_checkout' => $request->boolean('hide_on_checkout')];
        $revision = $request->filled('expected_revision') ? (string) $request->input('expected_revision') : null;

        try {
            $this->operations->updateSettings($request->user(), $connector, $settings, $revision);
        } catch (RevisionConflict) {
            return back()->withInput()->withErrors(['expected_revision' => __('connectors.revision_conflict')]);
        }

        return redirect()->route('admin.connectors.show', ['connector' => $connector])->with('success', __('amiba_chat.saved'));
    }

    /** "Test": asks Amiba for the saved widget and explains the answer (found, not found, this site not allowed). */
    public function testAmibaChat(Request $request, string $connector, AmibaChatOperations $chatOperations): RedirectResponse
    {
        $this->amibaChat($connector);
        try {
            $result = $chatOperations->test($request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors(['test' => $exception->validator->errors()->first()]);
        }
        $redirect = redirect()->route('admin.connectors.show', ['connector' => $connector])->with('amiba_chat_test', [
            'outcome' => $result->outcome,
            'ok' => $result->ok(),
            'message' => $result->message(),
            'origin' => $result->origin,
        ]);

        return $result->outcome === AmibaChatTestResult::ORIGIN_NOT_ALLOWED ? $redirect->with('amiba_chat_add_origin', $result->origin) : $redirect;
    }

    /**
     * «Que el bot consulte los productos»: switches the product search for Amiba's function on or off through
     * ConnectorOperations::updateSettings() (MCP: `connectors_update` with `products_search`). Widget settings are kept.
     */
    public function updateAmibaProducts(Request $request, string $connector): RedirectResponse
    {
        $this->amibaChat($connector);
        $revision = $request->filled('expected_revision') ? (string) $request->input('expected_revision') : null;

        try {
            $this->operations->updateSettings($request->user(), $connector, ['products_search' => $request->boolean('products_search')], $revision);
        } catch (RevisionConflict) {
            return back()->withErrors(['expected_revision' => __('connectors.revision_conflict')]);
        }

        return redirect()->route('admin.connectors.show', ['connector' => $connector])->with('success', __('amiba_chat.products_saved'));
    }

    /**
     * «Mostrar clave»: the key Amiba sends in X-Ruweb-Key, handed out on request (POST, the panel's JSON fetch) and never
     * written into the page, with `no-store`. Each reveal is logged. MCP never returns it.
     */
    public function amibaProductsKey(Request $request, string $connector): JsonResponse
    {
        $this->amibaChat($connector);
        Gate::forUser($request->user())->authorize(ConnectorOperations::ABILITY);
        $headers = ['Cache-Control' => 'no-store, private'];
        $record = $this->registry->record($connector);
        $key = $record?->plainToken();
        if ($key === null) {
            $message = $record?->token_hash === null ? __('amiba_chat.products_needs_active') : __('amiba_chat.products_key_unreadable');

            return response()->json(['key' => null, 'message' => $message], 409, $headers);
        }
        Log::info('Amiba product search key shown in the panel.', ['user_id' => $request->user()->id]);

        return response()->json(['key' => $key, 'header' => AmibaChatConnector::KEY_HEADER], 200, $headers);
    }

    /** «Probar búsqueda»: what the bot would get now for one word (AmibaProductSearch::test()). */
    public function testAmibaProducts(Request $request, string $connector, AmibaProductSearch $search): RedirectResponse
    {
        $this->amibaChat($connector);
        $result = $search->test($request->user(), $request->input('query'));

        return redirect()->route('admin.connectors.show', ['connector' => $connector])
            ->withInput($request->only('query'))
            ->with('amiba_products_test', $result);
    }

    /**
     * The Amiba chatbot detail: status card, widget code form, test button, the guide to find the code in Amiba and
     * «Que el bot conozca tus productos» (switch, URL, key on demand, test search and the guide for the function).
     */
    private function showAmibaChat(string $connector, AmibaChatConnector $definition): View
    {
        $card = $this->card($connector, $definition);
        $record = $card['record'];
        $search = app(AmibaProductSearch::class);

        return view('admin.connectors.amiba-chat', $card + [
            'settings' => $this->registry->settings($connector),
            'revision' => $this->operations->revision($record ?? new Connector(['key' => $connector, 'enabled' => false])),
            'siteOrigin' => AmibaChat::siteOrigin(),
            'loaderUrl' => AmibaChat::loaderUrl(),
            'shopCheckout' => app(ShopModule::class)->checkout(),
            'shopCatalog' => app(ShopModule::class)->catalog(),
            'productsState' => $search->state(),
            'productsUrl' => AmibaProductSearch::endpointTemplate(),
            'productsKeyUnreadable' => $record?->token_hash !== null && $record->plainToken() === null,
        ]);
    }

    /** 404 unless $connector is the Amiba chatbot. */
    private function amibaChat(string $connector): AmibaChatConnector
    {
        $definition = $this->registry->get($connector);
        abort_unless($definition instanceof AmibaChatConnector, 404);

        return $definition;
    }

    /**
     * "Activate product catalog" on a card: back to the card it was pressed on. The message follows what the
     * administrator has to do next: nothing (an active connector resumes), activate it, or load products first.
     */
    public function enableCatalog(Request $request, string $connector): RedirectResponse
    {
        $definition = $this->registry->get($connector);
        try {
            $this->operations->enableCatalog($request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors(['connector' => $exception->validator->errors()->first()]);
        }

        $source = $definition instanceof FeedConnector ? $this->registry->source($definition->source()) : null;
        $message = match (true) {
            $this->registry->status($connector) === ConnectorStatus::Connected => __('connectors.catalog_resumed', ['connector' => __($definition->label())]),
            $source !== null && $source->count() > 0 => __('connectors.catalog_enabled_ready'),
            default => __('connectors.catalog_enabled'),
        };

        return back(fallback: route('admin.connectors.show', ['connector' => $connector]))->with('success', $message);
    }

    /**
     * What a card (and the top of the detail) shows. The live preview walks the whole source, so the grid only
     * runs it for an available connector (how many items would enter) or a connected one without stored totals.
     *
     * @return array<string, mixed>
     */
    private function card(string $key, ConnectorContract $connector, bool $withPreview = false): array
    {
        $status = $this->registry->status($key);
        $record = $this->registry->record($key);
        $unmet = $this->registry->unmet($key);
        $source = $connector instanceof FeedConnector ? $this->registry->source($connector->source()) : null;
        $sourceAvailable = $source?->available() ?? false;
        $preview = null;
        if ($sourceAvailable && ($withPreview || $status === ConnectorStatus::Available || ($status === ConnectorStatus::Connected && $record?->last_item_count === null))) {
            $preview = $this->operations->preview($key, $withPreview ? self::PREVIEW_LIMIT : 0);
        }
        $storedTotals = $record?->last_item_count !== null && ! $withPreview;

        return [
            'key' => $key,
            'connector' => $connector,
            'status' => $status,
            'record' => $record,
            'unmet' => $unmet,
            // An active connector whose requirement broke afterwards (the shop was turned off).
            'paused' => $status === ConnectorStatus::NeedsAction && (bool) $record?->enabled,
            'isMeta' => $key === 'meta',
            'metaKeepsFeedUrl' => self::metaKeepsFeedUrl($key),
            'sourceCount' => $sourceAvailable ? $source->count() : null,
            // Products, as the administrator counts them (the variants of one product are one).
            'groupCount' => $sourceAvailable ? $source->groupCount() : null,
            'preview' => $preview,
            'included' => $storedTotals ? $record->last_item_count : $preview?->included,
            'skipped' => $storedTotals ? (int) $record->last_skipped_count : $preview?->skipped,
            'newProductUrl' => $this->newProductUrl($source?->key()),
            ...$this->detailLink($key, $connector),
        ];
    }

    /**
     * Where the card's name and footer link lead. Bancard has no detail of its own: its card links to every payment
     * method (Admin > Payments and shipping) while the catalog is on, and to nothing otherwise (the card offers to
     * turn the catalog on instead).
     *
     * @return array{detailUrl: ?string, detailLabel: ?string}
     */
    private function detailLink(string $key, ConnectorContract $connector): array
    {
        if ($connector instanceof BancardConnector) {
            return app(ShopModule::class)->catalog() && Route::has('admin.shop-payments.edit')
                ? ['detailUrl' => route('admin.shop-payments.edit'), 'detailLabel' => 'checkout.connector_bancard_all_methods']
                : ['detailUrl' => null, 'detailLabel' => null];
        }

        return ['detailUrl' => route('admin.connectors.show', ['connector' => $key]), 'detailLabel' => 'connectors.view_details'];
    }

    /** "New product" link for the empty catalog notice: only where the panel can create products (Full). */
    private function newProductUrl(?string $sourceKey): ?string
    {
        if ($sourceKey !== 'products' || ! Route::has('admin.products.create') || ! app(ShopModule::class)->catalog() || ! app(AdminCapabilities::class)->liveEditor()) {
            return null;
        }

        return route('admin.products.create');
    }

    /**
     * Settings form fields, one per default: a select when the rules restrict the value to a list (Rule::in or
     * `in:`), a text input otherwise. Labels and option texts come from lang/connectors.php when present.
     *
     * @return list<array{name: string, label: string, help: ?string, options: ?array<string, string>, required: bool}>
     */
    private function fields(ConnectorContract $connector): array
    {
        $rules = $connector->rules();
        $fields = [];
        foreach (array_keys($connector->defaults()) as $name) {
            $fieldRules = $rules[$name] ?? [];
            $fieldRules = is_string($fieldRules) ? explode('|', $fieldRules) : (array) $fieldRules;
            $values = null;
            foreach ($fieldRules as $rule) {
                $definition = $rule instanceof In ? (string) $rule : (is_string($rule) ? $rule : '');
                if (str_starts_with($definition, 'in:')) {
                    $values = str_getcsv(substr($definition, 3), ',', '"', '');
                }
            }
            $options = null;
            if ($values !== null) {
                $options = [];
                foreach ($values as $value) {
                    $optionKey = 'connectors.'.$name.'_'.str_replace([' ', '-'], '_', $value);
                    $options[$value] = __($optionKey) === $optionKey ? $value : __($optionKey);
                }
            }
            $labelKey = 'connectors.setting_'.$name;
            $helpKey = $labelKey.'_help';
            $fields[] = [
                'name' => $name,
                'label' => __($labelKey) === $labelKey ? ucfirst(str_replace('_', ' ', $name)) : __($labelKey),
                'help' => __($helpKey) === $helpKey ? null : __($helpKey),
                'options' => $options,
                'required' => in_array('required', $fieldRules, true),
            ];
        }

        return $fields;
    }

    /**
     * The preview sample written by the connector itself, as the platform would receive it ("View XML").
     *
     * @param  array<string, mixed>  $settings
     */
    private function sampleDocument(FeedConnector $connector, FeedResult $preview, array $settings): ?string
    {
        if ($preview->sample === []) {
            return null;
        }
        $stream = fopen('php://temp', 'w+b');
        try {
            $connector->write($preview->sample, $settings, $stream);
            rewind($stream);

            return (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }

    /** @return array<string, string> */
    private function guideLinks(ConnectorContract $connector): array
    {
        $links = [];
        foreach (self::META_GUIDE_LINKS as $name => $default) {
            $constant = $connector::class.'::'.$name;
            $links[$name] = defined($constant) && is_string(constant($constant)) ? constant($constant) : $default;
        }

        return $links;
    }
}
