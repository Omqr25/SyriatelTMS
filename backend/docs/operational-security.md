# Operational security and recovery

This guide describes the repository’s reference deployment. Verify effective settings, storage mounts and recovery targets at each site before using it.

## Time synchronization (SEC-039)

Laravel uses `Asia/Damascus` for local dates and scheduling ([app configuration](../config/app.php)). [AuditWriter](../app/Services/Audit/AuditWriter.php) writes `occurred_at` in UTC with microseconds. [Matching logs](../../matching-service/app/core/logging.py) use UTC with an explicit offset. Record MySQL server and session time zones and normalize timestamps to UTC when comparing logs. Preserve Damascus calendar boundaries for business operations.

Containers depend on host clocks. Configure and monitor approved **Syriatel NTP** sources on application, worker, database, Matching and standby hosts. Verify the selected source, synchronization state, last successful sync and offset at deployment and before failover. Compare host UTC with database UTC and a timestamped application event. Alert on lost synchronization or drift beyond the approved tolerance. Time zone settings alone cannot prevent skew affecting token expiry, queue leases, scheduled actions or audit ordering.

## Database auditing (SEC-045)

Laravel records selected authentication, authorization, sensitive access and business events in `security_audit_events`. Program and certificate histories also use `training_program_audits` and `certificate_events`. The [audit contract](security-audit-contract.md) describes actor, request and resource identifiers. Direct database activity can bypass these producers.

Require database-engine auditing for successful and failed connections, reads, writes, schema changes and privilege changes, including administrator activity. Verify each event class with controlled operations in isolation. Check database principal, source IP, timestamp with time zone, action, object and outcome. Obtain client OS user and computer name only from trusted attribution sources. A pooled service identity cannot identify the browser user. Protect audit output separately and exclude credentials, sensitive literals and payloads.

Coordinate grants with C3. Separate web and worker runtime access from migration, backup, restore, administration and audit review privileges. Permit required audit inserts and necessary reads while denying runtime alteration or deletion of audit history. Verify effective grants and engine audit settings after restoration. Application guards and MySQL recovery logs alone cannot establish this coverage.

## Backup and recovery (SEC-046, SEC-062)

Agree on maximum data loss (RPO), restoration time (RTO), backup frequency and retention before scheduling recurring backups. Keep encrypted, access-controlled copies outside the deployment failure domain. Verify checksums and test recovery regularly. The [Compose volumes](../docker-compose.yaml) provide persistence only.

### Recovery set

| Include | Preserve and verify |
| --- | --- |
| Database | Full schema, migration ledger, business and historical rows, identities, permissions, audit tables, notifications, import and processing state. Include [queue stores](../config/queue.php) such as `jobs`, `applicant_export_jobs`, `certificate_jobs`, `job_batches` and `failed_jobs`. Protect retry payloads and legacy exceptions as sensitive data. Include recovery logs and positions if point-in-time recovery is required. |
| Files | Capture `syriatel_app_attach` at `storage/app/private`, including applicant originals, evidence, gallery images, template backgrounds, issued and legacy PDFs, retained export files, manifests and unexpired packages. Preserve paths, permissions and [export hard links](applicant-exports.md). Inventory other active [disks](../config/filesystems.php), including public uploads if used. Scratch files are disposable. |
| Configuration and keys | Securely escrow versioned environment settings, current and previous application keys, JWT signing material, database and service credentials, mail, push, TLS and backup decryption keys as applicable. Keep secrets separate from backup manifests and source control. |
| Release and dependencies | Record the deployed revision, both frontend builds, backend and worker images, dependency locks, PHP CLI, extensions, fonts, QPDF, Matching runtime and model assets. Preserve deployment definitions, schedules, database grants and audit configuration. Include any external durable queues, session or token revocation stores. |
| Operational evidence | Preserve database audit and recovery records, application, web server, worker and Matching logs, snapshot IDs, UTC cutoffs, checksums and restore drill results in protected storage. |

### Capture and restore

1. **Establish one recovery point.** Block new writes and job submissions, pause scheduling and cleanup, drain active jobs and stop workers. Confirm writers are idle. Take a consistent database backup and corresponding file snapshot under the same freeze. Record their identifiers together before resuming service. A database-only replay beyond the file checkpoint can leave missing documents.
2. **Restore in isolation.** Fence the old writer before a live cutover. Keep traffic, workers, scheduler and outbound delivery disabled. Verify the backup set and keys. Match the actual MySQL version, table engines, character sets and collations. Compose uses an unpinned MySQL image and [Laravel](../config/database.php) leaves the MySQL engine unspecified. Confirm the effective connection before restoring.
3. **Restore the matching release, database and files.** Prevent automatic migrations during recovery using `SKIP_STARTUP_MIGRATIONS=1` for [Docker](../docker-entrypoint.sh) or `RAILPACK_SKIP_MIGRATIONS=true` for [Railway startup](../start-container.sh). Compare migration history with the release before starting it. Restore protected configuration, refresh cached settings and verify mounts, private permissions, hard-link support and writable temporary directories. Check [upload prerequisites](upload-validation.md), including Windows/Laragon CLI and QPDF paths where applicable.
4. **Validate before release.** Compare row counts, audit continuity and recent transaction boundaries with the capture record. Check file references and available hashes, sample original attachments, export snapshots and issued PDFs. Verify authorized reads, denied access, audit persistence, session revocation state and Matching readiness. Investigate missing originals before proceeding. Never regenerate issued documents to mask a mismatch.
5. **Reconcile interrupted work.** Compare queued, reserved and failed jobs with domain state, published artifacts and prior external deliveries. Check certificate batches, export manifests, Matching runs and pending mail or push deliveries before allowing retries. Avoid blanket replay or clearing queues. Review overdue lifecycle and cleanup schedules before restarting them.
6. **Resume gradually.** Start the intended workers and one scheduler under observation. Check queue age, failure rates, duplicate deliveries and critical user flows before restoring traffic. Stop cutover if integrity or authorization checks fail. Record the recovered cutoff, elapsed time, exceptions and measured data loss against RPO and RTO.

## Availability and failover (SEC-063)

**Existing mechanisms.** Compose routes Nginx to PHP-FPM with MySQL, a default worker, an export worker and a scheduler. The [Matching overlay](../docker-compose.matching.yaml) adds a dedicated worker with read-only private storage and an internal model service. Restart policies and the PHP-FPM port check support local recovery. The [scheduler](../routes/console.php) reconciles interrupted exports and pending push deliveries each minute. Keep one export worker. Start the separate [certificate worker](../app/Console/Commands/WorkCertificates.php) with `php artisan certificates:work`. It uses a MySQL session lock or a filesystem lock on other supported paths.

**Before enabling failover.** Define availability targets and rehearse failover and failback. Provide redundant ingress and application capacity, dependency-aware readiness checks, replicated database and file recovery points, and tested writer fencing. Ensure shared storage supports required links and locks, coordinate cache and session state, and enforce a single migration runner, scheduler and dedicated singleton workers across sites. Confirm replication lag and clock health, isolate the former primary and pass the restoration checks before switching traffic. A responding PHP port alone cannot establish readiness.
