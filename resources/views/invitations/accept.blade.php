<x-layout :title="__('Invitation')">
    <h1 class="mb-2 text-xl font-semibold">{{ __('Invitation') }}</h1>
    <p class="mb-4 text-stone-600">{{ $invitation->creator
        ? __(':name invites you to the following services.', ['name' => $invitation->creator->first_name ?: $invitation->creator->name])
        : __('You are invited to the following services.') }}</p>

    @if ($invitation->services->isNotEmpty())
        <ul class="mb-6 flex flex-wrap gap-2">
            @foreach ($invitation->services as $service)
                <li class="badge bg-stone-100 text-stone-700">{{ $service->name }}</li>
            @endforeach
        </ul>
    @endif

    @if (! $matches)
        <p class="notice">{{ __('This invitation is for another email address. Log in with that address or ask the person who invited you.') }}</p>
    @else
        <p class="mb-4 text-sm text-stone-600">{{ __('You are logged in as :name. The services are added to this account; your username stays the same.', ['name' => auth()->user()->name]) }}</p>
        <form method="POST" action="{{ route('invitations.join.accept', ['token' => $token]) }}">
            @csrf
            <x-button>{{ $invitation->services->isEmpty() ? __('Accept invitation') : __('Add to my account') }}</x-button>
        </form>
    @endif
</x-layout>
