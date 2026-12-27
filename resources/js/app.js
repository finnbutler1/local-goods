import './staff-session.js';
import './checkout.js';
import './toast.js';
import './sale-alert.js';
import './theme.js';
import './modal-menu.js';
import './back-to-top.js';

// Theme choice (Light / Dark / Match my device): resources/js/theme.js.

// Copy-a-link boxes select their whole text on focus. A delegated listener, not
// an onfocus="" attribute: the enforced Content-Security-Policy blocks inline handlers.
document.addEventListener('focusin', (event) => {
    if (event.target instanceof HTMLInputElement && event.target.hasAttribute('data-select-on-focus')) event.target.select();
});

// Disclosure menus: <x-menu> (data-menu). The button toggles the list;
// ArrowDown/ArrowUp open it on the first/last item and move between items,
// Home/End jump, Escape closes it and puts focus back on the button.
// Clicking elsewhere or tabbing out closes it.
document.querySelectorAll('[data-menu]:not([data-menu-modal])').forEach((menu) => {
    const button = menu.querySelector('[data-menu-button]');
    const panel = menu.querySelector('[data-menu-panel]');
    const items = () => [...panel.querySelectorAll('a[href], button:not([disabled])')].filter((el) => el.getClientRects().length > 0);
    const isOpen = () => button.getAttribute('aria-expanded') === 'true';
    const open = (focus) => {
        button.setAttribute('aria-expanded', 'true');
        panel.dataset.open = '';
        if (focus === 'first') items()[0]?.focus();
        if (focus === 'last') items().at(-1)?.focus();
    };
    const close = (returnFocus) => {
        if (!isOpen()) return;
        button.setAttribute('aria-expanded', 'false');
        delete panel.dataset.open;
        if (returnFocus) button.focus();
    };
    button.addEventListener('click', () => (isOpen() ? close(false) : open()));
    button.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            open('first');
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            open('last');
        } else if (event.key === 'Escape') {
            close(true);
        }
    });
    panel.addEventListener('keydown', (event) => {
        const list = items();
        const at = list.indexOf(document.activeElement);
        const move = {
            ArrowDown: list[(at + 1) % list.length],
            ArrowUp: list[(at - 1 + list.length) % list.length],
            Home: list[0],
            End: list.at(-1),
        }[event.key];
        if (move) {
            event.preventDefault();
            move.focus();
        } else if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            close(true);
        }
    });
    // Safari doesn't focus a clicked link, so focus leaves on mouse-down:
    // ignore that while the pointer is pressed inside the menu.
    let pressing = false;
    menu.addEventListener('pointerdown', () => (pressing = true));
    document.addEventListener('pointerup', () => setTimeout(() => (pressing = false)));
    menu.addEventListener('focusout', (event) => {
        if (!pressing && !menu.contains(event.relatedTarget)) close(false);
    });
    document.addEventListener('click', (event) => {
        if (!menu.contains(event.target)) close(false);
    });
});

// Collapsible menu groups: <x-nav-groups> headings are buttons with
// aria-expanded; the panel they control is hidden by CSS when collapsed.
document.addEventListener('click', (event) => {
    const head = event.target.closest('[data-nav-group-button]');
    if (!head) return;
    head.setAttribute('aria-expanded', String(head.getAttribute('aria-expanded') !== 'true'));
});

// Copy buttons: <x-copy-button target="id" what="…"> renders
// <button data-copy="#id" data-copy-status="#id-copy-status">. The target is an
// input (its value is copied) or any element (its text is copied). Only the
// icon swaps to a checkmark and the tooltip [data-copy-tip] says "Copied" (via
// data-copied on the button), and the polite status element says "Copied." so
// screen readers hear it too.
const copyTimers = new WeakMap();
document.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-copy]');
    if (!button) return;

    const target = document.querySelector(button.dataset.copy);
    if (!target) return;
    const status = button.dataset.copyStatus ? document.querySelector(button.dataset.copyStatus) : null;
    const tip = button.querySelector('[data-copy-tip]');
    const idle = tip ? (tip.dataset.idle ??= tip.textContent) : null;
    const isField = 'value' in target;
    const text = isField ? target.value : target.textContent.trim();

    let copied = true;
    try {
        await navigator.clipboard.writeText(text);
    } catch {
        copied = false;
        if (isField) {
            target.select();
        } else {
            const range = document.createRange();
            range.selectNodeContents(target);
            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
        }
    }
    const shown = copied ? 'Copied' : 'Press Ctrl+C or ⌘C';
    if (tip) tip.textContent = shown;
    button.toggleAttribute('data-copied', true);
    if (status) status.textContent = copied ? 'Copied.' : 'Press Control C or Command C to copy.';
    clearTimeout(copyTimers.get(button));
    copyTimers.set(button, setTimeout(() => {
        if (tip) tip.textContent = idle;
        button.removeAttribute('data-copied');
        if (status) status.textContent = '';
    }, 2000));
});

// Dialogs: <button data-dialog-open="id"> opens <dialog id="id">; [data-dialog-close] closes it.
document.addEventListener('click', (event) => {
    const opener = event.target.closest('[data-dialog-open]');
    if (opener) document.getElementById(opener.dataset.dialogOpen)?.showModal();

    const closer = event.target.closest('[data-dialog-close]');
    if (closer) closer.closest('dialog')?.close();
});

// "Are you sure?" dialogs (<x-confirm>). A submit button with
// data-confirm="dialog-id" opens that dialog instead of sending the form; the
// dialog's own button (name="confirmed", form="…") sends it. Listens in the
// capture phase so the data-busy handler below never sees the stopped submit.
// Without JavaScript the form is sent as it is and the server asks on a page.
let confirmOpener = null;
// Some ask for the password too (<x-password-again>). It is required only while its dialog is
// open: a required field in a closed one would stop the form without saying why.
const passwordAgain = (dialog) => dialog.querySelectorAll('[data-password-field] input');
document.addEventListener('keydown', (event) => {
    const dialog = event.key === 'Enter' && event.target.matches?.('[data-password-field] input') ? event.target.closest('dialog[data-confirm-dialog]') : null;
    if (!dialog) return;
    event.preventDefault();   // Enter would press the form's first button, not this dialog's
    dialog.querySelector('[data-confirm-button]')?.click();
});
document.addEventListener('submit', (event) => {
    const trigger = event.submitter;
    const dialog = trigger?.dataset.confirm ? document.getElementById(trigger.dataset.confirm) : null;
    if (!dialog || dialog.open) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    confirmOpener = trigger;
    passwordAgain(dialog).forEach((input) => { input.required = true; });
    dialog.showModal();
}, true);
// Escape or "Keep it": focus goes back to the button that opened it, or to
// its menu's button when that menu has closed meanwhile.
document.querySelectorAll('dialog[data-confirm-dialog]').forEach((dialog) => {
    dialog.addEventListener('close', () => {
        const opener = confirmOpener;
        confirmOpener = null;
        if (!opener?.form?.hasAttribute('aria-busy')) passwordAgain(dialog).forEach((input) => { input.required = false; input.value = ''; });
        if (!opener || opener.form?.hasAttribute('aria-busy')) return;
        const visible = opener.getClientRects().length > 0;
        (visible ? opener : opener.closest('[data-menu]')?.querySelector('[data-menu-button]'))?.focus();
    });
});

// Reopen a dialog whose form came back with errors.
document.querySelectorAll('dialog[data-open-on-load]').forEach((dialog) => dialog.showModal());

// A dialog with data-return-to hands focus back to that field when it closes
// (button, Escape or backdrop), with the text selected so it can be retyped.
document.querySelectorAll('dialog[data-return-to]').forEach((dialog) => {
    dialog.addEventListener('close', () => {
        const field = document.getElementById(dialog.dataset.returnTo);
        field?.focus();
        field?.select?.();
    });
});

// After a form posts and the page comes back, start where the answer is: the
// first field with an error, or else the message saying what happened
// ([data-flash], see the x-flash component). Screen readers announce it and
// the next Tab continues from there instead of the top of the page.
// After a redirect to an #anchor, Chrome jumps there once the page has loaded
// and clears focus on the way, so wait until then.
const focusAnswer = () => {
    if (document.querySelector('dialog[open]')) return;
    const firstError = document.querySelector('main [aria-invalid="true"]');
    const answer = firstError?.matches('fieldset') ? firstError.querySelector('input, select, textarea') : firstError;
    (answer ?? document.querySelector('[data-flash]'))?.focus();
};
if (window.location.hash && document.readyState !== 'complete') {
    window.addEventListener('load', () => setTimeout(focusAnswer));
} else {
    focusAnswer();
}

const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

// Slow submits: <form data-busy="Checking…">. While the next page loads, the
// pressed button shows a spinner and says what is happening, and a screen
// reader hears the same words. A second submit is cancelled straight away;
// one tick later every submit button in the form is disabled for real. Not
// during the submit event itself: a disabled button's name and value would
// be left out of what is sent. Nothing about what is sent changes.
const busyStatus = document.createElement('p');
busyStatus.setAttribute('role', 'status');
busyStatus.className = 'sr-only';
document.body.append(busyStatus);
const submitButtons = (form) => [...form.elements].filter((el) => el.type === 'submit');
document.addEventListener('submit', (event) => {
    const form = event.target.closest('form[data-busy]');
    if (!form || event.defaultPrevented) return;
    if (form.hasAttribute('aria-busy')) {
        event.preventDefault(); // already on its way
        return;
    }
    form.setAttribute('aria-busy', 'true');
    const button = event.submitter;
    if (button) {
        button.dataset.idleLabel = button.innerHTML;
        button.setAttribute('aria-disabled', 'true');
        button.setAttribute('aria-busy', 'true');
        const spinner = document.createElement('span');
        spinner.className = 'spinner';
        spinner.setAttribute('aria-hidden', 'true');
        button.replaceChildren(spinner, form.dataset.busy);
    }
    busyStatus.textContent = form.dataset.busy;
    setTimeout(() => submitButtons(form).forEach((other) => {
        if (other.disabled) return;
        other.disabled = true;
        other.dataset.disabledWhileBusy = '';
    }));
});
// Back button: the browser may restore this page as it was left, mid-submit.
window.addEventListener('pageshow', (event) => {
    if (!event.persisted) return;
    document.querySelectorAll('form[aria-busy]').forEach((form) => form.removeAttribute('aria-busy'));
    document.querySelectorAll('[data-idle-label]').forEach((button) => {
        button.innerHTML = button.dataset.idleLabel;
        button.removeAttribute('aria-disabled');
        button.removeAttribute('aria-busy');
        delete button.dataset.idleLabel;
    });
    document.querySelectorAll('[data-disabled-while-busy]').forEach((button) => {
        button.disabled = false;
        delete button.dataset.disabledWhileBusy;
    });
    busyStatus.textContent = '';
});

// Password show/hide: <x-password-input>. The button flips the field between
// password and text and says so in its polite status line. Only the type
// changes: never the name, value or autocomplete. It hides again after a
// submit (one tick later, so password managers still see the value) and when
// the page is left or restored from the browser's back/forward cache.
const hidePassword = (toggle) => {
    const field = toggle.closest('[data-password-field]');
    const input = field?.querySelector('input');
    if (!input) return;
    input.type = 'password';
    toggle.removeAttribute('data-shown');
    toggle.querySelector('[data-password-word]').textContent = 'Show';
    field.querySelector('[data-password-status]').textContent = '';
};
const hideAllPasswords = () => document.querySelectorAll('[data-password-toggle]').forEach(hidePassword);
document.addEventListener('click', (event) => {
    const toggle = event.target.closest('[data-password-toggle]');
    if (!toggle) return;
    const field = toggle.closest('[data-password-field]');
    const input = field.querySelector('input');
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    toggle.toggleAttribute('data-shown', show);
    toggle.querySelector('[data-password-word]').textContent = show ? 'Hide' : 'Show';
    field.querySelector('[data-password-status]').textContent = show ? 'Your password is shown.' : 'Your password is hidden.';
});
document.addEventListener('submit', (event) => {
    if (event.target.querySelector('[data-password-toggle]')) setTimeout(() => event.target.querySelectorAll('[data-password-toggle]').forEach(hidePassword));
});
window.addEventListener('pagehide', hideAllPasswords);
window.addEventListener('pageshow', (event) => {
    if (event.persisted) hideAllPasswords();
});

// Reviewer magic links: /judge-access#<id>.<token>. The part after # never
// reaches the server's logs. Move it into the form body, clear it from the
// address bar (and history), then sign in.
const magicLinkForm = document.querySelector('form[data-magic-link]');
if (magicLinkForm) {
    const link = window.location.hash.slice(1);
    history.replaceState(null, '', window.location.pathname);

    if (link) {
        magicLinkForm.elements.link.value = link;
        magicLinkForm.submit();
    } else {
        document.getElementById('magic-link-missing').hidden = false;
        magicLinkForm.hidden = true;
    }
}

// Merchant application status links: /apply/status#<id>.<token> (ADR 0031).
// Same idea as reviewer links: the part after # goes into the form body, never
// a URL the server logs, and is cleared from the address bar. Without a #, or
// without JavaScript, the applicant pastes the link into the field.
const statusLinkForm = document.querySelector('form[data-status-link]');
if (statusLinkForm && window.location.hash.length > 1) {
    const key = window.location.hash.slice(1);
    history.replaceState(null, '', window.location.pathname);
    statusLinkForm.elements.link.value = key;
    statusLinkForm.submit();
}

// Occasion pickers: <select data-fill-amount="#amount-input"> whose options carry
// data-amount puts that option's amount in the field when it is chosen.
document.addEventListener('change', (event) => {
    const select = event.target.closest('select[data-fill-amount]');
    const amount = select?.selectedOptions[0]?.dataset.amount;
    if (amount) document.querySelector(select.dataset.fillAmount).value = amount;
});

// Approved redemption screen: a ticking clock (DC time) so the merchant can see
// it is the live app, not a screenshot.
document.querySelectorAll('[data-live-clock]').forEach((clock) => {
    const format = new Intl.DateTimeFormat('en-US', {
        timeZone: 'America/New_York', hour: 'numeric', minute: '2-digit', second: '2-digit',
    });
    const tick = () => (clock.textContent = format.format(new Date()));
    tick();
    setInterval(tick, 1000);
});

// The floating Feedback button never covers a field, button or link: while
// anything interactive is underneath it, or while someone is typing in a
// field, it fades out and can't be tapped, and comes back once clear.
const feedbackWidget = document.querySelector('[data-feedback-widget]');
if (feedbackWidget) {
    const interactive = 'input, select, textarea, button, a[href], summary, label, [role="button"], [tabindex]:not([tabindex="-1"])';
    const covering = () => {
        if (feedbackWidget.contains(document.activeElement)) return false;
        const typing = document.activeElement?.matches('input:not([type=checkbox]):not([type=radio]), select, textarea')
            && !feedbackWidget.contains(document.activeElement)
            && !document.activeElement.closest('dialog');
        if (typing) return true;

        const box = feedbackWidget.getBoundingClientRect();
        if (box.width === 0) return false;
        // A 5 by 5 grid reaching 4px beyond the button, so a field that only
        // clips a corner, or sits right against it, counts as covered.
        const steps = [0, 0.25, 0.5, 0.75, 1];
        const pad = 4;
        const points = steps.flatMap((x) => steps.map((y) => [
            box.left - pad + (box.width + 2 * pad) * x, box.top - pad + (box.height + 2 * pad) * y,
        ]));

        feedbackWidget.style.visibility = 'hidden'; // look through it
        const hit = points.some(([x, y]) => {
            const element = document.elementFromPoint(x, y)?.closest(interactive);
            return element && !element.closest('nav, dialog');
        });
        feedbackWidget.style.visibility = '';
        return hit;
    };
    let queued = false;
    const update = () => {
        if (queued) return;
        queued = true;
        requestAnimationFrame(() => {
            queued = false;
            feedbackWidget.toggleAttribute('data-covering', covering());
        });
    };
    ['scroll', 'resize', 'focusin', 'focusout', 'load', 'toggle'].forEach((type) => window.addEventListener(type, update, { passive: true, capture: true }));
    // Layout that moves without a scroll (fonts loading, a section opening) is checked too.
    new ResizeObserver(update).observe(document.body);
    update();
}

// Step-by-step jobs: <form data-auto-submit>. The server does one short step
// per request and comes back to this page with the form marked, so it is
// pressed again here until the job is done. Without JavaScript the person
// presses the button themselves.
document.querySelectorAll('form[data-auto-submit]').forEach((form) => {
    const button = form.querySelector('[type="submit"]');
    window.addEventListener('load', () => form.requestSubmit(button ?? undefined));
});

// Redeem from a menu: <form data-basket>. Quantity fields carry data-price (in
// cents) and their DC sales tax (data-tax-category, -rate in basis points,
// -label, -order; ADR 0027); the "Other amount" field is [data-basket-other]
// and already includes any tax. Shows the − / + buttons, the subtotal, one tax
// line per category and the total (read out politely). Tax is worked out per
// category on its subtotal, half up, in whole cents, exactly like
// App\Support\SalesTax. Display only: the server works out the real total
// from the menu's own prices and rates.
document.querySelectorAll('form[data-basket]').forEach((form) => {
    const quantities = [...form.querySelectorAll('input[data-price]')];
    const other = form.querySelector('[data-basket-other]');
    const summary = form.querySelector('[data-basket-summary]');
    const lines = form.querySelector('[data-basket-lines]');
    const total = form.querySelector('[data-basket-total]');
    const cents = (value) => {
        const match = /^(\d{1,4})(?:\.(\d{1,2}))?$/.exec(value.trim());
        return match ? Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0')) : 0;
    };
    const money = (amount) => '$' + (amount / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const row = (term, amount, strong = false) => {
        const dt = document.createElement('dt');
        const dd = document.createElement('dd');
        dt.textContent = term;
        dd.textContent = money(amount);
        dd.className = 'tabular text-right';
        if (strong) {
            dt.className = 'font-semibold';
        }
        lines.append(dt, dd);
    };
    const update = () => {
        const taxable = new Map();
        let subtotal = other ? cents(other.value) : 0;
        quantities.forEach((input) => {
            const amount = Math.max(0, Math.trunc(Number(input.value) || 0)) * Number(input.dataset.price);
            subtotal += amount;
            if (amount > 0) {
                const category = taxable.get(input.dataset.taxCategory) ?? { label: input.dataset.taxLabel, rate: Number(input.dataset.taxRate), order: Number(input.dataset.taxOrder), cents: 0 };
                category.cents += amount;
                taxable.set(input.dataset.taxCategory, category);
            }
        });
        const taxLines = [...taxable.values()].sort((a, b) => a.order - b.order)
            .map((category) => ({ ...category, tax: Math.floor((category.cents * category.rate + 5000) / 10000) }));
        const tax = taxLines.reduce((acc, line) => acc + line.tax, 0);

        lines.replaceChildren();
        lines.hidden = taxLines.length === 0;
        if (taxLines.length > 0) {
            row('Subtotal', subtotal);
            taxLines.forEach((line) => row(line.cents === subtotal ? line.label : `${line.label} on ${money(line.cents)}`, line.tax));
        }
        total.textContent = money(subtotal + tax);
    };

    form.querySelectorAll('button[data-step]').forEach((button) => {
        button.hidden = false;
        button.addEventListener('click', () => {
            const input = document.getElementById(button.getAttribute('aria-controls'));
            const next = (Math.trunc(Number(input.value) || 0)) + Number(button.dataset.step);
            input.value = String(Math.min(Number(input.max), Math.max(0, next)));
            update();
        });
    });
    form.addEventListener('input', update);
    summary.hidden = false;
    update();
});

// Tabs: [data-tabs] around a role="tablist" of <a role="tab" aria-controls>.
// Without JavaScript each tab is a plain link to its ?tab= page. With it,
// clicking shows that panel in place; ArrowLeft/ArrowRight move to the
// previous/next tab and Home/End to the first/last, selecting it as they go.
document.querySelectorAll('[data-tabs]').forEach((tabs) => {
    const list = [...tabs.querySelectorAll('[role="tab"]')];
    const select = (tab, focus) => {
        list.forEach((each) => {
            const on = each === tab;
            each.setAttribute('aria-selected', String(on));
            each.tabIndex = on ? 0 : -1;
            document.getElementById(each.getAttribute('aria-controls')).hidden = !on;
        });
        if (focus) tab.focus();
        history.replaceState(history.state, '', tab.href);
    };
    list.forEach((tab, index) => {
        tab.addEventListener('click', (event) => {
            event.preventDefault();
            select(tab, false);
        });
        tab.addEventListener('keydown', (event) => {
            const next = { ArrowRight: index + 1, ArrowLeft: index - 1, Home: 0, End: list.length - 1 }[event.key];
            if (next === undefined) return;
            event.preventDefault();
            select(list[(next + list.length) % list.length], true);
        });
    });
});

// "Show all (N)" on long lists: <div data-show-more="listId" data-limit="3">
// holds one button. Rows after the first `limit` carry [data-more]. Without
// JavaScript the block stays hidden and every row is visible; with it the
// extra rows are hidden until the button (aria-expanded, aria-controls) is
// pressed. The button stays where it is, so focus is never lost.
document.querySelectorAll('[data-show-more]').forEach((block) => {
    const list = document.getElementById(block.dataset.showMore);
    const button = block.querySelector('button');
    if (!list || !button) return;
    const rows = [...list.children].filter((row) => row.hasAttribute('data-more'));
    const apply = (open) => {
        rows.forEach((row) => { row.hidden = !open; });
        button.setAttribute('aria-expanded', String(open));
        button.textContent = open ? button.dataset.labelLess : button.dataset.labelMore;
    };
    apply(false);
    block.hidden = false;
    button.addEventListener('click', () => apply(button.getAttribute('aria-expanded') !== 'true'));
});

// District map stops that link to a list item ([data-stop-link], the wallet):
// scroll to the merchant and focus it, by mouse, touch or keyboard. Without
// JavaScript the plain #fragment link does the same jump.
document.querySelectorAll('[data-stop-link], [data-merchant-link]').forEach((link) => {
    link.addEventListener('click', (event) => {
        const target = document.getElementById((link.getAttribute('href') || '').slice(1));
        if (!target) return;
        event.preventDefault();
        target.scrollIntoView({ behavior: reducedMotion ? 'auto' : 'smooth', block: 'center' });
        target.focus({ preventScroll: true });
        history.replaceState(history.state, '', link.getAttribute('href'));
    });
});

// Pay code screen: [data-pay-code] (ADR 0026). Counts down to data-expires-at
// (hidden from screen readers; the live region speaks only at one minute
// left and at expiry) and asks every 3 seconds whether the merchant has
// confirmed. Once the code is used, declined, cancelled or expired, goes to
// the result page. Without JavaScript the person refreshes the page.
const payCode = document.querySelector('[data-pay-code]');
if (payCode) {
    const expires = Date.parse(payCode.dataset.expiresAt);
    const countdown = payCode.querySelector('[data-countdown]');
    const announce = payCode.querySelector('[data-countdown-announce]');
    const waiting = payCode.querySelector('[data-pay-code-waiting]');
    const showResult = () => window.location.assign(payCode.dataset.payCodeResultUrl);
    let warned = false;
    const tick = () => {
        const left = Math.max(0, Math.round((expires - Date.now()) / 1000));
        countdown.textContent = `${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}`;
        if (left <= 60 && !warned) {
            warned = true;
            announce.textContent = 'One minute left on your pay code.';
        }
        if (left === 0) {
            clearInterval(timer);
            announce.textContent = 'Your pay code expired. Nothing was charged.';
            setTimeout(showResult, 1500);
        }
    };
    const timer = setInterval(tick, 1000);
    tick();

    const check = async () => {
        try {
            const response = await fetch(payCode.dataset.payCodeStatusUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const { status } = await response.json();
            if (status && status !== 'active' && status !== 'confirming') {
                showResult();
                return;
            }
            if (status === 'confirming') waiting.textContent = 'The cashier pressed Confirm. Checking…';
        } catch {
            // A dropped request is just another try.
        }
        if (Date.now() < expires + 5000) setTimeout(check, 3000);
    };
    setTimeout(check, 3000);
}

// Responsive tables (<table data-rtable="stack">): on phones CSS turns each
// row into a card, and Safari then stops treating the table as a table.
// Saying so with roles keeps the column headers read out with every value.
document.querySelectorAll('table[data-rtable="stack"]').forEach((table) => {
    table.setAttribute('role', 'table');
    table.querySelectorAll(':scope > :is(thead, tbody, tfoot)').forEach((group) => group.setAttribute('role', 'rowgroup'));
    table.querySelectorAll(':scope > * > tr').forEach((row) => {
        row.setAttribute('role', 'row');
        row.querySelectorAll(':scope > td').forEach((cell) => cell.setAttribute('role', 'cell'));
        row.querySelectorAll(':scope > th').forEach((cell) => {
            cell.setAttribute('role', cell.getAttribute('scope') === 'row' ? 'rowheader' : 'columnheader');
        });
    });
});

// Sticky table headers (<x-rtable sticky>): tell the CSS whether the table is
// really wider than its box. If it is, the box keeps its sideways scroll and
// gets a height limit; if not, the header sticks to the page under the top bar.
// scrollWidth still counts clipped content, so the answer is the same in both modes.
document.querySelectorAll('.rtable-wrap[data-sticky]').forEach((box) => {
    const check = () => box.toggleAttribute('data-overflows', box.scrollWidth > box.clientWidth + 1);
    check();
    if ('ResizeObserver' in window) {
        const watcher = new ResizeObserver(check);
        watcher.observe(box);
        const table = box.querySelector('table');
        if (table) watcher.observe(table);
    }
});

// Chart bars (data-bar) show their week on hover and, for touch, on a tap.
// The bars are hidden from screen readers; "Show as a table" has the numbers.
document.addEventListener('click', (event) => {
    const bar = event.target.closest('[data-bar]');
    document.querySelectorAll('[data-bar][data-open]').forEach((open) => {
        if (open !== bar) open.removeAttribute('data-open');
    });
    bar?.toggleAttribute('data-open');
});

// Printing (Cmd+P): the print stylesheet can't open a closed <details> or a
// row folded away by "Show all", so open them just for the print and put
// them back afterwards. Nothing else changes on screen.
(() => {
    let opened = [];
    let shown = [];
    window.addEventListener('beforeprint', () => {
        opened = [...document.querySelectorAll('details:not([open])')];
        opened.forEach((el) => { el.open = true; });
        shown = [...document.querySelectorAll('[data-more][hidden]')];
        shown.forEach((row) => { row.hidden = false; });
    });
    window.addEventListener('afterprint', () => {
        opened.forEach((el) => { el.open = false; });
        shown.forEach((row) => { row.hidden = true; });
        opened = [];
        shown = [];
    });
})();

// Invite links: /invite#<id>.<token> (ADR 0047 step 6). Same as the status
// links: the part after # goes into the form body, never a URL the server
// logs, and is cleared from the address bar. Without a #, or without
// JavaScript, the invitee pastes the link into the field.
const inviteLinkForm = document.querySelector('form[data-invite-link]');
if (inviteLinkForm && window.location.hash.length > 1) {
    const key = window.location.hash.slice(1);
    history.replaceState(null, '', window.location.pathname);
    inviteLinkForm.elements.link.value = key;
    inviteLinkForm.submit();
}

// Password reset links: /password/new#<token> (ADR 0047 step 10). Same as the
// invite links: the token goes into the form's hidden field, never a URL the
// server logs, and is cleared from the address bar. Without a #, or without
// JavaScript, the paste field stays and takes the whole link.
const resetLinkForm = document.querySelector('form[data-reset-link]');
if (resetLinkForm && window.location.hash.length > 1) {
    const token = window.location.hash.slice(1);
    history.replaceState(null, '', window.location.pathname);
    resetLinkForm.elements.token.value = token;
    const paste = resetLinkForm.querySelector('[data-reset-paste]');
    if (paste) paste.hidden = true;
}
