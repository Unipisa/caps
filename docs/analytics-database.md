# Analytical database connection (milestone 1)

The first internal study-plan aggregate is implemented. The optional GraphQL endpoint is documented in [graphql.md](graphql.md).
Keep `CAPS_ANALYTICS_ENABLED=false` unless testing against an appropriate database.

## Database credentials

Set `CAPS_ANALYTICS_ENABLED=true` and all five `CAPS_ANALYTICS_DRIVER`, `CAPS_ANALYTICS_HOST`, `CAPS_ANALYTICS_DATABASE`, `CAPS_ANALYTICS_USERNAME` and `CAPS_ANALYTICS_PASSWORD` settings. They may match the corresponding main CAPS database settings. An explicitly configured analytical connection is retained; missing settings do not fall back silently to the main connection.

The current API exposes only fixed read queries and has no mutations. Reusing the main database user means SQL-level read-only privileges are **not guaranteed**. For additional protection (especially when exposing analytics to external clients), optionally provision a dedicated SELECT-only, non-owner account as below. No separate database or account is required by CAPS.

Grant only necessary columns (examples assume the database is named `caps` and PostgreSQL tables are in `public`). Replace placeholders through secure administration, not version control.

## MySQL

```sql
CREATE USER 'caps_analytics'@'%' IDENTIFIED BY '<generated-secret>';
GRANT SELECT (id, name, academic_year) ON caps.degrees TO 'caps_analytics'@'%';
GRANT SELECT (id, name, degree_id) ON caps.curricula TO 'caps_analytics'@'%';
GRANT SELECT (id, curriculum_id, state, user_id) ON caps.proposals TO 'caps_analytics'@'%';
GRANT SELECT (id, code, name, sector, credits) ON caps.exams TO 'caps_analytics'@'%';
GRANT SELECT (exam_id, proposal_id) ON caps.chosen_exams TO 'caps_analytics'@'%';
```

For an existing analytics account, skip CREATE USER and apply the new column grants (proposals.id, exams, chosen_exams). Restrict the account host to the application network where feasible. Configure server-side SELECT time limits and connection limits.

## PostgreSQL

```sql
CREATE ROLE caps_analytics LOGIN PASSWORD '<generated-secret>';
GRANT CONNECT ON DATABASE caps TO caps_analytics;
-- Connect to database caps before executing the remaining grants.
GRANT USAGE ON SCHEMA public TO caps_analytics;
GRANT SELECT (id, name, academic_year) ON public.degrees TO caps_analytics;
GRANT SELECT (id, name, degree_id) ON public.curricula TO caps_analytics;
GRANT SELECT (id, curriculum_id, state, user_id) ON public.proposals TO caps_analytics;
GRANT SELECT (id, code, name, sector, credits) ON public.exams TO caps_analytics;
GRANT SELECT (exam_id, proposal_id) ON public.chosen_exams TO caps_analytics;
ALTER ROLE caps_analytics SET default_transaction_read_only = on;
ALTER ROLE caps_analytics SET statement_timeout = '5s';
```

For an existing PostgreSQL account, skip CREATE ROLE and apply the new column grants. Check inherited and PUBLIC privileges, ensuring the account cannot modify any table or read other sensitive columns. Default transaction read-only is defense in depth, not a substitute for grants.

The connection is lazy and disabled unless explicitly enabled. The first fixed query uses internal user IDs only for distinct counts and never returns them; it suppresses groups below five distinct students and bounds output, but broader privacy controls are required before exposure. Personal GraphQL tokens and an optional bootstrap bearer are supported; MCP OAuth remains planned. When using a dedicated account, verify its permissions, including rejected writes and reads of sensitive tables, on each target engine before exposing data. Future GraphQL mutations require explicit resolver authorization and token scopes; they are not enabled by reusing the main database login.

## Optional record-level queries

Enabling `CAPS_ANALYTICS_RECORDS_ENABLED=true` adds identifiable record and
form content access to the authorized GraphQL/MCP schema. If using a restricted
account, additionally grant SELECT on these columns (MySQL example; use
`public.` instead of `caps.` and `TO caps_analytics` for PostgreSQL):

```sql
GRANT SELECT (id,user_id,curriculum_id,state,modified,submitted_date,approved_date,note) ON caps.proposals TO 'caps_analytics'@'%';
GRANT SELECT (id,username,name,givenname,surname,number,email,admin,supervisor) ON caps.users TO 'caps_analytics'@'%';
GRANT SELECT (id,proposal_id,exam_id,credits,chosen_year,compulsory_group_id,compulsory_exam_id,free_choice_exam_id) ON caps.chosen_exams TO 'caps_analytics'@'%';
GRANT SELECT (id,proposal_id,name,credits,chosen_year) ON caps.chosen_free_choice_exams TO 'caps_analytics'@'%';
GRANT SELECT (id,proposal_id,user_id,filename,mimetype,created,comment) ON caps.attachments TO 'caps_analytics'@'%';
GRANT SELECT (id,user_id,form_template_id,state,modified,date_submitted,date_managed,data,template_text) ON caps.forms TO 'caps_analytics'@'%';
GRANT SELECT (id,name) ON caps.form_templates TO 'caps_analytics'@'%';
GRANT SELECT (id,form_id,user_id,filename,mimetype,created,comment) ON caps.form_attachments TO 'caps_analytics'@'%';
```

Do not grant SELECT on attachment data, passwords, sharing secrets, or token
tables. See [GraphQL record-level queries](graphql.md#individual-records-administrator-only-opt-in).

For the expanded M1–M6 record schema, the grants above are only the baseline.
The following additional column grants cover the new fixed projections and feed:

```sql
GRANT SELECT (years,enabled,default_group_id,enable_sharing,approval_confirmation,submission_confirmation,rejection_confirmation,attachment_confirmation,approval_message,submission_message,rejection_message,free_choice_message,note_label,note_default,thesis_session_notes) ON caps.degrees TO 'caps_analytics'@'%';
GRANT SELECT (credits_per_year,notes) ON caps.curricula TO 'caps_analytics'@'%';
GRANT SELECT (notes) ON caps.exams TO 'caps_analytics'@'%';
GRANT SELECT (id,name,degree_id) ON caps.`groups` TO 'caps_analytics'@'%';
GRANT SELECT (exam_id,group_id) ON caps.exams_groups TO 'caps_analytics'@'%';
GRANT SELECT (id,curriculum_id,exam_id,year,position) ON caps.compulsory_exams TO 'caps_analytics'@'%';
GRANT SELECT (id,curriculum_id,group_id,year,position) ON caps.compulsory_groups TO 'caps_analytics'@'%';
GRANT SELECT (id,curriculum_id,group_id,year,position) ON caps.free_choice_exams TO 'caps_analytics'@'%';
GRANT SELECT (id,name) ON caps.tags TO 'caps_analytics'@'%';
GRANT SELECT (exam_id,tag_id) ON caps.tags_exams TO 'caps_analytics'@'%';
GRANT SELECT (id,proposal_id,email,created) ON caps.proposal_auths TO 'caps_analytics'@'%';
GRANT SELECT (id,form_id,email,created) ON caps.form_auths TO 'caps_analytics'@'%';
GRANT SELECT (enabled,require_approval,notes,notify_emails,text) ON caps.form_templates TO 'caps_analytics'@'%';
GRANT SELECT (id,user_id,owner_id,filename,mimetype,created,comment) ON caps.documents TO 'caps_analytics'@'%';
GRANT SELECT (id,type,name,start_date,created,modified,instructions,ask_bachelor_university,ask_second_examiners) ON caps.degree_sessions TO 'caps_analytics'@'%';
GRANT SELECT (id,user_id,degree_session_id,source_form_id,phone,enrollment_year,bachelor_university,bachelor_degree,title,proposed_second_examiners,public,state,scheduled_at,venue,submitted_at,managed_at,created,modified) ON caps.thesis_defenses TO 'caps_analytics'@'%';
GRANT SELECT (id,thesis_defense_id,name,email) ON caps.thesis_defense_advisors TO 'caps_analytics'@'%';
GRANT SELECT (id,thesis_defense_id,filename,mimetype,created) ON caps.thesis_defense_attachments TO 'caps_analytics'@'%';
GRANT SELECT (id,revision,epoch) ON caps.caps_change_sequence TO 'caps_analytics'@'%';
GRANT SELECT (revision,resource,entity_id,operation,category,changed_at) ON caps.caps_change_events TO 'caps_analytics'@'%';
```

For PostgreSQL replace the backticks around groups with double quotes, as well
as the schema and recipient as described above. Verify grants on the target
engine. The primary migration identity (not the analytics user) must be able to
create change-feed triggers. The optional file endpoint uses the primary
connection and separate file-only tokens; no BLOB grants are needed on the
analytics connection.
