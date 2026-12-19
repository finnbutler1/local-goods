# 0048. An unclear answer from Stripe is never a refusal

**Status:** Accepted, implemented (2026-12-18). Deployed in `d151090`, checked on live 2026-12-19.

Replaces the retry rules in [0016](0016-fraud-detection-gates-stripe-transfers.md),
[0028](0028-refunds-and-corrections.md) and [0034](0034-two-separate-stripe-balances.md)
(when a new idempotency key may be used). Everything else in them stands.

## Context

Merchant payouts, sweeps to Local Goods Operating, card refunds and refund reversals
each had their own copy of "send to Stripe safely". An internal audit (2026-12-18) found
that all of them could read some unclear answers as refusals, and so could send the same
money again. This was found with a fake Stripe, in test mode. No real money is involved.

## Decision

One rule for every sender (`StripeSendKey`):

- **Only a clear refusal counts as refused:** HTTP 400, 402, 403 or 404, and not about the
  idempotency key or a rate limit (`StripeSdkGateway::failure`). Anything else, including
  "in progress", timeouts, lost connections and Stripe errors, means the outcome is unknown.
- **Unknown keeps its key** and stays pending (payouts, sweeps) or processing
  (corrections), with a reason a person can read.
- **Look before sending again.** Stripe is asked what it already has for the item, under any
  attempt's key, reading every page. Found: it is recorded (corrections still wait for the
  signed webhook). Not found: it is sent. Can't look: nothing is sent.
- **A new key only after a clear refusal and a lookup that finds nothing** (Finn's decision).
  Stripe replays a stored refusal while it remembers the key, so a payout refused for a low
  balance could otherwise never go through.
- **One request at a time.** A row is claimed under a lock. Another request leaves it alone for
  5 minutes, longer than Stripe's timeouts with the library's one retry.
- **A result is saved only if the row is still in the state that request claimed**, so a late
  error can't undo a success.
- **A sweep's money comes back to the ledger only** after a clear refusal and an empty lookup.
- **Closing a failed correction** asks Stripe first. If the refund exists, it can't be closed.
- **Webhooks settle** a payout marked failed and a pending sweep.

If money were ever sent twice, it is flagged and never written to the ledger:

- The quick and full solvency checks compare each sweep with its own ledger lines, and a
  disagreement blocks further sweeps.
- A second transfer is logged as critical and fails the full solvency check until it is reversed.
- Reconciliation names any second transfer, sweep, refund or reversal.

## Consequences

- No migration: "unknown" uses the statuses and columns that already exist.
- A retry makes one extra read-only Stripe call. If a server stops mid-request, that one item
  waits up to 5 minutes before Retry sends it.
- A demo purchase with an unclear answer now stays pending instead of being cancelled.
- Tests use a fake Stripe. Stripe's real timing is not tested.
- Reconciliation still reads at most 300 of each kind of Stripe object, and only when someone
  opens it.
