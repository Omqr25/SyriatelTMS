# Configuration reference

Copy the component templates for local use. Production values must be supplied by the receiving infrastructure team through protected configuration. Never put backend secrets in VITE_* variables; these are public build-time values.

| Area | Variables / guidance |
|---|---|
| Application | APP_ENV, APP_DEBUG, APP_URL, FRONTEND_URL, APP_KEY, APP_PREVIOUS_KEYS; production uses HTTPS and debug off. Preserve keys on upgrade. |
| Database | DB_CONNECTION=mysql, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD, optional MYSQL_ATTR_SSL_CA; SQLite is the framework fallback, not the production recommendation. |
| Authentication | JWT_SECRET, JWT_ALGO, JWT_TTL, JWT_REFRESH_TTL, SESSION_LIFETIME; preserve signing material and shared revocation state. |
| Account policy | AUTH_PASSWORD_MIN=12, AUTH_PASSWORD_HISTORY=5, AUTH_INACTIVITY_DAYS=60, AUTH_LOGIN_ATTEMPTS=5, AUTH_LOGIN_WINDOW_MINUTES=15, AUTH_LOCK_MINUTES=15, DISABLE_DORMANT_ACCOUNTS=true. |
| Cache/queues | CACHE_STORE, QUEUE_CONNECTION, SESSION_DRIVER; default database. Use shared state across replicas. |
| Proxy | TRUSTED_PROXY_IPS; use only actual trusted proxies. Review CORS allowlist and forwarded headers. |
| API security | API_CLOCK_SKEW_SECONDS=120, API_IP_PER_MINUTE=600, API_ACCOUNT_PER_MINUTE=240, API_EXPORT_TICKETS_PER_MINUTE=30. |
| Mail | MAIL_MAILER (log locally), MAIL_HOST, MAIL_PORT, MAIL_SCHEME, MAIL_USERNAME, MAIL_PASSWORD, MAIL_FROM_ADDRESS, MAIL_FROM_NAME; RESEND_API_KEY or GMAIL_CLIENT_ID/GMAIL_CLIENT_SECRET/GMAIL_REFRESH_TOKEN if selected. |
| Push | FIREBASE_CREDENTIALS or GOOGLE_APPLICATION_CREDENTIALS or FIREBASE_SERVICE_ACCOUNT_JSON; keep private. Main frontend uses VITE_API_KEY, VITE_AUTH_DOMAIN, VITE_PROJECT_ID, VITE_STORAGE_BUCKET, VITE_MESSAGING_SENDER_ID, VITE_APP_ID. |
| Registration | TURNSTILE_SECRET_KEY and TURNSTILE_HOSTNAME on backend; VITE_TURNSTILE_SITE_KEY in guest. |
| Uploads | QPDF_BINARY, PDF_CV_PAGES=10, PDF_ID_PAGES=2, PDF_QUALIFICATION_PAGES=5, PDF_EVIDENCE_PAGES=30, PDF_PHOTO_PAGES=1. |
| Certificates | CERTIFICATE_PHP_CLI, CERTIFICATE_JOB_TIMEOUT=120; separate sequential worker. |
| Exports | APPLICANT_EXPORT_ROOT, APPLICANT_EXPORT_TIMEOUT=900, APPLICANT_EXPORT_RETENTION_HOURS=24, APPLICANT_EXPORT_WEB_ORIGINS, APPLICANT_EXPORT_ACCEL_PREFIX; review storage limits in config/applicant_exports.php. |
| Matching | MATCHING_SERVICE_URL, MATCHING_SERVICE_API_KEY, MATCHING_RUN_TIMEOUT=1800, MATCHING_SUGGESTIONS_ENABLED, ELIGIBILITY_SHADOW_ENABLED, MATCHING_REVIEW_PROGRAMS, MATCHING_TERMINOLOGY_PUBLISHERS, MATCHING_REVIEW_ONLY, optional MATCHING_SERVICE_BEARER_TOKEN. Preserve feature and program gates. |
| Python | INTERNAL_API_KEY must equal Laravel matching key; EMBEDDING_MODEL defaults to BAAI/bge-m3. See matching-service/app/core/config.py for extraction and solver options. |
| Frontends | VITE_API_URL ends in /api/v1; use HTTPS or same-origin path for production builds. Rebuild after changes. |

The Laravel config directory is authoritative for additional driver-specific settings. After configuration changes clear/rebuild Laravel config cache and restart all workers and scheduler. Never expose configuration dumps containing secrets. See [operational security](../backend/docs/operational-security.md) and [account lifecycle](../backend/docs/account-lifecycle.md).

## Additional operational settings

Both frontend applications have npm lockfiles. Use npm ci. For exports, the configured defaults are APPLICANT_EXPORT_PART_BYTES=524288000, APPLICANT_EXPORT_STORAGE_BYTES=21474836480, APPLICANT_EXPORT_MIN_FREE_BYTES=1073741824, APPLICANT_EXPORT_MAX_APPLICANTS=5000 and APPLICANT_EXPORT_EXCEL_STORAGE_BYTES=268435456. APPLICANT_EXPORT_MEMORY_LIMIT defaults to 512M in the worker script. Keep queue retry_after above the worker timeout. The Compose export service additionally requires EXPORT_APP_KEY and EXPORT_DB_PASSWORD, with EXPORT_DB_USERNAME defaulting to tms_export. These are deployment-specific credentials, not local application defaults.

This reference covers the primary supported configuration; framework alternative-driver settings remain in backend/config. Verify integration credentials and deployment-specific values before acceptance.
