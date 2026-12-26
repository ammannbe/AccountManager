{{-- The same page and status for unknown, expired, revoked and used links (no hint which one). --}}
<x-layout :title="__('Invitation')">
    <h1 class="mb-4 text-xl font-semibold">{{ __('Invitation') }}</h1>
    <p class="text-stone-600">{{ __('This link is not valid (anymore). Ask the person who invited you.') }}</p>
</x-layout>
