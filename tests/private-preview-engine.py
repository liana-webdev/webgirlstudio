"""Exercise the preview engine over HTTP with a disposable synthetic setup."""
import base64
import csv
import gzip
import hashlib
import hmac
import http.client
import json
import os
import re
import shutil
import socket
import sqlite3
import struct
import subprocess
import tempfile
import time
import zlib
from http.cookies import SimpleCookie
from pathlib import Path

REPO = Path(__file__).resolve().parents[1]
PHP = os.environ.get("WGS_PHP", "php")
HUMAN = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/144.0.0.0 Safari/537.36"
EVENTS = ("visit", "details", "contact", "selector", "source")
ENV = dict(os.environ, WGS_PREVIEW_LOCAL="1")


def check(condition, description):
    if not condition:
        raise AssertionError(description)


def cli(public, *args, success=True):
    result = subprocess.run([PHP, str(public / "preview/setup.php"), *map(str, args)],
                            env=ENV, capture_output=True, text=True, check=False)
    check((result.returncode == 0) == success, "CLI result: " + result.stderr)
    return result.stdout


def png():
    def chunk(name, contents):
        return struct.pack("!I", len(contents)) + name + contents + struct.pack("!I", zlib.crc32(name + contents))
    return (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack("!IIBBBBB", 256, 256, 8, 2, 0, 0, 0))
            + chunk(b"IDAT", zlib.compress((b"\x00" + b"\x88\x44\x99" * 256) * 256, 0)) + chunk(b"IEND", b""))


class Client:
    def __init__(self, port):
        self.port = port
        self.origin = f"http://127.0.0.1:{port}"

    def call(self, route, method="GET", body=None, headers=None):
        conn = http.client.HTTPConnection("127.0.0.1", self.port, timeout=10)
        try:
            conn.request(method, route, body, headers or {})
            result = conn.getresponse()
            return result.status, dict(result.getheaders()), result.read()
        finally:
            conn.close()

    def form(self, query, fields, cookie=""):
        import urllib.parse
        return self.call("/preview/?" + query, "POST", urllib.parse.urlencode(fields, doseq=True), {
            "Origin": self.origin, "Content-Type": "application/x-www-form-urlencoded", "Cookie": cookie,
        })

    def receipt(self, key, event, signed=True, timestamp=None):
        body = json.dumps(event, separators=(",", ":")).encode()
        timestamp = str(int(time.time()) if timestamp is None else timestamp)
        signature = hmac.new(key.encode(), timestamp.encode() + b"." + body, hashlib.sha256).hexdigest()
        return self.call("/preview/?receipt=1", "POST", body, {
            "Content-Type": "application/json", "X-WGS-Timestamp": timestamp,
            "X-WGS-Signature": signature if signed else "invalid",
        })[0]

    def engagement(self, campaign, cookie, payload, user_agent=HUMAN):
        return self.call("/preview/?p=" + campaign, "POST", json.dumps(payload), {
            "Origin": self.origin, "Cookie": cookie, "User-Agent": user_agent, "Content-Type": "application/json",
        })[0]

    def analytics_grant(self, campaign, cookie, user_agent=HUMAN, **headers):
        status, _, body = self.call("/preview/?p=" + campaign, headers={
            "Cookie": cookie, "User-Agent": user_agent, **headers,
        })
        check(status == 200, "active preview resolves")
        return re.search(rb'data-engagement="([^"]*)"', body)[1].decode()

    def login(self, password):
        route = "/preview/?admin=1"
        status, headers, body = self.call(route)
        check(status == 200, "admin login page")
        session = SimpleCookie(headers["Set-Cookie"])["wgs_preview_admin"]
        cookie = "wgs_preview_admin=" + session.value
        csrf = re.search(rb'name="csrf" value="([^"]+)', body)[1].decode()
        check(self.form("admin=1", {"action": "login", "csrf": "invalid", "password": password}, cookie)[0] == 403,
              "CSRF rejected")
        status, headers, _ = self.form("admin=1", {"action": "login", "csrf": csrf, "password": password}, cookie)
        check(status == 303, "admin login")
        cookie = "wgs_preview_admin=" + SimpleCookie(headers["Set-Cookie"])["wgs_preview_admin"].value
        status, _, body = self.call(route, headers={"Cookie": cookie})
        check(status == 200, "dashboard")
        csrf = re.search(rb'name="csrf" value="([^"]+)', body)[1].decode()
        return cookie, csrf

    def upload(self, file, cookie, csrf):
        boundary = "WgsTestOnly"
        payload = (
            f'--{boundary}\r\nContent-Disposition: form-data; name="csrf"\r\n\r\n{csrf}\r\n'
            f'--{boundary}\r\nContent-Disposition: form-data; name="action"\r\n\r\nimport\r\n'
            f'--{boundary}\r\nContent-Disposition: form-data; name="campaigns_csv"; filename="synthetic.csv"\r\n'
            'Content-Type: text/csv\r\n\r\n'
        ).encode() + file.read_bytes() + f"\r\n--{boundary}--\r\n".encode()
        return self.call("/preview/?admin=1", "POST", payload, {
            "Origin": self.origin, "Cookie": cookie, "Content-Type": f"multipart/form-data; boundary={boundary}",
        })[0]


def proof(campaign, key, generation=0):
    subject = campaign if generation == 0 else f"{campaign}:{generation}"
    return hmac.new(key.encode(), ("wgs-preview-v1:" + subject).encode(), hashlib.sha256).hexdigest()


def campaign_rows(db, where="1", arguments=()):
    return db.execute(
        "SELECT c.*, p.crm_key FROM campaigns c JOIN prospects p ON c.prospect_id = p.id WHERE " + where, arguments
    ).fetchall()


def admin_bulk(client, cookie, csrf, action, rows, hours=24):
    return client.form("admin=1", {
        "csrf": csrf, "action": "bulk", "operation": action, "hours": hours,
        "ids[]": [row["id"] if isinstance(row, sqlite3.Row) else row for row in rows],
    }, cookie)


def test_lifecycle(root, public, private, client):
    config = json.loads((private / "config.json").read_text())
    password = (root / "password").read_text().splitlines()[1].split(": ", 1)[1]
    cookie, csrf = client.login(password)
    synthetic = root / "synthetic.csv"
    with synthetic.open("w", newline="") as file:
        writer = csv.writer(file)
        writer.writerow(["Lead ID", "Business", "Email", "Concept", "Campaign"])
        writer.writerows((f"test-{i}", f"Synthetic business {i}", f"lead-{i}@example.test", "image", "sequence") for i in range(2500))
    check(client.upload(synthetic, cookie, csrf) == 303, "bulk import HTTP")
    check(client.upload(synthetic, cookie, csrf) == 303, "bulk replay HTTP")
    with sqlite3.connect(private / "preview.sqlite3", isolation_level=None) as db:
        db.row_factory = sqlite3.Row
        check(db.execute("SELECT COUNT(*) FROM campaigns").fetchone()[0] == 2501, "2500 drafts plus seeded draft")
        check(db.execute("SELECT COUNT(*) FROM prospects").fetchone()[0] == 2501, "CRM leads deduplicated")
        check(db.execute("SELECT COUNT(*) FROM assets").fetchone()[0] == 1, "two template versions share the stored image")
        if os.environ.get("WGS_REQUIRE_GD") == "1":
            image = db.execute("SELECT mime, length(body) FROM assets").fetchone()
            check(image["mime"] == "image/webp" and image[1] < len(png()), "image compressed")
        check(db.execute("SELECT COUNT(*) FROM contents").fetchone()[0] == 3, "three immutable HTML versions")
        check(b"@example.test" not in (private / "preview.sqlite3").read_bytes(), "emails stored as keyed digests")
        invalid = root / "invalid.csv"
        invalid.write_text("Lead ID,Business,Concept,Campaign\nextra,Extra,image,sequence\ninvalid,Bad,missing,sequence\n")
        check(client.upload(invalid, cookie, csrf) == 303, "invalid CSV displays feedback")
        check(db.execute("SELECT COUNT(*) FROM campaigns").fetchone()[0] == 2501, "invalid batch rolls back")
        _, _, first = client.call("/preview/?admin=1&state=draft", headers={"Cookie": cookie})
        next_page = re.search(rb'href="([^"]+)">Next page', first)[1].decode().replace("&amp;", "&")
        _, _, second = client.call("/preview/" + next_page, headers={"Cookie": cookie})
        browser_ids = lambda page: re.findall(rb'name="ids\[\]" value="([^"]+)', page)
        check(len(browser_ids(first)) == len(browser_ids(second)) == 30, "page size bounded")
        check(set(browser_ids(first)).isdisjoint(browser_ids(second)), "keyset pagination prevents overlaps")

        one = campaign_rows(db, "p.crm_key = ?", ("test-0",))[0]
        others = campaign_rows(db, "p.crm_key IN ('test-1', 'test-2')")
        token = proof(one["id"], config["link_key"])
        public_cookie = "wgsp_" + one["id"] + "=" + token
        asset = "/preview/?p=" + one["id"] + "&asset=pool.png"
        access = {"access": one["id"] + "." + token}
        export = admin_bulk(client, cookie, csrf, "export", [one])
        check(export[0] == 200 and access["access"].encode() in export[2], "draft links can go into outreach")
        check(client.form("access=1", access)[0] == 404, "draft link inaccessible")
        check(client.call(asset, headers={"Cookie": public_cookie})[0] == 404, "draft asset inaccessible")
        check(client.call("/preview/?review=" + one["id"], headers={"Cookie": cookie})[0] == 200, "admin review")
        check(client.call("/preview/?review=" + one["id"])[0] == 404, "logged-out review denied")

        sent_at = int(time.time())
        recipient = hmac.new(config["send_key"].encode(), b"recipient:lead-0@example.test", hashlib.sha256).hexdigest()
        event = dict(source="test-sender", event_id="failure-1", campaign_id=one["id"], proof=token,
                     recipient_hash=recipient, result="failed", occurred_at=sent_at)
        key = config["send_key"]
        check(client.receipt(key, event, signed=False) == 403, "invalid signature denied")
        check(client.receipt(key, event, timestamp=sent_at - 600) == 403, "stale signature denied")
        check(client.receipt(key, event) == 204, "failed send accepted for reporting")
        check(client.form("access=1", access)[0] == 404, "failed send keeps draft closed")
        sent = dict(event, event_id="sent-1", result="sent")
        check(client.receipt(key, dict(sent, recipient_hash="0" * 64)) == 404, "wrong recipient cannot activate")
        check(client.receipt(key, dict(sent, proof="0" * 64)) == 404, "wrong link cannot activate")
        check(client.receipt(key, sent) == client.receipt(key, sent) == 204, "successful send and replay")
        check(client.receipt(key, dict(sent, result="failed")) == 409, "conflicting provider ID rejected")
        check(client.receipt(key, dict(sent, event_id="sent-2")) == 204, "second confirmation accepted")
        row = campaign_rows(db, "c.id = ?", (one["id"],))[0]
        check(row["activated_at"] == sent_at and row["expires_at"] == sent_at + 259200, "72 hours from send")
        check(client.form("access=1", access)[0] == 204, "active link exchange")
        for path in (asset, "/preview/?p=" + one["id"]):
            check(client.call(path)[0] == 404, "direct unauthenticated URL blocked")
            status, headers, _ = client.call(path, headers={"Cookie": public_cookie})
            check(status == 200 and headers.get("Cache-Control") == "private, no-store, max-age=0", "active asset/HTML private")
            check("noindex" in headers.get("X-Robots-Tag", ""), "indexing blocked")
        check(client.call("/preview/?p=" + others[0]["id"] + "&asset=pool.png",
                          headers={"Cookie": public_cookie})[0] == 404, "cross-campaign asset denied")
        campaign = one["id"]
        check(client.analytics_grant(campaign, public_cookie, "Proofpoint URL scanner") == "", "scanner receives no grant")
        check(client.analytics_grant(campaign, public_cookie, **{"Sec-Purpose": "prefetch;prerender"}) == "",
              "prefetch receives no grant")
        grant = client.analytics_grant(campaign, public_cookie)
        first = dict(grant=grant, session="1" * 32, seconds=0, depth=35, clicks={})
        check(client.engagement(campaign, public_cookie, first) == 204, "zero dwell produces no recorded engagement")
        first["clicks"] = {"contact": 1}
        check(client.engagement(campaign, public_cookie, first, "Mimecast scanner") == 204,
              "scanner submission ignored even with a grant")
        check(campaign_rows(db, "c.id = ?", (campaign,))[0]["visit"] == 0, "scanner and brief view skipped")
        check(client.engagement(campaign, "", first) == 404, "engagement requires the authorized session")
        check(client.engagement(campaign, public_cookie, dict(first, grant=grant[:-1] + "x")) == 400,
              "invalid grant rejected")
        check(client.engagement(campaign, public_cookie, first) == 204, "human contact and visit recorded")
        time.sleep(3.1)
        follow = dict(first, seconds=3, depth=81, clicks={"contact": 1, "details": 2})
        check(client.engagement(campaign, public_cookie, follow) == 204, "active time, scroll and CTA tracked")
        check(client.engagement(campaign, public_cookie, first) == 204, "out of order snapshots do not regress")
        check(client.engagement(campaign, public_cookie, follow) == 204, "snapshot retry is idempotent")
        same_session = dict(first, grant=client.analytics_grant(campaign, public_cookie), clicks={"selector": 1})
        check(client.engagement(campaign, public_cookie, same_session) == 204, "second view in same session")
        repeat = dict(first, grant=client.analytics_grant(campaign, public_cookie), session="2" * 32, clicks={"source": 1})
        check(client.engagement(campaign, public_cookie, repeat) == 204, "repeat session recorded")
        row = campaign_rows(db, "c.id = ?", (campaign,))[0]
        check((row["visit"], row["session_count"], row["active_seconds"], row["scroll_depth"], row["contact"]) == (3, 2, 3, 81, 1),
              "visit, session, time, depth and contact totals")
        check(row["first_visit_at"] < row["last_visit_at"], "visit times ordered")
        opaque = db.execute("SELECT engagement_id FROM prospects WHERE crm_key = 'test-0'").fetchone()[0]
        dashboard = "/preview/?admin=1&prospect=" + opaque
        _, _, prospect_html = client.call(dashboard, headers={"Cookie": cookie})
        check(b"Website engagement" in prospect_html and b"Deepest scroll</dt><dd>81%" in prospect_html and
              b"Repeat sessions</dt><dd>1" in prospect_html, "per-prospect dashboard metrics")
        check(b"Website engagement" not in client.call(dashboard)[2], "prospect report requires admin")
        check(b"@example.test" not in prospect_html and first["session"].encode() not in prospect_html,
              "report excludes addresses and session IDs")
        check(db.execute("SELECT session_key FROM engagement_sessions LIMIT 1").fetchone()[0] != first["session"],
              "browser session IDs are stored only as keyed digests")

        # Move this synthetic deadline to the cutoff without relying on a scheduler or weakening production code.
        db.execute("UPDATE campaigns SET expires_at = ? WHERE id = ?", (int(time.time()), one["id"]))
        check(client.call(asset, headers={"Cookie": public_cookie})[0] == 410, "expired asset denied exactly at deadline")
        status, _, expired = client.call("/preview/?p=" + one["id"], headers={"Cookie": public_cookie})
        check(status == 410 and b"This preview has expired." in expired, "branded expired page")
        check(client.engagement(campaign, public_cookie, follow) == 410, "expired CTA denied")
        check(client.receipt(key, sent) == 204 and client.call(asset, headers={"Cookie": public_cookie})[0] == 410,
              "send replay cannot reopen an expired preview")
        check(admin_bulk(client, cookie, csrf, "extend", [one], 2)[0] == 303, "expired link extended")
        check(client.call(asset, headers={"Cookie": public_cookie})[0] == 200, "extension retains original link")
        check(admin_bulk(client, cookie, csrf, "activate", others)[0] == 303, "bulk activation")
        check(all(row["activated_at"] is not None for row in campaign_rows(db, "p.crm_key IN ('test-1', 'test-2')")),
              "bulk activated both campaigns")
        check(admin_bulk(client, cookie, csrf, "expire", others)[0] == 303, "bulk expiration")
        check(all(row["expires_at"] <= int(time.time()) for row in campaign_rows(db, "p.crm_key IN ('test-1', 'test-2')")),
              "bulk expired both campaigns")
        check(admin_bulk(client, cookie, csrf, "archive", [one, *others])[0] == 303, "bulk archive")
        check(client.call(asset, headers={"Cookie": public_cookie})[0] == 404, "archived asset denied")
        check(admin_bulk(client, cookie, csrf, "reactivate", [one, *others])[0] == 303, "bulk reactivation")
        row = campaign_rows(db, "c.id = ?", (one["id"],))[0]
        check(row["visit"] == 3 and row["contact"] == 1 and row["archived_at"] is None, "historical counts preserved")
        check(row["expires_at"] - row["activated_at"] == 259200, "reactivation begins fresh window")
        check(client.call(asset, headers={"Cookie": public_cookie})[0] == 404, "pre-archive proof remains invalid")
        rotated = "wgsp_" + one["id"] + "=" + proof(one["id"], config["link_key"], row["generation"])
        check(client.call(asset, headers={"Cookie": rotated})[0] == 200, "reactivated link and assets available")
        check(admin_bulk(client, cookie, csrf, "revoke", others)[0] == 303, "bulk revoke")
        old_bookkeeping = int(time.time()) - 3 * 86400
        db.execute("UPDATE engagement_views SET issued_at = ?", (old_bookkeeping,))
        db.execute("UPDATE engagement_sessions SET touched_at = ?", (old_bookkeeping,))

    backups, restored, preserved, corrupt = (root / name for name in ("backups", "restored", "preserved", "corrupt"))
    for directory in (backups, restored, preserved, corrupt):
        directory.mkdir()
    cli(public, "maintain", private, backups)
    cli(public, "maintain", private, backups)
    snapshots = [path for path in backups.iterdir() if path.is_dir()]
    check(len(snapshots) == 1, "daily maintenance idempotent")
    cli(public, "restore", restored, snapshots[0])
    cli(public, "restore", preserved, snapshots[0], "--preserve-links")
    with sqlite3.connect(restored / "preview.sqlite3") as db:
        check(db.execute("SELECT visit, contact, revoked_at FROM campaigns WHERE id = ?", (one["id"],)).fetchone()[:2] == (3, 1),
              "snapshot contains historical analytics")
        check(db.execute("SELECT revoked_at FROM campaigns WHERE id = ?", (one["id"],)).fetchone()[0] is not None,
              "default restore closes access")
        check(db.execute("SELECT COUNT(*) FROM assets").fetchone()[0] == 1, "snapshot includes binary assets")
        check(db.execute("SELECT COUNT(*) FROM engagement_views").fetchone()[0] ==
              db.execute("SELECT COUNT(*) FROM engagement_sessions").fetchone()[0] == 0,
              "maintenance prunes short-lived engagement bookkeeping")
    with sqlite3.connect(preserved / "preview.sqlite3") as db:
        check(db.execute("SELECT revoked_at FROM campaigns WHERE id = ?", (one["id"],)).fetchone()[0] is None,
              "explicit restore preserves access state")
    check(json.loads((preserved / "config.json").read_text()) == config, "exact configuration recovered")
    check(json.loads((restored / "config.json").read_text())["link_key"] != config["link_key"], "default restore rotates link key")
    (snapshots[0] / "config.json").write_text("{}")
    cli(public, "restore", corrupt, snapshots[0], success=False)
    check(not list(corrupt.iterdir()), "corrupt snapshot publishes nothing")
    return one["id"], asset, rotated, restored, preserved


def test_migration(root, public, client):
    old = root / "legacy"
    old.mkdir()
    shutil.copytree(root / "wgs-preview-private/concepts", old / "concepts")
    shutil.copyfile(root / "wgs-preview-private/prospects.json", old / "prospects.json")
    shutil.copyfile(root / "wgs-preview-private/config.json", old / "config.json")
    config = json.loads((old / "config.json").read_text())
    config.pop("send_key")
    (old / "config.json").write_text(json.dumps(config))
    now = int(time.time())
    legacy_id = "9" * 32
    old_state = {"campaigns": {legacy_id: {
        "slug": "baseline", "label": "Legacy synthetic", "activated_at": now - 900,
        "expires_at": now - 900 + 259200, "revoked_at": None, "counts": dict.fromkeys(EVENTS, 4),
    }}}
    (old / "state.json").write_text(json.dumps(old_state))
    cli(public, "migrate", old)
    cli(public, "migrate", old)
    after = json.loads((old / "config.json").read_text())
    check(after["link_key"] == config["link_key"] and after["password_hash"] == config["password_hash"], "existing sign-in and links keep their keys")
    with sqlite3.connect(old / "preview.sqlite3") as db:
        row = db.execute("SELECT id, expires_at, visit, generation FROM campaigns").fetchone()
        check(row == (legacy_id, now - 900 + 259200, 4, 0), "legacy ID, deadline and counts survive")
    check(json.loads((old / "state.json").read_text()) == old_state, "original registry available for rollback")
    return old, legacy_id, proof(legacy_id, config["link_key"])


def test_sqlite_upgrade(root, public):
    old = root / "sqlite-v1"
    old.mkdir()
    shutil.copyfile(root / "wgs-preview-private/config.json", old / "config.json")
    with sqlite3.connect(old / "preview.sqlite3") as db:
        db.executescript((public / "preview/schema-001.sql").read_text())
        db.execute("INSERT INTO prospects (id, crm_key, name) VALUES (1, 'upgrade-test', 'Synthetic upgrade')")
        db.execute("INSERT INTO contents VALUES (?, ?)", ("upgrade-test", gzip.compress(b"<!doctype html><body><!--EXPIRY--></body>")))
        db.execute("""INSERT INTO campaigns (id, prospect_id, campaign_key, content_id, label, created_at, visit, contact)
                   VALUES (?, 1, 'test', 'upgrade-test', 'Synthetic upgrade', 0, 6, 2)""", ("7" * 32,))
    backups, copy = root / "v1-backups", root / "v1-restored"
    backups.mkdir()
    copy.mkdir()
    cli(public, "backup", old, backups)
    snapshot = next(directory for directory in backups.iterdir() if directory.is_dir())
    cli(public, "restore", copy, snapshot, "--preserve-links")
    with sqlite3.connect(copy / "preview.sqlite3") as db:
        check(db.execute("SELECT visit, contact FROM campaigns").fetchone() == (6, 2), "version one snapshot restores")
        check(db.execute("PRAGMA user_version").fetchone()[0] == 2, "restore upgrades older schema")
    cli(public, "upgrade", old)
    cli(public, "upgrade", old)
    with sqlite3.connect(old / "preview.sqlite3") as db:
        check(db.execute("PRAGMA user_version").fetchone()[0] == 2, "existing database upgraded")
        check(db.execute("SELECT visit, contact, first_visit_at, session_count FROM campaigns").fetchone() ==
              (6, 2, None, 0), "upgrade preserves counters without inventing visits")
        check(re.fullmatch("[a-f0-9]{32}", db.execute("SELECT engagement_id FROM prospects").fetchone()[0]),
              "existing prospects receive opaque IDs")


def start_server(public, root, private, client):
    env = dict(ENV, WGS_PREVIEW_PRIVATE=str(private) if private else "")
    server_log = root / "server.log"
    with server_log.open("ab") as log:
        server = subprocess.Popen([PHP, "-d", f"session.save_path={root / 'sessions'}",
                                   "-S", f"127.0.0.1:{client.port}", "-t", str(public)], env=env,
                                  stdout=log, stderr=log)
    for _ in range(100):
        try:
            client.call("/preview/")
            return server
        except OSError:
            if server.poll() is not None:
                break
            time.sleep(0.05)
    server.terminate()
    server.wait(timeout=5)
    raise RuntimeError("PHP test server could not start")


def test_git_install(root, public, private, client):
    host = root / "git-host"
    site = host / "public_html"
    target = host / "wgs-preview-private"
    shutil.copytree(public, site)
    files = {name: base64.b64encode((private / name).read_bytes()).decode()
             for name in ("config.json", "preview.sqlite3")}
    body = json.dumps(files, separators=(",", ":")).encode()
    proof = hashlib.sha256(body).hexdigest()
    pin = subprocess.check_output(["python3", str(REPO / "scripts/provision-private-previews.py"),
                                   "pin", str(private)]).strip()
    (site / "preview/install.pin").write_bytes(pin)
    server = start_server(site, root, None, client)
    try:
        route = "/preview/?provision=1"
        headers = {"X-WGS-Install": proof, "Content-Type": "application/octet-stream"}
        check(client.call(route)[2] == pin, "pinned release is discoverable")
        check(client.call(route, "POST", body)[0] == 403, "unproven provision refused")
        check(client.call(route, "POST", b"other", headers)[0] == 422, "modified provision refused")
        target.mkdir()
        check(client.call(route, "POST", body, headers)[0] == 409, "preexisting directory protected")
        target.rmdir()
        check(client.call(route, "POST", body, headers)[0] == 201, "atomic private provision")
        check(client.call(route, "POST", body, headers)[0] == 409, "second provision refused")
        check((target / "config.json").stat().st_mode & 0o777 == 0o600, "private file permissions")
        client.login((root / "password").read_text().splitlines()[1].split(": ", 1)[1])
    finally:
        server.terminate()
        server.wait(timeout=5)


def main():
    with tempfile.TemporaryDirectory(prefix="wgs-engine-test-") as workspace:
        root = Path(workspace)
        public, private = root / "public_html", root / "wgs-preview-private"
        (private / "concepts").mkdir(parents=True)
        public.mkdir()
        (root / "sessions").mkdir()
        shutil.copytree(REPO / "preview", public / "preview")
        with socket.socket() as listener:
            listener.bind(("127.0.0.1", 0))
            client = Client(listener.getsockname()[1])
        template = '<!doctype html><html lang="en"><title>Synthetic concept</title><body><p><!--EXPIRY--></p><h1>Synthetic concept</h1>{}</body></html>'
        (private / "concepts/baseline.html").write_text(template.format(""))
        (private / "prospects.json").write_text('[{"slug":"baseline","name":"Baseline fixture"}]')
        (root / "password").write_text(cli(public, private, client.origin + "/preview/"))
        test_git_install(root, public, private, client)
        image = root / "pool.png"
        image.write_bytes(png())
        page = root / "image.html"
        page.write_text(template.format('<img alt="Synthetic fixture" src="{{asset:pool.png}}">'))
        cli(public, "register", private, "image", "Test with image", page, root)
        page.write_text(page.read_text().replace("Synthetic concept", "Different synthetic concept"))
        cli(public, "register", private, "image-other", "Other image template", page, root)
        test_sqlite_upgrade(root, public)
        old, legacy_id, legacy_token = test_migration(root, public, client)
        server = start_server(public, root, old, client)
        try:
            status, _, _ = client.call("/preview/?p=" + legacy_id, headers={"Cookie": f"wgsp_{legacy_id}={legacy_token}"})
            check(status == 200, "legacy access works through the migration and router")
        finally:
            server.terminate()
            server.wait(timeout=5)
        server = start_server(public, root, private, client)
        try:
            campaign_id, asset, cookie, restored, preserved = test_lifecycle(root, public, private, client)
        finally:
            server.terminate()
            server.wait(timeout=5)
        for storage, expected in [(restored, 404), (preserved, 200)]:
            server = start_server(public, root, storage, client)
            try:
                check(client.call(asset, headers={"Cookie": cookie})[0] == expected, "restored asset authorization")
                check(client.call("/preview/?p=" + campaign_id, headers={"Cookie": cookie})[0] == expected,
                      "restored HTML authorization")
            finally:
                server.terminate()
                server.wait(timeout=5)
    print("Passed preview migration, 2,500-record bulk lifecycle, send failure/replay, expiry, guarded assets, filtered engagement and snapshot restoration.")


if __name__ == "__main__":
    main()
