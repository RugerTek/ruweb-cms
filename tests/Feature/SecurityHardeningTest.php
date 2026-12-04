<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthenticateMcpApiKey;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Baseline headers, a per-IP login limit and an invalid-token limit on the MCP. */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_and_admin_responses_carry_the_security_headers(): void
    {
        $this->get('/up')->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Content-Security-Policy', SecurityHeaders::CSP_PUBLIC)
            ->assertHeaderMissing('X-Frame-Options')
            ->assertHeaderMissing('Strict-Transport-Security');

        $this->get('https://localhost/up')->assertHeader('Strict-Transport-Security', SecurityHeaders::HSTS);

        $this->get('/login')->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', SecurityHeaders::CSP_PANEL);
    }

    public function test_login_is_limited_per_ip_even_when_the_email_changes(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->post('/login', ['email' => "nobody$i@example.com", 'password' => 'x'])->assertStatus(302);
        }

        $this->post('/login', ['email' => 'other@example.com', 'password' => 'x'])->assertStatus(429);
    }

    public function test_mcp_answers_429_after_too_many_invalid_tokens(): void
    {
        for ($i = 0; $i < AuthenticateMcpApiKey::MAX_FAILED_ATTEMPTS; $i++) {
            $this->withHeader('Authorization', 'Bearer ruweb_mcp_invalid'.$i)->getJson('/mcp/pages')->assertUnauthorized();
        }

        $this->withHeader('Authorization', 'Bearer ruweb_mcp_other')->getJson('/mcp/pages')
            ->assertStatus(429)->assertHeader('Retry-After');
    }
}
