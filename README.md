# IMAP-Cleaner
A php-based commandline tool that helps in cleaning up full IMAP mailboxes.

## Demo
[![asciicast](https://asciinema.org/a/9fuKc7cVRiAYzzMNkWsFWiLhb.svg)](https://asciinema.org/a/9fuKc7cVRiAYzzMNkWsFWiLhb?autoplay=1&speed=1.5)

## Usage
If you have docker installed, it is dead simple to use this, just execute it with docker:
`docker run -it --rm cnconsult/imap-cleaner`.

Use `docker run -it --rm cnconsult/imap-cleaner mailbox:list -s <server> <email>` to list all mailbox of a your account.

Use `docker run -it --rm cnconsult/imap-cleaner mailbox:cleanup -s <server> <email> <mailbox>` to delete old mails.

Required parameters can be passed as arguments or options, but they are also asked interactivley if not specified.
This for example allows you to enter the password with the keyboard which is more secure than passing
it as command-line parameter.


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

## Development
You can implement your own changes and build a new version of the image with `docker build . -t my/imap-cleaner` and run
it afterwards with `docker run my/imap-cleaner`.

### Ideas for improvements
* Allow to choose mailbox interactiveley if not specified
* Allow to sort mailboxes by mail-count
* Try to autodetect mail-server with DNS lookups based on email

Feel free to open pull-requests with your bugfixes or feature additions!
