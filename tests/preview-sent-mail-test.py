"""Test the Titan connection and matching with a synthetic read-only mailbox."""
import importlib.util
import json
import tempfile
import unittest
import urllib.error
from datetime import datetime, timezone
from email.message import EmailMessage
from pathlib import Path
from unittest.mock import patch
from urllib.parse import urlsplit

SCRIPT = Path(__file__).resolve().parents[1] / "scripts/preview-sent-mail.py"
SPEC = importlib.util.spec_from_file_location("wgs_sent", SCRIPT)
MAIL = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(MAIL)
BASE = "https://example.test/preview/"
SENT = int(datetime(2026, 10, 1, 12, 0, tzinfo=timezone.utc).timestamp())


def make_message(host=BASE, sender="studio@example.test", cc=None):
    letter = EmailMessage()
    letter["From"] = f"Liana <{sender}>"
    letter["To"] = "Recipient <test@example.test>"
    letter["Message-ID"] = "<message-id@example.test>"
    if cc:
        letter["Cc"] = cc
    link = host + "?open=1#access=" + "1" * 32 + "." + "2" * 64
    letter.set_content("Synthetic outreach.\n" + link, cte="quoted-printable")
    letter.add_alternative(f'<a href="{link}">Review</a>', subtype="html", cte="quoted-printable")
    return letter.as_bytes()


class Folder:
    def __init__(self, message):
        self.message = message
        self.readonly = False

    def __enter__(self):
        return self

    def __exit__(self, *unused):
        pass

    def login(self, username, password):
        return "OK", []

    def select(self, folder, readonly):
        self.readonly = readonly
        if folder != '"Sent"' or not self.readonly:
            raise AssertionError("Only readonly Sent is allowed")
        return "OK", [b"1"]

    def response(self, name):
        return "UIDVALIDITY", [b"42"]

    def uid(self, verb, uid, request, *extra):
        if verb == "SEARCH":
            return "OK", [b"20"]
        if verb == "FETCH" and request == "(RFC822.SIZE INTERNALDATE)":
            return "OK", [f'20 (UID 20 RFC822.SIZE {len(self.message)} INTERNALDATE "01-Oct-2026 22:00:00 +1000")'.encode()]
        if self.readonly and verb == "FETCH" and request == "(BODY.PEEK[])":
            return "OK", [(b"metadata", self.message), b")"]
        raise AssertionError("Unexpected mail operation")


class TestSentMail(unittest.TestCase):
    def test_exact_link_and_single_recipient(self):
        base = urlsplit(BASE)
        match = MAIL.sent_event(make_message(), base, "test-key", "studio@example.test", SENT)
        self.assertEqual(match["result"], "sent")
        self.assertEqual(match["occurred_at"], SENT)
        self.assertEqual(match["campaign_id"], "1" * 32)
        self.assertEqual(match["recipient_hash"], MAIL.digest("test-key", b"recipient:test@example.test"))
        self.assertNotIn("test@example.test", json.dumps(match))
        for message in (make_message(host="https://different.example/preview/"),
                        make_message(sender="wrong@example.test"), make_message(cc="extra@example.test")):
            self.assertIsNone(MAIL.sent_event(message, base, "test-key", "studio@example.test", SENT))

    def test_failed_confirmation_is_retryable(self):
        mailbox = {"host": "imap.example.test", "username": "studio@example.test", "password": "synthetic", "start_at": SENT - 10}
        with tempfile.TemporaryDirectory() as directory:
            private = Path(directory)
            (private / "config.json").write_text(json.dumps({"base_url": BASE, "send_key": "a" * 64}))
            (private / "sent-mail.json").write_text(json.dumps(mailbox))
            cursor = private / "sent-mail-cursor.json"
            folder = Folder(make_message())
            with patch.object(MAIL.imaplib, "IMAP4_SSL", return_value=folder), patch.object(MAIL, "post_event") as post:
                post.side_effect = [RuntimeError("synthetic temporary failure"), True]
                with self.assertRaises(RuntimeError):
                    MAIL.poll(private)
                self.assertFalse(cursor.exists())
                MAIL.poll(private)
                self.assertEqual(json.loads(cursor.read_text()), {"uidvalidity": 42, "uid": 20})
                self.assertEqual(post.call_args_list[0].args[2], post.call_args_list[1].args[2])
                self.assertEqual(post.call_args.args[2]["occurred_at"], SENT)
                MAIL.poll(private)
                self.assertEqual(post.call_count, 2)

    def test_server_failure_does_not_acknowledge_message(self):
        opener = unittest.mock.Mock()
        opener.open.side_effect = urllib.error.HTTPError(BASE, 503, "service unavailable", {}, None)
        with self.assertRaises(RuntimeError):
            MAIL.post_event(BASE + "?receipt=1", "test-key", {}, opener)


if __name__ == "__main__":
    unittest.main()
