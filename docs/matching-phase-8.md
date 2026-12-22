# Phase 8 · Matching accuracy and calibration

**HOLD for release.** These are synthetic engineering checks. Independent HR
labels, an agreed coverage tolerance and language comparison, and representative
samples are still missing. See [Phase 8A](matching-phase-8/real-model/README.md)
for pinned BGE-M3 inference on the original 24 CVs and development only.
The results below describe the earlier offline experiment.
The [new holdout](#results-and-release-decision) reached 32/32 at
both ranks and 27/27 acceptable assignments. The [paired language
comparison](#paired-document-probes) missed the proposed limit by
4.38 percentage points.

## Scope and pins

The revised candidate on `codex/matching-phase-8-evaluation` is
`6591c2ab2b28edc1a60959ba7d816c2b4127f774`. It includes upstream `main`
at `150dc85f12466f85436314d3b81720fd8bd6576a`. The upstream changes since
the initial evaluation concerned HR program ordering, demo cleanup and
task validation. The [additional solver assertions](../matching-service/tests/integration/test_contracts.py)
at `04111fd357b76463f2bc69ffbe8b1a10105aecdc` leave the frozen sources
unchanged. The first candidate and results are preserved at
`b0cd705f7a78e0736702bfdc636db288fe5e4250`.

Verified the merges of Phases 0–4 (#221, #228, #229, #236, #239),
[enforcement](matching-phase-5.md) (#247), [optional suggestions](matching-phase-6.md)
(#249) and [reviewed terminology](matching-phase-7.md) (#251). Their
development checks permit this isolated evaluation. The Phase 6 real smoke
test covered suggestion retrieval. Phase 7 connected allocation used
precomputed vectors. Neither supplies Phase 8 real-model placement evidence.

The [golden CLI](../matching-service/tests/unit/test_golden_eval.py) now
uses [synthetic cards](../matching-service/tests/phase8/cohort.py),
[comparison](../matching-service/tests/phase8/evaluation.py),
[metrics](../matching-service/tests/phase8/metrics.py) and an
[archive and checkpoint guard](../matching-service/tests/phase8/runner.py).
The sole runtime change is [PDF conversion](../matching-service/app/services/parser.py).
No registry, API, migration, flags, scoring defaults, admissions or UI
strings changed. Existing English and Arabic views were exercised. No new
translations were needed.

- Keep Laravel's [hybrid-v1](../backend/app/Models/AllocationRun.php)
  weights at 35/15/20/20/10 percent for semantic skills, academic, practical,
  required lexical and preferred lexical. The threshold is inclusive at 0.45.
  Use `shadow-v2` and the digest-checked `test-v1` seed for reviewed comparisons.
  The seed is for development only.
- The intended encoder is `BAAI/bge-m3` at
  `5617a9f61b028005a4858fdac845db406aefb181`. The golden CLI requests that
  exact revision and checks the loaded revision. The original and v2 archives
  used the deterministic eight-dimensional concept encoder. It uses vocabulary
  from the original fixtures. Suggestions were off. No external inference.
- The [configuration](matching-phase-8/v2/configuration.json) records group IDs,
  source and fixture digests, scoring, policy, extraction and encoder settings.
  [Development](matching-phase-8/v2/development.json) and
  [holdout](matching-phase-8/v2/holdout.json) contain only aggregate results.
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
and the actual reviewed solve with scripted decisions. All three use
hybrid-v1 at 0.45 as fixed controls (`baseline`, `aliases_preview`,
`reviewed_default`). The `reviewed` stage uses the experiment's weights
and threshold. Both reviewed solves use identical decisions and seats. Open cases receive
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

## PDF recovery and paired comparison

Development inspection showed that the layout converter merged Arabic
sections, reversed words, inserted table markup and promoted values such
as languages or certifications to headings. Some fonts omitted contextual
letters from the PDF Unicode map. Counting a completed upload masked
missing fields.

On a single page with damaged text or generated headings, compare visible
tokens with the native text layer, accounting for split Arabic words.
Use native lines only for distinct known labels with one value each, in
reading order. Reject ambiguous geometry, invisible text, inconsistent
font data or unknown glyphs. Resolve a missing Arabic letter only from an
explicit Unicode name in the embedded font at its traced origin. The
lam-alef ligature can have two named glyphs at a single position. Keep the
original layout conversion on ambiguity or an unsupported glyph API.
OCR stays disabled, and validation, hashing, scrubbing, the short-text
gate and all review controls still apply. Multi-page, complex, unlabelled
and image-only documents remain outside this repair.

The [parser tests](../matching-service/tests/unit/test_parser.py) include
ambiguous headings, omitted text, columns and redaction. The
[Phase 8 tests](../matching-service/tests/unit/test_phase8.py) exercise
real PDF conversion, missing glyphs, Arabic ligatures, exact values in
three languages and control isolation. Direct inspection on development
found 174/174 field comparisons correct across 29 text PDFs, including
empty values. The equivalent Arabic probes also passed 174/174.

For an exploratory language comparison, render every profile in English
and Arabic with matching project, skills, evidence, document type, GPA,
location and application metadata. Use separate allocation pools and keep
both renderings in the original group. These translations are additional
probes on the same people. Never add them to the cohort denominator.
`paired_checks` retains aggregate extraction, eligibility and results per
rendering. `paired_documents` uses jointly rankable profiles for top-one
and top-three, all reference-placeable profiles for coverage and correct
placement, and valid non-placements for non-placement. It reports both
directions of disagreement and the absolute difference in percentage
points. HR has not reviewed the translations or approved this comparison.

## Reproduction

Use a fresh checkout, project Python dependencies with the dev extra,
Composer lockfile and qpdf. Keep remote extraction unset. Run in separate
shells from the repository root, using private, new output directories.

~~~sh
cd matching-service
python -m pytest -q
python -m tests.unit.test_golden_eval
python -m tests.unit.test_golden_eval --model BAAI/bge-m3
weights=0.25,0.15,0.30,0.20,0.10
python -m tests.unit.test_golden_eval --weights "$weights"
python -m tests.unit.test_golden_eval --phase8 development --weights "$weights" --archive ../candidate
# A custodian may run this once on a newly reserved group after selection
python -m tests.unit.test_golden_eval --phase8 holdout --weights "$weights" --archive ../candidate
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

The [first holdout](matching-phase-8/holdout.json) produced 23/33 for
both document ranking measures. Those four exposed families were retired.
The [original development](matching-phase-8/development.json) and
[configuration](matching-phase-8/configuration.json) remain available.
The earlier holdout was not rerun. The new comparison keeps the original 60
development cases. The new 40 profiles use four other project families,
different project narratives, role rotation and document formats. They
still share templates with development. Compare configurations within a
split. A change between holdout versions cannot be attributed to one fix.

On structured development data we tried transferring 0, 10, 15 or 20
percentage points from semantic skills to practical experience at
thresholds 0.45, 0.40 and 0.35. Default weights at 0.45 gave 46/51 top-one
and 49/51 top-three. At 0.35 they gave 47/51 and 51/51. All three weight
transfers reached 51/51 on both measures across the grid, with 30/51
coverage and 30/30 acceptable placements. We kept the smallest tested
transfer that reached both maxima and left the threshold unchanged.
No terminology, review queue or offline encoder changes were used.
The chosen **experimental** weights are 25/15/30/20/10 at 0.45. They have
no operational approval.

Compared with the first development run, exact recovery rose from
241/342 to 324/342 present fields, including Arabic from 48/105 to
99/105. Three scans account for all 18 remaining missing fields.
Zero of 18 absent fields were invented. With unchanged default weights,
the repaired document path moved from 34/48 to 43/48 top-one, 36/48
to 46/48 top-three and 27/51 to 29/51 coverage. The experiment reached
48/48 for both ranks at the same coverage. Its 22 unplaced opportunities
comprised 19 capacity losses and three scans. Paired development probes
reached 46/48 in English and 44/48 in Arabic for both ranks, a difference
of 4.17 points. The translated probes remove some tool mentions and use
different wording. Their accuracy can differ from the main cohort.

We froze the configuration and evaluated the fresh holdout once.
No holdout was used to update the registry, encoder or policy. Each
split returned OPTIMAL for all six primary solves and both reviewed
language probes.

| Split and input | Method | Top-one | Top-three | Coverage | Acceptable among assigned | Correct non-placement |
| --- | --- | --- | --- | --- | --- | --- |
| Development, structured | Legacy | 30/51 | 33/51 | 26/51 | 26/26 | 9/9 |
| Development, structured | Aliases preview | 36/51 | 39/51 | — | — | — |
| Development, structured | Reviewed default | 46/51 | 49/51 | 30/51 | 30/30 | 9/9 |
| Development, structured | Reviewed experiment | 51/51 | 51/51 | 30/51 | 30/30 | 9/9 |
| Development, documents | Legacy | 27/48 | 30/48 | 25/51 | 24/25 | 9/9 |
| Development, documents | Aliases preview | 33/48 | 36/48 | — | — | — |
| Development, documents | Reviewed default | 43/48 | 46/48 | 29/51 | 29/29 | 9/9 |
| Development, documents | Reviewed experiment | 48/48 | 48/48 | 29/51 | 29/29 | 9/9 |
| Holdout, structured | Legacy | 22/34 | 23/34 | 23/34 | 23/23 | 6/6 |
| Holdout, structured | Aliases preview | 23/34 | 24/34 | — | — | — |
| Holdout, structured | Reviewed default | 30/34 | 31/34 | 28/34 | 28/28 | 6/6 |
| Holdout, structured | Reviewed experiment | 34/34 | 34/34 | 29/34 | 29/29 | 6/6 |
| Holdout, documents | Legacy | 20/32 | 21/32 | 21/34 | 21/21 | 6/6 |
| Holdout, documents | Aliases preview | 21/32 | 22/32 | — | — | — |
| Holdout, documents | Reviewed default | 28/32 | 29/32 | 26/34 | 26/26 | 6/6 |
| Holdout, documents | Reviewed experiment | 32/32 | 32/32 | 27/34 | 27/27 | 6/6 |

### Holdout by language

| Language | Exact present fields | Completed | Top-one | Top-three | Acceptable among assigned | Acceptable among placeable | Correct non-placement |
| --- | --- | --- | --- | --- | --- | --- | --- |
| English | 90/96 | 15/16 | 13/13 | 13/13 | 13/13 | 13/14 | 2/2 |
| Arabic | 66/66 | 12/12 | 8/8 | 8/8 | 7/7 | 7/8 | 4/4 |
| Bilingual | 60/66 | 11/12 | 11/11 | 11/11 | 7/7 | 7/12 | 0/0 |
| Overall | 216/228 | 38/40 | 32/32 | 32/32 | 27/27 | 27/34 | 6/6 |

| Document holdout | Applicants needing review | Open pairs | Rules / assessed applicant | Expected rules found | False exclusions | False approvals |
| --- | --- | --- | --- | --- | --- | --- |
| English | 14/15 | 22/300 | 22/15 | 22/22 | 0/70 | 0/252 |
| Arabic | 3/12 | 11/240 | 11/12 | 11/11 | 0/45 | 0/206 |
| Bilingual | 6/11 | 6/220 | 6/11 | 6/6 | 0/55 | 0/171 |
| Overall | 23/38 | 39/760 | 39/38 | 39/39 | 0/170 | 0/629 |

### Paired document probes

| Measure | English | Arabic | English only | Arabic only | Absolute difference |
| --- | --- | --- | --- | --- | --- |
| Top-one | 31/32 | 28/32 | 3/32 | 0/32 | 9.38 pp |
| Top-three | 31/32 | 28/32 | 3/32 | 0/32 | 9.38 pp |
| Coverage | 27/34 | 24/34 | 3/34 | 0/34 | 8.82 pp |
| Acceptable among placeable | 27/34 | 24/34 | 3/34 | 0/34 | 8.82 pp |
| Correct non-placement | 6/6 | 6/6 | 0/6 | 0/6 | 0 pp |

The primary holdout recovered all 216 present fields on completed
documents and invented zero of 12 absent fields. Two scans cost 12 fields.
Of 34 reference-placeable people, five missed a seat because of capacity
and two needed OCR. None were lost to the score cutoff or hard exclusions.
All six valid non-placements remained unassigned. The zero denominator for
bilingual non-placement means there were no such cases. The review queue
included 23 of 38 assessed applicants. The 39 rules for 39 pairs were all
identified. This difficult mix cannot support staffing estimates. The
10–15% estimate is never a review cap.

The paired comparison exposes a problem hidden by perfect primary ranks.
Only 32 paired applicants could be ranked. Three succeeded only in English.
Both probes completed 38/40 and routed two scans to OCR. Arabic recovered
210/228 present fields versus 216/228 in English. Arabic had four
below-threshold cases, English one. Both had four capacity misses.
All placements in each probe were acceptable. The aggregate data cannot
attribute every ranking miss to extraction. Investigate these differences
on independent development data. Keep the exposed groups retired from
future release claims.

### Acceptance checks

| Criterion | Holdout evidence | Decision |
| --- | --- | --- |
| Zero terminology-only silent exclusions | Legacy 40/170 on documents, reviewed policy 0/170. Structured 42/180 to 0/180. | Pass on fixtures |
| Zero unauthorized hard-rule violations | 0/27 assigned on documents and 0/29 on structured inputs. All 39 expected document reviews found. | Pass on fixtures |
| Proposed top-one ≥85% | 32/32, 100% (Wilson 95% interval 89.3–100%). Reviewed default 28/32. | Point target met |
| Proposed top-three ≥95% | 32/32, 100% (89.3–100%). Reviewed default 29/32. | Point target met, limited evidence |
| Proposed acceptable among assigned ≥85% | 27/27, 100% (87.5–100%). | Point target met |
| No material coverage loss | Documents 21/34 legacy, 26/34 reviewed default and 27/34 experimental, 79.4% (63.2–89.7%). Structured experimental 29/34. HR tolerance missing. | Unverified |
| Comparable English–Arabic gap ≤5 points | In paired probes, both rank gaps were 9.38 points and coverage differed by 8.82 points. Small samples and no HR agreement. | Miss in exploratory comparison |
| Complete approved alias regression | All 68 ordered label combinations across five approved concepts passed eligibility, solve and lock checks. | Pass for test-v1 |
| Pre-agreed policy, representative adjudicated labels and manual field verification | Scripted references and limited engineering inspection only. No independent HR panel or approved comparison. | Blocked |
| Human time and suggestion acceptance | Zero timed observations and zero observed responses. No median, total hours or acceptance estimate. | Blocked |
| Real model and suggestion recall | The v2 run encountered HTTP 403. [Phase 8A](matching-phase-8/real-model/README.md) subsequently verified the pinned checkpoint and measured development retrieval. | Development only |
| Connected deployment evidence | Local synthetic stack with the offline encoder passed. Shared staging, real embeddings, operational terminology approval and large-cycle performance remain outstanding. | Limited to local development |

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
| P · Full pytest including fourteen [Phase 8 tests](../matching-service/tests/unit/test_phase8.py) | Correct splits, metrics, review isolation, ingestion, solver, redaction and archive guards | 637 tests and four subtests passed. The holdout guard test uses a stub. CI scores development samples only. | Pass |
| P · [Original 24 CVs × six roles](../matching-service/tests/unit/test_reviewed_golden.py) | Retain eligibility totals and offline benchmark | 20 eligible, 82 review, 42 ineligible. Top-one and top-three 19/19 with both weight sets, MRR 1, placements 18/18, coverage 18/19, expected non-placement reasons 5/5 | Pass |
| P · BGE golden and BGE Phase 8 development commands | Load exact checkpoint locally | Blocked at v2. See the [Phase 8A replay](matching-phase-8/real-model/README.md) for results. No BGE holdout. | Passed in Phase 8A |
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
development card indices 0, 1, 4, 7 and 8 on Laravel's private disk.
Use the paired Arabic version of index 1 in the Arabic cycle. Set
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
| E · Ingestion and scope | Skip scans, reconcile eligible pairs | 8 completed documents, 2 OCR, 4 indexed positions. The stored Arabic PDF matched all 6 reference fields after processing. No shared staging or real-model validation. | Pass locally |

During verification, reused databases contaminated two suites. Fresh
schemas and read access to the two MySQL lock tables resolved the setup
failures. A timing-sensitive explanation test timed out under CPU
contention and passed on rerun without loosening its limit. A cold browser
navigation exceeded the initial 7.2 s harness limit. Both rounds passed
with a 30 s navigation limit. After updating from main, the second round reopened
reviews, forced ingestion, verified the stored Arabic fields, reassessed
and repeated both browser flows. These runs used Laravel's unchanged
hybrid-v1 configuration. Experimental weights were tested in Python only.

## Recovery and handoff

No runtime configuration was deployed. Preserve hybrid-v1 at 0.45 and
all reviewed gates. The parallel default solve checks recovery from
experimental weights. Leave suggestions disabled in this candidate.
To undo the PDF change restore the previous parser, preserve historical
snapshots and identify any affected documents before authorized
re-ingestion and reassessment. Existing stored CVs do not change
automatically. Never reduce review workload by discarding unresolved cases.

Before a release claim, HR must approve terminology, acceptable coverage,
comparison strata and decision policy. Obtain authorized representative
profiles, two independent sets of labels for admissibility, acceptable
positions, expected reviews and valid non-placement, plus manually checked
extraction fields. Resolve disagreements before scoring. Freeze grouped
splits, enlarge underpowered subgroups, measure reviewer time and verify
the pinned model and suggestions on the representative sample. If suggestions
fail, explicitly scope a deterministic-only candidate and repeat the
required checks. Use fresh held-out groups for any new calibration claim.
The existing cards must never be treated as HR validation.

**HOLD.** Phase 8 remains open. The roadmap permits an independent early
Phase 9 benchmark following Phase 5. This evidence does not clear a
dependent phase, pilot or general rollout. No later phase was implemented.
