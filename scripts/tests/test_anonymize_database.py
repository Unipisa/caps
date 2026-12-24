"""Pure unit tests: no Docker daemon or source dump required."""
import datetime as dt
import importlib.util
import io
import re
import sys
import unittest
from pathlib import Path
from unittest.mock import patch

spec = importlib.util.spec_from_file_location("anonymizer", Path(__file__).parents[1] / "anonymize-database.py")
a = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = a
spec.loader.exec_module(a)


class AnonymizerTest(unittest.TestCase):
    def setUp(self):
        self.maps = {table: {900: 2, 901: 1} for table in a.POLICY}
        self.shift = dt.timedelta(days=28)

    def test_schema_is_allowlisted(self):
        known = {table: list(fields) for table, fields in a.POLICY.items()}
        a.assert_policy(known | {"logs": ["private_payload"], "graphql_tokens": ["token_hash"],
                                 "mcp_client_assertions": ["assertion_hash", "expires_at"]})
        for altered in [
            known | {"unexpected": ["id"]},
            known | {"users": known["users"] + ["new_private_field"]},
            known | {"users": known["users"][:-1]},
        ]:
            with self.assertRaises(a.FixtureError):
                a.assert_policy(altered)

    def test_user_values_are_synthetic(self):
        row = dict(id=900, username=13, name=12, givenname=4, surname=7, number=6,
                   email=23, admin=1, supervisor=0, password=1)
        result = a.transform("users", row, self.maps, self.shift)
        self.assertEqual(result["id"], 2)
        self.assertEqual(result["username"], "fixture-user-2")
        self.assertEqual(result["email"], "users-2@example.org")
        self.assertEqual(result["password"], "!disabled-fixture-password!")
        self.assertEqual(result["admin"], 1)

    def test_proposal_remaps_references_preserves_state_and_dates(self):
        row = dict(id=900, user_id=901, curriculum_id=900, state="approved",
                   modified="2025-01-01 09:30:00", submitted_date=None,
                   approved_date="2025-01-01 09:30:00", note=5000)
        clean = a.transform("proposals", row, self.maps, self.shift)
        self.assertEqual(clean["user_id"], 1)
        self.assertEqual(clean["curriculum_id"], 2)
        self.assertEqual(clean["modified"], "2025-01-29 09:30:00")
        self.assertEqual(clean["approved_date"], clean["modified"])
        self.assertIsNone(clean["submitted_date"])
        self.assertEqual(clean["state"], "approved")
        self.assertTrue(clean["note"].startswith("Synthetic"))
        for changes in ({"user_id": 666}, {"state": "unknown"}, {"modified": "not-a-date"}):
            with self.assertRaises(a.FixtureError):
                a.transform("proposals", row | changes, self.maps, self.shift)

    def test_binary_and_comment_only_attachments(self):
        row = dict(id=900, filename=14, mimetype=16, user_id=901, proposal_id=900,
                   data=1000000, comment=10, created=None)
        result = a.transform("attachments", row, self.maps, self.shift)
        self.assertEqual(result["data"], a.PDF)
        self.assertTrue(result["data"].startswith(b"%PDF-"))
        self.assertEqual(result["filename"], "attachments-2.pdf")
        self.assertEqual(result["mimetype"], "application/pdf")
        comment = a.transform("attachments", row | {"filename": None, "data": None}, self.maps, self.shift)
        self.assertIsNone(comment["filename"])
        self.assertIsNone(comment["data"])
        self.assertEqual(a.transform("attachments", row | {"data": 0}, self.maps, self.shift)["data"], b"")

    def test_form_template_and_secrets_replaced(self):
        template = dict(id=900, name=34, text=1, enabled=1, require_approval=0,
                        notify_emails=1, code=1, notes=3)
        result = a.transform("form_templates", template, self.maps, self.shift)
        self.assertEqual(result["code"], "")
        self.assertEqual(result["notify_emails"], "")
        self.assertEqual(result["text"], a.TEMPLATE)
        row = dict(id=900, form_id=901, email=30, secret=1, created="2025-01-01 10:00:00")
        opinion = a.transform("form_auths", row, self.maps, self.shift)
        self.assertRegex(opinion["secret"], r"^[a-f0-9]{64}$")
        self.assertEqual(opinion["email"], "form_auths-2@example.org")

    def test_projection_never_selects_raw_sensitive_fields(self):
        self.assertEqual(a.projection("documents", "data", False), "OCTET_LENGTH(`data`)")
        self.assertEqual(a.projection("users", "password", False), "IF(`password` IS NULL,NULL,1)")
        self.assertEqual(a.projection("form_templates", "code", False), "IF(`code` IS NULL,NULL,1)")
        self.assertEqual(a.projection("exams", "name", True), "`name`")
        self.assertEqual(a.projection("users", "name", True), "CHAR_LENGTH(`name`)")
        self.assertIn("SHA2", a.projection("thesis_defenses", "venue", False, "secret-random-salt"))

    def test_safe_sql_literals(self):
        self.assertEqual(a.sql(None), "NULL")
        self.assertEqual(a.sql(7), "7")
        self.assertEqual(a.sql(b"\x00\xff"), "X'00ff'")
        self.assertEqual(a.sql("'\\\n"), "CONVERT(X'275c0a' USING utf8mb4)")
        self.assertNotIn("DROP TABLE", a.sql("';DROP TABLE users;--"))

    def test_output_is_data_only_with_consistent_ids(self):
        class EmptyDB:
            def query(self, statement):
                # Empty source except for one valid synthetic projected user row.
                if re.search(r"FROM `fixture`\.`users` ORDER BY id$", statement):
                    return [[900]]
                if re.search(r"FROM `fixture`\.`users` WHERE id>0 ", statement):
                    return [dict(id=900, username=15, name=10, givenname=4, surname=4,
                                 number=6, email=24, admin=0, supervisor=0, password=1)]
                return []
        output = io.StringIO()
        with patch("sys.stderr", io.StringIO()):
            a.write_fixture(EmptyDB(), "fixture", output)
        text = output.getvalue()
        self.assertIn("INSERT INTO `users`", text)
        self.assertNotIn("CREATE TABLE", text)
        self.assertNotIn("`graphql_tokens`", text)
        self.assertNotIn("`settings`", text)
        self.assertNotIn("900,", text)
        self.assertIn(a.sql("fixture-user-1"), text)
        self.assertIn("COMMIT", text)


if __name__ == "__main__":
    unittest.main()
