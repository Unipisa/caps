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

### Recommended: automatic ChatGPT client (CIMD)

Generate a dedicated RSA signing key and encryption key for CAPS (these are
server-side keys, **not** a ChatGPT client secret). If you already configured
MCP, reuse the existing keys. Otherwise:

```sh
umask 077
mkdir -p mcp-keys
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out mcp-keys/private.pem
openssl pkey -in mcp-keys/private.pem -pubout -out mcp-keys/public.pem
openssl rand -base64 32
```

Record the last command output securely. Mount the two PEM files into CAPS
read-only (e.g. `./mcp-keys/private.pem:/run/caps-mcp/private.pem:ro`). Ensure
Apache/PHP can read them; on Debian use group www-data (GID 33), mode 0640.
Never make the private key world-readable or commit the keys.

Set environment variables in the CAPS service, not just the Compose
interpolation environment, then recreate the container:

```dotenv
CAPS_GRAPHQL_ENABLED=true
CAPS_MCP_ENABLED=true
CAPS_MCP_URL=https://develop.caps.dm.unipi.it/mcp
CAPS_MCP_CLIENT_MODE=cimd
CAPS_MCP_PRIVATE_KEY_FILE=/run/caps-mcp/private.pem
CAPS_MCP_PUBLIC_KEY_FILE=/run/caps-mcp/public.pem
CAPS_MCP_ENCRYPTION_KEY=<existing or newly generated base64 random 32 bytes>
```

CIMD automatically accepts only ChatGPT's stable client identifier
`https://chatgpt.com/oauth/client.json` and its exact HTTPS callback
`https://chatgpt.com/connector_platform_oauth_redirect`. CAPS advertises
`private_key_jwt` and verifies signatures against the published OpenAI RSA
JWKS over HTTPS. The container needs outbound HTTPS access to those two
fixed ChatGPT URLs. The signed client assertion must be short-lived, have
the correct issuer/subject/audience and unique JWT ID; a database uniqueness
constraint prevents replay, including after unsuccessful token exchanges.
The exact authorization-server issuer or exact token endpoint is accepted
as the sole audience for compatibility with the current OpenAI documentation.
No public-client (`none`) fallback, dynamic registration, arbitrary metadata
URLs, or client secret is supported in CIMD mode.

Run the migrations before enabling it (the new `mcp_client_assertions`
table stores only short-lived assertion digests). No MySQL triggers or
additional database privileges are required beyond normal CAPS migrations.

### Optional: existing static confidential client

The existing mode is still supported and remains the default when
`CAPS_MCP_CLIENT_MODE` is absent. For static mode only:

```dotenv
CAPS_MCP_CLIENT_MODE=static
CAPS_MCP_CLIENT_ID=caps-chatgpt
CAPS_MCP_CLIENT_SECRET_SHA256=<64 hex characters>
CAPS_MCP_REDIRECT_URI=https://chatgpt.com/connector_platform_oauth_redirect
```

Generate a private client secret, store only its SHA-256 hash in CAPS, and
provide the plaintext to the client configuration. One client mode is active
per instance. To switch from static mode to CIMD, revoke existing MCP grants
in the Analytics / API dashboard, reconnect ChatGPT and remove the old client
secret configuration. Existing keys/encryption key need not be changed.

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
enter name CAPS Analytics and the public MCP URL, and choose OAuth. With
CIMD mode select automatic client registration / CIMD when offered. No
client ID or client secret needs entering manually. The authorization server
advertises its issuer and stable callback support; verify that ChatGPT shows
the exact stable callback above. If an old connection has saved static
credentials, remove it and create a new connection.

With static mode, instead choose provided credentials and enter the
configured client ID and plaintext client secret (not its hash or a
personal GraphQL token). In either mode, follow ChatGPT's prompts, sign in
with CAPS's regular administrator login, approve the consent screen,
and scan the two tools. Select the app/plugin in a new chat.

See [OpenAI's MCP authentication documentation](https://developers.openai.com/plugins/build/auth)
for the current connection interface and CIMD protocol details.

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
