# Phase 8 · Matching accuracy and calibration

**HOLD for release.** These are synthetic engineering checks. Independent HR
labels, an agreed coverage tolerance and language comparison, representative
samples and inference with the pinned checkpoint are still missing.

## Scope and pins

The branch `codex/matching-phase-8-evaluation` started on remote `main`
at `fc6d581` and was rebased onto `98942d051f40d11803d97550661f9eedc7bd9185`.
The only intervening merge, #252, changed announcement dates and their
tests. The tested implementation is `84376d310c89942a4537ee87e90cbbe30ab60306`.
The PR carries this report and aggregate evidence.

Verified the merges of Phases 0–4 (#221, #228, #229, #236, #239),
[enforcement](matching-phase-5.md) (#247), [optional suggestions](matching-phase-6.md)
(#249) and [reviewed terminology](matching-phase-7.md) (#251). Their
development checks permit this isolated evaluation. The Phase 6 real smoke
test covered suggestion retrieval. Phase 7 connected allocation used
precomputed vectors. Neither supplies Phase 8 real-model placement evidence.

Changes are confined to the [golden CLI](../matching-service/tests/unit/test_golden_eval.py),
[synthetic cards](../matching-service/tests/phase8/cohort.py),
[comparison](../matching-service/tests/phase8/evaluation.py),
[metrics](../matching-service/tests/phase8/metrics.py),
[archive and checkpoint guard](../matching-service/tests/phase8/runner.py),
[tests](../matching-service/tests/unit/test_phase8.py) and this evidence.
No production behavior, registry contents, API, migration, flag, applicant
state or user-facing string changed. Existing English and Arabic views were
exercised. No new translations were needed.

- Keep Laravel's [hybrid-v1](../backend/app/Models/AllocationRun.php)
  weights at 35/15/20/20/10 percent for semantic skills, academic, practical,
  required lexical and preferred lexical. The threshold is inclusive at 0.45.
  Use `shadow-v2` and the digest-checked `test-v1` seed for reviewed comparisons.
  The seed is for development only.
- The intended encoder is `BAAI/bge-m3` at
  `5617a9f61b028005a4858fdac845db406aefb181`. The golden CLI requests that
  exact revision and checks the loaded revision. Actual archived measurements
  used the deterministic eight-dimensional concept encoder. It uses vocabulary
  from the original fixtures. Suggestions were off. No external inference.
- The [configuration](matching-phase-8/configuration.json) records group IDs,
  source and fixture digests, scoring, policy, extraction and encoder settings.
  [Development](matching-phase-8/development.json) and
  [holdout](matching-phase-8/holdout.json) contain only aggregate results.
  Each rate is an array of hits or errors, denominator, lower and upper
  Wilson 95% limits as proportions. A zero denominator has null limits.
  `rules_per_applicant` is a count and denominator, not a probability.
  Repeated templates, correlated pairs and finite seats make these intervals
  descriptive. They cannot establish population bounds.

## What the runners measure

The original 24 × 6 test opens the PDF/DOCX bytes, scrubs text and runs
heading extraction in-process. Below 80 non-whitespace characters it passes
an empty parsed CV along with the supplied JSON metadata. It builds vectors
from declared and extracted skills, academic fields and education, experience,
projects and additional information. Positions supply required and preferred
skills, target majors, academic level, title, responsibilities (description
fallback) and experience level. Constraints and seats come from JSON.
It runs legacy eligibility and CP-SAT. The top-three hit uses the acceptable
top-one set within the first three qualifying ranks. The separate expected
top-three list is retained for diagnostics. Selecting a model changes the
vectors. It does not activate the reviewed workflow or the ingestion guard.

Phase 8 generates 100 synthetic profiles across 20 positions. Ten project
families have ten profiles each. Assign whole families to development
(24 English, 18 Arabic, 18 bilingual) or holdout (16, 12, 12). No family
crosses the split. Both splits use the same positions and compete separately
for 32 seats across four controlled cities. The 48 text PDFs, five raster
scans and 47 DOCX documents cover all three language groups. Templates
include sparse evidence, aliases, misspellings, an unfamiliar abbreviation,
missing skills and GPA, the exact GPA minimum and a confirmed failure.

The cards define six reference fields, admissible pairs, expected open
rules, scripted per-position resolutions and acceptable placements before
the matcher runs. An empty acceptable set means a valid non-placement.
Synthetic approval of a missing field represents a later evidence check
in the scenario only. No case updates the dictionary. The runner compares two inputs for each profile.

1. Embed the reference fields directly to isolate ranking and eligibility.
2. Send generated files to the service ingestion handler with local
   extraction only. This includes the conversion subprocess, scrubbing,
   OCR gate, heading fallback and faceted embeddings. Count exact matches
   for present fields, including lost fields on scans. Measure spurious
   extractions separately on absent fields of completed records.
   Only completed CVs enter assessment and allocation.

Compare legacy eligibility and solve, an aliases-only provisional ranking
and the actual reviewed solve with scripted decisions. Open cases receive
no final placement in the preview. Only automatic passes enter that ranking.
An unexpected open rule aborts the scripted solve. Check each assignment
against its eligibility mask, threshold, seat limit and one-result invariant.
There are no locks or deferrals in the experiment.

- False hard exclusions use reference pass-or-review pairs at risk.
  The terminology-only subset has no separate confirmed failure.
  False approvals use reference fail-or-review pairs. Review recall uses
  expected actionable pairs and rules. Measure workload before decisions,
  over all assessed applicants and pairs including those eligible elsewhere.
- Top-one and top-three use completed profiles with an acceptable option,
  including misses with no qualifying scores. The structured control includes
  every reference-placeable profile. Capacity does not affect ranking.
  Coverage counts assignments among all reference-placeable profiles,
  including OCR and failed ingestion in the denominator. Acceptable
  placements use two denominators, all assigned and all reference-placeable.
  Correct non-placement uses all profiles with no acceptable option.
  Capacity, threshold, eligibility, OCR and failure counts are separate.
- Suggestion recall uses labeled unfamiliar major queries with an expected
  concept. The pinned encoder calls the Phase 6 index. Empty retrieval is
  a miss. With only three approved majors, top-three recall has limited
  discriminatory value. Acceptance is a separate human observation.
  Optional `--observations /private/timings.json` accepts a JSON array with
  one row per timed actionable rule on the parsed path, e.g.
  `{"language":"ar","seconds":42,"accepted":false}`. Use `en`, `ar` or
  `bilingual`. Omit `accepted` unless a list was actually shown. Omit
  identifiers and free text. Report median active seconds per timed rule
  and summed hours for those observations. No observed times or acceptance
  decisions were supplied. No estimates were substituted.

## Reproduction

Use a fresh checkout, project Python dependencies with the dev extra,
Composer lockfile and qpdf. Keep remote extraction unset. Run in separate
shells from the repository root, using private, new output directories.

~~~sh
cd matching-service
python -m pytest -q
python -m tests.unit.test_golden_eval
python -m tests.unit.test_golden_eval --model BAAI/bge-m3
python -m tests.unit.test_golden_eval --phase8 development --threshold 0.50 --archive ../sensitivity
python -m tests.unit.test_golden_eval --phase8 development --archive ../candidate
# Only after selecting and freezing the candidate
python -m tests.unit.test_golden_eval --phase8 holdout --archive ../candidate
~~~

For an authorized BGE comparison, cache the exact public checkpoint,
set `HF_HUB_OFFLINE=1` and add `--model BAAI/bge-m3` to the development
command with its own archive. Do not treat another run on these exposed
groups as a new release claim. A holdout run requires the matching
development configuration and reserves its file exclusively before scoring.
This protects one archive from accidental reuse. A custodian must control
access to real labels and prevent reuse across archives.

~~~sh
(cd backend && export APP_KEY="base64:$(openssl rand -base64 32)" DB_CONNECTION=sqlite DB_DATABASE=:memory: && php vendor/bin/phpunit --filter Matching --display-skipped)
(cd frontend/main && npm ci && npm test -- Matching && npm run build)
git diff --check origin/main HEAD
~~~

For MySQL use [the isolated database commands](matching-phase-3.md#reproduce-checks),
a distinct guarded local test database for each row and the Phase 7
migration last. Run both review races together. Use `--force` when needed
on these disposable databases only.

## Results and release decision

Development kept the default threshold. With the same weights, a development
sensitivity check at 0.50 returned 34/48 top-one, 34/48 top-three, 25/25
acceptable assignments and 25/51 coverage on documents. Restoring 0.45
preserved top-one, raised top-three to 36/48 and coverage to 27/51.
Both found 241/342 present fields. No weights or aliases were fitted.
The held-out groups were evaluated once at 0.45. No later tuning.

| Split and input | Method | Top-one | Top-three | Coverage | Acceptable among assigned | Correct non-placement |
| --- | --- | --- | --- | --- | --- | --- |
| Development, structured | Legacy | 30/51 | 33/51 | 26/51 | 26/26 | 9/9 |
| Development, structured | Aliases preview | 36/51 | 39/51 | — | — | — |
| Development, structured | Reviewed | 46/51 | 49/51 | 30/51 | 30/30 | 9/9 |
| Development, documents | Legacy | 22/48 | 24/48 | 21/51 | 20/21 | 9/9 |
| Development, documents | Aliases preview | 26/48 | 28/48 | — | — | — |
| Development, documents | Reviewed | 34/48 | 36/48 | 27/51 | 27/27 | 9/9 |
| Holdout, structured | Legacy | 22/35 | 23/35 | 22/35 | 22/22 | 5/5 |
| Holdout, structured | Aliases preview | 26/35 | 27/35 | — | — | — |
| Holdout, structured | Reviewed | 32/35 | 33/35 | 28/35 | 28/28 | 5/5 |
| Holdout, documents | Legacy | 18/33 | 18/33 | 17/35 | 17/17 | 5/5 |
| Holdout, documents | Aliases preview | 20/33 | 20/33 | — | — | — |
| Holdout, documents | Reviewed | 23/33 | 23/33 | 20/35 | 20/20 | 5/5 |

All eight solves in the two frozen archives were OPTIMAL. The reviewed
document path missed 24 development opportunities (10 capacity, 11 below
threshold, 3 OCR) and 15 holdout opportunities (3 capacity, 10 below
threshold, 2 OCR). No eligible reference opportunity was lost to a confirmed
mandatory failure on this path. Some capacity was unused because seats
are city- and role-specific.

### Holdout by language

| Language | Exact present fields | Completed | Reviewed top-one / top-three | Acceptable among assigned | Acceptable among placeable | Correct non-placement |
| --- | --- | --- | --- | --- | --- | --- |
| English | 81/96 | 15/16 | 14/14 · 14/14 | 13/13 | 13/15 | 1/1 |
| Arabic | 36/66 | 12/12 | 3/9 · 3/9 | 3/3 | 3/9 | 3/3 |
| Bilingual | 41/66 | 11/12 | 6/10 · 6/10 | 4/4 | 4/11 | 1/1 |
| Overall | 158/228 | 38/40 | 23/33 · 23/33 | 20/20 | 20/35 | 5/5 |

A completed extraction can have poor field recovery. On development, visual
inspection of an Arabic text PDF confirmed legible headings and content,
but none of the six headings survived as literal matches in scrubbed
Markdown and the fallback returned zero populated fields. The English
and bilingual control PDFs returned four and two populated fields.
To repeat, use the first non-scan PDF in each language from
`cards("development")`, render it locally, then call `ingest` with
`OfflineEncoder()` and compare the six fields with `card.truth`.
Investigate text order, heading recovery and mixed scripts separately.
The parser, templates, vocabulary and scores all affect these results.
The cause of a population language gap cannot be inferred here.

| Document holdout | Applicants needing review | Open pairs | Rules / assessed applicant | Expected rules found | False exclusions | False approvals |
| --- | --- | --- | --- | --- | --- | --- |
| English | 14/15 | 22/300 | 22/15 | 22/22 | 0/70 | 0/252 |
| Arabic | 3/12 | 11/240 | 11/12 | 11/11 | 0/45 | 0/206 |
| Bilingual | 5/11 | 5/220 | 5/11 | 5/5 | 0/55 | 0/170 |
| Overall | 22/38 | 38/760 | 38/38 | 38/38 | 0/170 | 0/628 |

The high review fraction reflects deliberately difficult cases. The
10–15% staffing estimate is not a target. All actionable cases stayed
visible. The 760 pairs come from just 38 assessed profiles across four project
families. Counting pairs as independent people would overstate sample size.

### Acceptance checks

| Criterion | Holdout evidence | Decision |
| --- | --- | --- |
| Zero terminology-only silent exclusions | Legacy 40/170 on documents, reviewed policy 0/170. Structured 42/180 to 0/180. | Pass on fixtures |
| Zero unauthorized hard-rule violations | 0/20 assigned on documents and 0/28 on structured inputs. All 38 expected document reviews found. | Pass on fixtures |
| Complete approved alias regression | All 68 ordered label combinations across five approved concepts passed eligibility and lock checks. | Pass for test-v1 |
| Proposed top-one ≥85% | 23/33, 69.7% (95% interval 52.7–82.6%) | Miss |
| Proposed top-three ≥95% | 23/33, 69.7% (52.7–82.6%) | Miss |
| Proposed acceptable among assigned ≥85% | 20/20, 100% (83.9–100%). Only three assigned Arabic profiles. | Point target met, limited evidence |
| No material coverage loss | Documents 17/35 legacy to 20/35 reviewed, 57.1% (40.9–72.0%). Structured reviewed 28/35. HR tolerance missing. | Unverified |
| Comparable English–Arabic gap ≤5 points | Crude document top-one and top-three gaps were both 66.7 points (14/14 vs 3/9). Different case mixes and small denominators. | Unverified and concerning |
| Pre-agreed policy, representative adjudicated labels and manual field verification | Scripted references and limited engineering inspection only. No independent HR panel or approved comparison. | Blocked |
| Human time and suggestion acceptance | Zero timed observations and zero observed responses. No median, total hours or acceptance estimate. | Blocked |
| Real model and suggestion recall | Public checkpoint download returned HTTP 403, including retry. Environment rejected a network grant. Offline cache missed. No measured real-model queries. | Blocked |

## Verification log

All tests ran on isolated Debian 13 processes, without container images.
Python 3.12.14, pytest 9.2.0, FastAPI 0.168.3, Uvicorn 0.58.0, Pydantic
2.14.4, PyMuPDF and PyMuPDF4LLM 2.3, python-docx 1.2.0, NumPy 2.5.5,
OR-Tools 9.15.6755, PyTorch 2.8.0+cpu, sentence-transformers 6.3.0 and
transformers 5.27.1. PHP 8.5.14, Laravel 13.47.0, PHPUnit 12.5.49, qpdf
12.2.0 and MySQL 8.4.4. Node 24.22.1, npm 11.9.0, Vite 6.4.5,
Vitest 4.1.12, Playwright 1.62.0 and Chromium 156.0.8078.79.

| Check and input | Expected | Observed | Result |
| --- | --- | --- | --- |
| P · Full pytest including seven [Phase 8 tests](../matching-service/tests/unit/test_phase8.py) | Correct splits, metrics, review isolation, ingestion, solver, redaction and archive guards | 624 tests and four subtests passed. The holdout guard test uses a stub. CI scores development samples only. | Pass |
| P · [Original 24 CVs × six roles](../matching-service/tests/unit/test_reviewed_golden.py) | Retain eligibility totals and offline benchmark | 20 eligible, 82 review, 42 ineligible. Top-one and top-three 19/19, MRR 1, placements 18/18, coverage 18/19, expected non-placement reasons 5/5 | Pass |
| P · BGE golden and BGE Phase 8 development commands | Load exact checkpoint locally | Network and cache failures above. No substitution or BGE holdout. | Blocked |
| L · SQLite matching | Portable checks pass | 61 passed, 961 assertions. Three MySQL-only checks ran separately. | Pass |
| L · MySQL matching features excluding races | Preserve behavior | 57 passed, 873 assertions | Pass |
| L · MySQL review and publication races | One writer per version | Two passed, 25 assertions | Pass |
| L · MySQL attendance race and independent audit filter | Preserve notification and audit integrity | One passed with 12 assertions and two passed with 36 assertions | Pass |
| L · Fresh migration, reverse latest, reapply | Restore Phase 7 schema | All commands succeeded | Pass |
| F · Clean install and Matching tests | Existing UI behavior preserved | 330 packages installed, 31 tests passed | Pass |
| F · Production build | Same-origin build succeeds | Vite succeeded with the existing warning for chunks over 500 kB. A separate attempt with the local HTTP dev URL correctly failed the production HTTPS check. | Pass |
| Hygiene | No whitespace or new module lint errors | Git diff check and Ruff check on tests/phase8 and test_phase8.py passed | Pass |

Python contract tests use injected encoders. Laravel features use HTTP
and queue fakes. Vitest mocks clients. MySQL concurrency uses real
transactions. The connected checks below used real HTTP, JWT login,
database queue, document conversion, embedding builders, solver and UI.

### Connected checks and shared cases

Use the [Phase 5 process commands](matching-phase-5.md#e--connected-verification-log)
on loopback ports 8512, 8515 and 5182. Use fresh local secrets, local
MySQL and `APP_ENV=local`, `ELIGIBILITY_SHADOW_ENABLED=true`,
`MATCHING_REVIEW_PROGRAMS=1,2`, `MATCHING_REVIEW_ONLY=false`,
`MATCHING_SUGGESTIONS_ENABLED=false`, `EMBEDDING_MODEL=offline-concept-encoder`
and `HF_HUB_OFFLINE=1`. For **this isolated test only**, start Uvicorn
with the following launcher in matching-service in place of its model load.

~~~python
import uvicorn
from app import main
from tests.phase8.evaluation import OfflineEncoder

async def load(app, name):
    app.state.embedding_model = OfflineEncoder()
    app.state.embedding_model_version = name
    app.state.models_loaded = True

main._load_embedding_model_into_state = load
uvicorn.run(main.app, host="127.0.0.1", port=8512, access_log=False)
~~~

Seed two recruiting cycles with active synthetic HR and supervisor users
and five pending applications per cycle. Store the generated files for
development card indices 0, 1, 4, 7 and 8 on Laravel's private disk. Set
their majors to AI, Intelligent Systems Engineering, الذكاء الاصطناعي,
Invented Degree and AI, GPA 85 except 65 on the invented degree, and
SQL, Pandas and Python skills. Give each cycle one Research and one
General position with one seat each, those skills, Data analysis
responsibilities, Computer Science target and minimum GPA 70. Require
AI only for Research. Dispatch ingestion and position indexing and drain
the matching worker. Use fresh timestamp and nonce headers for API calls.
Assess both cycles, drain, then follow the table. Repeat the browser
sequence after reopening the reviews. Reconcile results by run and seat.

| Case and action | Expected | Observed and related checks | Result |
| --- | --- | --- | --- |
| A · Assess approved Arabic and English equivalents | No major warning | Both reached eligibility. [Contract tests](../matching-service/tests/integration/test_contracts.py) checked all label directions and locks. | Pass |
| B · Assess unfamiliar engineering degree | Review Research independently | Both cycles showed 1 open pair, 5 eligible and 2 ineligible out of 8. | Pass |
| C · Negative controls in contracts | No incidental equivalence | JavaScript/Java, C++/C, negation, prose and ML/AI stayed distinct. | Pass |
| D · Invented degree and GPA 65 | GPA wins | Both cycles excluded both pairs for this profile. Contracts covered inclusive, missing and negative evidence. | Pass |
| E · Scoring-only target, cumulative keywords | No invented hard rule | General stayed available. Contracts checked alternatives, deduplication and partial proof. | Pass |
| F · Attempt generation with open case, approve in English and decline in Arabic, then generate | Block first, enforce decisions without reserving seats | Buttons disabled and both direct requests returned 409. Decisions survived reload. Four completed OPTIMAL runs across two rounds. No declined Research placement. | Pass |
| G · Attempt supervisor read, check stored rows and rerun guards | Deny access, preserve seats and admission | 403 in both cycles. Eight ordinary assignments, four capacity misses and four ineligible results. No duplicates, locks or overfills. All ten admissions pending. Suites also covered stale writes, missing embeddings, pending CVs and 13 distinct seats. | Pass |
| H · Disable suggestions and abort one review search per locale | Retain review and distinguish failure | English 1400×940 and Arabic RTL 390×940 showed loading, failure and retry. Enter opened evidence, Escape closed it. Localized reason and confirmation worked. No page overflow. Invalid pins failed in contracts. | Pass |
| E · Ingestion and scope | Skip scans, reconcile eligible pairs | 8 completed documents, 2 OCR, 4 indexed positions. No shared staging or real-model validation. | Pass locally |

The first browser script selected multiple text areas and then assumed
resolved cases disappeared. It was corrected to target the localized
decision field and assert persisted approved/declined status. The
successful round was repeated after the announcement merge.

## Recovery and handoff

No runtime configuration was deployed. The 0.50 test was confined to a
separate development archive. Restoring 0.45 and rechecking the reviewed
path exercised recovery without changing eligibility, locks or history.
Preserve the previous versioned scoring configuration and reviewed gates.
Leave suggestions disabled in this candidate. Investigate Arabic PDF
extraction on development documents before changing models or thresholds.
Do not reduce the review queue to meet a staffing estimate.

Before a release claim, HR must approve terminology, acceptable coverage,
comparison strata and decision policy. Obtain authorized representative
profiles, two independent sets of labels for admissibility, acceptable
positions, expected reviews and valid non-placement, plus manually checked
extraction fields. Resolve disagreements before scoring. Freeze grouped
splits, enlarge underpowered subgroups, measure reviewer time and verify
the pinned local model and suggestion feature separately. If suggestions
fail, explicitly scope a deterministic-only candidate and repeat the
required checks. Use fresh held-out groups for any new calibration claim.
The existing cards must never be treated as HR validation.

**HOLD.** Phase 8 remains open. The document rankings missed both proposed
targets and the independent evidence is unavailable. The roadmap permits
an independent early Phase 9 benchmark following Phase 5, but this is no
clearance to advance a release candidate or pilot. No later phase was
implemented.
