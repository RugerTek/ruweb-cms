<?php

use App\Http\Controllers\SupportAccessController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

/*
 * «Acceso de soporte RügerTek» (docs/operations/support-access.md), required from routes/web.php before the page
 * catch-all. Outside the admin group: the visitor has no session yet, the signed pass is the credential. Always
 * registered (route:cache); without RUWEB_SUPPORT_PUBLIC_KEYS the controller answers 404.
 *
 * The pass arrives in the BODY of a POST (field `t`) that a page of the RuWeb Cloud console submits, so it never sits
 * in a URL (web server and Cloudflare logs, browser history). That POST comes from another origin and cannot carry a
 * CSRF token: the CSRF check (PreventRequestForgery, parent of ValidateCsrfToken) is turned off for THIS route only, on purpose. The pass itself is the protection (ES256
 * signature, audience = this site, single use, at most 30 s of life). Every other route keeps the CSRF check
 * (SupportAccessTest::test_only_the_entry_skips_the_csrf_check).
 */
Route::post('/_ruweb/support/enter', [SupportAccessController::class, 'enter'])
    ->withoutMiddleware(PreventRequestForgery::class)
    ->middleware('throttle:10,1')
    ->name('support.enter');

// An old link with `?t=` no longer enters: a 405 page that says to start from the console, without reading the pass.
Route::get('/_ruweb/support/enter', [SupportAccessController::class, 'link'])
    ->name('support.enter.link');
