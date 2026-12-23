# Local release verification

Status: static documentation review only. No clean installation, migration, build or runtime test is claimed.

Use a fresh checkout of the release branch and a new empty local database. Keep the existing environment, private files and certificate templates untouched. Do not run migrate:fresh or tests against retained data.

## 1. Runtime and backend

From backend, after configuring the fresh local environment as described in INSTALLATION.md:

```powershell
php -v
composer --version
qpdf --version
composer check-platform-reqs
php artisan migrate:status
php artisan schedule:list
php artisan route:list --path=api/v1
```

Verify the API health endpoint at http://127.0.0.1:8000/up while the local server is running. Set the initial HR password using the installation guide and sign in.

## 2. Frontend builds

From each frontend directory separately:

```powershell
npm ci
npm run build
```

Production builds require an HTTPS API URL or /api/v1. Temporarily set VITE_API_URL=/api/v1 in the build terminal, then remove the override before local development. Serve production builds only with HTTPS and configured routing.

## 3. Background services

Start the four dedicated workers and scheduler as documented in INSTALLATION.md. Verify matching /ready at http://127.0.0.1:8001/ready if enabled. Use synthetic applications to verify registration, admission, tasks, evaluations, mail, exports and certificates. Verify that a matching proposal does not reserve a seat and that an explicit reservation respects capacity.

## 4. Isolated regression tests

Use a separate checkout with no cached Laravel configuration. For SQLite-compatible tests, set APP_ENV=testing, DB_CONNECTION=sqlite, DB_DATABASE=:memory: and DB_URL to an empty value; use synthetic APP_KEY and JWT_SECRET. Confirm the test configuration before execution. MySQL-specific tests require the dedicated guarded test database and non-root credentials documented in backend/docs/applicant-reuse.md. Never point tests at the development or production database.

Run relevant backend tests, Main frontend tests and matching pytest tests using their documented commands. Record actual outcomes, skipped tests, revision and dependency versions. Linux PCNTL concurrency checks and production infrastructure acceptance remain separate.

## 5. Acceptance

Record the release commit, successful checks, unresolved issues and responsible owners. Review any changes merged since the documentation base. Docker changes and production topology approval are separate work items.
