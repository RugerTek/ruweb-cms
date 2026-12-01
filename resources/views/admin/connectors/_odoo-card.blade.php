{{--
    Status lines of the Odoo card (included by _card.blade.php in the Connectors grid; the detail shows the same in its own sections), from
    OdooStatus::summary(): the Odoo it is connected to, the API key about to expire (or expired) by the date the admin
    noted, the catalog after cms.odoo.failing_runs_before_alert failed runs in a row, and sends to Odoo that failed.
    The panel never depends on an email for these warnings: they are here. When the last "Test connection" failed, the
    reason and the last successful test, also at the top of the detail ($detail = true shows only that: the detail
    has its own sections for the rest).
--}}
@php($odoo = app(\App\Services\Connectors\Odoo\OdooStatus::class)->summary())
@if($odoo['test']['status'] === 'failed')
    <p class="text-red-300" data-odoo-card="test_failed" data-odoo-reason="{{ $odoo['test']['reason'] }}">{{ __('odoo.card_test_failed', ['reason' => $odoo['test']['message']]) }}</p>
    <p class="text-xs text-gray-400" data-odoo-card="last_success">{{ $odoo['test']['last_success_at'] ? __('odoo.last_success', ['date' => \Illuminate\Support\Carbon::parse($odoo['test']['last_success_at'])->format('d/m/Y H:i')]) : __('odoo.last_success_never') }}</p>
@endif
@unless($detail ?? false)
@if($odoo['enabled'] && $odoo['connected'])
    <p class="text-emerald-300" data-odoo-card="connected">{{ __('odoo.card_connected', ['version' => $odoo['version']]) }}</p>
@endif
@if($odoo['api_key_saved'] && $odoo['api_key_warning'] !== null)
    <p class="{{ $odoo['api_key_warning'] === 'expired' ? 'text-red-300' : 'text-amber-300' }}" data-odoo-card="key_{{ $odoo['api_key_warning'] }}">
        {{ $odoo['api_key_warning'] === 'expired' ? __('odoo.key_expired') : trans_choice('odoo.key_expires_soon', $odoo['api_key_days_left'], ['count' => $odoo['api_key_days_left']]) }}
    </p>
@endif
@if($odoo['enabled'] && $odoo['features']['catalog']['enabled'] && $odoo['catalog']['failing'])
    <p class="text-red-300" data-odoo-card="catalog_failing">{{ trans_choice('odoo.card_catalog_failing', $odoo['catalog']['consecutive_failures'], ['count' => $odoo['catalog']['consecutive_failures']]) }}</p>
@endif
@if($odoo['queue']['failed'] > 0)
    <p class="text-red-300" data-odoo-card="queue_failed">{{ trans_choice('odoo.card_queue_failed', $odoo['queue']['failed'], ['count' => $odoo['queue']['failed']]) }}</p>
@endif
@endunless
