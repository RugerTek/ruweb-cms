{{--
    Odoo outbox state of one order (plans: diseno-odoo.md §4.2), included in admin/orders/show. Shown only once the
    order is in the queue (App\Services\Odoo\Outbox\OdooOutbox): sent (with its Odoo number and a link; sent to a previous
    Odoo database after «Volver a emparejar»: its number and no link, the id belongs to that database), waiting (with
    the next attempt and, for administrators, "Retry now" when Odoo is back), or failed (with the sanitized reason and
    "Retry" for administrators). Both buttons are OdooConnectionOperations::retryOrder(), like MCP `odoo_retry`. Never shows credentials
    nor raw answers from Odoo: only the stored, cut error text.
--}}
@php
    $odooOutbox = app(\App\Services\Odoo\Outbox\OdooOutbox::class);
    $odooEntry = $odooOutbox->forOrder($order);
@endphp
@if($odooEntry)
    @php
        $odooBadge = [
            'pending' => 'bg-yellow-500/10 text-yellow-400',
            'sending' => 'bg-yellow-500/10 text-yellow-400',
            'sent' => 'bg-emerald-500/10 text-emerald-400',
            'failed' => 'bg-red-500/10 text-red-400',
        ];
        $odooSettings = $odooOutbox->settings();
        $odooUrl = rtrim((string) ($odooSettings['url'] ?? ''), '/');
        $odooLink = $odooEntry->odoo_id && preg_match('#^https?://#i', $odooUrl) === 1
            ? $odooUrl.'/web#id='.$odooEntry->odoo_id.'&model='.urlencode((string) $odooEntry->odoo_model).'&view_type=form'
            : null;
        $odooReason = $odooEntry->error_reason ? 'odoo_outbox.error_'.$odooEntry->error_reason : null;
    @endphp
    <section class="bg-[#141414] ring-1 ring-white/[0.06] rounded-xl p-5" data-odoo-status="{{ $odooEntry->status }}">
        <h2 class="text-sm font-semibold text-white mb-4 flex items-center gap-2">
            {{ __('odoo_outbox.heading') }}
            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium {{ $odooBadge[$odooEntry->status] ?? '' }}">{{ __('odoo_outbox.status_'.$odooEntry->status) }}</span>
        </h2>
        <div class="space-y-2 text-sm">
            @if($odooEntry->status === \App\Models\OdooOutboxEntry::STATUS_SENT)
                @if($odooEntry->warning === \App\Services\Odoo\Outbox\OdooOutbox::WARNING_PREVIOUS_DATABASE)
                    <p class="text-gray-300" data-odoo-previous-database>{{ __('odoo_outbox.warning_previous_database', ['name' => $odooEntry->odoo_name ?: '—']) }}</p>
                @elseif($odooEntry->odoo_name)
                    <p class="text-gray-200">{{ __('odoo_outbox.sent_as', ['name' => $odooEntry->odoo_name]) }}</p>
                @endif
                @if($odooEntry->sent_at)
                    <p class="text-xs text-gray-500">{{ __('odoo_outbox.sent_at', ['date' => $odooEntry->sent_at->format('d/m/Y H:i')]) }}</p>
                @endif
                @if($odooEntry->warning !== \App\Services\Odoo\Outbox\OdooOutbox::WARNING_PREVIOUS_DATABASE)
                    <p class="text-xs text-gray-500">{{ __(($odooSettings['confirm_orders'] ?? false) ? 'odoo_outbox.confirmed_help' : 'odoo_outbox.quotation_help') }}</p>
                @endif
                @if($odooEntry->warning === \App\Services\Odoo\Outbox\OdooOutbox::WARNING_TOTAL_MISMATCH)
                    <p class="text-xs text-orange-300" data-odoo-warning>{{ __('odoo_outbox.warning_total_mismatch') }}</p>
                @endif
                @if($odooLink)
                    <a href="{{ $odooLink }}" target="_blank" rel="noopener noreferrer" class="inline-flex text-sm text-sky-400 hover:text-sky-300">{{ __('odoo_outbox.open_in_odoo') }}</a>
                @endif
            @else
                @if($odooReason)
                    <p class="{{ $odooEntry->status === \App\Models\OdooOutboxEntry::STATUS_FAILED ? 'text-red-300' : 'text-gray-300' }}" data-odoo-error="{{ $odooEntry->error_reason }}">
                        {{ \Illuminate\Support\Facades\Lang::has($odooReason) ? __($odooReason, ['detail' => (string) $odooEntry->error_detail]) : $odooEntry->error_reason }}
                    </p>
                    @if($odooEntry->error_detail && $odooEntry->error_reason !== \App\Services\Odoo\Outbox\OdooOutbox::ERROR_UNLINKED_PRODUCT)
                        <p class="text-xs text-gray-500 break-words">{{ __('odoo_outbox.error_detail', ['detail' => $odooEntry->error_detail]) }}</p>
                    @endif
                @endif
                @if($odooEntry->status !== \App\Models\OdooOutboxEntry::STATUS_FAILED)
                    <p class="text-xs text-gray-500">
                        {{ $odooEntry->next_attempt_at && $odooEntry->next_attempt_at->isFuture()
                            ? __('odoo_outbox.next_attempt', ['time' => $odooEntry->next_attempt_at->format('d/m/Y H:i')])
                            : __('odoo_outbox.next_attempt_soon') }}
                    </p>
                @endif
                @if($odooEntry->attempts > 0)
                    <p class="text-xs text-gray-600">{{ __('odoo_outbox.attempts', ['count' => $odooEntry->attempts]) }}</p>
                @endif
                @php($odooWaiting = \App\Services\Odoo\Outbox\OdooOutbox::waiting($odooEntry))
                @if(($odooEntry->status === \App\Models\OdooOutboxEntry::STATUS_FAILED || $odooWaiting) && auth()->user()?->isAdmin() && \Illuminate\Support\Facades\Route::has('admin.orders.odoo-retry'))
                    <form method="POST" action="{{ route('admin.orders.odoo-retry', $order) }}" class="pt-1" data-odoo-retry="{{ $odooWaiting ? 'now' : 'failed' }}">
                        @csrf
                        <button type="submit" class="w-full inline-flex justify-center items-center px-3 py-2 bg-gray-800 border border-white/10 text-gray-300 text-sm rounded-md hover:bg-gray-700 transition-colors">{{ __($odooWaiting ? 'odoo_outbox.retry_now' : 'odoo_outbox.retry') }}</button>
                        <p class="mt-1 text-xs text-gray-600">{{ __($odooWaiting ? 'odoo_outbox.retry_now_help' : 'odoo_outbox.retry_help') }}</p>
                    </form>
                @endif
            @endif
        </div>
    </section>
@endif
