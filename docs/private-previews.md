# Deploy Web Girl Studio private previews

The app uses PHP 8.1+ with SQLite3, semantic HTML, CSS, and JavaScript. Enable GD
with WebP for image compression. Python 3 supports the optional Titan reader.
All packages run on the existing PHP site with a single writable private
directory on a local filesystem that supports SQLite locks.

## GitHub auto-deployment

In hPanel open **Websites → webgirl.studio → Advanced → Git**, connect GitHub,
and select the following deployment settings.

| Setting | Value |
| --- | --- |
| Repository | `liana-webdev/webgirlstudio` |
| Branch | `deploy/hostinger-preview` |
| Target directory | `public_html/preview` |

The checkout must have its own destination. If hPanel shows a deployment already
serving the main website and requires replacing it, stop at that prompt. Keep
the existing main-site connection. Check that the destination has no existing
installation to migrate before the first deployment.

The **Publish Hostinger preview branch** workflow copies the committed
`preview/` tree to the root of the deployment branch after relevant merges
to `main`. Hostinger can then deploy that branch on push. GitHub holds the
reusable PHP application and a public installation fingerprint. Real
campaigns, credentials and analytics live in private storage on Hostinger.

### First private batch

The release engineer retains the matching offline draft database and config
outside Git. After Hostinger deploys the branch, run the following command
from the source checkout in the private release workspace.

```sh
python3 scripts/provision-private-previews.py deliver /private/path/to/offline-seed
```

The helper checks the exact HTTPS host and installation fingerprint before
transferring any private bytes. The server accepts only the two approved
files, stages them with private permissions, and atomically publishes the
store beside the web root. Existing directories block installation. A subsequent
code deployment reuses the existing private store. Remove `preview/install.pin`
in a follow-up release once the dashboard and five drafts are verified. For a
new installation, prepare a fresh offline seed and generate its fingerprint
with the same command using `pin` in place of `deliver`.

For a code rollback, revert the relevant source change and publish its preview
tree. Database schema rollbacks require a compatible private snapshot. See the
backup, activation and scheduler instructions in the [engine guide](private-preview-engine.md).
[Hostinger Git deployment guide](https://www.hostinger.com/support/1583302-how-to-deploy-a-git-repository-in-hostinger/).

## Hostinger layout

Use the domain directory in hPanel File Manager or SSH, usually
`~/domains/webgirl.studio/`. Confirm `public_html/preview/` is the intended
isolated deployment path.

| Location | Contents |
| --- | --- |
| `public_html/preview/` | The repository's `preview/` directory, including `.htaccess` and the schema |
| `wgs-preview-private/` | Private configuration and database. For installation, include the batch's private `prospects.json` and `concepts/<slug>.html` |
| `wgs-preview-backups/` | Private snapshots, preferably copied to separate private storage |
| `wgs-preview-tools/` | Optional `scripts/preview-sent-mail.py` |

Use mode `0700` for private directories and `0600` for credentials under the
website's hosting user. Keep preview HTML, images, database, and backup files
outside the document root and Git. Use HTTPS and bypass page caching at every
CDN and proxy for `/preview/*`, including query-string and error responses.
Set `WGS_PREVIEW_PRIVATE` to the absolute storage path if necessary.

## Install or migrate

For a new installation, run from the domain directory.

```sh
php public_html/preview/setup.php "$PWD/wgs-preview-private" https://webgirl.studio/preview/
```

Save the generated password in your password manager. Sign in at
`https://webgirl.studio/preview/?admin=1`. The installer registers the batch's
concepts and creates drafts.

For an existing JSON installation, copy the private registry, configuration,
and concepts to isolated staging and rehearse migration first. For production,
pause changes to the old preview route during the cutover so its JSON state
stops changing. Back up the old preview application and private directory
before running the new CLI.

```sh
php public_html/preview/setup.php migrate "$PWD/wgs-preview-private"
```

The migration preserves campaign IDs, deadlines, revocations, link keys,
passwords, and aggregate counts. It leaves the original registry for rollback.
Serve the new endpoint after migration. Verify the original share link and
live hostname, then resume operations. A rollback to the old PHP release uses
the retained JSON file and cannot show activity recorded after migration. Keep a
verified SQLite snapshot before rollback so those events can be reconciled.

For a schema 1 SQLite deployment, take a private snapshot and apply the upgrade
before serving the new preview code.

```sh
php public_html/preview/setup.php backup "$PWD/wgs-preview-private" "$PWD/wgs-preview-backups"
php public_html/preview/setup.php upgrade "$PWD/wgs-preview-private"
```

Previously issued links and aggregate visits and clicks remain available. A
rollback to schema 1 requires the pre-upgrade database snapshot.

## Verify on the host

Check the main homepage and the new HTTPS admin route. Use a disposable draft
to verify send-linked activation, expiry, extension, revocation and the dashboard.
Test the same protected asset URL before and after expiry with a valid cookie.
Compare response headers for `Cache-Control: private, no-store` and
`X-Robots-Tag: noindex` through the live CDN. Confirm the private directory and
its contents cannot be fetched directly. Test browser back and refresh after
expiry. Previously downloaded copies remain with the recipient.

Configure the send reader and scheduled backups using the [engine guide](private-preview-engine.md).
See [Hostinger's cron setup documentation](https://www.hostinger.com/support/1583465-how-to-set-up-a-cron-job-at-hostinger/).
