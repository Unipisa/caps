# Experimental CAPS GraphQL API

Available at POST `/api/graphql` in the graphql-mcp branch image. This is a read-only, administrator-only first implementation, not a public API.

1. Use the existing CAPS database credentials or optionally provision a dedicated SELECT-only account as described in [analytics-database.md](analytics-database.md).
2. Set CAPS_ANALYTICS_ENABLED=true and all five CAPS_ANALYTICS database settings in caps.env.
3. Set CAPS_GRAPHQL_ENABLED=true and recreate CAPS to load its environment. The startup script applies database migrations, including the personal token table.
4. Sign in as an existing CAPS administrator and choose **Gestione → Analisi / Accesso API**, or visit `/analytics/api-access`. Give the token a name and choose 30, 90 or 365 days. Copy the full `caps_gql_...` secret when it is displayed; it cannot be retrieved again. Store it securely in your client as TOKEN. You can list and revoke only your own tokens from this page.
5. Use HTTPS for remote access (and disable debug mode). Personal tokens are scoped exclusively to the GraphQL POST endpoint and are stored only as SHA-256 digests in the main CAPS database, not the analytical database. Expiration, revocation and loss of administrator privileges are checked on each request. The earlier instance-configured CAPS_GRAPHQL_TOKEN_SHA256 and CAPS_GRAPHQL_TOKEN_USER remain optional for compatibility; remove them and recreate the container to disable the bootstrap credential. Never reuse the existing CAPS administrator bearer token.
6. Verify the endpoint (no analytical database access needed for this query):
```sh
curl -fsS https://caps.example.org/api/graphql \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  --data '{"query":"{ apiVersion }"}'
```
Expected response: `{"data":{"apiVersion":"1"}}`.

Try an aggregate with a parameter:
```sh
curl -fsS https://caps.example.org/api/graphql \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  --data '{"query":"query ($year: Int) { studyPlanStatistics(academicYear: $year, state: APPROVED) { rows { degreeName curriculumName academicYear state planCount studentCount } truncated } }","variables":{"year":2025}}'
```
The query-only schema supports introspection, variables and state enum. Counts describe plans and distinct students per curriculum/cohort/state; small groups (<5) are omitted. Empty data can be legitimate. One database-backed selection per request and at most 100 rows; `truncated` indicates a bounded response. No mutations; individual records require a separate explicit opt-in (see below). A signed-in admin session may also POST with its session CSRF token in the X-CSRF-Token header. A request without a valid bearer token or CSRF header can be rejected by CakePHP's CSRF middleware with HTTP 403 before the GraphQL controller runs. Disable the endpoint by setting CAPS_GRAPHQL_ENABLED=false.

Use synthetic or anonymized data until privacy/operational review and query timeouts/rate limiting are deployed. Native MCP and OAuth integration are described in [mcp.md](mcp.md).

## Built-in GraphQL Explorer

Open `/analytics/explorer` from **Gestione → Analisi / Accesso API → Apri GraphQL Explorer** while signed into CAPS as an administrator. The GraphiQL editor provides schema documentation, query autocomplete, variables, results and query history for the current page. It uses the existing CAPS session with the CSRF header; no personal bearer token is needed. The explorer is available only when CAPS_GRAPHQL_ENABLED is true, and each query is subject to the same API authorization and limits.

GraphiQL is bundled locally with React 17, in a separate JS/CSS build loaded only on this page. No CDN is required. Queries and variables are not persisted to browser storage. The production and development deploy scripts build both CAPS and the explorer; use `npm run watch:explorer` for its separate watch build if not using the Vite development server.

## Catalogue discovery and course demand

These fields use the same authenticated POST endpoint. If using a dedicated read-only account, apply the additional column grants in [analytics-database.md](analytics-database.md).

```graphql
{ degrees(academicYear: 2025) { rows { id name academicYear } truncated } }
```

```graphql
{ curricula(degreeId: 1) { rows { id name degreeId degreeName academicYear } truncated } }
```

```graphql
{ courses(search: "algebra", limit: 50) { rows { id code name sector credits } truncated } }
```

Catalogue fields order by increasing non-person ID. To paginate a truncated response, repeat the same query and filters with afterId set to the last returned ID. Each page defaults to 50 and has a maximum of 100 rows. Course search matches literal substrings of course name/code; sector is an exact filter. Catalogue credits are standard course credits, not each student's chosen credits.

```graphql
query Popularity($year: Int!, $degree: Int) {
  coursePopularity(academicYear: $year, degreeId: $degree, state: APPROVED, limit: 20) {
    rows { id code name sector credits planCount studentCount }
    truncated
  }
}
```

Use variables {"year": 2025, "degree": 1}. Actual degree IDs are discoverable via degrees. curriculumId is an optional filter. Popularity counts distinct proposal IDs and distinct students selecting each catalogue course in the programme cohort, defaults to APPROVED, and orders by distinct students, then distinct plans, then course ID. Counts are not enrollment or attendance and are not additive across courses. Multiple selected rows or proposals by one person do not inflate the distinct student count. Includes both required and elective catalogue selections; free-text courses are not included. Groups below five distinct students are omitted; this is a minimum guard rather than full disclosure prevention. Popularity returns a top-N ranking, not a cursor-paginated catalogue. Zero/low-count courses may not appear. Use one database-backed field per HTTP request.

```sh
curl -fsS https://caps.example.org/api/graphql \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  --data '{"query":"{ coursePopularity(academicYear: 2025, limit: 20) { rows { code name studentCount planCount } truncated } }"}'
```

## Individual records (administrator-only, opt-in)

Set `CAPS_ANALYTICS_RECORDS_ENABLED=true` in the CAPS service environment
and recreate the container. Keep `CAPS_GRAPHQL_ENABLED=true` and the existing
analytics connection configuration. No new migration or database account is
required if using the main CAPS database credentials.

**This expands what every existing authorized GraphQL and MCP credential can
retrieve.** It exposes identifiable student records including form values
and notes. Enable it only in an authorized environment and review existing
tokens/MCP grants, client data handling, access logs and retention. There is
no separate per-token record scope in this version. Set the flag to false
to remove these fields from both schemas without disabling aggregates.

Single-record queries return null for missing IDs:

```graphql
{
  proposal(id: 1846) {
    id userId state degreeName curriculumName academicYear
    submittedDate approvedDate note noteTruncated
    chosenExams {
      rows { id examId code name credits chosenYear sector }
      truncated
    }
    chosenFreeChoiceExams { rows { id name credits chosenYear } truncated }
    attachments {
      rows { id filename mimetype comment commentTruncated created userId downloadPath }
      truncated
    }
  }
}
```

```graphql
{
  form(id: 23) {
    id userId templateName formTemplateId state dateSubmitted dateManaged
    dataJson templateText
    attachments { rows { id filename mimetype created downloadPath } truncated }
  }
}
```

`dataJson` is the stored form values serialized as a JSON string; parse it
in the client if needed. `templateText` is the stored template snapshot,
not the current template definition. Each is selected only when requested
and returns a GraphQL field error if larger than 32 KiB.
Attachment metadata includes a relative browser download path; it requires
a separate authenticated CAPS browser session and cannot be used with the
GraphQL or MCP bearer. Attachment binary contents and signatures are not
retrieved by GraphQL. Notes and attachment comments are limited to 4096
characters with an accompanying truncation flag.

```graphql
{
  user(id: 996) {
    id username name givenname surname number email admin supervisor
    proposals(state: APPROVED, limit: 10) {
      rows { id degreeName curriculumName academicYear state }
      truncated
    }
    forms(limit: 10) { rows { id templateName state dateSubmitted } truncated }
  }
}
```

User relationships use the record's owner ID, not attachment uploader ID.
No passwords, password hashes, proposal/form sharing secrets, OAuth tokens,
or executable form-template code are exposed.

List fields:

| Query | Filters (all optional except marked) |
| --- | --- |
| `proposals` | userId, degreeId, curriculumId, academicYear, state |
| `forms` | userId, templateId, state (string), search (template name) |
| `users` | username (exact), number (exact), search (name, username, student number, email) |
| `proposalAttachments` | proposalId (required) |
| `formAttachments` | formId (required) |
| `chosenExams` | proposalId (required) |
| `chosenFreeChoiceExams` | proposalId (required) |

All list fields accept `afterId` and `limit`, default 20, maximum 100.
They return rows ordered by ID and a `truncated` indicator. Use the last
returned ID as `afterId` with the same filters for the next page. Search
matches literal substrings case-insensitively according to database collation.
Only one database-backed root selection per request is allowed as before;
nested record queries additionally share a budget of 24 reads and 500 rows.
Request smaller pages or individual records for deep selections.

For example:

```graphql
{
  proposals(academicYear: 2025, state: APPROVED, limit: 20) {
    rows { id userId degreeName curriculumName submittedDate }
    truncated
  }
}
```

```graphql
{
  users(search: "Rossi", limit: 10) {
    rows { id name username number }
    truncated
  }
}
```

MCP automatically discovers these fields via `graphql_schema`; no new tools
or OAuth client registration are necessary.

## Expanded read-only parity (M0–M7)

See [the parity implementation guide](graphql-parity-implementation.md) for
catalogue, degree sessions, thesis requests, form templates, and separately
scoped document downloads. The experimental [incremental change feed](graphql-sync.md) has been withdrawn.
