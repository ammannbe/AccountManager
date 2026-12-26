<x-layout :title="__('Invitation')">
    <h1 class="mb-2 text-xl font-semibold">{{ $invitation->hasPresetName() ? __('Welcome, :name', ['name' => $invitation->first_name]) : __('Invitation') }}</h1>
    <p class="mb-4 text-stone-600">{{ $invitation->creator
        ? __(':name invites you to :app: one account for all services.', ['name' => $invitation->creator->first_name ?: $invitation->creator->name, 'app' => config('app.name')])
        : __('You are invited to :app: one account for all services.', ['app' => config('app.name')]) }}</p>

    @if ($invitation->services->isNotEmpty())
        <p class="mb-2 text-sm font-medium">{{ __('Set up for you right away:') }}</p>
        <ul class="mb-6 flex flex-wrap gap-2">
            @foreach ($invitation->services as $service)
                <li class="badge bg-stone-100 text-stone-700">{{ $service->name }}</li>
            @endforeach
        </ul>
    @endif

    @if ($usernameTaken)
        <p class="notice">{{ __('Your account cannot be set up automatically with this name. Please ask the person who invited you; they can sort it out.') }}</p>
    @else
        <form method="POST" action="{{ route('invitations.join.store', ['token' => $token]) }}" class="flex flex-col gap-4">
            @csrf
            <input type="hidden" name="rendered_at" value="{{ $renderedAt }}">
            @unless ($invitation->hasPresetName())
                <x-input :label="__('First name')" name="first_name" required maxlength="100" autocomplete="given-name" />
                <x-input :label="__('Last name')" name="last_name" required maxlength="100" autocomplete="family-name" />
            @endunless
            @if ($invitation->email !== null)
                <x-input :label="__('Email')" name="email_preset" type="email" :value="$invitation->email" readonly :hint="__('The invitation is for this address.')" />
            @else
                <x-input :label="__('Email')" name="email" type="email" required maxlength="255" autocomplete="email" />
            @endif
            {{-- Honeypot: humans never see or reach this field. --}}
            <div aria-hidden="true" style="position: absolute; left: -10000px; width: 1px; height: 1px; overflow: hidden;">
                <label>Website <input name="website" tabindex="-1" autocomplete="off"></label>
            </div>
            <x-button>{{ __('Continue') }}</x-button>
        </form>

        <p class="mt-6 text-sm text-stone-500">{{ __('You will receive an email to confirm your address; your account is set up after the confirmation. Afterwards you log in with a passkey (Face ID, Touch ID, Windows Hello or a security key) instead of a password.') }}</p>
    @endif

    <p class="mt-4 text-center text-sm"><a class="underline" href="{{ route('invitations.join.login', ['token' => $token]) }}">{{ __('I already have an account') }}</a></p>
</x-layout>
