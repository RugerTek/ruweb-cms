<?php

namespace App\Connectors\Odoo;

/**
 * Why a call to Odoo failed, in the terms the panel explains (diseno-odoo.md §7) and the outbox decides on: retryable
 * reasons are tried again later, the others need a person (wrong credentials, data Odoo rejects).
 */
enum OdooErrorReason: string
{
    /** URL, database, login or API key not saved. */
    case NotConfigured = 'not_configured';

    /** DNS, refused connection, TLS. */
    case Unreachable = 'unreachable';

    case Timeout = 'timeout';

    /** The URL answers but has no Odoo API (404 on `/xmlrpc/2/common` and `/json/2`). */
    case NotOdoo = 'not_odoo';

    case DatabaseNotFound = 'database_not_found';

    /** Login or API key rejected, or the key expired (API keys last three months at most on 19.0). */
    case InvalidCredentials = 'invalid_credentials';

    /** Odoo Online "One App Free" / "Standard": the external API needs the Custom plan, Odoo.sh or on-premise. */
    case ApiNotInPlan = 'api_not_in_plan';

    /** Older than OdooServerInfo::MIN_MAJOR_VERSION. */
    case UnsupportedVersion = 'unsupported_version';

    /** The model belongs to an Odoo app that is not installed. */
    case MissingModule = 'missing_module';

    /** The Odoo user lacks the access right or a record rule blocks it. */
    case AccessDenied = 'access_denied';

    /** Odoo rejected the values (`ValidationError`, `UserError`, a required field). */
    case Rejected = 'rejected';

    /** The site's own allowlist refused the model + method before any request. */
    case MethodNotAllowed = 'method_not_allowed';

    /** 5xx, a body that is not XML-RPC/JSON, or a shape the connector does not expect. */
    case BadResponse = 'bad_response';

    /** Worth trying again later without anyone changing anything. */
    public function retryable(): bool
    {
        return in_array($this, [self::Unreachable, self::Timeout, self::BadResponse], true);
    }

    /** Translation key of the panel message (`odoo.error_timeout`). */
    public function message(): string
    {
        return 'odoo.error_'.$this->value;
    }
}
