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

To see the four sample messages being classified, run the following after
building the image and visit [the dashboard](http://127.0.0.1:8080).
Stop with Ctrl+C. Start a new container to reset the demo.

```sh
docker compose run --rm --service-ports dev
```

For manual tests, run `docker compose run --rm dev sh`. Inside the container
use `php tests/seed.php` to reset and populate the mailbox, then try
`php imap-cleaner.php mailbox:list -c tests/fixtures/account.ini` or
`php imap-cleaner.php mailbox:continuousCleaner -c tests/fixtures/account.ini -i`.
Rebuild after editing files. With local PHP 8.5 and dependencies installed,
`composer format` applies PSR-12 to the working tree. Changes made inside
a disposable container disappear when it exits.

The current commands use the PHP IMAP API for folder access, UID searches
and moves. We retain PECL imap for the compatibility tests. Its dependency on
the older UW c-client library is a reason to revisit the adapter in
[step 3](ROADMAP.md). The root production Dockerfile still targets PHP 7.3
and cannot build this development version. See [the roadmap](ROADMAP.md).

## CLI commands

- `mailbox:list` lists folders and message counts.
- `mailbox:cleanup <email> <mailbox> --age="1 year"` deletes older messages
  after confirmation. Use only a test mailbox until step 2 is complete.
- `mailbox:continuousCleaner` monitors unread messages.

## Continuous cleaner (experimental)

The `mailbox:continuousCleaner` command monitors one account. It starts a local
dashboard on port 8080. The dashboard has no authentication. Keep it private.
Use a test mailbox only. Even `--dryMode` currently expunges messages already
marked for deletion when the IMAP connection closes.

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
