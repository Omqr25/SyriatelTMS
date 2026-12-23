# Database and migration guide

MySQL is the intended application store. The applicant-reuse runbook documents MySQL 8.4 local verification; confirm the production version and compatibility before pinning an image. Migrations in backend/database/migrations are the authoritative schema.

## Logical domains

| Domain | Principal tables and relationships |
|---|---|
| Identity | users, roles, user_roles; supervisor and trainee profiles reference users. |
| Recruitment | training_programs, applicant_identities, applications, application_reassignments, application_assigns, interviews; one identity can have applications in different intakes. |
| Organization | departments, position_definitions, positions; definitions belong to departments and positions are program-specific. |
| Training | programs, milestones, tasks, evidences, feedbacks, absences, vacation_requests; supervisor plans are scoped to HR programs. |
| Evaluation | evaluations, criterias, evaluation_criteria, reevaluation_requests; saved criterion snapshots preserve historical ratings. |
| Matching | applications retain parsed CV/vector data; matching_recommendations persist program/application/position scores with generation and version metadata; allocation snapshots retain run history. |
| Placement | enrollment_placements records versioned association and reservation independently; position labels survive subsequent edits. |
| Delivery | certificates, announcements, announcement_audiences, notifications, notifieds, device_tokens, applicant export metadata. |
| Operational state | jobs, cache, sessions, failed jobs, specialized export and certificate queues, security_audit_events. |

This is a domain map, not an exhaustive physical ERD.

```mermaid
erDiagram
    USERS }o--o{ ROLES : assigned
    APPLICANT_IDENTITIES ||--o{ APPLICATIONS : submits
    TRAINING_PROGRAMS ||--o{ APPLICATIONS : receives
    DEPARTMENTS ||--o{ POSITION_DEFINITIONS : owns
    POSITION_DEFINITIONS o|--o{ POSITIONS : defines
    TRAINING_PROGRAMS ||--o{ POSITIONS : offers
    APPLICATIONS ||--o{ MATCHING_RECOMMENDATIONS : scored
    POSITIONS ||--o{ MATCHING_RECOMMENDATIONS : target
    APPLICATIONS ||--o{ ENROLLMENT_PLACEMENTS : versioned
```

## Initialization and upgrade

- Create a fresh database with utf8mb4 support. Run migrations once from backend. The evaluation catalog migration invokes EvaluationCriteriaSeeder automatically.
- DatabaseSeeder creates the three roles and a local HR user only in local/development/testing. See INSTALLATION.md. Do not rerun it blindly.
- For existing databases, take a consistent backup of database and private files, rehearse on an isolated copy, pause writers and workers, and inspect migrate:status before and after migration.
- Applicant identity/reassignment migrations are forward-only; see [upgrade details](../backend/docs/applicant-reuse.md). Evaluation migration rejects duplicate trainee evaluations and protects saved results from rollback.
- Never delete tables or run migrate:fresh on retained data. MySQL DDL may commit independently; inspect actual schema and migration ledger after interruption. Prefer reviewed roll-forward or consistent restore.

## Security and recovery

Use dedicated migration and runtime identities with reviewed grants. Export workers require separate restricted credentials. Back up the database, private files, APP_KEY and signing keys together; encrypted attributes cannot be restored without the appropriate key. See [operational security](../backend/docs/operational-security.md) and [export isolation](../backend/docs/applicant-exports.md). Validate restoration in isolation before reopening writes.
