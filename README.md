# IMAP-Cleaner
A php-based commandline tool that helps in cleaning up full IMAP mailboxes.

## Demo
[![asciicast](https://asciinema.org/a/9fuKc7cVRiAYzzMNkWsFWiLhb.svg)](https://asciinema.org/a/9fuKc7cVRiAYzzMNkWsFWiLhb?autoplay=1&speed=1.5)

## Development and testing

Use Docker with Compose v2. No host PHP installation or personal IMAP account
is required. From the project root run

```sh
./dev-test.sh
docker compose run --rm dev composer analyse
docker compose run --rm dev composer check-style
```

The script rebuilds the dev image from the working tree, installs the locked
dependencies and runs PHPUnit. Each run starts a disposable Dovecot server
listening only on the container's loopback interface. Its TLS certificate is
generated and trusted inside that container. No host directories are mounted.
The tests reset only the synthetic account in `tests/fixtures/account.ini`.
They exercise the CLI, rule files, vCards, IMAP moves and the HTTP dashboard.

For manual testing, build and start the current working tree, including
uncommitted edits. Compose replaces the container and preserves the synthetic
mailbox, rules and database in its named `cleaner-demo` volume. The first
start populates it with four messages. Visit [the dashboard](http://127.0.0.1:8080) and check
the version badge against the CLI. The local demo password is `cleaner-demo`.

```sh
docker compose up -d --build --force-recreate dev
docker compose exec dev php imap-cleaner.php --version
```

Stop the demo with `docker compose down`. Only use `docker compose down -v`
if you intend to delete the demo volume and all its data. A previously started one-off
`docker compose run --service-ports` container must be stopped separately
if it still occupies port 8080.

For manual tests, run `docker compose run --rm dev sh`. Inside the container
use `php tests/seed.php` to reset and populate the mailbox, then try
`php imap-cleaner.php mailbox:list -c tests/fixtures/account.ini` or
`php imap-cleaner.php mailbox:continuousCleaner -c tests/fixtures/account.ini -i`.
Rebuild after editing files. With local PHP 8.5 and dependencies installed,
`composer format` applies PSR-12 to the working tree. Changes made inside
a disposable container disappear when it exits.

The worker uses IMAPEngine over verified TLS for UID operations. It needs
IMAP MOVE to move mail. Age-based cleanup requires UIDPLUS for targeted
UID EXPUNGE. IMAP4rev2 includes both features. Missing capabilities stop
the corresponding operation. PECL imap is still used for folder listing,
MIME decoding and test setup.

The root production Dockerfile still targets PHP 7.3
and cannot build this development version. See [the roadmap](ROADMAP.md).

## Classification and decisions

`Worker/MailboxScanner` runs one scan against a selected `Imap/ImapClient`.
`Mail/HeaderParser` converts raw headers to a `Message` with a normalized
`MailAddress`. `Classification/Classifier` returns the matching rule or null.
Whitelist takes precedence over graylist, then blacklist. Within one list,
an exact sender wins over a domain, followed by the most specific wildcard.

`Decision/Decision::options()` produces the allowed choices for a sender.
The console maps their IDs to labels. `DecisionService::process()` accepts
an optional choice ID, checks that the choice still applies, saves any rule
and moves the message when required. An unmatched sender without a choice
goes to review. `spam:once` moves only that message. Dry runs skip all writes
to rules, mail and counters.

## SQLite storage and migration

The first writable scan imports each account's `.list`, `.domains` and
`.vcf` files and the monthly JSON files under `data/statsDB/<email>/`.
The account key consists of server, port and email address. Credentials
remain in the INI file. Create the three list directories before importing.
A failed import rolls back the transaction. Invalid individual rules are
skipped. A dry run uses existing SQLite rules or reads legacy lists if the
account is new. It still updates `data/status.json`.

Each scan reloads rules from SQLite. Interactive choices are saved there
immediately. The original source files stay unchanged. After editing a
source file, run the import command explicitly. It merges rules, retains
their origins and replaces the imported totals for each supplied month.
Removing a line from a file does not delete a stored rule. Daily counts
take precedence over legacy monthly sums. Worker counts are separate.
Messages are identified by account, folder, UIDVALIDITY and UID. Repeated
scans of the same unread message with the same verdict count only once.

The default database is `data/cleaner.sqlite`. Set `IMAP_CLEANER_DB` to
choose a different file. Relative paths resolve from the project root.
Run these commands from the project root with PHP 8.5 and PDO SQLite.

```sh
php imap-cleaner.php storage:import -c config/config.ini
php imap-cleaner.php storage:export -c config/config.ini data/export
php imap-cleaner.php storage:backup data/backup.sqlite
IMAP_CLEANER_DB=data/restored.sqlite php imap-cleaner.php storage:restore data/backup.sqlite
```

Export writes the selected account's rules as lists and domains into a new
directory. Backup takes a consistent SQLite snapshot of all accounts,
including statistics and recorded events. Protect these files as private
mailbox data. Backup and restore require a new filename in an existing
directory. Stop the worker before switching databases. To use the restored
copy, start the worker with `IMAP_CLEANER_DB=data/restored.sqlite` and the
same external INI file. Keep the original until the restored data is verified.

Run the server-independent tests from a built development image without
starting the Dovecot entrypoint.

```sh
docker compose run --rm --entrypoint vendor/bin/phpunit dev tests/DecisionTest.php tests/RulesTest.php tests/StabilityTest.php tests/MailboxScannerTest.php tests/PersistenceTest.php
```

## CLI commands

- `mailbox:list` lists folders and message counts.
- `mailbox:cleanup <email> <mailbox> --age="1 year"` deletes older messages
  after confirmation. Messages already marked for deletion are excluded.
- `mailbox:continuousCleaner` monitors unread messages.

## Review queue in the browser

Open [Review queue](http://127.0.0.1:8080/#reviews) after starting the demo.
Use the separate web password `cleaner-demo` for the local fixture only.
To add four synthetic messages without resetting the running demo, run
`docker compose exec dev php tests/add-reviews.php` and wait for the next scan.
Two senders share a domain and a third shares the wildcard. Each invocation
uses a new test domain so earlier demo rules do not consume the messages.

For other installations set `IMAP_CLEANER_WEB_PASSWORD` in the environment
of the process serving the dashboard. Use a unique random password distinct
from your IMAP password. Without this setting the UI and API return 503.
The worker can still run with `--no-web`. Keep the PHP development server
private. Use HTTPS beyond localhost and set `IMAP_CLEANER_SECURE_COOKIE=1`
when terminating TLS at a reverse proxy.

The dashboard and APIs share a session. Sign out from the top bar. Group
open cases by sender or exact domain and use the arrows to inspect each
message. A one-time choice affects the displayed message. Later moves it
to the end of the queue. For a permanent rule choose a scope, check its
message count, select Allow, Graylist or Block, then apply. Wildcards are
block-only, cover subdomains and exclude the base domain. Text previews
are never rendered as HTML. No remote content from email is loaded.

Decisions are saved immediately in SQLite. The worker performs the IMAP
move on a subsequent scan. The queue refreshes every 15 seconds. If another
client or the worker changes the queue before submission, the server rejects
the stale choice. Check the refreshed list and choose again. In dry mode
reviews are read-only.

## Background reviews

Use a **dedicated** quarantine folder for `probablySpamTargetFolder`. It must
exist and be distinct from the inbox, spam and graylist folders. On each
writable scan the worker synchronizes **all undeleted mail** in this folder,
including previously received and read messages. Existing rules can move
these messages immediately. Start with a separate empty folder if you want
to keep old mail untouched. Review metadata includes sender, subject and
date. Open reviews also store a bounded plain-text preview in SQLite. The
worker fetches the first 8 KiB with IMAP PEEK, extracts up to 480 characters
and clears the preview when closing the review. The date comes from IMAP
INTERNALDATE when available. Previews can be empty for large MIME headers,
attachments or unreadable messages. Protect the database and backups as
private mail data.

Try the queue against the running Docker demo from the project root.

```sh
docker compose exec dev php imap-cleaner.php review:list -c tests/fixtures/account.ini
docker compose exec dev php imap-cleaner.php review:interactive -c tests/fixtures/account.ini
docker compose exec dev php imap-cleaner.php review:process -c tests/fixtures/account.ini
```

The list reads the last saved state. Interactive choices queue actions in
SQLite. A new rule applies to all matching open cases. Defer leaves the case
open. One-time spam and release do not create a rule. One-time release marks
the message read before moving it back so the unread scan skips it. If the
move fails, the message may already be marked read. Allowlisting preserves
the existing read flag. Unknown senders with malformed headers only offer
one-time actions and deferral.

The worker processes queued moves on the next scan. Run `review:process` to
synchronize the folder and execute moves immediately, including when the
worker is offline. Only one processor per database and account can run at
a time. The worker retries failed or interrupted moves only if the original
folder, UIDVALIDITY and undeleted UID still match. If the message is gone,
the action is closed as missing. IMAP and SQLite cannot commit atomically,
so this also covers a crash after a successful move. The queue discovers
destination UIDs directly in quarantine after a restart.

The default command still starts the dashboard. For independent processes
use the same installation, data directory and database in two terminals.

```sh
php imap-cleaner.php mailbox:continuousCleaner -c config/config.ini --no-web
php imap-cleaner.php dashboard:serve --port=8080
```

Run one worker per installation. With PHP PCNTL (included in the dev image)
SIGINT and SIGTERM request shutdown between messages. The next writable
start migrates older databases. Back up the database before upgrading.
Keep the dashboard on a private interface.

## Continuous cleaner (experimental)

The `mailbox:continuousCleaner` command monitors one account. It starts a local
dashboard on port 8080. Configure the web password as described above.
Start with `--dryMode` to examine unread messages without changing mail,
learned rules or statistics. Runtime status is still written. A successful
read-only scan does not verify write permission or destination folders.

The dashboard reports worker health separately from its current activity.
During the 20-second polling pause the heartbeat continues every second.
After a failed scan the worker retries after 2, 4, 8, 16, 32 and then 60
seconds. Check the console for the failed operation. A heartbeat older
than 10 seconds is shown as unresponsive. A dashboard API failure has
its own unavailable state.

Ambiguous or missing senders go to the review folder. Domains are normalized
to lowercase ASCII. Wildcards only match subdomains at label boundaries.
The bundled [Public Suffix List](https://publicsuffix.org/list/public_suffix_list.dat)
includes private suffixes. Replace `resources/public_suffix_list.dat` from
that URL and rerun the tests to refresh it. Existing unsafe wildcard rules
are ignored without editing the original files.

For a fresh checkout, install the PHP extensions listed in `composer.json`,
then prepare the local directories from the project root.

```sh
composer install
mkdir -p data config/whitelist config/graylist config/blacklist
cp -n config/config.example.ini config/config.ini
```

Edit `config/config.ini` and verify the target folders exist before running
`php imap-cleaner.php mailbox:continuousCleaner --config config/config.ini`.
Add `--interactive` for CLI decisions. By default, unknown mail is moved to
the configured review folder. The original production Dockerfile does not
yet install all extensions for this command.

Keep credentials, contact files, learned lists and statistics outside Git.
Back up `config/` and `data/` separately. Composer installs AdminLTE
3.2.0. The worker copies the required assets into the dashboard at startup.
Chart.js 3.9.1 is included separately because AdminLTE bundles 2.9.4.
