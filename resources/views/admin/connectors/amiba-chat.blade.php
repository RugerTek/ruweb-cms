@extends('admin.layouts.app')

@section('title', __($connector->label()))

@section('content')
{{--
    Detail of the Amiba chatbot connector (Admin\ConnectorController::showAmibaChat()): status card, widget code form
    (the handle alone or the whole snippet pasted from Amiba), "Test" against Amiba's API, the guide to find the code
    and allow this site in Amiba, «Que el bot conozca tus productos» (switch, function URL, key fetched on demand and never
    written into the page, «Probar búsqueda», guide for the Amiba function) and Deactivate. The handle is public (it
    travels in the HTML of every page); the product search key is not.
--}}
@php
    $input = 'w-full bg-[#1a1a1a] border border-white/10 text-white text-sm rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-sky-500/50 focus:border-sky-500/50';
    $test = session('amiba_chat_test');
    $handle = (string) ($settings['handle'] ?? '');
@endphp
<div class="mb-6">
    <a href="{{ route('admin.connectors.index') }}" class="inline-flex items-center gap-1 text-xs text-gray-500 hover:text-gray-300 transition-colors">
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
        {{ __('connectors.back_to_index') }}
    </a>
    <h1 class="text-lg font-semibold text-white mt-2">{{ __($connector->label()) }}</h1>
</div>

@if($errors->any())
    <div class="mb-4 p-3.5 bg-red-500/10 border border-red-500/20 text-red-300 rounded-md text-sm" role="alert">
        @foreach($errors->all() as $error)
            <p>{{ $error }}</p>
        @endforeach
    </div>
@endif

<div class="max-w-4xl space-y-4" data-amiba-chat-detail>
    {{-- 1. Status: activate here once the widget code is saved --}}
    @include('admin.connectors._card', ['detail' => true])

    {{-- 2. Widget code --}}
    <section class="bg-[#141414] ring-1 ring-white/[0.06] rounded-xl p-5" aria-labelledby="amiba-settings-title">
        <h2 id="amiba-settings-title" class="text-sm font-semibold text-white">{{ __('amiba_chat.settings_title') }}</h2>
        <p class="text-xs text-gray-500 mt-1 mb-4">{{ __('amiba_chat.settings_help') }}</p>
        <form method="POST" action="{{ route('admin.connectors.amiba-chat.update', ['connector' => $key]) }}" class="space-y-4" autocomplete="off">
            @csrf
            @method('PUT')
            <input type="hidden" name="expected_revision" value="{{ $revision }}">
            <div>
                <label for="amiba-handle" class="block text-xs text-gray-400 mb-1">{{ __('amiba_chat.field_handle') }}</label>
                <textarea id="amiba-handle" name="handle" rows="3" spellcheck="false" class="{{ $input }} font-mono" placeholder="{{ __('amiba_chat.field_handle_placeholder') }}">{{ old('handle', $handle) }}</textarea>
                <p class="text-xs text-gray-500 mt-1">{{ __('amiba_chat.field_handle_help') }}</p>
                @error('handle')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="inline-flex items-start gap-2 text-sm text-gray-300">
                    <input type="checkbox" name="hide_on_checkout" value="1" class="mt-0.5 rounded border-white/20 bg-[#1a1a1a]" @checked(old('hide_on_checkout', $settings['hide_on_checkout'] ?? false)) data-amiba-hide-on-checkout>
                    <span>{{ __('amiba_chat.field_hide_on_checkout') }}</span>
                </label>
                <p class="text-xs text-gray-500 mt-1 ml-6">{{ $shopCheckout ? __('amiba_chat.field_hide_on_checkout_help') : __('amiba_chat.field_hide_on_checkout_no_checkout') }}</p>
            </div>
            <button type="submit" class="px-3 py-2 bg-sky-600 hover:bg-sky-700 text-white text-sm font-medium rounded-md transition-colors">{{ __('connectors.action_save') }}</button>
        </form>
        @if(\App\Connectors\AmibaChat\AmibaChatConnector::validHandle($handle))
            <div class="mt-4">
                <p class="text-xs text-gray-400 mb-1">{{ __('amiba_chat.snippet_title') }}</p>
                <pre class="text-xs text-gray-300 bg-[#1a1a1a] border border-white/10 rounded-md px-3 py-2 overflow-x-auto" data-amiba-snippet>{{ '<script src="'.$loaderUrl.'" data-amiba-widget="'.$handle.'" async></script>' }}</pre>
            </div>
        @endif
    </section>

    {{-- 3. Test against Amiba --}}
    <section class="bg-[#141414] ring-1 ring-white/[0.06] rounded-xl p-5" aria-labelledby="amiba-test-title">
        <h2 id="amiba-test-title" class="text-sm font-semibold text-white">{{ __('amiba_chat.test_title') }}</h2>
        <p class="text-xs text-gray-500 mt-1 mb-3">{{ __('amiba_chat.test_help') }}</p>
        <form method="POST" action="{{ route('admin.connectors.amiba-chat.test', ['connector' => $key]) }}">
            @csrf
            <button type="submit" class="px-3 py-2 bg-[#1a1a1a] border border-white/10 hover:border-white/20 text-gray-300 text-sm font-medium rounded-md transition-colors" data-amiba-test>
                {{ __('amiba_chat.action_test') }}
            </button>
        </form>
        @error('test')<p class="text-red-400 text-xs mt-2" role="alert">{{ $message }}</p>@enderror
        @if(is_array($test))
            <div class="mt-3 p-3 rounded-md text-sm {{ $test['ok'] ? 'bg-emerald-500/10 border border-emerald-500/20 text-emerald-300' : 'bg-yellow-500/10 border border-yellow-500/20 text-yellow-200' }}" role="status" data-amiba-test-result="{{ $test['outcome'] }}">
                <p>{{ $test['message'] }}</p>
                @if($test['outcome'] === \App\Services\AmibaChat\AmibaChatTestResult::ORIGIN_NOT_ALLOWED)
                    <p class="mt-2">{{ __('amiba_chat.test_add_this') }}</p>
                    <p class="mt-1 font-mono text-white" data-amiba-origin>{{ $test['origin'] }}</p>
                @endif
            </div>
        @endif
    </section>

    {{-- 4. Where the code comes from, and allowing this site in Amiba --}}
    <section class="bg-[#141414] ring-1 ring-white/[0.06] rounded-xl p-5" aria-labelledby="amiba-guide-title" data-amiba-guide>
        <h2 id="amiba-guide-title" class="text-sm font-semibold text-white">{{ __('amiba_chat.guide_title') }}</h2>
        <ol class="list-decimal ml-5 mt-3 text-sm text-gray-300 space-y-2">
            <li>{{ __('amiba_chat.guide_step_open') }}</li>
            <li>{{ __('amiba_chat.guide_step_copy') }}</li>
            <li>{{ __('amiba_chat.guide_step_paste') }}</li>
            <li>
                {{ __('amiba_chat.guide_step_origin') }}
                <span class="block mt-1 font-mono text-white" data-amiba-site-origin>{{ $siteOrigin }}</span>
                <span class="block mt-1 text-xs text-gray-500">{{ __('amiba_chat.guide_step_origin_help') }}</span>
            </li>
            <li>{{ __('amiba_chat.guide_step_test') }}</li>
        </ol>
        <p class="text-xs text-gray-500 mt-3">{{ __('amiba_chat.guide_where') }}</p>
    </section>

    {{-- 5. «Que el bot conozca tus productos»: the product search an Amiba function calls (AmibaProductSearch) --}}
    @php
        $productsTest = session('amiba_products_test');
        $copyButton = 'inline-flex items-center gap-1 px-2.5 py-2 bg-[#1a1a1a] border border-white/10 hover:border-white/20 text-gray-300 text-xs font-medium rounded-md transition-colors shrink-0';
        $copyable = [
            'amiba-fn-name' => ['amiba_chat.products_guide_step_name', \App\Connectors\AmibaChat\AmibaChatConnector::FUNCTION_NAME, 1],
            'amiba-fn-description' => ['amiba_chat.products_guide_step_description', __('amiba_chat.products_function_description'), 3],
            'amiba-fn-parameter' => ['amiba_chat.products_guide_step_parameter', __('amiba_chat.products_parameter_description'), 2],
        ];
    @endphp
    <section class="bg-[#141414] ring-1 ring-white/[0.06] rounded-xl p-5" aria-labelledby="amiba-products-title" data-amiba-products data-state="{{ $productsState }}">
        <h2 id="amiba-products-title" class="text-sm font-semibold text-white">{{ __('amiba_chat.products_title') }}</h2>
        <p class="text-xs text-gray-500 mt-1 mb-4">{{ __('amiba_chat.products_help') }}</p>

        @if(! $shopCatalog)
            <p class="text-sm text-amber-300" data-amiba-products-needs-catalog>{{ __('amiba_chat.products_needs_catalog') }}</p>
            <form method="POST" action="{{ route('admin.connectors.enable-catalog', ['connector' => $key]) }}" class="mt-3"
                  data-confirm="{{ __('connectors.confirm_enable_catalog', ['path' => app(\App\Support\ShopModule::class)->path()]) }}"
                  data-confirm-title="{{ __('connectors.action_enable_catalog') }}"
                  data-confirm-label="{{ __('connectors.action_enable_catalog') }}">
                @csrf
                <button type="submit" class="px-3 py-2 bg-sky-600 hover:bg-sky-700 text-white text-sm font-medium rounded-md transition-colors">{{ __('connectors.action_enable_catalog') }}</button>
            </form>
        @else
            {{-- Switch --}}
            <form method="POST" action="{{ route('admin.connectors.amiba-chat.products.update', ['connector' => $key]) }}" class="space-y-3">
                @csrf
                @method('PUT')
                <input type="hidden" name="expected_revision" value="{{ $revision }}">
                <label class="inline-flex items-start gap-2 text-sm text-gray-300">
                    <input type="checkbox" name="products_search" value="1" class="mt-0.5 rounded border-white/20 bg-[#1a1a1a]" @checked($settings['products_search'] ?? false) data-amiba-products-switch>
                    <span>{{ __('amiba_chat.field_products_search') }}</span>
                </label>
                <p class="text-xs text-gray-500 ml-6">{{ __('amiba_chat.field_products_search_help') }}</p>
                <button type="submit" class="px-3 py-2 bg-sky-600 hover:bg-sky-700 text-white text-sm font-medium rounded-md transition-colors">{{ __('connectors.action_save') }}</button>
            </form>
            <p class="mt-3 text-sm {{ $productsState === \App\Services\AmibaChat\AmibaProductSearch::ANSWERING ? 'text-emerald-300' : 'text-amber-300' }}" role="status" data-amiba-products-state>
                {{ __('amiba_chat.products_state_'.$productsState) }}
            </p>

            @if(! $record?->enabled)
                <p class="mt-3 text-sm text-amber-300" data-amiba-products-needs-active>{{ __('amiba_chat.products_needs_active') }}</p>
            @else
                {{-- URL, header and key to paste in Amiba --}}
                <div class="mt-5 space-y-4">
                    <div>
                        <label for="amiba-products-url" class="block text-xs text-gray-400 mb-1">{{ __('amiba_chat.products_url') }}</label>
                        <div class="flex gap-2">
                            <input id="amiba-products-url" type="text" readonly value="{{ $productsUrl }}" class="{{ $input }} font-mono text-xs" data-amiba-products-url>
                            <button type="button" class="{{ $copyButton }}" data-copy-target="amiba-products-url" data-copied="{{ __('connectors.copied') }}"><span data-copy-label aria-live="polite">{{ __('connectors.action_copy') }}</span></button>
                        </div>
                        <p class="text-xs text-gray-500 mt-1">{{ __('amiba_chat.products_url_help') }}</p>
                    </div>
                    <div>
                        <label for="amiba-products-header" class="block text-xs text-gray-400 mb-1">{{ __('amiba_chat.products_header') }}</label>
                        <div class="flex gap-2">
                            <input id="amiba-products-header" type="text" readonly value="{{ \App\Connectors\AmibaChat\AmibaChatConnector::KEY_HEADER }}" class="{{ $input }} font-mono text-xs">
                            <button type="button" class="{{ $copyButton }}" data-copy-target="amiba-products-header" data-copied="{{ __('connectors.copied') }}"><span data-copy-label aria-live="polite">{{ __('connectors.action_copy') }}</span></button>
                        </div>
                    </div>
                    <div data-amiba-products-key>
                        <label for="amiba-products-key" class="block text-xs text-gray-400 mb-1">{{ __('amiba_chat.products_key') }}</label>
                        <div class="flex flex-wrap gap-2">
                            <input id="amiba-products-key" type="text" readonly value="" placeholder="••••••••••••••••" autocomplete="off" class="{{ $input }} font-mono text-xs flex-1 min-w-[12rem]">
                            <button type="button" class="{{ $copyButton }}" data-amiba-key-show
                                    data-url="{{ route('admin.connectors.amiba-chat.products.key', ['connector' => $key]) }}"
                                    data-loading="{{ __('amiba_chat.products_key_loading') }}"
                                    data-failed="{{ __('amiba_chat.products_key_failed') }}">
                                <span data-amiba-key-label>{{ __('amiba_chat.products_key_show') }}</span>
                            </button>
                            <button type="button" class="{{ $copyButton }} hidden" data-amiba-key-copy data-copy-target="amiba-products-key" data-copied="{{ __('connectors.copied') }}"><span data-copy-label aria-live="polite">{{ __('connectors.action_copy') }}</span></button>
                        </div>
                        <p class="text-xs text-red-400 mt-1 empty:hidden" role="alert" data-amiba-key-error></p>
                        @if($productsKeyUnreadable)
                            <p class="text-xs text-amber-300 mt-1">{{ __('amiba_chat.products_key_unreadable') }}</p>
                        @endif
                        <p class="text-xs text-gray-500 mt-1">{{ __('amiba_chat.products_key_help') }}</p>
                        <form method="POST" action="{{ route('admin.connectors.rotate', ['connector' => $key]) }}" class="mt-2"
                              data-confirm="{{ __('amiba_chat.products_key_rotate_confirm') }}"
                              data-confirm-title="{{ __('amiba_chat.products_key_rotate') }}"
                              data-confirm-label="{{ __('amiba_chat.products_key_rotate') }}"
                              data-confirm-tone="danger">
                            @csrf
                            <button type="submit" class="px-3 py-2 border border-white/10 hover:border-white/20 text-gray-300 text-xs font-medium rounded-md transition-colors" data-amiba-key-rotate>{{ __('amiba_chat.products_key_rotate') }}</button>
                        </form>
                    </div>
                </div>

                {{-- «Probar búsqueda» --}}
                <div class="mt-5 pt-4 border-t border-white/[0.06]">
                    <h3 class="text-sm font-medium text-white">{{ __('amiba_chat.products_test_title') }}</h3>
                    <p class="text-xs text-gray-500 mt-1 mb-2">{{ __('amiba_chat.products_test_help') }}</p>
                    <form method="POST" action="{{ route('admin.connectors.amiba-chat.products.test', ['connector' => $key]) }}" class="flex flex-wrap gap-2">
                        @csrf
                        <label for="amiba-products-query" class="sr-only">{{ __('amiba_chat.products_test_field') }}</label>
                        <input id="amiba-products-query" name="query" type="text" maxlength="200" value="{{ old('query') }}" placeholder="{{ __('amiba_chat.products_test_placeholder') }}" class="{{ $input }} flex-1 min-w-[12rem]">
                        <button type="submit" class="px-3 py-2 bg-[#1a1a1a] border border-white/10 hover:border-white/20 text-gray-300 text-sm font-medium rounded-md transition-colors" data-amiba-products-test>{{ __('amiba_chat.products_test_title') }}</button>
                    </form>
                    @if(is_array($productsTest))
                        <div class="mt-3 p-3 rounded-md text-sm {{ $productsTest['ok'] && $productsTest['count'] > 0 ? 'bg-emerald-500/10 border border-emerald-500/20 text-emerald-300' : 'bg-yellow-500/10 border border-yellow-500/20 text-yellow-200' }}" role="status" data-amiba-products-test-result="{{ $productsTest['status'] }}">
                            {{ $productsTest['message'] }}
                        </div>
                    @endif
                </div>
            @endif

            {{-- Guide: the function in Amiba, step by step, with the texts ready to copy --}}
            <div class="mt-5 pt-4 border-t border-white/[0.06]" data-amiba-products-guide>
                <h3 class="text-sm font-medium text-white">{{ __('amiba_chat.products_guide_title') }}</h3>
                <ol class="list-decimal ml-5 mt-3 text-sm text-gray-300 space-y-3">
                    <li>{{ __('amiba_chat.products_guide_step_open') }}</li>
                    @foreach($copyable as $id => [$step, $text, $rows])
                        <li>
                            {{ __($step) }}
                            <span class="mt-1 flex gap-2">
                                <textarea id="{{ $id }}" readonly rows="{{ $rows }}" class="{{ $input }} text-xs">{{ $text }}</textarea>
                                <button type="button" class="{{ $copyButton }} self-start" data-copy-target="{{ $id }}" data-copied="{{ __('connectors.copied') }}"><span data-copy-label aria-live="polite">{{ __('connectors.action_copy') }}</span></button>
                            </span>
                        </li>
                    @endforeach
                    <li>{{ __('amiba_chat.products_guide_step_trigger') }}</li>
                    <li>{{ __('amiba_chat.products_guide_step_header') }}</li>
                    <li>{{ __('amiba_chat.products_guide_step_install') }}</li>
                    <li>
                        {{ __('amiba_chat.products_guide_step_instructions') }}
                        <span class="mt-1 flex gap-2">
                            <textarea id="amiba-fn-instructions" readonly rows="4" class="{{ $input }} text-xs">{{ __('amiba_chat.products_instructions') }}</textarea>
                            <button type="button" class="{{ $copyButton }} self-start" data-copy-target="amiba-fn-instructions" data-copied="{{ __('connectors.copied') }}"><span data-copy-label aria-live="polite">{{ __('connectors.action_copy') }}</span></button>
                        </span>
                    </li>
                    <li>{{ __('amiba_chat.products_guide_step_test') }}</li>
                </ol>
                <p class="text-xs text-gray-500 mt-3">{{ __('amiba_chat.products_guide_labels') }}</p>
            </div>
        @endif
    </section>

    {{-- 6. Deactivate --}}
    @if($record?->enabled)
        <section class="bg-[#141414] ring-1 ring-white/[0.06] rounded-xl p-5">
            <form method="POST" action="{{ route('admin.connectors.deactivate', ['connector' => $key]) }}"
                  data-confirm="{{ __('amiba_chat.confirm_deactivate') }}"
                  data-confirm-title="{{ __('connectors.action_deactivate') }}"
                  data-confirm-label="{{ __('connectors.action_deactivate') }}"
                  data-confirm-tone="danger">
                @csrf
                <button type="submit" class="px-3 py-2 border border-red-500/30 text-red-300 hover:bg-red-500/10 text-sm font-medium rounded-md transition-colors">
                    {{ __('connectors.action_deactivate') }}
                </button>
            </form>
            <p class="text-xs text-gray-500 mt-2">{{ __('amiba_chat.confirm_deactivate') }}</p>
        </section>
    @endif
</div>
@endsection

@push('scripts')
<script>
// "Copy" buttons: clipboard API, with a selection fallback for plain http sites.
document.querySelectorAll('[data-amiba-chat-detail] [data-copy-target]').forEach((button) => {
    const label = button.querySelector('[data-copy-label]');
    const original = label.textContent;
    button.addEventListener('click', async () => {
        const field = document.getElementById(button.dataset.copyTarget);
        let copied = false;
        try {
            await navigator.clipboard.writeText(field.value);
            copied = true;
        } catch (error) {
            field.select();
            copied = document.execCommand('copy');
        }
        if (copied) {
            label.textContent = button.dataset.copied;
            button.classList.add('text-emerald-400');
            setTimeout(() => {
                label.textContent = original;
                button.classList.remove('text-emerald-400');
            }, 2000);
        }
    });
});

// «Mostrar clave»: the key is asked for on click (POST, JSON, no-store) and never written into the page HTML.
document.querySelectorAll('[data-amiba-key-show]').forEach((button) => {
    const box = button.closest('[data-amiba-products-key]');
    const field = box.querySelector('input');
    const copy = box.querySelector('[data-amiba-key-copy]');
    const error = box.querySelector('[data-amiba-key-error]');
    const label = button.querySelector('[data-amiba-key-label]');
    const original = label.textContent;
    button.addEventListener('click', async () => {
        button.disabled = true;
        label.textContent = button.dataset.loading;
        error.textContent = '';
        try {
            const response = await fetch(button.dataset.url, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    Accept: 'application/json',
                },
                credentials: 'same-origin',
                cache: 'no-store',
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok || !data.key) {
                error.textContent = data.message || button.dataset.failed;
                return;
            }
            field.value = data.key;
            copy.classList.remove('hidden');
            button.classList.add('hidden');
        } catch (e) {
            error.textContent = button.dataset.failed;
        } finally {
            button.disabled = false;
            label.textContent = original;
        }
    });
});
</script>
@endpush
