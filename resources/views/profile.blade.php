<x-layout :title="__('Profile')">
    <h1 class="mb-6 text-xl font-semibold">{{ __('Profile') }}</h1>

    <form method="POST" action="{{ route('profile.update') }}" class="flex flex-col gap-4">
        @csrf
        @method('PUT')
        <x-input :label="__('Name')" name="name" :value="$user->name" required maxlength="100" autocomplete="name" />
        <x-input :label="__('Email')" name="email" type="email" :value="$user->email" required maxlength="255" autocomplete="email"
            :hint="__('A new address is used as soon as you confirm it by email.')" />
        <x-button>{{ __('Save') }}</x-button>
    </form>

    <section class="mt-10" id="avatar">
        <h2 class="mb-2 text-lg font-semibold">{{ __('Profile picture') }}</h2>
        <p class="mb-4 text-sm text-stone-600">{{ __('Shown with your name in your services (login, Emby and apps that use the picture of the login). It is cropped to a square.') }}</p>
        <div class="mb-4 flex items-center gap-4">
            <x-avatar :user="$user" size="size-20" class="text-2xl" />
            @if ($user->hasAvatar() && $user->avatar_consent_at === null)
                <p class="notice">{{ __('Taken over from Emby. It is only passed on to your other services once your consent is confirmed.') }}</p>
            @endif
        </div>
        <form method="POST" action="{{ route('profile.avatar') }}" enctype="multipart/form-data" class="flex flex-col gap-4">
            @csrf
            @method('PUT')
            <label class="block">
                <span class="label">{{ $user->hasAvatar() ? __('New picture') : __('Picture') }}</span>
                <input type="file" name="avatar" accept="image/jpeg,image/png,image/webp" required class="field w-full py-2">
                <span class="mt-1 block text-sm text-stone-500">{{ __('JPEG, PNG or WebP, at most :size MB.', ['size' => round(config('avatars.max_upload_kb') / 1024, 1)]) }}</span>
            </label>
            <label class="flex items-start gap-3 text-sm">
                <input type="checkbox" name="consent" value="1" required class="mt-0.5 size-5 shrink-0 accent-brand">
                <span>{{ __('I agree that this picture is shown in my services.') }}</span>
            </label>
            <x-button>{{ __('Upload picture') }}</x-button>
        </form>
        @if ($user->hasAvatar())
            <form method="POST" action="{{ route('profile.avatar.destroy') }}" class="mt-3 text-center"
                data-confirm="{{ __('Remove your picture? It is also removed from your services.') }}"
                data-confirm-title="{{ __('Remove picture') }}" data-confirm-button="{{ __('Remove') }}">
                @csrf
                @method('DELETE')
                <button type="submit" class="touch-target text-sm text-red-700 underline">{{ __('Remove picture') }}</button>
            </form>
        @endif
    </section>

    @if ($billing)
        <section class="mt-10">
            <h2 class="mb-2 text-lg font-semibold">{{ __('Billing address') }}</h2>
            <p class="mb-4 text-sm text-stone-600">{{ __('For invoices of paid plans and the payment slip. Without an address the payer field of the slip stays empty.') }}</p>
            <form method="POST" action="{{ route('profile.billing') }}" class="flex flex-col gap-4">
                @csrf
                @method('PUT')
                <x-input :label="__('Name or company')" name="billing_name" :value="$user->billing_name" maxlength="70" autocomplete="organization"
                    :hint="__('Empty: your name (:name).', ['name' => $user->name])" />
                <x-input :label="__('Street and number')" name="billing_street" :value="$user->billing_street" maxlength="70" autocomplete="street-address" />
                <div class="grid grid-cols-[8rem_1fr] gap-3">
                    <x-input :label="__('Postal code')" name="billing_postal_code" :value="$user->billing_postal_code" maxlength="16" autocomplete="postal-code" />
                    <x-input :label="__('City')" name="billing_city" :value="$user->billing_city" maxlength="35" autocomplete="address-level2" />
                </div>
                <label class="block">
                    <span class="label">{{ __('Country') }}</span>
                    @php $country = old('billing_country', $user->billing_country ?? 'CH'); @endphp
                    <select name="billing_country" class="field w-full" autocomplete="country">
                        @foreach ($countries as $code => $name)
                            <option value="{{ $code }}" @selected($country === $code)>{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
                <x-button>{{ __('Save billing address') }}</x-button>
            </form>
        </section>
    @endif

    @if (config('identity.account_url'))
        <section class="mt-10">
            <h2 class="mb-2 text-lg font-semibold">{{ __('Passkeys') }}</h2>
            <p class="mb-4 text-sm text-stone-600">{{ __('You log in with a passkey. Add one for another device or remove old ones at the login provider.') }}</p>
            <x-button :href="config('identity.account_url')" secondary>
                <x-passkey-icon />
                {{ __('Manage passkeys') }}
            </x-button>
        </section>
    @endif
</x-layout>
