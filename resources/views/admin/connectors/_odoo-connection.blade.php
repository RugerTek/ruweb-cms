{{--
    Odoo connection form (part of admin/connectors/odoo.blade.php): URL, database, login, API key (write only: the
    field is always empty and typing replaces the saved key), key expiry date, transport (advanced) and the guide to
    create a key in Odoo. "Save and test" saves and runs "Test connection" in one go. While records are paired with
    Odoo ids, a choice for another address or database: pair again (forget the ids) or keep the links.
--}}
<section id="odoo-connection" class="{{ $section }}" aria-labelledby="odoo-connection-title">
    <h2 id="odoo-connection-title" class="text-sm font-semibold text-white">{{ __('odoo.connection_title') }}</h2>
    <p class="text-xs text-gray-500 mt-1 mb-4">{{ __('odoo.connection_help') }}</p>
    <form method="POST" action="{{ route('admin.connectors.odoo.connection') }}" class="space-y-4" autocomplete="off" data-odoo-connection-form>
        @csrf
        @method('PUT')
        <input type="hidden" name="expected_revision" value="{{ $revision }}">
        <div>
            <label for="odoo-url" class="block text-xs text-gray-400 mb-1">{{ __('odoo.field_url') }}</label>
            <input type="url" id="odoo-url" name="url" value="{{ old('url', $settings['url'] ?? '') }}" class="{{ $input }} font-mono" placeholder="https://miempresa.odoo.com" spellcheck="false">
            <p class="text-xs text-gray-500 mt-1">{{ __('odoo.field_url_help') }}</p>
            @error('url')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="odoo-database" class="block text-xs text-gray-400 mb-1">{{ __('odoo.field_database') }}</label>
                <input type="text" id="odoo-database" name="database" value="{{ old('database', $settings['database'] ?? '') }}" class="{{ $input }} font-mono" placeholder="miempresa-main-1234567" spellcheck="false">
                <p class="text-xs text-gray-500 mt-1">{{ __('odoo.field_database_help') }}</p>
                @error('database')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="odoo-login" class="block text-xs text-gray-400 mb-1">{{ __('odoo.field_login') }}</label>
                <input type="text" id="odoo-login" name="login" value="{{ old('login', $settings['login'] ?? '') }}" class="{{ $input }}" placeholder="web@miempresa.com" spellcheck="false">
                <p class="text-xs text-gray-500 mt-1">{{ __('odoo.field_login_help') }}</p>
                @error('login')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
            </div>
        </div>
        <div>
            <label for="odoo-api-key" class="block text-xs text-gray-400 mb-1">{{ __('odoo.field_api_key') }}</label>
            @if($apiKeyState === 'saved')
                <p class="text-sm text-emerald-400 mb-2" data-odoo-key-status="saved">{{ __('odoo.api_key_saved') }}</p>
            @elseif($apiKeyState === 'unusable')
                <p class="text-sm text-yellow-300/90 mb-2" data-odoo-key-status="unusable">{{ __('odoo.api_key_unusable') }}</p>
            @else
                <p class="text-sm text-gray-400 mb-2" data-odoo-key-status="missing">{{ __('odoo.api_key_missing') }}</p>
            @endif
            <input type="password" id="odoo-api-key" name="api_key" value="" class="{{ $input }} font-mono" autocomplete="new-password"
                   placeholder="{{ $apiKeyState === 'saved' ? __('odoo.api_key_placeholder_replace') : __('odoo.api_key_placeholder') }}">
            @error('api_key')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
            @if($apiKeyState !== 'missing')
                <label class="mt-2 inline-flex items-center gap-2 text-xs text-gray-400">
                    <input type="checkbox" name="forget_api_key" value="1" class="rounded border-white/20 bg-[#1a1a1a]">
                    {{ __('odoo.api_key_forget') }}
                </label>
            @endif
            <details class="mt-2 text-xs text-gray-400">
                <summary class="cursor-pointer text-sky-400 hover:text-sky-300">{{ __('odoo.guide_title') }}</summary>
                <ol class="list-decimal ml-5 mt-2 space-y-1">
                    <li>{{ __('odoo.guide_step_user') }}</li>
                    <li>{{ __('odoo.guide_step_preferences') }}</li>
                    <li>{{ __('odoo.guide_step_new_key') }}</li>
                    <li>{{ __('odoo.guide_step_paste') }}</li>
                </ol>
                <p class="mt-2">{{ __('odoo.guide_plan') }}</p>
            </details>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="odoo-expires" class="block text-xs text-gray-400 mb-1">{{ __('odoo.field_api_key_expires_on') }}</label>
                <input type="date" id="odoo-expires" name="api_key_expires_on" value="{{ old('api_key_expires_on', $settings['api_key_expires_on'] ?? '') }}" class="{{ $input }}">
                <p class="text-xs text-gray-500 mt-1">{{ __('odoo.field_api_key_expires_on_help') }}</p>
                @error('api_key_expires_on')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="odoo-transport" class="block text-xs text-gray-400 mb-1">{{ __('odoo.field_transport') }}</label>
                <select id="odoo-transport" name="transport" class="{{ $input }}">
                    @foreach($transports as $transport)
                        <option value="{{ $transport }}" @selected(old('transport', $settings['transport'] ?? 'auto') === $transport)>{{ __('odoo.transport_'.$transport) }}</option>
                    @endforeach
                </select>
                <p class="text-xs text-gray-500 mt-1">{{ __('odoo.field_transport_help') }}</p>
                @error('transport')<p class="text-red-400 text-xs mt-1" role="alert">{{ $message }}</p>@enderror
            </div>
        </div>
        @if($rematch['paired'])
            <fieldset class="rounded-md border border-amber-500/20 bg-amber-500/5 p-3 space-y-2" data-odoo-rematch-choice>
                <legend class="px-1 text-xs font-medium text-amber-200">{{ __('odoo.rematch_choice_legend') }}</legend>
                <p class="text-xs text-gray-400">{{ __('odoo.rematch_choice_help') }}</p>
                <label class="flex items-start gap-2 text-sm text-gray-300">
                    <input type="radio" name="rematch" value="rematch" class="mt-1 border-white/20 bg-[#1a1a1a]" @checked(old('rematch') === 'rematch')>
                    <span>{{ __('odoo.rematch_choice_rematch') }}</span>
                </label>
                <label class="flex items-start gap-2 text-sm text-gray-300">
                    <input type="radio" name="rematch" value="keep" class="mt-1 border-white/20 bg-[#1a1a1a]" @checked(old('rematch') === 'keep')>
                    <span>{{ __('odoo.rematch_choice_keep') }}</span>
                </label>
                @error('rematch')<p class="text-red-400 text-xs" role="alert">{{ $message }}</p>@enderror
            </fieldset>
        @endif
        <div class="flex flex-wrap gap-2">
            <button type="submit" class="{{ $primary }}">{{ __('connectors.action_save') }}</button>
            <button type="submit" name="then_test" value="1" class="{{ $secondary }}">{{ __('odoo.action_save_and_test') }}</button>
        </div>
    </form>
</section>
