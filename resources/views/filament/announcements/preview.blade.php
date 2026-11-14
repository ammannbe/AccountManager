{{-- Preview of an announcement per channel (AnnouncementPreview). Inline styles: the panel's CSS only has Filament's classes. --}}
@php
    $muted = 'color: #6b7280; font-size: 0.8rem;';
    $card = 'border: 1px solid rgba(127,127,127,0.3); border-radius: 0.75rem; padding: 1rem; margin-top: 0.5rem;';
    $badgeColors = ['feature' => '#16a34a', 'info' => '#2563eb', 'maintenance' => '#d97706'];
    $badge = 'display: inline-block; padding: 0.1rem 0.5rem; border-radius: 999px; font-size: 0.75rem; color: #fff; background: '.($badgeColors[$type->value] ?? '#6b7280').';';
    $prose = 'line-height: 1.5; font-size: 0.9rem;';
@endphp

<div style="display: flex; flex-direction: column; gap: 1.5rem;">
    @if ($languages === [])
        <p style="{{ $muted }}">{{ __('Write a title and a text first.') }}</p>
    @endif

    @foreach ($languages as $locale => $content)
        <section>
            <h3 style="font-weight: 600; font-size: 1rem; margin-bottom: 0.5rem;">{{ $names[$locale] ?? $locale }}</h3>

            @foreach ($channels as $item)
                @php($channel = $item['channel'])
                <div style="margin-top: 1rem; {{ $item['active'] ? '' : 'opacity: 0.45;' }}">
                    <div style="font-weight: 600; font-size: 0.85rem;">
                        {{ $channel->getLabel() }}
                        @unless ($item['active'])
                            <span style="{{ $muted }}">· {{ __('not selected') }}</span>
                        @endunless
                    </div>

                    @switch($channel->value)
                        @case('in_app')
                            <div style="{{ $card }}">
                                <span style="{{ $badge }}">{{ $type->getLabel() }}</span>
                                @if ($image)
                                    <img src="{{ $image }}" alt="" style="display: block; max-width: 100%; max-height: 14rem; border-radius: 0.5rem; margin-top: 0.75rem;">
                                @endif
                                <div style="font-weight: 600; font-size: 1.05rem; margin-top: 0.5rem;">{{ $content['title'] }}</div>
                                <div style="{{ $prose }} margin-top: 0.25rem;">{!! $content['html'] !!}</div>
                                @if ($link)
                                    <a href="{{ $link }}" target="_blank" rel="noopener" style="display: inline-block; margin-top: 0.5rem; color: #b91c1c; font-weight: 600;">{{ __('Learn more') }} →</a>
                                @endif
                            </div>
                            @break

                        @case('banner')
                            <div style="{{ $card }} display: flex; gap: 0.75rem; align-items: center; background: rgba(185, 28, 28, 0.08);">
                                <span style="{{ $badge }}">{{ $type->getLabel() }}</span>
                                <div style="flex: 1;">
                                    <strong>{{ $content['title'] }}</strong>
                                    @if ($content['excerpt'])
                                        <span style="{{ $prose }}"> – {{ $content['excerpt'] }}</span>
                                    @endif
                                </div>
                                @if ($link)
                                    <a href="{{ $link }}" target="_blank" rel="noopener" style="color: #b91c1c; font-weight: 600; white-space: nowrap;">{{ __('Learn more') }}</a>
                                @endif
                                <span style="{{ $muted }}">✕</span>
                            </div>
                            @break

                        @case('push')
                            <div style="{{ $card }} max-width: 24rem; box-shadow: 0 2px 8px rgba(0,0,0,0.12);">
                                <div style="{{ $muted }}">{{ __('App name') }} · {{ __('now') }}</div>
                                <div style="font-weight: 600;">{{ \Illuminate\Support\Str::limit($content['title'], 60) }}</div>
                                <div style="{{ $prose }}">{{ $content['push'] }}</div>
                            </div>
                            @break

                        @case('email')
                            <div style="{{ $card }} padding: 0; overflow: hidden;">
                                <div style="padding: 0.5rem 1rem; border-bottom: 1px solid rgba(127,127,127,0.3); {{ $muted }}">{{ __('Subject') }}: <strong>{{ $content['title'] }}</strong></div>
                                <iframe srcdoc="{{ $content['email'] }}" sandbox="" title="{{ __('Email') }}" style="width: 100%; height: 26rem; border: 0; background: #fff;"></iframe>
                            </div>
                            @break
                    @endswitch
                </div>
            @endforeach
        </section>
    @endforeach
</div>
