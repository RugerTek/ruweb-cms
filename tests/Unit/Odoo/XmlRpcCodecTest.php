<?php

namespace Tests\Unit\Odoo;

use App\Connectors\Odoo\OdooErrorReason;
use App\Connectors\Odoo\OdooException;
use App\Connectors\Odoo\Transport\XmlRpcCodec;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use stdClass;

/** The XML-RPC codec of the Odoo connector: types both ways, faults, and refusal of DTDs (XXE). */
class XmlRpcCodecTest extends TestCase
{
    private function response(string $value): string
    {
        return '<?xml version="1.0"?><methodResponse><params><param><value>'.$value.'</value></param></params></methodResponse>';
    }

    public function test_it_encodes_every_type_odoo_receives(): void
    {
        $xml = XmlRpcCodec::encodeCall('execute_kw', [
            'acme-main', 7, 'key', 'res.partner', 'search_read',
            [[['email', '=ilike', 'Ana <ana@example.com> & co']]],
            ['fields' => ['name'], 'limit' => 5, 'context' => ['active_test' => false]],
            1.5, 2.0, null, new stdClass, new DateTimeImmutable('2026-11-30 11:05:00', new DateTimeZone('America/Asuncion')),
        ]);

        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?><methodCall><methodName>execute_kw</methodName>', $xml);
        $this->assertStringContainsString('<value><string>acme-main</string></value>', $xml);
        $this->assertStringContainsString('<value><int>7</int></value>', $xml);
        $this->assertStringContainsString('<string>Ana &lt;ana@example.com&gt; &amp; co</string>', $xml);
        $this->assertStringContainsString('<member><name>active_test</name><value><boolean>0</boolean></value></member>', $xml);
        $this->assertStringContainsString('<double>1.5</double>', $xml);
        $this->assertStringContainsString('<double>2.0</double>', $xml);
        $this->assertStringContainsString('<value><nil/></value>', $xml);
        $this->assertStringContainsString('<value><struct></struct></value>', $xml);
        // Dates travel in UTC (Asunción is UTC-3).
        $this->assertStringContainsString('<dateTime.iso8601>20261130T14:05:00</dateTime.iso8601>', $xml);
        $this->assertNotFalse(simplexml_load_string($xml));
    }

    public function test_it_drops_characters_xml_does_not_allow(): void
    {
        $xml = XmlRpcCodec::encodeCall('m', ["a\x01b\x00c\u{1F600}"]);

        $this->assertStringContainsString("<string>abc\u{1F600}</string>", $xml);
        $this->assertNotFalse(simplexml_load_string($xml));
    }

    public function test_it_decodes_odoo_answers(): void
    {
        // A search_read of product.product as Odoo 18 answers it (many2one as [id, name], untyped string, base64 image).
        $body = $this->response('<array><data><value><struct>'
            .'<member><name>id</name><value><int>12</int></value></member>'
            .'<member><name>name</name><value><string>Remera Ñandutí</string></value></member>'
            .'<member><name>default_code</name><value>REM-01</value></member>'
            .'<member><name>lst_price</name><value><double>150000.0</double></value></member>'
            .'<member><name>categ_id</name><value><array><data><value><int>4</int></value><value><string>All / Indumentaria</string></value></data></array></value></member>'
            .'<member><name>barcode</name><value><boolean>0</boolean></value></member>'
            .'<member><name>image_1920</name><value><base64>'.base64_encode('iVBORw0KGgo=').'</base64></value></member>'
            .'<member><name>write_date</name><value><dateTime.iso8601>20261130T14:05:00</dateTime.iso8601></value></member>'
            .'<member><name>big</name><value><i8>9007199254740993</i8></value></member>'
            .'<member><name>nothing</name><value><nil/></value></member>'
            .'</struct></value></data></array>');

        $this->assertSame([[
            'id' => 12,
            'name' => 'Remera Ñandutí',
            'default_code' => 'REM-01',
            'lst_price' => 150000.0,
            'categ_id' => [4, 'All / Indumentaria'],
            'barcode' => false,
            'image_1920' => 'iVBORw0KGgo=',
            'write_date' => '2026-11-30 14:05:00',
            'big' => 9007199254740993,
            'nothing' => null,
        ]], XmlRpcCodec::decodeResponse($body));
    }

    public function test_a_fault_comes_back_as_data_with_its_last_line(): void
    {
        $body = '<?xml version="1.0"?><methodResponse><fault><value><struct>'
            .'<member><name>faultCode</name><value><int>3</int></value></member>'
            .'<member><name>faultString</name><value><string>Traceback (most recent call last):'."\n"
            .'  File "/odoo/service/model.py", line 1, in dispatch'."\n"
            .'odoo.exceptions.AccessDenied: Access Denied'."\n".'</string></value></member>'
            .'</struct></value></fault></methodResponse>';

        $parsed = XmlRpcCodec::parse($body);
        $this->assertTrue($parsed['fault']);
        $this->assertSame('3', $parsed['fault_code']);
        $this->assertSame('odoo.exceptions.AccessDenied: Access Denied', XmlRpcCodec::faultSummary($parsed['fault_string']));

        try {
            XmlRpcCodec::decodeResponse($body);
            $this->fail('A fault must throw.');
        } catch (OdooException $exception) {
            $this->assertSame('odoo.exceptions.AccessDenied: Access Denied', $exception->detail);
        }
    }

    public function test_it_refuses_doctype_entities_and_other_encodings(): void
    {
        $bodies = [
            'xxe' => '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><methodResponse><params><param><value><string>&x;</string></value></param></params></methodResponse>',
            'laughs' => '<?xml version="1.0"?><!DOCTYPE lolz [<!ENTITY lol "lol"><!ENTITY lol2 "&lol;&lol;">]><methodResponse><params><param><value>&lol2;</value></param></params></methodResponse>',
            'lowercase' => '<?xml version="1.0"?><!doctype r><methodResponse/>',
            'utf16' => mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE r><methodResponse/>', 'UTF-16LE', 'UTF-8'),
            'html' => '<html><body>Bad gateway</body></html>',
            'empty' => '',
            'no params' => '<?xml version="1.0"?><methodResponse></methodResponse>',
            'bad int' => $this->response('<int>12abc</int>'),
            'bad boolean' => $this->response('<boolean>yes</boolean>'),
            'bad date' => $this->response('<dateTime.iso8601>yesterday</dateTime.iso8601>'),
            'unknown type' => $this->response('<object>1</object>'),
        ];

        foreach ($bodies as $name => $body) {
            try {
                XmlRpcCodec::parse($body);
                $this->fail("Accepted: {$name}");
            } catch (OdooException $exception) {
                $this->assertSame(OdooErrorReason::BadResponse, $exception->reason, $name);
            }
        }
    }
}
