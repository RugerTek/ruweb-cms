<?php

namespace App\Http\Middleware;

use App\Services\SupportAccess\SupportAccessKeys;
use App\Services\SupportAccess\SupportAccessSwitch;
use App\Services\SupportAccess\SupportActivityRecorder;
use App\Services\SupportAccess\SupportSessions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin requests of a RügerTek support account (docs/operations/support-access.md#support-sessions): they need a
 * live support session, which ends at its fixed expiry whatever the activity, or at once when the client turns support
 * access off (SupportAccessSwitch) or RügerTek removes the console key (SupportAccessKeys). The support account cannot
 * create credentials that would outlive the session (BLOCKED_ROUTES): it answers 403 «No disponible en modo soporte»
 * and records the attempt. It does manage the client's users, never knowing a password (UserController,
 * Store/UpdateUserRequest). For ordinary users it only drops a stray support marker.
 */
class EnforceSupportSession
{
    /**
     * Routes a support session never reaches (docs/operations/support-access.md#what-support-mode-blocks): they would
     * leave a way in, or a credential, that outlives the session. The client's users are not here: support creates them
     * by invitation and edits them without ever setting a password or moving the email (UserController). Revoking keys
     * or preview links stays allowed: it removes access, it never grants it.
     * MCP has no equivalent tools a support session could call: a support account cannot use any MCP key.
     */
    public const BLOCKED_ROUTES = [
        // Its own account: password, email, two-factor.
        'admin.profile.information.update',
        'admin.profile.password.update',
        'admin.two-factor.enable',
        'admin.two-factor.confirm',
        'admin.two-factor.disable',
        'admin.two-factor.recovery',
        // Keys and tokens that keep working after the session.
        'admin.claude-mcp.api-key.generate',
        'admin.connectors.rotate',
        'admin.editorial.share',
        // Site snapshots carry every account with its password hash: a download takes them away, and an upload can
        // bring in an administrator whose password the operator knows.
        'admin.developer-tools.download',
        'admin.developer-tools.upload',
    ];

    /**
     * Routes only a RügerTek management pass (role `gerencia`) reaches in support mode. Restoring an archive the
     * client uploaded rewrites the whole site, so it stays with management (decided 2026-12-02, docs/decisiones.md).
     */
    public const MANAGEMENT_ROUTES = [
        'admin.developer-tools.restore',
    ];

    public function __construct(
        private readonly SupportSessions $sessions,
        private readonly SupportActivityRecorder $recorder,
        private readonly SupportAccessSwitch $switch,
        private readonly SupportAccessKeys $keys,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! $user->isSupport()) {
            if ($request->session()->has(SupportSessions::SESSION_KEY)) {
                $request->session()->forget(SupportSessions::SESSION_KEY);
            }

            return $next($request);
        }

        $sessionId = $request->session()->get(SupportSessions::SESSION_KEY);
        $keysRemoved = ! $this->keys->enabled();
        if ($keysRemoved) {
            // RügerTek removed or rotated the console key (or a development key reached production): open sessions end
            // at once, not at their expiry. It is how RügerTek cuts support access to a site.
            $this->sessions->endCurrent($request, SupportAccessKeys::END_REASON);
        } elseif (! $this->switch->allowed()) {
            // The client turned support access off: an open session ends on its next request.
            $this->sessions->endCurrent($request, SupportAccessSwitch::END_REASON);
        }
        $support = $this->sessions->active($user, $sessionId);
        if ($support === null) {
            $expired = $sessionId !== null;
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if (! $expired) {
                return response()->view('errors.404', [], 404);
            }
            $disabled = ! $keysRemoved && ! $this->switch->allowed();

            // Answered before `admin.locale` runs: render it in the admin's language all the same.
            return app(SetAdminLocale::class)->handle($request, fn (): Response => response()->view('support.ended', ['disabled' => $disabled], 403));
        }

        $request->attributes->set('support_session', $support);
        View::share('supportSession', $support);
        // One support account serves every open session of the operator, and the last entry wrote its flag: custom
        // code follows the role of this request's session, so a Development pass in one browser grants nothing in another.
        $user->setAttribute('can_manage_custom_code', $support->role === SupportSessions::DEVELOPMENT_ROLE);

        $route = $request->route()?->getName();
        if (in_array($route, self::BLOCKED_ROUTES, true)
            || (in_array($route, self::MANAGEMENT_ROUTES, true) && $support->role !== SupportSessions::MANAGEMENT_ROLE)) {
            // Recorded like any other write (a blocked GET too): the attempt is part of what the client may want to see.
            $this->recorder->record($request, $support, 403);

            // Answered before `admin.locale` runs: render it in the admin's language all the same.
            return app(SetAdminLocale::class)->handle($request, fn (Request $request): Response => $request->expectsJson()
                ? response()->json(['message' => __('support.blocked_title').'. '.__('support.credentials_blocked')], 403)
                : response()->view('support.blocked', [], 403));
        }

        return $next($request);
    }
}
