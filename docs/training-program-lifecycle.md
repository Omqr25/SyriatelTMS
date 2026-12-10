# Training program lifecycle guard

The training program calendar uses **Asia/Damascus**. Registration remains open through its end date. A published program completes at midnight after its final training day. An unpublished draft stays in preparation. Administrative archive is independent of completion, so HR can restore a completed program to historical browsing.

The server checks the effective cutoff before the completion job runs. The job records the cutoff in `completed_on` within the same transaction as the existing trainee and leave updates. Reconciliation also records completion for programs without enrollments. After cutoff, the program management API rejects edits and deletion. An archival transition or a later correction to the stored dates cannot remove a recorded cutoff. Certificate issuance continues to use the existing certificate permissions and eligibility rules.

## What this change enforces

| Entry point | Rule |
|---|---|
| HR calendar update and deletion | Reject completed and archived programs. Preserve existing revision, linkage, date-change confirmation and permission checks. |
| HR draft publication | Drafts are excluded from public intake. Publishing through the existing restore endpoint validates the calendar and requires an unexpired training schedule. |
| Application form save and publish | Allow preparation in a draft or before registration begins, subject to existing form revision and published-form protection. Reject administrative archive and completion. |
| Guest application submission | Only an eligible program with open registration can receive a new application. |
| HR trainee activation | Recruitment can continue after registration closes and during training. Activation rejects drafts, archived programs and completed programs. It still requires an accepted, assigned applicant. |

The [training program workspace documentation](training-program-workspaces.md#isolation-and-cutoff) describes how recruitment, matching, training and content operations apply the shared guard. Callers must also enforce their role, ownership and record checks.

## Evaluations and historical training records

`completion_at` is the first midnight after training, based on `completed_on` when present. The last training day is the preceding Damascus calendar date. Initial evaluations open seven days before that date or on the training start date, whichever is later. The evaluation window includes the seventh day after training. Trainees can request re-evaluation after receiving an initial result through the last training day. The current supervisor can decide pending requests through the end of the evaluation window.

At `evaluation_closes_at`, the first instant of day eight, the expiry job records pending requests as `expired` and leaves existing results intact. Clients can display the expiry as an automatic rejection with the deadline as its reason. Historical task and plan reads preserve progress and access rules. HR leave history includes Accepted requests.

## Manual archive and restore

HR can query `GET /api/v1/training_program/{id}/archive-readiness`. The response data includes `can_archive`, `blockers`, `warnings` and `revision`. Archive and restore use the existing endpoints and take `expected_revision`. The archive write repeats every readiness check under the program lock. If blocked, it returns HTTP 409 with `data.reason = archive_blocked` and the current readiness fields. The expiry job must persist expired requests before archival can proceed.

| Blocker | Meaning |
|---|---|
| `PROGRAM_NOT_COMPLETED` | The program has yet to finish or its completion job is still pending. |
| `EVALUATION_WINDOW_OPEN` | The program has yet to reach day eight after training. |
| `REEVALUATION_PENDING` | A stored re-evaluation request is still pending. |
| `CERTIFICATE_ISSUANCE_PENDING` | A certificate is queued or generating. |
| `SURVEY_ACTIVE` | A program survey is scheduled or open. |
| `PROGRAM_ARCHIVED` | HR already archived the program. |

`EVALUATIONS_INCOMPLETE` and `CERTIFICATES_UNISSUED` are warnings. Unfinished tasks keep their recorded state. Certificate issuance and survey publication acquire the program lock before accessing their records, so they cannot start while the program is archived.

Restoring an eligible administrative archive returns it to Completed. The audit records the actor and transition time. The original completion date and historical records persist across archive and restore. The restore endpoint also retains its draft publication path. Legacy archives created before training completed stay read-only.

## Archive reminders

The hourly `training-programs:remind-hr-to-archive` command sends one inbox event to active HR users once a program has been complete for 30 days and is still unarchived. The first scheduled run includes programs whose reminders are already overdue.

The inbox event type is `training_program_archive_reminder`. Its metadata contains `training_program_id`, `record_type=training_program`, and `record_id` equal to the program ID. The durable event key prevents duplicate reminders across scheduler retries and restore cycles. Evaluation inbox events also provide `training_program_id`, `record_type` and `record_id` alongside their existing identifiers.

## Integration contract

For a write, resolve the owning program from the authorized target, take the program lock inside the write transaction, then reload the target and confirm its ownership before calling `ProgramLifecycleGuard::ensureAllowed()`. When a caller supplies program context, pass that context as the expected ID and compare it with the resolved owner. Apply the same rule to legacy GET routes that mutate state. For jobs that call a remote service, recheck ownership and lifecycle under the program lock before persisting the result.

| HTTP 409 code | Meaning |
|---|---|
| `PROGRAM_COMPLETED` | The program reached its cutoff and the operation would change historical records. |
| `PROGRAM_ARCHIVED` | Administrative archive prevents the operation. |
| `INVALID_PROGRAM_PHASE` | The action is unavailable during the current phase or in an unpublished draft. |
| `PROGRAM_CONTEXT_MISMATCH` | The expected program differs from the authorized record's owner. |

Responses provide an Arabic or English message and expose the code at the top level. Guest submission also retains its existing `data.reason = registration_closed` so older clients can refresh intake state. Program responses add `lifecycle_phase`, `is_draft`, `administratively_archived_at`, and `completion_at`. The legacy `phase` and `archived_at` response fields continue to group drafts and archives for deployed clients.

## Migration and deployment

Pause traffic and scheduled/queued work on the old version while migrating. Run `php artisan migrate`, deploy the updated application, then restart workers and the scheduler. Old processes assume that every hidden program has an archive timestamp.

The migration moves a legacy draft marker only when the create audit identifies a draft with no later archive/restore event, the registration history indicates it never opened, and no applications, plans or certificates are linked. Other legacy archived rows keep their archive timestamp. It records elapsed cutoffs from stored dates and recovers earlier cutoffs when the audit records a post-cutoff extension. Legacy changes without sufficient date evidence require review. Existing enrollments and program dates stay in place.

Take a database backup before deployment. This is a forward-only migration because dropping the new fields would discard protection and draft history.
