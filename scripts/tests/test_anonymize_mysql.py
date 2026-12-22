"""Opt-in real MySQL round trip, using only artificial input."""
import importlib.util
import os
from pathlib import Path
import tempfile
import unittest

spec = importlib.util.spec_from_file_location("anonymizer_mysql", Path(__file__).parents[1] / "anonymize-database.py")
a = importlib.util.module_from_spec(spec)
spec.loader.exec_module(a)


@unittest.skipUnless(os.environ.get("CAPS_TEST_DOCKER") == "1", "requires local Docker (set CAPS_TEST_DOCKER=1)")
class MysqlRoundTripTest(unittest.TestCase):
    def test_round_trip(self):
        # Minimal SQL types, but complete current allowlisted schema.
        # The real CAPS migration schema is checked separately.
        ddl = []
        for table, fields in a.POLICY.items():
            cols = []
            for name, kind in fields.items():
                typ = ("INT PRIMARY KEY" if kind == "id" else "INT" if kind in {"integer", "boolean"}
                       else "DATETIME" if kind == "date" else "LONGBLOB" if kind == "blob" else "TEXT")
                cols.append(f"{a.qi(name)} {typ}")
            ddl.append(f"CREATE TABLE {a.qi(table)} ({','.join(cols)});")
        ddl += [
            "CREATE TABLE graphql_tokens (token_hash TEXT);",
            "CREATE TABLE logs (detail TEXT);",
        ]
        data = [
            "INSERT INTO users (id,username,name,number,givenname,surname,email,admin,password,supervisor) VALUES "
            "(900,'ORIGINAL-USER','ORIGINAL-NAME','123456','ORIGINAL-FIRST','ORIGINAL-LAST','private@example.net',1,'ORIGINAL-PASSWORD',0);",
            "INSERT INTO degrees (id,name,academic_year) VALUES (800,'ORIGINAL-DEGREE',2025);",
            "INSERT INTO curricula (id,name,degree_id,credits_per_year) VALUES (700,'ORIGINAL-CURRICULUM',800,'60,60');",
            "INSERT INTO proposals (id,user_id,curriculum_id,state,modified,note) VALUES (600,900,700,'approved','2025-01-01 09:00:00','ORIGINAL-NOTE');",
            "INSERT INTO attachments (id,user_id,proposal_id,filename,mimetype,comment,data) VALUES "
            "(500,900,600,'ORIGINAL-FILENAME','application/pdf','ORIGINAL-COMMENT',X'4f524947494e414c2d424c4f42');",
            "INSERT INTO form_templates (id,name,text,code,notify_emails) VALUES (400,'ORIGINAL-TEMPLATE','ORIGINAL-TEXT','ORIGINAL-CODE','private@example.net');",
            "INSERT INTO forms (id,form_template_id,user_id,state,data,template_text) VALUES (300,400,900,'submitted','ORIGINAL-DATA','ORIGINAL-TEMPLATE');",
            "INSERT INTO graphql_tokens VALUES ('ORIGINAL-TOKEN');",
            "INSERT INTO logs VALUES ('ORIGINAL-LOG');",
        ]
        with tempfile.TemporaryDirectory() as work:
            folder = Path(work)
            source, schema, output = (folder / f for f in ("source.sql", "schema.sql", "fixture.sql"))
            source.write_text("\n".join(ddl + data), encoding="utf-8")
            schema.write_text("\n".join(ddl), encoding="utf-8")
            a.anonymize(source, output, "mysql:8.4", False)
            self.assertTrue(output.exists())
            self.assertEqual(output.stat().st_mode & 0o777, 0o600)
            self.assertNotIn("CREATE TABLE", output.read_text())
            self.assertNotIn("4f524947494e414c", output.read_text().lower())
            with a.DockerMysql("mysql:8.4") as db:
                db.restore(schema)
                db.restore(output)
                values = db.query(
                    "SELECT JSON_ARRAY(u.id,u.username,u.email,p.id,p.state,p.note,c.name,d.academic_year,"
                    "a.filename,LEFT(HEX(a.data),10),a.comment) FROM caps_source.users u "
                    "JOIN caps_source.proposals p ON p.user_id=u.id "
                    "JOIN caps_source.curricula c ON c.id=p.curriculum_id "
                    "JOIN caps_source.degrees d ON d.id=c.degree_id "
                    "JOIN caps_source.attachments a ON a.proposal_id=p.id"
                )
                self.assertEqual(len(values), 1)
                self.assertEqual(values[0][:5], [1, "fixture-user-1", "users-1@example.org", 1, "approved"])
                self.assertEqual(values[0][7:10], [2025, "attachments-1.pdf", "255044462D"])
                self.assertTrue(values[0][5].startswith("Synthetic"))
                self.assertTrue(values[0][10].startswith("Synthetic"))
                self.assertEqual(db.query("SELECT JSON_ARRAY(COUNT(*)) FROM caps_source.graphql_tokens"), [[0]])
                self.assertEqual(db.query("SELECT JSON_ARRAY(COUNT(*)) FROM caps_source.logs"), [[0]])
                self.assertEqual(db.query("SELECT JSON_ARRAY(code,notify_emails) FROM caps_source.form_templates"), [["", ""]])


if __name__ == "__main__":
    unittest.main()
