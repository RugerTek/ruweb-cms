@extends('admin.layouts.guest')

@section('title', __('support.blocked_title'))

@section('content')
<div class="text-center" data-support-blocked>
    <p class="text-xs font-medium text-amber-400 uppercase tracking-widest mb-4">{{ __('support.brand') }}</p>
    <h1 class="text-xl font-semibold text-white">{{ __('support.blocked_title') }}</h1>
    <p class="text-sm text-gray-500 mt-2">{{ __('support.credentials_blocked') }}</p>
    <a href="{{ route('admin.dashboard') }}" class="inline-block mt-6 px-4 py-2 bg-[#1a1a1a] ring-1 ring-white/10 text-gray-400 hover:text-white rounded-md text-sm transition-colors">{{ __('support.blocked_back') }}</a>
</div>
@endsection
