<?php

namespace App\Http\Middleware;

use App\Support\AdminLoginPath;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline security headers on every response of the app (files under /storage are served by the web
 * server; see docs/operations/deploy-droplet.md).
 *
 * - Everywhere: nosniff, Referrer-Policy and, over HTTPS, a one-year HSTS (no includeSubDomains: a
 *   site's subdomains are usually other systems).
 * - Admin panel and login: cannot be framed by other sites (X-Frame-Options DENY + frame-ancestors
 *   'none').
 * - The public CSP does not restrict scripts or connections on purpose: analytics and pixels change
 *   domains without notice and a block would turn them off silently. It only cuts what no site uses
 *   (plugins, a foreign <base>).
 *
 * A response that already sets one of these headers keeps its own value (the live editor, previews
 * and the content status frame set stricter or framing-specific policies).
 */
class SecurityHeaders
{
    public const HSTS = 'max-age=31536000';

    public const CSP_PUBLIC = "base-uri 'self'; object-src 'none'";

    public const CSP_PANEL = "base-uri 'self'; object-src 'none'; frame-ancestors 'none'";

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $this->setIfMissing($response, 'Referrer-Policy', 'strict-origin-when-cross-origin');

        if ($request->isSecure()) {
            $this->setIfMissing($response, 'Strict-Transport-Security', self::HSTS);
        }

        if ($this->isPanel($request)) {
            $this->setIfMissing($response, 'X-Frame-Options', 'DENY');
            $this->setIfMissing($response, 'Content-Security-Policy', self::CSP_PANEL);
        } else {
            $this->setIfMissing($response, 'Content-Security-Policy', self::CSP_PUBLIC);
        }

        return $response;
    }

    private function setIfMissing(Response $response, string $name, string $value): void
    {
        if (! $response->headers->has($name)) {
            $response->headers->set($name, $value);
        }
    }

    private function isPanel(Request $request): bool
    {
        return $request->is('admin', 'admin/*') || $request->is(AdminLoginPath::segment());
    }
}
