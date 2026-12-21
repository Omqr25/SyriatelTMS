# Phase 5 — Review before placement generation

**Development scope** covers isolated synthetic cycles only. The owner confirmed strict blocking for every actionable review, no deferral, and existing HR exceptions only after review, a current warning, a reason and confirmation. Admission, lifecycle, integrity, pending CVs and seats cannot be overridden.

Base `c45b32a` on `main` includes the development GO handoffs for phases [0](https://github.com/Omqr25/SyriatelTMS/pull/221), [1](https://github.com/Omqr25/SyriatelTMS/pull/228), [2](https://github.com/Omqr25/SyriatelTMS/pull/229), [3](https://github.com/Omqr25/SyriatelTMS/pull/236) and [4](https://github.com/Omqr25/SyriatelTMS/pull/239). Intervening UI, applicant filtering and authentication changes left the eligibility contract intact. The [Phase 4 report](matching-phase-4.md) covers the review queue. This branch adds enforcement for those cycles. Tested implementation `a41eb42` on `codex/matching-phase-5-enforce-review`. The PR contains the file list and final documentation revision.

## Operating the test cycles

1. Stop new runs and drain or stop old matching workers before changing versions. Use a disposable database. Deploy FastAPI first. Run `php artisan migrate --force` in `backend`, then update Laravel web, the matching worker and the dashboard together.
2. Use [the existing private service configuration](../backend/docs/matching.md). Set `APP_ENV=local` and `ELIGIBILITY_SHADOW_ENABLED=true` on both services. Set `MATCHING_REVIEW_PROGRAMS` on Laravel web and worker to the same comma-separated list of synthetic program IDs. Start with `MATCHING_REVIEW_ONLY=true`. Refresh cached configuration and restart both Laravel processes after changes. Keep this workflow disabled in production.
3. In Placements, assess the cycle and resolve every actionable rule. An approval permits competition for one pair. A decline excludes that pair and makes other pending rules for it inactive. Reopening can restore the block. The review queue includes applicants recommended elsewhere. Decisions never change admission, reserve seats or teach new aliases.
4. Release the pause on the isolated stack with `MATCHING_REVIEW_ONLY=false`. Remove or resave any stale or pre-existing unchecked locks. Confirm a current warning with a reason of at most 500 characters for an unmet rule or low score. Generate and inspect each result's rule evidence, explanation, score warnings and any exception. After inputs change, reassess and resolve new cases before retrying.

**Recovery** — Stop dispatch and stop old workers, preserve the database and restore `MATCHING_REVIEW_ONLY=true` on web and worker. Retain the allowlist, evaluator, credentials and history. Restart with the updated configuration. This pauses generation and lock saves for reviewed cycles while allowing assessment and review. Confirm the pause and compare history before resuming step 3. Never drop the evidence columns for operational recovery. A cycle with assessment history stays blocked if removed from the list or if review is disabled. Only never-assessed, unlisted cycles retain legacy generation.

## Contracts and persistence

- Laravel `AllocationRuns`, `GenerationReview`, `AllocationSnapshot` and `RunAllocationJob` check the latest assessment at enqueue, before solve and under the program lock before saving results. The snapshot covers the cohort and revisions, policy and registry, rule evidence, decision versions and events, locks and lock revision, names and scoring configuration. HTTP runs outside the write transaction. Revalidation failure leaves a failed run with no results or success notification.
- `GET …/matching/runs` adds `readiness.assessment`. It is null for legacy cycles. Reviewed status can be `missing`, `queued`, `failed`, `stale`, `paused` or `completed`. Check `block` even when completed. `unresolved` counts actionable pairs, `open_rules` counts their open rules and `affected_applicants` counts distinct applicants. Unavailable counts and `snapshot_version` are null. The server derives state for `POST …/matching/runs`. A 409 such as `reviews_pending`, `review_stale`, `lock_stale` or `generation_paused` requires corrective action.
- FastAPI `/api/v1/allocations/solve` receives `reviewed_pairs`, `snapshot_version` and the pins `shadow-v2` and `test-v1`. Each original assessment has one aligned resolution slot per rule. `/check-lock` uses `reviewed_pair`. Both recompute `/assess` evidence before applying scoped decisions. Confirmed failure takes priority over missing evidence. Invalid pins, stale evidence and incomplete coverage fail closed. Only the checked score and exception flag accompany the pair IDs for locks. Actor and reason stay in Laravel.
- The solver uses every eligible edge scoring at least 0.45 plus checked explicit locks. The `hybrid-v1` weights remain 35/15/20/20/10. Alternatives and score warnings use qualifying edges. Unassigned reasons distinguish eligibility, threshold and capacity. The reviewed solve returns local explanations from the same evidence and echoes the snapshot version. Laravel validates the response, seats and assignments before persisting.
- Migration `2026_12_21_000001_pin_matching_generation_reviews.php` adds `training_programs.matching_lock_revision` and nullable JSON `allocation_locks.review_check`, `allocation_runs.review_snapshot` and `allocation_results.eligibility`. Prior runs remain intact. Reviewed results retain pair and rule evidence and decision references. Run snapshots preserve lock actors, reasons, timestamps, scores and versions even after unlocking. Run creation and lock mutations use security audit events. The dashboard, result details and review dialog use English and Arabic messages.

## Reproduce the checks

Install the locked Composer dependencies, qpdf and Python development dependencies. Keep staging variables out of the test shells. Run from the repository root.

~~~sh
(cd matching-service && python -m pytest -q && python -m tests.unit.test_golden_eval)
(
  cd backend
  export APP_KEY="base64:$(openssl rand -base64 32)" DB_CONNECTION=sqlite DB_DATABASE=:memory:
  php vendor/bin/phpunit --filter Matching --display-skipped
)
(cd frontend/main && npm ci && npm test -- Matching && npm run build)
git diff --check origin/main HEAD
~~~

Use the [isolated MySQL commands and safety settings](matching-phase-3.md#reproduce-checks) with a fresh disposable database per suite and the Phase 5 migration last. Use `--force` for the three noninteractive migration commands.

| Check | Expected | Observed and redacted evidence | Result |
| --- | --- | --- | --- |
| P · pytest including solve and check-lock | All cases pass | 610 passed plus 4 subtests. See [HTTP tests](../matching-service/tests/integration/test_contracts.py) and [exclusion comparison](../matching-service/tests/unit/test_reviewed_golden.py). | Pass |
| P · offline golden | Preserve labelled rankings, placements and unassigned cases | Top 1 and top 3 both 19/19, MRR 1, placement 18/18, coverage 18/19, expected unassigned 5/5 with the offline concept encoder. | Pass |
| L · Matching on SQLite | Pass all portable tests | 55 passed, 860 assertions. Both MySQL-only tests skipped here ran separately below. See [generation cases](../backend/tests/Feature/MatchingGenerationTest.php). | Pass |
| L · MySQL matching features | Same behavior with MySQL locks and JSON | 51 passed, 772 assertions. | Pass |
| L · MySQL review race | One decision per version | 1 passed, 12 assertions. | Pass |
| L · MySQL attendance race | One notification and outbox entry | 1 passed, 12 assertions. | Pass |
| L · MySQL audit | Preserve matching audit behavior | 2 passed, 36 assertions. | Pass |
| L · Migrate, reverse one step, migrate again | Restore new schema on empty test database | All three succeeded. | Pass |
| F · clean install, matching tests and production build | Bilingual controls, blocking and history render, build succeeds | [24 tests passed](../frontend/main/src/roles/hr/pages/MatchingPlacementsPage.test.jsx). Vite built with a chunk-size warning above 500 kB. | Pass |
| Diff | No whitespace errors | Clean against the inspected main revision. | Pass |

Python HTTP tests use a test model. Laravel feature tests fake matching HTTP and queue work. Frontend unit tests mock the client. The connected checks below use actual processes.

### Shadow comparison of all 144 fixture pairs

The 24-CV, 6-position regression maps known city labels to controlled IDs only in the fixture. The test compares each old failed-rule set to the current one. There were **103 old exclusions, 42 retained and zero new exclusions**. No excluded pair went straight to eligible.

| Old outcome | Current outcome | Explanation of every group |
| --- | --- | --- |
| Excluded | 61 need review | 38 lacked verified keywords and major, 10 keywords alone, 7 major alone, 5 both plus missing city, GPA and year, 1 those three missing fields alone. |
| Excluded | 42 still excluded | 13 retained identical failures. Another confirmed failure remained for 19 after removing both terminology failures, 8 after removing keyword failures and 2 after removing major failures. |
| Passed | 21 need review | 16 lacked verified major and mandatory keyword evidence, 5 lacked verified major evidence alone. |
| Passed | 20 eligible | No unresolved mandatory rule or confirmed failure. |

The reviewed fixture therefore has 82 pairs needing review. Strict generation stays blocked. No reviewer decisions were invented to obtain placement metrics.

## E · Connected verification log

The isolated stack used `mysql:8.4` (8.4.13, digest `sha256:2eefa37102820b382a2655dd5f0d3c237dc9e7101881cf8606f0552b134676ac`). Other processes ran on the host with PHP 8.5.14, Laravel 13.47.0, Python 3.12.14, FastAPI 0.168.3, Uvicorn 0.58.0, OR-Tools 9.15.6755, Node 24.22.3, Vite 6.4.5, Playwright 1.62 and Chromium 156.0.8078.79. Portable tests used SQLite 3.46.1 and qpdf 12.2.0.

Use the rollout settings above and a shared local secret in `MATCHING_SERVICE_API_KEY` and `INTERNAL_API_KEY`. Set Laravel `MATCHING_SERVICE_URL=http://127.0.0.1:8512`. Python used `HF_HUB_OFFLINE=1` and `EMBEDDING_MODEL=test-model` as a matching label only. No model revision loaded. Embedding readiness was unavailable. The test exercised real assessment, solve, explanations, locks and the database worker with precomputed vectors. No extraction, real model inference or external model requests were involved.

Run these in separate shells in the indicated directories. Control worker pickup by draining the queue only at the specified steps.

~~~sh
# matching-service
python -m uvicorn app.main:app --port 8512
# backend
php -S 127.0.0.1:8515 -t public server.php
# frontend/main
VITE_API_URL=http://127.0.0.1:8515/api/v1 npm run dev -- --host 127.0.0.1 --port 5182
# backend, repeat after each assessment or run request
php artisan queue:work matching --queue=matching --stop-when-empty --sleep=0
~~~

Use two active HR accounts and a supervisor. Sign in normally and use fresh nonce and timestamp headers for direct API requests. Use recruiting cycles with pending applications, completed CVs, declared Python, GPA 85, major AI, an Artificial Intelligence education summary and a one-seat Research position requiring Artificial Intelligence. Set all stored model labels to `test-model` with skills and academic `[1,0]` and practical `[0,1]`. Mark position embeddings complete. Assess each listed cycle before generating. Each variation below uses a separate synthetic cycle unless noted. The table combines connected observations with the named automated suites for rule variants.

| Check and input | Expected | Observed evidence | Result |
| --- | --- | --- | --- |
| A · Compare baseline to an identical unlisted control | Approved AI equivalence gives access without an override | Legacy `all_ineligible` became one ordinary placement with `required_majors` supporting it. HR saw both spellings in run detail. The Python contracts also verified score 1, no lock warning, reverse aliases and Arabic diacritics. | Pass |
| B · Substitute Intelligent Systems Engineering for the only applicant | All-unresolved cohort blocks generation even at high similarity | 1/1 unresolved, direct POST returned 409 `reviews_pending`. The two-language scenario below kept Invented Degree visible. Python covers low similarity as well. | Pass |
| C · Python rule variants | Distinct tokens and negation cannot prove a rule | JavaScript, C++ and “No Python experience” left Java, C and Python open. Prose “it” and ML did not establish IT or AI. | Pass |
| D · Two applicants with GPA 65, minimum 80 | Exclude for GPA only | Both unassigned before override. Python also confirmed failure precedence over unknown major, inclusive minima, missing evidence requiring review and known negative commitment failing. | Pass |
| E · Python scope variants | Keep scoring separate from mandatory evidence | Description and target alone caused no major failure, repeated aliases counted once, one major sufficed, partial keyword coverage stayed blocked. | Pass |
| F · Add Invented Degree and one unrestricted General seat. Use English 1440×940 and Arabic RTL 390×940. | Block dashboard and API until a decision, then allow competition only for eligible pairs | Generate disabled and POST 409 in both. Approve in English, decline in Arabic, then POST 202 and 2/2 assigned each. General remained available to the second applicant. Research was an alternative only on approval. Reload preserved decisions. Reopening kept the other recommendation visible. | Pass |
| F · Keyboard and error states | Recover without hiding reviews | Enter opened detail, Escape closed it. Aborting search as timed out displayed failure and retry restored the list in both languages. No horizontal overflow. | Pass |
| G · Change minimum GPA to 70 after enqueue and before pickup | Require reassessment | `review_stale` with zero results. Reassessed before queuing again. | Pass |
| G · Change minimum to 75 inside solve | Prevent stale completion | A test-only barrier paused at `CpSolver.solve` until the position revision, requirement and completed vectors were saved. Resuming the real solver yielded `review_stale` with zero results. Reassess and retry placed 1/1. | Pass |
| G · Lock the AI placement, then raise minimum GPA to 90 | Invalidate old approval and require fresh HR confirmation | 409 `review_stale`, then `lock_stale` after assessment. The warning named GPA. Another HR actor and replay after save failed. Fresh reason and confirmation worked. Removing the lock left both prior runs unchanged. | Pass |
| G · Try a second lock for the single seat in D, then test a separate eligible applicant with negated vectors | Respect seats and separate threshold from rule failures | Second lock denied with `lock_capacity`. Low score returned `below_threshold` and no failed rules. Both kinds of exception required confirmation. Verified historical evidence in English and Arabic. | Pass |
| G · Tie 13 applicants across 13 one-seat positions | Assign all once | 13 distinct applicants and seats. Score warnings did not count as unresolved eligibility. | Pass |
| G · Authority and revisions | Deny unauthorized or stale changes | Supervisor redirected and API returned 403. Laravel suites cover races, cross-cycle decisions, changed applicants, extraction, locks and decisions, pending CVs, rejected applicants, lifecycle and invalid embeddings. | Pass |
| H · No suggestion service, missing policy, wrong registry or failed assessment | Keep unknowns reviewable and block unsafe runs | Unknowns reached HR offline. Python rejected missing or incorrect pins. Laravel and UI checks blocked unavailable assessments and distinguished failure from zero outstanding cases. | Pass |
| Recovery · Use a paused web process and pick up a queued run with a paused worker | Preserve review and history, prevent completion | New request returned 409, queued run failed `generation_paused` with no results. Reviews and prior runs remained available. Re-enabling and submitting a new run succeeded. A throttled request was retried after the rate limit window. | Pass |

**Aggregate verification** across repeats on the nine listed cycles checked each saved result against its run snapshot and position evidence. The 14 completed reviewed runs contained 44 rows, comprising 37 ordinary placements, 3 confirmed exceptions and 4 unassigned. All 37 ordinary placements were eligible and at or above 0.45. All 3 exceptions matched the applicant and seat and had an actor, reason and current confirmation. Zero hidden actionable applicants in the workflow checks, zero unresolved completed snapshots, zero duplicate applicants per run and zero overfilled seats. Four stale attempts and one paused attempt saved zero rows. Six decision events remained. Repeated synthetic checks cannot measure placement quality on real applicants.

## Handoff

Shared staging, independent HR validation, approved terminology, real embeddings and large-cycle performance remain outstanding. Snapshot storage and repeated validation grow with the number of pairs. Neither pilot nor production use is authorized. After merge or explicit base approval, Phase 6 may start. Phase 7 also requires a terminology approval owner. No subsequent phase is included.

**GO for isolated development** — all Phase 5 checks passed and no stale or unresolved run produced a placement.
