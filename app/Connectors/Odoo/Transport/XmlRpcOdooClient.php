<?php

namespace App\Connectors\Odoo\Transport;

use App\Connectors\Odoo\OdooErrorReason;
use App\Connectors\Odoo\OdooException;
use App\Connectors\Odoo\OdooIdentity;
use App\Connectors\Odoo\OdooServerInfo;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use stdClass;

/**
 * Odoo over XML-RPC (`/xmlrpc/2/common` and `/xmlrpc/2/object`): every supported version (16+), deprecated in 19.0 and
 * removed in Odoo 22 / Odoo Online 21.1 (diseno-odoo.md §1). Calls go through `execute_kw(db, uid, api_key, model,
 * method, args, kwargs)`; the API key travels only in the body. `authenticate` runs once: the uid is cached for a day
 * under a key derived from URL, database, login and API key (so a new key authenticates again).
 */
final class XmlRpcOdooClient extends OdooHttpTransport
{
    private const UID_TTL_SECONDS = 86400;

    private ?int $uid = null;

    public function serverInfo(): OdooServerInfo
    {
        return self::serverInfoFrom($this->call('common', 'version', []));
    }

    public function identity(): OdooIdentity
    {
        $credentials = $this->credentials();
        $uid = $this->authenticate();
        $users = $this->records($this->execute('res.users', 'read', [[$uid]], ['fields' => ['name', 'login']]));
        $user = $users[0] ?? [];

        return new OdooIdentity($uid, is_string($user['name'] ?? null) ? $user['name'] : '', is_string($user['login'] ?? null) ? $user['login'] : $credentials->login);
    }

    public function searchRead(string $model, array $domain, array $fields, int $limit = 80, int $offset = 0, ?string $order = null, array $context = []): array
    {
        $kwargs = ['fields' => $fields, 'limit' => $limit, 'offset' => $offset];
        if ($order !== null) {
            $kwargs['order'] = $order;
        }

        return $this->records($this->execute($model, 'search_read', [$domain], $this->withContext($kwargs, $context)));
    }

    public function read(string $model, array $ids, array $fields, array $context = []): array
    {
        return $ids === [] ? [] : $this->records($this->execute($model, 'read', [array_values($ids)], $this->withContext(['fields' => $fields], $context)));
    }

    public function searchCount(string $model, array $domain, array $context = []): int
    {
        $count = $this->execute($model, 'search_count', [$domain], $this->withContext([], $context));

        return is_int($count) ? $count : throw new OdooException(OdooErrorReason::BadResponse, 'search_count did not return a number.');
    }

    public function fieldsGet(string $model, array $attributes = ['type', 'string', 'relation']): array
    {
        $fields = $this->execute($model, 'fields_get', [], ['attributes' => $attributes]);
        if (! is_array($fields) || ($fields !== [] && array_is_list($fields))) {
            throw new OdooException(OdooErrorReason::BadResponse, 'fields_get did not return a struct.');
        }

        return array_filter($fields, 'is_array');
    }

    public function create(string $model, array $values, array $context = []): int
    {
        $id = $this->execute($model, 'create', [$values], $this->withContext([], $context));
        if (is_array($id) && count($id) === 1) {
            $id = $id[0];
        }

        return is_int($id) && $id > 0 ? $id : throw new OdooException(OdooErrorReason::BadResponse, 'create did not return an id.');
    }

    public function callMethod(string $model, string $method, array $ids): mixed
    {
        return $this->execute($model, $method, [array_values($ids)]);
    }

    /**
     * The only path to `/xmlrpc/2/object`: the allowlist is checked first, before logging in.
     *
     * @param  list<mixed>  $args
     * @param  array<string, mixed>  $kwargs
     */
    private function execute(string $model, string $method, array $args, array $kwargs = []): mixed
    {
        $this->allow($model, $method);
        $credentials = $this->credentials();
        $params = [$credentials->database, $this->authenticate(), $credentials->apiKey(), $model, $method, $args];

        return $this->call('object', 'execute_kw', $kwargs === [] ? $params : [...$params, $kwargs], $model);
    }

    private function authenticate(): int
    {
        if ($this->uid !== null) {
            return $this->uid;
        }
        $credentials = $this->credentials();
        $cacheKey = 'odoo:uid:'.hash('sha256', implode("\n", [$credentials->url, $credentials->database, $credentials->login, $credentials->apiKey()]));
        $cached = Cache::get($cacheKey);
        if (is_int($cached) && $cached > 0) {
            return $this->uid = $cached;
        }

        $uid = $this->call('common', 'authenticate', [$credentials->database, $credentials->login, $credentials->apiKey(), new stdClass]);
        if (! is_int($uid) || $uid <= 0) {
            // Odoo answers false for an unknown login or a wrong (or expired) API key.
            throw new OdooException(OdooErrorReason::InvalidCredentials);
        }
        Cache::put($cacheKey, $uid, self::UID_TTL_SECONDS);

        return $this->uid = $uid;
    }

    /** @param list<mixed> $params */
    private function call(string $service, string $method, array $params, ?string $model = null): mixed
    {
        $url = $this->baseUrl().'/xmlrpc/2/'.$service;
        $body = XmlRpcCodec::encodeCall($method, $params);
        $response = $this->send($url, fn (PendingRequest $request) => $request->accept('text/xml')->withBody($body, 'text/xml')->post($url));

        if ($response->status() === 404 || $response->redirect()) {
            throw new OdooException(OdooErrorReason::NotOdoo);
        }
        if (! $response->successful()) {
            throw new OdooException(OdooErrorReason::BadResponse, 'HTTP '.$response->status());
        }

        $result = XmlRpcCodec::parse($response->body());
        if ($result['fault']) {
            $text = $result['fault_string'];

            throw new OdooException($this->classify($text, $model), $this->scrub(XmlRpcCodec::faultSummary($text)));
        }

        return $result['value'];
    }

    /**
     * @param  array<string, mixed>  $kwargs
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function withContext(array $kwargs, array $context): array
    {
        return $context === [] ? $kwargs : $kwargs + ['context' => $context];
    }

    /** @return list<array<string, mixed>> */
    private function records(mixed $result): array
    {
        if (! is_array($result) || ! array_is_list($result)) {
            throw new OdooException(OdooErrorReason::BadResponse, 'Expected a list of records.');
        }
        foreach ($result as $record) {
            if (! is_array($record)) {
                throw new OdooException(OdooErrorReason::BadResponse, 'Expected a list of records.');
            }
        }

        /** @var list<array<string, mixed>> $result */
        return $result;
    }
}
