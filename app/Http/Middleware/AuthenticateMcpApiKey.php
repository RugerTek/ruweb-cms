<?php

namespace App\Http\Middleware;

use App\Models\McpApiKey;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMcpApiKey
{
    /** Invalid-token attempts per IP per minute before answering 429. */
    public const MAX_FAILED_ATTEMPTS = 20;

    public function handle(Request $request, Closure $next): Response
    {
        $limiterKey = 'mcp-auth-failed:'.$request->ip();
        if (RateLimiter::tooManyAttempts($limiterKey, self::MAX_FAILED_ATTEMPTS)) {
            return response()->json(['message' => 'Too many failed attempts.'], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($limiterKey));
        }

        $token = $this->resolveBearerToken($request);

        if (! $token) {
            RateLimiter::hit($limiterKey, 60);

            return $this->unauthorizedResponse('Missing token.');
        }

        $key = McpApiKey::with('user')->where('key_hash', hash('sha256', $token))
            ->whereNull('revoked_at')->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->first();
        // RügerTek support accounts work only inside a support session in the panel, never through MCP keys.
        if ($key && $key->user?->isSupport()) {
            return $this->unauthorizedResponse('Invalid token.');
        }
        if ($key) {
            $key->update(['last_used_at' => now()]);
            if ($key->user->mcp_api_key_hash === $key->key_hash) $key->user->markMcpApiKeyAsUsed();
            $request->attributes->set('mcp_scope', $key->scope);
            $request->setUserResolver(fn () => $key->user);

            return $next($request);
        }
        // A migrated revoked/expired key must never fall back to the legacy column.
        if (McpApiKey::where('key_hash', hash('sha256', $token))->exists()) {
            RateLimiter::hit($limiterKey, 60);

            return $this->unauthorizedResponse('Invalid token.');
        }

        // Compatibility for legacy API keys that have not been migrated.
        $user = User::findByMcpApiKey($token);

        if ($user && ! $user->isSupport()) {
            $user->markMcpApiKeyAsUsed();
            $request->setUserResolver(fn () => $user);

            return $next($request);
        }

        RateLimiter::hit($limiterKey, 60);

        return $this->unauthorizedResponse('Invalid token.');
    }

    protected function resolveBearerToken(Request $request): ?string
    {
        $token = $request->bearerToken();

        if (! $token) {
            $header = $_SERVER['HTTP_AUTHORIZATION']
                ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
                ?? null;

            // Last resort: getallheaders() can bypass cPanel's CGI stripping
            if (! $header && function_exists('getallheaders')) {
                $headers = array_change_key_case(getallheaders(), CASE_LOWER);
                $header = $headers['authorization'] ?? null;
            }

            if ($header && str_starts_with($header, 'Bearer ')) {
                $token = substr($header, 7);
            }
        }

        return is_string($token) && $token !== '' ? $token : null;
    }

    protected function unauthorizedResponse(string $message): JsonResponse
    {
        return response()->json([
            'message' => $message,
        ], 401);
    }
}
