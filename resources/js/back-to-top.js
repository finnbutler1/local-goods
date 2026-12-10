// Back to top: the one <a data-back-to-top> in each layout (components/back-to-top).
// Shown after about 1.5 screens of scrolling; the click moves focus to <main>
// (the skip link's target) as well as scrolling, and scrolls smoothly only
// when the person has not asked for less motion. While a phone menu sheet is
// open the page is locked (body is position: fixed, so scrollY reads 0) and the
// link is hidden; modal-menu.js also makes it inert with the rest of the page.
const link = document.querySelector('[data-back-to-top]');

if (link) {
    const SCREENS = 1.5;
    let queued = false;

    const update = () => {
        queued = false;
        const sheetOpen = document.body.style.position === 'fixed';
        link.hidden = sheetOpen || window.scrollY < window.innerHeight * SCREENS;
    };
    const queue = () => {
        if (!queued) {
            queued = true;
            requestAnimationFrame(update);
        }
    };

    window.addEventListener('scroll', queue, { passive: true });
    window.addEventListener('resize', queue, { passive: true });
    window.addEventListener('pageshow', queue);

    link.addEventListener('click', (event) => {
        event.preventDefault();
        const calm = window.matchMedia?.('(prefers-reduced-motion: no-preference)').matches;
        window.scrollTo({ top: 0, behavior: calm ? 'smooth' : 'auto' });
        document.getElementById('main')?.focus({ preventScroll: true });
    });

    update();
}
