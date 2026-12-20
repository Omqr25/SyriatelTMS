# Phase 3 · Rule-level eligibility reviews

This is a development workflow for synthetic cycles. Phases [0](matching-phase-0.md),
[1](matching-phase-1.md) and [2](matching-phase-2.md) merged in #221, #228 and #229.
The original checkout was 37a9b68. The changes through the updated base 4cbca21
are frontend-only. The Phase 2 contract and its test-only registry still apply.
HR owns operational approval of both the registry and review policy.

## Enable in isolation

1. Use a disposable database and the [matching service setup](../backend/docs/matching.md).
   Apply Laravel migrations before deploying the new application code.
2. Configure the matching URL and shared internal key. Set
   `ELIGIBILITY_SHADOW_ENABLED=true` on Laravel web, its matching worker and
   FastAPI. Use `APP_ENV=testing`, `test`, `local` or `development` on all three.
   Production cannot use these endpoints. Restart the processes after changes.
3. Use a recruiting cycle with completed synthetic application extractions and
   indexed positions. Run `php artisan queue:work matching --queue=matching`.
   A pending CV blocks queueing and processing. Failed, OCR and missing CVs stay
   in the existing readiness report. Rejected and terminal applications stay
   outside the pool. Position vectors must be nonzero. Models and dimensions must agree.

The internal POST to `/api/v1/allocations/assess` uses the existing
[Phase 2 schema](../matching-service/app/schemas/assessment.py) with
`policy_version=shadow-v2` and `registry_version=test-v1`. Laravel checks
both pins, pair coverage and uniqueness, rule order, keyword indices, source,
method, reason, concept, state and precedence. Any failure discards the batch.
Use a new immutable version for every policy or registry change. Never edit
a published version in place.

## HR API

Use the existing authenticated API client, a fresh timestamp and nonce on each
request, and the selected cycle in `X-Training-Program`. All paths below are
relative to `/api/v1/training-programs/{program}/matching`. The authenticated
actor must be active HR with current access to recruit in that program.
English and Arabic response messages follow `Accept-Language`.

| Request | Response in data |
| --- | --- |
| POST `assessments` with no inputs | 202 with assessment_id and queued status. An identical pending request returns the same ID. A new request after completion creates a fresh snapshot. |
| GET `reviews?page=1&per_page=50` | 202 while queued. On completion, 200 with both versions, counts, cases ordered by ID and pagination. Page size is 1–100. |
| GET `reviews/{case}` | Current version and fingerprint, declared value, requirement, rule outcomes, effective state, primary reason and chronological decision history. |
| POST `reviews/{case}/approve` or `decline` | Resolve one open rule and return updated detail. |
| POST `reviews/{case}/reopen` | Return a resolved rule to open and append a new event. |

For each action send only the current case fingerprint, integer version and
a required reason of at most 500 characters. Use the values from case detail.
Never paste a CV, names or contact details into the reason. Do not log request
or response bodies. Only authorized detail exposes declared evidence and history.

```js
const { fingerprint, version } = detail.data.case
const body = { fingerprint, version, reason: "Verified against the submitted qualification" }
```

A retry with the same actor, version, action and reason returns the current
decision without another event while that decision is still current. Another
reviewer or a stale version receives 409. Reload before retrying a conflict.
The browser cannot set the actor, state or status. Reviews never reserve a seat,
alter admission, create aliases or modify placement runs. Existing solve and
check-lock calls, score warnings, override checks and thresholds are unchanged.

### Counts and precedence

* `pairs = eligible + ineligible + review_pairs`. The first two categories
  are automatic outcomes. A confirmed failure such as low GPA takes precedence.
  An unresolved major alongside it remains in the snapshot without opening a
  case that cannot affect the outcome.
* `review_pairs = approved + declined + unresolved`. Group by application
  and position. Any decline wins, then any open rule, then all approved.
  These outcomes map to ineligible, needs_review and eligible respectively.
  A case is keyed by rule and original keyword index where applicable.
* `open_rules` and `affected_applicants` count actionable rules and distinct
  applicants on unresolved pairs. All cases remain visible across pages,
  including open siblings of a decline. Reopening the decline can make those
  siblings actionable again. An assignment elsewhere never removes a case.

### Failure and recovery

A missing assessment, stale batch, in-progress conflict or failed job returns
409 with a machine-readable `data.reason`. Only a completed, current assessment
can show a successful empty list. A stale decision returns `review_stale` or
the applicable readiness or lifecycle conflict. Invalid input returns 422,
missing authentication 401, denied role 403 and disabled review 404.

| Failure code | Action |
| --- | --- |
| assessment_required, assessment_pending | Start a batch or wait for the current one. |
| review_stale, applications_pending, positions_not_ready, embedding_version_mismatch | Check live inputs, finish processing and reassess. |
| assessment_unavailable | Check shadow configuration, policy, registry and request validity. FastAPI returned 404, 422 or 503. |
| invalid_response, service_unavailable, assessment_failed | Check contract, connectivity and worker health. Fix the cause and queue again. |
| review_forbidden, program_unavailable | Recheck HR access and program lifecycle. |

The additive migration introduces a hidden application evidence revision,
`matching_assessments`, immutable `matching_pairs` snapshots, mutable
`matching_cases` and append-only `matching_decisions`. Events refer to the
exact snapshot used, actor, action, reason, timestamp and version. The case
version has a unique event constraint. No CV content or embeddings are copied
into these tables. Keep previous assessments for audit. Only the latest completed
assessment is usable, and only while it is the latest attempt and still current.

The worker calls FastAPI outside the write transaction, then locks the program,
checks permissions, reloads inputs under lock and verifies the queued fingerprint.
Requests compare the full batch to guard against an incomplete cohort. Refresh
after any change. Each pair has a separate digest of its application metadata,
CV hash, extraction content and revision, model, position payload and embedding
revision, both pins and validated rules. Only unchanged cases from the preceding
successful snapshot carry forward. A changed position leaves other positions'
decisions intact after refresh. An identical forced extraction gets a new revision.
Full input checks and program-level locking can slow large or busy cycles.
The capacity benchmark remains outstanding.

For recovery, stop new review requests and drain or pause matching workers.
Disable the shadow switch, retain all audit tables and restore the previous
application and workers. Keep queued review jobs away from old workers.
Re-enable only with validated versions and rerun assessment. Never present a
failed assessment as clear. Reverse the migration only on a disposable copy.

## Reproduce checks

Use PHP 8.5 with the Composer lock file, qpdf, Python 3.12 and project dev
dependencies. Run from the repository root.

```sh
(
  cd matching-service
  python -m pytest -q tests/integration/test_contracts.py
  python -m pytest -q
  python -m tests.unit.test_golden_eval
)
(
  cd backend
  export APP_KEY="base64:$(openssl rand -base64 32)" DB_CONNECTION=sqlite DB_DATABASE=:memory:
  php vendor/bin/phpunit --filter Matching --display-skipped
  php vendor/bin/phpunit --filter 'ApplicantReuseTest|ApplicantExportTest'
)
git diff --check origin/main HEAD
```

For MySQL 8.4 follow the [test database guard](../backend/tests/Support/IsolatedTestDatabase.php).
Use a separate disposable local database per row below. Set APP_ENV=testing,
DB_CONNECTION=mysql, DB_HOST=127.0.0.1, non-root credentials, DB_DATABASE
ending in _test, TMS_ISOLATED_MYSQL_DATABASE equal to that name and
TMS_ISOLATED_MYSQL_SERVER_UUID from that server. Leave DB_URL and DB_SOCKET
empty. Both races need SELECT on performance_schema. The review race also needs PCNTL.

| Check | Commands in backend |
| --- | --- |
| Matching feature tests | `php vendor/bin/phpunit --filter 'Tests\\Feature\\Matching(?!ReviewConcurrency)'` |
| Review race | `php vendor/bin/phpunit --filter MatchingReviewConcurrencyTest` |
| Attendance race included by the broad filter | Run migrations, then `RUN_MYSQL_ATTENDANCE_CONCURRENCY=1 php vendor/bin/phpunit --filter test_conflicting_decisions_create_one_matching_notification_and_outbox_entry` |
| Independent audit tests on an empty database | `php vendor/bin/phpunit --filter 'SecurityAuditFoundationTest.*matching'` |
| Migration recovery | `php artisan migrate`, `php artisan migrate:rollback --step=1`, then `php artisan migrate` with the review migration last |

For a connected check use one synthetic AI applicant with Python and GPA 65,
a shared test model version and identical nonzero two-dimensional vectors.
Use four positions with no rules, Arabic AI and Python equivalents, an invented
required major, and that major with minimum GPA 80. Expect two automatic passes,
one confirmed failure for GPA and one open rule. Approve, reassess, reopen,
decline, reopen and approve. Check history, stale replay, authorization and the
absence of placement locks. The PR records exact counts and limitations.
