# GraphQL parity contract (M0)
 
This is the migration contract for the acquisitore. Compare the same committed CAPS data using:
 
| REST GET | GraphQL equivalent | comparison |
|---|---|---|
| proposals | proposals | IDs, state, student/cohort IDs, dates |
| proposals/{id} | proposal(id) | above, course selection rows (including IDs, CFU, year and requirement), free-choice rows, attachments including comment-only rows, opinion requests without secrets |
| degrees, degrees/{id} | degrees, degree(id) | IDs, academic year, enabled, programme configuration, nested groups/curricula |
| curricula, curricula/{id} | curricula, curriculum(id) | ID, degree, requirements, order/year, credits_per_year |
| groups | groups, group(id) | ID, degree, exam membership |
| exams | courses, course(id) | ID, code, name, credits, sector, notes, tags and groups |
| documents | documents, document(id) | student ID, uploader/owner ID, filename, MIME, created, comment |
 
Compare field values after mapping snake_case to camelCase, normalizing DB date formats/timezones, and sorting associated lists by stable IDs. Do not equate requests for opinions with responses: comments are stored in attachments and may contain opinions, but there is no structured verdict in proposal_auths. No password, secret or blob is included in record metadata.
 
GraphQL is additive: existing fields and response shapes remain supported; new record data is gated by CAPS_ANALYTICS_RECORDS_ENABLED. Lists are deterministic ascending ID pages, accepting afterId and limit. Nested lists must also be paginated. Missing single-record IDs return null; invalid inputs return GraphQL errors. Existing dates are returned as stored database strings; clients must interpret datetime values with the CAPS DB/application timezone and date-only values as dates, not instants. Unknown states are not guessed.
 
Reconciliation procedure: export a snapshot from the same authorized test DB and compare normalized records by ID. Report missing/extra IDs and field paths, not private payloads. Validate all states, null dates, Unicode, disabled catalogue entries, multi-plan users, manually entered exams, comment-only attachments, multiple opinion requests, source forms and historical sessions. Use the user's 3,200-plan archive locally after implementation; it is not available in this repository. Do not upload student records to CI or chat.
 
The incremental protocol must reconcile a fresh export with an initial scan plus change replay, including deletes and concurrent writes. Any direct SQL production writes must be covered by the trigger implementation. Real MySQL/PostgreSQL migration/concurrency validation and the archive reconciliation are deployment gates.
