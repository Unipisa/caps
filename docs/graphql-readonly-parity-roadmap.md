# CAPS GraphQL read-only parity roadmap

**Branch:** `graphql-mcp`. This is a staged implementation plan, not a claim that the listed features have already shipped. The static OAuth client and ChatGPT automatic OAuth setup are out of scope for this roadmap.

## Objectives and boundaries

* Provide read-only access to the information available to a CAPS administrator in the web interface, including historical/disabled records, while preserving the original REST API.
* Prioritize the existing external acquisitore: GET proposals, proposals/{id}, degrees, degrees/{id}, curricula, curricula/{id}, groups, exams and documents.
* Keep GraphQL an explicit, typed, allowlisted API; no public database schema, arbitrary SQL, mutations, password hashes, sharing secrets, OAuth credentials, session cookies or unredacted sensitive settings.
* Keep existing admin checks and `CAPS_GRAPHQL_ENABLED`, `CAPS_ANALYTICS_ENABLED`, `CAPS_ANALYTICS_RECORDS_ENABLED`. No mandatory separate DB account. Existing clients must opt in to expanded sensitive data; do not silently broaden existing credentials for binary download, logs or other sensitive subsets. Add finer read scopes/feature flags where required.
* MCP automatically discovers newly exposed GraphQL fields; it stays query-only. Large-scale machine synchronization should use direct GraphQL rather than a chatbot.
* All collection fields use bounded pagination. Keep existing fields and their semantics; new fields are additive. Preserve distinction between an individual's plan and aggregate anonymized statistics.

## Current inventory

| Domain | Existing GraphQL | Gap |
| --- | --- | --- |
| Proposals | proposal/proposals, dates, status, chosen exams, free choice, notes, attachments | Nested typed student, complete catalogue references and tags/requirements, opinion request metadata, filters and robust batch retrieval; incremental sync and deletions |
| Education catalogue | degrees, curricula, courses, coursePopularity | Single detail, groups, tags, degree settings, programme rules and position/year, credits per year, enabled/disabled data; course-to-group links |
| Forms and users | forms/form, user/users, nested proposals/forms, form data and template snapshot, attachments | Form template list/detail, form opinion metadata, all filters, documents/defenses links |
| Documents | Proposal/form attachment metadata and a browser download path | Student documents metadata (owner vs subject), binary access, signatures |
| Graduation | None | Degree sessions, thesis defense requests, advisers, attachment metadata, schedule and forms linkage |
| Admin views | Aggregate plans/course demand | Inventory dashboard, redacted logs/history, explicitly safe settings |
| External consumption | ID keyset pagination, one top-level DB selection, 24 reads/500 returned rows | Efficient nested batch queries, synchronization cursors, documentation, tests with actual archive |

Repository observations: the REST proposal detail contains Users, Curricula/Degrees, ChosenExams/Exams/Tags/requirements, ChosenFreeChoiceExams, Attachments/Users and ProposalAuths. Comments may be attachment records without a file. ProposalAuths stores recipient email, created date and a secret; a request is not itself a received opinion. Responses may be comments. The degree session model now uses type (bachelor/master), not a direct degree_id. ThesisDefense may carry source_form_id.

## Execution checklist (one milestone per reviewed branch commit/PR)

### M0 — Freeze parity contract and fixture baseline

- [ ] Create a field/filter mapping from the exact seven REST resource families listed above, web list/detail screens and the GraphQL schema. Mark fields supported, missing, intentionally excluded or deferred; capture aggregate semantics separately.
- [ ] Create sanitized, realistic fixtures from the current migrations: multiple plans per user; all statuses; null dates; disabled programmes; catalogue/free-choice exams; comments without files; multiple opinion requests; files; form and degree session links.
- [ ] Specify canonical IDs, dates/timezones, nullable fields, enum mapping, ordering, literal search, and not-found behavior. Inventory actual state and type values rather than inventing them.
- [ ] Add reusable integration test helpers on MySQL/PostgreSQL and SQLite where supported. Establish a GraphQL-to-REST comparison harness without logging private payloads.

**Done when:** baseline existing tests pass, mapping is reviewed, fixtures can run independently. Plan additional tests on the external archive using synthetic/anonymized data where feasible.

### M1 — Complete proposal acquisition

- [ ] Extend proposal/proposals with nested student summary/profile, curriculum/degree references, chosen exam catalogue and tag data, compulsory/free-choice requirement references, all available dates and notes.
- [ ] Represent attachment/comment entries faithfully, including comment-only records; expose attachment author metadata and safe file presence/metadata.
- [ ] Add opinionRequests with id, proposalId, recipient email, createdAt (and verified response metadata only if the underlying model supports it). Optionally add an auths compatibility alias; never select the secret. Do not equate requests to completed opinions or infer a reviewer from free text.
- [ ] Add filters corresponding to web/REST use: student ID/name/surname/number, year, degree/curriculum, state, selected catalogue/free-choice exam, date ranges. Keep existing filters; strict validation, prepared queries, deterministic ordering and deduplication.
- [ ] Add efficient paginated nested fetching/batching rather than an N+1 query for every selected row. Preserve safety limits; introduce explicit next-cursor information without breaking afterId/truncated. Support pages appropriate for bulk acquisition with bounded bytes, time, rows and fan-out.

**Done when:** every required field for a full proposal is retrievable in GraphQL; IDs, student information, dates, status, chosen exams, attachments/comments and redacted opinion metadata match the REST/UI source. Test missing IDs, drafts, shared data, Unicode, pagination, and credential/secret exclusion. Existing queries remain unchanged.

### M2 — Reliable incremental proposal synchronization (high priority)

A proposed modifiedSince filter on proposals.modified alone is insufficient: attachments/comments and opinion requests are independent rows, may be added/deleted without touching proposals, and old rows may lack an update timestamp. Implement a durable, transactional change feed.

- [ ] Audit every mutation path affecting proposals, chosen exams, free choices, attachment/comment rows and proposal_auths (UI, REST, bulk operations, CLI/import, cascade deletes); define which related profile/catalogue changes are included. Keep proposal domain dates unchanged.
- [ ] Design a monotonic revision/change ledger (proposal ID, operation UPSERT/DELETE, revision, changedAt, optional change categories; no personal payload or secret). Keep deletion tombstones even after the underlying row is gone. Store a durable sync epoch and retention boundary.
- [ ] Ensure change recording is atomic with writes, including child changes, deletes, parent cascades and transaction rollback. Choose database triggers or audited transactional application hooks after reviewing all writers; test actual MySQL/PostgreSQL behavior including cascade semantics. A simple auto-increment or timestamp is not sufficient to guarantee commit-order pagination: serialize revision allocation through a transactional lock or implement an equivalent committed-watermark protocol. Do not claim support for out-of-band database changes unless covered by the implementation.
- [ ] Provide `proposalChanges(after: SyncCursor, until: SyncCursor, limit: Int)` giving event data, nextCursor, hasMore and a committed high-water mark. Use opaque/string cursors (revisions need not fit GraphQL Int). Fetch the latest proposal by ID or a bounded batch of IDs; de-duplicate/replay idempotently and return a DELETE event when absent. Never filter the feed by current state in a way that loses records moving out of the selected state.
- [ ] For an initial export: capture watermark W **before** the full ID-keyset scan, scan existing proposals, then replay all events after W to reconcile concurrent changes. Keep cursor stable during partial failures and specify retention/expired-cursor behavior: require full resync, never silently skip events.
- [ ] Define shared-reference changes (student profile, curriculum/degree, course/group/tag). Either invalidate affected proposal snapshots or expose a separate reference change feed and document how the acquisitore joins/refreshes them. Do not silently leave denormalized fields stale. Extend incremental support to other resources after proposal feed is proven.
- [ ] Add indexes and operational retention strategy. No new mutation is exposed in GraphQL; revisions are generated by normal CAPS write paths.

**Done when:** after a snapshot, incremental replay yields the same normalized result as a fresh full export, for proposal edit/approval/rejection, chosen-exam add/remove/move, comment/attachment add/update/delete, opinion-request add/update/delete, proposal delete, same-second changes, concurrent commits, pagination and rollback. Reconcile against a copy of the user's existing >3,200-plan archive; report unmatched/missing/extra IDs and field discrepancies. Verify no full scans per poll.

### M3 — Complete educational configuration

- [ ] `degree(id)`, enriched `degrees`: name, academicYear, years, enabled, default group, safe messages/confirmations, sharing policy flags, notes and curricula/groups.
- [ ] `curriculum(id)`, enriched `curricula`: degree, credits per year, notes, compulsory exams/groups and free-choice definitions. Include position/year, linked exam/group and all actual constraints.
- [ ] `group(id)`, `groups`: degree reference, name and member courses; `course(id)`, enriched courses, tags, notes, credits, groups. Optionally add `exam(id)`/`exams` alias for REST migration if useful, preserving courses.
- [ ] Match UI filters including enabled, academic year, years, name/code, sector, credits and degree. Paginate child associations. Avoid cycles via controlled nested types/batching.

**Done when:** acquisitore can replace GET degrees, degrees/{id}, curricula, curricula/{id}, groups, exams without losing teaching rules, relationships or historical/disabled data. Validate against REST normalized records and fixtures with every requirement type.

### M4 — Student document catalogue

- [ ] `documents` and `document(id)`, plus user.documents: document ID, student userId (subject), owner/uploaderId, file name, MIME type, comment, creation date and safe file presence; explicitly distinguish subject from owner. Match actual REST/UI associations and filters.
- [ ] Add proposal/form/thesis attachment-specific lookup where appropriate, metadata fields and browser access path. Provide optional date/parent filters; no BLOB selected for list/detail metadata.
- [ ] Do not fabricate a document category: identify prior-career records and individualized admission prescriptions using reliable stored metadata; if CAPS lacks a category, document the gap and discuss an explicit classification feature separately.

**Done when:** document list/detailed metadata matches the existing acquisitore; tests prove no data blobs or secrets returned and distinguish requester/uploader/student identities.

### M5 — Degree sessions and thesis defenses

- [ ] `degreeSessions`, `degreeSession(id)`: bachelor/master type, name, start date, session instructions and flags, nested paginated defenses. Include past and future sessions, type/date range/search filters.
- [ ] `thesisDefenses`, `thesisDefense(id)`: student, source form ID/link, session, title, state, scheduled time, venue, submitted/managed timestamps, public flag, actual enrollment/previous-degree fields, proposed second examiners, advisers and attachment metadata.
- [ ] Add user.thesisDefenses and form.thesisDefenses (via source_form_id where present), session/state/date/venue/user filters, and a typed schedule view reusing CAPS schedule inclusion/timezone/public-name rules. Admin query may retrieve historical/private records; do not make a new unauthenticated GraphQL route.
- [ ] Include sensitive phone/adviser email only under the record-level policy; document privacy constraints and no public display of private records.

**Done when:** GraphQL mirrors session list, thesis defense list/detail/management read views and schedule; test bachelor/master, unscheduled/rejected, public/private and timezone/day boundaries, multiple requests per student and source-form links.

### M6 — Complete forms, users and relationships

- [ ] `formTemplates`, `formTemplate(id)`: name, enabled, text, notes, approval policy and authorized notification metadata. Executable form code is not needed for analysis; if literal source review is required, treat it as inert separately privileged text, never execute it via GraphQL.
- [ ] Extend forms with template/user references, state/user/date/template filters and explicit bounded form JSON/snapshot access; expose form opinion/sharing request metadata without secrets, complete attachment relationships.
- [ ] User filters for given name, surname, email, number, roles, and nested proposals, forms, documents, defenses. Expose status and relationships reflected in actual web interface, no credential data.
- [ ] Extend reference change feeds to forms/documents/education catalogue where useful to external mirrors, including child changes and deletions; apply M2 semantics.

**Done when:** administration screens can be reproduced from the typed data, including disabled form templates and old submissions, with authorization/size limits and stable pagination.

### M7 — Authenticated binary document access

- [ ] Introduce an explicitly scoped, opt-in file-download API (e.g. GET /api/files/{kind}/{id}) referenced by GraphQL metadata. It must stream bytes with correct Content-Type, sanitized Content-Disposition, content length when available, and no caching. Use a dedicated short-lived/revocable file-read credential or scoped token; do not extend existing GraphQL/MCP credentials invisibly. Never expose a sharing secret, administrator session cookie or unrestricted permanent download link.
- [ ] Distinguish user documents, proposal/form attachments and thesis attachments via allowlisted kind and ID; preserve admin checks and recheck revocation/role each download. Test missing/no-file, large files, correct MIME/filename, invalid credential, non-admin, ID substitution, concurrent requests, and identical bytes/checksum.
- [ ] Optional SHA-256/version and size metadata for detecting changes, computed at write time or on demand with limits; avoid selecting BLOBs merely to enumerate. Stream rather than base64-encode arbitrary large files into GraphQL JSON.
- [ ] Design document signature verification and later text extraction separately: existing verification may call external services; do not send student files externally without explicit policy authorization. No automatic OCR/LLM upload; allow the acquisitore to download documents and process them locally. Enable MCP content access only after privacy review and distinct scope.

**Done when:** authorized acquisitore can download prior-career/admission-prescription files with byte-for-byte integrity and least privilege; metadata queries never transfer contents. No writes or public URLs.

### M8 — Remaining read-only web surfaces and operations

- [ ] Dashboard counts for pending proposals/forms and graduation, approvals/rejections, profile and catalogue counts. Keep individual vs aggregate semantics distinct, retain cohort suppression on existing anonymized analytics.
- [ ] Logs/audit event history by ID, domain entity/action, actor and date, with explicit field-level redaction; do not expose raw log details or arbitrary config secrets. Add opt-in read scope. Separate audit history from incremental sync (log completeness is not guaranteed).
- [ ] Allowlist non-secret settings actually needed to interpret data or reproduce UI. Exclude credentials, auth endpoints/tokens, email relay secrets, arbitrary config and raw app logs.
- [ ] Add performance/security regression suite: DB statement timeouts/indexes, GraphQL complexity with nested fan-out, rate/concurrency limits, sanitized errors and audit metadata, no sensitive query results logged. Test both supported DB engines and branch image. Document rollout, backfill, disable/revoke, rollback, migration of acquisitore and remaining deliberate differences.

**Done when:** an explicit parity matrix shows all relevant web view data supported or an approved exception, both DB engine tests and CI image pass, and the archive comparison is accepted.

## Example future acquisition workflow

1. Capture the committed proposal watermark.
2. Enumerate proposals using deterministic ID pages, fetch nested data efficiently, and store by stable ID. Retrieve catalogue and student records as needed.
3. Poll proposalChanges with persisted opaque cursor, process UPSERT/DELETE idempotently, advance cursor only after local transaction commits. Re-fetch dependent reference data per documented semantics.
4. Perform periodic fresh reconciliation and recover via full rebootstrap if retention expires.
5. Where authorized, request associated documents on demand using the separate download scope and verify hashes. Do not transfer student records/documents into external AI environments without institutional authorization.

## Definition of done for each milestone

- Explicit GraphQL SDL plus documented examples, filters, pagination, nullable/enum/timezone semantics.
- Tests for real migrated schema, successful and empty results, authorization, privacy, query limits and regressions. Real-engine coverage for engine-specific SQL/migrations.
- Update least-privilege database grants where relevant; no new DB account mandated.
- Commit to graphql-mcp, wait for branch CI (including image ghcr.io/unipisa/caps:graphql-mcp) and test in development before starting next milestone. Retain the REST API and backward compatibility.
- One reviewed change at a time, with results and outstanding risks documented; no automatic production deployment.

**Suggested immediate next step:** M0 + M1, then M2 as a separate dedicated engineering task. The first operational release for the acquisitore is M1–M4 together; graduation/forms parity and secure file retrieval follow. No automatic OAuth changes in this plan.
