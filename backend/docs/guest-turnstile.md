# Guest application deployment

1. Create a Cloudflare Turnstile widget for the guest portal hostname. Allow the exact hostname in Cloudflare. If a Content Security Policy is in use, allow https://challenges.cloudflare.com in both script-src and frame-src.
2. Set VITE_TURNSTILE_SITE_KEY to the public site key before building frontend/guest. Set TURNSTILE_SECRET_KEY only on the backend and TURNSTILE_HOSTNAME to the exact guest hostname, for example apply.example.org, without scheme, port or path. Refresh Laravel's config cache. Missing settings block applications.
3. Before migration, check for repeated contacts within each training program. The migration stops before creating indexes if duplicates exist. Resolve conflicts with HR, preserving records. Run php artisan migrate and release both components together. Applicants with older pages must refresh.
4. Confirm that the backend can reach Cloudflare Siteverify over HTTPS. Test an application on a staging hostname with its own matching keys. Confirm that a validation error keeps the draft and a successful submission appears once.
5. Run the Laravel scheduler regularly. An hourly task removes expired rows from guest_application_sessions. Expiry is enforced on every lookup even if the scheduler is offline.

## Verification and retries

All Apply Now links lead to /apply/verify. POST /api/v1/application/verify exchanges a single-use Turnstile token with action trainee_register for a random 60-minute application session. The backend stores only its SHA-256 hash. The browser keeps the token in memory and sends it in X-Application-Session when requesting the form questions or submitting an application. Forward this header through the proxy, redact it from logs and disable caching for those requests.

A direct visit to /apply requires verification. After expiry, verification in the same tab preserves the mounted form and its selected files. Refreshing the page or leaving the flow clears the in-memory draft. Validation failures allow retries. The session is consumed in the same transaction as the application insert, so a rollback restores it.

Verification and submission have separate limits of 5 requests per minute and 20 per hour per client IP. Check that the proxy exposes the correct client IP and workers share the rate limit cache.

Application email and phone uniqueness are scoped to the intake. The existing national ID and user account restrictions still apply. Turnstile does not verify email ownership. A future email confirmation gate would require a pending state, expiry and resend rules, plus HR visibility changes.
