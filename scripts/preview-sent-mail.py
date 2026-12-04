#!/usr/bin/env python3
"""Confirm matching outreach in Titan Sent over read-only IMAP."""
import argparse
import email
import fcntl
import hashlib
import hmac
import imaplib
import json
import os
import re
import ssl
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timezone
from email import policy
from email.utils import getaddresses, parsedate_to_datetime
from pathlib import Path

LINK = re.compile(r"""https://[^\s<>"']+?\?open=1#access=([a-f0-9]{32})\.([a-f0-9]{64})(?![a-f0-9])""")
MAIL_LIMIT = 24_000_000
BATCH_SIZE = 100


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def digest(key, value):
    return hmac.new(key.encode(), value, hashlib.sha256).hexdigest()


def addresses(message, field):
    return [address.lower() for _, address in getaddresses(message.get_all(field, [])) if address]


def sent_event(raw, base, key, sender, occurred_at):
    message = email.message_from_bytes(raw, policy=policy.default)
    to = addresses(message, "To")
    if addresses(message, "From") != [sender] or len(to) != 1 or addresses(message, "Cc") or addresses(message, "Bcc"):
        return None
    matches = set()
    for part in message.walk():
        if part.get_content_type() not in ("text/html", "text/plain") or part.get_content_disposition() == "attachment":
            continue
        for link in LINK.finditer(part.get_content(errors="replace")):
            url = urllib.parse.urlsplit(link[0])
            if (url.scheme, url.netloc, url.path) == (base.scheme, base.netloc, base.path):
                matches.add((link[1], link[2]))
    if len(matches) != 1:
        return None
    campaign, proof = matches.pop()
    identity = str(message.get("Message-ID") or "") or hashlib.sha256(raw).hexdigest()
    return {
        "source": "titan-sent",
        "event_id": hashlib.sha256((identity + ":" + campaign).encode()).hexdigest(),
        "campaign_id": campaign,
        "proof": proof,
        "recipient_hash": digest(key, ("recipient:" + to[0]).encode()),
        "result": "sent",
        "occurred_at": occurred_at,
    }


def post_event(endpoint, key, event, opener):
    body = json.dumps(event, separators=(",", ":")).encode()
    timestamp = str(int(time.time()))
    request = urllib.request.Request(endpoint, data=body, headers={
        "Content-Type": "application/json",
        "X-WGS-Timestamp": timestamp,
        "X-WGS-Signature": digest(key, timestamp.encode() + b"." + body),
    })
    try:
        with opener.open(request, timeout=15) as response:
            if response.status != 204:
                raise RuntimeError("Unexpected send confirmation response")
            return True
    except urllib.error.HTTPError as error:
        if error.code in (404, 422):
            return False
        raise RuntimeError(f"Send confirmation failed (HTTP {error.code})") from None


def imap_data(response):
    status, data = response
    if status != "OK":
        raise RuntimeError("Titan did not complete a read-only IMAP request")
    return data


def message_metadata(connection, uid):
    for value in imap_data(connection.uid("FETCH", str(uid), "(RFC822.SIZE INTERNALDATE)")):
        if isinstance(value, bytes):
            size = re.search(rb"RFC822.SIZE (\d+)", value)
            date = re.search(rb'INTERNALDATE "([^"]+)"', value)
            if size and date:
                sent = parsedate_to_datetime(date[1].decode().replace("-", " ", 2))
                return int(size[1]), int(sent.timestamp())
    if not imap_data(connection.uid("SEARCH", None, "UID", str(uid)))[0]:
        return None
    raise RuntimeError("Titan returned incomplete Sent message metadata")


def read_message(connection, uid):
    records = imap_data(connection.uid("FETCH", str(uid), "(BODY.PEEK[])"))
    for record in records:
        if isinstance(record, tuple) and isinstance(record[1], bytes):
            return record[1]
    if not imap_data(connection.uid("SEARCH", None, "UID", str(uid)))[0]:
        return None
    raise RuntimeError("Titan returned an incomplete Sent message")


def save_cursor(path, validity, uid):
    temp = path.with_suffix(".tmp")
    temp.write_text(json.dumps({"uidvalidity": validity, "uid": uid}) + "\n", encoding="utf-8")
    os.replace(temp, path)


def poll(private):
    os.umask(0o077)
    config = json.loads((private / "config.json").read_text(encoding="utf-8"))
    mailbox = json.loads((private / "sent-mail.json").read_text(encoding="utf-8"))
    base = urllib.parse.urlsplit(config["base_url"])
    if base.scheme != "https" or not base.hostname or not re.fullmatch(r"[a-f0-9]{64}", config["send_key"]):
        raise ValueError("Set the production HTTPS preview URL and send key first")
    sender = mailbox.get("sender", mailbox["username"]).lower()
    start = int(mailbox["start_at"])
    if start < 1:
        raise ValueError("Set start_at to the first authorized send timestamp")
    cursor_path = private / "sent-mail-cursor.json"
    with (private / "sent-mail.lock").open("a", encoding="utf-8") as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return
        with imaplib.IMAP4_SSL(mailbox["host"], ssl_context=ssl.create_default_context(), timeout=20) as connection:
            imap_data(connection.login(mailbox["username"], mailbox["password"]))
            folder = mailbox.get("sent_folder", "Sent")
            if not isinstance(folder, str) or re.search(r'["\\\r\n]', folder):
                raise ValueError("The Sent mailbox name contains unsupported characters")
            imap_data(connection.select('"' + folder + '"', readonly=True))
            _, values = connection.response("UIDVALIDITY")
            if not values or not values[0]:
                raise RuntimeError("Titan did not supply a Sent folder UID validity identifier")
            validity = int(values[0])
            cursor = json.loads(cursor_path.read_text()) if cursor_path.exists() else {"uidvalidity": validity, "uid": 0}
            if cursor["uidvalidity"] != validity:
                raise RuntimeError("Sent folder identity changed. Check the folder before resetting its cursor")
            since = datetime.fromtimestamp(start, timezone.utc).strftime("%d-%b-%Y")
            candidates = imap_data(connection.uid("SEARCH", None, "UID", f"{cursor['uid'] + 1}:*", "SINCE", since))
            uids = sorted(int(uid) for uid in (candidates[0] or b"").split() if int(uid) > cursor["uid"])
            opener = urllib.request.build_opener(NoRedirect)
            accepted = skipped = oversized = 0
            endpoint = config["base_url"] + "?receipt=1"
            for uid in uids[:BATCH_SIZE]:
                metadata = message_metadata(connection, uid)
                if metadata is not None:
                    size, occurred_at = metadata
                    if occurred_at > int(time.time()):
                        break
                    if size > MAIL_LIMIT:
                        oversized += 1
                    elif occurred_at >= start:
                        raw = read_message(connection, uid)
                        event = sent_event(raw, base, config["send_key"], sender, occurred_at) if raw is not None else None
                        if event is not None:
                            if post_event(endpoint, config["send_key"], event, opener):
                                accepted += 1
                            else:
                                skipped += 1
                save_cursor(cursor_path, validity, uid)
            if accepted or skipped or oversized:
                print(f"Preview send confirmations accepted={accepted} unmatched={skipped} oversized={oversized}")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("private", type=Path)
    args = parser.parse_args()
    try:
        poll(args.private.resolve(strict=True))
    except (OSError, ValueError, KeyError, RuntimeError, imaplib.IMAP4.error) as error:
        # IMAP errors and paths can include private credentials or message excerpts.
        detail = str(error) if type(error) is RuntimeError else type(error).__name__
        print(f"Preview Sent poll failed: {detail}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
