#!/bin/sh
set -eu
cd "$(dirname "$0")"
docker compose build dev
docker compose run --rm --no-deps dev composer test "$@"
