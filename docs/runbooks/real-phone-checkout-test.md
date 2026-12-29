# Checkout test on real phones (ADR 0059)

Do this once after the deploy, on the live site. About 30 minutes. You need an iPhone and an Android phone. It is all test
mode: no real money. Automated tests can't check any of this.

**Set up**
1. On phone A open uselocalgoods.com, log in as the **demo employee** and open the wallet.
2. On phone B log in as the **demo merchant (Farragut Grind)** and tap **Counter**.
3. Use small, different amounts ($1.10, $1.20, …) so you can tell payments apart. Do every row, then swap the phones.

**For each payment:** wallet → "Pay in person again at Farragut Grind" → amount → Get pay code. Counter → Scan code → check the
amount → Confirm payment. Hand over only when it says **"Hand over the order."**

| # | Try this | It should | iPhone scans | Android scans |
|---|---|---|---|---|
| 1 | Normal light, 5 payments. Time each from tapping the shop's name to both screens showing the result | Take under 10 seconds. Write the times down | | |
| 2 | Employee's brightness at the lowest | Scan, or after 10 seconds suggest more brightness or typing | | |
| 3 | Glare: a lamp or window reflecting on the employee's screen | Scan when tilted, or suggest typing | | |
| 4 | Dirty or cracked: smear the screen, then put a thin strip of tape over one edge of the code | Scan, or suggest typing. Never show a wrong amount | | |
| 5 | Press Scan code and **refuse** the camera | Say the camera is blocked, with the cursor in the code box. Typing the code pays | | |
| 6 | Press Scan code, then switch to another app and back | Camera light off. Scan code can be pressed again | | |
| 7 | Employee: get a code, then airplane mode on. Shop scans it | The payment works. The wallet says "No connection. We don't know the result yet." Airplane mode off: it shows the result | | |
| 8 | Shop: airplane mode on, **then** press Confirm payment | Say "No connection. Don't take payment again yet." Never say "Hand over the order." Airplane mode off: it shows what really happened, or says to press Confirm again | | |
| 9 | Shop: press Confirm payment, **then** airplane mode on at once | The same. After you press Confirm again, there is **one** payment in Sales and payouts | | |
| 10 | Dark mode on both phones, one payment | Everything readable. The QR code is still dark on white | | |
| 11 | A payment of $51 | Both say "Waiting for a person". On the counter press **Cancel this payment**: the credits come back | | |

**To allow the camera again after row 5**
- iPhone (Safari): tap the page menu in the address bar → Website Settings → Camera → Ask. Reload.
- Android (Chrome): tap the icon left of the address → Permissions → Camera → Allow. Reload.

**Stop and tell Claude if** "Hand over the order" shows without a payment in Sales and payouts, one payment shows twice, an amount
is wrong, the camera light stays on, or typing a code fails.

**Afterwards** note the date, phone models, browser versions, your times and anything that failed:

| Date | iPhone / iOS | Android / version | Middle time | Slowest | What failed |
|---|---|---|---|---|---|
| | | | | | |

Then open a session on the server (AWS console → **Systems Manager** → **Session Manager**), run this, and send Claude the numbers.
It only reads: `sudo /var/app/current/scripts/artisan-as-webapp.sh payments:timings`. If the check often takes over 10 seconds, we look at options
together. Don't change its time limit.
