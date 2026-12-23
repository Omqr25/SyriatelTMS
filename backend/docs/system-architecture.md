# SyriatelTMS system architecture

This document describes repository-supported components and data flows. Ports are destination defaults or reference mappings. Actual hosts, network zones, firewall rules and service locations require deployment evidence.

## Logical topology

The diagram shows the [Compose deployment](../docker-compose.yaml) with the optional [Matching overlay](../docker-compose.matching.yaml). Browser hosting and production TLS termination are outside this Compose definition. Arrows show who initiates access.

```mermaid
flowchart TB
    Guest["Guest portal"] --> Web["Nginx API entry"]
    Staff["HR, Supervisor and Trainee portal"] --> Web
    Web -->|FastCGI| API["Laravel PHP-FPM"]
    API --> DB[("MySQL")]
    API --> Files[("Private files")]
    Core["Default worker"] --> DB
    Scheduler["Scheduler"] --> DB
    Scheduler --> Files
    Export["Export worker"] --> DB
    Export --> Files
    Cert["Separate certificate worker"] --> DB
    Cert --> Files
    Worker["Optional Matching worker"] --> DB
    Worker -->|Read only| Files
    Worker -->|HTTP API| Model["Internal FastAPI service"]
    Core --> Delivery["Configured mail and push providers"]
    Scheduler -->|Push recovery| Delivery
```

### Components and runtimes

| Component | Repository implementation |
| --- | --- |
| Browser clients | Separate React/Vite builds for [guest applications](../../frontend/guest/package.json) and the [authenticated portal](../../frontend/main/package.json). Both use the API URL policies in [Main](../../frontend/main/apiBaseUrl.mjs) and [Guest](../../frontend/guest/apiBaseUrl.mjs). |
| Web tier | [Nginx Alpine](../dockerfiles/nginx.dockerfile) forwards Laravel requests to [PHP 8.5 FPM](../Dockerfile). [Laravel 13](../composer.json) owns authorization, validation and persistence. Local QPDF and PHP CLI processing are described in [upload validation](upload-validation.md). |
| Background work | [Worker commands](../start-worker.sh) separate default, export and Matching work. The [scheduler](../routes/console.php) runs lifecycle, delivery, reconciliation and cleanup tasks. The base Compose defines a dedicated certificate service. The sequential [certificate worker](../app/Console/Commands/WorkCertificates.php) runs separately via `php artisan certificates:work`. |
| Matching | [Python 3.12 container](../../matching-service/Dockerfile) running FastAPI/Uvicorn with a preloaded embedding model. Laravel owns the source CVs and allocation history. |
| Alternative deployments | The [Railway image](../Dockerfile.railway) runs Laravel's HTTP server, scheduler and default worker together. It also starts Matching, export and certificate workers; this combined QA process layout is not a production supervision design. Windows/Laragon supports direct local HTTP with local CLI dependencies. Neither option establishes the production platform. |

## Storage and sensitive data

[Database configuration](../config/database.php) falls back to SQLite when no connection is selected. Compose supplies MySQL with volume `syriatel_app_data`. The image has no version tag. **MySQL version selection remains deferred** pending compatibility review. Other available connection drivers do not establish active stores.

| Store | Data and access boundary |
| --- | --- |
| Application database | Accounts, roles, password hashes and history, recovery state, supervisor identity history, [profile photos](../app/Http/Controllers/Auth/ProfilePhotoController.php), applications, form answers, interview decisions, training records, evaluations, attendance, surveys and scores. Includes [parsed CVs and embeddings](../database/migrations/2026_11_30_000001_add_matching_data_to_applications.php), certificate snapshots, export metadata, inbox items and device tokens. |
| Operational database state | [Database queues](../config/queue.php) normally use `jobs` for core and Matching work, plus `applicant_export_jobs`, `certificate_jobs`, batches and failed jobs. Retry payloads can contain sensitive data. [Cache](../config/cache.php) and [Laravel sessions](../config/session.php) default to database drivers. JWT session checks are separate. |
| Files | [Local and private disks](../config/filesystems.php) share `storage/app/private` by default. Compose mounts `syriatel_app_attach` for the API, export worker and scheduler, and read-only for the Matching worker. Preserve applicant originals, evidence, gallery images, template backgrounds, issued PDFs and retained exports. Keep validation scratch files and expiring packages distinct from permanent records. The public disk has a separate root. |
| Security records | `security_audit_events`, `training_program_audits` and `certificate_events` retain activity and domain history. Technical logs are separate. See the [audit contract](security-audit-contract.md) and [operational security guide](operational-security.md) for audit boundaries, protected keys, recovery inventory and restoration. |
| Browser | The [portal API client](../../frontend/main/src/Api/axios.js) reads the bearer token from local storage. [Export transfers](applicant-exports.md) additionally use short-lived tickets and an HttpOnly credential. Downloaded copies enter the recipient's device boundary. |

## Major data flows

The diagrams group operations by data exchanged. Database and file nodes represent data at rest. Processing nodes include Laravel and its workers.

### Recruitment and Matching

```mermaid
flowchart LR
    G["Guest"] -->|Answers and attachments| A["Application API"]
    A -->|Original documents| F[("Private files")]
    A -->|Answers and file references| D[("Database")]
    H["HR"] -->|English scores and positions| L["Laravel"]
    S["Assigned supervisor"] -->|Interview feedback| L
    L -->|Scores, decisions and positions| D
    D -->|Queued work and inputs| W["Matching worker"]
    F -->|CV bytes| W
    W -->|CV, position or allocation inputs| M["Matching API"]
    M -->|Parsed data, vectors and results| W
    W -->|Results and run state| D
```

[Guest submissions](application-forms.md) use multipart data. Upload validation runs locally. [Matching](matching.md) processes queued inputs independently. Its [client](../app/Services/MatchingServiceClient.php) sends multipart CVs or JSON for embeddings, allocation and explanations, with `X-API-Key` and a correlation ID. The worker reads private files. The model service has no application storage mount in the overlay.

### Accounts, training and document delivery

```mermaid
flowchart TB
    U["Portal user"] -->|Login, recovery or authorized action| A["Laravel API"]
    A -->|Records, audit events and queued work| D[("Database")]
    A -->|Task evidence and backgrounds| F[("Private files")]
    D -->|Invitations, recovery and delivery work| N["Default worker"]
    N -->|Mail| E["Configured mail transport"]
    N -->|Optional push| P["Firebase"]
    D -->|Missed deliveries| R["Scheduled recovery"]
    R --> P
    D -->|Snapshots and jobs| W["Export and certificate workers"]
    F -->|Source documents| W
    W -->|PDF, XLSX and ZIP artifacts| F
    W -->|Progress and artifact references| D
    F -->|Requested file| A
    A -->|Authorized response or download| U
```

- **Identity.** [Guest endpoints and protected routes](../routes/api_v1.php) share the API. Protected groups use JWT authentication, current-session checks and applicable role and record checks. See [account lifecycle](account-lifecycle.md) and [one-use activation and recovery links](password-reset.md).
- **Training.** HR, supervisors and trainees exchange permitted program, task, attendance, leave, survey and evaluation data through Laravel. [Task evidence](trainee-task-workflow.md) is stored separately from task records. [Evaluation eligibility](evaluation-lifecycle.md) governs decisions.
- **Delivery.** [Exports](applicant-exports.md) capture database snapshots and pin original files. [Certificate generation](../app/Services/Certificate/CertificateGeneration.php) retains issued PDFs for later downloads. [Inbox delivery](notification-delivery.md) persists messages before optional push.

## Connection matrix and trust boundaries

| Initiator → destination | Protocol and destination | Purpose and boundary |
| --- | --- | --- |
| Browser → portal and API | HTTPS, normally TCP 443, configurable origin | Public and authenticated traffic. Default API path is `/api/v1`. Both production builds require HTTPS. [Laravel](../app/Http/Middleware/RequireSecureTransport.php) rejects insecure API requests outside local, development and testing. See [proxy prerequisites](password-reset.md). |
| Compose host → [Nginx](../nginx/default.conf) → PHP-FPM | HTTP TCP 8000 mapped to 80, then FastCGI TCP 9000 | Reference web entry and internal PHP listener. The HTTP mapping alone supplies no TLS termination. |
| Railway routing → Laravel | HTTP TCP `PORT`, default 8080 | Alternative application listener. Public ingress and proxy configuration depend on deployment. |
| Laravel processes → MySQL | MySQL TCP 3306 by default | Application queries and database-backed work. Compose publishes no database port. Verify grants and transport settings separately. |
| Matching worker → model service | HTTP TCP 8000 on `matching_internal` | Internal API key authentication. The overlay attaches the worker to both networks and the service only to the internal network. HTTP carries no transport encryption. |
| Laravel mail delivery → provider | [SMTP](../config/mail.php), configurable TCP port with fallback 2525, or [Gmail and OAuth](../app/Mail/GmailApiTransport.php) over HTTPS 443 | Email content and recipients cross the provider boundary. The log default cannot deliver mail. Production recovery excludes log delivery. |
| Backend and browser → Firebase | HTTPS 443 for provider APIs | Optional push using backend service credentials and browser messaging registration. Browser push transport also depends on the browser provider. |

Filesystem mounts and local subprocesses require filesystem and execution permissions, with no additional application network listener. The connection matrix describes application needs. It does not certify firewall policy.

## Internet access and integration decisions

- **Browser runtime.** The [main](../../frontend/main/index.html) and [guest](../../frontend/guest/src/styles/global.css) portals request Google Fonts. The [interview map](../../frontend/main/src/roles/hr/components/InterviewLocationMap.jsx) requests OpenStreetMap tiles over HTTPS. [Google Maps](../app/Models/Interview.php) and [social links](../../frontend/guest/src/components/Footer.jsx) involve user navigation.
- **Server runtime.** External mail and push services require provider connectivity when selected. The inbox can operate without Firebase. The Matching overlay sets `HF_HUB_OFFLINE=1` for its preloaded model. Local upload validation needs no external scanning service.
- **Build time.** Image registries, OS packages, Composer, npm, Python packages and model downloads require reachable sources or prepared mirrors and caches. Build access does not imply continuous production internet access.
- **Pending confirmation.** Record actual host OS versions, addresses, user and service locations, internal server public-IP status, firewall paths and approved external processors. Confirm whether IP, country or Syriatel GSM restrictions apply. [IP throttling](../app/Providers/AppServiceProvider.php) limits request rates only. No additional Syriatel enterprise integration is established by these flows. Confirm required internal web API contracts and hosting constraints before integration.

## Database query conventions

Laravel uses Eloquent and Query Builder with bound values. Examples include [task scopes](../app/Services/Task/TaskService.php) and [certificate searches](../app/Services/Certificate/CertificateArchive.php) with placeholders and escaped LIKE patterns. SQL identifiers require separate handling. The [export snapshot](../app/Services/Training/ApplicantExport/ExportStore.php) builds its projection from server-defined columns, wraps identifiers through the query grammar and binds values. The reviewed implementation has no stored-procedure dependency. Parameter binding and the optional stored-procedure requirement are separate controls.
