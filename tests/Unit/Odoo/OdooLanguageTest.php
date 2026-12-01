<?php

namespace Tests\Unit\Odoo;

use App\Connectors\Odoo\OdooLanguage;
use PHPUnit\Framework\TestCase;

/**
 * The Odoo language code the catalog is read in, picked among the active `res.lang` of the client's Odoo (an inactive
 * code makes Odoo refuse the whole call).
 */
class OdooLanguageTest extends TestCase
{
    public function test_spanish_prefers_paraguay_then_latin_america_then_spain(): void
    {
        $this->assertSame('es_PY', OdooLanguage::pick('es', ['en_US', 'es_ES', 'es_419', 'es_PY']));
        $this->assertSame('es_419', OdooLanguage::pick('es', ['es_ES', 'es_419']));
        $this->assertSame('es_ES', OdooLanguage::pick('es', ['es_ES', 'es_AR']));
        $this->assertSame('es_AR', OdooLanguage::pick('es', ['es_MX', 'es_AR', 'fr_FR']), 'any other Spanish, in a stable order');
    }

    public function test_other_languages_and_regional_site_codes(): void
    {
        $this->assertSame('fr_FR', OdooLanguage::pick('fr', ['fr_BE', 'fr_FR']));
        $this->assertSame('pt_BR', OdooLanguage::pick('pt', ['pt_PT', 'pt_BR']));
        $this->assertSame('pt_PT', OdooLanguage::pick('pt-PT', ['pt_PT', 'pt_BR']), 'a regional site code is matched first');
        $this->assertSame('sr@latin', OdooLanguage::pick('sr', ['sr@latin']));
    }

    public function test_without_a_match_only_english_falls_back_to_the_source_language(): void
    {
        $this->assertNull(OdooLanguage::pick('es', ['en_US', 'fr_FR']));
        $this->assertNull(OdooLanguage::pick('es', []));
        $this->assertSame('en_US', OdooLanguage::pick('en', ['es_PY']), 'en_US is always valid in Odoo');
        $this->assertSame('en_GB', OdooLanguage::pick('en', ['en_GB', 'es_PY']));
        $this->assertSame([], OdooLanguage::context(null));
        $this->assertSame(['lang' => 'es_PY'], OdooLanguage::context('es_PY'));
    }
}
