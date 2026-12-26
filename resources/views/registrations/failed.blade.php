<x-layout :title="__('Registration failed')">
    <h1 class="mb-4 text-xl font-semibold">{{ __('Registration failed') }}</h1>
    @if ($conflict ?? false)
        <p class="mb-6 text-stone-600">{{ __('This address cannot be confirmed for you right now. Please contact an admin.') }}</p>
    @else
        <p class="mb-6 text-stone-600">{{ __('Your account could not be set up right now. Please try again in a few minutes with the same link.') }}</p>
    @endif
</x-layout>
