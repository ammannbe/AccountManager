<x-filament-widgets::widget>
    <x-filament::section :heading="__('Moderator: :level', ['level' => $level?->getLabel()])">
        <div style="display: flex; align-items: flex-start; gap: 0.75rem;">
            <x-filament::icon icon="heroicon-o-user-plus" style="width: 1.5rem; height: 1.5rem; opacity: 0.6;" />
            <div style="flex: 1;">
                <p style="font-weight: 600;">{{ __('Invite somebody') }}</p>
                <p style="font-size: 0.875rem; opacity: 0.7;">{{ __('Create an invitation link and send it yourself, e.g. in a chat. The person confirms the email address and gets the chosen services right away.') }}</p>
                <div style="margin-top: 0.75rem;">
                    <x-filament::button tag="a" :href="$invitationsUrl" icon="heroicon-o-plus">{{ __('Create invitation') }}</x-filament::button>
                </div>
            </div>
        </div>
        <ul style="font-size: 0.875rem; display: grid; gap: 0.25rem; list-style: disc; padding-left: 1.25rem; margin-top: 1rem;">
            @foreach ($levels as $case)
                <li>{{ $case->getDescription() }}</li>
            @endforeach
        </ul>
        @if ($links !== [])
            <div style="display: flex; flex-wrap: wrap; gap: 0.5rem; margin-top: 1rem;">
                @foreach ($links as $link)
                    <x-filament::button tag="a" :href="$link['url']" color="gray">{{ $link['label'] }}</x-filament::button>
                @endforeach
            </div>
        @endif
        <p style="font-size: 0.75rem; opacity: 0.6; margin-top: 1rem;">{{ __('Roles, services, plans, invoices and settings stay with the admins.') }}</p>
    </x-filament::section>
</x-filament-widgets::widget>
