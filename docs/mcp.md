# CAPS Analytics MCP (experimental)

The MCP endpoint is a thin, read-only adapter to the existing GraphQL schema.
It runs inside the existing CAPS CakePHP service and uses the existing CAPS
login (including institutional SSO when configured). No Python service or
separate analytics database login is required. Only persisted CAPS administrators
can authorize or use it. Enabling an app in ChatGPT does not grant CAPS privileges.

The two tools are `graphql_schema` (schema as GraphQL SDL) and `graphql_query`
(query, optional variables and operationName). Mutations and subscriptions are
rejected even if GraphQL itself gains mutation support later. Existing GraphQL
limits and data access rules apply.

## Deployment

Deploy the image `ghcr.io/unipisa/caps:graphql-mcp` after CI has passed.
Run the migrations (`docker exec -w /backend caps-develop-caps-1 bin/cake migrations migrate`)
if your startup procedure does not already run them.

Generate dedicated secrets and a dedicated RSA signing key on the server
(do not commit or paste secrets in chat). For example:

```sh
umask 077
mkdir -p mcp-keys
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out mcp-keys/private.pem
openssl pkey -in mcp-keys/private.pem -pubout -out mcp-keys/public.pem
openssl rand -hex 32 > mcp-keys/client-secret
tr -d '\n' < mcp-keys/client-secret | sha256sum
openssl rand -base64 32
```

Record the hash (first field from sha256sum) and last command output securely.
Mount only the two PEM files into the CAPS container, read-only (e.g.
`./mcp-keys/private.pem:/run/caps-mcp/private.pem:ro`). Ensure Apache/PHP's
user can read them; on the Debian image use group www-data (GID 33), mode
0640, and do not make the private key world-readable. Keep the plaintext
client secret on the host for configuring ChatGPT. Back up the keys.

Set environment variables in the CAPS service (not merely the Compose
interpolation environment); recreate the container:

```dotenv
CAPS_GRAPHQL_ENABLED=true
CAPS_MCP_ENABLED=true
CAPS_MCP_URL=https://develop.caps.dm.unipi.it/mcp
CAPS_MCP_CLIENT_ID=caps-chatgpt
CAPS_MCP_CLIENT_SECRET_SHA256=<64 hex characters>
CAPS_MCP_REDIRECT_URI=https://chatgpt.com/connector_platform_oauth_redirect
CAPS_MCP_PRIVATE_KEY_FILE=/run/caps-mcp/private.pem
CAPS_MCP_PUBLIC_KEY_FILE=/run/caps-mcp/public.pem
CAPS_MCP_ENCRYPTION_KEY=<base64 random 32 bytes>
```

The stable callback requires issuer identification (implemented). If the
ChatGPT connection management page shows a different exact callback URI, use
that URI instead. Only one confidential OAuth client and one exact callback
are supported in this initial implementation. There is no dynamic registration.
CAPS's existing analytics database configuration must still be set up for
queries that access the database. Ensure public HTTPS and preserve the Host
and Authorization headers through the reverse proxy. Do not enable CakePHP
debug mode on the public deployment. Avoid recording authorization codes,
tokens and secrets in application/proxy logs. Apply reverse-proxy rate limits
to OAuth and MCP routes appropriate to your workload.

The public discovery endpoints are:

* `GET /.well-known/oauth-protected-resource/mcp`
* `GET /.well-known/oauth-authorization-server`

`POST /mcp` without a valid MCP bearer receives HTTP 401 and the OAuth
discovery challenge. The token must have the configured resource as its
audience and the `mcp:read` scope.

## Connecting ChatGPT

In an eligible ChatGPT workspace, open Plugins, add a custom MCP server,
enter name CAPS Analytics and the public MCP URL, and choose OAuth with
manually configured client credentials. In the legacy UI use Settings →
Apps → Create (or Workspace settings → Apps → Create). Enter the configured
client ID and the plaintext client secret from the deployment (not the hash,
and not a personal GraphQL token). Verify the exact callback URI shown by
ChatGPT matches the configured value before authorizing. Follow ChatGPT's
prompts, sign in with CAPS's regular login, approve the consent screen,
and scan the two tools. Select the app/plugin in a new chat.

For example, ask: “Inspect the CAPS GraphQL schema and list the courses in
sector MAT/05.” Or: “Compare study plan counts by degree for academic year
2025; show the result in a table and flag any truncation.”

Access tokens last 15 minutes; rotating refresh tokens last 30 days.
Codes expire after five minutes and are single use. The current administrator
role is rechecked on every token exchange and tool request. Admins can revoke
all their MCP grants in Analytics / API access. Revocation does not revoke
personal GraphQL tokens. Disable MCP by setting CAPS_MCP_ENABLED=false.
Changing signing/encryption keys requires reconnecting clients. Expired
grants can be cleaned up periodically with `DELETE FROM mcp_oauth_grants
WHERE expires_at < <current Unix timestamp>`.

Only connect authorized ChatGPT workspaces and avoid sending sensitive data
unnecessarily. The GraphQL results are sent to the connected AI service.
