<?php

namespace App\Http\Controllers;

use App\Mcp\ContentResponse;
use App\Mcp\SanitizationNotice;
use App\Models\Locale;
use App\Models\Page;
use App\Models\Post;
use App\Models\Product;
use App\Services\Content\ContentSchemaRegistry;
use App\Services\Content\LocaleOperations;
use App\Services\Content\TranslationOperations;
use App\Services\Editorial\EditorialActor;
use App\Services\Editorial\EditorialHistory;
use App\Services\Editorial\EditorialOperations;
use App\Services\Pages\PageOperations;
use App\Services\Posts\PostOperations;
use App\Services\Products\ProductOperations;
use App\Services\Revisions\ContentRevisionLedger;
use App\Support\EditorialTypes;
use App\Support\SiteTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class McpContentController extends Controller
{
    public function schema(Request $request): JsonResponse
    {
        abort_unless(in_array($request->user()->role, config('cms.roles', []), true), 403);
        $data = Validator::make($request->all(), ['type' => ['required', Rule::in(EditorialTypes::all())], 'template_key' => ['required_if:type,pages', Rule::in(array_keys(config('cms.templates', [])))]])->validate();
        $schema = $data['type'] === 'pages' ? app(ContentSchemaRegistry::class)->forPageTemplate($data['template_key']) : config('cms.content_schemas.'.Str::singular($data['type']));

        return response()->json(['data' => ['type' => $data['type'], 'template_key' => $data['template_key'] ?? null, 'schema' => $schema, 'locales' => Locale::orderBy('sort_order')->get(['code', 'name', 'is_base', 'is_active', 'is_public']),
            'rules' => ['translatable' => 'Translate visible text.', 'preserve' => 'Copy unchanged.', 'remap' => 'Use an equivalent translated internal record; never silently link to base-language content.', 'localized_media' => 'Keep or replace with a valid media ID; localize metadata separately.',
                'revision' => 'Send expected_revision from the latest read. A stale revision returns 409; read and merge before retry.', 'retry' => 'Use operation_key for draft creation. Retry identical input; reusing it for different input returns 409.', 'publication' => 'Draft edits reject published records. Administrators edit published content live with <type>_update (pages_update, posts_update, products_update); anyone stages changes with content_propose. Publication and scheduling require an admin and full credential scope.',
                'unknown_fields' => 'Only paths in this schema are accepted; * is a list index. Send null to remove a legacy key.', 'slug' => 'Lowercase words separated by hyphens; pages may nest with /. A first segment used by the site (admin, mcp, blog, the login path…) is rejected.',
                'deletion' => '<type>_delete (pages_delete, posts_delete, products_delete) needs the current revision; menu links to the record are removed and translations kept, both reported in warnings.'],
            'example' => match ($data['type']) {
                'pages' => ['title' => 'Example', 'slug' => 'example', 'template_key' => $data['template_key'], 'locale' => Locale::baseCode(), 'content_json' => $this->exampleContent($schema ?? []), 'operation_key' => 'example-draft-1'],
                'products' => ['title' => 'Example', 'slug' => 'example', 'locale' => Locale::baseCode(), 'description' => '<p>Example</p>', 'price_amount' => 150000, 'operation_key' => 'example-product-1'],
                default => ['title' => 'Example', 'slug' => 'example', 'locale' => Locale::baseCode(), 'content' => '<p>Example</p>', 'operation_key' => 'example-'.Str::singular($data['type']).'-1'],
            }]]);
    }

    /** A valid content_json for the schema, one entry per list, so agents start from a shape that saves. */
    private function exampleContent(array $schema): array
    {
        $content = [];
        foreach ($schema as $path => $field) {
            $value = match ($field['type'] ?? null) {
                'boolean' => true,
                'media', 'page_reference' => null,
                'url' => '/',
                'composition_html' => '<section class="cms-section"><h2>Example</h2><p>Example text.</p></section>',
                'composition_blocks' => [['id' => 'intro', 'type' => 'structured', 'component' => 'callout', 'params' => ['heading' => 'Example', 'body' => 'Example text.']]],
                'textarea' => 'Example text.',
                default => 'Example',
            };
            if ($value !== null) {
                data_set($content, str_replace('*', '0', $path), $value);
            }
        }

        return $content;
    }

    public function locales(Request $request): JsonResponse
    {
        abort_unless(in_array($request->user()->role, config('cms.roles', []), true), 403);

        return response()->json(['data' => ['installed' => Locale::orderBy('sort_order')->get(['code', 'name', 'is_base', 'is_active', 'is_public']), 'catalog' => Locale::catalog()]]);
    }

    public function configureLocales(Request $request): JsonResponse
    {
        $data = Validator::make($request->all(), ['install' => ['sometimes', 'string'], 'locales' => ['sometimes', 'array']])->validate();
        abort_unless($request->user()->isAdmin(), 403);
        EditorialActor::run($request->user(), fn () => app(ContentRevisionLedger::class)->transaction(function () use ($request, $data) {
            if (isset($data['install'])) {
                app(LocaleOperations::class)->install($request->user(), $data['install']);
            }
            if (isset($data['locales'])) {
                app(LocaleOperations::class)->update($request->user(), $data['locales']);
            }

        }));

        return $this->locales($request);
    }

    public function translation(Request $request, string $type, int $id): JsonResponse
    {
        $model = $this->model($type, $id);
        $data = Validator::make($request->all(), ['locale' => ['required', 'string']])->validate();
        $result = app(TranslationOperations::class)->create($request->user(), $model, $data['locale']);

        return $this->detail($request, $result);
    }

    public function changes(Request $request, string $type, int $id): JsonResponse
    {
        return response()->json(['data' => app(TranslationOperations::class)->changes($request->user(), $this->model($type, $id), $request->all())]);
    }

    public function acknowledge(Request $request, string $type, int $id): JsonResponse
    {
        return $this->detail($request, app(TranslationOperations::class)->acknowledge($request->user(), $this->model($type, $id), $request->all()));
    }

    public function publication(Request $request, string $type, int $id): JsonResponse
    {
        $model = $this->model($type, $id);
        // A date without offset is in the site zone: convert it before `after:now`, which compares in UTC.
        $input = SiteTime::toStorageKeys($request->all(), ['published_at', 'expires_at']);
        $data = Validator::make($input, ['action' => ['required', Rule::in(['schedule', 'unpublish', 'expire'])], 'published_at' => ['required_if:action,schedule', 'nullable', 'date', 'after:now'], 'expires_at' => ['present_if:action,expire', 'nullable', 'date', 'after:now'], 'expected_revision' => ['nullable', 'string', 'size:64']])->validate();
        if ($data['action'] === 'expire') {
            $ops = match (true) {
                $model instanceof Page => app(PageOperations::class),
                $model instanceof Product => app(ProductOperations::class),
                default => app(PostOperations::class),
            };
            $result = $ops->setExpiry($request->user(), $model, $data['expires_at'], $data['expected_revision'] ?? null);
        } elseif ($model instanceof Page) {
            $result = app(PageOperations::class)->setPublication($request->user(), $model, $data['action'] === 'schedule' ? $data['published_at'] : null, $data['expected_revision'] ?? null);
        } else {
            $ops = $model instanceof Product ? app(ProductOperations::class) : app(PostOperations::class);
            $result = $data['action'] === 'schedule' ? $ops->schedule($request->user(), $model, $data['published_at'], $data['expected_revision'] ?? null) : $ops->unpublish($request->user(), $model, $data['expected_revision'] ?? null);
        }

        return $this->detail($request, $result);
    }

    public function preview(Request $request, string $type, int $id): JsonResponse
    {
        return $this->editorialWrite($request, $type, $id, 'preview');
    }

    public function editorialRead(Request $request, string $type, int $id, string $action): JsonResponse
    {
        return response()->json(['data' => app(EditorialOperations::class)->read($request->user(), $type, $id, $action, $request->all())]);
    }

    public function editorialWrite(Request $request, string $type, int $id, string $action): JsonResponse
    {
        $data = app(EditorialOperations::class)->write($request->user(), $type, $id, $action, $request->all());
        $warnings = match (true) {
            $action !== 'propose' => [],
            $type === 'pages' => SanitizationNotice::forContent($request->input('changes.content_json'), $request->input('changes.template_key') ?? Page::find($id)?->template_key),
            $type === 'products' => SanitizationNotice::forPost($request->input('changes.description')),
            default => SanitizationNotice::forPost($request->input('changes.content')),
        };

        return response()->json(['data' => $data] + ($warnings === [] ? [] : ['warnings' => $warnings]));
    }

    public function readField(Request $request, string $type, int $id): JsonResponse
    {
        $model = $this->model($type, $id);
        if ($model instanceof Page) {
            abort_unless(in_array($request->user()->role, config('cms.roles', []), true), 403);
        } else {
            $this->authorizeForUser($request->user(), 'view', $model);
        }
        $data = Validator::make($request->all(), ['field' => ['required', 'string', 'max:500', 'regex:/^(title|slug|excerpt|content|description|content_json(?:\.[a-zA-Z0-9_-]+)*|meta_json(?:\.[a-zA-Z0-9_-]+)*)$/'], 'offset' => ['sometimes', 'integer', 'min:0'], 'length' => ['sometimes', 'integer', 'min:1', 'max:8192']])->validate();
        $value = data_get($model->attributesToArray(), $data['field']);
        abort_if($value === null, 404, 'Field '.$data['field'].' is not set on this record. Read the record or cms_schema for available paths.');
        abort_unless(is_string($value) || is_array($value), 422, 'Select a string or structured editorial field.');
        $offset = $data['offset'] ?? 0;
        $length = $data['length'] ?? 8192;

        if (is_array($value)) {
            $length = min(100, $length);

            return response()->json(['data' => ContentResponse::bounded(['field' => $data['field'], 'value' => array_slice($value, $offset, $length, true), 'offset' => $offset, 'length' => $length, 'total_items' => count($value), 'has_more' => $offset + $length < count($value), 'revision' => app(EditorialHistory::class)->fingerprint($model)])]);
        }

        return response()->json(['data' => ['field' => $data['field'], 'value' => mb_substr($value, $offset, $length), 'offset' => $offset, 'length' => $length, 'total_characters' => mb_strlen($value), 'has_more' => $offset + $length < mb_strlen($value), 'revision' => app(EditorialHistory::class)->fingerprint($model)]]);
    }

    private function model(string $type, int $id): Page|Post|Product
    {
        $class = EditorialTypes::model($type);
        // Types with their shared operations wired here; any other registered editorial type answers 404.
        abort_unless(in_array($class, [Page::class, Post::class, Product::class], true), 404);

        return $class::findOrFail($id);
    }

    private function detail(Request $request, Page|Post|Product $model): JsonResponse
    {
        return match (true) {
            $model instanceof Page => app(McpController::class)->pagesGet($request, $model),
            $model instanceof Product => app(McpProductController::class)->show($request, $model),
            default => app(McpController::class)->postsGet($request, $model),
        };
    }
}
