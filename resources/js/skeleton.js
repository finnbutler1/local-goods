// Loading state for an area that fills in after the page loads (a skeleton in
// the HTML, see components/skeleton.blade.php). The container gets aria-busy and
// one polite "Loading…" line; done() clears both and removes the skeleton.
// If nothing arrives in time, onTimeout() runs once. It only shows words and
// the person's own choices: it must never start the load again by itself.

export const LOADING_TIMEOUT_MS = 15000;

export function startLoading(container, { timeoutMs = LOADING_TIMEOUT_MS, onTimeout } = {}) {
    const status = document.createElement('p');
    status.className = 'sr-only';
    status.setAttribute('role', 'status');
    container.setAttribute('aria-busy', 'true');
    container.before(status);
    // Say it once, a tick after the live region exists, so it is announced.
    setTimeout(() => { if (container.getAttribute('aria-busy') === 'true') status.textContent = 'Loading…'; }, 50);

    let finished = false;
    const finish = () => {
        if (finished) return false;
        finished = true;
        clearTimeout(timer);
        container.removeAttribute('aria-busy');
        container.querySelectorAll('[data-skeleton], [data-checkout-loading]').forEach((el) => el.remove());
        status.remove();
        return true;
    };
    const timer = setTimeout(() => {
        if (finish()) onTimeout?.();
    }, timeoutMs);

    return { done: finish, get finished() { return finished; } };
}
