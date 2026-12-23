#!/bin/sh
set -eu
home=/tmp/test-mail
if [ "$1" = demo ]; then
    home=/state/mail
    mkdir -p /state/data /state/config
    [ -L data ] || ln -s /state/data data
    [ -L config ] || ln -s /state/config config
fi
mkdir -p data config/whitelist config/blacklist config/graylist
install -d -o 10001 -g 10001 "$home"
echo "cleaner@example.test:{PLAIN}test-only:10001:10001::$home::" >/etc/dovecot/users
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=localhost \
    -addext subjectAltName=DNS:localhost -keyout /tmp/imap-test.key \
    -out /usr/local/share/ca-certificates/imap-test.crt 2>/dev/null
update-ca-certificates >/dev/null 2>&1
dovecot -c /app/tests/dovecot.conf
export IMAP_CLEANER_FIXTURE=1
export IMAP_CLEANER_WEB_PASSWORD="${IMAP_CLEANER_WEB_PASSWORD:-cleaner-demo}"
if [ "$1" = demo ]; then
    if [ ! -f /state/.seeded ]; then
        php tests/seed.php
        touch /state/.seeded
    fi
    exec php imap-cleaner.php mailbox:continuousCleaner --config tests/fixtures/account.ini
fi
exec "$@"
