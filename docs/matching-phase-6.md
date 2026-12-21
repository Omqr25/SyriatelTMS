# Phase 6 · Semantic suggestions for HR

**Development scope.** On `codex/matching-phase-6-suggestions`, implementation
`f8f1ac1fc2270ae30bf0b722d71c77ab35b041fd` was tested against
`main` at `c2d1843fd822ace4d0ab8c69b268a4ad89b5719f`. This was the merge of
[Phase 5](matching-phase-5.md) in [#247](https://github.com/Omqr25/SyriatelTMS/pull/247).
Verified merged predecessors #221, #228, #229, #236 and #239 and their
development handoffs. No subsequent changes on main at verification. The
Phase 5 baseline reproduced 610 Python passes plus four subtests.
The PR records the final documentation revision and changed file list.

## Behavior and boundaries

- [FastAPI retrieval](../matching-service/app/services/suggestions.py) uses
  the running local BAAI/bge-m3 encoder. The new private
  `POST /api/v1/allocations/suggestions` takes only `registry_version`,
  `domain` (major or skill) and up to 32 terms. Only approved, same-domain
  concepts from `test-v1` compete. Rank by the better cosine across the two
  normalized labels and break ties by concept ID. Return up to three per
  unfamiliar term. No scores, thresholds or decisions are returned.
- The allocation router retains API-key, shadow and test-environment guards.
  The embedder exposes the resolved checkpoint revision. Startup creates a
  process-local cache of up to 2,048 vectors. Model revision, preprocessing
  (`qualification-v1`) and registry version partition the cache. Domain,
  detected language and normalized term distinguish entries. One call embeds
  all misses in a lookup. A busy or unavailable encoder, missing checkpoint
  revision or invalid vectors yield an unavailable response. Restarting
  discards all entries. No disk cache of applicant terms is created.
- [Laravel](../backend/app/Services/Matching/MatchingSuggestions.php)
  advertises `suggestions_enabled` on the existing review detail. The new
  `GET …/matching/reviews/{case}/suggestions` reuses current assessment,
  cycle, HR and lifecycle checks. Only open major and keyword cases on
  unresolved pairs qualify. The server selects the current requirement
  and scrubbed declaration (major with field fallback, or technical skills).
  No applicant ID, identity fields, city field, CV text, history, reason,
  vectors or user-supplied search query enters the lookup. The encoder
  skips known aliases, unknown markers, known city names, negations,
  long prose and terms outside the restricted character set.
- The client allows one attempt with a one-second connect and four-second
  total timeout. The service validates the domain, pins, indices, group sizes
  and bilingual labels. It returns source terms, concept IDs and revisions,
  case version and fingerprint with private, no-store caching. A successful
  read writes a `matching_suggestions` view audit event without term text.
  Unavailable retrieval returns 409 `suggestions_unavailable`. Disabled
  Laravel lookup returns 404 `matching_disabled`.
- The [review dialog](../frontend/main/src/roles/hr/components/matching/MatchingReviewDialog.jsx)
  uses a separate cancelable request. It checks the case version, fingerprint
  and registry, labels the list unverified, and offers retry and reversible
  **None apply** in English and Arabic. Dismissal lasts for this dialog.
  Approval and decline still require a reason and confirmation. No change
  to policy `shadow-v2`, registry entries, decision records, solver, scoring,
  locks, admission, extraction, seat limits or generation. No migration.

## Reproduce verification

Use a clean checkout with the Python dev dependencies, locked Composer
dependencies and qpdf. Set `QPDF_BINARY` to the installed path if necessary.
Keep staging credentials and flags out of the test shells.

~~~sh
(cd matching-service && python -m pytest -q && python -m tests.unit.test_golden_eval)
(cd backend && export APP_KEY="base64:$(openssl rand -base64 32)" DB_CONNECTION=sqlite DB_DATABASE=:memory: && php vendor/bin/phpunit --filter Matching --display-skipped)
(cd frontend/main && npm ci && npm test -- Matching && npm run build)
git diff --check origin/main HEAD
~~~

Use the [isolated MySQL instructions and commands](matching-phase-3.md#reproduce-checks)
for the five independent database checks below. Use the Phase 5 migration
last and `--force` on noninteractive migrations. For the real smoke test,
cache the public checkpoint at the revision below before running
`HF_HUB_OFFLINE=1 python -m tests.unit.test_suggestions` in matching-service.

| Check and evidence | Expected | Observed | Result |
| --- | --- | --- | --- |
| P · Full Python suite, including [HTTP contracts](../matching-service/tests/integration/test_contracts.py) | Assessment, solve and check-lock pass | 614 passed plus 4 subtests | Pass |
| P · [Suggestions](../matching-service/tests/unit/test_suggestions.py) with injected vectors | Unrelated high similarity and equivalent low similarity cannot decide, ties stable | Botany ranked AI first, AI studies ranked AI last. Additional opposite-vector check with Artificial Intelligence (AI) kept both unfamiliar terms open and 3 approved spellings eligible. Approved and declined solve and lock outcomes matched with lookup off, on and unavailable. | Pass |
| P · Repeated terms, Arabic, duplicates, distinct domains and revision changes | Batch unique texts, reuse only compatible vectors | One initial batch of 8 and no repeat call. Skill lookup added 5. Model, preprocessing and registry changes discarded 13, 8 and 8 entries respectively. 5 calls and 29 invalidated entries in total. | Pass |
| P · Empty lookup, malformed vectors, busy model, injected timeout and outage | No false evidence, safe retry | Known and missing terms returned no groups. Invalid vectors and failed calls left no reusable results. Concurrent request failed promptly. Invalid pins and extra identity fields rejected. | Pass |
| P · [24 CVs × 6 positions](../matching-service/tests/unit/test_reviewed_golden.py) | Retain Phase 5 distribution | 20 eligible, 82 need review, 42 ineligible across 144 pairs. Zero newly excluded. | Pass |
| P · Offline golden | Preserve baseline metrics | Top 1 and top 3 both 19/19, MRR 1, placements 18/18, coverage 18/19, unassigned 5/5 | Pass |
| L · [Matching on SQLite](../backend/tests/Feature/MatchingSuggestionsTest.php) | All portable cases pass | 58 passed, 906 assertions. Two MySQL-only cases ran below. | Pass |
| L · MySQL matching features | Same behavior with MySQL | 54 passed, 818 assertions | Pass |
| L · MySQL review race | Single decision per version | 1 passed, 12 assertions | Pass |
| L · MySQL attendance race | Single notification and outbox entry | 1 passed, 12 assertions | Pass |
| L · MySQL audit | Preserve audit controls | 2 passed, 36 assertions | Pass |
| L · Migrate, reverse one step, migrate again | Schema restored | All three succeeded on a disposable database | Pass |
| F · Clean install and [matching tests](../frontend/main/src/roles/hr/pages/MatchingPlacementsPage.test.jsx) | Both locales, dismissal, stale, outage, empty and retry states work | 330 packages installed and 27 tests passed | Pass |
| F · Production build | Successful bundle | Vite succeeded with a chunk above 500 kB | Pass |
| Hygiene | No whitespace or new PHP style errors | Diff check and Pint on the new service and test passed | Pass |

Python HTTP tests used injected encoders, the offline golden used the
concept encoder, Laravel tests simulated HTTP and queue work, and Vitest
mocked API clients. Connected observations follow separately.

## Real model and connected verification

The disposable stack ran directly on Debian 13, without container images.
Versions were MySQL Community 8.4.13, PHP 8.5.14, Laravel 13.47.0, qpdf
12.2.0, Python 3.12.14, FastAPI 0.168.3, Uvicorn 0.58.0, OR-Tools
9.15.6755, PyTorch 2.8.0+cpu, sentence-transformers 6.3.0, transformers
5.27.1, Node 24.22.3, Vite 6.4.5, Playwright 1.62.0 and Chromium
156.0.8078.79. The offline model was `BAAI/bge-m3` revision
`5617a9f61b028005a4858fdac845db406aefb181`. The downloaded weights matched
the published checksum. Only the suggestions used real inference.
Allocation used precomputed synthetic vectors. No external inference.

1. Follow the [Phase 5 connected process commands](matching-phase-5.md#e--connected-verification-log)
   with fresh local secrets, `APP_ENV=local`, `ELIGIBILITY_SHADOW_ENABLED=true`,
   six listed recruiting cycles, `MATCHING_REVIEW_ONLY=false`, and
   `MATCHING_SUGGESTIONS_ENABLED=true` on both services. Set
   `EMBEDDING_MODEL=BAAI/bge-m3`, `HF_HUB_OFFLINE=1` and one CPU thread
   for the model. Use FastAPI port 8514, Laravel 8515, Vite 5182 and
   `php artisan queue:work matching --queue=matching --sleep=1`.
   Use a second Laravel instance with suggestions off. For outage tests
   point a third instance at FastAPI with no loaded model.
2. Create one active HR account and a supervisor. Sign in via the login
   API. Use fresh timestamps and nonces for writes. Give each cycle one
   pending application with a completed CV, GPA 85, Python scripting,
   Intelligent Systems Engineering and an Artificial Intelligence
   education summary. Use هندسة الأنظمة الذكية in cycle two. Create
   one-seat Research requiring AI and unrestricted General. In cycle four
   replace the major requirement with mandatory Python. Mark all vectors
   complete with the BGE model name, skills and academic [1,0], practical
   [0,1]. Assess each cycle and let the worker drain.
3. Test the cases in the table. Approve cycles 1, 3, 4 and 5. Decline
   cycles 2 and 6. Submit identical decisions for the comparisons by using
   the same saved reviews. Generate twice per cycle for the first four,
   changing only suggestion availability. Compare complete result rows.
   Reopen all six through a disabled instance, restart with an empty cache
   and repeat. Finally disable the flag across the entire stack, restart
   FastAPI, Laravel and the worker, and generate once more for cycles 1–4.

| Check and input | Expected | Redacted observation | Result |
| --- | --- | --- | --- |
| Real smoke · English and Arabic engineering terms above | Three approved majors each | English ranked IT, AI, ML. Arabic ranked ML, AI, IT. AI was second in both. | Pass |
| Real smoke · Python scripting and برمجة بايثون | Only approved skills | Both ranked Python then JavaScript. Four terms across two domains and their repeats took two encoder calls and zero invalidations. | Pass |
| E · Initial assessment | Keep each review visible beside an eligible option | 6/6 had one actionable pair, one eligible pair and one affected applicant. Open cases blocked generation and lock attempts. | Pass |
| E · Permission and scope | Prevent access outside the current authorized review | Supervisor 403, wrong cycle 409, disabled lookup 404. No case changes from lookup. | Pass |
| E · English 1440×940 and Arabic RTL 390×940 | Keyboard operation and complete review during model loss | In both, Enter opened detail, delayed lookup showed loading, real unavailable service gave an error, retry restored three concepts. Expanded provenance, dismissed and restored, Escape closed. No horizontal overflow. Submitted approval in English and decline in Arabic during outage. Repeated after reopening. | Pass |
| E · Same saved decisions on and off | Identical decisions, assignments, evidence, scores and alternatives | All 8 paired comparisons across two rounds matched exactly. General scored 1 throughout. Research remained an alternative only after approval. | Pass |
| E · Try to lock Research after decline | Same exception safeguards | Both declined cases returned identical required-major warnings and confirmation tokens on and off. No lock saved. | Pass |
| E · Recovery | Keep history, review and deterministic generation active | Six cases reopened with history intact. After full shutdown of suggestions, all 4 repeat runs matched their enabled results. Both declined cases still required overrides. | Pass |
| E · Aggregate database reconciliation | Preserve admission, audit, seats and uniqueness | 20 completed runs, 20 ordinary results, 0 duplicate applicants per run, 0 overfilled seats, 0 locks, 6 pending admissions, 18 decision events and 14 suggestion view events | Pass |

The outage browser check routed only the suggestion request to the real
model-unavailable process and delayed one response to expose loading.
A cold skill lookup under CPU contention returned unavailable and succeeded
on retry. Generation throttling returned 429 during repeated checks. Retried
after the rate-limit window. Neither condition removed cases.

## Rollout, recovery and handoff

Use the [operator guide](../backend/docs/matching.md#optional-semantic-suggestions-for-hr)
only for isolated synthetic cycles. Leave the flag off by default. Disabling
the flag and restarting clears the cache without touching stored evidence,
the evaluator, strict blocking or review history. There is no backfill.

The test registry has only three approved majors and two approved skills.
Ordering can differ by language and unrelated terms can appear. These
checks establish isolation. Accuracy and HR comprehension still need evaluation.
The term filter deliberately skips some technical spellings, including
digits. Free-text controls cannot guarantee removal of arbitrary personal
details. Keep inputs synthetic. Shared staging, independent HR evaluation,
operational terminology approval and large-cycle performance remain open.
No pilot or production authorization. Phase 7 may proceed independently
from Phase 5 once a terminology approval owner is identified. No later
phase was implemented.

**GO for isolated development** — all Phase 6 development checks passed.
Suggestions changed no compared decision or placement and HR completed
reviews during model loss.
