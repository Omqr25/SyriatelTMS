# Phase 4 · Bilingual HR eligibility queue

## Using the dashboard

In **Applicant Management → Vacancy Matching**, choose the training cycle and
**Mandatory rule reviews**. Use **Assess eligibility** after changing evidence,
or if there is no current assessment. Wait for the worker to finish. A service
error, an invalid result and an assessment in progress all withhold totals.
Check the CV readiness panel separately for missing, failed or OCR inputs.
Placement score and CV warnings stay in the run view.

The first three totals count distinct applicants, unresolved application–position
pairs and open rules requiring a decision across the **whole cycle**. The next
two count approved and declined pairs. The filtered result count includes
all pages. Search by applicant name, academic major, field of study or position
title. Filter by position, rule or rule status. Use Reset to clear the filters.
A case stays visible when the latest completed run suggested a different
position. A declined rule takes precedence. Open siblings remain visible with a
note and return to the actionable count if the decline is reopened.

Open **Review evidence** to compare the declaration and requirement, check
the source, original uncertainty reason, confirmed concepts on the pair and
earlier decisions. A missing value is explicit. Enter a reason without names,
contact details or CV text, choose Approve, Decline or Reopen and confirm.
A conflict discards the pending action and reloads the list. Reopen the detail
and inspect the current version before trying again. After a network error,
check history first because a write may already have committed.

A decision covers exactly one rule for one application and position. It
does not reserve a seat, change admission, create an alias or feed the current
placement solver. **Placement runs and locks** takes HR to the existing run
details and override checks. Position setup still accepts custom majors.
Target majors guide scoring. A single approved required major suffices.
Every mandatory keyword needs evidence.

## Enable and recover in isolation

1. Start from the merged [Phase 3](matching-phase-3.md) code. The original
   development report tested 2b7ed8f. Merge 4beb6da includes that commit
   and unrelated task and survey changes. Verified earlier merges #221,
   #228 and #229. There is no new migration, queue, policy, model or registry.
2. Follow the [service setup](../backend/docs/matching.md) and Phase 3 guard
   instructions. Use an isolated database, synthetic records, active HR
   accounts and recruiting cycles. Set `APP_ENV=local` and
   `ELIGIBILITY_SHADOW_ENABLED=true` on web, matching worker and FastAPI.
   Keep the same internal service key on all processes.
3. On Laravel web and worker, set `MATCHING_REVIEW_PROGRAMS` to a comma-separated
   list of the synthetic cycle IDs. Reload configuration and restart both.
   With the variable unset, the UI and new search endpoint are off and the
   existing Phase 3 API retains its original shadow controls. A configured
   list also restricts detail, decisions, assessment and worker access.
4. For recovery, pause new assessments, drain the worker and remove the
   affected IDs. Set the variable to an explicit empty string to close all
   cycles. Keep the variable configured. To disable shadow operation entirely,
   turn off the shadow switch too. Restart the affected processes, retain
   all assessments and events and verify access denial. Restore only approved
   test IDs and reassess stale evidence. Existing generation is independent.

## API changes

Under the authenticated program matching prefix, GET `runs` adds the
`review_queue` capability. POST `reviews/search` accepts `page`, `per_page`
(1–100), `position_id`, `rule`, `status` (open, approved or declined) and
`search` (up to 100 characters). Search is a literal substring. Keep request
bodies out of logs. The dashboard uses ten cases per page. The response uses
the Phase 3 list envelope with cycle counts and filtered pagination. Each row
adds the applicant name, position title and most recent completed suggestion
when available. Detail retains `case.review_reason` after decisions.
The existing fingerprint, version, reason and permission checks still apply.
The browser submits no eligibility state.

## Connected test and action log

Used a disposable local staging stack with Laravel 13.47.0 on PHP 8.5.14,
SQLite 3.46.1, a database worker (`php artisan queue:work matching --queue=matching`),
Python 3.12.14, FastAPI 0.168.3, Uvicorn 0.58.0, OR-Tools 9.15.6755,
Node 24.22.3, Vite 6.4.5 and Chromium 156.0.8078.79. These processes ran
directly on the host. MySQL checks used mysql:8.4 (8.4.13, digest
`sha256:2eefa37102820b382a2655dd5f0d3c237dc9e7101881cf8606f0552b134676ac`).
Assessment used shadow-v2 and test-v1, with no external model calls.
Use the same test-model label on FastAPI and stored synthetic vectors.
The embedding model itself was unavailable. Assessment, solve and lock checks
used precomputed vectors, real HTTP and the real worker. An initial mismatched
model label correctly blocked solve. The matching runs below used aligned labels.

Create two equivalent cycles for the English and Arabic runs. In each,
use two pending applications with completed extracts, GPA 85, declared Python,
and majors Invented Degree and Intelligent Systems Engineering. Use two seats
per position. General has no rules, Research requires AI, Analytics requires
AI and Python, Java and SQL, and Operations requires Java, C and SQL.
Use [1,0] for skills and academic and [0,1] for practical on all inputs.
Generate a legacy suggestion and assess. Both applicants should have General
as their recommendation. Add a third allowed cycle with General only and
one excluded control cycle. Use fresh authenticated requests for two HR
accounts and one supervisor, including the existing nonce and timestamp headers.

| Check and action | Expected and observed on the final run | Result |
| --- | --- | --- |
| B · English desktop 1440×940 and Arabic RTL 390×940 | Both unknown majors appeared for AI despite matching vectors. Of eight pairs in each cycle, two passed automatically and six needed review. Two applicants and 14 actionable rules. | Pass |
| Search and navigation | Page two had four rows. Searching the second degree returned seven rules, then two after filtering to majors. Totals stayed 2 / 6 / 14. Enter opened detail, Escape returned focus and Tab reached decisions. No horizontal overflow. | Pass |
| F · Approve Research for the first application | The separate General recommendation remained visible. Totals changed to 2 / 5 / 13, with one approved pair. | Pass |
| F · Decline the Analytics major for the same application | Totals became 2 / 4 / 10. The two other open rules on that pair were labelled inactive. One approval and one decline survived reload. | Pass |
| Reopen Analytics | History persisted. Totals returned to 2 / 5 / 13. | Pass |
| G · Second HR actor declines Analytics after first actor prepares approval | The stale confirmation returned 409. After refresh, totals were 2 / 4 / 10. Reopening both decisions restored 2 / 6 / 14. No admission changes or locks. | Pass |
| Timeout and retry | Aborted one browser search as timed out in each language. No rows or empty-success message appeared. Retry restored both pages and the original counts. | Pass |
| Scope and empty states | A supervisor was redirected with zero review requests. Search, detail and write returned 403. The control cycle denied search with 404. The General-only cycle showed completed and empty. Position and status filters yielding zero showed a filter message. | Pass |
| Lock separation | Changed the recommended position's requirement to AI after solve on disposable data. The live lock check returned 409 and required a reason and confirmation. Cancelled and restored the fixture. | Pass |
| Recovery | A second Laravel instance with an explicitly empty list hid the queue and returned 404 for search, detail, write and assessment. After the browser runs stopped, all 24 events from two passes per language remained and re-enabling access restored the counts. | Pass |

Redacted captures show the [English queue](matching-phase-4/en-queue.png),
[English evidence](matching-phase-4/en-evidence.png),
[Arabic queue](matching-phase-4/ar-queue.png) and
[Arabic evidence](matching-phase-4/ar-evidence.png).

## Repeatable checks

Run from a clean checkout with Composer dependencies, qpdf (set `QPDF_BINARY`
if installed outside its default path), and the Python dependencies described
in [Phase 3](matching-phase-3.md). Keep the staging variables out of test shells.

```sh
(cd frontend/main && npm ci && npm test -- Matching && npm run build)
(
  cd backend
  export APP_KEY="base64:$(openssl rand -base64 32)" DB_CONNECTION=sqlite DB_DATABASE=:memory:
  php vendor/bin/phpunit --filter Matching --display-skipped
)
(cd matching-service && python -m pytest -q && python -m tests.unit.test_golden_eval)
git diff --check origin/main HEAD
```

Use [the isolated MySQL commands](matching-phase-3.md#reproduce-checks)
for the feature, audit and two race suites. No persistence or locking change
requires migration reversal here. The PR records the tested revision and totals.
Frontend unit tests mock the matching client. Laravel feature tests use fake
queue and HTTP responses. The connected log above covers the process boundary.

This is a development check with scripted HR sessions. Shared staging,
independent HR sign-off, real embeddings, production data and large-cycle
performance remain unverified. The sample registry is test-only. Phase 5
requires a merged or explicitly approved base and owner confirmation of the
test cycle's blocking and override policy.
