// Explore (ADR 0066): search and kinds, in the browser only. Nothing typed or
// chosen here is sent or stored by us: there is no form and no request. Where
// someone was is kept in this tab's own history entry (history.state), so Back
// from a shop shows the same search, kind and place in the list.
const explore = document.querySelector('[data-explore]');
const FROM = ':explore';

if (explore) {
    const box = explore.querySelector('[data-shop-search-box]');
    const input = explore.querySelector('[data-shop-search]');
    const chips = [...explore.querySelectorAll('[data-group]')];
    const shops = [...explore.querySelectorAll('[data-shop]')];
    const suggestions = explore.querySelector('[data-suggestions]');
    const count = explore.querySelector('[data-shop-count]');
    const none = explore.querySelector('[data-no-shops]');
    const arrived = new URLSearchParams(window.location.hash.slice(1));
    let group = chips.find((chip) => chip.getAttribute('aria-current') === 'true')?.dataset.group ?? '';
    let said = null;

    const remember = () => window.history.replaceState({ ...window.history.state, explore: { search: input.value, group, y: window.scrollY } }, '');
    const show = (now = false) => {
        const words = input.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
        let shown = 0;
        shops.forEach((shop) => {
            shop.hidden = (group !== '' && shop.dataset.shop !== group) || !words.every((word) => shop.dataset.words.includes(word));
            if (!shop.hidden) shown += 1;
        });
        chips.forEach((chip) => (chip.dataset.group === group ? chip.setAttribute('aria-current', 'true') : chip.removeAttribute('aria-current')));
        if (suggestions) suggestions.hidden = group !== '' || words.length > 0;
        none.hidden = shown > 0;
        const kind = group === '' ? '' : ` in ${chips.find((chip) => chip.dataset.group === group)?.textContent.trim()}`;
        const say = () => { count.textContent = `${shown} ${shown === 1 ? 'place' : 'places'}${kind}${words.length ? ' matching your search' : ''}`; };
        // Said once typing stops, not at every letter. Coming Back, at once: a longer line would move the list after it was put back.
        clearTimeout(said);
        if (now) say(); else said = setTimeout(say, 300);
    };
    const choose = (to) => {
        group = chips.some((chip) => chip.dataset.group === to) ? to : '';
        if (window.location.search || window.location.hash) window.history.replaceState(window.history.state, '', window.location.pathname);
        show();
        remember();
    };

    box.hidden = false;
    input.addEventListener('input', () => { show(); remember(); });
    input.addEventListener('keydown', (event) => { if (event.key === 'Enter') input.blur(); });
    chips.forEach((chip) => chip.addEventListener('click', (event) => {
        if (event.metaKey || event.ctrlKey || event.shiftKey) return;
        event.preventDefault();
        choose(chip.dataset.group);
    }));
    explore.querySelector('[data-show-all]').addEventListener('click', (event) => {
        event.preventDefault();
        input.value = '';
        choose('');
        input.focus();
    });

    // To a shop's page: say in the # part that it was opened from here, so its "Explore" link can go back. A new tab has nothing to go back to.
    explore.addEventListener('click', (event) => {
        const link = event.target.closest('a[href]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const href = link.getAttribute('href');
        remember();
        if (!/\/shops\/\d+/.test(href) || href.endsWith(FROM)) return;
        event.preventDefault();
        window.location.assign(href + (href.includes('#') ? '' : '#') + FROM);
    });
    let moved = null;
    window.addEventListener('scroll', () => {
        clearTimeout(moved);
        moved = setTimeout(remember, 250);
    }, { passive: true });

    const restore = () => {
        const was = window.history.state?.explore;
        if (!was) return false;
        input.value = was.search;
        group = was.group;
        show(true);
        const back = () => window.scrollTo({ top: was.y, behavior: 'instant' });
        back();
        // Our font can arrive a moment later and change the height of the text above: once more then, unless they have moved.
        let moving = false;
        ['wheel', 'touchstart', 'keydown', 'pointerdown'].forEach((type) => window.addEventListener(type, () => { moving = true; }, { once: true, passive: true }));
        document.fonts?.ready.then(() => window.requestAnimationFrame(() => { if (!moving) back(); }));
        return true;
    };
    window.history.scrollRestoration = 'manual';
    window.addEventListener('pageshow', (event) => { if (event.persisted) restore(); });

    if (/^\d+$/.test(arrived.get('shop') ?? '')) {
        const pay = arrived.get('pay');
        window.location.replace(explore.dataset.shopLink.replace(/0$/, arrived.get('shop')) + (['to-go', 'in-person'].includes(pay) ? `?pay=${pay}` : ''));
    } else if (arrived.has('search') || arrived.has('group')) {
        input.value = (arrived.get('search') ?? '').slice(0, 80);
        choose(arrived.get('group') ?? '');
        document.getElementById('browse').scrollIntoView();
    } else if (!restore()) {
        show();
    }
}

// A shop's page: "‹ Explore" goes back to the same search and place, when that is where they came from.
const back = document.querySelector('[data-back-to-explore]');
if (back) {
    if (window.location.hash.endsWith(FROM)) {
        const part = window.location.hash.slice(1, -FROM.length);
        window.history.replaceState({ ...window.history.state, fromExplore: true }, '', window.location.pathname + window.location.search + (part ? `#${part}` : ''));
        if (part) document.getElementById(part)?.scrollIntoView();
    }
    back.addEventListener('click', (event) => {
        if (!window.history.state?.fromExplore || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey) return;
        event.preventDefault();
        window.history.back();
    });
}
