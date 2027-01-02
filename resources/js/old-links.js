// Old wallet links (ADR 0066, App\Support\OldWalletLinks). The part of an
// address after # never reaches a server, so it is used for what we don't want
// to know: which shop, or what someone searched for.
const hash = window.location.hash.slice(1);

// 1. A part of the old page that is now on another page: data-old-links = {"history": "https://…"}.
const page = document.querySelector('[data-old-links]');
if (page && hash !== '' && !document.getElementById(hash)) {
    const moved = JSON.parse(page.dataset.oldLinks)[hash];
    if (moved) window.location.replace(moved);
}

// 2. Someone who had to sign in first: the sign-in form carries "shop=12",
// "search=…" or a part of the old page ("history") on to the next page, and browsers keep it over the redirects.
if (['/login', '/two-factor-challenge'].includes(window.location.pathname) && /^(shop=\d+|search=|group=|(history|recent-heading|waiting-heading|decided-heading|browse|pay|redeem|wallet-tabs)$)/.test(hash)) {
    document.querySelectorAll('form[method="post" i]').forEach((form) => {
        if (new URL(form.action).origin === window.location.origin) form.action = form.action.split('#')[0] + '#' + hash;
    });
}
