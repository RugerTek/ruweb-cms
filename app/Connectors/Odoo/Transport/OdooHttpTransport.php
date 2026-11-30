<?php

namespace App\Connectors\Odoo\Transport;

use App\Connectors\Odoo\OdooAllowlist;
use App\Connectors\Odoo\OdooCredentials;
use App\Connectors\Odoo\OdooErrorReason;
use App\Connectors\Odoo\OdooException;
use App\Connectors\Odoo\OdooServerInfo;
use App\Contracts\Connectors\OdooClient;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * What both transports share (plans: diseno-odoo.md §6 and §9): the credentials (stored ones or the ones the panel is
 * testing), the allowlist check before any request, the address guard (https only, no private or link-local
 * addresses, no redirects; http and private addresses only with `cms.odoo.allow_http` in the local and testing
 * environments), the timeouts of `cms.odoo`, and the translation of every failure into an OdooException whose detail
 * never carries the API key nor the URL (Guzzle's connection messages include the URL: they are dropped).
 */
abstract class OdooHttpTransport implements OdooClient
{
    /** @var (Closure(string): list<string>)|null how host names are resolved (tests resolve without DNS) */
    private static ?Closure $resolver = null;

    /** @var array<string, true> origins already checked by this client */
    private array $checkedOrigins = [];

    final public function __construct(protected ?OdooCredentials $credentials = null) {}

    /**
     * Replace DNS resolution (tests: `fn (string $host) => ['203.0.113.10']`); null restores gethostbynamel().
     *
     * @param  (Closure(string): list<string>)|null  $resolver
     */
    public static function resolveHostsUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    public function usingCredentials(OdooCredentials $credentials): static
    {
        return new static($credentials);
    }

    /** Whether http:// and private addresses are accepted (development only). */
    public static function insecureAllowed(): bool
    {
        return (bool) config('cms.odoo.allow_http', false) && app()->environment(['local', 'testing']);
    }

    /**
     * Version answer (`common.version` or `/web/version`) as OdooServerInfo: `server_version_info` / `version_info`
     * ([19, 0, 0, "final", 0, ""], or ["saas~18", 3, …] on Odoo Online) and `server_version` / `version` ("19.0",
     * "saas~18.3").
     *
     * @throws OdooException (BadResponse) when neither is readable
     */
    public static function serverInfoFrom(mixed $answer): OdooServerInfo
    {
        if (! is_array($answer)) {
            throw new OdooException(OdooErrorReason::BadResponse, 'Unexpected version answer.');
        }
        $version = $answer['server_version'] ?? $answer['version'] ?? null;
        $info = $answer['server_version_info'] ?? $answer['version_info'] ?? null;
        $version = is_string($version) ? trim($version) : '';
        $saas = str_contains($version, 'saas~');
        $major = null;
        $minor = 0;
        if (is_array($info) && $info !== []) {
            $first = $info[0];
            if (is_string($first) && preg_match('/^saas~(\d+)$/', $first, $match) === 1) {
                $major = (int) $match[1];
                $saas = true;
            } elseif (is_int($first)) {
                $major = $first;
            }
            $minor = is_int($info[1] ?? null) ? $info[1] : 0;
        }
        if ($major === null && preg_match('/(\d+)\.(\d+)/', $version, $match) === 1) {
            [$major, $minor] = [(int) $match[1], (int) $match[2]];
        }
        if ($major === null) {
            throw new OdooException(OdooErrorReason::BadResponse, 'Unexpected version answer.');
        }

        return new OdooServerInfo($version !== '' ? $version : $major.'.'.$minor, $major, $minor, $saas);
    }

    /** @throws OdooException (NotConfigured) */
    protected function credentials(): OdooCredentials
    {
        $credentials = $this->credentials;
        if ($credentials === null || $credentials->url === '' || $credentials->database === '' || $credentials->login === '' || $credentials->apiKey() === '') {
            throw new OdooException(OdooErrorReason::NotConfigured);
        }

        return $credentials;
    }

    /** The URL alone (the version is read before logging in). */
    protected function baseUrl(): string
    {
        $url = rtrim(trim((string) $this->credentials?->url), '/');
        if ($url === '') {
            throw new OdooException(OdooErrorReason::NotConfigured);
        }

        return $url;
    }

    /** @throws OdooException (MethodNotAllowed) */
    protected function allow(string $model, string $method): void
    {
        OdooAllowlist::check($model, $method);
    }

    /**
     * Runs one HTTP call against $url with the connector's timeouts and no redirects.
     *
     * @param  Closure(PendingRequest): Response  $send
     *
     * @throws OdooException (Unreachable, Timeout)
     */
    protected function send(string $url, Closure $send): Response
    {
        $this->guard($url);
        $request = Http::timeout(max(1, (int) config('cms.odoo.timeout', 20)))
            ->connectTimeout(max(1, (int) config('cms.odoo.connect_timeout', 5)))
            ->withUserAgent((string) config('cms.odoo.user_agent', 'Ruweb-CMS'))
            ->withOptions(['allow_redirects' => false]);

        try {
            return $send($request);
        } catch (ConnectionException $exception) {
            $message = $exception->getMessage();

            throw new OdooException(
                str_contains($message, 'cURL error 28') || stripos($message, 'timed out') !== false ? OdooErrorReason::Timeout : OdooErrorReason::Unreachable,
            );
        }
    }

    /**
     * Why Odoo refused, from the exception name and message it sent (XML-RPC faultString, JSON-2 `name` + `message`).
     * Odoo's texts are English whatever the user language. ✱ The exact text for a plan without API access is to be
     * captured on a real Odoo Online Standard database; the pattern covers "external API … plan" both ways round.
     */
    protected function classify(string $text, ?string $model = null): OdooErrorReason
    {
        $database = $this->credentials?->database ?? '';

        return match (true) {
            preg_match('/(external api|api access).{0,120}(plan|subscription)|(plan|subscription).{0,120}(external api|api access)/is', $text) === 1 => OdooErrorReason::ApiNotInPlan,
            preg_match('/AccessDenied|invalid api ?key|wrong login\/password/i', $text) === 1 => OdooErrorReason::InvalidCredentials,
            preg_match('/AccessError|not allowed to (access|create|read|modify)|you are not allowed/i', $text) === 1 => OdooErrorReason::AccessDenied,
            preg_match('/database\s+"?[^"\s]*"?\s+does not exist|database not found|no database/i', $text) === 1,
            $database !== '' && str_contains($text, "KeyError: '".$database."'") => OdooErrorReason::DatabaseNotFound,
            preg_match("/Object [\\w.]+ doesn't exist|model not found|unknown model/i", $text) === 1,
            $model !== null && str_contains($text, "KeyError: '".$model."'") => OdooErrorReason::MissingModule,
            preg_match('/ValidationError|UserError|MissingError|ValueError|IntegrityError|required field|TypeError/i', $text) === 1 => OdooErrorReason::Rejected,
            default => OdooErrorReason::BadResponse,
        };
    }

    /** $text without the API key, cut by OdooException. */
    protected function scrub(string $text): string
    {
        $key = $this->credentials?->apiKey() ?? '';

        return $key === '' ? $text : str_replace($key, '[hidden]', $text);
    }

    /**
     * @throws OdooException (Unreachable) for a scheme, credentials in the URL or an address the site may not call
     */
    private function guard(string $url): void
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        $origin = $scheme.'://'.$host.':'.($parts['port'] ?? '');
        if (isset($this->checkedOrigins[$origin])) {
            return;
        }
        $insecure = self::insecureAllowed();
        if ($host === '' || isset($parts['user']) || isset($parts['pass']) || ! ($scheme === 'https' || ($scheme === 'http' && $insecure))) {
            throw new OdooException(OdooErrorReason::Unreachable, 'Address not allowed.');
        }
        if (! $insecure) {
            $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolve($host);
            if ($addresses === []) {
                throw new OdooException(OdooErrorReason::Unreachable);
            }
            foreach ($addresses as $address) {
                if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    throw new OdooException(OdooErrorReason::Unreachable, 'Address not allowed.');
                }
            }
        }
        $this->checkedOrigins[$origin] = true;
    }

    /** @return list<string> */
    private function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            return array_values((self::$resolver)($host));
        }
        $addresses = gethostbynamel($host);

        return $addresses === false ? [] : $addresses;
    }
}
