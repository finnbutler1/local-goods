# Setting up alerts (ADR 0055)

Do this once, after the deploy with ADR 0055 is live. About 45 minutes. Each step is one click or one field.
AWS moves its buttons now and then: if a name differs a little, pick the closest one.

**Your region:** use the one your Beanstalk environment is in (top right of the AWS console). Only step C9 uses another.

## A. Tell the site where to send alerts

1. Open **Elastic Beanstalk** → **Environments** → your environment.
2. Click **Configuration**.
3. At **Updates, monitoring, and logging**, click **Edit**.
4. Scroll to **Environment properties** and click **Add environment property**.
5. Name: `ALERT_EMAIL`. Value: the email address where you want alerts.
6. Check that `MAIL_MAILER` is there with the value `ses`. Change nothing else.
7. Click **Apply** and wait for green (a few minutes).
8. Open `https://uselocalgoods.com/health`. After up to ten minutes the first two lines should be as below. The
   third says `alert email ok` only after an alert has really been sent, so do step 9 and look again:
   ```
   site ok
   scheduler ok
   alert email ok
   ```
9. Sign in as the platform admin, open **Alerts**, press **Send a sample alert**, and check your inbox and spam.

## B. A list for AWS's own emails (SNS)

1. Open **Simple Notification Service (SNS)** in your region.
2. Click **Topics** → **Create topic**.
3. Type: **Standard**. Name: `local-goods-alarms`. Click **Create topic**.
4. Click **Create subscription**.
5. Protocol: **Email**. Endpoint: your email address. Click **Create subscription**.
6. Open the email from AWS and click **Confirm subscription**. Without this, nothing arrives.

## C. Alarms (CloudWatch)

For each row: **CloudWatch** → **All alarms** → **Create alarm** → **Select metric**, find the metric, tick it, **Select
metric**. Then:

1. Set **Statistic** and **Period** from the table.
2. **Threshold type**: Static. Set Greater or Lower and the number from the table.
3. Open **Additional configuration**. **Datapoints to alarm**: from the table.
4. **Missing data treatment**: **Treat missing data as ignore (maintain the alarm state)**, except C2 and C3, as noted.
   This is what keeps a normal restart, when the database reports nothing for a few minutes, from alarming.
5. Click **Next**. **In alarm** → **Select an existing SNS topic** → `local-goods-alarms`.
6. Click **Add notification**, choose **OK**, same topic. That is the "fixed" email.
7. Click **Next**, type the name, **Next**, **Create alarm**.

| | Name | Where to find it | Exact metric name | Statistic | Period | Alarm when | Datapoints |
|---|---|---|---|---|---|---|---|
| C1 | `server-cpu-high` | EC2 → By Auto Scaling Group | `CPUUtilization` | Average | 5 minutes | Greater than `80` | 3 of 3 |
| C2 | `server-check-failed` | EC2 → By Auto Scaling Group | `StatusCheckFailed` | Maximum | 5 minutes | Greater than or equal to `1` | 2 of 2 |
| C3 | `site-unhealthy` | ElasticBeanstalk → Environment Metrics | `EnvironmentHealth` | Maximum | 5 minutes | Greater than or equal to `20` | 2 of 2 |
| C4 | `database-memory-low` | RDS → DBInstanceIdentifier → `local-goods-db` | `FreeableMemory` | Average | 5 minutes | Lower than `83886080` (80 MB) | 3 of 3 |
| C5 | `database-disk-low` | RDS → same | `FreeStorageSpace` | Average | 5 minutes | Lower than `5368709120` (5 GB) | 3 of 3 |
| C6 | `database-cpu-high` | RDS → same | `CPUUtilization` | Average | 5 minutes | Greater than `80` | 3 of 3 |
| C7 | `database-connections-high` | RDS → same | `DatabaseConnections` | Maximum | 1 minute | Greater than `40` | 5 of 5 |
| C8 | `database-cpu-borrowed` | RDS → same | `CPUSurplusCreditBalance` | Average | 5 minutes | Greater than `50` | 12 of 12 |
| C9 | `site-errors` | **Region us-east-1.** CloudFront → Per-Distribution Metrics | `5xxErrorRate` | Average | 5 minutes | Greater than `5` | 2 of 2 |

Notes:

- **C2 and C3:** choose **Treat missing data as missing** (the default).
- **C1 and C2:** pick the group with your environment's name, not one server: a deploy can replace the server.
- **C3:** needs Enhanced health. If `EnvironmentHealth` isn't listed, skip C3; UptimeRobot covers the same.
- **C9:** first switch the region (top right) to **US East (N. Virginia) us-east-1** and do section B there too, with the
  same names: an alarm can only use a topic in its own region. With few visitors, one bad request can be over 5%.
  If it alarms for nothing, change the datapoints to 3 of 3.

Why these numbers (graphs of 2026-12-12 to 12-26):

- **Free memory** never went under 140 MB, so 80 MB for 15 minutes is far from normal.
- **Free storage** is about 19.5 GB and flat. 5 GB leaves weeks to act.
- **CPU** is about 4%. The peak of 26% on December 20 would not have alarmed.
- **Connections** stayed near 0. This server's real limit works out at about 60 to 85 (AWS sets it from memory:
  memory in bytes ÷ 12,582,880; 1 GiB gives 85, a little less after the system's share). So 40 is safely below, and five
  minutes in a row above 40 is not a restart. **To see the exact limit:** RDS → **Parameter groups** → your group →
  search `max_connections`. If it shows a plain number instead of the formula and that number is under 55, use 70% of it.
- **Credits:** we do not alarm on `CPUCreditBalance` under 100. AWS clears saved credits when a database stops, and it
  earns only 12 an hour, so that alarm would be on for about 8 hours after each stop and start. `CPUSurplusCreditBalance`
  says the same thing better: it rises only when the database has used up its credits and is borrowing, which can cost
  money. It has been 0 for the two weeks.

**Check one alarm:** open `database-disk-low` → **Edit** → set the number to `53687091200` (50 GB) → **Update alarm**. An
email should come within about 20 minutes. Then **Edit** it back to `5368709120`; the "OK" email follows.

## D. Database events from RDS

1. Open **RDS** → **Event subscriptions** → **Create event subscription**.
2. Name: `local-goods-db-events`. Target: **ARN**, topic `local-goods-alarms`.
3. Source type: **Instances**. Choose **Select specific instances** → `local-goods-db`.
4. Event categories: **Select specific event categories** → **failure**, **low storage** and **maintenance**.
5. Click **Create**. Maintenance emails can come after an AWS update; those need nothing from you.

## E. The outside check (UptimeRobot)

1. Go to `https://uptimerobot.com` and make a free account with the same email address. Confirm it.
2. Click **New monitor** (or **Add new monitor**).
3. Monitor type: **Keyword**.
4. URL: `https://uselocalgoods.com/health`. Name: `Site`.
5. Keyword: `site ok`. Alert when the keyword **does not exist**.
6. Interval: **5 minutes**. Tick your email. Click **Create monitor**.
7. Do 2 to 6 again with the name `Scheduler` and the keyword `scheduler ok`.
8. And again with the name `Alert email` and the keyword `alert email ok`.
9. All three should turn green within ten minutes.

If the whole site is down, all three email you. If only "Alert email" does, the site works but can't send alerts.
Never give UptimeRobot a password or any other page.

## What it costs

- CloudWatch: the first 10 alarms are free, and this makes 9. SNS and Amazon SES: cents a month at this volume.
- UptimeRobot: free. No new budget alarm: you already have one.

## Turning it off

Remove `ALERT_EMAIL` in Beanstalk. No alert email goes out; problems are still listed on **Alerts**. `/health` then says
`alert email off`, so pause that monitor in UptimeRobot.
