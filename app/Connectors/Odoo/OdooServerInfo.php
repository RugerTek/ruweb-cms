<?php

namespace App\Connectors\Odoo;

/**
 * What `common.version` answers: `server_version` ("19.0", "saas~18.3") and `server_version_info` ([19, 0, 0, "final",
 * 0, ""]). JSON-2 exists from 19.0 (odoo.com/documentation/19.0/developer/reference/external_api.html, consulted
 * 2026-11-30); the connector supports 16.0 and later (diseno-odoo.md §6).
 */
final class OdooServerInfo
{
    public const MIN_MAJOR_VERSION = 16;

    public const JSON2_MAJOR_VERSION = 19;

    public function __construct(
        public readonly string $version,
        public readonly int $major,
        public readonly int $minor,
        /** Odoo Online / SaaS build (`saas~18.3`). */
        public readonly bool $saas = false,
    ) {}

    public function supported(): bool
    {
        return $this->major >= self::MIN_MAJOR_VERSION;
    }

    public function hasJson2(): bool
    {
        return $this->major >= self::JSON2_MAJOR_VERSION;
    }
}
