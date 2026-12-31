# 0063. An encrypted database connection, checked at every deploy

**Status:** Accepted (Finn, 2026-12-30).

## Context

The app and its database are two machines on one private network. A connection between them should be encrypted, and the
app should know it is talking to its own database, not only that somebody answered.

## Decision

1. **In production the app connects to MySQL only with TLS**, and checks two things: that Amazon signed the server's
   certificate, and that the certificate has the server's name (`config/database.php`). The website, the scheduler and
   the migrations share that one setting.
2. **Amazon's root certificates are in the repo** (`resources/certs/rds-us-east-1.crt`, public: the
   us-east-1 bundle linked from "Using SSL/TLS to encrypt a connection to a DB instance" in Amazon's RDS guide). A test
   pins the file's fingerprint and fails five years before the first one ends (2061).
3. **The deploy connects before it migrates** (`app:check-production-config`). A missing or wrong certificate, a wrong
   server name or a wrong login stops it, and the running site is unchanged. The message never repeats the error's own
   words: they can hold the server's address and the login.
4. **One switch for an emergency:** `DB_TLS`, exactly `false`, in Beanstalk only. Anything else, a typing mistake too,
   means on. It doesn't stop a deploy. While it is off, Admin Home shows a warning, an alert email goes out, and the
   daily summary repeats it.
5. **Proof, read-only:** `database:check-connection` prints the login, the TLS version and the cipher, then tries once
   with a made-up certificate, which has to be refused. The Alerts page says how the website itself is connected.

## Rehearsed

With the real deploy script on a throwaway MySQL 8.4 that requires TLS. Each of these stopped it before a table was made:
another certificate, a missing certificate file, a certificate with another server's name, TLS switched off, a wrong
password. With the right certificate it migrated and finished. The whole test suite ran on that server too.

## Consequences

- If Amazon moves the database to another certificate authority, its root has to be in the file first.
- A database in another region needs that region's file.
- On a computer, in tests and in a sandbox (SQLite) nothing changes. `MYSQL_ATTR_SSL_CA` switches it on for a rehearsal.
