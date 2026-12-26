{{--
    Centered confirmation dialog like the apps' dialogs (title with ✕, text, footer «Abbrechen» left and the action right).
    Forms ask through it with `data-confirm` (the question), `data-confirm-title` and `data-confirm-button` (app.js).
--}}
<dialog data-confirm-dialog class="dialog" aria-labelledby="confirm-dialog-title">
    <div class="flex items-start gap-2">
        <h2 id="confirm-dialog-title" data-confirm-title class="min-w-0 flex-1 text-lg leading-snug font-semibold"></h2>
        <button type="button" data-confirm-cancel class="icon-button -mt-2 -mr-2 shrink-0 text-stone-500" aria-label="{{ __('Close') }}" title="{{ __('Close') }}">✕</button>
    </div>
    <p data-confirm-message class="mt-2 mb-5 text-sm text-stone-600"></p>
    <div class="dialog-footer">
        <button type="button" data-confirm-cancel class="button-secondary">{{ __('Cancel') }}</button>
        <button type="button" data-confirm-ok class="button-danger"></button>
    </div>
</dialog>
