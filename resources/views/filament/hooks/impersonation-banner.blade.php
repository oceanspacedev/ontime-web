{{--
    Shown on every panel page while a Superadmin is signed in as another account (see ImpersonationService).
--}}
@php
    $impersonation = app(\App\Services\ImpersonationService::class);
    $impersonator = $impersonation->isImpersonating() ? $impersonation->impersonator() : null;
@endphp

@if ($impersonator)
    <div class="sticky top-0 z-50 flex flex-wrap items-center justify-center gap-3 bg-warning-500 px-4 py-2 text-sm text-gray-950">
        <span>
            Anda ({{ $impersonator->name }}) sedang login sebagai
            <strong>{{ auth()->user()?->name }}</strong>
            ({{ auth()->user()?->email }}).
        </span>
        <form method="POST" action="{{ route('impersonate.leave') }}">
            @csrf
            <x-filament::button type="submit" color="gray" size="xs" icon="heroicon-o-arrow-uturn-left">
                Kembali ke akun saya
            </x-filament::button>
        </form>
    </div>
@endif
