# Guest application deployment

1. Create a Cloudflare Turnstile widget for the guest portal hostname. Allow the exact hostname in Cloudflare. If a Content Security Policy is in use, allow https://challenges.cloudflare.com in both script-src and frame-src.
2. Set VITE_TURNSTILE_SITE_KEY to the public site key before building frontend/guest. Set TURNSTILE_SECRET_KEY only on the backend and TURNSTILE_HOSTNAME to the exact guest hostname, for example apply.example.org, without scheme, port or path. Refresh Laravel's config cache. Missing settings block applications.
3. Before migration, check for repeated contacts within each training program. The migration stops before creating indexes if duplicates exist. Resolve conflicts with HR, preserving records. Run php artisan migrate and release both components together. Applicants with older pages must refresh.
4. Confirm that the backend can reach Cloudflare Siteverify over HTTPS. Test an application on a staging hostname with its own matching keys. Verify a rejected form retains entries and gets a fresh challenge. Verify a successful submission appears once.

Only the POST to /api/v1/application requires the trainee_register action. Tokens expire after 300 seconds and are single-use. The widget resets on expiry and failed submissions. The existing IP limits apply before external verification, including attempts with invalid tokens. Check that the proxy exposes the correct client IP and that workers share the rate limit cache.

Application email and phone uniqueness are scoped to the intake. The existing national ID and user account restrictions still apply. Turnstile does not verify email ownership. A future email confirmation gate would require a pending state, expiry and resend rules, plus HR visibility changes.
