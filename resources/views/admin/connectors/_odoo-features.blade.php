{{--
    The three features of the Odoo connector with their options (part of admin/connectors/odoo.blade.php). Settings that
    hold an Odoo id (category, tag, pricelist, warehouse, teams, shipping product) are selects with the names read by
    the last "Test connection" ($choices, OdooConnectionOperations::choices()); the panel never calls Odoo. Never tested:
    the select is disabled (not sent, the saved id stays). A saved id Odoo no longer lists stays selected as
    "#id (not found in Odoo)". A list that may be missing options (OdooConnectionOperations::openList(): cut at the
    probe's limit, or unreadable) is a text field for the id with the listed names as suggestions. "Forms" ticks the
    site's forms (`cms.forms`) or "All the forms". "Odoo decides" asks for a confirmation when chosen.
--}}
@php
    $choiceField = function (string $setting, string $name, string $id, ?string $list) use ($choices, $settings, $input): string {
        $value = (string) old($name, $settings[$setting] ?? '');
        if ($choices === null) {
            return '<select id="'.e($id).'" name="'.e($name).'" class="'.e($input).' opacity-60" disabled data-odoo-choices="untested"><option>'.e(__('odoo.choices_untested')).'</option></select>';
        }
        $listed = $list !== null && is_array($choices[$list] ?? null);
        $options = $listed ? $choices[$list] : [];
        if ($listed && \App\Services\Connectors\Odoo\OdooConnectionOperations::openList($options)) {
            // More records than the test lists, or none readable: the id is typed, with the listed names as suggestions.
            $html = '<input type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off" id="'.e($id).'" name="'.e($name).'" value="'.e($value).'" class="'.e($input).'" list="'.e($id).'-options" data-odoo-choices="'.e($list).'" data-odoo-choices-open><datalist id="'.e($id).'-options">';
            foreach ($options as $optionId => $label) {
                $html .= '<option value="'.e((string) $optionId).'">'.e($label).'</option>';
            }

            return $html.'</datalist><p class="text-xs text-gray-500 mt-1">'.e(__('odoo.choices_open')).'</p>';
        }
        $html = '<select id="'.e($id).'" name="'.e($name).'" class="'.e($input).'" data-odoo-choices="'.e((string) $list).'"><option value="">'.e(__('odoo.option_none')).'</option>';
        $found = false;
        foreach ($options as $optionId => $label) {
            $selected = $value === (string) $optionId;
            $found = $found || $selected;
            $html .= '<option value="'.e((string) $optionId).'"'.($selected ? ' selected' : '').'>'.e($label).'</option>';
        }
        if (! $found && preg_match('/^\d+$/', $value) === 1) {
            $html .= '<option value="'.e($value).'" selected data-odoo-missing>'.e(__('odoo.option_missing', ['id' => $value])).'</option>';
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
                    <p class="{{ $help }}" data-odoo-filter-help>{{ __('odoo.field_product_filter_help') }}</p>
                </div>
                @php
                    $filter = (string) old('product_filter', $settings['product_filter'] ?? '');
                    $savedFilter = (string) ($settings['product_filter'] ?? '');
                @endphp
                <div data-odoo-filter-choice="category" @if($filter !== 'category') hidden @endif>
                    <label for="odoo-product-filter-category-id" class="{{ $label }}">{{ __('odoo.field_product_filter_category') }}</label>
                    {!! $choiceField($savedFilter === 'category' ? 'product_filter_id' : '_none', 'product_filter_category_id', 'odoo-product-filter-category-id', 'categories') !!}
                    @error('product_filter_id')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
                </div>
                <div data-odoo-filter-choice="tag" @if($filter !== 'tag') hidden @endif>
                    <label for="odoo-product-filter-tag-id" class="{{ $label }}">{{ __('odoo.field_product_filter_tag') }}</label>
                    {!! $choiceField($savedFilter === 'tag' ? 'product_filter_id' : '_none', 'product_filter_tag_id', 'odoo-product-filter-tag-id', 'tags') !!}
                    @error('product_filter_id')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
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
                    {!! $choiceField('pricelist_id', 'pricelist_id', 'odoo-pricelist-id', 'pricelists') !!}
                    @error('pricelist_id')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="odoo-warehouse-id" class="{{ $label }}">{{ __('odoo.field_warehouse_id') }}</label>
                    {!! $choiceField('warehouse_id', 'warehouse_id', 'odoo-warehouse-id', 'warehouses') !!}
                    @error('warehouse_id')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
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
                    {!! $choiceField('shipping_product_id', 'shipping_product_id', 'odoo-shipping-product-id', 'shipping_products') !!}
                    @error('shipping_product_id')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
                    <p class="{{ $help }}">{{ __('odoo.field_shipping_product_id_help') }}</p>
                </div>
                <div>
                    <label for="odoo-orders-team-id" class="{{ $label }}">{{ __('odoo.field_orders_team_id') }}</label>
                    {!! $choiceField('orders_team_id', 'orders_team_id', 'odoo-orders-team-id', 'teams') !!}
                    @error('orders_team_id')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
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
                @php
                    $savedForms = (string) ($settings['lead_forms'] ?? 'all');
                    $allForms = old('lead_forms_all') !== null ? (bool) old('lead_forms_all') : $savedForms === 'all';
                    $tickedForms = old('lead_forms') !== null ? (array) old('lead_forms') : ($savedForms === 'all' ? [] : array_map('trim', explode(',', $savedForms)));
                    $formChoices = array_values(array_unique(array_merge($siteForms, array_filter($tickedForms, 'is_string'))));
                @endphp
                <fieldset class="sm:col-span-2" data-odoo-lead-forms>
                    <legend class="{{ $label }}">{{ __('odoo.field_lead_forms') }}</legend>
                    <input type="hidden" name="lead_forms_all" value="0">
                    <label class="inline-flex items-start gap-2 text-sm text-gray-200">
                        <input type="checkbox" name="lead_forms_all" value="1" class="mt-0.5 rounded border-white/20 bg-[#1a1a1a]" data-odoo-lead-forms-all @checked($allForms)>
                        <span>{{ __('odoo.field_lead_forms_all') }}</span>
                    </label>
                    <div class="mt-2 ml-6 flex flex-wrap gap-x-5 gap-y-2">
                        @foreach($formChoices as $formKey)
                            @php
                                $formLabel = \Illuminate\Support\Facades\Lang::has('admin.forms.'.$formKey) ? __('admin.forms.'.$formKey) : $formKey;
                                $known = in_array($formKey, $siteForms, true);
                            @endphp
                            <label class="inline-flex items-start gap-2 text-sm text-gray-300">
                                <input type="checkbox" name="lead_forms[]" value="{{ $formKey }}" class="mt-0.5 rounded border-white/20 bg-[#1a1a1a]" data-odoo-lead-form @checked($allForms || in_array($formKey, $tickedForms, true)) @disabled($allForms)>
                                <span>{{ $known ? $formLabel : __('odoo.field_lead_forms_missing', ['form' => $formKey]) }}</span>
                            </label>
                        @endforeach
                    </div>
                    <p class="{{ $help }}">{{ __('odoo.field_lead_forms_help') }}</p>
                    @error('lead_forms')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
                </fieldset>
                <div>
                    <label for="odoo-lead-source" class="{{ $label }}">{{ __('odoo.field_lead_source') }}</label>
                    <input type="text" id="odoo-lead-source" name="lead_source" value="{{ old('lead_source', $settings['lead_source'] ?? '') }}" class="{{ $input }}" placeholder="{{ __('odoo.field_lead_source_placeholder', ['domain' => parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'web']) }}">
                </div>
                <div>
                    <label for="odoo-leads-team-id" class="{{ $label }}">{{ __('odoo.field_leads_team_id') }}</label>
                    {!! $choiceField('leads_team_id', 'leads_team_id', 'odoo-leads-team-id', 'teams') !!}
                    @error('leads_team_id')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
                </div>
            </div>
        </fieldset>

        <button type="submit" class="{{ $primary }}">{{ __('connectors.action_save') }}</button>
    </form>
</section>

@push('scripts')
<script>
// Odoo features: the category or tag select follows «Qué productos traer» without saving first, and «Todos los
// formularios» turns the single forms off (a disabled checkbox is not sent; "all" wins anyway).
(() => {
    const form = document.querySelector('[data-odoo-features-form]');
    if (!form) return;
    const filter = form.querySelector('#odoo-product-filter');
    const showFilterChoice = () => form.querySelectorAll('[data-odoo-filter-choice]').forEach((box) => {
        box.hidden = box.dataset.odooFilterChoice !== filter.value;
    });
    filter?.addEventListener('change', showFilterChoice);
    const all = form.querySelector('[data-odoo-lead-forms-all]');
    const syncForms = () => form.querySelectorAll('[data-odoo-lead-form]').forEach((box) => {
        box.disabled = all.checked;
        if (all.checked) box.checked = true;
    });
    all?.addEventListener('change', syncForms);
})();
</script>
@endpush
