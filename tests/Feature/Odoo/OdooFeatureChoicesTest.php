<?php

namespace Tests\Feature\Odoo;

use App\Connectors\ConnectorRegistry;
use App\Connectors\Odoo\OdooCapabilityProbe;
use App\Connectors\Odoo\Transport\OdooHttpTransport;
use App\Models\OdooSyncCursor;
use App\Models\User;
use App\Services\Connectors\ConnectorOperations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Admin > Connectors > Odoo, features form: the Odoo ids are picked by name from the lists of the last «Probar
 * conexión» (never asking Odoo while the panel renders) and «Formularios» is a list of checkboxes.
 */
class OdooFeatureChoicesTest extends TestCase
{
    use RefreshDatabase;

    private const CHOICES = [
        'categories' => [1 => 'All', 4 => 'All / Indumentaria', 5 => 'All / Matería'],
        'tags' => [12 => 'Nuevos', 13 => 'Ofertas'],
        'pricelists' => [1 => 'Precio público (PYG)', 3 => 'Mayoristas'],
        'warehouses' => [1 => 'Depósito Central', 2 => 'Sucursal San Lorenzo'],
        'teams' => [1 => 'Ventas web', 5 => 'Mostrador'],
        'shipping_products' => [40 => 'Envío a domicilio'],
    ];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        OdooHttpTransport::resolveHostsUsing(fn (string $host): array => ['93.184.215.14']);
        $this->actingAs($this->admin)->put(route('admin.connectors.odoo.connection'), [
            'url' => 'https://tiendaguarani.odoo.com', 'database' => 'tiendaguarani-main-1234567', 'login' => 'web@tiendaguarani.com.py',
            'transport' => 'auto', 'api_key' => '0f9c2b7e4d1a8c3e5b6f7a9d0e1c2b3a4f5e6d7c',
        ])->assertSessionHasNoErrors();
    }

    protected function tearDown(): void
    {
        OdooHttpTransport::resolveHostsUsing(null);
        parent::tearDown();
    }

    /** A «Probar conexión» that found these lists. */
    private function tested(array $choices = self::CHOICES): void
    {
        OdooSyncCursor::query()->updateOrCreate(['stream' => OdooSyncCursor::STREAM_CONNECTION], [
            'last_status' => OdooSyncCursor::STATUS_OK, 'last_finished_at' => now(), 'state_json' => ['choices' => $choices],
        ]);
    }

    /** @param array<string, mixed> $settings */
    private function saved(array $settings): void
    {
        app(ConnectorOperations::class)->updateSettings($this->admin, 'odoo', $settings, null);
    }

    private function detail(): TestResponse
    {
        return $this->actingAs($this->admin)->get(route('admin.connectors.show', ['connector' => 'odoo']))->assertOk();
    }

    /** @param array<string, mixed> $input */
    private function features(array $input): TestResponse
    {
        return $this->actingAs($this->admin)->put(route('admin.connectors.odoo.features'), $input + [
            'product_filter' => 'category', 'product_owner' => 'keep_manual', 'price_source' => 'list_price',
            'sync_every_minutes' => '15', 'order_trigger' => 'placed_manual', 'lead_forms_all' => '1',
        ]);
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        return app(ConnectorRegistry::class)->settings('odoo');
    }

    public function test_without_a_test_the_selects_are_disabled_and_keep_the_saved_ids(): void
    {
        $this->saved(['pricelist_id' => 3, 'warehouse_id' => 2]);

        $response = $this->detail()
            ->assertSee(__('odoo.choices_untested'))
            ->assertDontSee('Número (id) en Odoo')
            ->assertDontSee('type="number"', false);
        $this->assertSame(7, substr_count($response->getContent(), 'data-odoo-choices="untested"'));
        $this->assertMatchesRegularExpression('/<select id="odoo-pricelist-id" name="pricelist_id"[^>]* disabled/', $response->getContent());

        // A disabled select is not sent: what was saved stays.
        $this->features([])->assertSessionHasNoErrors();
        $this->assertSame([3, 2], [$this->settings()['pricelist_id'], $this->settings()['warehouse_id']]);
        // And without a list no new id can come in.
        $this->features(['pricelist_id' => '1'])->assertSessionHasErrors(['pricelist_id' => __('odoo.error_choice_unknown')]);
        $this->assertSame(3, $this->settings()['pricelist_id']);
    }

    public function test_after_a_test_the_selects_show_names_and_save_the_id(): void
    {
        $this->tested();
        $this->saved(['product_filter' => 'category', 'product_filter_id' => 4, 'orders_team_id' => 5]);

        $html = $this->detail()
            ->assertDontSee(__('odoo.choices_untested'))
            ->assertSee('Precio público (PYG)')
            ->assertSee('Sucursal San Lorenzo')
            ->assertSee('Envío a domicilio')
            ->assertSee('Nuevos')
            ->assertSee('<option value="4" selected>All / Indumentaria</option>', false)
            ->assertSee('<option value="5" selected>Mostrador</option>', false)
            ->assertSee('data-odoo-filter-choice="category" >', false)
            ->assertSee('data-odoo-filter-choice="tag"  hidden', false)
            ->getContent();
        $this->assertStringNotContainsString('data-odoo-missing', $html);

        $this->features([
            'product_filter_category_id' => '5', 'product_filter_tag_id' => '13', 'pricelist_id' => '3', 'warehouse_id' => '2',
            'shipping_product_id' => '40', 'orders_team_id' => '1', 'leads_team_id' => '5',
        ])->assertSessionHasNoErrors();
        $settings = $this->settings();
        $this->assertSame([5, 3, 2, 40, 1, 5], [$settings['product_filter_id'], $settings['pricelist_id'], $settings['warehouse_id'], $settings['shipping_product_id'], $settings['orders_team_id'], $settings['leads_team_id']]);

        // The tag select is used when the filter is «a tag»; emptying a select clears the setting.
        $this->features(['product_filter' => 'tag', 'product_filter_category_id' => '4', 'product_filter_tag_id' => '12', 'leads_team_id' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['tag', 12, null], [$this->settings()['product_filter'], $this->settings()['product_filter_id'], $this->settings()['leads_team_id']]);
        // «Published» leaves the saved id alone.
        $this->features(['product_filter' => 'published', 'product_filter_tag_id' => '13'])->assertSessionHasNoErrors();
        $this->assertSame(['published', 12], [$this->settings()['product_filter'], $this->settings()['product_filter_id']]);
    }

    public function test_an_id_outside_the_list_is_refused(): void
    {
        $this->tested();
        $this->saved(['warehouse_id' => 1]);

        $this->features(['warehouse_id' => '99'])->assertSessionHasErrors(['warehouse_id' => __('odoo.error_choice_unknown')]);
        // A category id is not a tag.
        $this->features(['product_filter' => 'tag', 'product_filter_tag_id' => '4'])->assertSessionHasErrors('product_filter_id');
        $this->features(['shipping_product_id' => 'abc'])->assertSessionHasErrors('shipping_product_id');
        $this->assertSame(1, $this->settings()['warehouse_id']);
        $this->assertNull($this->settings()['shipping_product_id']);
    }

    public function test_a_list_cut_at_the_limit_or_unreadable_takes_a_typed_id(): void
    {
        $categories = [];
        foreach (range(1, OdooCapabilityProbe::CHOICES_LIMIT) as $id) {
            $categories[$id] = 'Categoría '.$id;
        }
        $this->tested(['categories' => $categories, 'teams' => []] + self::CHOICES);

        $html = $this->detail()
            ->assertSee(__('odoo.choices_open'))
            ->assertSee('<option value="200">Categoría 200</option>', false)
            ->getContent();
        $this->assertMatchesRegularExpression('/<input type="text"[^>]* name="product_filter_category_id"[^>]* list="odoo-product-filter-category-id-options"/', $html);
        $this->assertMatchesRegularExpression('/<input type="text"[^>]* name="leads_team_id"/', $html);
        $this->assertMatchesRegularExpression('/<select id="odoo-warehouse-id" name="warehouse_id"/', $html, 'a complete list stays a select');

        // A category past the 200 listed, and a team of a list the user cannot read.
        $this->features(['product_filter_category_id' => '512', 'leads_team_id' => '3'])->assertSessionHasNoErrors();
        $this->assertSame([512, 3], [$this->settings()['product_filter_id'], $this->settings()['leads_team_id']]);
        $this->features(['product_filter_category_id' => '0'])->assertSessionHasErrors('product_filter_id');
        $this->features(['leads_team_id' => 'abc'])->assertSessionHasErrors('leads_team_id');
        // A complete list still refuses what it does not have.
        $this->features(['warehouse_id' => '99'])->assertSessionHasErrors('warehouse_id');
    }

    public function test_a_saved_id_odoo_no_longer_lists_is_kept_and_shown(): void
    {
        $this->saved(['warehouse_id' => 9, 'leads_team_id' => 5]);
        $this->tested();

        $this->detail()
            ->assertSee('<option value="9" selected data-odoo-missing>'.e(__('odoo.option_missing', ['id' => 9])).'</option>', false)
            ->assertSee('#9 (no encontrado en Odoo)');

        // Saving the form as it is keeps it; another id outside the list does not get in.
        $this->features(['warehouse_id' => '9', 'leads_team_id' => '5'])->assertSessionHasNoErrors();
        $this->assertSame(9, $this->settings()['warehouse_id']);
        $this->features(['warehouse_id' => '8'])->assertSessionHasErrors('warehouse_id');
        $this->assertSame(9, $this->settings()['warehouse_id']);
    }

    public function test_forms_are_checkboxes_saved_as_keys_or_all(): void
    {
        config(['cms.forms.quote' => config('cms.forms.contact')]);

        // Default `all`: «Todos los formularios» ticked, each form ticked and disabled.
        $this->detail()
            ->assertSee(__('odoo.field_lead_forms_all'))
            ->assertSee('Contacto')
            ->assertDontSee('name="lead_forms" ', false)
            ->assertSee('name="lead_forms_all" value="1" class="mt-0.5 rounded border-white/20 bg-[#1a1a1a]" data-odoo-lead-forms-all checked', false);

        $this->features(['lead_forms_all' => '0', 'lead_forms' => ['contact', 'quote']])->assertSessionHasNoErrors();
        $this->assertSame('contact,quote', $this->settings()['lead_forms']);
        $this->features(['lead_forms_all' => '0', 'lead_forms' => ['quote']])->assertSessionHasNoErrors();
        $this->assertSame('quote', $this->settings()['lead_forms']);
        $html = $this->detail()->getContent();
        $this->assertMatchesRegularExpression('/value="quote"[^>]*data-odoo-lead-form checked/', $html);
        $this->assertMatchesRegularExpression('/value="contact"[^>]*data-odoo-lead-form\s*>/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-odoo-lead-forms-all checked/', $html);

        $this->features(['lead_forms_all' => '0'])->assertSessionHasErrors(['lead_forms' => __('odoo.error_lead_forms_empty')]);
        $this->features(['lead_forms_all' => '0', 'lead_forms' => ['newsletter']])->assertSessionHasErrors(['lead_forms' => __('odoo.error_lead_forms_unknown')]);
        $this->assertSame('quote', $this->settings()['lead_forms']);

        $this->features(['lead_forms_all' => '1', 'lead_forms' => ['quote']])->assertSessionHasNoErrors();
        $this->assertSame('all', $this->settings()['lead_forms']);
    }

    public function test_a_form_removed_from_the_site_stays_ticked(): void
    {
        $this->saved(['lead_forms' => 'contact,quote']);

        $this->detail()->assertSee(__('odoo.field_lead_forms_missing', ['form' => 'quote']));
        $this->features(['lead_forms_all' => '0', 'lead_forms' => ['contact', 'quote']])->assertSessionHasNoErrors();
        $this->assertSame('contact,quote', $this->settings()['lead_forms']);
    }
}
