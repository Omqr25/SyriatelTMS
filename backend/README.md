# SyriatelTMS backend

Laravel 13 / PHP 8.5. Start with the [installation guide](../docs/INSTALLATION.md), [configuration reference](../docs/CONFIGURATION.md), [database guide](../docs/DATABASE.md) and [deployment guide](../docs/DEPLOYMENT.md). For operational security see [security and recovery](docs/operational-security.md).

### Certificate issuance worker

Docker Compose starts `syriatel_tms_certificates` automatically after the application is healthy. It shares the application database and writable private volume and skips startup migrations. Inspect it with `docker compose logs syriatel_tms_certificates`. Do not run a second manual worker against the same database. The default stop grace period is 3m; increase `CERTIFICATE_STOP_GRACE_PERIOD` if necessary to exceed the configured job timeout.

For non-Compose local installations:

From `backend`, run `php artisan migrate` once and start the worker in a dedicated terminal with `php artisan certificates:work`. Stop it with Ctrl+C. HR can confirm issuance while the worker is stopped. The queued certificates resume when the worker starts. Keep the existing Core and Export worker commands as-is.

The certificate worker uses the dedicated database queue and private local storage. The web process and worker must share that storage and have permission to read the immutable backgrounds and write issued PDFs. Keep the same database and certificate configuration in both processes. On Windows/Laragon, run the command with the Laragon PHP CLI and retain the Phase 2 `CERTIFICATE_PHP_CLI` setting if PHP executable discovery requires it.

Rendering has a 12-second subprocess timeout and a 128 MB child memory limit. On PHP builds with PCNTL, Laravel additionally enforces the full job timeout (120 seconds by default). The queue makes interrupted work visible after the job timeout plus 60 seconds. On Windows without PCNTL, the rendering timeout still applies. A stalled local database or filesystem call may require stopping and restarting the worker process.

### Certificate archive bulk downloads

Apply the Phase 4 migration with `php artisan migrate`, then restart `php artisan certificates:work`. ZIP uses PHP's existing `zip` extension in the worker CLI. Separate services and rendering tools are unnecessary.

HR can prepare one package at a time. Each package accepts up to 250 certificates, at most 10 MiB per original, 64 MiB total, and 500 pages (at most 25 per original). Preparation uses private local storage and a PHP subprocess capped at 256 MiB and up to 90 seconds. Keep space for staged originals and the output. Combined PDF imports the visible page geometry and vector content. ZIP stores the exact original bytes. An unreadable, damaged, encrypted, active or unsupported PDF fails the entire package with its certificate record ID when available. Historical files remain available through their individual actions.

Downloads are scoped to the HR requester and expire 24 hours after processing. The existing scheduler runs `certificates:clean-packages` hourly. For local maintenance, run `php artisan certificates:clean-packages` directly. Cleanup allows a ten-minute grace period for downloads already in progress and only removes files under `certificates/packages`.

### Certificate release and rollback

Before a first rollout, back up the database and the private certificate tree, including historical PDFs. Apply `php artisan migrate --force` with the previous certificate worker stopped. The archive preflight reports duplicate trainee/program pairs or orphan certificate records before adding safeguards. Resolve any reported records explicitly, retaining their files. Deploy the web code and restart the certificate worker against the same database and writable, persistent private filesystem. The scheduler must be running for hourly cleanup. Phase 5 adds no schema migration.

For a Phase 5 code rollback, stop the certificate worker, revert the application to the approved Phase 4 release, and restart the worker. Keep the schema, queue, and private files. Certificate migrations intentionally stop database rollback to protect the archive. A release older than the certificate worker requires an explicit compatibility check and a drained queue before use.

The hourly cleanup also removes expired upload drafts, abandoned render scratch directories, and unpublished artifacts from failed attempts. Issuance is limited to 500 trainees per confirmation to bound one database transaction. ZIP entry names use the frozen recipient name and fall back to the current account name for legacy records. Only filename collisions add a record identifier.

### Matching placements worker

The matching runbook covers the private FastAPI deployment, the dedicated Laravel worker, and indexing CVs and positions for HR placement runs. [Matching placements](docs/matching.md)
