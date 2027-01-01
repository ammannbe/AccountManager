@props(['user', 'size' => 'size-9'])
{{-- The person's avatar (private route, versioned URL) or the initials on a neutral circle. No background behind the image: transparent avatars stay transparent. --}}
@php $url = app(\App\Avatars\Avatars::class)->url($user); @endphp
@if ($url)
    <img src="{{ $url }}" alt="" {{ $attributes->merge(['class' => $size.' shrink-0 rounded-full object-cover']) }}>
@else
    <span aria-hidden="true" {{ $attributes->merge(['class' => $size.' inline-flex shrink-0 items-center justify-center rounded-full bg-stone-200 font-semibold text-stone-600 select-none']) }}>{{ \App\Avatars\Avatars::initials((string) $user->name) }}</span>
@endif
