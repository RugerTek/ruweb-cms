@extends('admin.layouts.app')

@section('title', __($connector->label()))

@section('content')
{{--
    Detail of the Odoo connector (Admin\OdooConnectorController::show(), plans: diseno-odoo.md §7), in this order:
    status card, connection (the API key only as "saved", never printed), "Test connection" and its result, the three
    features with their options, the state of the sync runs and the outbox, and Deactivate. Nothing here prints the API
    key, a URL with credentials or a raw Odoo answer.
--}}
@php
    $input = 'w-full bg-[#1a1a1a] border border-white/10 text-white text-sm rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-sky-500/50 focus:border-sky-500/50';
    $section = 'bg-[#141414] ring-1 ring-white/[0.06] rounded-xl p-5';
    $primary = 'px-3 py-2 bg-sky-600 hover:bg-sky-700 text-white text-sm font-medium rounded-md transition-colors';
    $secondary = 'px-3 py-2 bg-[#1a1a1a] border border-white/10 hover:border-white/20 text-gray-300 text-sm font-medium rounded-md transition-colors';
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

<div class="max-w-4xl space-y-4" data-odoo-detail>
    {{-- 1. Status: activate here once the connection is saved --}}
    @include('admin.connectors._card', ['detail' => true])

    @if($expiresInDays !== null && $expiresInDays <= \App\Services\Connectors\Odoo\OdooConnectionOperations::EXPIRY_WARNING_DAYS)
        <div class="p-3.5 rounded-md text-sm {{ $expiresInDays < 0 ? 'bg-red-500/10 border border-red-500/20 text-red-300' : 'bg-amber-500/10 border border-amber-500/20 text-amber-200' }}" role="status" data-odoo-key-expiry>
            {{ $expiresInDays < 0 ? __('odoo.key_expired') : trans_choice('odoo.key_expires_soon', $expiresInDays, ['count' => $expiresInDays]) }}
        </div>
    @endif

    {{-- 2. Connection --}}
    @include('admin.connectors._odoo-connection')

    {{-- 3. Test connection and what it found --}}
    @include('admin.connectors._odoo-test')

    {{-- 4. Features --}}
    @include('admin.connectors._odoo-features')

    {{-- 5. State of the sync runs and the outbox --}}
    @include('admin.connectors._odoo-state')

    {{-- 6. Deactivate --}}
    @if($record?->enabled)
        <section class="{{ $section }}">
            <form method="POST" action="{{ route('admin.connectors.deactivate', ['connector' => $key]) }}"
                  data-confirm="{{ __('odoo.confirm_deactivate') }}"
                  data-confirm-title="{{ __('connectors.action_deactivate') }}"
                  data-confirm-label="{{ __('connectors.action_deactivate') }}"
                  data-confirm-tone="danger">
                @csrf
                <button type="submit" class="px-3 py-2 border border-red-500/30 text-red-300 hover:bg-red-500/10 text-sm font-medium rounded-md transition-colors">
                    {{ __('connectors.action_deactivate') }}
                </button>
            </form>
            <p class="text-xs text-gray-500 mt-2">{{ __('odoo.confirm_deactivate') }}</p>
        </section>
    @endif
</div>
@endsection
