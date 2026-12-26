<x-layout :title="__('Set password for :service', ['service' => $service->name])">
    <h1 class="mb-2 text-xl font-semibold">{{ __('Set password for :service', ['service' => $service->name]) }}</h1>
    <p class="mb-6 text-sm text-stone-600">
        {{ __('You log in to :service with your username and this password. It goes straight to :service and is not stored here; use this page also if you forgot it.', ['service' => $service->name]) }}
    </p>

    <form method="POST" action="{{ route('services.password.update', $service) }}" class="flex flex-col gap-4">
        @csrf
        @method('PUT')
        {{-- Lets password managers store the password with the right username. --}}
        <x-input :label="__('Username')" name="username" :value="$account->external_username" readonly autocomplete="username" />
        <x-input :label="__('New password')" name="password" type="password" value="" required minlength="{{ \App\Http\Controllers\ServicePasswordController::MIN_LENGTH }}" maxlength="256" autocomplete="new-password"
            :hint="__('At least :count characters.', ['count' => \App\Http\Controllers\ServicePasswordController::MIN_LENGTH])" />
        <x-input :label="__('Confirm password')" name="password_confirmation" type="password" value="" required minlength="{{ \App\Http\Controllers\ServicePasswordController::MIN_LENGTH }}" maxlength="256" autocomplete="new-password" />
        <x-button>{{ __('Set password') }}</x-button>
        <x-button :href="route('portal')" secondary>{{ __('Cancel') }}</x-button>
    </form>
</x-layout>
