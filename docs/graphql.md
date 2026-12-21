# Experimental CAPS GraphQL API

Available at POST `/api/graphql` in the graphql-mcp branch image. This is a read-only, administrator-only first implementation, not a public API.

1. Provision the SELECT-only database identity as described in [analytics-database.md](analytics-database.md).
2. Set CAPS_ANALYTICS_ENABLED=true and all five CAPS_ANALYTICS database settings in caps.env.
3. Set CAPS_GRAPHQL_ENABLED=true. Choose an existing CAPS administrator's username for CAPS_GRAPHQL_TOKEN_USER.
4. Generate a secret in a trusted terminal:
```sh
TOKEN=$(openssl rand -hex 32)
printf '%s' "$TOKEN" | sha256sum
```
Set CAPS_GRAPHQL_TOKEN_SHA256 to the resulting 64-character hash (without spaces or dash); retain TOKEN securely in your client. Do not reuse the existing CAPS administrator bearer token. This temporary instance-configured token is scoped to the POST /api/graphql route only. Rotate it by replacing the configured hash and restarting. Personal token UI is future work.
5. Recreate CAPS to load its environment. Use HTTPS for remote access. The administrator's persisted role is checked on every request.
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
The query-only schema supports introspection, variables and state enum. Counts describe plans and distinct students per curriculum/cohort/state; small groups (<5) are omitted. Empty data can be legitimate. One statistics selection per request and at most 100 rows; `truncated` indicates a bounded response. No raw user records or mutations. A signed-in admin session may also POST with its session CSRF token in the X-CSRF-Token header. A request without a valid bearer token or CSRF header can be rejected by CakePHP's CSRF middleware with HTTP 403 before the GraphQL controller runs. Disable the endpoint by setting CAPS_GRAPHQL_ENABLED=false.

Use synthetic or anonymized data until privacy/operational review and query timeouts/rate limiting are deployed. MCP and admin token self-service remain planned.
