# Technical handover and acceptance

This handover is based on repository inspection at 6ede2ee. It is not a completed production deployment or certification.

## Operational ownership

Receiving team must confirm hosting, MySQL version and grants, domains/TLS, trusted proxies, CORS, mail provider, Turnstile, Firebase, model provisioning, outbound network policy, persistent storage, backups, RPO/RTO, NTP, audit retention and monitoring. Keep CV processing local unless external data processing is approved.

## Maintenance and troubleshooting

| Symptom | First checks |
|---|---|
| Login fails | Correct local HR password, account status, JWT secret, API URL, clock, database and cache. |
| QPDF missing | qpdf --version from the PHP execution environment, QPDF_BINARY and permissions. |
| Registration fails | Turnstile hostname/key pair, backend HTTPS connectivity, request limits and upload validation. |
| Email not sent | MAIL_MAILER, provider configuration, default worker and failed jobs. |
| Certificate pending | Dedicated certificates:work process, lock, private storage, PHP CLI and certificate queue. |
| Matching pending | Matching worker, /ready, shared key, CV access, model/index compatibility and feature gates. |
| Export pending | Dedicated export worker, grants, storage capacity, hard links and timeout. |
| Program status stale | Scheduler, schedule:list, host time and Asia/Damascus business dates. |

Inspect sanitized logs and failed-job metadata; do not dump applicant data or secrets. Restart long-running workers after configuration changes. Follow [operational security](../backend/docs/operational-security.md) for backup and restore.

## Acceptance checklist

- [ ] Clean installation with MySQL and all migrations.
- [ ] Local HR initialization and production HR provisioning procedure approved.
- [ ] Both frontend builds and HTTPS routing.
- [ ] Public application with synthetic attachments and Turnstile.
- [ ] HR, Supervisor and Trainee authorization and lifecycle smoke checks.
- [ ] Email, push, scheduled jobs and all dedicated workers.
- [ ] Matching readiness, advisory results and program isolation.
- [ ] Export and certificate generation with persistent private storage.
- [ ] Backup and isolated restore drill, audit and monitoring checks.
- [ ] Review unresolved Compose gaps and all changes merged after the inspected revision.

## Test commands

Backend: follow [isolated verification instructions](VERIFICATION.md); never run tests against retained or production data. Frontends: inspect package.json scripts and run npm run build and the relevant test scripts. Matching: install the dev extra and run python -m pytest -q. Record actual results and release revision; no test pass is claimed by this documentation.

## Known limitations

See [deployment gates](DEPLOYMENT.md). Infrastructure security controls and production capacity are not established by source inspection. Existing detailed workflow documents remain authoritative only where consistent with the final merged implementation; review pending feature changes before release.
