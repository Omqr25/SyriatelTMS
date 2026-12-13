# B2.3 implementation checkpoint (SEC-017)

Batch 1 implemented against planning commit `7b51aed`. Baseline is sync commit `a729870` on `fix/security-audit-events`, draft PR #155. It merges `origin/main` at `d7b00a58bdfdc762cd016fae1da13c6dd36b4082` without conflicts and retains B2.1 and B2.2 through `2a38a03`. Incoming PRs #157 and #158 adjust the Railway API URL module imports for the authenticated and guest frontends. The API URL, AuthContext, password recovery, and Settings Vitest files passed all 27 tests. The synchronization changed only frontend files.

## Batch 1 completed

- TrainerService records supervisor creation, profile changes, transfers and deletion against the account ID. The department helper delegates to the same locked update. An edit that changes both profile and department records both actions in one transaction. Unchanged fields produce no events.
- ApplicationService records assignment, screening, interview scheduling, rescheduling, cancellation and result submission, final admission decisions and enrollment activation. A business rejection is a successful decision with its own fixed action. Scheduling events use the saved interview ID and revision. Unchanged schedules return before auditing.
- SecurityAudit::mutation requires an authenticated actor and active transaction. It uses the role required by the route, B2.1 identifiers and allowlisted numeric metadata. A failed insert rolls back the operation before mail or inbox publication and uses the existing B1 localized 503. No schema change.
- Focused verification passed on PHP 8.5.13 and isolated SQLite, 48 tests with 774 assertions. SecurityAuditDecisionsTest injects insert failures, verifies Arabic errors, retries, role attribution, no-op protection and history after deletion. Existing assignment uniqueness rejects the same supervisor/application pair after screening rejection (observed SQLite 500). The attempted change rolls back without a success event. Separate follow-up for the client error response.
- MySQL concurrency and Windows Laragon remain unverified.

## Batch 2 completed

Based on `de698a9`. All producers use the existing transaction and B1 localized 503 on required audit failure. SecurityAudit accepts the verified actor passed to a domain service, including direct HR reservation calls. Existing request-based calls still resolve the API user.

- EvaluationService records the initial evaluation after criteria persistence. Each resolved request records one accepted or rejected event with the evaluation ID. Acceptance includes criteria replacement in the transaction. Rejection preserves previous results.
- AbsenceService records creation, actual reason changes and soft deletion. VacationRequestService records approval or rejection before notification. Events omit ratings, reasons, notes and personal content.
- CertificateReservations records one HR event per new batch after the reservation loop using the integer batch ID and affected count. Both replay paths reuse the existing reservation. Certificate override history stays in certificate_events. Worker publication is outside scope.
- Verification on PHP 8.5.13 and isolated SQLite passed 45 focused tests with 688 assertions. Injected audit failures exercised rollback of decisions, prior evaluation criteria, absence and leave state, batch records, certificate numbers, queue rows and override history. Repeated decisions and request-key replay were checked. The 79-certificate test passed again with explicit single-event and count assertions (36 assertions). No new migration is required.

## Original scope analysis

Paths below are relative to `backend/`. Place the required success event after the authorized state change inside the existing database transaction and before commit. Respect existing locks and idempotent returns. For any after-commit notification or job, leave delivery after commit so an audit rollback prevents dispatch.

| Area and source | Existing history and remaining integration |
| --- | --- |
| Supervisor provisioning, transfers and deletion — `app/Services/Organization/TrainerService.php:25`, `:73`, `:95`; HR routes in `routes/api_v1.php:325` | Role membership and department are current state. Record the HR actor and affected account on role-bearing provisioning/deletion, and the previous/new department IDs on an actual transfer. Preserve the subject ID before deletion. Provisioning and role attachment are one event, separate from the B2.2 activation-link event. The separate `assignDepartment()` helper has no verified route producer. Verify any other supported privileged provisioning path before adding hooks. |
| Applicant decisions — `app/Services/Training/ApplicationService.php:332`, `:362`, `:598`, `:659`, `:706` | Assignment, interview feedback, and application status capture business state and participants. They do not form a durable actor-attributed history of assignment, screening, interview result, final admission/rejection, and HR enrollment activation. Audit those five logical transitions after their writes. Record the application or interview ID and program, fixed stage/decision, and assigned supervisor ID where applicable. Enrollment activation creates the user, role, and trainee together. Keep it separate from later credential activation in B2.2. |
| Evaluation decisions — `app/Services/Evaluation/EvaluationService.php:111`, `:265` | The initial result stores author and scores. The re-evaluation request stores decision actor and status, but acceptance replaces results and criteria. Record one initial submission and one accept/reject decision per resolved request. Record the request and optionally evaluation ID for the latter. Keep the decision and replacement atomic. Exclude notes, ratings and hiring recommendations. |
| Attendance and leave — `app/Services/Attendance/AbsenceService.php:76`, `:136`; `app/Services/Attendance/VacationRequestService.php:137` | Absence state and soft deletion do not provide full edit/deletion attribution. Audit create, edit and delete after the locked write. Leave status and notification history do not provide a dedicated durable decision event. Audit approval and rejection after the locked transition using the actual current supervisor. Do not copy reasons or leave content. |
| Certificate issuance request — `app/Services/Certificate/CertificateReservations.php:32`, `:56`, `:99` | Batch and certificate records preserve operational state. Existing override events already identify actor and decision. Propose one event per newly reserved batch for the HR decision, with count and batch ID, including any override count if needed. Put it after reservations and before transaction commit. Idempotent request-key replay does not add another event. Worker publication is a separate scope decision below. |

## Existing history to retain

- Program create, update, archive/restore and delete write actor-attributed `training_program_audits` inside the mutation transactions. The migration intentionally keeps historical IDs independent of parent deletion. Keep this as SEC-017 evidence. Confirm whether reporting needs a correlation adapter before adding any duplicate events. `app/Services/Training/TrainingProgramService.php:77`, `:108`, `:157`, `:232`, `:313`.
- Dismissal already writes actor and timestamp through `fired_trainees` in the same transaction as account revocation and trainee/application updates. Keep this as evidence. Verify deletion and retention requirements separately before deciding whether a second history source is warranted. `app/Services/Organization/TraineeService.php:93`.
- Certificate override, exclusion/restoration and HR name updates already use `certificate_events` inside their transactions. Preserve the existing domain readers and exclude their reasons and names from shared audit metadata. `app/Services/Certificate/CertificateReservations.php:99`, `CertificateRoster.php:76`, `CertificateNames.php:70` in the same directory.
- The reviewed organization routes expose supervisor provisioning/deletion and department changes. A standalone trainee reassignment action, generic role administration endpoint, or certificate revocation action was not verified. Do not create a workflow for history coverage. Routine CRUD, background lifecycle maintenance and notification delivery stay outside the initial proposal.

## Failure policy and integration

Reuse `app/Services/Audit/AuditWriter.php`, the scoped request context and required-write behavior in `SecurityAudit.php`. Extend the latter with a small mutation entry point. Use a fixed action and positive typed IDs from the transaction. Capture the effective role from authorization, never from request data. Use fixed action names or bounded enum metadata for accepted/rejected and validated numeric IDs/counts only. Align the batch ID type with the persisted schema before extending the allowlist. No new audit table or schema change is proposed.

Required success writes fail closed with the existing localized B1 503 and safe internal diagnostic. Authorization denials remain best-effort through B2.2. Validation, conflicts, no-ops and retries do not produce success events. Keep a single producer at the domain transition. Do not add controller or queue observers for the same operation. Coordinate provisioning and activation semantics with Developer A. Keep proxy trust and device identity with Developer C. Reuse existing error surfaces, check submit state and preserve entered values after rollback.

## Remaining verification

MySQL concurrent writes and Windows Laragon smoke checks remain unverified. Keep the existing program, dismissal and certificate domain histories as evidence. Security can assess consolidated reporting separately.
