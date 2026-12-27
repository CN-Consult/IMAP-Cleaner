#!/bin/sh
set -eu
umask 077
if [ "$1" = mailbox:continuousCleaner ]; then
    : "${IMAP_CLEANER_WEB_PASSWORD:?Set a dashboard password}"
    : "${IMAP_CLEANER_ENCRYPTION_PASSWORD:?Set the database encryption password}"
    if [ "$IMAP_CLEANER_WEB_PASSWORD" = "$IMAP_CLEANER_ENCRYPTION_PASSWORD" ]; then
        echo 'Use separate dashboard and encryption passwords.' >&2
        exit 1
    fi
    if [ ! -w /data ]; then
        echo 'Mount /data writable by UID 10001.' >&2
        exit 1
    fi
fi
exec php /app/imap-cleaner.php "$@"
