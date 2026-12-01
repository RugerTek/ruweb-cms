{{--
    "Test connection" and its last result (part of admin/connectors/odoo.blade.php): version, transport, user, the
    Odoo apps found and, per feature, whether it can work (✓) or what it lacks (an app, or read access). Failures show
    the panel text of OdooErrorReason only; Odoo's own wording stays in a collapsed technical line, already sanitized.
--}}
@php
    /** @var \App\Connectors\Odoo\OdooCapabilities|null $capabilities */
    $capabilities = $test['capabilities'];
@endphp
<section id="odoo-test" class="{{ $section }}" aria-labelledby="odoo-test-title">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 id="odoo-test-title" class="text-sm font-semibold text-white">{{ __('odoo.test_title') }}</h2>
            <p class="text-xs text-gray-500 mt-1">{{ __('odoo.test_help') }}</p>
        </div>
        <form method="POST" action="{{ route('admin.connectors.odoo.test') }}">
            @csrf
            <button type="submit" class="{{ $secondary }}" data-odoo-test @disabled($apiKeyState !== 'saved')>{{ __('odoo.action_test') }}</button>
        </form>
    </div>

    @if(! $test['tested'])
        <p class="text-sm text-gray-400 mt-4" data-odoo-test-result="never">{{ __('odoo.test_never') }}</p>
    @elseif(! $test['ok'])
        <div class="mt-4 p-3.5 bg-red-500/10 border border-red-500/20 rounded-md text-sm text-red-300" data-odoo-test-result="failed" data-odoo-reason="{{ $test['reason']?->value }}">
            <p>{{ $test['reason'] ? __($test['reason']->message()) : __('odoo.error_bad_response') }}</p>
            @if($test['detail'] !== '' && $test['reason'] !== \App\Connectors\Odoo\OdooErrorReason::Unreachable)
                <details class="mt-2 text-xs text-red-200/80">
                    <summary class="cursor-pointer">{{ __('odoo.test_detail') }}</summary>
                    <p class="mt-1 font-mono break-words">{{ $test['detail'] }}</p>
                </details>
            @endif
            @if($test['at'])
                <p class="text-xs text-red-200/70 mt-2">{{ __('odoo.test_at', ['date' => $test['at']->format('d/m/Y H:i')]) }}</p>
            @endif
            <p class="text-xs text-red-200/70" data-odoo-last-success>{{ $test['last_success_at'] ? __('odoo.last_success', ['date' => $test['last_success_at']->format('d/m/Y H:i')]) : __('odoo.last_success_never') }}</p>
        </div>
    @else
        <div class="mt-4 space-y-3" data-odoo-test-result="ok">
            <dl class="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-3">
                <div><dt class="text-xs text-gray-500">{{ __('odoo.test_version') }}</dt><dd class="text-gray-200" data-odoo-version>{{ $capabilities->server->version }}</dd></div>
                <div><dt class="text-xs text-gray-500">{{ __('odoo.test_transport') }}</dt><dd class="text-gray-200" data-odoo-transport>{{ __('odoo.transport_'.$capabilities->transport->value) }}</dd></div>
                <div><dt class="text-xs text-gray-500">{{ __('odoo.test_user') }}</dt><dd class="text-gray-200">{{ $capabilities->identity->name !== '' ? $capabilities->identity->name : $capabilities->identity->login }}</dd></div>
                @if($test['lang'])
                    <div><dt class="text-xs text-gray-500">{{ __('odoo.test_language') }}</dt><dd class="text-gray-200" data-odoo-lang>{{ $test['lang'] }}</dd></div>
                @endif
            </dl>
            @if($test['fallback'])
                <p class="text-xs text-amber-200">{{ __('odoo.test_fallback_xmlrpc') }}</p>
            @elseif($capabilities->transport === \App\Connectors\Odoo\OdooTransport::XmlRpc && $capabilities->server->hasJson2())
                <p class="text-xs text-gray-500">{{ __('odoo.test_xmlrpc_forced') }}</p>
            @endif
            <ul class="space-y-1.5 text-sm" data-odoo-features>
                @foreach($features as $feature)
                    @php
                        $missing = $capabilities->missingFor($feature);
                        $denied = in_array($feature->value, $test['denied'], true);
                        $ok = $missing === [] && ! $denied;
                    @endphp
                    <li class="flex gap-2" data-odoo-feature="{{ $feature->value }}" data-ok="{{ $ok ? '1' : '0' }}">
                        <span class="{{ $ok ? 'text-emerald-400' : 'text-red-400' }}" aria-hidden="true">{{ $ok ? '✓' : '✗' }}</span>
                        <span class="text-gray-200">
                            {{ __($feature->label()) }}
                            @if($missing !== [])
                                <span class="text-gray-400">— {{ __('odoo.test_missing_app', ['feature' => __($feature->label()), 'app' => collect($missing)->map(fn ($module) => __('odoo.module_'.$module))->join(', ')]) }}</span>
                            @elseif($denied)
                                <span class="text-gray-400">— {{ __('odoo.test_denied_'.$feature->value, ['login' => $capabilities->identity->login]) }}</span>
                            @else
                                @foreach($feature->optionalModules() as $optional)
                                    @unless($capabilities->has($optional))
                                        <span class="block text-xs text-gray-500">{{ __('odoo.test_without_'.$optional) }}</span>
                                    @endunless
                                @endforeach
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
            @foreach($test['warnings'] as $warning => $value)
                <p class="text-xs text-amber-200" data-odoo-warning="{{ $warning }}">{{ __('odoo.warning_'.$warning, ['currency' => $value, 'shop_currency' => config('cms.shop.currency', 'PYG'), 'language' => $value]) }}</p>
            @endforeach
            @if($test['at'])
                <p class="text-xs text-gray-500">{{ __('odoo.test_at', ['date' => $test['at']->format('d/m/Y H:i')]) }}</p>
            @endif
        </div>
    @endif
</section>
