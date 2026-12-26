{{-- After redeeming an invitation without an email address (shown once from the session). --}}
<x-layout :title="__('Your account is set up')">
    <h1 class="mb-4 text-xl font-semibold">{{ __('Your account is set up') }}</h1>

    @if (filled($joined['username'] ?? null))
        <p class="mb-4 text-stone-600">{{ __('Your username: :username', ['username' => $joined['username']]) }}</p>
    @endif

    @if (($joined['services'] ?? []) !== [])
        <p class="mb-2 text-sm font-medium">{{ __('Set up for you:') }}</p>
        <ul class="mb-6 flex flex-col gap-2">
            @foreach ($joined['services'] as $service)
                <li>
                    @if (filled($service['url'] ?? null))
                        <x-button :href="$service['url']">{{ __('Open :service', ['service' => $service['name']]) }}</x-button>
                    @else
                        <span class="badge bg-stone-100 text-stone-700">{{ $service['name'] }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if ($joined['with_password'] ?? false)
        <p class="mb-4 text-sm text-stone-600">{{ __('Log in there with your username and the password you just chose. Forgot it? Ask the person who invited you.') }}</p>
    @endif

    @if ($joined['email_sent'] ?? false)
        <p class="text-sm text-stone-600">{{ __('We sent you an email to confirm your address. You only need it for further services.') }}</p>
    @endif
</x-layout>
