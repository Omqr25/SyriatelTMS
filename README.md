# Syriatel Training Management System (TMS)

Training recruitment and administration platform with HR, Supervisor and Trainee roles and a public application portal. Laravel owns business rules and authorization; the separate Python matching service provides advisory recommendations and allocation.

## Start here

- [Installation and local development](docs/INSTALLATION.md)
- [Database and migration guide](docs/DATABASE.md)
- [Configuration](docs/CONFIGURATION.md)
- [Deployment and release checks](docs/DEPLOYMENT.md)
- [Local verification checklist](docs/VERIFICATION.md)
- [Operations and handover](docs/HANDOVER.md)
- [System architecture](backend/docs/system-architecture.md)
- [Operational security and recovery](backend/docs/operational-security.md)
- [Matching](backend/docs/matching.md)
- [Business workflow reference](docs/BUSINESS_WORKFLOWS.md)
- [Training lifecycle](docs/training-program-lifecycle.md)
- [Applicant exports](backend/docs/applicant-exports.md)
- [Public registration](backend/docs/guest-turnstile.md)

Components: `backend/` (PHP 8.5, Laravel 13), `frontend/main/` and `frontend/guest/` (React/Vite), `matching-service/` (Python/FastAPI). MySQL is the intended application database.

Use dependency lockfiles where present. Never commit actual environment files, credentials, applicant data or production backups. Production infrastructure and acceptance checks must be confirmed by the receiving team.
