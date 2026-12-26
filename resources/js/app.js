// Small enhancements of the server-rendered portal; every page works without them.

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

initToast();
