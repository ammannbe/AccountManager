// Small enhancements of the server-rendered portal; every page works without them except the confirmation prompt,
// which falls back to the browser's confirm() where <dialog> is not supported.

const TOAST_DURATION = 6000;

// Toast after an action (partials/flash.blade.php): ✕ closes it, otherwise it goes away after a few seconds.
function initToast() {
    const toast = document.querySelector('[data-toast]');
    if (!toast) {
        return;
    }
    const hide = () => toast.remove();
    toast.querySelector('[data-toast-close]')?.addEventListener('click', hide);
    window.setTimeout(hide, TOAST_DURATION);
}

// Forms with `data-confirm` ask in the centered dialog (partials/confirm-dialog.blade.php) before they submit.
function initConfirm() {
    const dialog = document.querySelector('[data-confirm-dialog]');
    let pending = null;

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.dataset.confirm) {
            return;
        }
        if (!dialog || typeof dialog.showModal !== 'function') {
            if (!window.confirm(form.dataset.confirm)) {
                event.preventDefault();
            }
            return;
        }
        event.preventDefault();
        pending = form;
        dialog.querySelector('[data-confirm-title]').textContent = form.dataset.confirmTitle ?? '';
        dialog.querySelector('[data-confirm-message]').textContent = form.dataset.confirm;
        dialog.querySelector('[data-confirm-ok]').textContent = form.dataset.confirmButton ?? form.dataset.confirmTitle ?? 'OK';
        dialog.showModal();
    });

    if (!dialog) {
        return;
    }
    dialog.querySelectorAll('[data-confirm-cancel]').forEach((button) => button.addEventListener('click', () => dialog.close()));
    // A tap on the backdrop closes it, like the apps' dialogs.
    // (The dialog's own padding is the dialog element too, so compare with its box.)
    dialog.addEventListener('click', (event) => {
        const box = dialog.getBoundingClientRect();
        const inside = event.clientX >= box.left && event.clientX <= box.right && event.clientY >= box.top && event.clientY <= box.bottom;
        if (event.target === dialog && !inside) {
            dialog.close();
        }
    });
    dialog.addEventListener('close', () => {
        pending = null;
    });
    dialog.querySelector('[data-confirm-ok]').addEventListener('click', () => {
        const form = pending;
        dialog.close();
        // submit() skips the submit event, so the form does not ask again.
        form?.submit();
    });
}

initToast();
initConfirm();
