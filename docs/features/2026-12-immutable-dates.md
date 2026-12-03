[Home](../../README.md) > [Change log](../ChangeLog.md) > Immutable dates

# Immutable dates

**Status:** implemented.

doctrine/dbal 4.6 deprecated the mutable `date`, `datetime` and `time` types, so every entity date, query parameter
and date in `src/` and `tests/` is now a `DateTimeImmutable`. The SQL types are identical: there is no database change.

## Sessions

Sessions hold serialized entities: the logged-in user and their survey, and the state of any form wizard in progress.
Those written by the previous release hold `\DateTime`s, which can't be unserialized into the now immutable-typed
properties: without help, everyone logged in at the deploy would get a 500 on every request until their session
expired.

`App\Session\StaleDateTimeSessionHandler` (decorating the PDO session handler) upgrades them as they're read: it
rewrites each `\DateTime` as a `DateTimeImmutable` (`MutableDateTimeUpgrader`), checks the result unserializes, and
discards the session if not (logging the user out, with a warning giving the reason). It tags every session it writes
(`_immutable_dates|b:1;`, at the end), so each one is only upgraded once.

It's temporary: remove `src/Session/` and `tests/Session/` (and `tests/MySQL/SessionRollbackTest.php`) in the release
after this one. Sessions still tagged then decode the tag as an unused session key.

## Before deploying

`bin/console app:sessions:check-immutable-dates-upgrade` (read-only, run with this release's code against the live
database through the Cloud SQL proxy) reports how many stored sessions would be upgraded or discarded, and why. Run on
every 2025–26 production dump's sessions (695) and a live snapshot (15) in December 2026, none would be discarded.

## Rolling back

The previous release can't read sessions this one wrote, so anyone who used the site since the deploy would get a 500
until their session is deleted or expires. `bin/console app:sessions:rollback-cleanup` deletes them. The previous
release doesn't have it: run it from a checkout of this release, through the Cloud SQL proxy, with `DATABASE_URL`
pointing at the live database (the maintenance commands work the same way, from either release).

The cleanup has to run while nothing can still write such a session. A request that logs someone in moves their
session to a new ID, which PHP only saves when the request ends, so until then nothing can find it. That includes
requests on the previous release: one can log a user in to RoRo while the session still holds their domestic login
from this release, which the previous release can't read. So the site is put in maintenance mode for the cleanup.
There, every request apart from a few public pages gets the maintenance page before its session is touched, so no
login can run (`MaintenanceLockTest` checks this).

1. Turn on maintenance mode: `bin/console rfs:maintenance-mode:lock --force`, with no `--whitelist-ip`.
2. Move all traffic (both `default` and `admin`) back to the previous version.
3. Run the cleanup once straight away, with `--lock-timeout=0` so it skips sessions in use rather than waiting for them
   (it will probably ask to be run again: that's for step 6). The few public pages
   stay up in maintenance mode, and the home page reads the logged-in user, so until their session is deleted, a
   returning user gets a 500 there.
4. Stop the newer `admin` version (`gcloud app versions stop --service=admin <version>`): it uses manual scaling, where a
   request can run for up to 24 hours.
5. Wait 15 minutes, so that every request that started before maintenance mode has ended: automatic scaling ends
   requests after 10 minutes, and PHP then gets a short cleanup window. The previous `admin` version's requests can run
   longer, but can't move a session (admin has no logins of its own), and the cleanup's locking handles the rest.
   Meanwhile, a session saved by a request that was still running at step 3 can still give its user a 500 on the
   home page.
6. Run the cleanup. Repeat it until it succeeds.
7. Turn off maintenance mode: `bin/console rfs:maintenance-mode:unlock`.

The cleanup deletes each session under the same lock the app's session handler takes, so a request that has the
session open finishes writing it first, and the cleanup then deletes what it wrote. It searches again after each pass,
until a search finds nothing tagged. If a session vanished while it waited for it (moved to a new ID, which only
maintenance mode rules out), or sessions are still tagged after five passes (e.g. one stays locked beyond
`--lock-timeout`, 50 seconds by default), it exits with an error asking to be run again. Running it more than once is
harmless.

It deletes every session holding the tag, wherever it is: after the rollback, the previous release can still add to a
session whose login it can't read (e.g. a flash message), after the tag. SQL can't tell the tag apart from the same
text typed into a form, so an older session whose form text contains `_immutable_dates|b:1;` is deleted too: that user
is logged out and loses their unfinished step.
