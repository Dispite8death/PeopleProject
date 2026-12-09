"""Durable ACK-retry без многодневных дубликатов переписки; только temporary SQLite."""

import json
import tempfile
import unittest

from ledger import Ledger


def read_job(identity):
    return {"id": identity, "kind": "thread", "payload": {"threadId": "fixture"}}


class RetentionTests(unittest.TestCase):
    def test_unacked_body_survives_restart_then_id_and_fingerprint_survive_ack(self):
        with tempfile.TemporaryDirectory() as root:
            ledger = Ledger(root, "host")
            ledger.claim(read_job("read1"))
            ledger.finish("read1", "delivered", {"messages": [{"text": "SYNTHETIC_BODY"}]})
            fingerprint = ledger.db.execute("SELECT fingerprint FROM receipts").fetchone()[0]
            ledger.close()
            ledger = Ledger(root, "host")
            self.assertIn("SYNTHETIC_BODY", json.dumps(ledger.pending()))
            ledger.acknowledged("read1")
            row = ledger.db.execute("SELECT fingerprint,envelope FROM receipts").fetchone()
            self.assertEqual(row["fingerprint"], fingerprint)
            self.assertIsNone(row["envelope"])
            self.assertEqual(ledger.db.execute("SELECT COUNT(*)FROM provenance").fetchone()[0], 1)
            ledger.close()
            ledger = Ledger(root, "host")
            self.assertFalse(ledger.claim(read_job("read1")))
            self.assertEqual(ledger.pending(), [])
            ledger.close()

    def test_legacy_acked_read_bodies_pruned_but_terminal_and_write_bodies_kept(self):
        with tempfile.TemporaryDirectory() as root:
            ledger = Ledger(root, "host")
            for identity in ("legacy", "pending"):
                ledger.claim(read_job(identity))
                ledger.finish(identity, "delivered", {"messages": [{"text": identity}]})
            ledger.db.execute("UPDATE receipts SET state='acked' WHERE id='legacy'")
            write = {"id": "write", "kind": "message", "payload": {"text": "fixture"}}
            ledger.claim(write)
            ledger.finish("write", "delivered", {"threadId": "fixture", "accepted": True})
            ledger.acknowledged("write")
            ledger.db.execute("UPDATE receipts SET envelope=? WHERE id='legacy'", ('{"legacy":"body"}',))
            ledger.db.commit()
            ledger.close()
            ledger = Ledger(root, "host")
            rows = {r["id"]: r for r in ledger.db.execute("SELECT * FROM receipts")}
            self.assertIsNone(rows["legacy"]["envelope"])
            self.assertIsNotNone(rows["write"]["envelope"])
            self.assertIsNotNone(rows["pending"]["envelope"])
            self.assertEqual(len(rows), 3)
            self.assertEqual(ledger.pending()[0][0], "pending")
            ledger.close()


if __name__ == "__main__":
    unittest.main()
