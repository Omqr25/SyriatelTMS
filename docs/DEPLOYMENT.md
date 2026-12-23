# Deployment reference and release gates

Production topology is not yet confirmed. Use a supported Linux host or reviewed container platform, TLS termination, MySQL, private persistent storage, separately supervised workers, scheduler and private matching service. Railway is a QA reference, not production approval.

## Reference Compose

From backend, copy .env.example to .env and mysql.env.example to env/mysql.env. Configure MySQL service DNS, production application settings, keys and database credentials. The export worker requires independent EXPORT_APP_KEY, EXPORT_DB_USERNAME and EXPORT_DB_PASSWORD and reviewed least-privilege grants. See [export runbook](../backend/docs/applicant-exports.md). Configure the matching secret before using the overlay.

```sh
docker compose -f docker-compose.yaml -f docker-compose.matching.yaml config --quiet
docker compose -f docker-compose.yaml -f docker-compose.matching.yaml up -d --build
```

**Not a complete production stack:** the current Compose lacks frontend hosting, uses an unpinned MySQL image, and its base core worker can run startup migrations. The entrypoint waits on port 3306. Resolve or explicitly accommodate these issues before approval. Compose starts one dedicated certificate worker with the application database and writable private storage. Do not start a second manual worker against that database. Its default stop grace period is 3m; set CERTIFICATE_STOP_GRACE_PERIOD above CERTIFICATE_JOB_TIMEOUT if increasing the timeout. The matching overlay suppresses startup migrations for the core worker. Do not publish the matching API publicly.

## Release procedure

1. Record exact revision, dependencies, model version and infrastructure settings. Confirm MySQL version compatibility and storage capacity.
2. Back up database, private files and protected keys consistently. Pause writes and background processing for schema changes where required.
3. Install locked dependencies; configure production environment and run migrations once using a dedicated migration identity. Seed roles on a new database only; provision the first HR account using an approved procedure. Do not seed demo accounts in production.
4. Build each frontend with npm ci and npm run build (use the reviewed lockfile). Set VITE_API_URL to the HTTPS API or same-origin /api/v1. Serve dist via HTTPS with SPA routing fallback.
5. Start web, default queue, export queue, certificate worker, matching worker and scheduler with shared storage where required. Refresh config cache and restart workers after release.
6. Confirm API /up, matching /ready, migration status, schedule:list, queues, mail/push, registration, role authorization, export and certificate generation. Test restore and rollback plan before opening traffic.

See [architecture](../backend/docs/system-architecture.md), [security and recovery](../backend/docs/operational-security.md), [matching](../backend/docs/matching.md) and [registration](../backend/docs/guest-turnstile.md). Do not use destructive migrations as a rollback plan.
