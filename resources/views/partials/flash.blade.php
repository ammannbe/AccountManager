@if (session('status'))
    @auth
        {{-- Logged in: a toast above the tab bar like the apps' notices (app.js hides it after a few seconds). --}}
        <div role="status" aria-live="polite" data-toast class="toast">
            <span class="min-w-0 flex-1 py-2 break-words">{{ session('status') }}</span>
            <button type="button" data-toast-close class="-mr-2 grid size-11 shrink-0 place-items-center text-white/70 hover:text-white" aria-label="{{ __('Close') }}" title="{{ __('Close') }}">✕</button>
        </div>
    @else
        <p class="mb-4 rounded-lg bg-green-100 px-4 py-3 text-sm text-green-800">{{ session('status') }}</p>
    @endauth
@endif

@if ($errors->any())
    <ul class="mb-4 rounded-lg bg-red-100 px-4 py-3 text-sm text-red-800">
        @foreach ($errors->all() as $error)
            <li>{{ $error }}</li>
        @endforeach
    </ul>
@endif
