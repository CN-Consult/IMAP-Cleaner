# Deploy IMAP Cleaner in a private network

The production image runs one manager, one worker per running account
and Lighttpd with three PHP FastCGI processes. Tini forwards stop signals.
All runtime processes use UID and GID 10001. The image contains no test
mailboxes, development tools or credentials. The application serves HTTP
on port 8080. Terminate HTTPS at the internal reverse proxy.

## First deployment

1. Choose a Git revision containing the production image changes and
   select the [Dockerfile build](https://coolify.io/docs/applications/builds/dockerfile)
   in Coolify. Use the repository root, `/Dockerfile`, container port
   `8080` and the default start command. Leave host port mappings empty.
   The repository's Compose file starts the development demo.
2. Run one replica. Choose a fixed **Custom Container Name**, for example
   `imap-cleaner`. This prevents [overlapping deployments](https://coolify.io/docs/applications/deployments/rolling-updates).
   The manager holds an exclusive lock in the volume. A replacement must
   start after the previous instance exits. Allow a short interruption.
3. Attach a [persistent Docker volume](https://coolify.io/docs/applications/configuration/persistent-storage)
   at `/data`. Use a fresh local volume dedicated to this installation.
   For a bind mount, create an empty directory owned by `10001:10001`
   with mode `0700` first. SQLite and the lock require local filesystem
   semantics. Keep the development volume separate.
4. Add the following [runtime variables](https://coolify.io/docs/applications/configuration/environment-variables).
   Disable build-time availability for both passwords. Generate two independent
   random values, for example by running `openssl rand -hex 32` twice, and
   save them in a password manager.

   | Variable | Value |
   | --- | --- |
   | `IMAP_CLEANER_WEB_PASSWORD` | Required dashboard password |
   | `IMAP_CLEANER_ENCRYPTION_PASSWORD` | Required secret for encrypted IMAP logins. Preserve across deployments and restores |
   | `IMAP_CLEANER_SECURE_COOKIE` | Defaults to `1`. Keep enabled behind HTTPS |
   | `IMAP_CLEANER_TRUSTED_AUTHSERV_IDS` | Optional JSON mapping for [MCP mail authentication results](README.md#optional-mail-authentication-results). Leave unset unless your receiver removes forged headers |
   | `IMAP_CLEANER_LOG_DAYS` | Optional activity retention, default 30 days |

5. Configure the internal HTTPS hostname and certificate. Restrict access
   to LAN and VPN clients at the network boundary. A private DNS record
   alone does not restrict network access. Allow outbound DNS and TLS to
   the intended IMAP servers.
6. Use the image's [Docker health check](https://coolify.io/docs/applications/configuration/health-checks).
   Leave Coolify's override disabled. The probe requests `/health.php`
   every 15 seconds and requires a recent manager heartbeat. It returns
   only `ok` or `unavailable`. IMAP errors and locked accounts are shown
   separately in the authenticated dashboard. Set the container restart
   policy to restart after unexpected exits.
7. Deploy, open the HTTPS URL and sign in. Add the first account under
   **Settings → Accounts**. Choose the scan scope carefully. Import rules
   and statistics while paused. Run a simulation and check the dashboard
   before activating moves. See [account setup](README.md#managing-accounts-in-the-browser).

## Updates and backup

Pause accounts and wait until the workers stop before taking a recovery
checkpoint. A backup captures the activation state and pending actions.
Restoring an active account may resume moves immediately. The backup
contains the database, including statistics, review previews, rules and
encrypted credentials. It does not contain IMAP messages or the encryption
password. Protect it as private data.

Run these examples on the Docker host with the fixed name above. Copy the
snapshot off the host to protected storage and keep the encryption password
separately. Use a unique filename each time.

```sh
umask 077
snapshot="cleaner-$(date -u +%Y%m%dT%H%M%SZ).sqlite"
docker exec imap-cleaner php imap-cleaner.php storage:backup "/data/$snapshot"
docker cp "imap-cleaner:/data/$snapshot" "./$snapshot"
```

Keep the old Git revision and image ID. Deploy the new revision with the
same volume and secrets. Startup applies pending migrations automatically.
Verify the version, account settings, rules, statistics and open reviews
before resuming. Clean up old snapshots in the volume according to your
retention policy after verifying the external copies.

## Restore to a new volume

Stop the application in Coolify. Keep the old volume intact. Choose a new
empty volume name and a compatible production image ID from the Docker host.
The copied snapshot must be readable by UID 10001 inside the container.
For example, stage it in a temporary private directory on the Docker host.

```sh
image='REPLACE_WITH_IMAGE_ID'
volume="imap-cleaner-restore-$(date -u +%Y%m%dT%H%M%SZ)"
stage=$(mktemp -d)
sudo install -o 10001 -g 10001 -m 0400 "./$snapshot" "$stage/backup.sqlite"
docker volume create "$volume"
docker run --rm -v "$volume:/data" -v "$stage/backup.sqlite:/backup.sqlite:ro" \
  "$image" storage:restore /backup.sqlite
```

The restore checks integrity and refuses to overwrite an existing database.
Remove the temporary staging copy after verification. Attach the restored
volume at `/data`, checking the actual Docker volume name in Coolify.
Start with the original encryption password. If accounts are locked,
restore that password and restart. Replacing the variable does not rotate
the key. For a downgrade, restore the pre-update snapshot with the
matching older image. A SQLite restore cannot reverse IMAP moves.

## Optional MCP access

[Configure MCP](README.md#mcp-server) under Settings after
deployment. It uses the existing internal HTTPS host and port. Forward
the `Authorization` and `MCP-Protocol-Version` headers to `/mcp/` and
exclude authorization headers and request bodies from proxy logs.
Do not expose another port. The bearer key belongs in the client
environment. The service is disabled by default.
