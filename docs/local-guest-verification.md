# Local guest application verification

For the guest portal at `http://localhost:5174` and Laravel at `http://localhost:8000`, use a Turnstile widget configured for `localhost`. Use the site key and secret from the same widget.

In `backend/.env`:

```dotenv
APP_URL=http://localhost:8000
DB_CONNECTION=mysql
TURNSTILE_HOSTNAME=localhost
TURNSTILE_SECRET_KEY=<widget-secret>
```

In `frontend/guest/.env.local`:

```dotenv
VITE_API_URL=http://localhost:8000/api/v1
VITE_TURNSTILE_SITE_KEY=<widget-site-key>
```

From `backend`, run `php artisan config:clear` and `php artisan migrate`, then restart Laravel and the guest Vite server. The verification route creates a record in `guest_application_sessions` after Cloudflare accepts the challenge.

When verification fails after the widget shows success, check the status of `POST /api/v1/application/verify`. A `422` means verification was rejected. Check the widget key pair, hostname, and challenge expiry. For a `503`, look for `Turnstile verification unavailable.` in the Laravel log. The `reason` identifies configuration, provider connectivity, or session storage. MySQL driver code `1146` during session storage indicates a missing table. Confirm the application database and migration status.
