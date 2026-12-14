# Account activation and password recovery

HR creates a supervisor or activates an accepted trainee through the existing workflows. The server leaves the password NULL and queues an invitation after commit. The worker creates a one-use link. Opening it displays a form. Submitting a valid password and matching confirmation consumes the token, clears the mandatory password change flag, revokes previous sessions and device registrations, and returns the user to sign-in. Existing temporary-password users can still change their password.

Activation and recovery share Laravel's password broker. There is one current token per email, a 60-minute lifetime and a 60-second interval between issues. A newer link invalidates the older one. If an invitation expires, use **Forgot your password** on the login page. The activation query flag changes the form wording only.

## Deployment

- Run `php artisan migrate --force` before deploying the new provisioning code. Rollback refuses to restore the NOT NULL constraint while invitations still lack a chosen password.

- Serve the API and both portals over HTTPS. Reject plaintext traffic at the edge before it can carry credentials. Outside local, development and testing, Laravel requires [HTTPS through a trusted proxy](#reverse-proxy-release-checks) for all application routes.
- Set `APP_URL` to the backend HTTPS origin and `FRONTEND_URL` to the main portal HTTPS base URL. Omit `FRONTEND_URL` to use the backend reset form in production. Local development defaults to `http://localhost:5173`. Neither URL should contain credentials, a query or a fragment.
- Build each frontend from a checkout containing the shared `frontend/apiBaseUrl.mjs`. Set `VITE_API_URL` to an HTTPS endpoint ending in `/api/v1` or use the same-origin default `/api/v1`. Serve the main SPA on direct visits to `/forgot-password` and `/reset-password`. Exclude recovery query strings from access logs and analytics.
- Configure a working mail transport and sender. The production link flow refuses the log transport, including a failover chain containing it. Use a running default queue worker with the same application key, URL and mail configuration as the API. Rebuild the Laravel configuration cache and restart workers together so old workers cannot send temporary passwords. Existing queued or failed jobs may still contain old passwords. Review these under your retention policy before rollout.

## Reverse proxy release checks

Before deploying the transport policy, verify the following on a private staging instance with the same ingress as production.

1. Use `APP_ENV=production`. Set `TRUSTED_PROXY_IPS` to the comma-separated IPv4 or IPv6 addresses or dedicated CIDRs of the immediate proxies as seen in PHP's `REMOTE_ADDR`. Confirm the addresses with the provider and verify them against the actual socket peers. Disable client-IP rewriting of that field. Never trust a shared tenant range. If dedicated peers cannot be established, hold the rollout.
2. An absent list, empty entry, hostname, wildcard, alias, malformed IP or invalid prefix invalidates the whole list. Prefixes must be decimal 1–32 for IPv4 or 1–128 for IPv6 without leading zeroes. Laravel denies application requests with 403 while console commands and workers can still start. Rebuild the configuration cache and restart long-lived processes after configuration changes.
3. At the public edge require a valid TLS certificate and reject plaintext before forwarding. Strip client forwarding headers and set exactly one `X-Forwarded-Proto: https` only for verified external HTTPS. Preserve that guarantee across intermediate proxies. Even an encrypted origin hop requires this header. Laravel continues using the peer IP for throttling, audit and Turnstile.
4. Restrict the origin listener to the approved proxies using private networking or ingress rules. Remove public origin ports and alternate access paths. Enforce this for static files and frontend hosting too. Laravel middleware only runs on requests reaching Laravel.
5. For local liveness use `GET` or `HEAD` on `/up` from `127.0.0.1` or `::1` without forwarding headers. Keep that path internal for plaintext probes. Remote checks must use the trusted HTTPS path. Verify the actual Railway health path, peer and headers before rollout. A remote plaintext probe of `/` or `/up` will fail. A local liveness success alone does not verify ingress.
6. Confirm HTTPS through the edge returns 200 for `/`, `/reset-password` and `/api/v1/auth/password-policy`, including when the client supplies a conflicting forwarded protocol that the edge must overwrite. Check that public HTTP never serves application content. From an authorized external test location confirm direct connections to the origin cannot reach the listener. An origin HTTP 403 still means the listener was reachable. Retain the ingress rules, TLS results, health results and access logs for review.

## API and verification

- Failed sign-ins return the same localized 401. Existing exit-survey access remains limited to eligible users.
- `POST /api/v1/auth/forgotPassword` accepts a valid email with the same 200 response regardless of membership or throttling. The worker checks eligibility before sending. Malformed addresses return 422.
- `POST /api/v1/auth/reset-password` accepts email, token, password and password_confirmation. A consumed first-password link returns 410. Only its SHA-256 digest is retained on the account. Invalid, expired, wrong-account and reused ordinary recovery tokens return 422. New passwords must match, differ from the current password and contain at least 12 characters including a letter and a number. The bcrypt limit is 72 bytes. See [account lifecycle](account-lifecycle.md).
- Run `php artisan test --filter 'A2AccountTest|PasswordResetTest|PasswordCredentialRevocationTest|ApplicationWorkflowTest'` in backend. The tests use isolated data and do not send external email. Run `npm test && npm run build` in frontend/main and `npm run build` in frontend/guest. Verify delivery through the deployed queue and mail provider using a dedicated test account.

## Authentication budgets and inactivity

- The public endpoints have separate per-IP limits per minute. Login allows 30 attempts, forgot-password 12, and reset-password 15. Requests over budget return 429 with Retry-After. Within that budget, duplicate email requests still return the generic success response and the broker suppresses repeated deliveries.
- Use a persistent cache shared by all API workers for both throttling and session activity. Check that the API sees the intended client IP at the proxy boundary. Users behind one visible IP share each budget.
- SESSION_LIFETIME controls the idle window in minutes (default 120). JWT_TTL remains the absolute maximum. The API checks the last activity time for that signed JWT, falling back to issue time when no activity is stored. Clearing the cache can therefore end older sessions early. Deploy the updated portal alongside the API.
- The portal sends POST /api/v1/auth/activity on trusted foreground interaction at most once per 30 seconds per tab. A tab sharing the same token shares activity. Automatic polling does not extend the deadline. Once idle, the next protected request returns 401. A bearer client can deliberately send activity requests, so this is an inactivity control, not proof of human presence.
