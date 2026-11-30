<?php

namespace App\Connectors\Odoo\Transport;

use App\Connectors\Odoo\OdooErrorReason;
use App\Connectors\Odoo\OdooException;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use SimpleXMLElement;
use stdClass;

/**
 * XML-RPC without ext-xmlrpc (PHP 8 dropped it): builds a `methodCall` and reads a `methodResponse` (plans:
 * diseno-odoo.md §1, the same approach as RuWeb Cloud's codec, written again for this connector).
 *
 * - Encodes int, bool, string, float, null (`<nil/>`, Odoo runs with allow_none), dates (`dateTime.iso8601` in UTC),
 *   lists (`array`) and associative arrays / stdClass (`struct`; `new stdClass` is the empty struct `{}`). Text is
 *   escaped and characters XML 1.0 does not allow are dropped, so a value typed by a person never breaks the request.
 * - Decodes those types plus i4, i8 and base64. A `<value>` without a type is a string. Dates come back as the UTC
 *   string `Y-m-d H:i:s` the rest of the connector compares (never converted to the site timezone); `<base64>` comes
 *   back decoded: Odoo sends Binary fields (images) as base64 text wrapped in `<base64>`, so the result is the base64
 *   string OdooClient promises.
 * - Never resolves entities: a body with DOCTYPE or ENTITY (XXE, "billion laughs") or a NUL byte (another encoding
 *   hiding one) is refused before parsing, and libxml runs without network access.
 */
final class XmlRpcCodec
{
    /** @param list<mixed> $params */
    public static function encodeCall(string $method, array $params): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><methodCall><methodName>'.self::text($method).'</methodName><params>';
        foreach ($params as $param) {
            $xml .= '<param>'.self::encodeValue($param).'</param>';
        }

        return $xml.'</params></methodCall>';
    }

    /** One typed `<value>`. */
    public static function encodeValue(mixed $value): string
    {
        return '<value>'.match (true) {
            $value === null => '<nil/>',
            is_bool($value) => '<boolean>'.($value ? '1' : '0').'</boolean>',
            is_int($value) => '<int>'.$value.'</int>',
            is_float($value) => '<double>'.self::double($value).'</double>',
            is_string($value) => '<string>'.self::text($value).'</string>',
            $value instanceof DateTimeInterface => '<dateTime.iso8601>'.DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'))->format('Ymd\TH:i:s').'</dateTime.iso8601>',
            $value instanceof stdClass => self::struct(get_object_vars($value)),
            is_array($value) && array_is_list($value) => '<array><data>'.implode('', array_map(self::encodeValue(...), $value)).'</data></array>',
            is_array($value) => self::struct($value),
            default => throw new InvalidArgumentException('XML-RPC cannot encode '.get_debug_type($value).'.'),
        }.'</value>';
    }

    /**
     * The response as data: either the returned value or the fault Odoo raised.
     *
     * @return array{fault: bool, value: mixed, fault_code: string, fault_string: string}
     *
     * @throws OdooException (BadResponse) when the body is not a readable methodResponse
     */
    public static function parse(string $body): array
    {
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $body) === 1 || str_contains($body, "\0")) {
            throw self::unreadable();
        }

        $previous = libxml_use_internal_errors(true);
        try {
            // No LIBXML_NOENT: entities are never substituted; LIBXML_NONET: nothing is fetched from the network.
            $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($xml === false || $xml->getName() !== 'methodResponse' || dom_import_simplexml($xml)->ownerDocument?->doctype !== null) {
            throw self::unreadable();
        }

        if (isset($xml->fault)) {
            $fault = isset($xml->fault->value) ? self::decodeValue($xml->fault->value) : null;

            return [
                'fault' => true,
                'value' => null,
                'fault_code' => is_array($fault) && is_scalar($fault['faultCode'] ?? null) ? (string) $fault['faultCode'] : '',
                'fault_string' => is_array($fault) && is_scalar($fault['faultString'] ?? null) ? (string) $fault['faultString'] : '',
            ];
        }

        if (! isset($xml->params->param->value)) {
            throw self::unreadable();
        }

        return ['fault' => false, 'value' => self::decodeValue($xml->params->param->value), 'fault_code' => '', 'fault_string' => ''];
    }

    /**
     * The returned value; a fault becomes an OdooException (Rejected) with its last line as detail. The clients use
     * parse() to tell the fault kinds apart.
     *
     * @throws OdooException
     */
    public static function decodeResponse(string $body): mixed
    {
        $response = self::parse($body);
        if ($response['fault']) {
            throw new OdooException(OdooErrorReason::Rejected, self::faultSummary($response['fault_string']));
        }

        return $response['value'];
    }

    /**
     * The meaningful line of a faultString: Odoo sends the whole Python traceback, whose last non-empty line is the
     * exception (`odoo.exceptions.AccessDenied: Access Denied`).
     */
    public static function faultSummary(string $faultString): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $faultString) ?: []), fn (string $line): bool => $line !== ''));

        return $lines === [] ? '' : $lines[count($lines) - 1];
    }

    private static function decodeValue(SimpleXMLElement $value): mixed
    {
        $children = $value->children();
        if ($children->count() === 0) {
            return (string) $value;
        }

        $typed = $children[0];
        $text = (string) $typed;

        return match ($typed->getName()) {
            'int', 'i4', 'i8' => self::integer($text),
            'boolean' => match (trim($text)) {
                '1' => true,
                '0' => false,
                default => throw self::unreadable(),
            },
            'string' => $text,
            'double' => is_numeric(trim($text)) ? (float) trim($text) : throw self::unreadable(),
            'nil' => null,
            'dateTime.iso8601' => self::dateTime($text),
            'base64' => self::base64($text),
            'array' => self::decodeArray($typed),
            'struct' => self::decodeStruct($typed),
            default => throw self::unreadable(),
        };
    }

    /** @return list<mixed> */
    private static function decodeArray(SimpleXMLElement $array): array
    {
        $values = [];
        foreach ($array->data->value ?? [] as $value) {
            $values[] = self::decodeValue($value);
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private static function decodeStruct(SimpleXMLElement $struct): array
    {
        $members = [];
        foreach ($struct->member ?? [] as $member) {
            if (! isset($member->value)) {
                throw self::unreadable();
            }
            $members[(string) $member->name] = self::decodeValue($member->value);
        }

        return $members;
    }

    /** @param array<array-key, mixed> $members */
    private static function struct(array $members): string
    {
        $xml = '<struct>';
        foreach ($members as $name => $member) {
            $xml .= '<member><name>'.self::text((string) $name).'</name>'.self::encodeValue($member).'</member>';
        }

        return $xml.'</struct>';
    }

    /** Escapes markup and drops what XML 1.0 does not allow (control characters, broken UTF-8). */
    private static function text(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function double(float $value): string
    {
        if (! is_finite($value)) {
            throw new InvalidArgumentException('XML-RPC has no infinity nor NaN.');
        }
        $text = var_export($value, true);

        return str_contains($text, '.') || str_contains($text, 'E') ? $text : $text.'.0';
    }

    private static function integer(string $text): int
    {
        $text = trim($text);
        if (preg_match('/^[+-]?\d+$/', $text) !== 1) {
            throw self::unreadable();
        }

        return (int) $text;
    }

    /** `20261130T14:05:00` (XML-RPC) or `2026-11-30T14:05:00`, without zone = UTC, as `2026-11-30 14:05:00`. */
    private static function dateTime(string $text): string
    {
        $text = trim($text);
        $utc = new DateTimeZone('UTC');
        foreach (['Ymd\TH:i:s', 'Y-m-d\TH:i:s'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $text, $utc);
            if ($date !== false && $date->format($format) === $text) {
                return $date->format('Y-m-d H:i:s');
            }
        }

        throw self::unreadable();
    }

    private static function base64(string $text): string
    {
        $decoded = base64_decode((string) preg_replace('/\s+/', '', $text), true);

        return $decoded === false ? throw self::unreadable() : $decoded;
    }

    private static function unreadable(): OdooException
    {
        return new OdooException(OdooErrorReason::BadResponse, 'Unreadable XML-RPC response.');
    }
}
