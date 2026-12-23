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
uncommitted edits. The command replaces the demo container and resets the
synthetic messages. Visit [the dashboard](http://127.0.0.1:8080) and check
the version badge against the CLI.

```sh
docker compose up -d --build --force-recreate dev
docker compose exec dev php imap-cleaner.php --version
```

Stop the demo with `docker compose down`. A previously started one-off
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

`Storage/FileRuleRepository` reads the existing `.list`, `.domains` and
`.vcf` files on each scan. Manual choices append to `dynamic.list` or
`dynamic.domains` and take effect immediately. The repository interface
allows replacing file storage without changing the classifier.

Run the server-independent tests from a built development image without
starting the Dovecot entrypoint.

```sh
docker compose run --rm --entrypoint vendor/bin/phpunit dev tests/DecisionTest.php tests/RulesTest.php tests/StabilityTest.php tests/MailboxScannerTest.php
```

## CLI commands

- `mailbox:list` lists folders and message counts.
- `mailbox:cleanup <email> <mailbox> --age="1 year"` deletes older messages
  after confirmation. Messages already marked for deletion are excluded.
- `mailbox:continuousCleaner` monitors unread messages.

## Continuous cleaner (experimental)

The `mailbox:continuousCleaner` command monitors one account. It starts a local
dashboard on port 8080. The dashboard has no authentication. Keep it private.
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
