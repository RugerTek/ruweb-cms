<?php

namespace App\Connectors\Odoo;

use App\Connectors\ConnectorRegistry;
use App\Connectors\Odoo\Transport\Json2OdooClient;
use App\Connectors\Odoo\Transport\XmlRpcOdooClient;
use App\Contracts\Connectors\OdooClient;
use App\Models\OdooSyncCursor;

/**
 * Builds the OdooClient of this site (plans: diseno-odoo.md §6). make() is what the container binds to the OdooClient
 * contract: the stored credentials over the transport chosen in the panel or, with `auto`, the transport the last
 * successful "Test connection" picked (XML-RPC while the connection was never tested: it works on every supported
 * version until Odoo 22). make() never calls Odoo; detect() does, for "Test connection".
 */
final class OdooClientFactory
{
    public function __construct(private readonly ConnectorRegistry $registry) {}

    /** The client with the stored credentials (a NotConfigured client when they are incomplete or unusable here). */
    public function make(): OdooClient
    {
        return $this->client($this->storedTransport(), $this->storedCredentials());
    }

    /** A client of $transport (XmlRpc or Json2; Auto is XML-RPC) bound to $credentials. */
    public function client(OdooTransport $transport, ?OdooCredentials $credentials): OdooClient
    {
        return $transport === OdooTransport::Json2 ? new Json2OdooClient($credentials) : new XmlRpcOdooClient($credentials);
    }

    /**
     * URL, database, login and the decrypted API key; null while one is missing or the key was saved under another
     * site origin or APP_KEY (Connector::secret()).
     */
    public function storedCredentials(): ?OdooCredentials
    {
        $settings = $this->registry->settings(OdooConnector::KEY);
        $key = $this->registry->record(OdooConnector::KEY)?->secret(OdooConnector::SECRET_API_KEY);
        $url = rtrim(trim((string) ($settings['url'] ?? '')), '/');
        $database = trim((string) ($settings['database'] ?? ''));
        $login = trim((string) ($settings['login'] ?? ''));
        if ($key === null || $url === '' || $database === '' || $login === '') {
            return null;
        }

        return new OdooCredentials($url, $database, $login, $key);
    }

    /** The transport make() uses: the panel setting, or with Auto the one stored by the last successful test. */
    public function storedTransport(): OdooTransport
    {
        $setting = OdooTransport::tryFrom((string) ($this->registry->settings(OdooConnector::KEY)['transport'] ?? '')) ?? OdooTransport::Auto;
        if ($setting !== OdooTransport::Auto) {
            return $setting;
        }
        $state = OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->value('state_json');
        $capabilities = OdooCapabilities::fromArray(is_array($state) ? $state : (is_string($state) ? json_decode($state, true) : null));

        return $capabilities?->transport ?? OdooTransport::XmlRpc;
    }

    /**
     * Reads the server version and picks the transport. Auto: `common.version` over XML-RPC (any version), and when
     * the address has no XML-RPC (404) `GET /web/version`; 19.0+ → JSON-2, older → XML-RPC. A forced transport is kept
     * (its own version call tells whether the address is an Odoo).
     *
     * @return array{0: OdooClient, 1: OdooServerInfo, 2: OdooTransport} the client, the version and the transport used
     *
     * @throws OdooException NotOdoo, Unreachable, Timeout…
     */
    public function detect(OdooCredentials $credentials, OdooTransport $transport = OdooTransport::Auto): array
    {
        if ($transport !== OdooTransport::Auto) {
            $client = $this->client($transport, $credentials);

            return [$client, $client->serverInfo(), $transport];
        }

        try {
            $server = $this->client(OdooTransport::XmlRpc, $credentials)->serverInfo();
        } catch (OdooException $exception) {
            if ($exception->reason !== OdooErrorReason::NotOdoo) {
                throw $exception;
            }
            $server = $this->client(OdooTransport::Json2, $credentials)->serverInfo();
            if (! $server->hasJson2()) {
                throw new OdooException(OdooErrorReason::NotOdoo);
            }
        }
        $chosen = $server->hasJson2() ? OdooTransport::Json2 : OdooTransport::XmlRpc;

        return [$this->client($chosen, $credentials), $server, $chosen];
    }
}
