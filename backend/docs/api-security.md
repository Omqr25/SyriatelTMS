# A4 API requests and downloads

The remediation plan groups SEC-030–034 under API protection. This contract applies to the Laravel API and both web clients. Deploy the backend, main client and guest client together. Refresh cached configuration and routes, restart workers and ask users with old browser bundles to reload. No schema migration is required for A4. Clients that omit required headers will receive 422.

## Freshness and replay

Send `X-Request-Timestamp` as ten decimal Unix **seconds** on normal /api/v1 requests. The default tolerance is 120 seconds in either direction, inclusive. Synchronize the application servers and client clocks. An upload must reach the middleware within that window.

Send `X-Request-Nonce` as 16 cryptographically random bytes encoded as 32 lowercase hexadecimal characters on POST, PUT, PATCH, DELETE and these state-changing GET routes, including their HEAD equivalents.

- `auth/logout`
- `application/activateTrainee/{application_id}`
- `application/{application_id}/assign/{trainer_id}`
- `application/acceptOrRejectApplicant/{application_id}/{type}`
- `application/trainer/{application_id}/{type}`

Plain reads, including polling and the trainer assigned/interview lists, need only a timestamp. Browser CORS preflight, /api/health-check and native gallery image requests need no custom headers. The export authorization POST follows normal write rules. Native ticket redemption and signed downloads use the separate controls below. Keep the existing authentication, role, ownership and guest verification checks in place.

Missing or malformed required headers and stale timestamps return 422 with reason `invalid_freshness`. The server atomically reserves a nonce until the last acceptable second for its timestamp, including positive clock skew. Reusing it returns 409 with reason `replayed_request`. A request can consume a nonce before authentication or validation fails. Generate fresh headers for each new dispatch. After an ambiguous write failure, check the resource or use its existing idempotency key before retrying. These headers detect repeated requests within the window. They do not sign the body or prevent a credential holder from initiating a new operation.

## Quotas and operations

| Environment setting | Default | Scope |
| --- | ---: | --- |
| API_CLOCK_SKEW_SECONDS | 120 | Allowed clock difference |
| API_IP_PER_MINUTE | 600 | All v1 calls per source IP, including malformed calls |
| API_ACCOUNT_PER_MINUTE | 240 | Authenticated calls per user across IPs and sessions |
| API_EXPORT_TICKETS_PER_MINUTE | 30 | Separate IP budgets for authorization and redemption |

Existing route budgets still apply. A 429 response supplies `Retry-After` in seconds. Wait that long before attempting a new request. Both response timing and download filename headers are exposed through CORS. Monitor shared office or proxy IP limits in staging. The current trusted proxy configuration forwards scheme only. Review source IP visibility at the edge before adjusting limits. Never trust arbitrary client-supplied forwarding headers.

Use one shared, persistent cache supporting atomic add and locks across API nodes, with synchronized clocks and adequate capacity. The default database cache is supported. Keep the Laravel scheduler running. `api:prune-credentials` removes expired database nonce and download keys every ten minutes. Redis should use native TTLs and avoid premature eviction. Flushing the cache discards replay records and invalidates outstanding downloads. Do not use a per-process array store in production.

## Export credentials

Under `/api/v1/applicant-export-downloads/{snapshot}/{artifact}` the web client performs three steps.

1. POST `authorize` with the HR bearer, allowed Origin and both freshness headers. The response carries only an opaque one-time ticket, valid for at most 60 seconds.
2. POST `ticket` from a top-level native form with only that ticket. The server verifies Origin, consumes the handoff, checks the session and current HR role again and redirects with 303. A stale or reused ticket fails with 401.
3. GET the signed `download` URL with its matching path-scoped HttpOnly cookie. The URL binds the snapshot, artifact, user and cookie digest. The cookie carries an opaque random handle. Credentials expire after at most ten minutes or at JWT expiration, whichever comes first. The original JWT is encrypted in the server cache to recheck session revocation, expiry and current role on each request. Neither browser credential authorizes another API operation.

An authorized response may finish after expiry. Each new Range request is independently checked. After expiry obtain a fresh grant for the same artifact. See [download resume](applicant-exports.md#download-resume). Redact Authorization, cookies, form bodies and signed URLs in proxies and logs. Verify large native downloads, proxy timeouts and optional Nginx acceleration in staging.

## OAuth and gateway scope

The workbook marks OAuth and an API gateway optional. A4 retains first-party JWT sessions and dedicated download credentials. No third-party delegated access, OAuth issuer or gateway is introduced. Before adding delegated clients, agree on clients, issuer, audience, narrowly scoped permissions, redirect URIs, token lifetime and revocation with the identity and infrastructure owners. Existing Gmail transport authorization is independent.

See the [OAuth scope decision](oauth-scope.md) for the consumer inventory, lifetimes and Syriatel AD boundary.

## A4 deployment checks

- Uploads, matching runs and retries, certificate operations, export creation, retries, reports and score previews each have an independent per-user budget across resource IDs. They still share the global source and account limits.
- A native request may omit Authorization. If present, it must match the issuing bearer exactly. A mismatch returns 403 before consumption. Both POST steps require an allowed Origin. A download GET may omit Origin but rejects an unapproved value. Treat the handoff, or the paired signed link and cookie, as bearer credentials. Copying all required credentials to a client without an independent identity cannot be distinguished from the issuing browser.
- The download handler opens the existing snapshot lock read-only and serves only a worker-generated attempt file for the approved task. Do not allow untrusted writers in the private volume. Generation, retention and upload handling still need write access and same-filesystem hard links.
- Configure a named non-admin runtime database account. Production startup checks the effective username including DB_URL. This check cannot inspect assigned privileges. Review effective grants and roles before rollout. Use a separate migration identity when running schema changes.
- Provision a dedicated MySQL user for the export worker. Adapt [the table grants](export-worker-grants.sql) to the actual schema and worker host. Start with an empty grant set. Verify that the worker cannot read users, applications, or shared cache records. It reads the frozen snapshot and writes artifacts, task progress and queue state. It needs no web JWT secret, mail credentials or web encryption key.
- Supply `EXPORT_DB_PASSWORD`, `EXPORT_APP_KEY` (an independent key from `php artisan key:generate --show`) and optionally `EXPORT_DB_USERNAME` (default `tms_export`) through the Compose deployment environment outside the shared web env file. Set `DB_DATABASE` and match the web DB host and port. Recreate the worker on deployment. Its file cache isolates queue restart signals from the API cache, so restart the worker service directly. Check `docker compose config --quiet` before deploying.
