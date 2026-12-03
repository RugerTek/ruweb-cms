{{--
    «Copiar enlace del pedido»: the order page link of the confirmation email, for WhatsApp when the email did not go
    out. The URL is fetched on click (POST admin.orders.link, App\Http\Controllers\Admin\OrderLinkController) and never
    written into this page. The button is always shown; when the link cannot be rebuilt it says why.
--}}
@can('resend', $order)
    @php($linkAvailable = $order->plainAccessToken() !== null)
    <section class="{{ $card }}" data-order-link>
        <h2 class="{{ $heading }}">{{ __('order_link.title') }}</h2>
        <button type="button"
                class="{{ $secondaryButton }} disabled:opacity-50 disabled:cursor-not-allowed"
                data-order-link-copy
                data-url="{{ route('admin.orders.link', $order) }}"
                data-copying="{{ __('order_link.copying') }}"
                data-copied="{{ __('order_link.copied') }}"
                data-manual="{{ __('order_link.manual') }}"
                data-failed="{{ __('order_link.failed') }}"
                aria-label="{{ __('order_link.copy_aria', ['number' => $order->number]) }}"
                aria-describedby="order-link-help"
                @disabled(! $linkAvailable)>
            <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
            <span data-order-link-label>{{ __('order_link.copy') }}</span>
        </button>
        <p id="order-link-help" class="mt-2 text-xs text-gray-500">
            @if($linkAvailable)
                {{ __('order_link.help') }}
            @else
                <span class="text-orange-300">{{ __('order_link.unavailable') }}</span>
            @endif
        </p>
        <p class="mt-2 text-xs text-emerald-400 empty:hidden" role="status" aria-live="polite" data-order-link-status></p>
        <div class="mt-2 hidden" data-order-link-manual>
            <label for="order-link-field" class="sr-only">{{ __('order_link.field') }}</label>
            <input id="order-link-field" type="text" readonly
                   class="w-full bg-[#1a1a1a] border border-white/10 text-gray-200 text-xs font-mono rounded-md px-2 py-1.5 focus:outline-none focus:ring-2 focus:ring-sky-500/50">
        </div>
    </section>

    @push('scripts')
    <script>
    // «Copiar enlace del pedido»: ask the panel for the link, then the clipboard API; when the browser refuses (plain
    // http, Safari after the request), show the link selected so the user copies it by hand.
    document.querySelectorAll('[data-order-link-copy]').forEach((button) => {
        const section = button.closest('[data-order-link]');
        const status = section.querySelector('[data-order-link-status]');
        const manual = section.querySelector('[data-order-link-manual]');
        const field = manual.querySelector('input');
        const label = button.querySelector('[data-order-link-label]');
        const original = label.textContent;
        const say = (text, ok) => {
            status.textContent = text;
            status.classList.toggle('text-emerald-400', ok);
            status.classList.toggle('text-red-400', !ok);
        };
        button.addEventListener('click', async () => {
            button.disabled = true;
            label.textContent = button.dataset.copying;
            say('', true);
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
                if (!response.ok || !data.url) {
                    say(data.message || button.dataset.failed, false);
                    return;
                }
                try {
                    await navigator.clipboard.writeText(data.url);
                    manual.classList.add('hidden');
                    field.value = '';
                    say(button.dataset.copied, true);
                } catch (error) {
                    field.value = data.url;
                    manual.classList.remove('hidden');
                    field.focus();
                    field.select();
                    say(button.dataset.manual, false);
                }
            } catch (error) {
                say(button.dataset.failed, false);
            } finally {
                button.disabled = false;
                label.textContent = original;
            }
        });
    });
    </script>
    @endpush
@endcan
