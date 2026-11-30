{{--
    The three features of the Odoo connector with their options (part of admin/connectors/odoo.blade.php). Lists of
    Odoo records (categories, warehouses, pricelists, teams, shipping products) come from the last "Test connection"
    ($choices); without them the setting takes the Odoo id. "Odoo decides" asks for a confirmation when chosen.
--}}
@php
    $idField = function (string $name, string $list) use ($choices, $settings, $input): string {
        $value = old($name, $settings[$name] ?? null);
        $options = (array) ($choices[$list] ?? []);
        $id = 'odoo-'.str_replace('_', '-', $name);
        if ($options === []) {
            return '<input type="number" min="1" id="'.e($id).'" name="'.e($name).'" value="'.e((string) $value).'" class="'.e($input).'" placeholder="'.e(__('odoo.field_id_placeholder')).'">';
        }
        $html = '<select id="'.e($id).'" name="'.e($name).'" class="'.e($input).'"><option value="">'.e(__('odoo.option_none')).'</option>';
        foreach ($options as $optionId => $label) {
            $html .= '<option value="'.e((string) $optionId).'"'.((string) $value === (string) $optionId ? ' selected' : '').'>'.e($label).'</option>';
        }

        return $html.'</select>';
    };
    $select = function (string $name, array $values) use ($settings, $input): string {
        $current = (string) old($name, $settings[$name] ?? '');
        $html = '<select id="odoo-'.e(str_replace('_', '-', $name)).'" name="'.e($name).'" class="'.e($input).'">';
        foreach ($values as $value) {
            $html .= '<option value="'.e($value).'"'.($current === $value ? ' selected' : '').'>'.e(__('odoo.'.$name.'_'.$value)).'</option>';
        }

        return $html.'</select>';
    };
    $check = fn (string $name): bool => (bool) old($name, $settings[$name] ?? false);
    $label = 'block text-xs text-gray-400 mb-1';
    $help = 'text-xs text-gray-500 mt-1';
@endphp
<section id="odoo-features" class="{{ $section }}" aria-labelledby="odoo-features-title">
    <h2 id="odoo-features-title" class="text-sm font-semibold text-white">{{ __('odoo.features_title') }}</h2>
    <p class="text-xs text-gray-500 mt-1 mb-4">{{ __('odoo.features_help') }}</p>
    <form method="POST" action="{{ route('admin.connectors.odoo.features') }}" class="space-y-5" data-odoo-features-form>
        @csrf
        @method('PUT')
        <input type="hidden" name="expected_revision" value="{{ $revision }}">

        {{-- Catalog --}}
        <fieldset class="space-y-3 border-t border-white/[0.06] pt-4" data-odoo-feature-settings="catalog">
            <legend class="sr-only">{{ __('odoo.feature_catalog') }}</legend>
            <label class="inline-flex items-start gap-2 text-sm text-white font-medium">
                <input type="checkbox" name="catalog_enabled" value="1" class="mt-0.5 rounded border-white/20 bg-[#1a1a1a]" @checked($check('catalog_enabled'))>
                <span>{{ __('odoo.feature_catalog') }}</span>
            </label>
            <p class="{{ $help }} ml-6">{{ __('odoo.feature_catalog_help') }}</p>
            @unless($shopCatalog)
                <p class="text-xs text-amber-200 ml-6">{{ __('odoo.feature_needs_shop') }}</p>
            @endunless
            <div class="grid gap-4 sm:grid-cols-2 ml-6">
                <div>
                    <label for="odoo-product-filter" class="{{ $label }}">{{ __('odoo.field_product_filter') }}</label>
                    {!! $select('product_filter', \App\Connectors\Odoo\OdooConnector::PRODUCT_FILTERS) !!}
                </div>
                <div>
                    <label for="odoo-product-filter-id" class="{{ $label }}">{{ __('odoo.field_product_filter_id') }}</label>
                    @if(old('product_filter', $settings['product_filter'] ?? '') === 'tag')
                        {!! $idField('product_filter_id', 'tags') !!}
                    @else
                        {!! $idField('product_filter_id', 'categories') !!}
                    @endif
                    <p class="{{ $help }}">{{ __('odoo.field_product_filter_id_help') }}</p>
                </div>
                <div>
                    <label for="odoo-product-owner" class="{{ $label }}">{{ __('odoo.field_product_owner') }}</label>
                    {!! $select('product_owner', \App\Connectors\Odoo\OdooConnector::PRODUCT_OWNERS) !!}
                    @if(($settings['product_owner'] ?? '') !== 'odoo')
                        <label class="mt-2 inline-flex items-start gap-2 text-xs text-gray-400">
                            <input type="checkbox" name="confirm_odoo_owner" value="1" class="mt-0.5 rounded border-white/20 bg-[#1a1a1a]">
                            <span>{{ __('odoo.owner_confirm') }}</span>
                        </label>
                    @endif
                    @error('product_owner')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="odoo-price-source" class="{{ $label }}">{{ __('odoo.field_price_source') }}</label>
                    {!! $select('price_source', \App\Connectors\Odoo\OdooConnector::PRICE_SOURCES) !!}
                    <p class="{{ $help }}">{{ __('odoo.field_price_source_help') }}</p>
                </div>
                <div>
                    <label for="odoo-pricelist-id" class="{{ $label }}">{{ __('odoo.field_pricelist_id') }}</label>
                    {!! $idField('pricelist_id', 'pricelists') !!}
                </div>
                <div>
                    <label for="odoo-warehouse-id" class="{{ $label }}">{{ __('odoo.field_warehouse_id') }}</label>
                    {!! $idField('warehouse_id', 'warehouses') !!}
                    <p class="{{ $help }}">{{ __('odoo.field_warehouse_id_help') }}</p>
                </div>
                <div>
                    <label for="odoo-sync-every-minutes" class="{{ $label }}">{{ __('odoo.field_sync_every_minutes') }}</label>
                    {!! $select('sync_every_minutes', \App\Connectors\Odoo\OdooConnector::SYNC_INTERVALS) !!}
                </div>
                <div class="flex items-end">
                    <label class="inline-flex items-start gap-2 text-sm text-gray-300">
                        <input type="checkbox" name="publish_on_import" value="1" class="mt-0.5 rounded border-white/20 bg-[#1a1a1a]" @checked($check('publish_on_import'))>
                        <span>{{ __('odoo.field_publish_on_import') }}</span>
                    </label>
                </div>
            </div>
            <p class="{{ $help }} ml-6">{{ __('odoo.field_prices_vat_help') }}</p>
        </fieldset>

        {{-- Orders --}}
        <fieldset class="space-y-3 border-t border-white/[0.06] pt-4" data-odoo-feature-settings="orders">
            <legend class="sr-only">{{ __('odoo.feature_orders') }}</legend>
            <label class="inline-flex items-start gap-2 text-sm text-white font-medium">
                <input type="checkbox" name="orders_enabled" value="1" class="mt-0.5 rounded border-white/20 bg-[#1a1a1a]" @checked($check('orders_enabled'))>
                <span>{{ __('odoo.feature_orders') }}</span>
            </label>
            <p class="{{ $help }} ml-6">{{ __('odoo.feature_orders_help') }}</p>
            @unless($shopCheckout)
                <p class="text-xs text-amber-200 ml-6">{{ __('odoo.feature_needs_checkout') }}</p>
            @endunless
            <div class="grid gap-4 sm:grid-cols-2 ml-6">
                <div>
                    <label for="odoo-order-trigger" class="{{ $label }}">{{ __('odoo.field_order_trigger') }}</label>
                    {!! $select('order_trigger', \App\Connectors\Odoo\OdooConnector::ORDER_TRIGGERS) !!}
                </div>
                <div class="flex items-end">
                    <label class="inline-flex items-start gap-2 text-sm text-gray-300">
                        <input type="checkbox" name="confirm_orders" value="1" class="mt-0.5 rounded border-white/20 bg-[#1a1a1a]" @checked($check('confirm_orders'))>
                        <span>{{ __('odoo.field_confirm_orders') }}</span>
                    </label>
                </div>
                <p class="{{ $help }} sm:col-span-2">{{ __('odoo.field_confirm_orders_help') }}</p>
                <div>
                    <label for="odoo-shipping-product-id" class="{{ $label }}">{{ __('odoo.field_shipping_product_id') }}</label>
                    {!! $idField('shipping_product_id', 'shipping_products') !!}
                    <p class="{{ $help }}">{{ __('odoo.field_shipping_product_id_help') }}</p>
                </div>
                <div>
                    <label for="odoo-orders-team-id" class="{{ $label }}">{{ __('odoo.field_orders_team_id') }}</label>
                    {!! $idField('orders_team_id', 'teams') !!}
                </div>
            </div>
        </fieldset>

        {{-- Leads --}}
        <fieldset class="space-y-3 border-t border-white/[0.06] pt-4" data-odoo-feature-settings="leads">
            <legend class="sr-only">{{ __('odoo.feature_leads') }}</legend>
            <label class="inline-flex items-start gap-2 text-sm text-white font-medium">
                <input type="checkbox" name="leads_enabled" value="1" class="mt-0.5 rounded border-white/20 bg-[#1a1a1a]" @checked($check('leads_enabled'))>
                <span>{{ __('odoo.feature_leads') }}</span>
            </label>
            <p class="{{ $help }} ml-6">{{ __('odoo.feature_leads_help') }}</p>
            <div class="grid gap-4 sm:grid-cols-2 ml-6">
                <div>
                    <label for="odoo-lead-forms" class="{{ $label }}">{{ __('odoo.field_lead_forms') }}</label>
                    <input type="text" id="odoo-lead-forms" name="lead_forms" value="{{ old('lead_forms', $settings['lead_forms'] ?? 'all') }}" class="{{ $input }} font-mono">
                    <p class="{{ $help }}">{{ __('odoo.field_lead_forms_help', ['forms' => implode(', ', array_keys((array) config('cms.forms', [])))]) }}</p>
                    @error('lead_forms')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="odoo-lead-source" class="{{ $label }}">{{ __('odoo.field_lead_source') }}</label>
                    <input type="text" id="odoo-lead-source" name="lead_source" value="{{ old('lead_source', $settings['lead_source'] ?? '') }}" class="{{ $input }}" placeholder="{{ __('odoo.field_lead_source_placeholder', ['domain' => parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'web']) }}">
                </div>
                <div>
                    <label for="odoo-leads-team-id" class="{{ $label }}">{{ __('odoo.field_leads_team_id') }}</label>
                    {!! $idField('leads_team_id', 'teams') !!}
                </div>
            </div>
        </fieldset>

        <button type="submit" class="{{ $primary }}">{{ __('connectors.action_save') }}</button>
    </form>
</section>
