{{-- An invitation without an email address: the account is set up right on submit (no mail); the
     password goes straight to the services and is never stored here. --}}
<x-layout :title="__('Invitation')">
    <h1 class="mb-2 text-xl font-semibold">{{ $invitation->hasPresetName() ? __('Welcome, :name', ['name' => $invitation->first_name]) : __('Invitation') }}</h1>
    <p class="mb-4 text-stone-600">{{ $invitation->creator
        ? __(':name invites you to the following services.', ['name' => $invitation->creator->first_name ?: $invitation->creator->name])
        : __('You are invited to the following services.') }}</p>

    <p class="mb-2 text-sm font-medium">{{ __('Set up for you right away:') }}</p>
    <ul class="mb-6 flex flex-wrap gap-2">
        @foreach ($invitation->services as $service)
            <li class="badge bg-stone-100 text-stone-700">{{ $service->name }}</li>
        @endforeach
    </ul>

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

            @if ($passwordServices->isNotEmpty())
                @php $serviceNames = $passwordServices->pluck('name')->implode(', '); @endphp
                @if ($presetUsername)
                    {{-- Lets password managers store the password with the right username. --}}
                    <x-input :label="__('Username')" name="username" :value="$presetUsername" readonly autocomplete="username" />
                @endif
                <x-input :label="__('Password for :services', ['services' => $serviceNames])" name="password" type="password" value="" required
                    minlength="{{ \App\Http\Controllers\ServicePasswordController::MIN_LENGTH }}" maxlength="256" autocomplete="new-password"
                    :hint="__('At least :count characters. It goes straight to :services and is not stored here.', ['count' => \App\Http\Controllers\ServicePasswordController::MIN_LENGTH, 'services' => $serviceNames])" />
                <x-input :label="__('Confirm password')" name="password_confirmation" type="password" value="" required
                    minlength="{{ \App\Http\Controllers\ServicePasswordController::MIN_LENGTH }}" maxlength="256" autocomplete="new-password" />
            @endif

            <x-input :label="__('Email (optional)')" name="email" type="email" maxlength="255" autocomplete="email"
                :hint="__('Only needed for further services later. If you enter one, you get an email to confirm it; you can also leave it empty.')" />

            {{-- Honeypot: humans never see or reach this field. --}}
            <div aria-hidden="true" style="position: absolute; left: -10000px; width: 1px; height: 1px; overflow: hidden;">
                <label>Website <input name="website" tabindex="-1" autocomplete="off"></label>
            </div>
            <x-button>{{ __('Set up my account') }}</x-button>
        </form>

        <p class="mt-6 text-sm text-stone-500">{{ $presetUsername
            ? __('Your account is set up right away, without an email. You log in to the services with the username :username.', ['username' => $presetUsername])
            : __('Your account is set up right away, without an email. You log in to the services with the username first.last (e.g. anna.muster), shown on the next page.') }}</p>
    @endif

    <p class="mt-4 text-center text-sm"><a class="underline" href="{{ route('invitations.join.login', ['token' => $token]) }}">{{ __('I already have an account') }}</a></p>
</x-layout>
