# 0066. Explore home and shop pages, and nobody's browsing is recorded

**Status:** Accepted (Finn, 2027-01-01). Release A of three. Releases B (opening hours, a shop's own words, real menus) and
C (photos) are not built; B's migration is shown to Finn first.

## Context

An employee signed in to one long page: balance, two forms, every shop, and the history. The first thing to see should be
where the credits can be spent. But a page for each shop makes a new kind of record possible: who looked at which shop.
That can say something private about a person, and it is their employer's program.

## Decision

### Four pages

| Page | What it is |
|---|---|
| `/explore` | The first page after signing in: what is waiting or just decided, search, kinds, pay again, new to you, every shop, a map |
| `/shops/{id}` | One shop: address, directions, menu, both ways to pay |
| `/pay` | The live pay code, or the payment just made, then where to pay |
| `/wallet` | Balance, waiting and decided payments, history, refund requests |

Employees and residents have the same four, each with their own words. The balance is in the top bar of every one. The
list works without the map and without JavaScript. A shop's page opens on Order to go if it has a menu, otherwise on Pay in
person. Any shop they can't use (another district, not live, suspended, closed, made up) gives the same "isn't available" page.

### The order is said, and can't be bought

"Kinds of shop take turns, then A to Z. No shop can pay to be higher." (`PlacesToSpend::ORDER`, on the page). "New to you" is at
most three shops in that order; "Pay in person again at" is the last three paid. Both come from the person's own payments only.

### What someone looks at or searches for is never recorded

| Where it could have been kept | What we do |
|---|---|
| Our database | Opening these pages writes nothing (`PrivatePagesTest` compares every table) |
| The search | Runs in the browser; the box has no name and no form. Back restores it from the tab's own history entry |
| The session's "previous page", and the page asked for before signing in | Only the kind of page (`PrivateStartSession`). The shop waits in the browser, after `#` |
| The web server's access log | "/shops/(not recorded)", with status and time (`.platform/nginx`) |
| The web server's error log | Off for these pages. A failure still shows as its status, and php-fpm's answer, in the access log |
| Beanstalk's health log | Keeps status and time in its exact format, with `/index.php` for every one of these pages (see the addendum) |
| Our error log and alerts | Error class, file, line and route name; never the address, message or person (`PrivatePages::log`) |
| The next request's referring address | `Referrer-Policy: no-referrer` on these pages |
| The Feedback form | Sends only the kind of page |
| Google Maps | Gets the shop's address when the link is pressed, and no referring page. Fictional shops have no link |

The nginx rule can't be a folder rule on its own: the site rewrites each request to `index.php`, and nginx logs in the place
where the request ends. So these pages have their own `location` that goes straight to php-fpm.
`tests/webserver/private-pages.mjs` proves it on a real nginx and php-fpm with a browser: without the rule it finds the shop in two
logs, with it in none.

**What we can't stop:** CloudFront counts requests for each address (its "Popular objects" report) even with logging off. It holds addresses
and counts, not people, for up to 60 days. Privacy says so. `/index.php/shops/12`, typed by hand, answers "not found" and isn't logged either (addendum).

### Old links

`/employee` stays for good (`OldWalletLinks`): emails already sent point to it. Old `?…` parts lead to the right page; old `#…`
parts are followed in the browser. Form addresses (`/employee/redeem`, `/employee/pay-code`) didn't change.

## Consequences

- A payment takes no more taps than before (counted on the built pages, in the milestone notes).
- We can't tell which shops people look at, so we can't report it to a shop, the BID or ourselves. That is the point.
- Finding a fault on a shop's page is a little harder: the log says what broke and where, not at which shop.
- A new page that shows what someone is looking at goes in `PrivatePages::PATHS` and in both nginx files.

## Addendum, 2027-01-02: shops first, and the health log

**Explore opens on shops.** On a 390 × 844 phone, with one payment waiting and one decided, the search, every kind and the first shop
show above the tab bar (`explore.spec.mjs`; in the sandbox, from below its banner). What waited for a person is one small card, two
lines at most, that links to the Wallet: "1 payment waiting · $4.25", "1 payment not approved · $6.50". Each outcome is named
(`PaymentsInShort`, in `PaymentStatus`'s words), so a refusal is as plain as an approval. The invitation to add a personal email
comes after the shops here, and stays at the top of the Wallet. "Pay in person again at" and "New to you" are one row that slides sideways.

**The Map button is beside the count,** and the map shows the same shops as the list after a search or a kind. Back opens it again if it was
open. With more than 20 shops it has no line through every stop, a name without room shows when its stop is pointed at, and a press opens the
nearest stop. With 100 shops on a phone the stops are still close together: searching first thins them out.

**Beanstalk's health log.** `access_log` inside a location replaces the server's own, so our rule writes both logs again. The health
log gets Beanstalk's exact format, with `/index.php` where the address goes. That is what every other page's line says too, because that is
where the site's rewrite ends. Writing `$uri` there would have put the shop's number in it. `tests/webserver/private-pages.mjs` uses the live
format and compares both runs, with a failing page, php-fpm stopped, a slow page and one left early: the same pages, results and order.
`/index.php/shops/12` used to open the page and put the number in every log; now it answers 404 and is logged like the others.

## Not done

Opening hours, shop descriptions, real menus, photos, saved shops, "near me".
