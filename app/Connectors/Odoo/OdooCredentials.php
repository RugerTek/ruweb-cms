<?php

namespace App\Connectors\Odoo;

use SensitiveParameter;

/**
 * Where and as whom the site talks to Odoo. The URL, database and login are settings of the `odoo` connector row; the API
 * key is a secret (Connector::$secrets, bound to the site origin) and never leaves this object: it is hidden from
 * var_dump()/dump() and from stack traces (SensitiveParameter).
 */
final class OdooCredentials
{
    /**
     * @param  string  $url  root of the Odoo instance, without trailing slash (`https://acme.odoo.com`)
     * @param  string  $database  database name (on Odoo.sh, the branch database: `acme-main-1234567`)
     * @param  string  $login  login of the Odoo user the API key belongs to
     */
    public function __construct(
        public readonly string $url,
        public readonly string $database,
        public readonly string $login,
        #[SensitiveParameter] private readonly string $apiKey,
    ) {}

    /** For the transport only: never log, show or return it. */
    public function apiKey(): string
    {
        return $this->apiKey;
    }

    /** @return array{url: string, database: string, login: string, api_key: string} */
    public function __debugInfo(): array
    {
        return ['url' => $this->url, 'database' => $this->database, 'login' => $this->login, 'api_key' => $this->apiKey === '' ? '' : '[hidden]'];
    }
}
