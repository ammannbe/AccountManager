<x-layout :title="__('Registration failed')">
    <h1 class="mb-4 text-xl font-semibold">{{ __('Registration failed') }}</h1>
    @if (($invitationReason ?? null) === \App\Accounts\InvitationUnavailable::ACCOUNT_EXISTS)
        <p class="mb-6 text-stone-600">{{ __('This address belongs to an account already, so no new account was created. Log in and open the invitation link again to add the services.') }}</p>
        <x-button :href="route('login')" secondary>{{ __('Log in') }}</x-button>
    @elseif (($invitationReason ?? null) === \App\Accounts\InvitationUnavailable::USERNAME)
        <p class="mb-6 text-stone-600">{{ __('Your account cannot be set up automatically with this name. Please ask the person who invited you; they can sort it out.') }}</p>
    @elseif ($conflict ?? false)
        <p class="mb-6 text-stone-600">{{ __('This address cannot be confirmed for you right now. Please contact an admin.') }}</p>
    @else
        <p class="mb-6 text-stone-600">{{ __('Your account could not be set up right now. Please try again in a few minutes with the same link.') }}</p>
    @endif
</x-layout>
