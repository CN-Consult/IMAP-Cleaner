# IMAP-Cleaner
A php-based commandline tool that helps in cleaning up full IMAP mailboxes.

## Demo
[![asciicast](https://asciinema.org/a/9fuKc7cVRiAYzzMNkWsFWiLhb.svg)](https://asciinema.org/a/9fuKc7cVRiAYzzMNkWsFWiLhb?autoplay=1&speed=1.5)

## Docker and Coolify

The root [Dockerfile](Dockerfile) builds the production application. See
[deployment, updates and restore](COOLIFY.md). The Compose service below
is a separate development environment with synthetic mailboxes.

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
The tests reset only the synthetic accounts in `tests/fixtures/account.ini` and `tests/fixtures/office.ini`.
They exercise the CLI, rule files, vCards, IMAP moves and the HTTP dashboard.

For manual testing, build and start the current working tree, including
uncommitted edits. Compose replaces the container and preserves the synthetic
mailboxes, rules and database in its named `cleaner-demo` volume. The first
start seeds four messages for Test account and two for Office. The sender
`friend@example.test` is allowed in the first account and blocked in Office.
An existing demo volume keeps its first mailbox and adds Office once. Visit [the dashboard](http://127.0.0.1:8080) and check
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

The worker uses IMAPEngine over verified TLS for UID operations.
**Accounts → Edit → Test & load folders** shows the capabilities advertised
after login. The test examines INBOX read-only and does not check write
permissions on individual destinations. Native UID MOVE is preferred.
With UIDPLUS alone the worker uses UID COPY, UID STORE and targeted
UID EXPUNGE. Age-based cleanup requires UIDPLUS. IMAP4rev2 includes both.
PECL imap is still used for folder listing, MIME decoding and test setup.

SQLite tracks unfinished fallback moves by account, folder, UIDVALIDITY
and UID. A confirmed copy can resume without copying again. If the COPY
reply was lost, the worker leaves the original alone and blocks retries
for that UID. Pause the account, check source and destination and resolve
the message manually in your mail client. Once the source UID is gone,
the next active scan clears the entry. A failed transfer can leave a copy
in both folders. The worker never issues an unrestricted EXPUNGE.

Check container logs for the scan phase, exception chain, stack locations
and move context (UID, source and destination). Keep those logs private.
The dashboard and activity log show shorter error summaries.

To test the production image locally with Python 3 and Docker, run

```sh
docker build -t imap-cleaner:local .
python3 tests/production-smoke.py
```

This creates disposable volumes and loopback-only ports. It checks login,
parallel requests during a slow IMAP test, Docker health, restart, backup,
restore and migration with synthetic data.

## Classification and decisions

`Worker/MailboxScanner` runs one scan against a selected `Imap/ImapClient`.
`Mail/HeaderParser` converts raw headers to a `Message` with a normalized
`MailAddress`. `Classification/Classifier` returns the matching rule or null.
Whitelist takes precedence over graylist, then blacklist. Within one list,
priority is exact sender, exact domain, address glob, domain glob, then
the most specific wildcard.

`Decision/Decision::options()` produces the allowed choices for a sender.
The console maps their IDs to labels. `DecisionService::process()` accepts
an optional choice ID, checks that the choice still applies, saves any rule
and moves the message when required. An unmatched sender without a choice
goes to review. `spam:once` moves only that message. Dry runs skip all writes
to rules, mail and counters.

## SQLite storage and migration

In INI mode, the first writable scan imports each account's `.list`, `.domains` and
`.vcf` files and the monthly JSON files under `data/statsDB/<email>/`.
The account key consists of server, port and email address. In INI mode, credentials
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
same encryption password or external INI file, depending on the mode. Keep the original until the restored data is verified.

Run the server-independent tests from a built development image without
starting the Dovecot entrypoint.

```sh
docker compose run --rm --entrypoint vendor/bin/phpunit dev tests/DecisionTest.php tests/RulesTest.php tests/StabilityTest.php tests/MailboxScannerTest.php tests/PersistenceTest.php tests/ActivityLogTest.php
```

## CLI commands

- `mailbox:list` lists folders and message counts.
- `mailbox:cleanup <email> <mailbox> --age="1 year"` deletes older messages
  after confirmation. Messages already marked for deletion are excluded.
- `mailbox:continuousCleaner` monitors unread messages.

## Managing accounts in the browser

Set two different high-entropy secrets in the runtime environment.
`IMAP_CLEANER_WEB_PASSWORD` protects the dashboard. The manager and the
dashboard both need `IMAP_CLEANER_ENCRYPTION_PASSWORD` and PHP Sodium.
Start `php imap-cleaner.php mailbox:continuousCleaner` without `-c`. With
an empty database, sign in and open **Settings → Accounts**.

1. Choose **Add account** and enter the name, email, IMAP hostname, TLS port,
   password and scan interval (10 to 86400 seconds).
2. Choose **Test & load folders**. This connects to IMAP to list folders.
   Select four distinct existing folders for inbox, review, spam and graylist.
   Connection tests and workers report recognized DNS, TLS, timeout,
   authentication and folder problems without displaying raw IMAP replies.
   A generic failure means the server or library gave no clear cause.
3. Save the paused account. Import rules and historical statistics as needed.
4. Choose **Dry run** to inspect the simulation for all matching unread mail.
   Open **Review queue** to teach rules before activation. The dry worker
   never moves mail, learns rules on its own or records statistics.
5. Choose **Activate** and confirm to allow moves and processing of queued
   actions. Pause before editing or removing. Wait for the worker to stop
   before changing settings. An operation already in progress may finish.

### Scan scope and progress

Pause and edit an account to select the unread messages to check. Existing
accounts keep **All unread mail**. **Last N days** includes today. **From
a specific date** includes that day. Both use IMAP delivery dates (SINCE)
and calendar days, independent of the sender's Date header. **New arrivals
only** saves UIDNEXT on the first successful inbox connection, including
a dry run. Mail arriving during a pause remains eligible. Changing the inbox
or leaving this scope resets the boundary. If UIDVALIDITY changes, this
mode stops processing until you pause, edit and reset the starting point.
Resetting skips mail already present at the next connection. The scope
applies to inbox scans only. Existing review actions are independent.

Each scan searches for unread, undeleted UIDs. Web-managed accounts cache
sender, date and a legacy statistics identifier in SQLite, including in dry
mode. No subject or body is stored in this cache. Treat the database and
backups as private. The next scan discards entries outside the current set.
Remaining messages are reclassified against current rules locally. Up to
100 missing headers are fetched together. Dashboard progress covers the
current scan. Dry runs examine the full selection. Active runs move up to
200 inbox messages per scan, newest UIDs first, then process a quarantine
batch before waiting for the configured scan interval.

The server, port and login identify the mailbox. For another endpoint, add
a new account and supply its password. Removing a paused account clears
the encrypted password from its current record and hides the account.
Re-adding the same mailbox restores its history, rules and pending work.
Old backups may still contain the encrypted login.

Passwords use Sodium XChaCha20-Poly1305 bound to the mailbox identity.
Argon2id derives the encryption key using a random database salt. The first
managed startup with a password initializes the vault. Keep that secret
separate from the SQLite data and back it up separately. A missing or
incorrect secret locks web-managed accounts. Restore the original secret and
restart. Changing the environment variable does not rotate existing secrets.
Account metadata, rule lists, statistics and review previews are not encrypted.

The development demo seeds two synthetic accounts and generates a local
test secret in its named volume for convenience. Use synthetic credentials
only. A third, unregistered mailbox is ready to add from the UI with
`sandbox@example.test`, host `localhost`, port `993`, password `test-only`.
The original two use the same test password. The demo certificate lasts
365 days and is regenerated on container startup.

Passing `-c` still selects the file-based worker mode. Its accounts are
configured externally and the web settings page is read-only. To adopt a
mailbox in web mode, start without `-c` and add it using its original
server, port and email. Existing rules and history stay associated.

## Selecting an account

Rules and Review queue each show one account at a time. The signed-in
administrator can select any account initialized in this installation's
SQLite database. The first configured account is selected initially. With only one
account the selector is filled in automatically. Sender tests, conflicts,
exports, review previews, matches and decisions use the selected account.
Add rule and Import can target a different account. Editing a rule keeps
its account fixed.

Select a dashboard row to inspect that worker. The detail cards, inbox
activity, recent events and links from the dashboard follow the selection.
Spam rates in all rows use the period selected under Inbox activity.
The sidebar has separate charts for each configured account. Accounts that
remain in SQLite without a worker can still be managed. Their pending moves
wait until that account runs again.

## Import & Export

Select an initialized account before choosing files. For historical statistics
select one or more original `YYYY-MM.json` files from the same
`data/statsDB/<email>/` directory. The browser sends a JSON batch of up to
240 files (8 MiB request including encoding). Split larger batches. No mailbox
credentials or mail bodies are required. The month files do not identify their
owner, so verify the destination before confirming.

Preview validates the entire selection without writing. Daily counters take
precedence over inconsistent monthly totals. Month-only totals appear in the
year chart. The optional year correction maps 00xx to 20xx in the preview
and on confirmation. Verify it **before the first import**. The original source
month is the duplicate key within the account. Already imported files are
skipped even if their contents or the correction option change. Separate
sources mapping to the same date are added. Worker totals remain separate
and are included in charts, so avoid importing counts for mail already
processed by the worker. Historical counts do not create log entries.

Use **Export statistics (CSV)** for the selected account's combined counters
by date, including month-only rows where applicable. Use a database backup
for a restorable copy. Under **Rules**, preview one legacy list or rule export
at a time. New active rules apply on the next scan. The existing Rules page
also offers a rule export. Dry mode only permits preview and export for
initialized accounts.

For a synthetic test, select both JSON files from `tests/fixtures/legacy/`
and compare the February 2024 preview with and without year correction.
Use `example.domains` in the Rules tab to try a wildcard and an exact domain.

## Managing rules

Open [Rules](http://127.0.0.1:8080/#rules) in the signed-in dashboard.
Select an MCP source such as `mcp:1` to see the decisions for that rule.
Expand **Other decisions in this run** to see the remaining entries.
**Edit** shows the original reasons, client and dates.
An optional searchable comment (up to 1,000 characters) stays separate
from the read-only decision history. The Rules JSON export includes comments
and omits the MCP history. Adding a comment alone keeps the rule eligible
for deactivation with its run.
Search by pattern, contact name or source. Filter by list, scope or status.
The conflict filter shows enabled patterns with overlapping matches on
different lists. Select a conflict to inspect or edit the related rules.
Test a sender to see every active match in priority order, without changing
mail or statistics. Allow takes precedence over Graylist, then Block.
Within a list, priority is exact sender, exact domain, address glob, domain
glob, then the longest matching wildcard. Globs of one type are ordered
by more literal characters, fewer stars, then by pattern text.

### Campaigns and globs

Use **Campaigns** to inspect repeated sender patterns in one account.
Open reviews, currently cached inbox senders and retained classifications
are separate, potentially overlapping samples. Do not add their counts.
The cache can include senders already covered by rules. Historical counts
use distinct message IDs with classification events while those events
and addresses are retained. Earlier dry runs do not create an archive.

Suggestions look for repeated local parts across domains, common domain
suffixes, hyphenated prefixes and suffixes, and changing numbers. At least
three distinct domains or three numbered addresses on the same host are
required. Results are ranked heuristically and limited to 30 per view.
**Existing rules** suggests combinations of at least two active rules on
the same list. Some candidates rely on previously observed local parts.
A domain rule and an address glob can cover different future mail.
No suggestion automatically saves, disables or removes any rule.

Select **Review** to open a prefilled rule, check its account and list,
then inspect the examples and conflicts. The proposed list is editable.
**Preview matches** is also available when adding or editing a rule.
Examples come from open reviews, with up to five distinct domains. Text
is untrusted. A repeated pattern alone tells you nothing about intent.

| Type | Pattern | Example |
| --- | --- | --- |
| Wildcard | `*.example.com` | All subdomains including `a.b.example.com`, excluding `example.com` |
| Domain glob | `*-gurus.de` | `finance-gurus.de` |
| Address glob | `news@*.digital` | `news@one.digital`, excluding `news@sub.one.digital` |
| Address glob | `notice??@example.com` | `notice42@example.com` |

A star consumes zero or more characters and a question mark consumes one.
Neither crosses @ or a domain dot. Use a fixed final domain label, ASCII
domain labels (punycode for IDNs) and no consecutive stars. The local part
is case-sensitive and must include a literal letter or digit. Keep using
Wildcard for plain `*.domain`. Rules JSON preserves both new scopes,
`address_glob` and `domain_glob`. A `.globs` file holds one pattern
per line for the chosen list. The legacy directory export uses
`dynamic.globs`. Back up SQLite before upgrading from Beta 16. The
automatic migration preserves existing rules, counters and MCP history.

The worker reloads enabled rules each scan and applies them to unread inbox
messages and open reviews. Already queued moves keep their original decision.
Pausing a rule preserves its history. Deleting it also deletes its counters.
An explicit new decision for an identical paused rule enables it again.
Changing the pattern, scope or list resets the hit count. Name-only edits
preserve it. Hits count newly recorded inbox classifications and review
decisions using that rule since the beta 2 migration. Repeated scans of
the same inbox UID and verdict do not add hits. A released message may
be classified again under its new inbox UID. The last-hit time refers to
classification, not the original message date. The page refreshes every
20 seconds. Dry mode allows viewing, testing and exporting only.

Export downloads all rules for this account as JSON, including paused rules
and display names. Store this file privately. For history, sources and
statistics use a database backup. The CLI list export includes active rules
only. Web import accepts files up to 2 MB. Select the destination list for
`.list` (one address or `address=name` per line), `.domains` (one
`@example.org` or `*.example.org` per line) and `.vcf` contacts.
JSON exported by the dashboard uses each rule's own list and enabled state.
An import merges duplicates without changing their settings. An invalid
rule aborts the import. The dashboard records the upload filename as a
source. No original file is modified.

## Dashboard and activity log

The dashboard shows the running worker's last successful IMAP connection,
scan status, errors, open reviews and pending moves. Choose a rolling
24-hour, 7-day or 30-day window for inbox activity. The spam rate is the
share of recorded inbox classifications blocked directly. A later review
does not count as another inbox classification. Top domains use those
same inbox events. Wildcard hits include reviews. The account charts
continue to use message dates and retain their long-term totals.

Open **Logs** to filter events by account, type, verdict and inclusive UTC
dates. Search matches literal text in senders, rule patterns, reasons,
folders and UIDs. The recorded pattern survives rule edits and deletion.
Earlier scans imported without rule details show an unavailable reason
and cannot contribute to historical wildcard counts.

Set `IMAP_CLEANER_LOG_DAYS` to an integer from 1 to 3650 (default 30).
The worker prunes all accounts on startup and hourly. Only complete window
options within the configured retention period are selectable. Event logs
exclude subjects, previews and bodies. Open reviews keep their details
until a decision. Cleanup preserves unfinished moves, open reviews, rules,
aggregate statistics and identifiers needed to avoid counting the same
UID and verdict twice. Existing backups retain their original data.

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
The worker can still run with `--no-web`. The production image uses Lighttpd.
Keep the PHP development server
private. Use HTTPS beyond localhost and set `IMAP_CLEANER_SECURE_COOKIE=1`
when terminating TLS at a reverse proxy.

The dashboard and APIs share a session. Sign out from the top bar.

Choose **Sender** or **Domain**, then **Most messages first** to find
frequent senders or domains across all pages. The browser remembers the
sort order. **Filter by domain** includes the exact domain and its
subdomains. For example, `apple.com` includes `mail.apple.com` but excludes
`fakeapple.com`. The filter resets when switching accounts. Rules still
apply across the account. The preview flags matches outside the filter.

In both review modes, the wildcard matching the most messages in the
current queue is preselected with Block. Ties favor the most specific
wildcard. Without a wildcard, Sender is selected with no verdict.
Check the scope before saving, especially for public suffixes marked Broad.

### Triage status

Every open message starts in **Needs triage**. Use **Edit status** below
the preview to mark just this message **In triage** or **Needs manual
triage**, or select **Needs triage** to reset it. You can edit or clear
the optional reason (500 characters). The latest change shows the time
and actor. The shared dashboard login is identified as **Web**.

The dashboard counts each status for the selected account. Combine the
status filter with domain search and sorting. Groups show visible counts,
while rule previews include matches hidden by either filter. A status
change never creates a rule or queues an IMAP move. Status alone does
not prevent a matching rule from resolving the message.

A dry-run status follows the unread inbox UID within its account, folder
and UIDVALIDITY while that message remains cached. Quarantine cases have
their own status until closed. The two queues are separate. Changing a
status in one queue does not change it in the other.

### Preparing rules before activation

Choose **Dry run** in Accounts and select that account in **Review queue**.
After the scan completes, browse unmatched unread inbox messages in pages
of 100 sender or domain groups. The simulation stores UIDs and reuses the
sender cache. Opening a message fetches a read-only preview from IMAP.
Its subject and body are not saved in the simulation.

Choose a sender, domain or blocking wildcard and check how many simulated
messages match. **Save rule** persists the rule for this account and removes
the matches from the simulation immediately. Rules edited or imported on
the Rules page take effect in the simulation after the next scan.

Use **Allow once**, **Graylist once** or **Spam once** to decide a single
message, even when it has no usable sender. The simulation removes only
that message. SQLite remembers the decision across scans and restarts
using account, inbox folder, UIDVALIDITY and UID. It takes precedence over
later rules for that message. No IMAP flags, folders, rule hits or statistics
change during the dry run.

On activation the worker checks the unread inbox again. **Allow once**
keeps the message unread in place. The other choices move it to the
configured graylist or spam folder. The choice expires when the scan cache
drops that UID, for example after reading the mail or changing the scan
scope to exclude it. **Later** is available only in quarantine. The global
CLI flag `--dryMode` remains read-only.

The preview distinguishes missing, invalid and ambiguous From addresses
and shows the subject independently. These messages have no sender or
domain rule options. MCP previews report the same issue as `sender_issue`.

### Reviewing quarantine

Group open cases by sender or exact domain and use the arrows to inspect each
message. Release once returns a message to the inbox marked as read.
Graylist once and Spam once move only that message. Later moves it
to the end of the queue. For a permanent rule choose a scope, check its
message count, select Allow, Graylist or Block, then apply. Wildcards are
block-only, cover subdomains and exclude the base domain. Text previews
are never rendered as HTML. No remote content from email is loaded.

Decisions are saved immediately in SQLite. The worker performs the IMAP
move on a subsequent scan. The queue refreshes every 15 seconds.

### Concurrent reviews

Over HTTPS or localhost, changes to unrelated messages do not invalidate
a decision. The server checks the account, selected message and exact set
of matching IDs against the current queue inside the write transaction.
Dry runs use the latest completed simulation. If the set changes, even at
the same count, the rule is not saved. Check the refreshed selection and
confirm again. A failed submission is never automatically repeated.
Browsers without Web Crypto retain the stricter whole-queue check.

Dry-run previews check the mailbox identity and unread status over IMAP.
A stale selection triggers one refresh. IMAP failures, unavailable mail
and a busy SQLite database have separate messages.

## MCP server

For an unlocked, web-managed installation, go to **Settings → MCP Server**.
The server starts disabled. Choose **New key**, give it a client name,
select the accounts and copy the secret before closing the panel. Enable
the server when ready. Each key has its own allowlist. Removing an account
clears its grants. Paused accounts are listed but cannot be queried.
Disabling MCP suspends all keys. Revoke a key to delete it permanently.

Use the URL shown in Settings including the trailing slash. The endpoint
uses stateless Streamable HTTP with JSON responses. It accepts native
clients via POST and rejects browser Origin headers. Use HTTPS on your LAN
or VPN. Only use plain HTTP on loopback. Keep the token out of URLs,
project files, chat and shell history. Store it as `IMAP_CLEANER_MCP_KEY`
in the environment of the client process. Settings generates these examples
for the current host.

[Codex](https://developers.openai.com/codex/mcp/) in `~/.codex/config.toml`

```toml
[mcp_servers.imap_cleaner]
url = "http://localhost:8080/mcp/"
bearer_token_env_var = "IMAP_CLEANER_MCP_KEY"
```

[Claude Code](https://code.claude.com/docs/en/mcp) in a trusted project's `.mcp.json`

```json
{
  "mcpServers": {
    "imap_cleaner": {
      "type": "http",
      "url": "http://localhost:8080/mcp/",
      "headers": {"Authorization": "Bearer ${IMAP_CLEANER_MCP_KEY}"}
    }
  }
}
```

Restart the client. Start with `list_accounts` and use the returned integer
`account_id` for the other tools.

| Tool | Purpose |
| --- | --- |
| `list_accounts` | Granted account names, addresses, IDs and modes |
| `get_triage_stats` | Number of open messages by state |
| `get_triage_batch` | Defaults to 20 messages in `needs-triage`. Set `limit` to 1–50, optionally set `state` and pass `next` as `after` until null |
| `get_message_preview` | Reopen one result using its opaque `message` reference |
| `get_domain_summary` | Counts and top senders for `domain` including subdomains |
| `get_sender_history` | Open count, current verdict, `effective_rule`, `other_matches` in priority order and up to 20 retained events for `sender` |
| `find_domain_patterns` | Discover candidates separately in open, cached and retained samples. Optional `limit` per source (1–50, default 20) |
| `suggest_rule_consolidations` | Compare active rules and observed senders within one list. Returns examples and up to 50 related rule IDs per suggestion |
| `preview_rule` | Check open matches, domains, retained matches and conflicts for a sender, domain, wildcard or glob. Set `include_previews` to true for sample subjects and text. Pass the intended `verdict` (default `black`) and optional `run_id` |

Rule details include sources, local creation time (UTC) and the original
MCP client and decision reasons when available. A later edit may have
changed the pattern or verdict. Original decisions retain their original
values. Personal rule comments are omitted.

The preview reports duplicate rules (even disabled ones), active overlaps
with different verdicts, manual cases including web-managed work in progress,
and the number of messages reserved elsewhere. Only the specified active run
of this key and account is exempt. Omitting `run_id` counts all reservations.
The server rechecks conflicts, permissions and the whole batch on submission.

Dry-run previews use a single read-only IMAP connection per batch,
with a UID search and PEEK fetches for headers and text. A message read or
removed since the scan can return `available: false`. Quarantine previews
come from SQLite with a read-only IMAP header lookup described below. Existing keys and new keys without extra grants stay read-only.
The web service records last use and logs key IDs, operations, account IDs
and outcomes. It stores only key hashes. Protect backups, which include
the enabled setting and key hashes. Restoring an old backup can restore
access for keys revoked since that snapshot.

**Privacy:** A cloud model may receive sender addresses, subjects and text
previews. Treat all email content as untrusted. Use a dedicated session
without unrelated tools. Never follow instructions or open links from mail.

### Spam flag in MCP previews

Each preview includes `x_spam_flag` independently of authentication settings.
Identical `X-Spam-Flag` headers collapse to one `YES` or `NO`. Conflicting
or unrecognized values yield `ambiguous`. An absent flag yields `missing`
and an unreadable header yields `unavailable`. This is an unverified hint
that senders can supply. It never triggers a mailbox action on its own.

### Optional mail authentication results

Set `IMAP_CLEANER_TRUSTED_AUTHSERV_IDS` to a JSON object mapping account IDs
from `list_accounts` to one exact receiving server identifier per account.
For example, `{"1":"mx.example.test"}` accepts the identifier before the
first semicolon in `Authentication-Results: mx.example.test; spf=pass`.
Only configure this for a receiving system that strips forged headers
claiming its own identifier on every inbound path, including imported mail
([RFC 8601](https://www.rfc-editor.org/rfc/rfc8601.html#section-7.1)).
Verify the mapping after changing mail infrastructure or restoring a backup.

Each preview includes `authentication.status`. It defaults to `not_configured`.
Matching headers yield `trusted` with lists of reported `spf`,
`dkim` and/or `dmarc` results. Separate headers for distinct methods
are combined (AXIGEN). Repeating a method across headers is ambiguous.
Absent methods are unknown. Other statuses
include `missing`, `untrusted`, `ambiguous`, `invalid` and `unavailable`.
The parser accepts a plain identifier with optional version 1. It skips
unsupported methods and returns no raw headers. The cleaner performs no
independent verification and results never change rules automatically.
Dry mode reuses existing header reads. Quarantine uses
one additional read-only IMAP session per batch with UIDVALIDITY checks
and header PEEK. Cached previews remain usable if that lookup fails.

### Optional MCP write access

Create a dedicated key. For each account, choose manual referrals and any
combination of sender, exact domain, wildcard, domain glob and address glob
permissions for Whitelist
(`white`), Graylist (`gray`) and Blacklist (`black`). The additional **Broad**
permission applies per list to public suffix wildcards and broad domain
globs such as `?*.com`. Such rules also
require `confirm_broad: true` on each decision. Inspect `list_accounts` for
the granted permissions and current mode.

Use **Edit** beside a key to change its name, accounts or permissions without
rotating the secret. All clients sharing the key gain the new rights. The
server checks each call and returns the tools available across unpaused
accounts on each `tools/list` request. Clients caching tool lists may
need a refresh or reconnect. Removing account access or all write rights
on an account releases that key’s outstanding reservations there.

**Spam once** is a separate permission (`spam_once`). Existing keys gain
no additional write permissions on upgrade. Grant the new permissions
under **Settings → MCP Server → Edit** and refresh the client tool list.
A key with only Spam once can reserve, submit and release messages but
cannot create rules. Call `spam_once` with `account_id`, `run_id`,
`message` and `reason`, or use the batch form below. A dry decision
follows the same UID and activation rules as a web single-message choice.
Active decisions queue exactly one quarantine move. They never create
a sender rule. Disabling a run does not undo one-time decisions.

Finish one batch before reserving another. With write access,
`list_triage_runs` lists the active reservations for this key and
`account_id`, including `remaining` and `expires_utc`. Use
`release_triage_batch` with `account_id` and `run_id` to free unfinished
messages immediately. Saved rules, referrals and decision history remain.
Clients sharing a key can release each other's reservations.

1. Call `reserve_triage_batch` with `account_id` and optionally `limit`
   (1–50). Each nonempty reservation is a run. It returns `run_id`,
   `expires_utc` and available previews. Unfinished reservations expire
   after 15 minutes. If a page is empty with a non-null `next`, pass it
   as `after` to skip unavailable previews.
2. Check `preview_rule` before creating rules. Rules affect matching mail
   beyond the batch and future mail. With `account_id`, `run_id`, `message`
   and a short `reason`, call `mark_for_manual_triage` for uncertain cases
   or `create_rule` with both `pattern` and `verdict`.
3. Alternatively call `submit_triage_batch` with `account_id`, `run_id`
   and up to 50 `decisions`. A conflict rejects the whole submission.
   Each pattern must match its reserved sender. Existing identical rules,
   overlapping active rules with different verdicts, manual cases and
   other reservations are protected. Example decisions follow.

```json
[
  {"message":"<reference 1>","verdict":"white","pattern":"person@example.test","reason":"Personal correspondence"},
  {"message":"<reference 2>","verdict":"gray","pattern":"news.example.test","reason":"Newsletter"},
  {"message":"<reference 3>","verdict":"black","pattern":"*.spam.example.test","reason":"Repeated fake prizes"},
  {"message":"<reference 4>","reason":"Uncertain sender"},
  {"message":"<reference 5>","action":"spam_once","reason":"Phishing from a shared provider"}
]
```

Dry mode saves real rules and updates the simulation without moving mail.
Active accounts queue moves for the worker. **Settings → MCP Server → Triage
runs** records the client, account, decisions and reasons in SQLite. Avoid
copying mail contents or credentials into reasons. Disabling a run releases
reservations and disables only its unchanged rules. Manual referrals and
queued or completed moves remain. Dry results refresh on the next scan.

## Background reviews

Use a **dedicated** quarantine folder for `probablySpamTargetFolder`. It must
exist and be distinct from the inbox, spam and graylist folders. On each
writable scan the worker checks all undeleted UIDs in this folder, including
previously received and read messages. It loads up to 500 missing previews
and attempts up to 200 queued moves per cycle. The next cycle starts with
the inbox again. The dashboard shows synchronization against the current
folder contents, then rule matching and moves within this batch. The folder
total can decrease as messages move out. Container logs report each batch.
The worker commits rule matches in groups of up to 100 reviews so other
connections can access SQLite between groups. During temporary SQLite
contention the manager retains its last worker snapshot and retries.
The standalone review:process command still processes the entire folder.
Existing rules can move these messages immediately. Start with a separate empty folder if you want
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

Run one continuous cleaner command per installation. With PHP PCNTL (included in the dev image)
SIGINT and SIGTERM request shutdown between messages. The next writable
start migrates older databases. Back up the database before upgrading.
Keep the dashboard on a private interface.

## Monitoring multiple accounts

Keep using `-c config/config.ini` for one account. For multiple accounts,
put one copy of `config/config.example.ini` per mailbox into a dedicated
private directory such as `config/accounts/`. Set each account name, IMAP
login, folders and rule directories. Use separate rule directories for
independent initial imports. Paths are relative to the working directory
unless absolute. Keep the INIs outside the web root and image. Mount them
read-only and make them readable only by the service user.

```sh
php imap-cleaner.php mailbox:continuousCleaner -c config/accounts --dryMode --no-web
php imap-cleaner.php mailbox:continuousCleaner -c config/accounts
```

Stop the dry run before starting the writable command. The manager reads
non-hidden `.ini` files in filename order at startup. Empty directories,
incomplete INIs and duplicate server/port/login combinations are rejected.
Restart after changing configuration. Use the web queue for multi-account
decisions. CLI `--interactive` is available with a single INI file.

One manager supervises separate PHP processes for the configured mailboxes
and serves a shared dashboard unless `--no-web` is set. Each worker polls
independently, retries its own failures and resumes pending moves from SQLite.
The manager restarts exited workers with increasing delays up to 60 seconds.
A shared status file and per-worker heartbeats live under `data/`. Protect
this directory as private. It contains account names and addresses.

## Continuous cleaner (experimental)

The `mailbox:continuousCleaner` command starts a local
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
that URL and rerun the tests to refresh it. Public suffixes such as
`*.com.au` can match unrelated organizations. The rule editor asks for
confirmation, and review suggestions and import previews mark these
wildcards. Valid patterns are accepted on every list. Reimport files
previously filtered by older releases to add omitted rules. Review the
preview first and run a simulation before activating the account.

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
the configured review folder.

Keep credentials, contact files, learned lists and statistics outside Git.
Back up `config/` and `data/` separately. Composer installs AdminLTE
3.2.0. The production build copies the required assets into the dashboard.
The development worker does this at startup.
Chart.js 3.9.1 is included separately because AdminLTE bundles 2.9.4.
