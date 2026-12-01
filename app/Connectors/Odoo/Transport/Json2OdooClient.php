<?php

namespace App\Connectors\Odoo\Transport;

use App\Connectors\Odoo\OdooErrorReason;
use App\Connectors\Odoo\OdooException;
use App\Connectors\Odoo\OdooIdentity;
use App\Connectors\Odoo\OdooServerInfo;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use JsonException;

/**
 * Odoo over JSON-2 (`POST /json/2/<model>/<method>`, Odoo 19.0+; odoo.com/documentation/19.0/developer/reference/
 * external_api.html, consulted 2026-11-30): `Authorization: bearer <api key>`, `X-Odoo-Database`, every argument
 * named, `ids` and `context` in the body. Each call is its own transaction. Errors come as 4xx/5xx with a JSON body
 * `{name, message, arguments, context, debug}`; only `name` and `message` are read (`debug` is a traceback).
 * The version comes from `GET /web/version` (no login).
 */
final class Json2OdooClient extends OdooHttpTransport
{
    public function serverInfo(): OdooServerInfo
    {
        $url = $this->baseUrl().'/web/version';
        $response = $this->send($url, fn (PendingRequest $request) => $request->acceptJson()->get($url));
        if ($response->status() === 404 || $response->redirect()) {
            throw new OdooException(OdooErrorReason::NotOdoo);
        }
        if (! $response->successful()) {
            throw new OdooException(OdooErrorReason::BadResponse, 'HTTP '.$response->status());
        }

        return self::serverInfoFrom($this->decode($response));
    }

    public function identity(): OdooIdentity
    {
        $credentials = $this->credentials();
        // JSON-2 has no login step: the key alone says who calls. `context_get` answers with the key owner's uid
        // (checked against Odoo 19), which must be the user of the login typed in the panel.
        $context = $this->call('res.users', 'context_get', []);
        $ownerUid = is_array($context) && is_int($context['uid'] ?? null) ? $context['uid'] : null;
        $users = $this->records($this->call('res.users', 'search_read', [
            'domain' => [['login', '=', $credentials->login]],
            'fields' => ['id', 'name', 'login'],
            'limit' => 1,
        ]));
        $user = $users[0] ?? null;
        if (! is_array($user) || ! is_int($user['id'] ?? null)) {
            throw new OdooException(OdooErrorReason::InvalidCredentials, 'No Odoo user has that login.');
        }
        if ($ownerUid === null) {
            throw new OdooException(OdooErrorReason::BadResponse, 'Odoo did not say who the API key belongs to.');
        }
        if ($ownerUid !== $user['id']) {
            throw new OdooException(OdooErrorReason::InvalidCredentials, 'The API key belongs to another Odoo user than the login.');
        }

        return new OdooIdentity($user['id'], is_string($user['name'] ?? null) ? $user['name'] : '', is_string($user['login'] ?? null) ? $user['login'] : $credentials->login);
    }

    public function searchRead(string $model, array $domain, array $fields, int $limit = 80, int $offset = 0, ?string $order = null, array $context = []): array
    {
        $body = ['domain' => $domain, 'fields' => $fields, 'limit' => $limit, 'offset' => $offset];
        if ($order !== null) {
            $body['order'] = $order;
        }

        return $this->records($this->call($model, 'search_read', $body, $context));
    }

    public function read(string $model, array $ids, array $fields, array $context = []): array
    {
        return $ids === [] ? [] : $this->records($this->call($model, 'read', ['ids' => array_values($ids), 'fields' => $fields], $context));
    }

    public function searchCount(string $model, array $domain, array $context = []): int
    {
        $count = $this->call($model, 'search_count', ['domain' => $domain], $context);

        return is_int($count) ? $count : throw new OdooException(OdooErrorReason::BadResponse, 'search_count did not return a number.');
    }

    public function fieldsGet(string $model, array $attributes = ['type', 'string', 'relation']): array
    {
        $fields = $this->call($model, 'fields_get', ['attributes' => $attributes]);
        if (! is_array($fields) || ($fields !== [] && array_is_list($fields))) {
            throw new OdooException(OdooErrorReason::BadResponse, 'fields_get did not return an object.');
        }

        return array_filter($fields, 'is_array');
    }

    public function create(string $model, array $values, array $context = []): int
    {
        // `create` is a multi-create in 19.0: its parameter is `vals_list` and it returns the list of new ids.
        $ids = $this->call($model, 'create', ['vals_list' => [$values]], $context);
        $id = is_array($ids) && count($ids) === 1 ? $ids[0] : $ids;

        return is_int($id) && $id > 0 ? $id : throw new OdooException(OdooErrorReason::BadResponse, 'create did not return an id.');
    }

    public function callMethod(string $model, string $method, array $ids): mixed
    {
        return $this->call($model, $method, ['ids' => array_values($ids)]);
    }

    /**
     * The only path to `/json/2`: the allowlist is checked first.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $context
     */
    private function call(string $model, string $method, array $body, array $context = []): mixed
    {
        $this->allow($model, $method);
        $credentials = $this->credentials();
        if ($context !== []) {
            $body['context'] = $context;
        }
        $url = $this->baseUrl().'/json/2/'.$model.'/'.$method;
        $response = $this->send($url, fn (PendingRequest $request) => $request
            ->withToken($credentials->apiKey(), 'bearer')
            ->withHeaders(['X-Odoo-Database' => $credentials->database])
            ->acceptJson()
            ->asJson()
            ->post($url, $body === [] ? (object) [] : $body));

        if ($response->successful()) {
            return $this->decode($response);
        }

        throw $this->failure($response, $model);
    }

    private function failure(Response $response, string $model): OdooException
    {
        $status = $response->status();
        try {
            $error = json_decode($response->body(), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $error = null;
        }
        $name = is_array($error) && is_string($error['name'] ?? null) ? $error['name'] : '';
        $message = is_array($error) && is_string($error['message'] ?? null) ? $error['message'] : '';
        $detail = $this->scrub(trim($message !== '' ? $message : $name));

        if (! is_array($error) || $response->redirect()) {
            // Not Odoo's JSON error: a web server or proxy page (404 = no JSON-2 at that address, or it is disabled).
            return new OdooException($status === 404 || $response->redirect() ? OdooErrorReason::NotOdoo : OdooErrorReason::BadResponse, 'HTTP '.$status);
        }
        $reason = $this->classify($name.': '.$message, $model);
        if ($reason === OdooErrorReason::BadResponse) {
            $reason = match (true) {
                $status === 401 => OdooErrorReason::InvalidCredentials,
                $status === 403 => OdooErrorReason::AccessDenied,
                $status === 404 && stripos($message, 'database') !== false => OdooErrorReason::DatabaseNotFound,
                $status === 404 => OdooErrorReason::MissingModule,
                $status === 422, $status === 400 => OdooErrorReason::Rejected,
                default => OdooErrorReason::BadResponse,
            };
        }

        return new OdooException($reason, $detail);
    }

    private function decode(Response $response): mixed
    {
        try {
            return json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new OdooException(OdooErrorReason::BadResponse, 'Unreadable JSON response.');
        }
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
