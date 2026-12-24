#!/usr/bin/env python3
"""Generate a data-only CAPS MySQL fixture from a trusted local mysqldump.

Python standard library + Docker. No upload, no production connection.
The original dump is never rewritten. See docs/anonymized-fixtures.md.
"""
from __future__ import annotations

import argparse
import datetime as dt
import gzip
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import sys
import tempfile
import time


class FixtureError(Exception):
    pass


def columns(**groups):
    """Explicit field policy: no default pass-through."""
    result = {"id": "id"}
    for kind, names in groups.items():
        for name in names.split():
            if name in result:
                raise AssertionError(name)
            result[name] = kind
    return result


# Every kept field is classified. Reference fields are handled separately below.
POLICY = {
    "users": columns(label="username name givenname surname number email", boolean="admin supervisor", password="password"),
    "degrees": columns(label="name", integer="years academic_year enable_sharing default_group_id",
                       boolean="approval_confirmation rejection_confirmation submission_confirmation enabled attachment_confirmation",
                       text="approval_message rejection_message submission_message free_choice_message note_label note_default thesis_session_notes"),
    "curricula": columns(label="name", integer="degree_id", text="notes", credits="credits_per_year"),
    "groups": columns(label="name", integer="degree_id"),
    "exams": columns(label="name code", sector="sector", integer="credits", text="notes"),
    "tags": columns(label="name"),
    "tags_exams": columns(integer="tag_id exam_id"),
    "exams_groups": columns(integer="exam_id group_id"),
    "compulsory_exams": columns(integer="year position exam_id curriculum_id"),
    "compulsory_groups": columns(integer="year position group_id curriculum_id"),
    "free_choice_exams": columns(integer="year position curriculum_id group_id"),
    "proposals": columns(integer="user_id curriculum_id", state="state", date="modified submitted_date approved_date", text="note"),
    "chosen_exams": columns(integer="credits exam_id proposal_id compulsory_group_id compulsory_exam_id chosen_year free_choice_exam_id"),
    "chosen_free_choice_exams": columns(label="name", integer="credits proposal_id chosen_year"),
    "attachments": columns(label="filename mimetype", integer="user_id proposal_id", blob="data", text="comment", date="created"),
    "proposal_auths": columns(integer="proposal_id", label="email", secret="secret", date="created"),
    "documents": columns(label="filename mimetype", integer="owner_id user_id", blob="data", text="comment", date="created"),
    "form_templates": columns(label="name", template="text", boolean="enabled require_approval",
                              empty="notify_emails code", text="notes"),
    "forms": columns(integer="form_template_id user_id", state="state", date="date_submitted date_managed modified",
                     form="data", template="template_text"),
    "form_attachments": columns(label="filename mimetype", integer="user_id form_id", blob="data", text="comment", date="created"),
    "form_auths": columns(integer="form_id", label="email", secret="secret", date="created"),
    "degree_sessions": columns(label="name", date="start_date created modified", session="type", text="instructions",
                               boolean="ask_bachelor_university ask_second_examiners"),
    "thesis_defenses": columns(integer="degree_session_id user_id enrollment_year source_form_id",
                               label="title venue phone bachelor_university bachelor_degree",
                               state="state", date="scheduled_at submitted_at managed_at created modified",
                               boolean="public", text="proposed_second_examiners"),
    "thesis_defense_advisors": columns(integer="thesis_defense_id", label="name email"),
    "thesis_defense_attachments": columns(integer="thesis_defense_id", label="filename mimetype", date="created", blob="data"),
}
# Do not even query the contents of these tables.
DISCARD = {"settings", "logs", "graphql_tokens", "mcp_oauth_grants", "mcp_client_assertions", "caps_change_events",
           "caps_change_sequence", "cake_migrations", "phinxlog", "sessions"}
SYSTEM_SCHEMAS = {"information_schema", "mysql", "performance_schema", "sys"}
SPECIAL_REFS = {"owner_id": "users", "source_form_id": "forms", "default_group_id": "groups"}
# All *_id fields in the current retained schema are references.
REFERENCE_TARGETS = {"user": "users", "degree": "degrees", "curriculum": "curricula",
                     "group": "groups", "exam": "exams", "tag": "tags", "proposal": "proposals",
                     "compulsory_group": "compulsory_groups", "compulsory_exam": "compulsory_exams",
                     "free_choice_exam": "free_choice_exams", "form_template": "form_templates",
                     "form": "forms", "degree_session": "degree_sessions", "thesis_defense": "thesis_defenses"}
PUBLIC_LABELS = {"degrees": {"name"}, "curricula": {"name"}, "groups": {"name"},
                 "exams": {"name", "code", "sector"}, "tags": {"name"}}
STATES = {"draft", "submitted", "approved", "rejected"}
FILE_TABLES = {"attachments", "documents", "form_attachments", "thesis_defense_attachments"}
TEMPLATE = "# Synthetic fixture form\n\nThis template contains no source text."
FORM = '{"fixture":"Synthetic form response"}'


def qi(identifier):
    return "`" + identifier.replace("`", "``") + "`"


def sql(value):
    """Use hex literals, avoiding SQL escaping and client SQL-mode dependence."""
    if value is None:
        return "NULL"
    if isinstance(value, int):
        return str(value)
    if isinstance(value, bytes):
        return "X'" + value.hex() + "'"
    if isinstance(value, str):
        return "CONVERT(X'" + value.encode("utf-8").hex() + "' USING utf8mb4)"
    raise FixtureError("Unsupported fixture value type")


def target_for(column):
    if column in SPECIAL_REFS:
        return SPECIAL_REFS[column]
    if column.endswith("_id"):
        return REFERENCE_TARGETS[column[:-3]]
    return None


def assert_policy(schema):
    unexpected = set(schema) - set(POLICY) - DISCARD
    if unexpected:
        raise FixtureError("Unexpected tables: " + ", ".join(sorted(unexpected)))
    for table, fields in POLICY.items():
        if table not in schema:
            raise FixtureError(f"Missing table: {table}; migrate the source copy to the matching CAPS schema first.")
        extra = set(schema[table]) - fields.keys()
        missing = fields.keys() - set(schema[table])
        if extra or missing:
            raise FixtureError(f"Schema mismatch in {table}: unexpected={sorted(extra)}, missing={sorted(missing)}")


def integer(value, context):
    if isinstance(value, bool):
        return int(value)
    if isinstance(value, int):
        return value
    if isinstance(value, str) and re.fullmatch(r"-?[0-9]{1,19}", value):
        return int(value)
    raise FixtureError(f"Invalid integer in {context}")


def synthetic_pdf():
    """A small valid PDF; never a source file."""
    stream = b"BT /F1 14 Tf 50 740 Td (Synthetic CAPS fixture) Tj ET"
    objects = [
        b"<< /Type /Catalog /Pages 2 0 R >>",
        b"<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>",
        b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
        b"<< /Length " + str(len(stream)).encode() + b" >>\nstream\n" + stream + b"\nendstream",
    ]
    content = b"%PDF-1.4\n"
    offsets = [0]
    for index, obj in enumerate(objects, 1):
        offsets.append(len(content))
        content += f"{index} 0 obj\n".encode() + obj + b"\nendobj\n"
    xref = len(content)
    content += f"xref\n0 {len(offsets)}\n0000000000 65535 f \n".encode()
    for pos in offsets[1:]:
        content += f"{pos:010d} 00000 n \n".encode()
    return content + f"trailer\n<< /Size {len(offsets)} /Root 1 0 R >>\nstartxref\n{xref}\n%%EOF\n".encode()


PDF = synthetic_pdf()


def projection(table, column, keep_labels, salt=""):
    kind = POLICY[table][column]
    field = qi(column)
    if keep_labels and column in PUBLIC_LABELS.get(table, set()):
        return field
    if kind in {"password", "secret", "empty", "template", "form"}:
        return f"IF({field} IS NULL,NULL,1)"
    if kind == "sector" or (table == "thesis_defenses" and column in {"venue", "bachelor_university", "bachelor_degree"}):
        # Preserve equal-category relationships while replacing actual labels.
        return f"CASE WHEN {field} IS NULL THEN NULL WHEN CHAR_LENGTH({field})=0 THEN '' ELSE SHA2(CONCAT({sql(salt)},LOWER({field})),256) END"
    if kind in {"label", "text", "template", "form", "empty", "password", "secret", "blob", "sector"}:
        # No original personal text, passwords, executable code, or binary content
        # ever leaves the isolated MySQL container, even in a temporary JSON row.
        length = "OCTET_LENGTH" if kind == "blob" else "CHAR_LENGTH"
        return f"{length}({field})"
    return field


def exam_code(record_id):
    alphabet = "0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ"
    if not 0 < record_id < 36**5:
        raise FixtureError("Too many exams for synthetic catalogue codes")
    result = ""
    for _ in range(5):
        record_id, rem = divmod(record_id, 36)
        result = alphabet[rem] + result
    return result


def shift_date(value, shift, context):
    if not isinstance(value, str):
        raise FixtureError(f"Unexpected date type in {context}")
    try:
        if len(value) == 10:
            return (dt.date.fromisoformat(value) + shift).isoformat()
        date = dt.datetime.fromisoformat(value)
        if date.tzinfo is not None:
            raise ValueError()
        return (date + shift).isoformat(sep=" ")
    except (ValueError, OverflowError):
        raise FixtureError(f"Invalid or out-of-range date in {context}") from None


def transform(table, row, mappings, shift, keep_labels=False):
    old_id = integer(row["id"], f"{table}.id")
    new_id = mappings[table][old_id]
    out = {}
    for column, kind in POLICY[table].items():
        value = row[column]
        context = f"{table}.{column}"
        ref = target_for(column)
        if column == "id":
            value = new_id
        elif value is None:
            pass
        elif ref is not None:
            source_id = integer(value, context)
            if source_id not in mappings[ref]:
                raise FixtureError(f"Orphan reference in {context}; no fixture written.")
            value = mappings[ref][source_id]
        elif keep_labels and column in PUBLIC_LABELS.get(table, set()):
            if not isinstance(value, str):
                raise FixtureError(f"Unexpected catalogue label type in {context}")
        elif kind == "integer":
            value = integer(value, context)
            if not -2147483648 <= value <= 2147483647:
                raise FixtureError(f"Out-of-range integer in {context}")
        elif kind == "boolean":
            value = integer(value, context)
            if value not in (0, 1):
                raise FixtureError(f"Unexpected boolean in {context}")
        elif kind == "date":
            value = shift_date(value, shift, context)
        elif kind == "state":
            if value not in STATES:
                raise FixtureError(f"Unknown state in {context}")
        elif kind == "session":
            if value not in {"bachelor", "master"}:
                raise FixtureError(f"Unknown session type in {context}")
        elif kind == "credits":
            if not isinstance(value, str) or not re.fullmatch(r"[0-9]{0,4}(,[0-9]{0,4})*", value):
                raise FixtureError(f"Unexpected credits-per-year format in {context}")
        elif kind == "password":
            value = "!disabled-fixture-password!"
        elif kind == "secret":
            # Never keep real opinion access credentials. No usable link is exported.
            value = secrets.token_hex(32)
        elif kind == "empty":
            value = ""
        elif kind == "blob":
            value = b"" if value == 0 else PDF
        elif kind == "form":
            value = FORM
        elif kind == "template":
            value = TEMPLATE
        elif kind == "sector" or (table == "thesis_defenses" and column in {"venue", "bachelor_university", "bachelor_degree"}):
            if not isinstance(value, str) or (value and not re.fullmatch(r"[a-f0-9]{64}", value)):
                raise FixtureError(f"Unexpected synthetic category in {context}")
            value = ("SEC-" if kind == "sector" else "Fixture category ") + value[:10] if value else ""
        elif kind == "text":
            # Coarse length buckets preserve short/long record patterns, not exact length.
            # Keep within common VARCHAR(255) and TEXT limits.
            size = integer(value, context)
            value = "" if size == 0 else ("Synthetic text. " * (1 if size <= 32 else 4 if size <= 255 else 12)).strip()
            if size > 4096 and column not in {"notes"}:
                value = ("Synthetic text. " * 300).strip()
        elif kind == "label":
            size = integer(value, context)
            if table in FILE_TABLES and column in {"filename", "mimetype"}:
                if row["data"] is not None and row["data"] > 0:
                    value = f"{table}-{new_id}.pdf" if column == "filename" else "application/pdf"
                elif column == "filename":
                    value = "" if size == 0 else f"{table}-{new_id}.bin"
                else:
                    value = "" if size == 0 else "application/octet-stream"
            elif column == "email":
                value = "" if size == 0 else f"{table}-{new_id}@example.org"
            elif table == "users":
                value = {"username": f"fixture-user-{new_id}", "name": f"Student {new_id}",
                         "givenname": f"Student{new_id}", "surname": "Fixture", "number": str(900000 + new_id)}[column]
                if size == 0 and column == "number":
                    value = ""
            elif table == "exams" and column == "code":
                value = exam_code(new_id)
            elif column == "phone":
                value = "" if size == 0 else "000000000"
            else:
                value = "" if size == 0 else f"Fixture {table} {column} {new_id}"
        else:
            raise FixtureError(f"Unhandled policy in {context}")
        out[column] = value
    return out


def require_local_docker():
    # Reject common ssh:// and tcp:// Docker endpoints before streaming the dump.
    # A local socket can still proxy another daemon; only use one you trust.
    host = os.environ.get("DOCKER_HOST")
    if host and not host.startswith(("unix://", "npipe://")):
        raise FixtureError("Remote Docker hosts are not allowed for sensitive dumps.")
    if not host or os.environ.get("DOCKER_CONTEXT"):
        result = subprocess.run(["docker", "context", "inspect", "--format", "{{.Endpoints.docker.Host}}"],
                                stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True)
        if result.returncode or not result.stdout.strip().startswith(("unix://", "npipe://")):
            raise FixtureError("Choose a trusted local Docker context before processing a source dump.")


class DockerMysql:
    def __init__(self, image):
        self.image = image
        self.name = "caps-anonymizer-" + secrets.token_hex(8)
        self.password = secrets.token_hex(24)
        self.started = False

    def __enter__(self):
        require_local_docker()
        # No network access, host volumes, published ports or persistent named volumes.
        env = os.environ | {"MYSQL_ROOT_PASSWORD": self.password}
        result = subprocess.run(["docker", "run", "--detach", "--name", self.name, "--network", "none",
                                 "-e", "MYSQL_ROOT_PASSWORD", "-e", "MYSQL_DATABASE=caps_source", self.image,
                                 "--skip-log-bin", "--local-infile=0", "--socket=/tmp/caps-fixture.sock"], env=env, stdout=subprocess.DEVNULL,
                                stderr=subprocess.DEVNULL)
        if result.returncode:
            self.close()
            raise FixtureError("Unable to start isolated MySQL; check Docker and image availability.")
        self.started = True
        try:
            for _ in range(120):
                # MySQL's bootstrap server runs with networking disabled. Wait for
                # PID 1 to become the final mysqld before importing.
                ready = subprocess.run(["docker", "exec", self.name, "sh", "-c",
                                        'test "$(cat /proc/1/comm)" = mysqld'],
                                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
                if ready.returncode == 0 and self._call(["-e", "SELECT 1"]).returncode == 0:
                    return self
                time.sleep(1)
            raise FixtureError("MySQL was not ready after 120 seconds.")
        except BaseException:
            self.close()
            raise

    def __exit__(self, *_):
        self.close()

    def close(self):
        result = subprocess.run(["docker", "rm", "-fv", self.name], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        if result.returncode and self.started:
            raise FixtureError(f"Cleanup failed. Remove disposable source container and volumes: docker rm -fv {self.name}")
        self.started = False

    def _call(self, args, stdin=None, stdout=subprocess.PIPE):
        # Pass MYSQL_PWD through the environment, not command-line arguments.
        return subprocess.run(["docker", "exec", "-i", "-e", "MYSQL_PWD", self.name,
                               "mysql", "--no-defaults", "--protocol=socket", "--socket=/tmp/caps-fixture.sock", "-uroot", "--batch", "--raw",
                               "--skip-column-names", "--default-character-set=utf8mb4", "--local-infile=0", *args],
                              env=os.environ | {"MYSQL_PWD": self.password}, stdin=stdin,
                              stdout=stdout, stderr=subprocess.DEVNULL)

    def restore(self, path):
        # gzip.GzipFile does not provide decompressed bytes via fileno(); use a
        # pipe and chunked copy for compressed or uncompressed inputs.
        import shutil
        env = os.environ | {"MYSQL_PWD": self.password}
        with (gzip.open(path, "rb") if path.suffix == ".gz" else path.open("rb")) as source:
            p = subprocess.Popen(["docker", "exec", "-i", "-e", "MYSQL_PWD", self.name, "mysql",
                                  "--no-defaults", "--protocol=socket", "--socket=/tmp/caps-fixture.sock", "-uroot", "--default-character-set=utf8mb4",
                                  "--local-infile=0", "--binary-mode", "caps_source"],
                                 env=env, stdin=subprocess.PIPE, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            try:
                with p.stdin:
                    shutil.copyfileobj(source, p.stdin, 1024 * 1024)
                status = p.wait()
            except BaseException:
                p.kill()
                p.wait()
                raise
            if status:
                raise FixtureError("Dump import failed; verify source MySQL version and dump options.")

    def query(self, statement):
        result = self._call(["-e", statement])
        if result.returncode:
            raise FixtureError("Database query failed (raw MySQL diagnostic suppressed to avoid exposing source data).")
        try:
            return [json.loads(line) for line in result.stdout.splitlines()]
        except (ValueError, UnicodeError):
            raise FixtureError("Unexpected MySQL JSON output.") from None


def read_schema(db):
    rows = db.query("SELECT JSON_ARRAY(TABLE_SCHEMA,TABLE_NAME,TABLE_TYPE) FROM information_schema.TABLES "
                    "WHERE TABLE_SCHEMA NOT IN ('mysql','sys','information_schema','performance_schema')")
    schemas = {row[0] for row in rows}
    if len(schemas) != 1:
        raise FixtureError("Expected exactly one non-empty application schema in the dump.")
    schema = schemas.pop()
    if any(row[2] != "BASE TABLE" for row in rows):
        raise FixtureError("Views or non-table objects are not supported in the source schema.")
    fields = {row[1]: [] for row in rows}
    for table, column in db.query("SELECT JSON_ARRAY(TABLE_NAME,COLUMN_NAME) FROM information_schema.COLUMNS "
                                  f"WHERE TABLE_SCHEMA={sql(schema)} ORDER BY ORDINAL_POSITION"):
        fields[table].append(column)
    assert_policy(fields)
    return schema, fields


def table_ref(schema, table):
    return qi(schema) + "." + qi(table)


def write_fixture(db, schema, output, keep_labels=False):
    # Remap every table ID independently. No reverse mapping is exported.
    mappings = {}
    for table in POLICY:
        ids = db.query(f"SELECT JSON_ARRAY(id) FROM {table_ref(schema, table)} ORDER BY id")
        ids = [integer(row[0], table + ".id") for row in ids]
        if len(ids) != len(set(ids)) or any(i < 1 for i in ids):
            raise FixtureError(f"Invalid or duplicate primary keys in {table}")
        new_ids = list(range(1, len(ids) + 1))
        secrets.SystemRandom().shuffle(new_ids)
        mappings[table] = dict(zip(ids, new_ids))
    # Global whole-week shift preserves intervals and weekday patterns.
    shift = dt.timedelta(weeks=secrets.choice([-8, -7, -6, -5, -4, 4, 5, 6, 7, 8]))
    output.write("-- CAPS synthetic data fixture. Import ONLY into an empty migrated test database.\n"
                 "-- Original SQL, DDL, secrets and files are not included.\n"
                 "SET NAMES utf8mb4;\nSET @caps_fixture_fk = @@FOREIGN_KEY_CHECKS;\n"
                 "SET FOREIGN_KEY_CHECKS=0;\nSTART TRANSACTION;\n")
    salt = secrets.token_hex(32)
    for table, fields in POLICY.items():
        pairs = ",".join(f"'{c}',{projection(table, c, keep_labels, salt)}" for c in fields)
        # Bound client memory by reading 500 rows at a time (source blobs and original
        # free text are reduced to lengths in SQL).
        last = 0
        count = 0
        while True:
            rows = db.query(f"SELECT JSON_OBJECT({pairs}) FROM {table_ref(schema, table)} "
                            f"WHERE id>{last} ORDER BY id LIMIT 500")
            if not rows:
                break
            for row in rows:
                clean = transform(table, row, mappings, shift, keep_labels)
                names = ",".join(qi(c) for c in clean)
                values = ",".join(sql(v) for v in clean.values())
                output.write(f"INSERT INTO {qi(table)} ({names}) VALUES ({values});\n")
                last = integer(row["id"], table + ".id")
                count += 1
        if count != len(mappings[table]):
            raise FixtureError(f"Row count mismatch in {table}")
        print(f"{table}: {count} rows", file=sys.stderr)
    output.write("COMMIT;\nSET FOREIGN_KEY_CHECKS=@caps_fixture_fk;\n")


def anonymize(source, destination, image, keep_labels):
    if destination.exists() or destination.is_symlink():
        raise FixtureError("Output already exists; choose a new path.")
    if not source.is_file():
        raise FixtureError("Source must be a regular SQL or SQL.gz file.")
    # Output is private and created atomically, never overwriting an existing file.
    fd, temp = tempfile.mkstemp(prefix=".caps-fixture-", suffix=".tmp", dir=destination.parent)
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as file:
            with DockerMysql(image) as db:
                print("Restoring dump inside disposable isolated MySQL...", file=sys.stderr)
                db.restore(source)
                schema, _ = read_schema(db)
                print("Schema validated; generating synthetic fixture...", file=sys.stderr)
                write_fixture(db, schema, file, keep_labels)
                file.flush()
                os.fsync(file.fileno())
        os.link(temp, destination)
    finally:
        Path(temp).unlink(missing_ok=True)


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("source", type=Path, help="Local trusted mysqldump .sql or .sql.gz")
    parser.add_argument("output", type=Path, help="New data-only fixture SQL path (must not exist)")
    parser.add_argument("--mysql-image", default="mysql:8.4", help="Trusted compatible official MySQL image")
    parser.add_argument("--keep-catalogue-labels", action="store_true",
                        help="Retain degree/curriculum/group/exam/tag labels, exam codes/sectors (review for private data)")
    args = parser.parse_args(argv)
    try:
        anonymize(args.source, args.output, args.mysql_image, args.keep_catalogue_labels)
    except KeyboardInterrupt:
        print("Interrupted; incomplete output removed.", file=sys.stderr)
        return 130
    except (FixtureError, OSError, subprocess.SubprocessError, KeyError) as exc:
        # Avoid dumping exceptions or raw input records; OSError may include paths.
        print("Anonymization failed: " + (str(exc) if isinstance(exc, FixtureError)
                                        else "Check Docker, input/output permissions and source schema."), file=sys.stderr)
        return 1
    print("Fixture written. Review re-identification risk before sharing or publishing it.", file=sys.stderr)
    return 0


if __name__ == "__main__":
    sys.exit(main())
