<?php

namespace App\Connectors\Odoo;

/**
 * What "Test connection" found: version, the transport in use (never Auto), the user and the installed modules among the
 * ones OdooFeature asks for. Stored without secrets in the `connection` row of `odoo_sync_cursors` (`state_json`, shape
 * of toArray()) and read by the panel and MCP.
 */
final class OdooCapabilities
{
    /**
     * @param  list<string>  $installedModules  technical names (`sale`, `stock`…)
     */
    public function __construct(
        public readonly OdooServerInfo $server,
        public readonly OdooTransport $transport,
        public readonly OdooIdentity $identity,
        public readonly array $installedModules,
    ) {}

    public function has(string $module): bool
    {
        return in_array($module, $this->installedModules, true);
    }

    /** Every required module of $feature is installed. */
    public function supports(OdooFeature $feature): bool
    {
        return array_diff($feature->requiredModules(), $this->installedModules) === [];
    }

    /** @return list<string> required modules of $feature that are missing */
    public function missingFor(OdooFeature $feature): array
    {
        return array_values(array_diff($feature->requiredModules(), $this->installedModules));
    }

    /**
     * @return array{version: string, major: int, minor: int, saas: bool, transport: string, uid: int, user_name: string, login: string, modules: list<string>}
     */
    public function toArray(): array
    {
        return [
            'version' => $this->server->version,
            'major' => $this->server->major,
            'minor' => $this->server->minor,
            'saas' => $this->server->saas,
            'transport' => $this->transport->value,
            'uid' => $this->identity->uid,
            'user_name' => $this->identity->name,
            'login' => $this->identity->login,
            'modules' => $this->installedModules,
        ];
    }

    /**
     * The stored shape back, or null when it is missing or incomplete (never tested, or stored by an older version).
     *
     * @param  array<string, mixed>|null  $data
     */
    public static function fromArray(?array $data): ?self
    {
        if (! is_array($data) || ! is_string($data['version'] ?? null) || ! is_int($data['major'] ?? null)
            || ! is_int($data['uid'] ?? null) || ! is_array($data['modules'] ?? null)) {
            return null;
        }
        $transport = OdooTransport::tryFrom((string) ($data['transport'] ?? ''));
        if ($transport === null || $transport === OdooTransport::Auto) {
            return null;
        }

        return new self(
            new OdooServerInfo($data['version'], $data['major'], (int) ($data['minor'] ?? 0), (bool) ($data['saas'] ?? false)),
            $transport,
            new OdooIdentity($data['uid'], (string) ($data['user_name'] ?? ''), (string) ($data['login'] ?? '')),
            array_values(array_filter($data['modules'], 'is_string')),
        );
    }
}
