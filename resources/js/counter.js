// The counter page (ADR 0059): scan or type a code, confirm, next customer,
// without a reload. The server decides what each step says; this only shows
// it. "Hand over the order" is never written here: it comes with a saved
// payment, or not at all.
//
// The camera: starts only when Scan code is pressed. Its picture is drawn on a
// canvas that is never put on the page, read here, and overwritten by the
// next one. Nothing about it is saved or sent, only the 6 characters.
//
// Reading the code is qr-reader.js, loaded only for a scan. If it fails, or
// can't read a dirty screen, typing the code always works.

const root = document.querySelector('[data-counter]');
const stageBox = root.querySelector('[data-counter-stage]');
const live = root.querySelector('[data-counter-say]');
const LOST = "No connection. Don't take payment again yet. Still checking…";
const NOT_REACHED = "That didn't get through. Press Confirm payment again. It can't charge twice.";
const CAMERA_MS = 60_000;
const READ_EVERY_MS = 120;
const PICTURE = 480;
const HINT_MS = 10_000;
const NO_SCANNER = "Scanning isn't working right now. Type the code instead.";

const say = (text) => { live.textContent = ''; setTimeout(() => { live.textContent = text; }, 50); };
const current = () => stageBox.querySelector('[data-stage]')?.dataset.stage;

// The server's own page part (merchant/partials/counter-stage.blade.php), where
// Blade has escaped every name. The one place a script puts markup on a page (XssNamesTest).
const swapStage = (html) => stageBox.replaceChildren(...new DOMParser().parseFromString(html, 'text/html').body.childNodes);

const message = (text) => {
    const line = stageBox.querySelector('[data-stage-message]');
    if (!line) return;
    line.hidden = !text;
    if (line.textContent !== text) line.textContent = text;
};

// ---- The camera

let stream = null;
let timers = [];
let asked = 0;   // a camera allowed after Stop or a page change is turned straight off again

const turnOff = (video) => {
    asked += 1;
    timers.forEach(clearTimeout);
    timers = [];
    stream?.getTracks().forEach((track) => track.stop());
    stream = null;
    const view = video ?? stageBox.querySelector('[data-scan-video]');
    if (view) view.srcObject = null;
};

const scanControls = (on) => {
    stageBox.querySelector('[data-scan-view]')?.toggleAttribute('hidden', !on);
    stageBox.querySelector('[data-scan-start]')?.toggleAttribute('hidden', on);
};

const stopScan = (text = '', focusStart = true) => {
    turnOff();
    scanControls(false);
    if (text) message(text);
    if (focusStart) stageBox.querySelector('[data-scan-start]')?.focus();
};

/** Scanning can't be used: the cursor goes to the typed code. */
const typeInstead = (text) => {
    stopScan(text, false);
    stageBox.querySelector('#pay_code')?.focus();
};

const startScan = async () => {
    turnOff();
    message('');
    const mine = asked;
    const video = stageBox.querySelector('[data-scan-video]');
    let readPayCode;
    try {
        ({ readPayCode } = await import('./qr-reader.js'));
    } catch {
        // Before the camera is asked for: no point turning it on.
        if (mine === asked) typeInstead(NO_SCANNER);
        return;
    }
    if (mine !== asked) return;
    let given;
    try {
        given = await navigator.mediaDevices.getUserMedia({ audio: false, video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } } });
    } catch (error) {
        if (mine === asked) {
            typeInstead(error?.name === 'NotAllowedError'
                ? 'The camera is blocked for this page. Allow it in your browser, or type the code instead.'
                : "The camera didn't start. Type the code instead.");
        }
        return;
    }
    if (mine !== asked || document.hidden) {
        given.getTracks().forEach((track) => track.stop());
        return;
    }
    stream = given;
    video.srcObject = given;
    scanControls(true);
    stageBox.querySelector('[data-scan-stop]').focus();
    say('Camera on. Point it at the code.');
    timers.push(setTimeout(() => stopScan('The camera turned off after a minute. Press Scan code to try again.'), CAMERA_MS));
    given.getVideoTracks()[0].addEventListener('ended', () => { if (stream === given) stopScan('The camera stopped. Press Scan code to try again.'); });
    timers.push(setTimeout(() => { if (stream === given) message("Can't read it? Turn up the phone's brightness, or type the code below."); }, HINT_MS));
    await video.play().catch(() => {});

    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = PICTURE;
    const picture = canvas.getContext('2d', { willReadFrequently: true });
    const read = () => {
        if (stream !== given) return;
        const side = Math.min(video.videoWidth, video.videoHeight);
        if (side > 0) {
            picture.drawImage(video, (video.videoWidth - side) / 2, (video.videoHeight - side) / 2, side, side, 0, 0, PICTURE, PICTURE);
            const { code, other } = readPayCode(picture.getImageData(0, 0, PICTURE, PICTURE));
            if (code) {
                picture.clearRect(0, 0, PICTURE, PICTURE);
                stopScan('', false);
                lookUp(code);
                return;
            }
            if (other) message("That isn't a Local Goods pay code. Ask the customer to open Pay in person.");
        }
        timers.push(setTimeout(read, READ_EVERY_MS));
    };
    read();
};

document.addEventListener('visibilitychange', () => { if (document.hidden && stream) stopScan('The camera turned off. Press Scan code to try again.', false); else if (document.hidden) turnOff(); });
window.addEventListener('pagehide', () => stopScan('', false));

// ---- What the page shows

let round = 0;   // counts what was shown, so a late answer never replaces a newer step
const show = ({ html }, text = '') => {
    round += 1;
    turnOff();
    swapStage(html);
    const paid = stageBox.querySelector('[data-pay-result-id]')?.dataset.payResultId;
    if (paid) document.dispatchEvent(new CustomEvent('lg:own-sale', { detail: paid }));   // no "new sale" pop-up for it here
    prepare();
    if (text) message(text);
    (text && current() === 'ready' ? stageBox.querySelector('#pay_code') : stageBox.querySelector('[data-stage-heading]'))?.focus();
};

const prepare = () => {
    if (navigator.mediaDevices?.getUserMedia) stageBox.querySelector('[data-scan]')?.removeAttribute('hidden');
    if (current() === 'checking') wait();
};

const send = (form, body = new FormData(form)) => fetch(form.action, { method: 'POST', body, headers: { Accept: 'application/json' }, credentials: 'same-origin' });

const now = async () => {
    const stop = new AbortController();
    const slow = setTimeout(() => stop.abort(), 8000);
    try {
        const response = await fetch(root.dataset.counterNow, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: stop.signal });
        if (response.status === 401 || response.status === 419) window.location.reload();
        if (!response.ok) throw new Error('no answer');
        return await response.json();
    } finally {
        clearTimeout(slow);
    }
};

/** The form's own answer. A refusal (422) says why, over whatever the server says the page is now. */
const settle = async (response, at = round) => {
    if (round !== at) return true;
    if (response.status === 401 || response.status === 419) {
        window.location.reload();
        return true;
    }
    if (response.ok) {
        show(await response.json());
        return true;
    }
    if (response.status === 422) {
        const why = Object.values((await response.json()).errors ?? {})[0]?.[0] ?? '';
        show(await now(), why);
        return true;
    }
    if (response.status === 429) {
        idle();
        message('Too many tries. Wait a minute and try again.');
        return true;
    }
    return false;
};

const labels = new WeakMap();
const idle = () => stageBox.querySelectorAll('button').forEach((button) => {
    button.disabled = false;
    if (labels.has(button)) button.replaceChildren(...labels.get(button));
    labels.delete(button);
});

const busy = (button, text) => {
    stageBox.querySelectorAll('button').forEach((other) => { other.disabled = true; });
    if (button) {
        labels.set(button, [...button.childNodes]);
        button.replaceChildren(text);
    }
    say(text);
};

// ---- Confirm: the truth comes from the server, whichever answer arrives first

let waiting = 0;
/** Ask how the payment stands until it is settled. After Confirm the page may still say "review": then it never got there. */
const wait = async (delay = 1000) => {
    const mine = ++waiting;
    let failures = 0;
    let notThere = 0;
    const alive = () => mine === waiting;
    while (alive()) {
        await new Promise((r) => setTimeout(r, delay));
        if (!alive()) return;
        try {
            const answer = await now();
            if (!alive()) return;
            failures = 0;
            delay = 1000;
            if (answer.stage === 'checking') {
                notThere = 0;
                if (current() !== 'checking') swapStage(answer.html);
                message("Checking. Don't hand over the order yet.");
            } else if (answer.stage === 'review') {
                // Twice in a row, in case Confirm is still on its way.
                if (++notThere > 1) {
                    waiting += 1;
                    show(answer, NOT_REACHED);
                }
            } else {
                waiting += 1;
                show(answer);
            }
        } catch {
            failures += 1;
            delay = 2000;
            if (failures > 1) {
                if (current() === 'review') idle();   // Confirm again is safe: it shows the real result
                message(LOST);
            }
        }
    }
};

const confirmPayment = async (form, button) => {
    busy(button, 'Checking…');
    message(form.dataset.busy);   // "Don't hand over the order yet", large, until there is an answer
    const mine = ++waiting;
    const at = round;
    // A slow check: also ask on the side, in case this answer is lost on the way back.
    const slow = setTimeout(() => { if (mine === waiting) wait(); }, 8000);
    try {
        const response = await send(form);
        if (!(await settle(response, at))) throw new Error('no answer');
        waiting += 1;
    } catch {
        // Already waiting on the side, or start now.
        if (mine === waiting) {
            message(LOST);
            wait(500);
        }
    } finally {
        clearTimeout(slow);
    }
};

const lookUp = async (code) => {
    const form = stageBox.querySelector('[data-counter-typed]');
    if (!form) return;
    const body = new FormData(form);
    body.set('pay_code', code);
    body.set('by', 'scan');
    await plain(form, null, body);
};

const plain = async (form, button, body) => {
    busy(button, form.dataset.busy);
    try {
        if (await settle(await send(form, body))) return;
    } catch { /* said below */ }
    idle();
    message('No connection. Nothing was charged. Try again.');
};

stageBox.addEventListener('submit', (event) => {
    const form = event.target;
    if (form.hasAttribute('data-counter-leaves')) return;   // an ordinary page
    event.preventDefault();
    const body = new FormData(form);
    if (form.hasAttribute('data-counter-confirm')) confirmPayment(form, event.submitter);
    else plain(form, event.submitter, body);
});
stageBox.addEventListener('click', (event) => {
    if (event.target.closest('[data-scan-start]')) startScan();
    else if (event.target.closest('[data-scan-stop]')) stopScan();
});
stageBox.addEventListener('keydown', (event) => { if (event.key === 'Escape' && stream) stopScan(); });

prepare();
root.setAttribute('data-counter-ready', '');
