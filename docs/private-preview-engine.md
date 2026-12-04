# Private preview engine

## Acceptance contract

Liana prepares outreach in the existing CRM and sends through the approved mail
workflow. The engine creates reusable draft links in bulk, activates each link
on its corresponding confirmed send, and keeps the link available for exactly
259,200 seconds from the send timestamp. Delivery failure leaves the draft
closed. A repeated receipt preserves the original deadline. Expiry, revocation
and archiving deny access to HTML, images and analytics independently of cron.

The dashboard supports review, bulk operations, reactivation and extension.
Private snapshots preserve configuration, prospect IDs, content, images and
reporting. Verify migration of legacy links and counts, restore to an isolated
directory, and exercise access denial and recovery using synthetic data. Outreach
delivery stays in the existing mail workflow. The main website stays outside
this deployment.

## Storage decision

Keep the existing PHP router, dashboard, token exchange and browser scripts. Use
a private SQLite database for indexed lookups, constraints, atomic transitions
and consistent online snapshots. This fits a single classic PHP host. It requires
the SQLite3 PHP extension and a filesystem with SQLite-compatible locking.
A dedicated MySQL database adds provisioning and a separate backup workflow.
Revisit this choice if WGS needs multiple application hosts or sustained
concurrent writes beyond a single-node SQLite workload.

## Access roles

Studio admins manage campaigns with the existing password and CSRF-protected
session. A signed sender can report a delivery outcome for a matching link and
recipient. Recipients can load one active campaign and its registered images
using that link. The campaign check runs again on each image and analytics request.

## Campaign workflow

- Open `/preview/?admin=1`. Review under **Review concept** and copy a draft
  link into the approved message. Keep the whole URL, including its fragment.
  A draft link opens only after confirmation. Prospects need JavaScript and cookies.
- For bulk preparation, upload a UTF-8 CRM campaign CSV with `Lead ID`,
  `Business`, `Concept`, and `Campaign`. Use the real Pipeline Lead ID, the
  registered template slug and a stable sequence key. Include `Email` to bind
  confirmation to the intended recipient. The preview app retains a keyed
  digest of the address. The CRM remains the source of contact and pipeline data.
- For migrated drafts, use the optional `Preview ID` column to associate an
  existing link with its CRM lead. Use **Export share links** to find draft or
  active IDs and URLs. Imports are atomic and safe to repeat, up to 5,000 rows.
  The same Lead ID and campaign key preserve the existing link and counts.
- The dashboard shows 30 results per page. Filter and select a page to export,
  activate, extend, expire, revoke, archive or reactivate. Bulk actions report
  how many selections changed. Expired campaigns can keep their original link
  when extended or reactivated. Revoking or archiving invalidates the old link.
  Reactivation after that generates a fresh link and retains analytics.
- Each preview shows its access status and website engagement. Open **Prospect
  engagement** to see totals across that prospect's previews.

## Register reusable content

Install the supplied batch as described in the [deployment guide](private-previews.md).
For new campaigns, register a trusted HTML template by slug and name.

```sh
php public_html/preview/setup.php register "$PWD/wgs-preview-private" \
  concept-slug "Concept title" /private/path/concept.html /private/path/images
```

Keep the single `<!--EXPIRY-->` marker, inline approved scripts and styles, and
use `{{asset:hero.png}}` in HTML or CSS where a private image URL is needed.
Supported image names contain letters, digits, dots, underscores and hyphens.
JPEG and PNG images are converted to smaller WebP files when GD supports it
and conversion preserves the intended orientation. Identical image bytes
share storage across templates and revisions. Registering another revision
updates the template for new drafts. Existing campaign content stays pinned.

Run a CSV import from CLI for a scheduled or scripted handoff.

```sh
php public_html/preview/setup.php import "$PWD/wgs-preview-private" /private/path/campaigns.csv
```

## Confirm sends automatically

Liana continues to send in the existing outreach workflow. The engine accepts
a signed confirmation from an approved sender or can observe matching
messages in Titan's Sent folder. A successful transmission means the provider
accepted the send or recorded it in Sent. Delivery to the recipient's inbox is
a separate event.

For Titan, enable third-party access if needed and save `sent-mail.json` with
mode `0600` in the private directory. Use your provider's documented IMAP
host and an app password where available. Set `start_at` to a UTC Unix timestamp
at or before the first approved outreach send. The mailbox name defaults to
`Sent`. Use `sender` if the From address differs from the mailbox login.

```json
{
  "host": "imap.titan.email",
  "username": "studio@example.test",
  "password": "store-real-credential-privately",
  "sent_folder": "Sent",
  "start_at": 1795900000
}
```

Schedule this command every five minutes in Hostinger cron or on another trusted
Linux runner with Python 3 and access to the private configuration.

```sh
python3 /absolute/path/wgs-preview-tools/preview-sent-mail.py /absolute/path/wgs-preview-private
```

The reader opens Sent read-only. It checks one recipient and one matching
preview link, and reads the provider's recorded send time. Messages with CC or
BCC, rewritten preview URLs, or a size over 24 MB require a sender receipt
instead. The reader acknowledges a message only after the endpoint accepts it
or identifies a stable unmatched result. Transient service failures retry
without advancing the cursor. Set up cron job output monitoring during rollout.
Test with an authorized test mailbox before relying on it for prospective clients.
[Titan email configuration](https://support.titan.email/hc/en-us/articles/4405162224665-Configuring-Titan-on-Email-Scripts).

For a campaign workflow that already receives provider send outcomes, POST JSON
to `/preview/?receipt=1` after the provider result.

| Field | Value |
| --- | --- |
| `source` | Stable adapter identifier, such as `campaign-workflow` |
| `event_id` | Stable provider event identifier, unchanged across retries |
| `campaign_id`, `proof` | The two parts of the link fragment after `access=`, split at the dot |
| `result` | `sent` for confirmed sends or `failed` for failures |
| `occurred_at` | Provider result timestamp as UTC Unix seconds |
| `recipient_hash` | HMAC-SHA256 of `recipient:` followed by the trimmed lowercase address. Use the private send key as the HMAC key. An unbound campaign can use an empty string. |

Set `X-WGS-Timestamp` to current UTC Unix seconds and `X-WGS-Signature` to
the lowercase hex HMAC-SHA256 of `timestamp + "." + raw JSON body` using
the private `send_key` as stored. Re-sign a retry with a fresh request timestamp.
HTTP 204 acknowledges a valid result or an identical retry. A bad or stale
signature gives 403, mismatched campaign or recipient gives 404, conflicting
event ID gives 409, and invalid data gives 422. Retry transient 5xx responses.
Never put the signing key in Sheets cells, links, the browser or logs.

## Backups and recovery

Schedule `maintain` hourly to retry missed work. It optimizes SQLite and writes
one verified snapshot per UTC day. It retains the latest 14 snapshots in that
directory. An explicit `backup` command takes an additional snapshot.

```sh
php /absolute/path/public_html/preview/setup.php maintain /private/wgs-preview-private /private/wgs-preview-backups
php /absolute/path/public_html/preview/setup.php backup /private/wgs-preview-private /private/wgs-preview-backups
```

Snapshots contain SQLite data and private configuration, including mail
reader credentials when present. The database includes registered templates,
custom content, images, historical counts and send receipts. Configure a
private off-host copy for host-level disaster recovery. The read-only mail
cursor can be rebuilt by replay from the configured start time and the
restored receipt ledger.

Restore to a new, empty private directory. Test it before switching the
running application to it.

```sh
php /absolute/path/public_html/preview/setup.php restore /private/new-empty-directory /private/wgs-preview-backups/SNAPSHOT_DIRECTORY
```

By default, restore closes public access and invalidates previous share keys.
This prevents old links from regaining access if a snapshot predates a
revocation. The `--preserve-links` flag restores link keys and deadlines
unchanged. Use it only when you've reconciled access changes since the snapshot.
Verify data and access in isolation before returning to service.
[SQLite online backup documentation](https://www.php.net/manual/en/sqlite3.backup.php).

## Local checks

- Syntax: run `php -l` on changed PHP files and `node --check` on JavaScript.
- Lifecycle: `python3 tests/private-preview-engine.py`. Set `WGS_PHP` if PHP
  is installed under another executable path. Set `WGS_REQUIRE_GD=1` to assert
  actual WebP compression. The harness generates synthetic data and starts a
  disposable local PHP server.
- Mail adapter: `python3 tests/preview-sent-mail-test.py` uses a mock Sent folder.
- Browser: point `WGS_PREVIEW_SMOKE_URL` and `WGS_PREVIEW_SMOKE_PASSWORD_FILE`
  at a fresh loopback install and its private setup output. Start PHP with
  `WGS_PREVIEW_LOCAL=1` and run `node scripts/private-preview-smoke.cjs`.
  Set `WGS_NODE_MODULES` for bundled Playwright or `WGS_CHROMIUM_PATH` for a
  system Chromium executable.

## Engagement acceptance contract

A valid preview produces engagement only after a foreground visit or a deliberate
CTA click. Liana can see first and last visits, sessions, repeat sessions, viewing
time, deepest scroll, CTA clicks and access status. Review mode, prefetches, and
known scanners produce zero website engagement. Demo forms stay in the browser
and the WGS mail link opens the visitor's email client. No email pixel runs
inside a preview. Historical counters and links survive the schema upgrade.

## Website engagement metrics

- A visit qualifies after about three seconds in a foreground tab or a deliberate
  CTA click. First and last visits use the server time of qualified visits, shown
  in Sydney time. The dashboard keeps historical visit and click counters from
  schema 1. Earlier session, timing and scroll data were unavailable.
- A session is scoped to one preview and browser tab. Reloads reuse it. After
  30 minutes without measured activity, a new visit uses a new session. Repeat
  sessions count sessions after the first for each preview. Prospect totals
  combine the individual preview totals.
- Active viewing estimates time in the foreground while the tab has focus, with
  up to 30 seconds since opening, returning to the tab or interacting. Deepest
  scroll is the greatest percentage of available page travel reached. Short
  pages that fit in the viewport count as fully visible.
- CTA counts include explore links, selectors, HTTPS source links and
  `mailto:hello@webgirl.studio`. Use `data-preview-cta="details"` on a custom
  explore control, `data-preview-cta="selector"` on a selector or
  `data-preview-cta="source"` on an HTTPS source link. Contact clicks measure
  opening the mail link. Demo form input stays in the browser.
- Prefetches, known scanner and bot agents, and browser automation signals are
  filtered. These checks are approximate. Preview analytics store no visitor
  email, IP address, user agent, form values, or third-party tracking cookies.
  Housekeeping removes hashed session and view bookkeeping after one to two
  days while preserving the totals. Web host access logs follow their own policy.
- [Optional email opens](../README.md#email-open-tracking) use the existing
  email endpoint and dashboard. Website engagement never triggers an email pixel.
