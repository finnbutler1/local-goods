// Toasts (x-flash, x-toast): × or Escape dismisses one. Status and notice
// toasts fade out on their own after 8 seconds (paused while the pointer is on
// them or the × has focus); errors, and everything when reduced motion is on,
// stay until dismissed. Focus inside a toast that goes moves on to the page's
// own answer (a [data-flash] in main), else the #anchor the redirect jumped
// to, else main.
//
// toast({ text }) shows a notice toast made in the page (the merchant sale pop-up,
// resources/js/sale-alert.js) from the host's <template>: the same markup,
// but it never takes focus, and screen readers hear it through the host's
// polite status line, which was on the page before the text arrived.
const reducedMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;

const dismissToast = (toast) => {
    const hadFocus = toast.contains(document.activeElement);
    toast.remove();
    if (!hadFocus) return;

    const anchor = window.location.hash.length > 1 ? document.getElementById(decodeURIComponent(window.location.hash.slice(1))) : null;
    const next = document.querySelector('main [data-flash]') ?? anchor ?? document.getElementById('main');
    if (next && !next.matches('a[href], button, input, select, textarea, summary, [tabindex]')) next.setAttribute('tabindex', '-1');
    next?.focus();
};

export const wireToast = (toast) => {
    const button = toast.querySelector('[data-toast-dismiss]');
    button.addEventListener('click', () => dismissToast(toast));
    toast.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') dismissToast(toast);
    });
    if (!toast.hasAttribute('data-toast-autohide') || reducedMotion()) return;

    let timer;
    const pause = () => {
        clearTimeout(timer);
        toast.classList.remove('opacity-0');
    };
    const start = () => {
        pause();
        timer = setTimeout(() => {
            toast.classList.add('opacity-0');
            timer = setTimeout(() => dismissToast(toast), 500);
        }, 8000);
    };
    toast.addEventListener('pointerenter', pause);
    toast.addEventListener('pointerleave', start);
    button.addEventListener('focus', pause);
    button.addEventListener('blur', start);
    start();
};

/** Show a toast made in the page. Returns it, or null when the page has no toast area. */
export const toast = ({ text }) => {
    const host = document.querySelector('[data-toast-host]');
    const template = host?.querySelector('template[data-toast-template]');
    if (!host || !template) return null;

    const element = template.content.firstElementChild.cloneNode(true);
    // Announced once, through the live line below, not by the new element's role.
    element.removeAttribute('role');
    element.querySelector('[data-toast-text]').textContent = text;
    host.insertBefore(element, template);
    wireToast(element);

    const live = host.querySelector('[data-toast-live]');
    if (live) {
        live.textContent = '';
        window.setTimeout(() => { live.textContent = text; }, 50);
    }

    return element;
};

document.querySelectorAll('[data-toast]').forEach(wireToast);

window.LocalGoods = { ...(window.LocalGoods ?? {}), toast };
