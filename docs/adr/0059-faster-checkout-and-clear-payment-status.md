# 0059. Faster checkout and clear payment status

**Status:** Accepted (Finn, 2026-12-29). Being built on branch `faster-checkout`. Not deployed.

## Context

Paying in person (ADR 0026) took 9 taps, plus 6 characters typed by the shop. The employee: tab, list, shop, Next, + on an
item (or the amount box), Get pay code. The shop: code box, 6 characters, Check code, Confirm payment.

The audit also found:

- Nobody was told when a waiting payment was decided.
- A code confirmed in its last seconds could say "expired, nothing was charged" while it was still being checked.
- A payment the AI held read differently from one over the dollar limit, so the words gave the AI away.
- The wallet's history showed staff names and "(no purchase happened)".
- A lost connection was silent.

## Decision

### The shop scans the employee's phone

Not a sign at the counter. A scan carries the shop, amount and items; a sign would save only choosing the shop, needs a
camera on every employee's phone, and can be covered by a fake one.

- **The QR code** holds the text `LG:` and the same 6 characters. It isn't a web address, so another scanner app opens
  nothing and no address with a code reaches our logs.
- **The same path.** A scan is sent to the same lookup route as typing, then a person checks the amount and presses
  Confirm. One use, 10 minutes, five wrong codes a minute, the fraud check, the dollar limits, suspended shops and initials
  all apply as before. A scan never confirms by itself.
- **The typed code stays**, next to the scanner.

### One page may use the camera

`/merchant/counter`. Every other page still answers `camera=()`. The camera starts only when the shop presses Scan code. It
stops after a scan, after 60 seconds, when the page is hidden and when the page is left. Pictures are read in memory: never
saved, never sent. Pages that end before our security step (a 404) now say `camera=()` too. The page doesn't reload between customers, because a phone may ask for the camera again after a reload.

### "Approved" is true

The counter says "Hand over the order" only from the saved payment. If the connection drops, the screen says it doesn't know
yet and asks for the result. Pressing Confirm again shows the real result: the code is its own one-time key (ADR 0052).
`App\Support\CounterStage` works out each step from the saved pay code, not from what the browser thinks. A result leaves the
screen after two minutes, so an old one can't be taken for the next customer's.

### One place writes every status

`App\Support\PaymentStatus`: what happened, whether anything was charged, what happens next, for the employee and the shop.

**Why a payment waited is shown only to the people who decide** (a BID or platform admin, on Fraud Review). The employee,
the shop, emails, exports, page source and judges get the same words whether the AI or the dollar limit stopped it. This
replaces the part of ADR 0053 that told the employee and shop when it was only the limit. The notice before paying, that
larger payments may wait, stays. When credits go back to the employer, the employee is told so, without a reason.

### Timing

Three empty columns on `pay_codes` (`2026_12_31_000001_add_pay_code_timings`): when the shop first opened the code, scanned
or typed, and how long Confirm took. How a code was entered is never sent to the AI.

Target: under 10 seconds with the wallet and the counter page open and the price known, until both screens show the result.
`payments:timings` (read-only) reports the real times on live, also for past pay codes: Confirm's time was already saved to
the second. In 20 browser runs with a stand-in AI that answers at once, the app's own part took 2.5 seconds, 1.9 of them the
wallet's wait to ask again. The fraud check's own time may be most of the rest. Its time limit doesn't change here: a shorter one would hold more honest payments.

### Libraries

- `qr` 0.7.2 (reads the picture in the browser): exact version, no dependencies, in `dependencies` so `npm audit` covers it.
  Only `resources/js/qr-reader.js` uses it, so it can be replaced there (it has one maintainer), and it loads only when Scan
  code is pressed. If it won't load or finds nothing, the page says to type the code, and typing never needs it.
- `bacon/bacon-qr-code` 3.1.1 (draws it on the server): already here for two-step sign-in; now listed and pinned.

## What it doesn't do

- Someone can still show a photo of another customer's code at the same shop, for the same amount, before it is used. The
  shop sees the initials and amount, and the real owner's screen changes at once. Typed codes have this today.
