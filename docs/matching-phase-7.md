# Phase 7 · Reviewed terminology

## Development scope

Branch `codex/matching-phase-7-terminology` started from verified remote
`main` at `a0dc8b777365d099a5e4c2c4579a458906628335`.
The implementation under test is `0b24cac916671b9140637dc1321fea4708d79490`.
The PR contains the file list and this evidence update.

Verified the Phase 0–5 merges (#221, #228, #229, #236, #239 and #247)
and [Phase 5 development GO](matching-phase-5.md). The requester took
responsibility for development terminology approval. Optional [Phase 6](matching-phase-6.md)
merged in #249. Its 614 Python tests plus four subtests passed before
the new checks. Graphify indexed that merge. The only later main changes
were a demo calendar repair and announcement tests in #248.

## Controls and contracts

- The [operator guide](../backend/docs/matching.md#maintaining-matching-terminology-in-development)
  covers configuration, use and recovery. The new migration creates
  `matching_terminology` for proposals and published revisions and
  `matching_major_exceptions` for position policy. It leaves allocation,
  review and admission history intact. No backfill.
- [Laravel](../backend/app/Services/Matching/MatchingTerminology.php)
  owns the current revision. The trusted starting file is the digest-pinned
  `test-v1` fixture. A published snapshot includes its parent and validated
  concepts. The first 32 hex characters of SHA-256 over the stored UTF-8
  bytes fit the existing revision column. A restore gets a fresh revision.
  No API edits a stored snapshot. A unique published parent prevents forks.
- The HR endpoint is `GET|POST …/training-programs/{program}/matching/terminology`.
  GET serves the catalog, pending changes, active exceptions and publication
  history. Supply `revision` for export. POST accepts `alias`, `retire`, `import`,
  `restore`, `exception`, `revoke`, `preview` or `publish`. HR role, account,
  program and recruiting restrictions apply. New publisher permission
  `MATCHING_TERMINOLOGY_PUBLISHERS` defaults to empty. A proposer cannot
  publish their proposal. Audit events omit labels, rationale and evidence.
- FastAPI adds private POST operations under `/api/v1/allocations`.
  `registry` validates through the [existing resolver](../matching-service/app/services/terminology.py).
  `registry/preview` compares both revisions with the existing scorer.
  Reviewed assessment, suggestions, solve and check-lock accept the pinned
  `registry_snapshot` with `registry_version`. The service recomputes the
  digest. A position can carry exact `accepted_majors` with evidence method
  `position_exception`. It does not alter the alias index.
- [Publication](../backend/app/Services/Matching/TerminologyPublication.php)
  binds confirmation to the reviewer, proposal, cycle, version, assessments,
  cases, applicant names and lock revisions. It rechecks under program locks,
  publishes and queues reassessment atomically. Only the source cycle returns
  applicant details. Other cycles contribute aggregate counts. Current cases
  reopen conservatively on a registry change. Historical runs keep their
  original review evidence and revision.
- The [HR interface](../frontend/main/src/roles/hr/components/matching/MatchingTerminology.jsx)
  separates local approval, position policy and reusable changes. It includes
  bilingual label and alias search, exact custom entry in the position fields,
  preview, confirmation, history and JSON exchange. English and Arabic
  translations cover both the API and HR interface.
- No changes to `shadow-v2`, `hybrid-v1`, weights 35/15/20/20/10, threshold
  0.45, admission, deferral, model selection, embedding readiness or capacities.

## Reproduction

Install the project Python dev dependencies, locked Composer dependencies
and qpdf. Use fresh local secrets, a clean frontend checkout and isolated
test shells without staging variables.

~~~sh
(cd matching-service && python -m pytest -q && python -m tests.unit.test_golden_eval)
(cd backend && export APP_KEY="base64:$(openssl rand -base64 32)" DB_CONNECTION=sqlite DB_DATABASE=:memory: && php vendor/bin/phpunit --filter Matching --display-skipped)
(cd frontend/main && npm ci && npm test -- Matching && npm run build)
git diff --check origin/main HEAD
~~~

Use [the isolated MySQL setup](matching-phase-3.md#reproduce-checks) for
each database row. Run the two races in `MatchingReviewConcurrencyTest`
together on an otherwise unused migrated database. Set the test database
name and server UUID guard for each command. Never target a shared database.

| Check and evidence | Expected | Observed | Result |
| --- | --- | --- | --- |
| P · [Contracts](../matching-service/tests/integration/test_contracts.py) and full suite | Resolve both directions, preserve A–H, reject mixed revisions and tampered seed, keep domains distinct | 617 passed plus 4 subtests. English and Arabic alias checks covered assess, reviewed solve and check-lock. Skill-only preview detected a score change. | Pass |
| P · [24 CVs × 6 positions](../matching-service/tests/unit/test_reviewed_golden.py) | Preserve all 144 baseline outcomes | 20 eligible, 82 unresolved, 42 ineligible and zero new exclusions | Pass |
| P · Offline golden | Preserve ranking and placement | Top 1 and top 3 both 19/19, MRR 1.0, placements 18/18, coverage 18/19 and unassigned 5/5 | Pass |
| L · [Matching on SQLite](../backend/tests/Feature/MatchingTerminologyTest.php) | All portable checks pass | 61 passed, 961 assertions. Three MySQL-only tests handled below | Pass |
| L · MySQL matching features excluding concurrency | Same behavior on MySQL | 57 passed, 873 assertions | Pass |
| L · [MySQL races](../backend/tests/Feature/MatchingReviewConcurrencyTest.php) | One decision per case and one publication per base | 2 passed, 25 assertions. Second writer waited on the program lock and received a stale conflict | Pass |
| L · MySQL attendance race | No duplicate matching notification or outbox entry | 1 passed, 12 assertions | Pass |
| L · Independent MySQL audit tests | Preserve audit controls | 2 passed, 36 assertions | Pass |
| L · Migrate, reverse one step, migrate again with Phase 7 last | Restore both new tables | All three commands succeeded | Pass |
| F · Clean install and [matching suite](../frontend/main/src/roles/hr/pages/MatchingPlacementsPage.test.jsx) | Loading, proposal scope, bilingual fields, preview and stale rejection | 330 packages installed, 31 tests passed | Pass |
| F · Production build | Successful bundle | Vite succeeded with a warning about chunks above 500 kB | Pass |
| Hygiene | No whitespace or new style failures | Git diff check and Pint on the terminology controller, migration, new services, assessment batch and queue, terminology and concurrency tests passed | Pass |

Python HTTP tests used injected encoders and the offline golden used its
concept encoder. Laravel feature tests simulated matching HTTP and queue
dispatch. Vitest mocked API clients. Connected checks below used real
HTTP, authentication, FastAPI, MySQL, Laravel, the matching worker and Chromium.

## Connected development checks

Native processes on Debian 13, without container images. MySQL Community
8.4.13, SQLite 3.46.1, PHP 8.5.14, Laravel 13.47.0, qpdf 12.2.0, Python
3.12.14, FastAPI 0.168.3, Uvicorn 0.58.0, OR-Tools 9.15.6755, NumPy 2.5.5,
PyTorch 2.8.0+cpu, sentence-transformers 6.3.0, transformers 5.27.1,
Node 24.22.3, Vite 6.4.5, Playwright 1.62.0 and Chromium 156.0.8078.79.

1. Follow the [Phase 5 process commands](matching-phase-5.md#e--connected-verification-log)
   with FastAPI on 8512, Laravel on 8515, Vite on 5182 and the matching
   worker drained after each step unless indicated. Use `APP_ENV=local`,
   `ELIGIBILITY_SHADOW_ENABLED=true`, `MATCHING_REVIEW_ONLY=false`,
   suggestions off, `HF_HUB_OFFLINE=1`, and `EMBEDDING_MODEL=test-model`.
   No checkpoint was loaded. The readiness endpoint for inference remains
   unavailable. Only precomputed synthetic vectors were used. No external
   model requests, extraction or new semantic inference.
2. List two recruiting cycles. Use three active HR accounts, two permitted
   publishers, and a supervisor. Use current timestamp and nonce headers
   on writes. Each cycle has four pending applications with completed CVs,
   GPA 85, Python, and one major each from Novel Intelligence, ذكاء تجريبي,
   AI and الذكاء الاصطناعي. Use three two-seat positions requiring AI,
   Novel Intelligence and ذكاء تجريبي respectively. Mark vectors complete
   for the same model with skills and academic [1,0] and practical [0,1].
   Assess both. The synthetic labels test mechanics only.
3. Use the following sequence. Compare ordered database output of every
   column in the first run and its four result rows before and after each
   recovery. Keep comparisons local. Only aggregate outcomes are reported.

| Action | Expected | Redacted observation | Result |
| --- | --- | --- | --- |
| Initial assessment | Unlisted labels remain visible even when identical | Each cycle had 10 unresolved and 2 eligible pairs out of 12 | Pass |
| Accept the English synthetic major for the AI position, then revoke | Narrow position scope | Only one pair changed, 9 unresolved versus 10 in the other cycle. Revocation restored 10 | Pass |
| Approve one unfamiliar degree locally | Leave the second applicant and other positions open | One local approval, 9 unresolved in that cycle. No registry or seat change | Pass |
| Try ML as an AI alias and a supervisor catalog read | Reject collision and unauthorized read | 409 alias_collision and 403 | Pass |
| Propose the two synthetic spellings from an open case using English keyboard controls | Save a proposal without approving it | Pending change, active revision still test-v1 | Pass |
| Try self-publication, a nonpublisher and a different source cycle | Deny each | 403 second_reviewer, 403 publication_forbidden and 409 review_stale | Pass |
| Decline one pair and preview, then change another local decision | Include exclusions and reject stale confirmation | 8 affected applications, 1 lifted exclusion, 10 source-cycle changes. Stale publish returned 409 | Pass |
| Second reviewer previews and publishes in Arabic using Enter | Resolve both directions in both cycles | 24/24 eligible, including both new labels against AI and both approved declarations against both new requirements. First revision `a002e65f7159bb2f074c29040c53ef61` | Pass |
| Generate, queue another run and retire the English alias before worker pickup | Reject stale work and reopen impacted pairs | 6 unresolved per cycle. Two repetitions produced two failed stale runs with assessment_pending and zero result rows. Competing proposal from the old base rejected | Pass |
| Restore the prior active terms, restore test-v1, import the bilingual catalog | New pins, no resurrected local decisions | 12, 2, then 12 eligible per cycle. Seed recovery reopened all 10 unresolved per cycle. Both services agreed at each comparison | Pass |
| Repeat retirement, restore, publish a skill alias, import and generate with score-aware preview | Reconcile scope and stored results | Skill alias absent from the evidence affected zero eligibility or score outcomes. Import restored the saved concept set. Generation succeeded | Pass |
| Hold a checked lock, freeze publishers and pause generation on a second instance on 8516 | Block publication and runs | Preview denied 403 and generation paused 409. Restored authorized instance retired and restored the alias. Generation required a fresh lock check. Removed stale lock with 204 | Pass |
| Chromium English 1400×940 and Arabic RTL 390×940 | Keyboard operation, loading, retry, usable custom selector and export | Held and aborted one catalog request per locale. Retry downloaded five concepts. Cross-language search appended the localized label beside an unchanged custom C++ entry. No page or editor overflow | Pass |
| Reconcile MySQL and compare historical bytes | No admission, capacity, duplicate or history changes | 26 completed assessments, 312 pairs, 11 publications, 3 completed runs and 12 results. No overfilled seats, duplicate assignments, remaining locks or changed historical bytes. All 8 admissions stayed pending. Both cycles finished at `1e6635c44656de51bf8f79cf903acdf1` | Pass |

## Verification notes

The first concurrency harness sent a second lock notification after the
parent closed its socket. The test now signals once and verifies the actual
wait in MySQL. The position-edit fixture now waits for embedding readiness.
A mid-edit test process had the old HTTP fake when preview gained its own
endpoint. Fresh runs passed. The position editor now stays mounted as the
catalog loads. Two UI tests hit their time limits during concurrent CPU-heavy
checks. The final suite passed with the original time limits after the build.
The build retains the large-chunk warning. No phase check was waived.

## Limits and handoff

The requester owns development approval. Real glossary approval, independent
HR evaluation, shared staging and large-cycle performance remain open.
A full revision deliberately rechecks all active reviewed cycles, including
unchanged pairs. This can reopen decisions, invalidate locks and increase
review workload. A blocked or failed current assessment must be repaired
before publishing. Protect and back up the database and original seed.
Only named publishers should receive the global permission. Free-text
labels and reasons need human privacy review.

**GO for isolated development.** All Phase 7 development criteria passed.
After merge or explicit base approval, Phase 8 may evaluate the release
candidate with authorized reference labels and a pinned model. No subsequent
phase, pilot or production rollout is included.
