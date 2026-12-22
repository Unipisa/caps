# Generating a private test fixture from a CAPS MySQL dump

Use the anonymizer on **your own machine or trusted local server**. Do not send
the original dump to ChatGPT, GitHub, CI, or an online anonymization service.

Requirements: Python 3.10+ and a local Docker Engine with access to a trusted
official MySQL image. No Python dependencies or connection to the production
database are needed.

## Create the fixture

Run from the root of the CAPS repository:

```sh
python3 scripts/anonymize-database.py /path/to/caps.sql /path/to/caps-fixture.sql
```

A gzip-compressed input (`.sql.gz`) is also supported. The default container
image is `mysql:8.4`; for an 8.0 dump, if necessary, use:

```sh
python3 scripts/anonymize-database.py --mysql-image mysql:8.0 caps.sql caps-fixture.sql
```

Use a version compatible with the source dump. The input must be a **trusted,
ordinary single-application mysqldump** containing CREATE TABLE statements
and data. A dump with `CREATE DATABASE`/ `USE` is supported if it contains one
non-system database with tables. If you need to re-export from the original
database, use your normal authenticated mysql client invocation with
`mysqldump --single-transaction --set-gtid-purged=OFF --no-tablespaces --hex-blob`.
The original is never changed. The utility refuses to overwrite a file.

The utility restores the source dump into a disposable Docker container with
no network, no host mounts, no published ports, and an ephemeral root password.
It removes the container and anonymous volumes on exit. Docker may retrieve
the chosen image from its registry before starting. Use a **local** Docker
daemon, not a remote Docker context. A sudden host crash or SIGKILL can leave
the disposable container and sensitive source database behind; check
`docker ps -a --filter name=caps-anonymizer-` and remove an abandoned
container and its volumes with `docker rm -fv CONTAINER`. Docker storage is
not securely erased by this procedure. Keep the workstation/VM and original
dump private.

## What is changed

* Every retained row ID is replaced with a randomly assigned integer,
  maintaining all explicitly classified foreign-key relationships; neither
  original IDs nor the reverse mapping are exported.
* Dates are shifted by a common random whole-week offset (4–8 weeks in either
  direction), keeping intervals and weekdays. Academic year, enrollment year,
  state, roles, credits, and teaching requirements are retained.
* Names, registration numbers, usernames and email addresses are synthetic.
  Password fields are deliberately invalid; create test-only credentials
  independently when testing login.
* Comments, notes, thesis titles, manually entered exam names, form response
  content and template text are replaced. Form code and notification addresses
  are cleared. Actual form field keys and semantics are **not** preserved.
* Document and attachment bytes become a small generated PDF (empty blobs and
  NULLs remain empty or NULL); filenames/MIME are synthetic. Original files
  and exact sizes are not copied.
* Thesis venues and prior university/degree labels, and exam sectors, are
  converted to synthetic categories while retaining equality across records.
* Catalogue labels and exam codes are synthetic by default. To retain public
  catalogue labels/codes/sectors for academic comparison, explicitly pass
  `--keep-catalogue-labels` **after reviewing these fields** for private text.
* Opinion request secrets are freshly random. Existing GraphQL/MCP tokens, client assertion replay digests,
  logs, application settings, sessions, migration history and change ledger
  are omitted entirely.

The script queries only allowlisted columns; private free text and blob data
are reduced to presence/length indicators in MySQL rather than being returned
to Python. It rejects unexpected tables, missing/extra columns on retained
tables, unknown states, invalid dates/IDs and orphan references. No SQL DDL,
original triggers, routines, database users or SQL comments are copied.
It writes a data-only fixture atomically, with owner-only permissions.
A failed run removes incomplete output. Diagnostics do not print raw records
or database errors.

The policy covers the schema on the `graphql-mcp` branch at M7. If your dump
uses an older or newer schema, the utility stops. Do not simply bypass the
allowlist: update the anonymization policy or migrate an **isolated copy** of
the source to a compatible schema, then retry.

## Restore into an empty migrated test database

The output does **not** contain CREATE TABLE statements and is not a full
CAPS backup. Create a fresh disposable MySQL database, configure CAPS to point
only at that test database, and run the normal CakePHP migrations:

```sh
cd backend
bin/cake migrations migrate
```

Then load the fixture using your test credentials, e.g. from a workstation
with the mysql client:

```sh
mysql -h 127.0.0.1 -P 3306 -u caps_test -p caps_fixture < /path/to/caps-fixture.sql
```

Adjust the host, port, account and database to match the **test** instance.
Do not import into an existing populated database or the original service.
The fixture uses explicit INSERT statements and a transaction, with foreign
key checks temporarily disabled to support cyclic catalogue relationships.
Source relationships are checked during generation before publication.
The change tracking triggers on the new database may generate initial load
events. Capture a new watermark after loading the fixture.
Settings are intentionally omitted; initialize test settings and test-only
identities/tokens as needed. Do not use the generated fixture for email or
other real integrations.

## Verification and privacy limits

The automated unit tests use synthetic source projections:

```sh
python3 -m unittest discover -s scripts/tests -v
```

The transformation, schema rejection, relationship validation, safe SQL
encoding, redaction, NULL/empty-file handling and data-only export are tested.
This is a realistic regression fixture, **not a guarantee of irreversible
anonymity**. Rare combinations of courses, academic years, role flags, row
counts, comments' coarse length buckets and relational patterns may still
allow re-identification. Even default output should be handled as private
until reviewed. In particular, do not publish or commit an unreviewed fixture
to a public repository. Treat fixtures retaining actual catalogue labels with
additional care. The script does not subsample records or check anonymity
against external datasets.

For the opt-in end-to-end Docker test, which generates its own artificial
MySQL dump and re-imports the output into another disposable MySQL container:

```sh
CAPS_TEST_DOCKER=1 python3 -m unittest discover -s scripts/tests -v
```

GitHub Actions runs this test with no private fixture data.
