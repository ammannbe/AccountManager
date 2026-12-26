@props(['title' => null])
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex">
    <title>{{ $title ? $title.' – ' : '' }}{{ __('Account') }}</title>
    <meta name="application-name" content="{{ __('Account') }}">
    <meta name="theme-color" content="#b91c1c" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#1c1917" media="(prefers-color-scheme: dark)">
    @include('partials.favicon')
    @include('partials.meta')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
@auth
<body class="has-tab-bar min-h-dvh bg-stone-50 text-stone-900 antialiased">
    {{-- App bar like in Chorelist and Shoppinglist: icon and name; the sections are the floating tab bar at the bottom. --}}
    <header class="sticky top-0 z-10 border-b border-stone-200 bg-white/95 pt-[env(safe-area-inset-top)] backdrop-blur">
        <div class="mx-auto flex h-12 max-w-xl items-center gap-2 px-3">
            <a href="{{ route('portal') }}" class="flex min-w-0 flex-1 items-center gap-2 text-lg font-semibold">
                <img src="/favicon-96x96.png" alt="" class="size-7 rounded-md">
                <span class="truncate">{{ __('Account') }}</span>
            </a>
            {{-- Admins: the panel in a new tab (same check as the panel itself). --}}
            @php $panel = \Filament\Facades\Filament::getPanel('admin'); @endphp
            @if (auth()->user()->canAccessPanel($panel))
                <a href="{{ $panel->getUrl() }}" target="_blank" rel="noopener" class="inline-flex min-h-11 shrink-0 items-center gap-1 rounded-full px-3 text-sm font-medium text-stone-700 hover:bg-stone-100">
                    {{ __('Admin') }}
                    <svg viewBox="0 0 24 24" class="size-4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><path d="M15 3h6v6"/><path d="M10 14 21 3"/></svg>
                </a>
            @endif
            <a href="{{ route('profile') }}" class="icon-button" title="{{ __('Profile') }}" aria-label="{{ __('Profile') }}">
                <x-avatar :user="auth()->user()" size="size-8" class="text-xs" />
            </a>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="icon-button" title="{{ __('Log out') }}" aria-label="{{ __('Log out') }}">
                    <svg viewBox="0 0 24 24" class="size-6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/></svg>
                </button>
            </form>
        </div>
    </header>

    {{-- Bottom padding: room for the floating tab bar (--tab-bar-space, app.css), so the last element stays visible above it. --}}
    <main class="mx-auto max-w-xl px-3 pt-4 pb-[calc(2rem+var(--tab-bar-space)+env(safe-area-inset-bottom))]">
        @include('partials.flash')
        {{ $slot }}
    </main>

    {{-- Floating tab bar like in the apps: icon over a small label, the active section a tinted pill. --}}
    @php
        $tabs = ['portal' => __('My services'), 'households.index' => __('Households')];
        // Invoices where billing is on or the user has some (never when billing is switched off), or Quitto invoices of linked users.
        if (app(\App\Support\PortalInvoices::class)->tab(auth()->user())) {
            $tabs['invoices.index'] = __('Invoices');
        }
        $tabs['profile'] = __('Profile');
    @endphp
    <nav data-tab-bar class="tab-bar" aria-label="{{ __('Account') }}">
        @foreach ($tabs as $route => $label)
            @php $active = request()->routeIs($route); @endphp
            <a href="{{ route($route) }}" @class(['tab', 'tab-active' => $active]) @if ($active) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" class="size-[1.375rem] shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    @switch($route)
                        @case('portal')<rect x="3.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"/>@break
                        @case('households.index')<path d="M3.5 10.5 12 4l8.5 6.5"/><path d="M5.5 9v10a1 1 0 0 0 1 1h11a1 1 0 0 0 1-1V9"/><path d="M10 20v-5.5h4V20"/>@break
                        @case('invoices.index')<path d="M6 3.5h12v17l-2.5-1.5-2.5 1.5-1-.6-1 .6-2.5-1.5L6 20.5z"/><path d="M9 8.5h6M9 12h6M9 15.5h3"/>@break
                        @default<circle cx="12" cy="8" r="4"/><path d="M4.5 20.5a7.5 7.5 0 0 1 15 0"/>
                    @endswitch
                </svg>
                <span class="max-w-full truncate">{{ $label }}</span>
            </a>
        @endforeach
    </nav>

    @include('partials.confirm-dialog')
</body>
@else
<body class="min-h-dvh bg-stone-50 text-stone-900 antialiased">
    {{-- Guests: centred column with the icon, like the login pages of the apps. --}}
    <main class="mx-auto flex min-h-dvh max-w-sm flex-col justify-center px-6 py-12">
        <a href="{{ route('login') }}" class="mb-8 flex flex-col items-center gap-3">
            <img src="/web-app-manifest-192x192.png" alt="" class="size-16 rounded-2xl">
            <span class="text-2xl font-semibold">{{ __('Account') }}</span>
        </a>
        @include('partials.flash')
        {{ $slot }}
    </main>
</body>
@endauth
</html>
