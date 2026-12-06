@php
    use Filament\Facades\Filament;
    use STS\FilamentImpersonate\Facades\Impersonation;

    $panelGuard = Filament::getAuthGuard();
    $show = Impersonation::isImpersonating()
        && $panelGuard
        && Impersonation::getImpersonatorGuardUsingName() === $panelGuard;

    $target = $show ? Filament::auth()->user() : null;
    $impersonator = $show ? Impersonation::getImpersonator() : null;
@endphp

@if ($show)
    {{-- Bagian dari alur halaman (panels::content.before): tanpa posisi fixed dan tanpa margin body. --}}
    <style>
        #impersonate-banner {
            display: flex;
            flex: none;
            flex-wrap: wrap;
            align-items: center;
            justify-content: center;
            gap: 0.25rem 1rem;
            padding: 0.5rem 1rem;
            font-size: 0.875rem;
            line-height: 1.25rem;
            color: #78350f;
            background-color: #fef3c7;
            border-bottom: 1px solid #fcd34d;
        }

        #impersonate-banner a {
            padding: 0.25rem 0.75rem;
            border-radius: 0.375rem;
            font-weight: 600;
            color: #fffbeb;
            background-color: #92400e;
        }

        #impersonate-banner a:hover,
        #impersonate-banner a:focus-visible {
            background-color: #78350f;
        }

        .dark #impersonate-banner {
            color: #fde68a;
            background-color: #451a03;
            border-bottom-color: #92400e;
        }

        .dark #impersonate-banner a {
            color: #451a03;
            background-color: #fcd34d;
        }

        .dark #impersonate-banner a:hover,
        .dark #impersonate-banner a:focus-visible {
            background-color: #fde68a;
        }

        @media print {
            #impersonate-banner {
                display: none;
            }
        }
    </style>

    <div id="impersonate-banner" role="status">
        <span>
            {{ __('filament-impersonate::banner.impersonating') }}
            <strong>{{ $target ? Filament::getUserName($target) : '-' }}</strong>
        </span>

        @if ($impersonator)
            <span>
                {{ __('filament-impersonate::banner.impersonator') }}
                <strong>{{ Filament::getUserName($impersonator) }}</strong>
            </span>
        @endif

        <a href="{{ route('filament-impersonate.leave') }}">{{ __('filament-impersonate::banner.leave') }}</a>
    </div>
@endif
