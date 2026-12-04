<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class SecurityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RateLimiter::for('password-recovery', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));
        // LoginRequest already counts 5 attempts per email and IP; this stops trying many emails from one IP.
        RateLimiter::for('admin-login', fn (Request $request) => Limit::perMinute(10)->by('login:'.$request->ip()));
        // After AuthenticateMcpApiKey (which cuts invalid tokens per IP): calls per authenticated user.
        RateLimiter::for('mcp', fn (Request $request) => Limit::perMinute(240)->by('mcp:'.($request->user()?->id ?? $request->ip())));
        RateLimiter::for('two-factor', fn (Request $request) => [
            Limit::perMinute(5)->by('2fa:'.$request->session()->get('two_factor_user', $request->user()?->id).':'.$request->ip()),
            Limit::perMinute(20)->by('2fa-ip:'.$request->ip()),
        ]);
    }
}
