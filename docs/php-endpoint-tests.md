# PHP endpoint test contracts

Tests exercise real HTTP routing, middleware, ORM queries, and serialization. Expected values are explicit; do not calculate expectations with the production query or permission method.

## Actors and data

`EndpointTestCase` adds an isolated dataset on top of the legacy fixtures: owner 1, administrator 2, unrelated student 3, supervisor 4; draft/submitted/approved/rejected forms and proposals; enabled/disabled templates; distinct documents and files; thesis submissions owned by different users. Time is fixed to 2026-06-01 UTC and reset after each test. Logs and sharing records are reset through dedicated fixtures. Existing tests keep their original fixtures.

Use data providers for applicable actors. Test session and administrative Bearer authentication. Session writes must use valid CSRF tokens in authorization tests; invalid-token tests are separate. Capture outgoing emails locally. Never mock the controller or its permission decision.

For successful reads assert exact IDs/counts and important values, nested fields, content type, and excluded fields. For lists exercise filters, pagination and empty results. For downloads assert bytes and disposition. For rejected writes compare database state and assert no emails/logs were added. Include nested records and sensitive fields, not just HTTP status.

## Contract decisions

* Anonymous protected requests currently redirect to login; a switch to JSON 401 is a separate API behavior change.
* Supervisors do not inherit administrative writes. They can read proposals and documents; API form and thesis-defense data remains owner/admin only.
* The backend form view additionally permits configured template notification recipients. This grants no editing rights.
* A sharing secret grants access to its proposal and permitted attachments; it does not grant approval, editing, deletion, or access to unrelated proposals.
* Form deletion differs today: MVC requires draft even for admins; API permits admins to delete all states and owners to delete non-submitted states. Keep this difference visible until a unified policy is agreed.
* Administrative tokens act as configured service credentials. Their database user attribution must be verified, rather than inferring privileges from the stored admin flag.
* Framework errors and controller JSON errors do not yet share one envelope. Do not rewrite API behavior merely to simplify assertions.
* Form sharing metadata is scoped through the parent form owner, with administrative access. List responses never include invitation secrets.

## API inventory

Paths below are relative to `/api/v1`. Multiword resources accept underscore and dashed aliases. Test alias equivalence for representative reads and writes. Unimplemented factory-generated actions are not supported operations.

| Resource | Implemented operations | Access/data checks | Existing baseline tests |
| --- | --- | --- | --- |
| status | GET | identity; safe settings only; no passwords | StatusControllerTest |
| degrees | GET list/item | authenticated; enabled filter; groups/curricula associations | none |
| curricula | GET list/item | authenticated; degree filter; curriculum structure | none |
| exams | GET list | authenticated; exact exam fields | none |
| groups | GET list/item | authenticated; degree filter and exams | none |
| degree_sessions | GET list/item; GET schedule/{day} | authenticated metadata; explicitly public schedule, privacy and timezone | DegreeSessionsControllerTest |
| form_templates | GET list/item | non-admin enabled templates only | none |
| users | GET item | self or admin; nested document owners redacted | RecordSecurityTest |
| forms | GET list/item; PATCH/DELETE item; POST item/share | owner/admin; list ownership; states; sharing | RecordSecurityTest |
| proposals | GET list/item; PATCH/DELETE item; POST item/share | owner/admin; supervisor read; secret scoped read; states | RecordSecurityTest |
| documents | GET list; POST item route; DELETE item | owner-scoped metadata or staff; admin writes | AdminTokenAuthenticationTest |
| form_attachments | GET list; POST item route; DELETE item | form owner/admin reads and uploads; uploader/admin deletes | RecordSecurityTest |
| form_auths | GET list | admin; secrets excluded; non-admin policy unresolved | none |
| logs | GET list | admin only; filters and associated user redaction | none |
| dashboard | GET list | admin only; exact aggregate rows | DashboardControllerTest |
| thesis_defenses | GET list/item; POST collection; PATCH item; POST item/approve or reject | owner/admin reads; self creation; admin management | attachment tests only |
| thesis_defense_attachments | GET item/download; POST defense ID | owner/admin; file bytes, metadata, upload rollback | ThesisDefenseAttachmentsControllerTest |

## Backend action inventory

These are callable controller actions, not blanket permission specifications. Inspect each action's input format and view before adding its contract. Bulk POST actions on index pages require their own cases; export extensions are separate representations.

| Controller | Actions | Baseline coverage / target |
| --- | --- | --- |
| Attachments | view, add, delete, signatures | extend existing tests |
| CompulsoryExams | adminAdd, delete | add dedicated coverage |
| CompulsoryGroups | adminAdd, delete | add dedicated coverage |
| Curricula | index, view, edit, delete | add dedicated coverage |
| Dashboard | index | add dedicated coverage |
| DegreeSessions | index, edit, duplicate, delete | extend existing tests |
| Degrees | index, view, edit, delete, curricula | replace placeholders and extend |
| Documents | view, add, delete, signatures | replace placeholders and extend |
| Exams | index, view, edit, delete | extend existing tests |
| FormAttachments | view, add, delete, signatures | add dedicated coverage |
| FormTemplates | index, edit, view | add dedicated coverage |
| Forms | index, edit, view, delete | extend existing tests |
| FreeChoiceExams | adminAdd, delete | add dedicated coverage |
| Groups | index, view, edit, delete | add dedicated coverage |
| Logs | index | add dedicated coverage |
| Proposals | index, view, pdf, delete, duplicate, edit, share, adminApprove, adminReject | extend existing tests |
| Settings | index | replace placeholders and extend |
| ThesisDefenses | index, add, view, manage, attachment | add dedicated coverage |
| Users | view, index, login, logout, changePassword, oauth2Login, oauth2Callback | extend existing tests |

## Delivery checklist

1. Foundations and inventory: helpers, isolated actors/records, status contract.
2. API reads: resource-specific values, filtering, pagination, privacy, all applicable actors.
3. API writes: accepted/rejected operations, saved state, associations, emails and logs.
4. Student backend: views, forms, sharing, duplication, downloads and submission.
5. Administrative backend: catalogue, users/roles, settings, thesis management, exports.
6. CI: independently runnable suites, coverage artifacts, production-engine query checks.

An endpoint is complete only when its success path and applicable denial boundaries are covered. A passing HTTP 200 alone does not count. Record discovered defects as regressions and make any necessary production fix explicit in a separate PR. Do not add skipped tests to imply a broken contract is covered.

## Running and reviewing coverage

* `cd backend && composer test`: the full default SQLite suite, once.
* `composer test:api`: API controller contracts and security regressions.
* `composer test:backend`: MVC controller workflows and authorization.
* `vendor/bin/phpunit --testsuite support`: model, helper, authentication, command, application and migration tests.
* `composer test:database`: requires an isolated MySQL `DATABASE_TEST_URL`; never point it at application data.

CI runs api/backend/support independently and publishes JUnit and Clover reports for each. The production-engine job exercises JSON date filtering, legacy JSON encoding, and ownership on MySQL. Docker publication and deployment remain dependent on every PHP job passing. Start with measured coverage rather than an arbitrary percentage threshold; the endpoint checklist remains the completion criterion.

## Coverage delivery

The inventory above records the starting coverage. Added contracts are split for review:

1. [#218: fixtures, helpers, status and endpoint inventory](https://github.com/Unipisa/caps/pull/218).
2. [#224: application and migration regressions exposed by the tests](https://github.com/Unipisa/caps/pull/224).
3. [#219: API read contracts, pagination, privacy, schedules and dashboard values](https://github.com/Unipisa/caps/pull/219).
4. [#220: API writes, state/role boundaries, files, emails and unchanged-state assertions](https://github.com/Unipisa/caps/pull/220).
5. [#221: backend student workflows, password/session permissions and file access](https://github.com/Unipisa/caps/pull/221).
6. [#222: administration, bulk actions and replacing controller placeholders](https://github.com/Unipisa/caps/pull/222).
7. [#223: independent suites, reports and MySQL query checks](https://github.com/Unipisa/caps/pull/223).

All requests use the real routing and authentication middleware. Authorization tests supply valid CSRF credentials so that CSRF rejection cannot hide a missing permission check. Cases cover exact records and important fields, pagination counts, sensitive-field exclusion, scoped sharing, persisted changes, email capture, and rejection without business-record changes.

The suite does not contact the live UniPI identity provider or PDF signature verifier. It tests OAuth state rejection, local login/logout and role enforcement; signature permission tests use non-PDF fixtures. Successful provider exchange and PDF signature parsing need separate controlled provider fixtures. Existing model-test placeholders are outside this controller-focused expansion.
