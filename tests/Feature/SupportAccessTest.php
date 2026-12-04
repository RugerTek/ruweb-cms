<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\SupportActivityController;
use App\Http\Controllers\McpSupportActivityController;
use App\Http\Middleware\EnforceSupportSession;
use App\Http\Middleware\RecordSupportActivity;
use App\Mail\SupportActionAlert;
use App\Mail\UserWelcome;
use App\Mcp\ToolRegistry;
use App\Models\McpApiKey;
use App\Models\NotFoundHit;
use App\Models\Setting;
use App\Models\SupportAudit;
use App\Models\SupportSession;
use App\Models\User;
use App\Services\Mail\MailSettings;
use App\Services\Settings\SettingOperations;
use App\Services\Snapshots\SnapshotService;
use App\Services\SupportAccess\Es256Signature;
use App\Services\SupportAccess\InvalidSupportPass;
use App\Services\SupportAccess\SupportAccessKeys;
use App\Services\SupportAccess\SupportActivitySummary;
use App\Services\SupportAccess\SupportNotices;
use App\Services\SupportAccess\SupportPassIssuer;
use App\Services\SupportAccess\SupportPassVerifier;
use App\Services\SupportAccess\SupportSensitiveActions;
use App\Services\SupportAccess\SupportSessions;
use App\Support\SettingDefaults;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Transport\NullTransport;
use Tests\TestCase;
use ZipArchive;

/** «Acceso de soporte RügerTek» (docs/operations/support-access.md). */
class SupportAccessTest extends TestCase
{
    use RefreshDatabase;

    private const AUDIENCE = 'http://localhost:8000';

    private const REASON = 'Revisar por qué no sincroniza el catálogo de Meta';

    /** One P-256 key per test class run: generating keys is the slow part of these tests. */
    private static ?OpenSSLAsymmetricKey $sharedKey = null;

    private OpenSSLAsymmetricKey $privateKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->privateKey = self::$sharedKey ??= SupportPassIssuer::generateKey();
        config([
            'app.url' => self::AUDIENCE,
            // The JWK form, as Azure Key Vault exports the console key.
            'cms.support_access.public_keys' => SupportAccessKeys::publicJwk($this->privateKey),
            'cms.support_access.issuer' => 'ruweb-cloud',
            'cms.support_access.operator_domain' => 'rugertek.com',
        ]);
    }

    private function pass(array $overrides = [], ?OpenSSLAsymmetricKey $key = null, string $email = 'ana@rugertek.com', string $role = 'operacion', ?int $ttl = null, ?string $ticket = null): string
    {
        return SupportPassIssuer::issue($key ?? $this->privateKey, self::AUDIENCE, 'ruweb-cloud', $email, 'Ana', self::REASON, $role, $ttl, $ticket, $overrides);
    }

    /** As the console's page does it: a form POST with the pass in the body (x-www-form-urlencoded), never in the URL. */
    private function enter(string $pass): TestResponse
    {
        return $this->post('/_ruweb/support/enter', ['t' => $pass]);
    }

    private function enterAsSupport(array $overrides = [], ?int $ttl = null): User
    {
        $this->enter($this->pass($overrides, ttl: $ttl))->assertRedirect(route('admin.dashboard'));

        return User::query()->where('email', 'ana@rugertek.com')->firstOrFail();
    }

    public function test_a_valid_pass_opens_a_support_session_in_the_admin(): void
    {
        $response = $this->enter($this->pass());

        // 303: the browser follows with a GET, so the POST with the pass does not stay in the history.
        $response->assertStatus(303)->assertRedirect(route('admin.dashboard'));
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $user = User::query()->where('email', 'ana@rugertek.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->is_support);
        $this->assertTrue($user->isAdmin());
        $this->assertSame('Soporte RügerTek – Ana', $user->name);

        $session = SupportSession::query()->sole();
        $this->assertSame($user->id, $session->user_id);
        $this->assertSame('ana@rugertek.com', $session->operator_email);
        $this->assertSame('operacion', $session->role);
        $this->assertSame('ruweb-cloud', $session->issuer);
        $this->assertSame(self::REASON, $session->reason);
        $this->assertNull($session->ticket);
        $this->assertEqualsWithDelta(7200, $session->started_at->diffInSeconds($session->expires_at), 2);

        $this->get(route('admin.dashboard'))->assertOk()->assertSee('data-support-bar', false)
            ->assertSee(__('support.bar', ['name' => 'Ana', 'email' => 'ana@rugertek.com', 'time' => $session->expires_at->timezone(config('app.timezone'))->format('H:i')], 'es'));
    }

    public function test_the_support_bar_names_the_operator_and_their_email(): void
    {
        $this->enterAsSupport();
        $expires = SupportSession::query()->sole()->expires_at->timezone(config('app.timezone'))->format('H:i');

        $this->get(route('admin.dashboard'))->assertOk()->assertSee('Soporte RügerTek – Ana (ana@rugertek.com) — vence '.$expires);
        // The client's admin never sees the bar, nor the operator's email in it.
        $this->post(route('admin.support.exit'));
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertDontSee('data-support-bar', false);
    }

    public function test_rejected_passes_answer_a_plain_404_and_never_log_or_store_the_pass(): void
    {
        $other = SupportPassIssuer::generateKey();
        $valid = $this->pass();
        [$payload, $signature] = explode('.', $valid);
        $tamperedPayload = rtrim(strtr(base64_encode(str_replace('"Ana"', '"Eve"', base64_decode(strtr($payload, '-_', '+/')))), '+/', '-_'), '=');
        $now = time();
        $cases = [
            'tampered payload' => $tamperedPayload.'.'.$signature,
            'foreign signing key' => $this->pass(key: $other),
            'other site' => $this->pass(['aud' => 'https://otro-sitio.com.py']),
            'expired' => $this->pass(['iat' => $now - 400, 'exp' => $now - 380]),
            'issued in the future' => $this->pass(['iat' => $now + 300, 'exp' => $now + 320]),
            'lifetime over 30 s' => $this->pass(['iat' => $now, 'exp' => $now + 31]),
            'v1 pass' => $this->pass(['v' => 1]),
            'missing reason' => $this->pass(['reason' => null]),
            'short reason' => $this->pass(['reason' => 'Revisar']),
            'long reason' => $this->pass(['reason' => str_repeat('Revisar el sitio. ', 30)]),
            'html in reason' => $this->pass(['reason' => '<b>Revisar</b> el catálogo de Meta']),
            'reason not a string' => $this->pass(['reason' => ['Revisar el catálogo de Meta']]),
            'bad ticket' => $this->pass(['ticket' => '<script>alert(1)</script>']),
            'foreign email' => $this->pass(email: 'ana@gmail.com'),
            'look-alike domain' => $this->pass(email: 'ana@rugertek.com.evil.io'),
            'unknown claim' => $this->pass(['admin' => true]),
            'wrong issuer' => $this->pass(['iss' => 'someone-else']),
            'unknown role' => $this->pass(['role' => 'root']),
            'session too long' => $this->pass(['session_ttl' => 86400]),
            'short jti' => $this->pass(['jti' => 'abc']),
            'malformed' => 'not-a-pass',
            'missing' => '',
        ];
        Log::spy();

        $i = 0;
        foreach ($cases as $label => $pass) {
            // One IP per case: the entry is throttled to 10 attempts a minute (test_the_entry_is_throttled).
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.(++$i)]);
            $this->enter($pass)->assertNotFound();
            $this->assertGuest();
            $this->assertSame(0, User::query()->count(), $label);
        }

        $this->assertSame(0, SupportSession::query()->count());
        $this->assertSame(0, NotFoundHit::query()->count(), 'The 404 monitor must not store the entry URL.');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => $message === 'Support pass rejected.' && isset($context['reason'], $context['ip']));
        $leaks = function (string $message, array $context = []) use ($cases): bool {
            $logged = $message.json_encode($context);
            foreach ($cases as $pass) {
                [$payload] = explode('.', $pass.'.');
                if (strlen($payload) > 20 && str_contains($logged, $payload)) {
                    return true;
                }
            }

            return false;
        };
        foreach (['warning', 'info', 'error', 'debug', 'notice'] as $level) {
            Log::shouldNotHaveReceived($level, $leaks);
        }
    }

    public function test_the_entry_is_throttled(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->enter('not-a-pass')->assertNotFound();
        }

        $this->enter($this->pass())->assertTooManyRequests();
        $this->assertGuest();
    }

    public function test_a_pass_works_only_once(): void
    {
        $pass = $this->pass();
        $this->enter($pass)->assertRedirect(route('admin.dashboard'));
        $this->post(route('admin.support.exit'));

        $this->enter($pass)->assertNotFound();
        $this->assertGuest();
        $this->assertSame(1, SupportSession::query()->count());
    }

    public function test_a_get_link_with_the_pass_neither_enters_nor_consumes_nor_logs_it(): void
    {
        $pass = $this->pass();
        Log::spy();

        $this->get('/_ruweb/support/enter?t='.$pass)
            ->assertStatus(405)
            ->assertHeader('Allow', 'POST')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee(__('support.use_console_title', [], 'es'));

        $this->assertGuest();
        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, SupportSession::query()->count());
        $this->assertSame(0, DB::table('support_pass_jtis')->count());
        $this->assertSame(0, NotFoundHit::query()->count(), 'The 404 monitor must not store the URL with the pass.');
        [$payload] = explode('.', $pass);
        foreach (['warning', 'info', 'error', 'debug', 'notice'] as $level) {
            Log::shouldNotHaveReceived($level, fn (string $message, array $context = []): bool => str_contains($message.json_encode($context), $payload));
        }

        // Not consumed: the same pass still enters by POST.
        $this->enter($pass)->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticated();
    }

    public function test_the_pass_is_read_from_the_body_only(): void
    {
        $pass = $this->pass();

        // In the query string of a POST it is ignored: the same rejection as a missing pass.
        $this->post('/_ruweb/support/enter?t='.$pass)->assertNotFound();
        $this->post('/_ruweb/support/enter')->assertNotFound();
        $this->post('/_ruweb/support/enter', ['t' => ['nested' => $pass]])->assertNotFound();
        $this->assertGuest();

        // It was never consumed, so it still enters from the body.
        $this->enter($pass)->assertRedirect(route('admin.dashboard'));
    }

    public function test_only_the_entry_skips_the_csrf_check(): void
    {
        // The HTTP kernel registers the `web` group on the router when it is built.
        app(HttpKernel::class);
        $router = app('router');
        $withoutCsrf = [];
        foreach (Route::getRoutes() as $route) {
            $middleware = $router->gatherRouteMiddleware($route);
            // Writes that run with the session cookie (stateless routes, e.g. webhooks or the broker handoff, have none).
            if ($route->methods() === ['GET', 'HEAD'] || ! in_array(StartSession::class, $middleware, true)) {
                continue;
            }
            if (! in_array(PreventRequestForgery::class, $middleware, true)) {
                $withoutCsrf[] = $route->getName() ?? $route->uri();
            }
        }

        $this->assertSame(['support.enter'], $withoutCsrf);
        $this->assertSame(['POST'], Route::getRoutes()->getByName('support.enter')->methods());
        $this->assertContains(PreventRequestForgery::class, $router->gatherRouteMiddleware(Route::getRoutes()->getByName('admin.support.exit')));

        // For real: the CSRF middleware without its unit-test bypass, and a cross-site POST as the console's page sends.
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $crossSite = ['Origin' => 'https://panel.rugertek.com', 'Sec-Fetch-Site' => 'cross-site'];
        $this->withHeaders($crossSite)->post('/_ruweb/support/enter', ['t' => $this->pass()])->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticated();
        $this->withHeaders($crossSite)->post(route('admin.support.exit'))->assertStatus(419);
        $this->assertAuthenticated();
    }

    public function test_without_a_public_key_the_feature_is_off(): void
    {
        config(['cms.support_access.public_keys' => null]);
        $this->enter($this->pass())->assertNotFound();

        config(['cms.support_access.public_keys' => 'not base64 !!']);
        $this->enter($this->pass())->assertNotFound();

        // A v1 (Ed25519) public key left in .env is not a valid key any more: the feature stays off.
        config(['cms.support_access.public_keys' => base64_encode(random_bytes(32))]);
        $this->enter($this->pass())->assertNotFound();

        $this->assertGuest();
        $this->assertSame(0, User::query()->count());
    }

    public function test_two_public_keys_allow_a_rotation_and_a_third_is_ignored(): void
    {
        $next = SupportPassIssuer::generateKey();
        $third = SupportPassIssuer::generateKey();
        // Current key as a JWK (Key Vault `key show`), next one as a PEM body (Key Vault `key download -e PEM`).
        config(['cms.support_access.public_keys' => SupportAccessKeys::publicJwk($this->privateKey).', '.SupportAccessKeys::publicPemBody($next).','.SupportAccessKeys::publicJwk($third)]);

        $this->enter($this->pass(key: $third))->assertNotFound();
        $this->enter($this->pass())->assertRedirect(route('admin.dashboard'));
        $this->post(route('admin.support.exit'));
        $this->enter($this->pass(key: $next))->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticated();

        // After the rotation only the next key remains: passes of the old one stop working at once.
        $this->post(route('admin.support.exit'));
        config(['cms.support_access.public_keys' => SupportAccessKeys::publicPemBody($next)]);
        $this->enter($this->pass())->assertNotFound();
        $this->enter($this->pass(key: $next))->assertRedirect(route('admin.dashboard'));
    }

    public function test_public_keys_are_accepted_as_jwk_or_pem_and_nothing_else(): void
    {
        $details = openssl_pkey_get_details($this->privateKey);
        $jwk = json_decode(SupportAccessKeys::publicJwk($this->privateKey), true);
        $armored = $details['key'];
        $accepted = [
            'jwk' => json_encode($jwk),
            'jwk as az keyvault key show prints it' => json_encode(['kid' => 'https://kv.vault.azure.net/keys/ruweb-support/abc', 'kty' => 'EC-HSM', 'key_ops' => ['sign', 'verify'], 'crv' => 'P-256', 'x' => $jwk['x'], 'y' => $jwk['y']]),
            'armored pem' => $armored,
            'pem with \\n escapes' => str_replace("\n", '\\n', trim($armored)),
            'pem body' => SupportAccessKeys::publicPemBody($this->privateKey),
        ];
        foreach ($accepted as $label => $value) {
            $this->assertNotNull(SupportAccessKeys::parsePublicKey($value), $label);
        }

        // An empty openssl.cnf: PHP builds for Windows ship without a default one (see SupportPassIssuer::generateKey()).
        $config = tempnam(sys_get_temp_dir(), 'ossl');
        $rsa = openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048, 'config' => $config]))['key'];
        @unlink($config);
        $rejected = [
            'ed25519 public key (v1)' => base64_encode(random_bytes(32)),
            'jwk of another curve' => json_encode(['kty' => 'EC', 'crv' => 'P-384', 'x' => $jwk['x'], 'y' => $jwk['y']]),
            'jwk with a private part' => json_encode($jwk + ['d' => $jwk['x']]),
            'jwk point off the curve' => json_encode(['kty' => 'EC', 'crv' => 'P-256', 'x' => $jwk['x'], 'y' => $jwk['x']]),
            'private key pem' => '-----BEGIN PRIVATE KEY-----'.SupportPassIssuer::privateKeyBody($this->privateKey).'-----END PRIVATE KEY-----',
            'garbage' => 'not a key',
            'rsa key' => $rsa,
        ];
        foreach ($rejected as $label => $value) {
            $this->assertNull(SupportAccessKeys::parsePublicKey($value), $label);
        }
        $this->assertSame(['{"a":1,"b":2}', 'abc'], SupportAccessKeys::splitKeys(' {"a":1,"b":2} , abc ,'));
    }

    public function test_the_jwk_printed_by_azure_cli_is_accepted(): void
    {
        $details = openssl_pkey_get_details($this->privateKey)['ec'];
        $x = str_pad($details['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['y'], 32, "\0", STR_PAD_LEFT);
        // Exactly what `az keyvault key show --query key -o json` prints with Azure CLI 2.90.0 (its key transformer and
        // JSON output run locally): every JsonWebKey member, the private ones null, `x`/`y` in STANDARD base64 with
        // padding (`+`, `/`, `=`), not base64url.
        $cli = json_encode([
            'crv' => 'P-256', 'd' => null, 'dp' => null, 'dq' => null, 'e' => null, 'k' => null, 'keyOps' => ['sign', 'verify'],
            'kid' => 'https://kv-ruweb-soporte.vault.azure.net/keys/ruweb-support-pass/0123456789abcdef0123456789abcdef',
            'kty' => 'EC-HSM', 'n' => null, 'p' => null, 'q' => null, 'qi' => null, 't' => null,
            'x' => base64_encode($x), 'y' => base64_encode($y),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $variants = [
            'az keyvault key show (pretty, standard base64 with padding)' => $cli,
            'the same on one line' => (string) json_encode(json_decode($cli, true), JSON_UNESCAPED_SLASHES),
            'standard base64 without padding' => json_encode(['kty' => 'EC', 'crv' => 'P-256', 'x' => rtrim(base64_encode($x), '='), 'y' => rtrim(base64_encode($y), '=')]),
            'base64url without padding' => json_encode(['kty' => 'EC', 'crv' => 'P-256', 'x' => SupportAccessKeys::base64UrlEncode($x), 'y' => SupportAccessKeys::base64UrlEncode($y)]),
            'base64url with padding' => json_encode(['kty' => 'EC', 'crv' => 'P-256', 'x' => strtr(base64_encode($x), '+/', '-_'), 'y' => strtr(base64_encode($y), '+/', '-_')]),
        ];
        $expected = openssl_pkey_get_details(openssl_pkey_get_public(openssl_pkey_get_details($this->privateKey)['key']))['key'];
        foreach ($variants as $label => $jwk) {
            $key = SupportAccessKeys::parsePublicKey($jwk);
            $this->assertNotNull($key, $label);
            $this->assertSame($expected, openssl_pkey_get_details($key)['key'], $label);
        }

        // With the CLI's JWK in RUWEB_SUPPORT_PUBLIC_KEYS (as .env holds it, on one line) a pass enters.
        config(['cms.support_access.public_keys' => $variants['the same on one line']]);
        $this->enter($this->pass())->assertRedirect(route('admin.dashboard'));

        // Normalizing does not loosen the checks.
        $rejected = [
            'private part with a value' => json_encode(['kty' => 'EC', 'crv' => 'P-256', 'x' => base64_encode($x), 'y' => base64_encode($y), 'd' => base64_encode($x)]),
            'x of 31 bytes' => json_encode(['kty' => 'EC', 'crv' => 'P-256', 'x' => base64_encode(substr($x, 1)), 'y' => base64_encode($y)]),
            'x of 33 bytes' => json_encode(['kty' => 'EC', 'crv' => 'P-256', 'x' => base64_encode("\0".$x), 'y' => base64_encode($y)]),
            'point off the curve' => json_encode(['kty' => 'EC', 'crv' => 'P-256', 'x' => base64_encode($x), 'y' => base64_encode($x)]),
            'other curve' => json_encode(['kty' => 'EC', 'crv' => 'P-384', 'x' => base64_encode($x), 'y' => base64_encode($y)]),
            'rsa kty' => json_encode(['kty' => 'RSA', 'crv' => 'P-256', 'x' => base64_encode($x), 'y' => base64_encode($y)]),
            'not base64' => json_encode(['kty' => 'EC', 'crv' => 'P-256', 'x' => '***'.base64_encode($x), 'y' => base64_encode($y)]),
            'too much padding' => json_encode(['kty' => 'EC', 'crv' => 'P-256', 'x' => base64_encode($x).'==', 'y' => base64_encode($y)]),
        ];
        foreach ($rejected as $label => $jwk) {
            $this->assertNull(SupportAccessKeys::parsePublicKey($jwk), $label);
        }
    }

    public function test_es256_signatures_use_the_key_vault_r_s_format(): void
    {
        $pass = $this->pass();
        [$payload, $signature] = explode('.', $pass);
        $raw = SupportAccessKeys::base64UrlDecode($signature);
        $this->assertSame(64, strlen($raw), 'JWS / Key Vault ES256 signatures are r||s, 64 bytes');
        $der = Es256Signature::rawToDer($raw);
        $this->assertSame(1, openssl_verify(SupportPassVerifier::SIGNING_CONTEXT.$payload, $der, openssl_pkey_get_details($this->privateKey)['key'], OPENSSL_ALGO_SHA256));
        $this->assertSame($raw, Es256Signature::derToRaw($der));

        // High bit set and leading zeros round-trip; a zero r or s is not a signature.
        $edge = "\0\0".str_repeat("\x81", 30).str_repeat("\xff", 32);
        $this->assertSame($edge, Es256Signature::derToRaw(Es256Signature::rawToDer($edge)));
        $this->assertNull(Es256Signature::rawToDer(str_repeat("\0", 32).str_repeat("\x01", 32)));
        $this->assertNull(Es256Signature::rawToDer(str_repeat("\x01", 63)));

        // The DER form itself (what a non-JWS signer would send) is not accepted: only the 64-byte form.
        $this->enter($payload.'.'.SupportAccessKeys::base64UrlEncode($der))->assertNotFound();
        $this->enter($pass)->assertRedirect(route('admin.dashboard'));
    }

    public function test_the_pass_expires_in_seconds_with_a_documented_clock_tolerance(): void
    {
        $this->freezeTime();
        $now = Carbon::now()->getTimestamp();
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.1']);
        $this->enter($this->pass(['iat' => $now, 'exp' => $now + 31]))->assertNotFound();
        // Exactly 30 s is fine, and so is a console clock 25 s behind or ahead.
        $this->enter($this->pass(['iat' => $now, 'exp' => $now + 30]))->assertRedirect(route('admin.dashboard'));
        $this->post(route('admin.support.exit'));
        $this->enter($this->pass(['iat' => $now - 50, 'exp' => $now - 25]))->assertRedirect(route('admin.dashboard'));
        $this->post(route('admin.support.exit'));
        $this->enter($this->pass(['iat' => $now + 25, 'exp' => $now + 50]))->assertRedirect(route('admin.dashboard'));
        $this->post(route('admin.support.exit'));
        // Beyond the tolerance (exp more than 30 s ago, iat more than 30 s ahead): rejected.
        $this->enter($this->pass(['iat' => $now - 61, 'exp' => $now - 31]))->assertNotFound();
        $this->enter($this->pass(['iat' => $now + 31, 'exp' => $now + 50]))->assertNotFound();
        $this->assertSame(3, SupportSession::query()->count());
    }

    public function test_the_support_account_is_created_once_and_reused(): void
    {
        $this->enter($this->pass())->assertRedirect();
        $this->post(route('admin.support.exit'));
        $this->enter(SupportPassIssuer::issue($this->privateKey, self::AUDIENCE, 'ruweb-cloud', 'ANA@rugertek.com', 'Ana María', self::REASON, 'desarrollo'))->assertRedirect();

        $this->assertSame(1, User::query()->count());
        $user = User::query()->sole();
        $this->assertSame('Soporte RügerTek – Ana María', $user->name);
        $this->assertTrue($user->can_manage_custom_code, 'desarrollo operators can manage custom code');
        $this->assertSame(2, SupportSession::query()->where('user_id', $user->id)->count());
    }

    public function test_an_ordinary_user_with_the_operator_email_is_never_reused(): void
    {
        $client = User::factory()->create(['email' => 'ana@rugertek.com', 'role' => 'editor', 'name' => 'Ana Cliente']);

        $this->enter($this->pass())->assertStatus(409)->assertSee('ana@rugertek.com');

        $this->assertGuest();
        $client->refresh();
        $this->assertFalse($client->is_support);
        $this->assertSame('editor', $client->role);
        $this->assertSame('Ana Cliente', $client->name);
        $this->assertSame(0, SupportSession::query()->count());
    }

    public function test_a_support_account_cannot_sign_in_with_a_password_or_reset_it(): void
    {
        $user = $this->enterAsSupport();
        $this->post(route('admin.support.exit'));
        $user->forceFill(['password' => Hash::make('a-known-password')])->save();

        $this->post(route('admin.login.submit'), ['login' => 'ana@rugertek.com', 'password' => 'a-known-password'])->assertSessionHasErrors('login');
        $this->assertGuest();

        Notification::fake();
        $this->post(route('admin.password.email'), ['email' => 'ana@rugertek.com'])->assertSessionHas('success');
        Notification::assertNothingSent();
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertFalse(Notification::hasSent($user, ResetPassword::class));
    }

    public function test_support_accounts_are_hidden_from_the_clients_user_management(): void
    {
        $support = $this->enterAsSupport();
        $this->post(route('admin.support.exit'));
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get(route('admin.users.index'))->assertOk()->assertDontSee('ana@rugertek.com');
        $this->actingAs($admin)->get(route('admin.users.edit', $support))->assertNotFound();
        $this->actingAs($admin)->put(route('admin.users.update', $support), ['name' => 'X', 'email' => 'x@example.com', 'role' => 'editor'])->assertNotFound();
        $this->actingAs($admin)->delete(route('admin.users.destroy', $support))->assertNotFound();
        $this->assertTrue($support->fresh()->is_support);
        $this->assertSame(1, User::query()->clientAccounts()->count());
    }

    public function test_the_support_session_expires_at_its_time_even_with_activity(): void
    {
        $this->enterAsSupport(ttl: 600);
        $this->travel(5)->minutes();
        $this->get(route('admin.dashboard'))->assertOk();
        $this->travel(6)->minutes();

        $this->get(route('admin.dashboard'))->assertForbidden()->assertSee(__('support.ended_title', [], 'es'));
        $this->assertGuest();
        $session = SupportSession::query()->sole();
        $this->assertSame('expired', $session->end_reason);
        $this->get(route('admin.dashboard'))->assertNotFound();
    }

    public function test_leaving_support_mode_closes_the_session(): void
    {
        $this->enterAsSupport();

        $this->post(route('admin.support.exit'))->assertRedirect(route('home'));

        $this->assertGuest();
        $session = SupportSession::query()->sole();
        $this->assertNotNull($session->ended_at);
        $this->assertSame('exit', $session->end_reason);
        $this->get(route('admin.dashboard'))->assertNotFound();
    }

    public function test_logout_also_closes_the_support_session_and_others_cannot_exit_support_mode(): void
    {
        $this->enterAsSupport();
        $this->post(route('admin.logout'));
        $this->assertSame('logout', SupportSession::query()->sole()->end_reason);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('admin.support.exit'))->assertNotFound();
        $this->assertAuthenticatedAs($admin);
    }

    public function test_writes_are_recorded_with_field_names_and_never_values(): void
    {
        $this->enterAsSupport();
        $secret = 'super-secret-value-'.bin2hex(random_bytes(6));

        $this->get(route('admin.settings.index'))->assertOk();
        $this->getJson(route('admin.dashboard'));
        $this->put(route('admin.settings.update'), [
            'settings' => ['site_name' => 'Tienda Nueva', 'smtp_password' => $secret],
            'api_token' => $secret,
            'card' => ['number' => $secret],
        ]);
        $this->post(route('admin.claude-mcp.api-key.generate'), ['password' => $secret])->assertForbidden();

        $audits = SupportAudit::query()->orderBy('id')->get();
        $this->assertSame(['GET', 'PUT', 'POST'], $audits->pluck('method')->all(), 'The background JSON GET is not a page view.');
        $this->assertSame('admin.settings.index', $audits[0]->route_name);
        $update = $audits[1];
        $this->assertSame('admin.settings.update', $update->route_name);
        $this->assertSame('/admin/settings', $update->path);
        $this->assertEqualsCanonicalizing(['settings.site_name', 'settings.smtp_password', 'api_token', 'card.number'], $update->changed_fields);
        $this->assertNotNull($update->status);
        $this->assertSame(403, $audits[2]->status);
        $this->assertSame(['password'], $audits[2]->changed_fields);

        $dump = json_encode(DB::table('support_audit')->get()).json_encode(DB::table('support_sessions')->get());
        $this->assertStringNotContainsString($secret, $dump);
        $this->assertStringNotContainsString('Tienda Nueva', $dump);
    }

    public function test_the_subject_of_a_write_is_recorded_with_its_name(): void
    {
        $this->enterAsSupport();
        $editor = User::factory()->create(['role' => 'editor', 'name' => 'Pedro Editor']);

        // Captured before the action runs: the deleted user keeps its name in the record.
        $this->delete(route('admin.users.destroy', $editor))->assertRedirect(route('admin.users.index'));

        $audit = SupportAudit::query()->where('method', 'DELETE')->sole();
        $this->assertSame('user', $audit->subject_type);
        $this->assertSame((string) $editor->id, $audit->subject_id);
        $this->assertSame('Pedro Editor', $audit->subject_label);
        $this->assertSame('Borró el usuario «Pedro Editor»', app(SupportActivitySummary::class)->describe($audit));
        $this->assertNull($editor->fresh());
    }

    public function test_the_client_admin_sees_the_activity_and_an_editor_does_not(): void
    {
        $this->enterAsSupport();
        $this->put(route('admin.settings.update'), ['settings' => ['site_name' => 'Otro nombre']]);
        $this->post(route('admin.support.exit'));
        $session = SupportSession::query()->sole();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.support-activity.index'))->assertOk()
            ->assertSee('ana@rugertek.com')->assertSee('Cambió los ajustes del sitio');
        $this->actingAs($admin)->get(route('admin.support-activity.show', $session->id))->assertOk()
            ->assertSee('settings.site_name')->assertDontSee('Otro nombre');

        $editor = User::factory()->create(['role' => 'editor']);
        $this->actingAs($editor)->get(route('admin.support-activity.index'))->assertForbidden();
        $this->actingAs($editor)->get(route('admin.support-activity.show', $session->id))->assertForbidden();
    }

    public function test_the_detail_says_vence_while_the_session_is_on_and_vencio_after(): void
    {
        $this->enterAsSupport();
        $session = SupportSession::query()->sole();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get(route('admin.support-activity.show', $session->id))->assertOk()
            ->assertSee('En curso')->assertSee('>Vence<', false)->assertDontSee('Venció');

        $this->travelTo($session->expires_at->copy()->addMinute());
        $this->actingAs($admin)->get(route('admin.support-activity.show', $session->id))->assertOk()
            ->assertSee('>Venció<', false)->assertDontSee('>Vence<', false);
    }

    public function test_support_activity_list_mcp_tool(): void
    {
        $this->enterAsSupport();
        $this->get(route('admin.dashboard'))->assertOk();
        $this->put(route('admin.settings.update'), ['settings' => ['site_name' => 'Otro nombre']]);
        $this->post(route('admin.support.exit'));
        $session = SupportSession::query()->sole();
        $admin = User::factory()->create(['role' => 'admin']);
        $rpc = fn (array $args = []) => $this->postJson('/mcp/rpc', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'support_activity_list', 'arguments' => $args]]);

        $this->withToken(McpApiKey::issue($admin, 'Read', 'read-only', null));
        $data = json_decode($rpc()->assertOk()->json('result.content.0.text'), true);
        $this->assertSame('ana@rugertek.com', $data['data'][0]['operator_email']);
        $this->assertSame('exit', $data['data'][0]['end_reason']);
        $change = collect($data['data'][0]['changes'])->firstWhere('route_name', 'admin.settings.update');
        $this->assertSame(['settings.site_name'], $change['changed_fields']);
        $this->assertStringNotContainsString('Otro nombre', json_encode($data));

        $detail = json_decode($rpc(['session_id' => $session->id])->assertOk()->json('result.content.0.text'), true);
        $this->assertContains('page_view', array_column($detail['data']['entries'], 'kind'));
        $this->getJson('/mcp/support-activity')->assertOk()->assertJsonPath('data.0.id', $session->id);

        $editor = User::factory()->create(['role' => 'editor']);
        $this->withToken(McpApiKey::issue($editor, 'Editor', 'full', null));
        $rpc()->assertOk()->assertJsonPath('error.code', -32003);
    }

    public function test_support_accounts_cannot_use_mcp_keys(): void
    {
        $support = $this->enterAsSupport();
        $this->post(route('admin.support.exit'));
        $token = McpApiKey::issue($support, 'Leftover', 'full', null);

        $this->withToken($token)->getJson('/mcp/support-activity')->assertUnauthorized();
    }

    public function test_issue_pass_command_works_locally_and_refuses_in_production(): void
    {
        config(['cms.support_access.dev_private_key' => SupportPassIssuer::privateKeyBody($this->privateKey)]);
        $this->artisan('support:issue-pass', ['email' => 'ana@rugertek.com', '--name' => 'Ana', '--ttl' => 900, '--reason' => self::REASON, '--ticket' => 'TK-1234'])
            ->expectsOutputToContain(self::AUDIENCE.'/_ruweb/support/enter')
            ->expectsOutputToContain(storage_path('app/support-pass.html'))
            ->assertSuccessful();
        // A local page that POSTs the pass in the body, as the console does: the pass is never printed as a URL.
        $page = (string) file_get_contents(storage_path('app/support-pass.html'));
        @unlink(storage_path('app/support-pass.html'));
        $this->assertStringContainsString('<form method="post" action="'.self::AUDIENCE.'/_ruweb/support/enter">', $page);
        $this->assertMatchesRegularExpression('/<input type="hidden" name="t" value="[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{86}">/', $page);
        $this->assertStringNotContainsString('?t=', $page);
        $this->artisan('support:issue-pass', ['email' => 'ana@rugertek.com'])
            ->expectsOutputToContain('--reason is required')
            ->assertFailed();
        $this->artisan('support:issue-pass', ['email' => 'ana@rugertek.com', '--reason' => self::REASON, '--ticket' => 'no spaces allowed'])->assertFailed();

        $this->app['env'] = 'production';
        $this->artisan('support:issue-pass', ['email' => 'ana@rugertek.com'])->assertFailed();
        $this->artisan('support:keypair')->assertFailed();
    }

    public function test_issue_pass_command_needs_the_development_key(): void
    {
        config(['cms.support_access.dev_private_key' => null]);
        $this->artisan('support:issue-pass', ['email' => 'ana@rugertek.com'])->assertFailed();
        $this->artisan('support:keypair')->expectsOutputToContain('RUWEB_SUPPORT_PUBLIC_KEYS=\'{"kty":"EC","crv":"P-256"')->assertSuccessful();
    }

    public function test_prune_keeps_the_retention_period(): void
    {
        $this->enterAsSupport();
        $this->post(route('admin.support.exit'));
        config(['cms.support_access.retention_days' => 30]);

        $this->artisan('support:prune')->assertSuccessful();
        $this->assertSame(1, SupportSession::query()->count());

        $this->travel(31)->days();
        $this->artisan('support:prune')->assertSuccessful();
        $this->assertSame(0, SupportSession::query()->count());
        $this->assertSame(0, SupportAudit::query()->count());
        $this->assertSame(0, DB::table('support_pass_jtis')->count());
        $this->assertSame(1, User::query()->where('is_support', true)->count());
    }

    public function test_the_reason_and_ticket_are_stored_and_shown_to_the_client(): void
    {
        $this->enter($this->pass(ticket: 'TK-1234'))->assertRedirect(route('admin.dashboard'));
        $this->post(route('admin.support.exit'));
        $session = SupportSession::query()->sole();
        $this->assertSame(self::REASON, $session->reason);
        $this->assertSame('TK-1234', $session->ticket);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.support-activity.index'))->assertOk()
            ->assertSee('Motivo: '.self::REASON)->assertSee('Ticket TK-1234');
        $this->actingAs($admin)->get(route('admin.support-activity.show', $session->id))->assertOk()
            ->assertSee(self::REASON)->assertSee('Ticket TK-1234');
    }

    public function test_line_breaks_in_the_reason_are_collapsed(): void
    {
        $this->enter($this->pass(['reason' => "Revisar el catálogo\n  de Meta\tque no sincroniza"]))->assertRedirect();

        $this->assertSame('Revisar el catálogo de Meta que no sincroniza', SupportSession::query()->sole()->reason);
    }

    public function test_a_client_admin_turns_support_access_off_and_on(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Laura Dueña']);
        $this->actingAs($admin)->get(route('admin.support-activity.index'))->assertOk()
            ->assertSee('Permitir acceso de soporte de RügerTek')->assertSee('Activado')
            ->assertSee(route('admin.support-activity.access'), false);

        // Without the confirmation nothing changes.
        $this->actingAs($admin)->post(route('admin.support-activity.access'), ['allowed' => 0])->assertSessionHasErrors('confirm');
        $this->assertSame(0, DB::table('support_access_changes')->count());

        $this->actingAs($admin)->post(route('admin.support-activity.access'), ['allowed' => 0, 'confirm' => 1])
            ->assertRedirect(route('admin.support-activity.index'))->assertSessionHas('success');
        $change = DB::table('support_access_changes')->sole();
        $this->assertFalse((bool) $change->allowed);
        $this->assertSame($admin->id, (int) $change->user_id);
        $this->assertSame('Laura Dueña', $change->user_name);
        $this->actingAs($admin)->get(route('admin.support-activity.index'))->assertOk()
            ->assertSee('Desactivado')->assertSee('Lo desactivó Laura Dueña el');

        auth()->guard('web')->logout();
        $this->enter($this->pass())->assertNotFound();
        $this->assertGuest();
        $this->assertSame(0, SupportSession::query()->count());

        $this->actingAs($admin)->post(route('admin.support-activity.access'), ['allowed' => 1, 'confirm' => 1])->assertRedirect();
        auth()->guard('web')->logout();
        $this->enter($this->pass())->assertRedirect(route('admin.dashboard'));
    }

    public function test_turning_it_off_closes_an_open_support_session_on_its_next_request(): void
    {
        $this->enterAsSupport();
        $this->get(route('admin.dashboard'))->assertOk();
        // Another administrator, in another browser, turns it off.
        DB::table('support_access_changes')->insert(['allowed' => false, 'user_id' => null, 'user_name' => 'Laura', 'changed_at' => now()]);

        $this->get(route('admin.settings.index'))->assertForbidden()
            ->assertSee(__('support.ended_disabled_body', [], 'es'));
        $this->assertGuest();
        $session = SupportSession::query()->sole();
        $this->assertSame('disabled', $session->end_reason);
        $this->assertNotNull($session->ended_at);
    }

    public function test_turning_it_off_from_the_panel_closes_open_sessions_at_once(): void
    {
        $this->enterAsSupport();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post(route('admin.support-activity.access'), ['allowed' => 0, 'confirm' => 1])
            ->assertSessionHas('success', trans_choice('support.access.turned_off', 1, ['count' => 1], 'es'));

        $this->assertSame('disabled', SupportSession::query()->sole()->end_reason);
        $this->actingAs($admin)->get(route('admin.support-activity.show', SupportSession::query()->sole()->id))->assertOk()->assertSee('Se desactivó el acceso de soporte', false);
    }

    public function test_a_session_whose_time_already_ran_out_is_closed_as_expired_not_as_disabled_or_logout(): void
    {
        $this->enterAsSupport(ttl: 600);
        $this->travel(20)->minutes();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post(route('admin.support-activity.access'), ['allowed' => 0, 'confirm' => 1])
            ->assertSessionHas('success', trans_choice('support.access.turned_off', 0, ['count' => 0], 'es'));

        $session = SupportSession::query()->sole();
        $this->assertSame('expired', $session->end_reason);
        $this->assertTrue($session->ended_at->equalTo($session->expires_at));
        $this->assertSame(10, $session->durationMinutes());

        // The same when a new pass opens in the browser after the old session's time ran out: not «replaced».
        $this->post(route('admin.support-activity.access'), ['allowed' => 1, 'confirm' => 1]);
        $this->post(route('admin.logout'));
        $this->enterAsSupport(ttl: 600);
        $this->travel(20)->minutes();
        $this->enterAsSupport(ttl: 600);
        [$old, $new] = SupportSession::query()->orderBy('id')->get()->slice(1)->values()->all();
        $this->assertSame('expired', $old->end_reason);
        $this->assertTrue($old->ended_at->equalTo($old->expires_at));
        $this->assertNull($new->ended_at);
    }

    public function test_a_write_the_form_rejected_is_recorded_as_not_applied(): void
    {
        $this->enterAsSupport();

        $this->put(route('admin.analytics.update'), ['meta_pixel_id' => 'no-es-un-numero'])->assertRedirect()->assertSessionHasErrors('meta_pixel_id');
        // Right after: the earlier errors are still in the session, but this request flashed none.
        $this->put(route('admin.analytics.update'), ['meta_pixel_id' => '123456'])->assertRedirect()->assertSessionHasNoErrors();

        [$rejected, $saved] = SupportAudit::query()->orderBy('id')->get()->all();
        $summary = app(SupportActivitySummary::class);
        $this->assertSame(422, $rejected->status);
        $this->assertStringEndsWith(__('support.summary.not_applied', ['status' => 422], 'es'), $summary->describe($rejected));
        $this->assertSame(302, $saved->status);
        $this->assertSame(__('support.summary.screens.analytics', [], 'es'), $summary->describe($saved));
    }

    public function test_truncation_is_reported_only_past_the_limit(): void
    {
        $this->enterAsSupport();
        $this->post(route('admin.support.exit'));
        $session = SupportSession::query()->sole();
        $row = fn (int $i) => ['session_id' => $session->id, 'at' => now(), 'method' => 'GET', 'route_name' => 'admin.dashboard', 'path' => '/admin', 'status' => 200];
        DB::table('support_audit')->insert(array_map($row, range(1, McpSupportActivityController::ENTRIES_MAX - DB::table('support_audit')->count())));
        $admin = User::factory()->create(['role' => 'admin']);
        $this->withToken(McpApiKey::issue($admin, 'Read', 'read-only', null));

        $this->getJson('/mcp/support-activity?session_id='.$session->id)->assertOk()
            ->assertJsonCount(McpSupportActivityController::ENTRIES_MAX, 'data.entries')
            ->assertJsonPath('data.entries_truncated', false);
        DB::table('support_audit')->insert($row(0));
        $this->getJson('/mcp/support-activity?session_id='.$session->id)->assertOk()
            ->assertJsonCount(McpSupportActivityController::ENTRIES_MAX, 'data.entries')
            ->assertJsonPath('data.entries_truncated', true);
    }

    public function test_a_support_account_cannot_change_the_switch(): void
    {
        $this->enterAsSupport();

        $this->get(route('admin.support-activity.index'))->assertOk()
            ->assertSee('Solo un administrador del sitio puede cambiar esto')
            ->assertDontSee(route('admin.support-activity.access'), false);
        $this->post(route('admin.support-activity.access'), ['allowed' => 0, 'confirm' => 1])->assertForbidden();
        $this->post(route('admin.support-activity.access'), ['allowed' => 1, 'confirm' => 1])->assertForbidden();

        $this->assertSame(0, DB::table('support_access_changes')->count());
        $attempt = SupportAudit::query()->where('route_name', 'admin.support-activity.access')->firstOrFail();
        $this->assertSame(403, $attempt->status);
        $this->assertAuthenticated();
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, mixed>}> */
    public static function blockedInSupportMode(): array
    {
        return [
            'own email' => ['PUT', 'admin.profile.information.update', [], ['name' => 'Ana', 'email' => 'ana@gmail.com']],
            'own password' => ['PUT', 'admin.profile.password.update', [], ['password' => 'Una-clave-larga-123', 'password_confirmation' => 'Una-clave-larga-123']],
            'two-factor enable' => ['POST', 'admin.two-factor.enable', [], []],
            'two-factor confirm' => ['POST', 'admin.two-factor.confirm', [], ['code' => '123456']],
            'two-factor disable' => ['DELETE', 'admin.two-factor.disable', [], []],
            'two-factor recovery codes' => ['POST', 'admin.two-factor.recovery', [], []],
            'MCP key' => ['POST', 'admin.claude-mcp.api-key.generate', [], ['name' => 'Para después', 'scope' => 'full']],
            'new feed token' => ['POST', 'admin.connectors.rotate', ['connector' => 'meta'], []],
            'preview link of a draft' => ['POST', 'admin.editorial.share', ['type' => 'pages', 'id' => 1], ['hours' => 168]],
            'download a snapshot (every password hash)' => ['POST', 'admin.developer-tools.download', [], []],
            'upload a snapshot' => ['POST', 'admin.developer-tools.upload', [], []],
        ];
    }

    #[DataProvider('blockedInSupportMode')]
    public function test_support_mode_cannot_create_lasting_credentials(string $method, string $name, array $parameters, array $data): void
    {
        $client = User::factory()->create(['role' => 'editor', 'email' => 'cliente@cliente.com.py']);
        $this->enterAsSupport();
        $parameters = array_map(fn ($value) => $value === 'client' ? $client->id : $value, $parameters);
        $before = [User::query()->count(), McpApiKey::query()->count(), DB::table('connectors')->count(), DB::table('editorial_preview_links')->count()];

        $this->assertContains($name, EnforceSupportSession::BLOCKED_ROUTES);
        $this->call($method, route($name, $parameters), $data)
            ->assertForbidden()
            ->assertSee(__('support.blocked_title', [], 'es'))
            ->assertSee(__('support.credentials_blocked', [], 'es'));

        $this->assertSame($before, [User::query()->count(), McpApiKey::query()->count(), DB::table('connectors')->count(), DB::table('editorial_preview_links')->count()]);
        $client->refresh();
        $this->assertSame(['editor', 'cliente@cliente.com.py'], [$client->role, $client->email]);
        $attempt = SupportAudit::query()->where('route_name', $name)->sole();
        $this->assertSame(403, $attempt->status);
        $this->assertAuthenticated();
        // The client reads the attempt as blocked in Admin > Actividad de soporte.
        $line = app(SupportActivitySummary::class)->describe($attempt);
        $this->assertStringEndsWith(__('support.summary.blocked', [], 'es'), $line);
        // In words, not «PUT /admin/profile/information» (seen in the browser test of 2026-12-01).
        $this->assertDoesNotMatchRegularExpression('/^(GET|POST|PUT|PATCH|DELETE) \//', $line);
    }

    public function test_only_a_management_pass_restores_a_snapshot_in_support_mode(): void
    {
        $restore = route('admin.developer-tools.restore', ['token' => str_repeat('a', 40)]);
        $this->assertContains('admin.developer-tools.restore', EnforceSupportSession::MANAGEMENT_ROUTES);
        $this->assertNotContains('admin.developer-tools.restore', EnforceSupportSession::BLOCKED_ROUTES);

        // Operación: the blocked page, recorded as a 403.
        $this->enterAsSupport();
        $this->post($restore)->assertForbidden()->assertSee(__('support.credentials_blocked', [], 'es'));
        $this->assertSame(403, SupportAudit::query()->where('route_name', 'admin.developer-tools.restore')->sole()->status);
        $this->post(route('admin.support.exit'));

        // Gerencia: reaches the controller (here, no archive is pending under that token) and is recorded.
        $this->enter($this->pass(role: 'gerencia'))->assertRedirect(route('admin.dashboard'));
        $this->assertSame('gerencia', SupportSession::query()->latest('id')->firstOrFail()->role);
        $this->post($restore)->assertRedirect()->assertSessionHas('error', __('admin.snapshot_pending_missing'));
        $attempts = SupportAudit::query()->where('route_name', 'admin.developer-tools.restore')->orderBy('id')->pluck('status')->all();
        $this->assertSame(403, $attempts[0]);
        $this->assertNotSame(403, $attempts[1]);
        // The refused attempt reads as refused by support mode, not as a failed request; the role reads in words.
        $refused = SupportAudit::query()->where('route_name', 'admin.developer-tools.restore')->orderBy('id')->firstOrFail();
        $this->assertStringEndsWith(__('support.summary.blocked', [], 'es'), app(SupportActivitySummary::class)->describe($refused));
        $this->assertSame('Gerencia', __('support.roles.gerencia', [], 'es'));
        $this->assertSame('Management', __('support.roles.gerencia', [], 'en'));
    }

    public function test_custom_code_follows_the_role_of_each_support_session(): void
    {
        // Browser A: Operación. Browser B, later: Desarrollo, which writes the shared account's flag.
        $user = $this->enterAsSupport();
        $operations = SupportSession::query()->sole();
        $this->flushSession();
        $this->enter($this->pass(role: 'desarrollo'))->assertRedirect(route('admin.dashboard'));
        $development = SupportSession::query()->latest('id')->firstOrFail();
        $this->assertNull($operations->fresh()->ended_at);
        $this->assertTrue($user->fresh()->can_manage_custom_code);

        $this->actingAs($user->fresh())->withSession([SupportSessions::SESSION_KEY => $operations->id])
            ->get(route('admin.custom-code.index'))->assertForbidden();
        $this->actingAs($user->fresh())->withSession([SupportSessions::SESSION_KEY => $development->id])
            ->get(route('admin.custom-code.index'))->assertOk();
    }

    public function test_only_a_development_session_grants_custom_code(): void
    {
        Mail::fake();
        $client = User::factory()->create(['role' => 'admin', 'name' => 'Dueña', 'email' => 'duena@cliente.test']);
        $this->enterAsSupport();

        // Operación: no checkbox, and a forged field is refused on create and on edit.
        $this->get(route('admin.users.create'))->assertOk()->assertDontSee('name="can_manage_custom_code"', false);
        $this->get(route('admin.users.edit', $client))->assertOk()->assertDontSee('name="can_manage_custom_code"', false);
        $this->post(route('admin.users.store'), ['name' => 'Laura', 'username' => 'laura', 'email' => 'laura@cliente.test', 'role' => 'admin', 'can_manage_custom_code' => '1'])
            ->assertSessionHasErrors('can_manage_custom_code');
        $this->assertFalse(User::query()->where('email', 'laura@cliente.test')->exists());
        $this->put(route('admin.users.update', $client), ['name' => 'Dueña', 'email' => 'duena@cliente.test', 'role' => 'admin', 'can_manage_custom_code' => '1'])
            ->assertSessionHasErrors('can_manage_custom_code');
        $this->assertFalse((bool) $client->fresh()->can_manage_custom_code);
        $this->put(route('admin.users.update', $client), ['name' => 'Dueña Pérez', 'email' => 'duena@cliente.test', 'role' => 'admin'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Dueña Pérez', $client->fresh()->name);
        $this->post(route('admin.support.exit'));
        auth()->guard('web')->logout();

        // Desarrollo: the checkbox is there and the grant goes through.
        $this->enter($this->pass(role: 'desarrollo'))->assertRedirect(route('admin.dashboard'));
        $this->get(route('admin.users.edit', $client))->assertOk()->assertSee('name="can_manage_custom_code"', false);
        $this->put(route('admin.users.update', $client), ['name' => 'Dueña Pérez', 'email' => 'duena@cliente.test', 'role' => 'admin', 'can_manage_custom_code' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertTrue((bool) $client->fresh()->can_manage_custom_code);
        // RUWEB_SUPPORT_ALERT_EMAIL empty: nothing is mailed, the action is still recorded.
        Mail::assertNotSent(SupportActionAlert::class);
        $this->assertSame([['action' => 'custom_code_granted', 'name' => 'Dueña Pérez', 'email' => 'duena@cliente.test']],
            SupportAudit::query()->whereNotNull('actions')->sole()->actions);
    }

    private function seedSettings(): void
    {
        foreach (SettingDefaults::all() as $setting) {
            Setting::updateOrCreate(['key' => $setting['key']], $setting);
        }
        Setting::clearCache();
    }

    public function test_sensitive_support_actions_reach_rugertek_and_read_in_the_client_notice(): void
    {
        $this->seedSettings();
        Mail::fake();
        Notification::fake();
        // The server's own mail (.env), never the one in Admin > Email.
        config(['cms.support_access.alert_email' => 'seguridad@rugertek.com', 'cms.support_access.alert_mailer' => 'ses']);
        $editor = User::factory()->create(['role' => 'editor', 'name' => 'Pedro', 'email' => 'pedro@cliente.test']);
        $this->enterAsSupport();

        $this->post(route('admin.users.store'), ['name' => 'Laura', 'username' => 'laura', 'email' => 'laura@cliente.test', 'role' => 'admin'])
            ->assertSessionHasNoErrors();
        $this->put(route('admin.users.update', $editor), ['name' => 'Pedro', 'email' => 'pedro@cliente.test', 'role' => 'admin'])
            ->assertSessionHasNoErrors();
        $this->post(route('admin.users.password-reset', $editor))->assertRedirect();
        $this->put(route('admin.email.update'), ['settings' => ['mail_from_name' => 'Tienda Nueva', 'brevo_api_key' => 'xkeysib-secreto-123']])
            ->assertSessionHasNoErrors();
        // Saving without changing anything is not an action.
        $this->put(route('admin.email.update'), ['settings' => ['mail_from_name' => 'Tienda Nueva']])->assertSessionHasNoErrors();
        // Editing a name only is not one either.
        $this->put(route('admin.users.update', $editor), ['name' => 'Pedro Gómez', 'email' => 'pedro@cliente.test', 'role' => 'admin'])
            ->assertSessionHasNoErrors();

        $expected = [
            'Creó el usuario Laura (laura@cliente.test), con rol de administrador.',
            'Le dio el rol de administrador a Pedro (pedro@cliente.test).',
            'Le mandó a Pedro (pedro@cliente.test) un enlace para cambiar la contraseña.',
            'Cambió la configuración de correo del sitio (nombre del remitente, clave de Brevo).',
        ];
        Mail::assertSent(SupportActionAlert::class, 4);
        $alerts = Mail::sent(SupportActionAlert::class)->values();
        foreach ($alerts as $i => $alert) {
            $this->assertTrue($alert->hasTo('seguridad@rugertek.com'));
            $html = $alert->render();
            $this->assertStringContainsString(e($expected[$i]), $html);
            $this->assertStringContainsString('ana@rugertek.com', $html);
            $this->assertStringContainsString(e(self::REASON), $html);
            $this->assertStringNotContainsString('xkeysib-secreto-123', $html);
        }
        $this->assertStringNotContainsString('xkeysib-secreto-123', (string) json_encode(SupportAudit::query()->pluck('actions')));

        // The client reads it as a service record on the home notice: no action asked of them.
        $this->post(route('admin.support.exit'));
        $admin = User::factory()->create(['role' => 'admin']);
        $response = $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('data-support-notice-actions', false)
            ->assertSee('Lo que hizo soporte:');
        foreach ($expected as $line) {
            $response->assertSee($line);
        }
    }

    public function test_the_email_settings_alert_leaves_with_the_settings_in_use_before_the_change(): void
    {
        $this->seedSettings();
        // A server mailer that really delivers (not log/array), so the message goes through Laravel's sending events.
        Mail::extend('probe', fn () => new NullTransport);
        config(['cms.support_access.alert_email' => 'seguridad@rugertek.com', 'mail.mailers.probe' => ['transport' => 'probe'], 'cms.support_access.alert_mailer' => 'probe']);
        $before = (string) Setting::get('mail_from_name');
        $this->assertNotSame('Tienda Nueva', $before);
        $seen = [];
        Event::listen(MessageSending::class, function () use (&$seen): void {
            $seen[] = (string) Setting::get('mail_from_name');
        });
        $this->enterAsSupport();

        $this->put(route('admin.email.update'), ['settings' => ['mail_from_name' => 'Tienda Nueva']])->assertSessionHasNoErrors();

        $this->assertSame([$before], $seen);
        $this->assertSame('Tienda Nueva', Setting::get('mail_from_name'));
    }

    public function test_each_settings_screen_saves_only_its_own_settings_and_never_the_email_ones(): void
    {
        $this->seedSettings();
        Mail::fake();
        config(['cms.support_access.alert_email' => 'seguridad@rugertek.com', 'cms.support_access.alert_mailer' => 'ses']);
        $this->enterAsSupport();
        $mail = ['mail_enabled' => '1', 'mail_provider' => 'smtp', 'smtp_host' => 'smtp.soporte.test', 'smtp_port' => '2526', 'brevo_api_key' => 'xkeysib-otro-123', 'mail_from_address' => 'otro@soporte.test'];

        $this->put(route('admin.settings.update'), ['settings' => $mail + ['site_name' => 'Otro nombre', 'header_cta_label' => 'Desde Ajustes', 'footer_copyright' => 'Desde Ajustes']])->assertSessionHasNoErrors();
        $this->put(route('admin.header.update'), ['settings' => $mail + ['header_cta_label' => 'Escribinos', 'footer_copyright' => 'Desde Encabezado', 'site_name' => 'Desde Encabezado']])->assertSessionHasNoErrors();
        $this->put(route('admin.footer.update'), ['settings' => $mail + ['footer_copyright' => '© Tienda', 'header_cta_label' => 'Desde Pie', 'site_name' => 'Desde Pie']])->assertSessionHasNoErrors();
        Setting::clearCache();

        $this->assertSame('Otro nombre', Setting::get('site_name'));
        $this->assertSame('Escribinos', Setting::get('header_cta_label'));
        $this->assertSame('© Tienda', strip_tags((string) Setting::get('footer_copyright')));
        $this->assertSame('', (string) Setting::get('smtp_host'));
        $this->assertSame('brevo', Setting::get('mail_provider'));
        $this->assertSame('', (string) Setting::get('brevo_api_key'));
        Mail::assertNotSent(SupportActionAlert::class);
    }

    public function test_any_save_of_the_email_settings_in_support_mode_is_reported_before_it_is_saved(): void
    {
        $this->seedSettings();
        Mail::fake();
        config(['cms.support_access.alert_email' => 'seguridad@rugertek.com', 'cms.support_access.alert_mailer' => 'ses']);
        $operator = $this->enterAsSupport();
        // Whatever path reaches the shared save (an MCP tool, a payments screen, a screen added later), as the
        // middleware leaves the support session on the request.
        request()->attributes->set('support_session', SupportSession::query()->sole());

        app(SettingOperations::class)->persist($operator, ['smtp_host' => 'smtp.soporte.test', 'mail_from_name' => (string) Setting::get('mail_from_name'), 'site_name' => 'Otro']);

        Mail::assertSent(SupportActionAlert::class, fn (SupportActionAlert $alert): bool => $alert->entry['action'] === SupportSensitiveActions::MAIL_CHANGED && $alert->entry['fields'] === ['smtp_host']);
        $this->assertSame([['action' => SupportSensitiveActions::MAIL_CHANGED, 'fields' => ['smtp_host'], 'alert' => 'sent']], request()->attributes->get(SupportSensitiveActions::ATTRIBUTE));
        $this->assertSame('smtp.soporte.test', Setting::get('smtp_host'));
    }

    public function test_the_alert_leaves_by_the_servers_own_mail_not_the_one_support_sets_in_the_panel(): void
    {
        $this->seedSettings();
        // What the deployment's .env says, kept on boot before the panel settings are applied.
        config(['cms.support_access.alert_email' => 'seguridad@rugertek.com', 'mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.servidor.test', 'mail.mailers.smtp.port' => 587, 'mail.from.address' => 'avisos@servidor.test']);
        app(MailSettings::class)->apply();
        Mail::fake();
        Notification::fake();
        $editor = User::factory()->create(['role' => 'editor', 'name' => 'Pedro', 'email' => 'pedro@cliente.test']);
        $this->enterAsSupport();

        $this->put(route('admin.email.update'), ['settings' => ['mail_enabled' => '1', 'mail_provider' => 'smtp', 'smtp_host' => 'smtp.soporte.test', 'smtp_port' => '2526', 'smtp_encryption' => 'tls', 'mail_from_address' => 'otro@soporte.test']])
            ->assertSessionHasNoErrors();
        // The next request boots with the panel settings: the site's own email now goes to support's server.
        app(MailSettings::class)->apply();
        $this->assertSame('smtp.soporte.test', config('mail.mailers.smtp.host'));
        $this->post(route('admin.users.password-reset', $editor))->assertRedirect();

        $alerts = Mail::sent(SupportActionAlert::class)->values();
        $this->assertCount(2, $alerts);
        foreach ($alerts as $alert) {
            $this->assertSame('ruweb_server_smtp', $alert->mailer);
            $this->assertSame('avisos@servidor.test', $alert->from[0]['address'] ?? null);
        }
        $this->assertSame('smtp.servidor.test', config('mail.mailers.ruweb_server_smtp.host'));
        $this->assertSame(587, config('mail.mailers.ruweb_server_smtp.port'));
    }

    public function test_without_mail_of_its_own_on_the_server_the_alert_is_a_visible_error(): void
    {
        $this->seedSettings();
        Mail::fake();
        Notification::fake();
        Log::spy();
        config(['cms.support_access.alert_email' => 'seguridad@rugertek.com', 'mail.default' => 'log', 'mail.mailers.brevo.key' => '']);
        // The client's panel email works, but it does not count: support can change it.
        foreach (['mail_enabled' => '1', 'mail_provider' => 'smtp', 'smtp_host' => 'smtp.cliente.test', 'smtp_port' => '587'] as $key => $value) {
            Setting::set($key, $value);
        }
        Setting::clearCache();
        $editor = User::factory()->create(['role' => 'editor', 'name' => 'Pedro', 'email' => 'pedro@cliente.test']);
        $this->enterAsSupport();

        $this->post(route('admin.users.password-reset', $editor))->assertRedirect();

        Mail::assertNotSent(SupportActionAlert::class);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'RUWEB_SUPPORT_ALERT_MAILER'))->once();
        $this->assertSame('no_server_mail', SupportAudit::query()->whereNotNull('actions')->sole()->actions[0]['alert']);
        $session = SupportSession::query()->sole();
        $this->get(route('admin.support-activity.show', $session->id))->assertOk()
            ->assertSee('Le mandó a Pedro (pedro@cliente.test) un enlace para cambiar la contraseña.')
            ->assertSee('El aviso por correo a RügerTek no salió: el servidor no tiene un correo propio configurado.');

        // Laravel's placeholder SMTP or an explicit log mailer are no mail of its own either.
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 2525]);
        $this->assertNull(app(MailSettings::class)->alertMailer());
        config(['mail.mailers.smtp.host' => 'smtp.servidor.test', 'mail.mailers.smtp.port' => 587]);
        $this->assertSame('ruweb_server_smtp', app(MailSettings::class)->alertMailer());
        config(['cms.support_access.alert_mailer' => 'log']);
        $this->assertNull(app(MailSettings::class)->alertMailer());
    }

    public function test_what_support_does_after_the_client_closed_the_notice_shows_it_again(): void
    {
        $this->seedSettings();
        Mail::fake();
        Notification::fake();
        $admin = User::factory()->create(['role' => 'admin']);
        $editor = User::factory()->create(['role' => 'editor', 'name' => 'Pedro', 'email' => 'pedro@cliente.test']);
        $this->enterAsSupport();
        $this->post(route('admin.users.password-reset', $editor))->assertRedirect();

        // The client reads the notice and closes it while the support session is still open.
        $this->travel(1)->minutes();
        app(SupportNotices::class)->dismiss($admin);
        $this->travel(1)->minutes();
        $this->put(route('admin.users.update', $editor), ['name' => 'Pedro', 'email' => 'pedro@cliente.test', 'role' => 'admin'])->assertSessionHasNoErrors();
        $this->post(route('admin.support.exit'));

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('data-support-notice', false)
            ->assertSee('Le dio el rol de administrador a Pedro (pedro@cliente.test).')
            ->assertDontSee('un enlace para cambiar la contraseña');

        // Closed again with nothing new: it stays closed.
        $this->travel(1)->minutes();
        app(SupportNotices::class)->dismiss($admin);
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertDontSee('data-support-notice', false);
    }

    public function test_sensitive_actions_show_in_support_activity_and_in_the_mcp_tool(): void
    {
        $this->seedSettings();
        Mail::fake();
        Notification::fake();
        config(['cms.support_access.alert_email' => 'seguridad@rugertek.com', 'cms.support_access.alert_mailer' => 'ses']);
        $editor = User::factory()->create(['role' => 'editor', 'name' => 'Pedro', 'email' => 'pedro@cliente.test']);
        $this->enterAsSupport();
        $this->post(route('admin.users.password-reset', $editor))->assertRedirect();
        $this->put(route('admin.email.update'), ['settings' => ['brevo_api_key' => 'xkeysib-secreto-456']])->assertSessionHasNoErrors();
        $this->post(route('admin.support.exit'));
        $session = SupportSession::query()->sole();
        $admin = User::factory()->create(['role' => 'admin']);
        $reset = 'Le mandó a Pedro (pedro@cliente.test) un enlace para cambiar la contraseña.';
        $mail = 'Cambió la configuración de correo del sitio (clave de Brevo).';

        $this->actingAs($admin)->get(route('admin.support-activity.index'))->assertOk()->assertSee($reset)->assertSee($mail);
        $this->actingAs($admin)->get(route('admin.support-activity.show', $session->id))->assertOk()
            ->assertSee('data-support-actions', false)->assertSee($reset)->assertSee($mail)->assertDontSee('xkeysib-secreto-456');

        $request = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'support_activity_list', 'arguments' => []]];
        $this->withToken(McpApiKey::issue($admin, 'Read', 'read-only', null));
        $data = json_decode($this->postJson('/mcp/rpc', $request)->assertOk()->json('result.content.0.text'), true);
        $actions = collect($data['data'][0]['changes'])->pluck('actions')->flatten(1)->values();
        $this->assertSame([SupportSensitiveActions::RESET_LINK_SENT, SupportSensitiveActions::MAIL_CHANGED], $actions->pluck('action')->all());
        $this->assertSame([$reset, $mail], $actions->pluck('text')->all());
        $this->assertSame(['brevo_api_key'], $actions[1]['fields']);
        $this->assertSame('sent', $actions[1]['alert']);
        $this->assertStringNotContainsString('xkeysib-secreto-456', json_encode($data));
        $this->assertSame([], collect($data['data'][0]['changes'])->firstWhere('route_name', 'admin.support.exit')['actions'] ?? []);
    }

    public function test_a_failover_alert_mailer_keeps_only_the_mailers_that_deliver(): void
    {
        $this->seedSettings();
        // Laravel's default failover: the real SMTP, then the log. An alert the SMTP refuses must not end in the log as sent.
        config(['mail.ruweb_server' => null, 'mail.ruweb_server_smtp' => null, 'mail.default' => 'failover', 'mail.mailers.failover.mailers' => ['smtp', 'log'], 'mail.mailers.smtp.host' => 'smtp.servidor.test', 'mail.mailers.smtp.port' => 587]);

        $this->assertSame('ruweb_server_failover', app(MailSettings::class)->alertMailer());
        $this->assertSame(['ruweb_server_smtp'], config('mail.mailers.ruweb_server_failover.mailers'));
        $this->assertSame('smtp.servidor.test', config('mail.mailers.ruweb_server_smtp.host'));
    }

    public function test_an_alert_error_hides_the_env_mail_secrets_while_the_panel_uses_its_own(): void
    {
        $this->seedSettings();
        config(['mail.ruweb_server' => null, 'mail.ruweb_server_smtp' => null, 'mail.mailers.smtp.password' => 'clave-del-env-123', 'mail.mailers.smtp.url' => 'smtp://avisos:clave-url-456@smtp.servidor.test:587', 'mail.mailers.brevo.key' => 'xkeysib-del-env-789']);
        foreach (['mail_provider' => 'smtp', 'smtp_host' => 'smtp.cliente.test', 'smtp_port' => '587', 'smtp_password' => 'clave-del-panel', 'brevo_api_key' => 'xkeysib-del-panel'] as $key => $value) {
            Setting::set($key, $value);
        }
        Setting::clearCache();
        $mail = app(MailSettings::class);
        // The panel's SMTP replaces the .env one; RügerTek's alerts still leave by the .env one (ruweb_server_smtp).
        $mail->apply();
        $this->assertSame('smtp.cliente.test', config('mail.mailers.smtp.host'));

        $scrubbed = $mail->scrub('535 rechazado: clave-del-env-123, smtp://avisos:clave-url-456@smtp.servidor.test:587, xkeysib-del-env-789, clave-del-panel');
        foreach (['clave-del-env-123', 'clave-url-456', 'xkeysib-del-env-789', 'clave-del-panel'] as $secret) {
            $this->assertStringNotContainsString($secret, $scrubbed);
        }
    }

    public function test_an_alert_that_goes_out_leaves_the_sites_last_mail_error(): void
    {
        $mail = app(MailSettings::class);
        $mail->recordError('Brevo: clave inválida');
        config(['mail.mailers.ruweb_server_prueba' => ['transport' => 'array'], 'mail.mailers.array' => ['transport' => 'array']]);

        Mail::mailer('ruweb_server_prueba')->raw('Aviso', fn ($message) => $message->to('seguridad@rugertek.com'));
        $this->assertSame('Brevo: clave inválida', $mail->lastError()['message'] ?? null);

        // An email of the site does clear it.
        Mail::mailer('array')->raw('Pedido', fn ($message) => $message->to('cliente@cliente.test'));
        $this->assertNull($mail->lastError());
    }

    public function test_the_notice_keeps_an_action_of_an_older_session_behind_twenty_newer_ones(): void
    {
        $this->seedSettings();
        $admin = User::factory()->create(['role' => 'admin']);
        $start = Carbon::now()->subDays(2);
        $old = $this->supportSessionRow($start);
        SupportAudit::query()->create(['session_id' => $old->id, 'at' => $start->copy()->addMinutes(30), 'method' => 'POST', 'path' => 'admin/users', 'route_name' => 'admin.users.store', 'status' => 302,
            'actions' => [['action' => SupportSensitiveActions::USER_CREATED, 'name' => 'Laura', 'email' => 'laura@cliente.test', 'admin' => true]]]);
        foreach (range(1, 20) as $minutes) {
            $this->supportSessionRow($start->copy()->addMinutes($minutes));
        }

        $this->assertNotContains($old->id, app(SupportNotices::class)->for($admin)->pluck('id')->all());
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('Creó el usuario Laura (laura@cliente.test), con rol de administrador.');
    }

    public function test_the_activity_list_shows_a_sensitive_action_past_the_first_changes(): void
    {
        $this->seedSettings();
        $admin = User::factory()->create(['role' => 'admin']);
        $start = Carbon::now()->subHour();
        $session = $this->supportSessionRow($start);
        foreach (range(1, SupportActivityController::CHANGES_PREVIEW + 2) as $minutes) {
            SupportAudit::query()->create(['session_id' => $session->id, 'at' => $start->copy()->addMinutes($minutes), 'method' => 'PUT', 'path' => 'admin/settings', 'route_name' => 'admin.settings.update', 'status' => 302]);
        }
        SupportAudit::query()->create(['session_id' => $session->id, 'at' => $start->copy()->addMinutes(30), 'method' => 'POST', 'path' => 'admin/users/5/password-reset', 'route_name' => 'admin.users.password-reset', 'status' => 302,
            'actions' => [['action' => SupportSensitiveActions::RESET_LINK_SENT, 'name' => 'Pedro', 'email' => 'pedro@cliente.test']]]);

        // 8 changes: the first 5, the one with the action, and «+ 2 más».
        $this->actingAs($admin)->get(route('admin.support-activity.index'))->assertOk()
            ->assertSee('Le mandó a Pedro (pedro@cliente.test) un enlace para cambiar la contraseña.')
            ->assertSee('+ 2 más');
    }

    /** A finished support session row, without going through a pass. */
    private function supportSessionRow(Carbon $startedAt): SupportSession
    {
        return SupportSession::query()->create([
            'operator_email' => 'ana@rugertek.com', 'operator_name' => 'Ana', 'role' => 'operacion', 'issuer' => 'ruweb-cloud',
            'jti' => bin2hex(random_bytes(16)), 'started_at' => $startedAt, 'expires_at' => $startedAt->copy()->addHours(2),
            'ended_at' => $startedAt->copy()->addHour(), 'end_reason' => 'exit',
        ]);
    }

    public function test_support_creates_a_user_by_invitation_and_never_knows_the_password(): void
    {
        Mail::fake();
        $this->enterAsSupport();
        $session = SupportSession::query()->sole();

        $this->get(route('admin.users.create'))->assertOk()
            ->assertSee('data-invite-note', false)
            ->assertDontSee('name="password"', false);
        // A password typed in support mode is refused, and nothing is created.
        $this->post(route('admin.users.store'), ['name' => 'Laura', 'username' => 'laura', 'email' => 'laura@cliente.test', 'role' => 'admin', 'password' => 'conocida-123', 'password_confirmation' => 'conocida-123'])
            ->assertSessionHasErrors('password');
        $this->assertFalse(User::query()->where('email', 'laura@cliente.test')->exists());

        $this->post(route('admin.users.store'), ['name' => 'Laura', 'username' => 'laura', 'email' => 'laura@cliente.test', 'role' => 'admin'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $laura = User::query()->where('email', 'laura@cliente.test')->sole();
        $this->assertFalse((bool) $laura->is_support);
        $this->assertSame('ana@rugertek.com', $laura->created_by_support_operator);
        $this->assertSame($session->id, (int) $laura->created_by_support_session_id);

        // The email carries a link to choose a password, never a password.
        $url = null;
        Mail::assertSent(UserWelcome::class, function (UserWelcome $mail) use ($laura, &$url): bool {
            $url = $mail->setPasswordUrl;

            return $mail->user->is($laura) && $mail->plainPassword === null && $url !== null;
        });
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('laura@cliente.test', $query['email']);
        $token = basename((string) parse_url($url, PHP_URL_PATH));
        $this->assertSame(route('admin.password.reset', ['token' => $token, 'email' => 'laura@cliente.test']), $url);
        $this->assertTrue(Password::broker()->tokenExists($laura, $token));

        // The support activity names the created user.
        $audit = SupportAudit::query()->where('route_name', 'admin.users.store')->where('status', 302)->latest('id')->firstOrFail();
        $this->assertSame(['user', (string) $laura->id, 'Laura'], [$audit->subject_type, $audit->subject_id, $audit->subject_label]);
        $this->assertSame('Creó el usuario «Laura»', app(SupportActivitySummary::class)->describe($audit));

        // The client sees who created it.
        $this->post(route('admin.support.exit'));
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.users.index'))->assertOk()
            ->assertSee('Creado por soporte RügerTek (ana@rugertek.com)');

        // Laura chooses her password with the link and it works.
        auth()->guard('web')->logout();
        $this->post(route('admin.password.update'), ['token' => $token, 'email' => 'laura@cliente.test', 'password' => 'Una-clave-de-Laura-2026', 'password_confirmation' => 'Una-clave-de-Laura-2026'])
            ->assertRedirect(route('admin.login'));
        $this->assertTrue(Hash::check('Una-clave-de-Laura-2026', $laura->fresh()->password));
    }

    public function test_support_cannot_set_a_password_or_move_the_email_of_an_existing_user(): void
    {
        $owner = User::factory()->create(['role' => 'admin', 'name' => 'Dueña', 'email' => 'duena@cliente.test']);
        $hash = $owner->password;
        $this->enterAsSupport();
        $fields = ['name' => 'Dueña', 'email' => 'duena@cliente.test', 'role' => 'admin'];

        $this->put(route('admin.users.update', $owner), [...$fields, 'password' => 'conocida-123', 'password_confirmation' => 'conocida-123'])
            ->assertSessionHasErrors('password');
        $this->put(route('admin.users.update', $owner), [...$fields, 'email' => 'operador@otro.test'])
            ->assertSessionHasErrors('email');
        $this->assertSame([$hash, 'duena@cliente.test'], [$owner->fresh()->password, $owner->fresh()->email]);

        // Everything else stays in support's hands: name and role (same email, any case).
        $this->put(route('admin.users.update', $owner), [...$fields, 'name' => 'Dueña del sitio', 'email' => 'Duena@Cliente.test', 'role' => 'editor'])
            ->assertSessionHasNoErrors();
        $fresh = $owner->fresh();
        $this->assertSame(['Dueña del sitio', 'editor', $hash, 'duena@cliente.test'], [$fresh->name, $fresh->role, $fresh->password, $fresh->email]);

        // The edit screen offers the reset link instead of password fields.
        $this->get(route('admin.users.edit', $owner))->assertOk()
            ->assertDontSee('name="password"', false)
            ->assertSee(route('admin.users.password-reset', $owner), false);

        // And support can delete a user of the client, recorded like any other write.
        $this->delete(route('admin.users.destroy', $owner))->assertRedirect(route('admin.users.index'));
        $this->assertNull(User::query()->find($owner->id));
        $this->assertSame(302, SupportAudit::query()->where('route_name', 'admin.users.destroy')->sole()->status);
    }

    public function test_the_reset_link_goes_to_the_current_email_and_only_administrators_send_it(): void
    {
        Notification::fake();
        $owner = User::factory()->create(['role' => 'admin', 'name' => 'Dueña', 'email' => 'duena@cliente.test']);
        $this->enterAsSupport();

        $this->post(route('admin.users.password-reset', $owner))->assertRedirect(route('admin.users.edit', $owner))
            ->assertSessionHas('success');
        Notification::assertSentTo($owner, ResetPassword::class);
        $audit = SupportAudit::query()->where('route_name', 'admin.users.password-reset')->sole();
        $this->assertSame('Envió el enlace de cambio de contraseña para el usuario «Dueña»', app(SupportActivitySummary::class)->describe($audit));
        $support = User::query()->where('email', 'ana@rugertek.com')->sole();
        $this->post(route('admin.users.password-reset', $support))->assertNotFound();
        $this->post(route('admin.support.exit'));

        $editor = User::factory()->create(['role' => 'editor']);
        $this->actingAs($editor)->post(route('admin.users.password-reset', $owner))->assertForbidden();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->travel(2)->minutes();
        $this->actingAs($admin)->post(route('admin.users.password-reset', $owner))->assertSessionHas('success');
    }

    public function test_a_client_admin_still_creates_users_with_a_password(): void
    {
        Mail::fake();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.users.create'))->assertOk()->assertSee('name="password"', false);
        $this->actingAs($admin)->post(route('admin.users.store'), ['name' => 'Pablo', 'username' => 'pablo', 'email' => 'pablo@cliente.test', 'role' => 'editor', 'password' => 'clave-de-pablo', 'password_confirmation' => 'clave-de-pablo'])
            ->assertSessionHasNoErrors();
        $pablo = User::query()->where('email', 'pablo@cliente.test')->sole();
        $this->assertNull($pablo->created_by_support_operator);
        Mail::assertSent(UserWelcome::class, fn (UserWelcome $mail): bool => $mail->plainPassword === 'clave-de-pablo' && $mail->setPasswordUrl === null);
    }

    public function test_the_switch_follows_the_order_of_its_rows_not_their_dates(): void
    {
        // A row dated in the future (a wrong clock, an imported row) does not win over a later change.
        DB::table('support_access_changes')->insert(['allowed' => true, 'user_id' => null, 'user_name' => 'X', 'ip' => null, 'changed_at' => '2099-01-01 00:00:00']);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('admin.support-activity.access'), ['allowed' => 0, 'confirm' => 1])->assertRedirect();
        auth()->guard('web')->logout();

        $this->enter($this->pass())->assertNotFound();
    }

    public function test_removing_the_public_key_ends_open_support_sessions_at_once(): void
    {
        $this->enterAsSupport();
        config(['cms.support_access.public_keys' => null]);

        $this->get(route('admin.dashboard'))->assertForbidden()->assertSee(__('support.ended_body', [], 'es'));
        $this->assertGuest();
        $this->assertSame('keys_removed', SupportSession::query()->sole()->end_reason);
    }

    public function test_on_a_hosted_site_the_client_sees_every_entry_but_cannot_turn_support_off(): void
    {
        config(['cms.support_access.client_can_disable' => false]);
        // Off before the site moved to RügerTek hosting: the switch no longer applies.
        DB::table('support_access_changes')->insert(['allowed' => false, 'user_id' => null, 'user_name' => 'Dueña', 'ip' => null, 'changed_at' => now()]);
        $this->enterAsSupport();
        $this->post(route('admin.support.exit'));

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.support-activity.index'))->assertOk()
            ->assertSee('data-support-access-managed', false)
            ->assertSee('ana@rugertek.com')
            ->assertDontSee(route('admin.support-activity.access'), false);
        $this->actingAs($admin)->post(route('admin.support-activity.access'), ['allowed' => 0, 'confirm' => 1])->assertForbidden();
        $this->assertSame(1, DB::table('support_access_changes')->count());
    }

    public function test_a_development_key_in_production_turns_support_access_off(): void
    {
        $this->enterAsSupport();
        (new \ReflectionProperty(SupportAccessKeys::class, 'devKeyWarned'))->setValue(null, false);
        Log::spy();
        $this->app['env'] = 'production';
        config(['cms.support_access.dev_private_key' => 'cualquier-valor']);

        $this->get(route('admin.dashboard'))->assertForbidden();
        $this->assertSame('keys_removed', SupportSession::query()->sole()->end_reason);
        $this->enter($this->pass())->assertNotFound();
        Log::shouldHaveReceived('critical')->withArgs(fn (string $message): bool => str_contains($message, 'RUWEB_SUPPORT_DEV_PRIVATE_KEY'))->once();
        $this->app['env'] = 'testing';
    }

    public function test_an_editor_cannot_change_the_switch(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);

        $this->actingAs($editor)->post(route('admin.support-activity.access'), ['allowed' => 0, 'confirm' => 1])->assertForbidden();
        $this->assertSame(0, DB::table('support_access_changes')->count());
    }

    public function test_the_mcp_tool_reports_reason_and_the_switch_but_cannot_change_it(): void
    {
        $this->enter($this->pass(ticket: 'TK-9'))->assertRedirect();
        $this->post(route('admin.support.exit'));
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Laura']);
        $this->actingAs($admin)->post(route('admin.support-activity.access'), ['allowed' => 0, 'confirm' => 1]);

        auth()->guard('web')->logout();
        $data = $this->withToken(McpApiKey::issue($admin, 'Read', 'read-only', null))->getJson('/mcp/support-activity')->assertOk()->json();
        $this->assertSame(self::REASON, $data['data'][0]['reason']);
        $this->assertSame('TK-9', $data['data'][0]['ticket']);
        $this->assertFalse($data['meta']['access']['allowed']);
        $this->assertSame('Laura', $data['meta']['access']['changed_by']);

        $names = array_column(ToolRegistry::all(), 'name');
        $this->assertSame([], array_values(array_filter($names, fn (string $name): bool => str_contains($name, 'support') && $name !== 'support_activity_list')));
    }

    public function test_the_client_admin_sees_a_notice_of_who_entered_when_and_why(): void
    {
        $this->enter($this->pass(ticket: 'TK-77'))->assertRedirect();
        $session = SupportSession::query()->sole();
        // The operator never sees the notice about themselves.
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('data-support-notice', false);
        $this->post(route('admin.support.exit'));

        $admin = User::factory()->create(['role' => 'admin']);
        $editor = User::factory()->create(['role' => 'editor']);
        $time = $session->started_at->timezone(config('app.timezone'))->format('H:i');
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('data-support-notice', false)
            ->assertSee('Soporte RügerTek (Ana) entró hoy a las '.$time)
            ->assertSee('Motivo: '.self::REASON)
            ->assertSee('Ticket TK-77')
            ->assertSee(route('admin.support-activity.show', $session->id), false);
        $this->actingAs($editor)->get(route('admin.dashboard'))->assertOk()->assertDontSee('data-support-notice', false);

        // Dismissed: gone for this administrator only, back with the next entry.
        $other = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('admin.support-activity.notice.dismiss'))->assertRedirect();
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertDontSee('data-support-notice', false);
        $this->actingAs($other)->get(route('admin.dashboard'))->assertOk()->assertSee('data-support-notice', false);
        $this->actingAs($editor)->post(route('admin.support-activity.notice.dismiss'))->assertForbidden();

        $this->travel(1)->minutes();
        auth()->guard('web')->logout();
        $this->enter($this->pass())->assertRedirect();
        $this->post(route('admin.support.exit'));
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertSee('data-support-notice', false);

        // Seven days later it is gone by itself.
        $this->travel(SupportNotices::DAYS)->days();
        $this->travel(1)->minutes();
        $this->actingAs($other)->get(route('admin.dashboard'))->assertOk()->assertDontSee('data-support-notice', false);
    }

    public function test_the_notice_says_yesterday_or_the_date(): void
    {
        app()->setLocale('es');
        $notices = app(SupportNotices::class);
        $this->travelTo(Carbon::parse('2026-11-26 18:00:00', config('app.timezone')));

        $this->assertSame('hoy a las 15:20', $notices->when(Carbon::parse('2026-11-26 15:20:00', config('app.timezone'))));
        $this->assertSame('ayer a las 09:05', $notices->when(Carbon::parse('2026-11-25 09:05:00', config('app.timezone'))));
        $this->assertSame('el 22/11 a las 23:59', $notices->when(Carbon::parse('2026-11-22 23:59:00', config('app.timezone'))));
    }

    public function test_page_views_read_as_screens_by_name(): void
    {
        $this->enterAsSupport();
        $this->get(route('admin.connectors.show', 'amiba_chat'))->assertOk();
        $this->get(route('admin.settings.index'))->assertOk();
        $this->get(route('admin.pages.create'))->assertOk();
        $summary = app(SupportActivitySummary::class);

        $lines = SupportAudit::query()->orderBy('id')->get()->map(fn (SupportAudit $audit) => $summary->describe($audit))->all();
        $this->assertSame(['Vio el conector Chatbot Amiba', 'Vio los ajustes del sitio', 'Abrió el formulario para crear una página'], $lines);

        $session = SupportSession::query()->sole();
        $unknown = new SupportAudit(['session_id' => $session->id, 'method' => 'GET', 'route_name' => null, 'path' => '/admin/algo-nuevo']);
        $this->assertSame('Vio /admin/algo-nuevo', $summary->describe($unknown));
        $write = new SupportAudit(['session_id' => $session->id, 'method' => 'PUT', 'route_name' => 'admin.connectors.settings', 'path' => '/admin/connectors/amiba_chat/settings', 'subject_type' => 'connector', 'subject_label' => 'amiba_chat', 'status' => 302]);
        $this->assertSame('Editó el conector Chatbot Amiba', $summary->describe($write));
    }

    public function test_every_signed_in_admin_route_goes_through_the_support_session_and_its_record(): void
    {
        // Any admin screen added later (Odoo, shop, email...) is audited for support accounts only if it sits in the
        // admin group; a route registered outside it would let a support session act without a record.
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            if (! in_array('auth', $middleware, true)) {
                continue;
            }
            $checked++;
            $this->assertContains(EnforceSupportSession::class, $middleware, $route->uri());
            $this->assertContains(RecordSupportActivity::class, $middleware, $route->uri());
        }
        $this->assertGreaterThan(150, $checked);
        foreach (['admin.connectors.odoo.connection', 'admin.connectors.odoo.sync', 'admin.orders.odoo-retry', 'admin.settings.shop.update', 'admin.email.update', 'admin.shop-payments.bancard'] as $name) {
            $this->assertContains(RecordSupportActivity::class, Route::getRoutes()->getByName($name)->gatherMiddleware(), $name);
        }
    }

    public function test_odoo_and_shop_actions_are_recorded_and_read_by_name(): void
    {
        $this->enterAsSupport();
        $secret = 'odoo-api-key-'.bin2hex(random_bytes(8));

        $this->get(route('admin.connectors.show', 'odoo'))->assertOk();
        $this->put(route('admin.connectors.odoo.connection'), ['url' => 'https://empresa.odoo.com', 'database' => 'empresa', 'login' => 'web@empresa.com', 'api_key' => $secret]);
        $this->post(route('admin.connectors.odoo.sync'));

        $audits = SupportAudit::query()->orderBy('id')->get();
        $this->assertSame(['admin.connectors.show', 'admin.connectors.odoo.connection', 'admin.connectors.odoo.sync'], $audits->pluck('route_name')->all());
        $this->assertSame(['connector', 'odoo'], [$audits[1]->subject_type, $audits[1]->subject_label]);
        $this->assertContains('api_key', $audits[1]->changed_fields);
        $this->assertStringNotContainsString($secret, json_encode(DB::table('support_audit')->get()));

        $summary = app(SupportActivitySummary::class);
        $this->assertSame('Vio el conector Odoo', $summary->describe($audits[0]));
        $this->assertStringStartsWith('En el conector Odoo, cambió la conexión', $summary->describe($audits[1]));
        $this->assertStringStartsWith('Pidió sincronizar el conector Odoo', $summary->describe($audits[2]));

        // Shop screens: the order is named by its number, payments and Bancard by what was done.
        $session = SupportSession::query()->sole();
        $row = fn (string $route, array $subject = [null, null, null]) => new SupportAudit(['session_id' => $session->id, 'method' => 'POST', 'route_name' => $route, 'path' => '/admin/x', 'subject_type' => $subject[0], 'subject_id' => $subject[1], 'subject_label' => $subject[2], 'status' => 302]);
        $this->assertSame('Reintentó enviar a Odoo el pedido «ORD-2026-000001»', $summary->describe($row('admin.orders.odoo-retry', ['order', '1', 'ORD-2026-000001'])));
        $this->assertSame('En el pedido «ORD-2026-000001», cambió el estado', $summary->describe($row('admin.orders.transition', ['order', '1', 'ORD-2026-000001'])));
        $this->assertSame('Confirmó el pago #7', $summary->describe($row('admin.payments.confirm', ['payment', '7', null])));
        $this->assertSame('Cambió el ambiente de Bancard (prueba o producción)', $summary->describe($row('admin.shop-payments.environment')));
    }

    public function test_snapshots_never_carry_or_rewrite_the_support_record(): void
    {
        Storage::fake('public');
        $this->enterAsSupport();
        $this->get(route('admin.settings.index'))->assertOk();
        $archive = app(SnapshotService::class)->create('support-record');

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($archive));
        try {
            $manifest = json_decode($zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
            $exported = array_column($manifest['database']['tables'], 'name');
            foreach (['support_sessions', 'support_audit', 'support_pass_jtis', 'support_access_changes', 'support_notice_dismissals'] as $table) {
                $this->assertContains($table, $manifest['database']['excluded_tables']);
                $this->assertNotContains($table, $exported);
            }
        } finally {
            $zip->close();
        }

        // What happened after the archive was taken survives restoring it: a restore cannot erase the record.
        $this->get(route('admin.pages.index'))->assertOk();
        $before = DB::table('support_audit')->count();
        $admin = User::factory()->create(['role' => 'admin']);
        DB::table('support_notice_dismissals')->insert(['user_id' => $admin->id, 'dismissed_at' => now()]);
        app(SnapshotService::class)->restore($archive);
        $this->assertSame($before, DB::table('support_audit')->count());
        $this->assertSame(1, DB::table('support_sessions')->count());
        // Restored users may reuse those ids: the record keeps the operator's name, not who the id now belongs to.
        $this->assertNull(DB::table('support_sessions')->value('user_id'));
        $this->assertSame('ana@rugertek.com', DB::table('support_sessions')->value('operator_email'));
        $this->assertSame(0, DB::table('support_notice_dismissals')->count());
        // The restore signed everyone out: the session reads as closed, not «En curso» until its expiry.
        $session = SupportSession::query()->sole();
        $this->assertSame('restored', $session->end_reason);
        $this->assertSame('ended', $session->state());
    }

    public function test_the_signature_algorithm_is_fixed(): void
    {
        $valid = $this->pass();
        [$payload] = explode('.', $valid);
        $pem = openssl_pkey_get_details($this->privateKey)['key'];
        $b64 = fn (string $bytes) => SupportAccessKeys::base64UrlEncode($bytes);
        $cases = [
            // A JWS with a header asking for "none" or HS256 is not even the pass format.
            'jws alg none' => $b64('{"alg":"none"}').'.'.$payload.'.',
            'jws hs256' => $b64('{"alg":"HS256"}').'.'.$payload.'.'.$b64(hash_hmac('sha256', $payload, $pem, true)),
            // Key confusion: an HMAC keyed with the public key, padded to the ES256 length, is not an ECDSA signature.
            'hmac with the public key' => $payload.'.'.$b64(str_repeat(hash_hmac('sha256', SupportPassVerifier::SIGNING_CONTEXT.$payload, $pem, true), 2)),
            'zero signature' => $payload.'.'.$b64(str_repeat("\0", 64)),
            // Signed without the domain-separation prefix.
            'no signing context' => $payload.'.'.$b64(Es256Signature::derToRaw((function () use ($payload) {
                openssl_sign($payload, $der, $this->privateKey, OPENSSL_ALGO_SHA256);

                return $der;
            })())),
        ];
        $i = 0;
        foreach ($cases as $label => $pass) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.'.(++$i)]);
            $this->enter($pass)->assertNotFound();
            $this->assertGuest();
        }
        $this->assertSame(0, SupportSession::query()->count());
    }

    public function test_two_requests_with_the_same_pass_open_one_session(): void
    {
        $verifier = app(SupportPassVerifier::class);
        $pass = $verifier->verify($this->pass());
        $verifier->consume($pass);

        // The second request, even arriving at the same time, hits the unique jti and is refused.
        $this->expectException(InvalidSupportPass::class);
        $verifier->consume($verifier->verify($this->pass(['jti' => $pass->jti])));
    }
}
