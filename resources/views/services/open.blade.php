<x-layout :title="$service->name">
    <h1 class="mb-4 text-xl font-semibold">
        @switch($state)
            @case('requested') {{ __('Access requested') }} @break
            @case('suspended') {{ __('Access suspended') }} @break
            @default {{ __('This service is not freely accessible') }}
        @endswitch
    </h1>

    <p class="mb-6 text-stone-600">
        @switch($state)
            @case('requested')
                {{ __('Your access to :service needs an approval. You will get an email as soon as it is granted.', ['service' => $service->name]) }}
                @break
            @case('suspended')
                {{ __('Your access to :service is suspended. You received an email with the reason; contact us if you have questions.', ['service' => $service->name]) }}
                @break
            @default
                {{ __(':service is only available on invitation or request. See the portal for the services you can use.', ['service' => $service->name]) }}
        @endswitch
    </p>

    <div class="space-y-3">
        @if ($state === 'requested' && $service->url)
            <x-button :href="$service->url" secondary>{{ __('Back to :service', ['service' => $service->name]) }}</x-button>
        @endif
        <x-button :href="route('portal')">{{ __('To the portal') }}</x-button>
    </div>
</x-layout>
