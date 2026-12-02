<?php

namespace App\Http\Middleware;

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
 * access off (SupportAccessSwitch). The support account cannot manage the client's users nor create credentials that
 * would outlive the session (BLOCKED_ROUTES): it answers 403 «No disponible en modo soporte» and records the attempt.
 * For ordinary users it only drops a stray support marker.
 */
class EnforceSupportSession
{
    /**
     * Routes a support session never reaches (docs/operations/support-access.md#what-support-mode-blocks): they would
     * leave a way in, or a credential, that outlives the session. Seeing is allowed (the users list and a user's
     * form), changing is not. Revoking keys or preview links stays allowed: it removes access, it never grants it.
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
        // The client's users: create (there are no invitations), edit (role, password, email), delete.
        'admin.users.create',
        'admin.users.store',
        'admin.users.update',
        'admin.users.destroy',
        // Keys and tokens that keep working after the session.
        'admin.claude-mcp.api-key.generate',
        'admin.connectors.rotate',
        'admin.editorial.share',
        // Site snapshots carry every account with its password hash: a download takes them away, and an upload and
        // restore can bring back an administrator whose password the operator knows.
        'admin.developer-tools.download',
        'admin.developer-tools.upload',
        'admin.developer-tools.restore',
    ];

    public function __construct(private readonly SupportSessions $sessions, private readonly SupportActivityRecorder $recorder, private readonly SupportAccessSwitch $switch) {}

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
        if (! $this->switch->allowed()) {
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
            $disabled = ! $this->switch->allowed();

            // Answered before `admin.locale` runs: render it in the admin's language all the same.
            return app(SetAdminLocale::class)->handle($request, fn (): Response => response()->view('support.ended', ['disabled' => $disabled], 403));
        }

        $request->attributes->set('support_session', $support);
        View::share('supportSession', $support);

        if (in_array($request->route()?->getName(), self::BLOCKED_ROUTES, true)) {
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
