#!/bin/sh
set -eu
mkdir -p data config/whitelist config/blacklist config/graylist
install -d -o 10001 -g 10001 /tmp/test-mail
echo 'cleaner@example.test:{PLAIN}test-only:10001:10001::/tmp/test-mail::' >/etc/dovecot/users
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=localhost \
    -addext subjectAltName=DNS:localhost -keyout /tmp/imap-test.key \
    -out /usr/local/share/ca-certificates/imap-test.crt 2>/dev/null
update-ca-certificates >/dev/null 2>&1
dovecot -c /app/tests/dovecot.conf
export IMAP_CLEANER_FIXTURE=1
exec "$@"
