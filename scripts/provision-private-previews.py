"""Pin or deliver an offline, checkpointed preview seed. No private data enters Git."""
import argparse
import base64
import hashlib
import urllib.error
import urllib.request
import json
import sqlite3
from contextlib import closing
from pathlib import Path

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("action", choices=("pin", "deliver"))
parser.add_argument("private_directory", type=Path)
args = parser.parse_args()
private = args.private_directory.resolve()
database = private / "preview.sqlite3"
if any(Path(str(database) + suffix).exists() for suffix in ("-wal", "-journal")):
    parser.error("Use a clean offline seed or verified SQLite backup.")
with closing(sqlite3.connect(database.as_uri() + "?mode=ro&immutable=1", uri=True)) as db:
    if db.execute("PRAGMA integrity_check").fetchone() != ("ok",):
        parser.error("Database integrity check failed.")
    if db.execute("SELECT COUNT(*) FROM campaigns WHERE activated_at IS NOT NULL").fetchone()[0]:
        parser.error("Only a draft seed can be provisioned.")
files = {name: base64.b64encode((private / name).read_bytes()).decode("ascii")
         for name in ("config.json", "preview.sqlite3")}
body = json.dumps(files, separators=(",", ":")).encode()
if len(body) > 2 * 1024 * 1024:
    parser.error("Seed exceeds the one-time HTTPS install size limit.")
proof = hashlib.sha256(body).hexdigest()
pin = hashlib.sha256(proof.encode()).hexdigest()
if args.action == "pin":
    print(pin)
else:
    host = "webgirl.studio"
    path = "/preview/?provision=1"
    if json.loads((private / "config.json").read_text())["base_url"] != "https://webgirl.studio/preview/":
        parser.error("Wrong private configuration for this host.")
    class RefuseRedirect(urllib.request.HTTPRedirectHandler):
        def redirect_request(self, *args):
            return None

    client = urllib.request.build_opener(RefuseRedirect())
    url = "https://" + host + path
    try:
        with client.open(url, timeout=20) as probe:
            if probe.status != 200 or probe.read(65) != pin.encode():
                parser.exit(1, "Host has no matching install pin. No data sent.\n")
        request = urllib.request.Request(url, data=body, headers={
            "Content-Type": "application/octet-stream", "X-WGS-Install": proof,
        })
        with client.open(request, timeout=30) as response:
            if response.status != 201:
                parser.exit(1, f"Unexpected install status {response.status}.\n")
    except urllib.error.HTTPError as error:
        parser.exit(1, f"Host returned HTTP {error.code}. Verify deployment before retrying.\n")
    print("Private seed installed. Verify the admin dashboard.")
