# Analytical database connection (milestone 1)

The first internal study-plan aggregate is implemented. The optional GraphQL endpoint is documented in [graphql.md](graphql.md).
Keep `CAPS_ANALYTICS_ENABLED=false` unless testing a provisioned account on a test database.

Provision a **new non-owner account** using your database administrator. Do not use the CAPS application account.
Grant only necessary columns (examples assume the database is named `caps` and PostgreSQL tables are in `public`).
Replace placeholders through secure administration, not version control.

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

Set the six `CAPS_ANALYTICS_*` environment variables in the Docker config template. Credentials are mandatory and independent of the application's datasource. The connection is lazy and disabled unless explicitly enabled. The first fixed query uses internal user IDs only for distinct counts and never returns them; it suppresses groups below five distinct students and bounds output, but broader privacy controls are required before exposure. A temporary scoped GraphQL bearer is supported; personal token management and OAuth remain planned. Verify permissions, including rejected writes and reads of sensitive tables, on each target engine before exposing data. Rely on database privileges, not PHP, to enforce the distinction from operational credentials.
