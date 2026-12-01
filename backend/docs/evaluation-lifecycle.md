# Evaluation lifecycle

Evaluation dates follow the trainee’s enrolled training program in Asia/Damascus. Registration status has no effect on evaluation eligibility. A program is historical for evaluation reads once the seventh day following its end has passed.

| Operation | Authorized actor and eligible trainee status | Date window |
| --- | --- | --- |
| Initial evaluation | Current supervisor of an Active or Completed trainee without an evaluation | Later of training start and end minus seven days, through end plus seven days, inclusive |
| File a review request | Trainee who owns an existing evaluation and has no prior request, with an available current supervisor. Active or Completed | Training start through training end, inclusive |
| Approve and replace, or reject | Current supervisor of an Active or Completed trainee with a pending request and a matching evaluation | Training start through end plus seven days, inclusive |
| Read an evaluation | Assigned supervisor, HR, or the evaluated trainee through their own API | Current and historical |
| Review requests | Current supervisor | Current and historical. Resolved requests are read-only |

Archived programs are read-only and excluded from the standalone Active trainee roster. The roster includes assigned Active trainees before training and through its inclusive end date. Opening another registration cycle does not affect either roster. Current data is reevaluated when forms load and when writes execute. Pages reflect eligibility as of their last response.

Both evaluator and request-owner IDs are retained for attribution. New requests are addressed to the current supervisor. The actor who performs a terminal action is separately stored in `decision_actor_id`. Earlier decisions have a null actor when none was recorded. Acceptance replaces the result atomically and preserves the original evaluation identity, date and author. Rejection preserves the entire result.

## Expiration

A pending request is effectively expired on reads and decisions from the first Damascus date after the processing deadline. The existing scheduler runs `evaluations:expire-requests` every minute to persist that status. The command updates only pending requests and preserves their timestamps, reasons, decisions and evaluations. Repeated runs are safe. Decision writes lock program, enrollment and request records, and the expiration command takes the program lock before updating requests. Program date changes affect eligibility until a terminal status is stored. Terminal statuses remain final.

## Deployment and rollback

1. Back up the database. Use the same verified release database for migration and the duplicate preflight below. Pause old API instances, queue jobs and scheduler processes that could read or write evaluation requests during the cutover. Confirm the standard scheduler runs on the new release.
2. Run the preflight query. Investigate every returned trainee ID. The migration refuses existing duplicate requests and preserves both records for an authorized resolution.
3. Run `php artisan migrate --force` from `backend`. Start the new backend and deploy the matching frontend. Run `php artisan evaluations:expire-requests` to persist overdue requests immediately if desired, then resume the scheduler and workers.
4. Use the usual `npm ci` and `npm run build` from `frontend/main` when building the frontend.

```sql
SELECT trainee_id, COUNT(*) AS request_count
FROM reevaluation_requests
GROUP BY trainee_id
HAVING COUNT(*) > 1;
```

The migration adds a nullable actor ID and a unique index on trainee ID. MySQL applies both in a single DDL statement. Rollback is blocked when expired requests or decision actors exist. Older application code cannot interpret the expired enum value. Once the new data exists, use a forward fix and keep the schema or restore a coordinated pre-release backup after assessing the writes that would be lost.

## Verification checklist

| Requirement | Implementation | Regression verification |
| --- | --- | --- |
| Inclusive business dates and initial eligibility | `EvaluationLifecycle`, `EvaluationPolicy`, `EvaluationService` | `EvaluationLifecycleTest::test_initial_window_is_authoritative_at_form_and_write`, short programs, archive and stale forms |
| Current assignment for writes and historical reads | `EvaluationPolicy`, `EvaluationService`, `EvaluationResource` | `EvaluationLifecycleTest` reassignment, reviewer availability and HR history cases |
| Trainee filing restrictions and confidentiality | Trainee evaluation controller and resource, `EvaluationPolicy`, `EvaluationPage` | `EvaluationLifecycleTest` request boundary cases, `TraineeAttendanceEvaluationTest`, confidentiality test in `SupervisorTraineeEvaluationsTest` |
| Read-only history and actionable count | Supervisor and HR evaluation pages, `EvaluationHistory`, `ReevaluationRequestResource` | `EvaluationLifecycleTest` history and expiration, `EvaluationsPage.test.jsx` collapsed history and actionable count |
| Expiration, decision integrity and MySQL locking | `ExpireReevaluationRequests`, `EvaluationService`, request integrity migration | `EvaluationLifecycleTest` scheduler lag and idempotence; `EvaluationMySqlConcurrencyTest` stale reads, duplicate writes, conflicting decisions, expiration race, and migration round-trip |
| Standalone roster and unrelated consumers | `TraineeService::myTrainees`, dedicated evaluation roster endpoint | `EvaluationLifecycleTest` overlapping cohorts, `TraineeTaskWorkflowTest`, `AbsenceLeaveManagementTest`, `AttendanceHardeningTest` |
| Existing result semantics, review workflow and Back button | Existing catalog and result components; `EvaluationEditor` and supervisor request page | `SupervisorTraineeEvaluationsTest` scoring and rollback, `EvaluationEditor.test.jsx` draft protection, `EvaluationsPage.test.jsx` review workflow |

For local verification, use a synthetic trainee enrolled in a registration-closed program. Check the standalone supervisor roster before and during training, test an initial form on either side of the final-week opening boundary, and load evaluation history after the grace period. Reassign an enrollment with a pending request and verify old and new supervisor access. Run the expiration command against the local fixture and verify the request remains visible as read-only. Check as both HR and trainee and switch between Arabic and English.

### Regression commands

From `backend`, point the test environment to in-memory SQLite or an isolated MySQL database. The MySQL test guard requires `APP_ENV=testing`, a loopback connection with a non-root account, an authorized database name ending in `_test`, `TMS_ISOLATED_MYSQL_DATABASE` matching that name, and `TMS_ISOLATED_MYSQL_SERVER_UUID` matching the actual test server. Clear `DB_URL`. MySQL concurrency cases use CLI PCNTL.

```sh
php vendor/bin/phpunit --do-not-cache-result tests/Feature/EvaluationLifecycleTest.php tests/Feature/SupervisorTraineeEvaluationsTest.php tests/Feature/TraineeAttendanceEvaluationTest.php tests/Feature/EvaluationMySqlConcurrencyTest.php
```

Append these test paths for the SQLite integration regression: `tests/Feature/TraineeTaskWorkflowTest.php tests/Feature/AbsenceLeaveManagementTest.php tests/Feature/AttendanceHardeningTest.php tests/Feature/TrainingProgramManagementTest.php`. From `frontend/main`, run `npm test -- --maxWorkers=2 --minWorkers=1` and `npm run build`.
