{{--
    State of the Odoo runs (part of admin/connectors/odoo.blade.php), from $odooStatus = OdooStatus::summary(): the last
    catalog run (status, "Importing N of M", counts, error texts, the alert after cms.odoo.failing_runs_before_alert
    failed runs in a row), "Sync now" / "Sync everything", and the outbox of orders and leads (OdooOutbox::counts())
    with "Retry failed". Writes nothing itself.
--}}
<section id="odoo-state" class="{{ $section }}" aria-labelledby="odoo-state-title">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 id="odoo-state-title" class="text-sm font-semibold text-white">{{ __('odoo.state_title') }}</h2>
            <p class="text-xs text-gray-500 mt-1">{{ __('odoo.state_help') }}</p>
        </div>
        @if($settings['catalog_enabled'] ?? false)
            <div class="flex flex-wrap gap-2">
                <form method="POST" action="{{ route('admin.connectors.odoo.sync') }}">
                    @csrf
                    <button type="submit" class="{{ $secondary }}" data-odoo-sync>{{ __('odoo.action_sync_now') }}</button>
                </form>
                <form method="POST" action="{{ route('admin.connectors.odoo.sync') }}">
                    @csrf
                    <input type="hidden" name="full" value="1">
                    <button type="submit" class="{{ $secondary }}" data-odoo-sync-full>{{ __('odoo.action_sync_full') }}</button>
                </form>
            </div>
        @endif
    </div>

    @php
        $catalog = $odooStatus['catalog'];
        $queue = $odooStatus['queue'];
    @endphp
    <div class="mt-4 space-y-2 text-sm" data-odoo-catalog="{{ $catalog['status'] ?? 'never' }}">
        <h3 class="text-xs font-medium uppercase tracking-wide text-gray-500">{{ __('odoo.state_catalog') }}</h3>
        @if($catalog['failing'])
            <p class="p-3 rounded-md bg-red-500/10 border border-red-500/20 text-red-300" role="status" data-odoo-catalog-failing>
                {{ trans_choice('odoo.catalog_failing', $catalog['consecutive_failures'], ['count' => $catalog['consecutive_failures']]) }}
            </p>
        @endif
        @if($catalog['status'] === null)
            <p class="text-gray-400">{{ __('odoo.state_never') }}</p>
        @else
            <p class="text-gray-200">
                {{ __('odoo_sync.status_'.$catalog['status']) }}
                @if($catalog['last_run_at'])
                    <span class="text-gray-500">· {{ __('odoo.state_last_run', ['date' => \Illuminate\Support\Carbon::parse($catalog['last_run_at'])->format('d/m/Y H:i')]) }}</span>
                @endif
            </p>
        @endif
        @if($catalog['progress'])
            <p class="text-sky-300" data-odoo-progress>{{ __('odoo_sync.progress', ['done' => $catalog['progress']['done'], 'total' => $catalog['progress']['total']]) }}</p>
        @endif
        @if($catalog['requested'])
            <p class="text-xs text-sky-300">{{ __('odoo.state_requested') }}</p>
        @endif
        @if(array_filter($catalog['counts']) !== [])
            <p class="text-xs text-gray-400" data-odoo-counts>
                @foreach(array_filter($catalog['counts']) as $name => $count)
                    <span class="inline-block mr-2">{{ \Illuminate\Support\Facades\Lang::has('odoo_sync.count_'.$name) ? __('odoo_sync.count_'.$name) : $name }}: {{ $count }}</span>
                @endforeach
            </p>
        @endif
        @if($catalog['errors'] !== [])
            <ul class="space-y-1 text-xs text-red-300" data-odoo-errors>
                @foreach(array_slice($catalog['errors'], 0, 5) as $message)
                    <li>{{ $message }}</li>
                @endforeach
                @if(count($catalog['errors']) > 5)
                    <li>…</li>
                @endif
            </ul>
        @endif
    </div>

    <div class="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-white/[0.06] pt-4" data-odoo-outbox>
        <p class="text-sm text-gray-300">
            <span class="block text-xs font-medium uppercase tracking-wide text-gray-500 mb-1">{{ __('odoo.outbox_title') }}</span>
            {{ trans_choice('odoo.outbox_pending', $queue['pending'], ['count' => $queue['pending']]) }} ·
            <span class="{{ $queue['failed'] > 0 ? 'text-red-300' : '' }}">{{ trans_choice('odoo.outbox_failed', $queue['failed'], ['count' => $queue['failed']]) }}</span>
        </p>
        @if($queue['failed'] > 0)
            <form method="POST" action="{{ route('admin.connectors.odoo.retry') }}">
                @csrf
                <button type="submit" class="{{ $secondary }}" data-odoo-retry>{{ __('odoo.action_retry_failed') }}</button>
            </form>
        @endif
    </div>
</section>
