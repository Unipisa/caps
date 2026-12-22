# Read-only GraphQL parity: M0–M7

This feature branch adds read-only discovery and acquisition APIs; no OAuth
configuration or existing REST endpoint is changed. See the [parity contract](graphql-parity-contract.md)
and [incremental protocol](graphql-sync.md).

## Enable on a test deployment

Migrate the primary database using the ordinary CAPS migrations, including
the change ledger and token scope migrations. Enable the existing GraphQL
and analytics flags, configure the same DB credentials (or a separate
SELECT-only account), and set CAPS_ANALYTICS_RECORDS_ENABLED=true.
The API remains admin-only. Existing personal GraphQL credentials retain
their scope. The session-based Explorer shows the schema.

All record pages expose rows, truncated and nextCursor; pass the cursor as
afterId. Use small pages for deep selections: one database-backed root per
request, 24 record selections and 500 returned rows per request. Query
complexity and depth limits continue to apply.

## Examples

```graphql
{
  proposal(id: 123) {
    id state modified submittedDate approvedDate note
    user { id number name }
    chosenExams(limit: 30) { rows { id examId code name credits chosenYear } nextCursor truncated }
    chosenFreeChoiceExams { rows { id name credits chosenYear } nextCursor truncated }
    attachments { rows { id filename comment created author { id name } } nextCursor truncated }
    auths { rows { id email created } nextCursor truncated }
  }
}
```

```graphql
{
  proposals(academicYear: 2025, studentSearch: "Rossi", limit: 20) {
    rows { id state modified curriculumName }
    nextCursor truncated
  }
}
```

```graphql
{
  curriculum(id: 1) {
    id name creditsPerYear
    compulsoryExams { rows { id examId year position } nextCursor truncated }
    compulsoryGroups { rows { id groupId year position } nextCursor truncated }
    freeChoiceExams { rows { id groupId year position } nextCursor truncated }
  }
}
```

```graphql
{
  degreeSessions(type: MASTER, limit: 10) {
    rows {
      id name startDate
      thesisDefenses(limit: 5) { rows { id title state scheduledAt venue } nextCursor truncated }
    }
    nextCursor truncated
  }
}
```

```graphql
{
  user(id: 123) {
    id name number
    proposals { rows { id state } nextCursor truncated }
    forms { rows { id templateName state } nextCursor truncated }
    documents { rows { id filename comment apiDownloadPath } nextCursor truncated }
    thesisDefenses { rows { id title state } nextCursor truncated }
  }
}
```

## Document downloads (M7)

Set CAPS_ANALYTICS_FILES_ENABLED=true as well as the GraphQL and record flags.
In Analytics / API access generate a token with scope "Download file".
It is separate from the GraphQL bearer and MCP OAuth, expiring and revocable
through the same dashboard. The user's persisted administrator role is checked
on every download; ambient web sessions alone do not authorize this endpoint.

Get metadata first from GraphQL (e.g. documents, proposalAttachments,
formAttachments, thesisAttachment), then use apiDownloadPath from the result.
For instance:

```sh
curl -fS -H "Authorization: Bearer $FILE_TOKEN" \
  https://caps.example.org/api/files/documents/123 -o document.pdf
```

Allowed kinds: documents, proposal-attachments, form-attachments,
thesis-attachments. Binary data is excluded from GraphQL/MCP. Downloads are
attachments, are not cached, and are limited to 50 MiB; the server may
buffer up to this limit in the DB driver. A missing file (including a
comment-only row) returns 404; an oversized file returns 413.
Do not place tokens in URLs or give file tokens to a chatbot.

## Release gates still open

- M0: reconcile against the user's local archive of 3,200+ plans.
- M1–M6: verify fixtures and all real data variants on the test instance.
- M2: validate migration, permissions, concurrent commits and cascade
  behavior on MySQL and PostgreSQL. Monitor ledger growth; retention is not
  automated. DDL/TRUNCATE/restores require snapshot reset.
- M7: verify real binary downloads on both production DB drivers and review
  privacy/operational requirements. File checksums, range requests and bulk
  downloads are not implemented.
- M8 (release readiness and production review) is outside this implementation.
