<?php

namespace App\Http\Controllers;

use App\Connectors\AmibaChat\AmibaChatConnector;
use App\Services\AmibaChat\AmibaProductSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * `GET /api/amiba/products?q={texto}` (route `amiba.products`, docs/operations/connectors.md#amiba-product-search): the
 * product search an Amiba function (`buscar_productos`) calls for the chatbot. Authenticated with the Amiba chatbot
 * connector's token in the `X-Ruweb-Key` header (trimmed: Amiba sends the value with a leading space). Stateless:
 * no session, CSRF or cookies (routes/connectors.php).
 *
 * Every answer is JSON, never a 500: a missing or wrong key, or the connector off, is a 404 that confirms nothing; the
 * switch «Que el bot consulte los productos» off is a 403; the shop off is a 200 that says so; over the limits, a 429
 * (per connector, because every Amiba conversation comes from the same addresses, and per IP for wrong keys). Each
 * refusal tells the model not to make products, prices or stock up.
 */
class AmibaProductsController extends Controller
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __invoke(Request $request, AmibaProductSearch $search): JsonResponse
    {
        // Everything inside the try, the key lookup and the limiter included: a database or cache failure is the 503
        // refusal, never Laravel's HTML error page handed to the model.
        try {
            $search->useSiteLanguage();
            $record = $search->recordFor(trim((string) $request->header(AmibaChatConnector::KEY_HEADER, '')));

            if ($record === null) {
                $limiter = 'amiba-products-invalid:'.$request->ip();
                if (RateLimiter::tooManyAttempts($limiter, max(1, (int) config('cms.amiba_chat.products_invalid_key_per_minute', 30)))) {
                    return $this->json(429, $search->refusal(AmibaProductSearch::RATE_LIMITED), ['Retry-After' => (string) RateLimiter::availableIn($limiter)]);
                }
                RateLimiter::hit($limiter, 60);

                return $this->json(404, $search->refusal(AmibaProductSearch::NOT_FOUND));
            }

            $limiter = 'amiba-products:'.$record->key;
            if (RateLimiter::tooManyAttempts($limiter, max(1, (int) config('cms.amiba_chat.products_per_minute', 60)))) {
                return $this->json(429, $search->refusal(AmibaProductSearch::RATE_LIMITED), ['Retry-After' => (string) RateLimiter::availableIn($limiter)]);
            }
            RateLimiter::hit($limiter, 60);

            [$status, $body] = $search->answer(
                AmibaProductSearch::queryFromRaw((string) $request->server('QUERY_STRING', '')),
                AmibaProductSearch::limitFrom($request->query('limit')),
            );
        } catch (Throwable $e) {
            report($e);

            return $this->json(503, $search->refusal(AmibaProductSearch::UNAVAILABLE));
        }

        return $this->json($status, $body, $status === 200 ? ['Cache-Control' => 'private, max-age=60'] : []);
    }

    /** @param  array<string, string>  $headers */
    private function json(int $status, array $body, array $headers = []): JsonResponse
    {
        return response()->json($body, $status, $headers + [
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Vary' => AmibaChatConnector::KEY_HEADER,
        ], self::JSON_FLAGS);
    }
}
