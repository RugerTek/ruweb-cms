<?php

namespace App\Http\Controllers;

use App\Exceptions\RevisionConflict;
use App\Mcp\ToolArguments;
use App\Mcp\ToolRegistry;
use App\Models\Media;
use App\Models\Menu;
use App\Models\Order;
use App\Models\Page;
use App\Models\Payment;
use App\Models\Post;
use App\Models\Product;
use App\Models\Redirect as RedirectRule;
use App\Models\Taxonomy;
use App\Support\ShopModule;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * JSON-RPC 2.0 MCP server endpoint.
 *
 * All calls arrive at POST /mcp/rpc. The dispatcher resolves the method,
 * builds a synthetic Request with the tool arguments, and delegates to
 * the existing McpController without duplicating any business logic.
 */
class McpServerController extends Controller
{
    private const PROTOCOL_VERSION = '2024-11-05';

    /** Implementation-defined JSON-RPC code for authorization refusals; -32603 stays reserved for real failures. */
    public const FORBIDDEN = -32003;

    public function __construct(private McpController $mcp, private McpContentController $content, private McpMediaController $media, private McpSubmissionController $submissions, private McpCustomCodeController $customCode, private McpTaxonomyController $taxonomies, private McpRedirectController $redirects, private McpProductController $products, private McpConnectorController $connectors, private McpOrderController $orders) {}

    public function handle(Request $request): JsonResponse
    {
        $body = $request->json()->all();

        if (($body['jsonrpc'] ?? null) !== '2.0') {
            return $this->errorResponse(null, -32600, 'Invalid Request: jsonrpc must be "2.0".');
        }

        $method = $body['method'] ?? null;
        $params = $body['params'] ?? [];
        $id = $body['id'] ?? null;
        $isNotification = ! array_key_exists('id', $body);

        if (! is_string($method) || $method === '' || ! is_array($params)
            || ($id !== null && ! is_string($id) && ! is_int($id) && ! is_float($id))) {
            return $this->errorResponse(null, -32600, 'Invalid Request: method, params or id has an invalid type.');
        }

        // JSON-RPC notifications must not receive a response
        if ($isNotification) {
            return response()->json(null, 202);
        }

        try {
            $result = match ($method) {
                'initialize' => $this->handleInitialize(),
                'tools/list' => $this->handleToolsList(),
                'tools/call' => $this->handleToolsCall($request, $params),
                'ping' => new \stdClass,
                default => throw new \InvalidArgumentException("Method not found: {$method}", -32601),
            };
        } catch (ValidationException $e) {
            return $this->errorResponse($id, -32602, $this->validationMessage($e->errors()), $e->errors());
        } catch (AuthorizationException $e) {
            return $this->errorResponse($id, self::FORBIDDEN, $e->getMessage(), ['reason' => 'forbidden', 'recovery' => 'Not a server failure. The account role or record state does not allow this operation.']);
        } catch (ModelNotFoundException) {
            return $this->errorResponse($id, -32602, 'Resource not found.');
        } catch (RevisionConflict $e) {
            return $this->errorResponse($id, -32009, $e->getMessage(), $e->diagnostic());
        } catch (HttpExceptionInterface $e) {
            $status = $e->getStatusCode();
            // Bare abort(404)/abort(403) carry no text; agents still need a cause they can act on.
            $message = $e->getMessage() !== '' ? $e->getMessage() : match ($status) {
                404 => 'Resource not found. The id may not exist or may belong to another record.',
                403 => __('security.scope_denied'),
                default => Response::$statusTexts[$status] ?? 'Request rejected.',
            };
            if ($status === 403) {
                return $this->errorResponse($id, self::FORBIDDEN, $message, ['reason' => 'forbidden', 'status' => 403, 'recovery' => 'Not a server failure. The account role or record state does not allow this operation.']);
            }

            return $this->errorResponse($id, $status === 409 ? -32009 : -32602, $message, ['status' => $status, 'recovery' => $status === 409 ? 'Read current revision, merge changes and retry.' : 'Correct the input and retry.']);
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse($id, $e->getCode() ?: -32600, $e->getMessage());
        }

        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ]);
    }

    // -------------------------------------------------------------------------
    // Protocol handlers
    // -------------------------------------------------------------------------

    private function handleInitialize(): array
    {
        return [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities' => ['tools' => new \stdClass],
            'serverInfo' => [
                'name' => config('app.name', 'ruweb-cms'),
                'version' => config('cms.version', '0.0.0'),
            ],
        ];
    }

    private function handleToolsList(): array
    {
        return ['tools' => ToolRegistry::all()];
    }

    private function handleToolsCall(Request $request, array $params): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];

        if (! is_string($name) || ! is_array($arguments)) {
            throw new \InvalidArgumentException('Tool name must be a string and arguments must be an object.', -32602);
        }

        if (! $name) {
            throw new \InvalidArgumentException('Missing required param: name.', -32602);
        }

        $handler = $this->resolveHandler($name);
        $schema = null;
        foreach (ToolRegistry::all() as $tool) {
            if ($tool['name'] === $name) {
                $schema = $tool['inputSchema'];
                break;
            }
        }
        if (! $handler || $schema === null) {
            throw new \InvalidArgumentException("Unknown tool: {$name}.", -32601);
        }
        ToolArguments::validate($arguments, $schema);

        $response = $handler($request, $arguments);

        return [
            // A valid tool call can fail at the application layer (e.g. 404/422).
            // Keep the controller's diagnostic and expose failure to MCP clients.
            'isError' => $response->getStatusCode() >= 400,
            'content' => [
                [
                    'type' => 'text',
                    'text' => $response->getContent(),
                ],
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // Tool dispatcher
    // -------------------------------------------------------------------------

    private function resolveHandler(string $name): ?\Closure
    {
        $handlers = [
            'settings_update_batch' => fn ($req, $args) => $this->mcp->settingsUpdateBatch($this->synth($req, $args)),
            'settings_reset' => fn ($req, $args) => $this->mcp->settingsReset($this->synth($req, $args)),
            'content_read_field' => fn ($req, $args) => $this->content->readField($this->synth($req, $args), $args['type'], $args['id']),
            'cms_schema' => fn ($req, $args) => $this->content->schema($this->synth($req, $args)),
            'locales_list' => fn ($req, $args) => $this->content->locales($this->synth($req, $args)),
            'locales_configure' => fn ($req, $args) => $this->content->configureLocales($this->synth($req, $args)),
            'content_translate' => fn ($req, $args) => $this->content->translation($this->synth($req, $args), $args['type'], $args['id']),
            'content_translation_changes' => fn ($req, $args) => $this->content->changes($this->synth($req, $args), $args['type'], $args['id']),
            'content_translation_acknowledge' => fn ($req, $args) => $this->content->acknowledge($this->synth($req, $args), $args['type'], $args['id']),
            'content_publication' => fn ($req, $args) => $this->content->publication($this->synth($req, $args), $args['type'], $args['id']),
            'content_preview' => fn ($req, $args) => $this->content->preview($this->synth($req, $args), $args['type'], $args['id']),
            'media_authorize_upload' => fn ($req, $args) => $this->media->authorizeUpload($this->synth($req, $args)),
            'media_usages' => fn ($req, $args) => $this->media->usages($this->synth($req, $args), Media::findOrFail($args['media_id'])),
            'media_delete' => fn ($req, $args) => $this->media->destroy($this->synth($req, $args), Media::findOrFail($args['media_id'])),
            'cms_capabilities' => fn ($req, $args) => $this->mcp->capabilities($this->synth($req)),
            // Pages
            'pages_list' => fn ($req, $args) => $this->mcp->pagesList($this->synth($req, $args)),

            'pages_get' => fn ($req, $args) => $this->mcp->pagesGet($this->synth($req, $args), Page::findOrFail($args['page_id'])),

            'pages_create_draft' => fn ($req, $args) => $this->mcp->pagesCreateDraft($this->synth($req, $args)),

            'pages_update_draft' => fn ($req, $args) => $this->mcp->pagesUpdateDraft(
                $this->synth($req, $this->without($args, 'page_id')),
                Page::findOrFail($args['page_id'])
            ),

            'pages_publish' => fn ($req, $args) => $this->mcp->pagesPublish($this->synth($req, $args), Page::findOrFail($args['page_id'])),

            'pages_update' => fn ($req, $args) => $this->mcp->pagesUpdate($this->synth($req, $this->without($args, 'page_id')), Page::findOrFail($args['page_id'])),

            'pages_delete' => fn ($req, $args) => $this->mcp->pagesDelete($this->synth($req, $this->without($args, 'page_id')), Page::findOrFail($args['page_id'])),

            // Posts
            'posts_list' => fn ($req, $args) => $this->mcp->postsList($this->synth($req, $args)),

            'posts_get' => fn ($req, $args) => $this->mcp->postsGet($this->synth($req, $args), Post::findOrFail($args['post_id'])),

            'posts_create_draft' => fn ($req, $args) => $this->mcp->postsCreateDraft($this->synth($req, $args)),

            'posts_update_draft' => fn ($req, $args) => $this->mcp->postsUpdateDraft(
                $this->synth($req, $this->without($args, 'post_id')),
                Post::findOrFail($args['post_id'])
            ),

            'posts_publish' => fn ($req, $args) => $this->mcp->postsPublish($this->synth($req, $args), Post::findOrFail($args['post_id'])),

            'posts_update' => fn ($req, $args) => $this->mcp->postsUpdate($this->synth($req, $this->without($args, 'post_id')), Post::findOrFail($args['post_id'])),

            'posts_delete' => fn ($req, $args) => $this->mcp->postsDelete($this->synth($req, $this->without($args, 'post_id')), Post::findOrFail($args['post_id'])),

            // Media
            'media_list' => fn ($req, $args) => $this->mcp->mediaList($this->synth($req, $args)),

            'media_get' => fn ($req, $args) => $this->mcp->mediaGet($this->synth($req, $this->without($args, 'media_id')), Media::findOrFail($args['media_id'])),

            'media_update_metadata' => fn ($req, $args) => $this->mcp->mediaAttachMetadata(
                $this->synth($req, $this->without($args, 'media_id')),
                Media::findOrFail($args['media_id'])
            ),

            // Settings
            'settings_list' => fn ($req, $args) => $this->mcp->settingsListGrouped($this->synth($req)),

            'settings_get' => fn ($req, $args) => $this->mcp->settingsGet($this->synth($req), $args['key']),

            'settings_update' => fn ($req, $args) => $this->mcp->settingsUpdate(
                $this->synth($req, $this->without($args, 'key')),
                $args['key']
            ),

            // Menus
            'menus_list' => fn ($req, $args) => $this->mcp->menusList($this->synth($req, $args)),

            'menus_get' => fn ($req, $args) => $this->mcp->menusGet($this->synth($req), Menu::findOrFail($args['menu_id'])),

            'menus_create' => fn ($req, $args) => $this->mcp->menusCreate($this->synth($req, $args)),

            'menus_update' => fn ($req, $args) => $this->mcp->menusUpdate(
                $this->synth($req, $this->without($args, 'menu_id')),
                Menu::findOrFail($args['menu_id'])
            ),

            'menus_sync_items' => fn ($req, $args) => $this->mcp->menusSyncItems(
                $this->synth($req, $this->without($args, 'menu_id')),
                Menu::findOrFail($args['menu_id'])
            ),

            'menus_delete' => fn ($req, $args) => $this->mcp->menusDelete($this->synth($req, $args), Menu::findOrFail($args['menu_id'])),
        ];

        $handlers['custom_code_list'] = fn ($req, $args) => $this->customCode->index($this->synth($req, $args));
        $handlers['custom_code_get'] = fn ($req, $args) => $this->customCode->show($this->synth($req, $args), $args['id']);
        $handlers['custom_code_save'] = fn ($req, $args) => $this->customCode->save($this->synth($req, $this->without($args, 'id')), $args['id'] ?? null);
        $handlers['custom_code_activate'] = fn ($req, $args) => $this->customCode->activate($this->synth($req, $this->without($args, 'id')), $args['id']);
        $handlers['custom_code_deactivate'] = fn ($req, $args) => $this->customCode->deactivate($this->synth($req, $this->without($args, 'id')), $args['id']);
        $handlers['custom_code_evaluate'] = fn ($req, $args) => $this->customCode->evaluate($this->synth($req, $args));
        $handlers['custom_code_destinations'] = fn ($req, $args) => $this->customCode->destinations($this->synth($req, $args));

        $handlers['taxonomies_list'] = fn ($req, $args) => $this->taxonomies->index($this->synth($req, $args));
        $handlers['taxonomies_get'] = fn ($req, $args) => $this->taxonomies->show($this->synth($req), Taxonomy::findOrFail($args['taxonomy_id']));
        $handlers['taxonomies_create'] = fn ($req, $args) => $this->taxonomies->store($this->synth($req, $args));
        $handlers['taxonomies_update'] = fn ($req, $args) => $this->taxonomies->update($this->synth($req, $this->without($args, 'taxonomy_id')), Taxonomy::findOrFail($args['taxonomy_id']));
        $handlers['taxonomies_translate'] = fn ($req, $args) => $this->taxonomies->translate($this->synth($req, $this->without($args, 'taxonomy_id')), Taxonomy::findOrFail($args['taxonomy_id']));
        $handlers['taxonomies_delete'] = fn ($req, $args) => $this->taxonomies->destroy($this->synth($req, $this->without($args, 'taxonomy_id')), Taxonomy::findOrFail($args['taxonomy_id']));

        $handlers['redirects_list'] = fn ($req, $args) => $this->redirects->index($this->synth($req, $args));
        $handlers['redirects_create'] = fn ($req, $args) => $this->redirects->store($this->synth($req, $args));
        $handlers['redirects_update'] = fn ($req, $args) => $this->redirects->update($this->synth($req, $this->without($args, 'redirect_id')), RedirectRule::findOrFail($args['redirect_id']));
        $handlers['redirects_delete'] = fn ($req, $args) => $this->redirects->destroy($this->synth($req, $this->without($args, 'redirect_id')), RedirectRule::findOrFail($args['redirect_id']));
        $handlers['not_found_list'] = fn ($req, $args) => $this->redirects->notFound($this->synth($req, $args));
        $handlers['not_found_forget'] = fn ($req, $args) => $this->redirects->forgetNotFound($this->synth($req, $args));

        $handlers['submissions_list'] = fn ($req, $args) => $this->submissions->index($this->synth($req, $args), $args['form']);
        $handlers['submissions_get'] = fn ($req, $args) => $this->submissions->show($this->synth($req, $args), $args['form'], $args['id']);
        foreach (['assign', 'set_status', 'add_note', 'retry_notification', 'delete'] as $action) {
            $handlers['submissions_'.$action] = fn ($req, $args) => $this->submissions->write($this->synth($req, $args), $args['form'], $args['id'], $action);
        }

        // Optional shop catalog: without it the products_* tools do not exist (-32601), like their schemas.
        if (app(ShopModule::class)->catalog()) {
            $handlers['products_list'] = fn ($req, $args) => $this->products->index($this->synth($req, $args));
            $handlers['products_get'] = fn ($req, $args) => $this->products->show($this->synth($req, $this->without($args, 'product_id')), Product::findOrFail($args['product_id']));
            $handlers['products_create_draft'] = fn ($req, $args) => $this->products->storeDraft($this->synth($req, $args));
            $handlers['products_update_draft'] = fn ($req, $args) => $this->products->updateDraft($this->synth($req, $this->without($args, 'product_id')), Product::findOrFail($args['product_id']));
            $handlers['products_update'] = fn ($req, $args) => $this->products->update($this->synth($req, $this->without($args, 'product_id')), Product::findOrFail($args['product_id']));
            $handlers['products_publish'] = fn ($req, $args) => $this->products->publish($this->synth($req, $this->without($args, 'product_id')), Product::findOrFail($args['product_id']));
            $handlers['products_delete'] = fn ($req, $args) => $this->products->destroy($this->synth($req, $this->without($args, 'product_id')), Product::findOrFail($args['product_id']));
        }

        // Selling online: absent like their schemas when ToolRegistry does not list them (McpOrderController).
        if (McpOrderController::ordersAvailable()) {
            $handlers['orders_list'] = fn ($req, $args) => $this->orders->ordersList($this->synth($req, $args));
            $handlers['orders_get'] = fn ($req, $args) => $this->orders->ordersGet($this->synth($req), Order::findOrFail($args['order_id']));
            $handlers['orders_transition'] = fn ($req, $args) => $this->orders->ordersTransition($this->synth($req, $this->without($args, 'order_id')), Order::findOrFail($args['order_id']));
            $handlers['orders_note'] = fn ($req, $args) => $this->orders->ordersNote($this->synth($req, $this->without($args, 'order_id')), Order::findOrFail($args['order_id']));
            $handlers['payments_confirm'] = fn ($req, $args) => $this->orders->paymentsConfirm($this->synth($req, $this->without($args, 'payment_id')), Payment::findOrFail($args['payment_id']));
            $handlers['payments_fail'] = fn ($req, $args) => $this->orders->paymentsFail($this->synth($req, $this->without($args, 'payment_id')), Payment::findOrFail($args['payment_id']));
            $handlers['payments_refund'] = fn ($req, $args) => $this->orders->paymentsRefund($this->synth($req, $this->without($args, 'payment_id')), Payment::findOrFail($args['payment_id']));
        }
        if (McpOrderController::settingsAvailable()) {
            $handlers['payment_methods_list'] = fn ($req, $args) => $this->orders->paymentMethodsList($this->synth($req));
            $handlers['payment_methods_update'] = fn ($req, $args) => $this->orders->paymentMethodsUpdate($this->synth($req, $this->without($args, 'method')), $args['method']);
            $handlers['shipping_zones_list'] = fn ($req, $args) => $this->orders->shippingZonesList($this->synth($req));
            $handlers['shipping_zones_update'] = fn ($req, $args) => $this->orders->shippingZonesUpdate($this->synth($req, $args));
        }

        // Admin > Connectors: always present, administrator only; the feed token and URL never reach a response.
        $handlers['connectors_list'] = fn ($req, $args) => $this->connectors->index($this->synth($req));
        $handlers['connectors_get'] = fn ($req, $args) => $this->connectors->show($this->synth($req), $args['connector']);
        $handlers['connectors_preview'] = fn ($req, $args) => $this->connectors->preview($this->synth($req, $this->without($args, 'connector')), $args['connector']);
        $handlers['connectors_update'] = fn ($req, $args) => $this->connectors->update($this->synth($req, $this->without($args, 'connector')), $args['connector']);
        $handlers['connectors_rotate_token'] = fn ($req, $args) => $this->connectors->rotateToken($this->synth($req, $this->without($args, 'connector')), $args['connector']);
        $handlers['odoo_test'] = fn ($req, $args) => $this->connectors->odooTest($this->synth($req));
        $handlers['odoo_sync'] = fn ($req, $args) => $this->connectors->odooSync($this->synth($req, $args));
        $handlers['odoo_retry'] = fn ($req, $args) => $this->connectors->odooRetry($this->synth($req, $args));
        $handlers['odoo_rematch'] = fn ($req, $args) => $this->connectors->odooRematch($this->synth($req, $args));

        // Admin > Actividad de soporte: read-only, administrator only.
        $handlers['support_activity_list'] = fn ($req, $args) => app(McpSupportActivityController::class)->index($this->synth($req, $args));

        foreach (['versions', 'version', 'diff', 'reviews'] as $action) {
            $handlers['content_'.$action] = fn ($req, $args) => $this->content->editorialRead($this->synth($req, $args), $args['type'], $args['id'], $action);
        }
        foreach (['propose', 'review_request', 'review_decide', 'review_comment', 'restore', 'preview_revoke'] as $action) {
            $handlers['content_'.$action] = fn ($req, $args) => $this->content->editorialWrite($this->synth($req, $args), $args['type'], $args['id'], $action);
        }

        return $handlers[$name] ?? null;
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Build a synthetic Request that carries the given data and the
     * authenticated user from the original request.
     */
    private function synth(Request $original, array $data = []): Request
    {
        $synthetic = Request::create('/', 'POST', $data);
        $synthetic->headers->set('Authorization', (string) $original->header('Authorization'));
        $synthetic->setUserResolver(fn () => $original->user());

        return $synthetic;
    }

    /**
     * Return the array without the given keys (used to strip route-level IDs
     * before passing the rest as request body).
     */
    private function without(array $args, string ...$keys): array
    {
        return array_diff_key($args, array_flip($keys));
    }

    /** Many clients show agents only `error.message`, so it names the fields to correct; `data` keeps them all. */
    private function validationMessage(array $errors): string
    {
        $fields = array_map(fn ($field, $messages) => $field.': '.($messages[0] ?? 'invalid'), array_keys($errors), $errors);
        $message = 'Validation failed. '.implode(' ', array_slice($fields, 0, 5)).(count($fields) > 5 ? ' (+'.(count($fields) - 5).' more in error.data)' : '');

        return mb_strlen($message) > 1000 ? mb_substr($message, 0, 997).'...' : $message;
    }

    private function errorResponse(mixed $id, int $code, string $message, mixed $data = null): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];

        if ($data !== null) {
            $error['data'] = $data;
        }

        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => $error,
        ]);
    }
}
