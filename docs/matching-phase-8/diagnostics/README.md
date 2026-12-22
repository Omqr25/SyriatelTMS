# Phase 8B · What the acceptance threshold and seat limits hide

**GO for independent evaluation only. Production remains on HOLD.**
Freeze [25/15/30/20/10 at 0.425](candidate.json) with consistent bilingual
position descriptions. The corrected probe ranks the acceptable role first
before filtering for every rankable document in all three pools. After
filtering it reaches 47/48 in the original mix but only 42/48 in each
paired language. With limited seats, eight applicants still switch status.

| Decision | Verdict | Rationale |
| --- | --- | --- |
| Phase 8B engineering | GO | Both complete development controls reproduced. All misses and switches traced. Regression checks passed. |
| Ranking quality | HOLD against the proposed targets | Both paired top-three rates are 87.5%, below 95%. Top-one and accepted placement accuracy clear 85%. |
| Cross-language consistency | HOLD for a parity claim | The aggregate gap is zero at the selected point. Competition reverses four last-seat decisions. |
| Independent Phase 8C evaluation | GO | The candidate is reproducible, preserves review and eligibility, and has no unresolved implementation defect blocking a blind comparison. |
| Operational validation | HOLD | No independent labels, observed reviewer time, suggestion acceptance, or HR approval of the coverage and language policy. |
| Production release | HOLD | Quality and operational evidence remain insufficient. No deployment or calibration change. |

## Scope and controls

PR [#254](https://github.com/Omqr25/SyriatelTMS/pull/254) was still at
[123c7a5](https://github.com/Omqr25/SyriatelTMS/commit/123c7a58aa926fa14a4aeda765a235a7f9053899)
when this work began. Graphify mapped the scorer and reviewed eligibility on
main at `2e9f4dd`. The evaluation lives on the PR branch. Direct inspection
confirmed no matching-service changes between the PR base `150dc85` and
main through `3bcde9e`. After the initial check at `df9f048`, main added
Railway worker changes and optional bearer authentication in Laravel.
Those changes were outside the tested PR branch. No upstream merge,
production edit or archive rewrite.

Only six synthetic development families entered the diagnosis. The original
24 CVs are a separate regression. No held-out scores were generated or used
for selection. The split guard tests use stubs. No external inference,
applicant files, live decisions or timing observations.

The [Phase 8A controls](../real-model/README.md) use local `BAAI/bge-m3`
revision `5617a9f61b028005a4858fdac845db406aefb181`. All 2,271,145,830
PyTorch weight bytes matched SHA-256
`b5e0ce3470abf5ef3831aa1bd5553b486803e83251590ab7ff35a117cf6aad38`.
Checked the other snapshot files against the revision manifest and verified
the loaded revision and 1,024 dimensions. Both runs used `shadow-v2`,
the digest-checked `test-v1` development registry, identical scripted
rule decisions, 20 positions and 32 seats, with no locks or minimum seats.

D is hybrid-v1 (35/15/20/20/10 percent). E is the archived experiment
(25/15/30/20/10). The component order is skills, academic, practical,
required lexical, preferred lexical. The controls use an inclusive 0.45.
All comparisons below concern reviewed outcomes. The replay also checks the
legacy and aliases-only stages wherever archived.

## Reproduced baseline

| Input | D top-1 and top-3 | E top-1 and top-3 | D → E placements / 51 | Below threshold | Capacity misses |
| --- | ---: | ---: | ---: | ---: | ---: |
| Mixed references | 48/51 | 49/51 | 29 → 30 | 3 → 2 | 19 → 19 |
| Mixed documents | 45/48 | 46/48 | 28 → 29 | 3 → 2 | 17 → 17 |
| Each paired reference | 45/51 | 45/51 | 29 → 29 | 6 → 6 | 16 → 16 |
| Each paired document | 42/48 | 42/48 | 27 → 27 | 6 → 6 | 15 → 15 |

All 60 applications stay in each pool. Nine have no acceptable role.
All nine remain unassigned in both controls. Three placeable scans need
OCR. They stay in coverage and leave the document ranking denominator.
The remaining 57 documents per pool reproduce all six fields including
blanks, completeness and vectors. Across 60, 324/342 present fields were
recovered and 0/18 absent fields were invented. The scans explain all 18
missing fields. The paired probes are translations of the same people.

## Every missed rank

D01–D60 denote generation order in the original development pool. Each
row below has a single acceptable role. Each cell gives the acceptable role’s score and eligible
rank before filtering. Every paired cell becomes an empty list at 0.45.
The [case ledger](cases.csv) gives signed distances, all eligible scores
in rank order, survivors, target components, rule evidence and both solves.
The same six people are rankable on both paths.

| Case and role | Mixed D → E | English D → E | Arabic D → E |
| --- | --- | --- | --- |
| D10 Damascus frontend | .42490 #1 → .43931 #1 | .35860 #2 → .37582 #1 | .34533 #2 → .36399 #1 |
| D20 Homs data | .47925 #1 → .48745 #1 | .38152 #1 → .39085 #1 | .37793 #1 → .38724 #1 |
| D30 Aleppo cloud | .44051 #1 → .45828 #1 | .35043 #2 → .37316 #1 | .34313 #1 → .37029 #1 |
| D40 Latakia backend | .45037 #1 → .47148 #1 | .36066 #1 → .38691 #1 | .33543 #2 → .35713 #1 |
| D50 Damascus RF | .47165 #1 → .49075 #1 | .37150 #1 → .39052 #1 | .35714 #1 → .37706 #1 |
| D60 Homs frontend | .28311 #1 → .32516 #1 | .29856 #2 → .33523 #2 | .28230 #2 → .31734 #1 |

All six pass city and GPA (85 against 70). Each has five eligible local
roles. The other 15 fail city. Approved AI and Python terms satisfy the
data major and backend keyword respectively. No disputed equivalence or
review is needed. The sparse cards declare only a Python alias in metadata.
Their CVs lack listed skills, experience and certifications. Education and
project text remain. No candidate or position facet is zero. Every role
has two required and one distinct preferred skill. Active weight sums
are 1.0. The scorer correctly keeps both lexical weights active when
the candidate supplies no match.

- D10 and D60 are the mixed misses under both controls. D30 misses only
  under D. The E transfer raises D30 by .01777 because practical similarity
  (.5520) exceeds skills (.3743). D10 remains .01069 short. D60 lacks
  even a preferred term. Its skills similarity is .2340. Its original
  Arabic narrative describes mobile applications while the target is frontend.
- D20 and D50 rank first in both paired languages. Their strongest practical
  evidence still cannot compensate for zero lexical coverage. D40 clears
  the mixed D threshold by .00037. In Arabic D, data beats backend by
  .01112. English D ranks backend first. E recovers the order in both.
- D10 and D30 also lose first place to data in English D. Relative to data,
  skills similarity is lower by .0926 and .1275 respectively. The practical
  advantage is .0903 and .1577. Its weight is too small to compensate even
  with the .0816 academic advantage. Arabic D reverses D30 with a .2490
  practical advantage. D60 trails backend in both D probes and English E.
  The .0570 skills deficit exceeds the effect of its practical lead in
  those three blends. Arabic E puts frontend first by just .00280.

The mixed English and bilingual projects explicitly mention the preferred
tool, giving D10–D50 a .10 lexical contribution. The paired project
templates omit the tool in **both** languages. D60 has no such mention in
any version. No paired sparse profile matches any target required or
preferred skill. The paired probes therefore test more than a translation
of the mixed cohort. Within the paired comparison the technical terms,
metadata, evidence types, decisions and labels remain fixed. The raw rank
reversals are genuine differences in semantic ordering on sparse evidence.
All six targets still make the first three before filtering. No missing
alias, extraction loss or solver decision explains their disappearance.

## Eight seat changes

The same eight people switch at 0.45 on both paths and with both controls.
Each qualifies for exactly one position. Both lexical fractions equal one.
Skills similarity is stable across renderings to six decimals. The table
gives each applicant's score in each rendering. Bold identifies the seat
winner between the two listed competitors. Both are qualified in both pools.

| Role and seats | Applicant | D English | D Arabic | E English | E Arabic |
| --- | --- | ---: | ---: | ---: | ---: |
| Damascus cloud · 2 | D09 | **.841421** | .812975 | **.816917** | .782322 |
| | D41 | .837208 | **.817201** | .814447 | **.790937** |
| Homs cloud · 2 | D17 | **.844660** | .812943 | **.821775** | .782274 |
| | D59 | .842871 | **.815092** | .819092 | **.785496** |
| Homs backend · 1 | D51 | **.845681** | .815506 | **.821183** | .782421 |
| | D19 | .844972 | **.821733** | .815179 | **.788394** |
| Aleppo backend · 1 | D27 | **.852412** | .821698 | **.826338** | .788342 |
| | D22 | .851616 | **.826498** | .825542 | **.793141** |

- Damascus cloud also admits D46. D04 loses in both. D09's academic
  lead over D41 (.660745 vs .643552) reverses (.553097 vs .556878).
  D41's practical lead grows from .008123 to .034583.
- Homs cloud also admits D12. D54 loses in both. D17 and D59 match
  on skills and academics. Their practical difference flips from +.008943
  to −.010741 as the project language changes.
- Homs backend also has D14 below the winners. D51 overtakes D19 through
  practical evidence in English (+.039675), then trails in Arabic (−.010733).
- Aleppo backend isolates academic similarity. D27 and D22 have identical
  practical and skills scores within each language. The academic difference
  changes from +.005305 to −.031996. D17 and D27 retain their scoped missing
  GPA approvals. D09 and D19 meet the inclusive GPA minimum.

The [solver](../../../matching-service/app/services/solver.py) maximizes
integer scores rounded at 10,000 units. At 0.45 every applicant has at
most one surviving edge. No locks or minima couple roles. Selecting
the best positive integer scores per role is therefore an independent
optimality check. The runner compares every selected score with that
ordering and measures the last winner minus the first loser. A zero
gap would permit alternate winners. A positive gap rules out both an
equal optimum and input order as explanations for that contest.

For the original paired roles, the smallest cutoff gap across both controls
and paths is four integer units. The changed seats are unique optima.
When each role can take the entire input pool, all differences in assigned
status and assigned position disappear at 0.45. This establishes a capacity
effect on these fixtures. It does not make the semantic differences harmless.

## Correction and before/after comparison

The synthetic position descriptions use Arabic text alongside English
titles. The original frontend description says “mobile applications”
(تطبيقات الموبايل). The backend and RF descriptions refer more broadly
to API services and cellular network planning. The paired translations
already provide consistent names for all five roles. The new
[aligned variant](../../../matching-service/tests/phase8b/inputs.py)
uses those translations as role descriptions, including
تطبيقات الواجهة الأمامية for frontend. It reconstructs and checks the
original role vectors first, then replaces only the practical vector.
Data and cloud descriptions already agree. Original applications, CVs,
labels, constraints, city pools and review decisions stay frozen. The
mixed Arabic mobile wording remains a documented limitation of D60.

No production defect in extraction, scoring, eligibility or allocation
was demonstrated. No evidence supports a new skill equivalence or a
language-specific bonus. This is a correction to the evaluation inputs
and the previous aggregate-only interpretation. It cannot supply absent
evidence. The skill composer takes declared and listed skills, the academic
composer combines major and education, and the practical composer uses
experience and projects here. Position inputs use required and preferred
skills, target majors, and title plus description. The underlying
[representation](../../../matching-service/app/services/embedder.py) is
unchanged. The correction leaves technical terms in the CVs unchanged.

Document comparisons below use identical metadata and separate seat pools.
Raw ranks include all eligible scores. The mean absolute difference uses
243 jointly eligible pairs. The Jaccard index compares unfiltered top-three
sets, averaged across 48 people.

| Weight and description | Raw English top-1 | Raw Arabic top-1 | Same first | Mean Jaccard | Mean / max absolute score difference |
| --- | ---: | ---: | ---: | ---: | ---: |
| D original | 45/48 | 45/48 | 46/48 | .917 | .01787 / .03392 |
| D aligned | 45/48 | 48/48 | 45/48 | .927 | .01583 / .03725 |
| E original | 47/48 | 48/48 | 47/48 | .833 | .02077 / .04280 |
| E aligned | 48/48 | 48/48 | 48/48 | .865 | .01794 / .04781 |

E improves first choice at the expense of some lower-rank agreement
versus D. With E, alignment moves English D60 from second to first.
Its Arabic score rises from .31734 to .35779. The maximum absolute
pairwise difference increases. With D, alignment introduces a genuine
integer tie for the Homs backend seat in English. D19 (.8463290) and D51
(.8463076) both round to 8,463. The observed win for D51 is one valid
optimum. No ordering guarantee is appropriate there. This tie is absent
from the original controls and the selected candidate.

## Bounded threshold comparison

[All 288 solves](grid.csv) cross two description versions, two weight
sets, six thresholds, three pools, two input paths and two seat limits.
Every solve returned OPTIMAL. The [paired comparisons](paired.csv) retain
direction, joint availability, score differences, agreement and assignment
changes. No additional weights were tried. Ranking is independent of seats.
A capacity miss means at least one qualifying edge survived. A threshold
miss means none survived despite an eligible role.

The table shows document top-three hits out of 48, with limited seats.
“Correct” gives acceptable placements among all assigned in the aligned
mixed pool. The last column shows below-threshold and capacity counts
there. Three scans account for the remaining non-placements among 51.

| Weights | Threshold | Original mixed | Aligned mixed | Aligned EN / AR | Correct | Below / capacity |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| D | .350 | 47 | 47 | 47 / 46 | 29/31 | 1 / 16 |
| D | .400 | 47 | 47 | 42 / 42 | 29/29 | 1 / 18 |
| D | .425 | 46 | 47 | 42 / 42 | 29/29 | 1 / 18 |
| D | .450 | 45 | 45 | 42 / 42 | 28/28 | 3 / 17 |
| D | .475 | 43 | 43 | 42 / 42 | 27/27 | 5 / 16 |
| D | .500 | 42 | 42 | 42 / 42 | 27/27 | 6 / 15 |
| E | .350 | 47 | 47 | 47 / 48 | 29/30 | 1 / 17 |
| E | .400 | 47 | 47 | 42 / 43 | 29/29 | 1 / 18 |
| **E** | **.425** | **47** | **47** | **42 / 42** | **29/29** | **1 / 18** |
| E | .450 | 46 | 46 | 42 / 42 | 29/29 | 2 / 17 |
| E | .475 | 44 | 45 | 42 / 42 | 28/28 | 3 / 17 |
| E | .500 | 42 | 42 | 42 / 42 | 27/27 | 6 / 15 |

**Reject .35.** All 48 runs at that threshold assigned someone outside
their acceptable set. In the aligned English E documents only 29/32
assignments were acceptable and only 8/9 expected non-placements were
preserved. These are label errors despite valid hard-rule permissions.
Even with ample seats, aligned structured English E kept only 6/9 correct
non-placements. Extra seats cannot repair an overly permissive score gate.

**Freeze E at .425 for independent comparison.** E gives more weight to
the project evidence that distinguishes sparse profiles. D at .425 ties E
on filtered hits with aligned roles, but loses three English first choices
before filtering and has the Homs tie. The .425 threshold is the highest
tested that recovers mixed D10's well-separated correct first choice
(.44041, with explicit Playwright evidence) in addition to D30. The
gain over E at .45 changes D10 from below threshold to a capacity miss.
Mixed coverage stays at 29/51. The next role for D10 scores .33310.
Across all six aligned E pools, the highest eligible score outside
an acceptable set is .397052. Thus .425 separates D10 from these
observed alternatives without relying on a different cutoff per language.
That separation may disappear on independent profiles. Moving to .40 adds only Arabic D50
(.40872 against .39216 in English) on the paired probes. That introduces
a directional threshold disagreement even with ample seats and still
misses the 95% goal. Higher thresholds remove supported mixed choices.
This selection is provisional and applies only to independent evaluation.

| Selected input | Top-1 and top-3 | MRR | Limited acceptable / assigned | Coverage | Ample coverage | Below / capacity |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Mixed references | 50/51 | .9804 | 30/30 | 30/51 | 50/51 | 1 / 20 |
| Mixed documents | 47/48 | .9792 | 29/29 | 29/51 | 47/51 | 1 / 18 |
| Each paired reference | 45/51 | .8824 | 29/29 | 29/51 | 45/51 | 6 / 16 |
| Each paired document | 42/48 | .8750 | 27/27 | 27/51 | 42/51 | 6 / 15 |

A separate verification at .425 repeated each of the six limited solves
with candidate and position lists reversed together. In each order,
rebuild the reviewed request with `comparison.prepare`, score using
`score_pairs` with the recorded weights and registry, call
`comparison.ranked` and `comparison.solve`, then compare the maps of
applicant to assigned position. The maps matched exactly. Running
`comparison.independent_cutoffs` at this point found minimum integer
gaps of 39 mixed, 8 English and 14 Arabic on each path. All six
assignment maps also matched those of aligned E at .45.

All selected raw ranks have MRR 1.0 and 100% top-one and top-three
accuracy. All selected runs preserve 9/9 correct non-placements. On
paired documents, English scores higher on 230/243 eligible edges and
Arabic higher on 13/243. Eligibility disagrees on 0/1,140 pairs and
threshold qualification on 0/243 eligible edges. The first choices and
top-three sets agree for all 42 nonempty rankings. Six joint absences
are reported separately. The same pattern holds for 45 nonempty
structured ranks, 0/1,200 eligibility and 0/258 threshold disagreements.

Four people get a seat only in English and four only in Arabic.
That is 8/51 placeable people on each path, or 8/48 among completed
placeable documents. No one placed in both languages changes role
(0/25 structured, 0/23 documents). With ample seats, disagreement
falls to 0/51 and 0/48 respectively among rankable people. The
language coverage gap is zero, yet these four contests still change
who benefits. The aggregate result cannot establish individual parity.

Descriptive Wilson 95% intervals for document top-three are 89.1–99.6%
for mixed and 75.3–94.1% for each paired language. Mixed acceptable
placements span 88.3–100% and coverage spans 43.3–69.5%. Paired coverage
spans 39.5–65.9%. The interval for 8/48 status changes is 8.7–29.6%.
Repeated templates, development selection, paired observations and shared
seats prevent population inference. There is no approved coverage tolerance.

## Safety and workload

For each weight, threshold, description and language pool, the reviewed
gate has zero observed false hard exclusions or terminology-only exclusions
(0/270 structured and 0/255 parsed) and zero false automatic approvals
(0/990 and 0/943). All scripted review pairs and rules were found. Structured
reviews involve 36/60 people and 60/1,200 pairs. Documents involve 34/57
people and 58/1,140 pairs. That is 60/60 and 58/57 actionable rules per
person respectively, expressed as counts over people. Retrieval finds
18/18 and 16/16 expected concepts in a registry with only three majors.
No review time, acceptance or staffing estimate can be inferred.

All runs enforce reviewed eligibility, inclusive threshold, seat limits,
one result per person and explicit scan accounting. No unauthorized,
duplicate or over-capacity assignment was observed. No change to pending
CV checks, lock confirmation, admission, review visibility, the alias
registry, production weights, threshold, flags or API. No new representation
is introduced. The aligned position texts are a separately identified
synthetic input variant. Each run builds fresh vectors. The in-memory
cache keys exact ordered batches by model, revision, preprocessing,
representation and role. Only identical inputs share vectors. The
comparison reuses score matrices across thresholds and capacities while
the production solver independently recomputes its own gates and scores.

## Reproduce

Use the [Phase 8A installation and verified checkpoint instructions](../real-model/README.md#reproduce-the-runs)
with the same dependency pins, Python 3.12.14 and PyTorch 2.8.0+cpu.
Set `HF_HOME` to the private cache. Run from `matching-service` on this
PR. The [diagnostic entry point](../../../matching-service/tests/phase8b/run.py)
has no split, weight, threshold or alternate encoder option. Use a fresh
destination. It calls the production ingestion handler for each document,
then the existing Phase 8 evaluator on the six prepared pools with both
controls. It requires the full Phase 8A configuration and development
JSON values to match before comparing variants.

```sh
set -eu
unset EXTRACTION_LLM_BASE_URL
export HF_HUB_OFFLINE=1 HF_HUB_DISABLE_PROGRESS_BARS=1 TOKENIZERS_PARALLELISM=false
export OMP_NUM_THREADS=1 MKL_NUM_THREADS=1 OPENBLAS_NUM_THREADS=1 PYTHONHASHSEED=0
rev=5617a9f61b028005a4858fdac845db406aefb181
bin="$HF_HOME/hub/models--BAAI--bge-m3/snapshots/$rev/pytorch_model.bin"
echo "b5e0ce3470abf5ef3831aa1bd5553b486803e83251590ab7ff35a117cf6aad38  $bin" | sha256sum -c -
python -m pytest -q
ruff check tests/phase8 tests/phase8b tests/unit/test_phase8.py tests/unit/test_phase8b.py
python -m tests.unit.test_golden_eval --model BAAI/bge-m3
python -m tests.unit.test_golden_eval --model BAAI/bge-m3 --weights 0.25,0.15,0.30,0.20,0.10
out=$(mktemp -d)
python -m tests.phase8b.run "$out/diagnostics"
for file in cases.csv paired.csv grid.csv
do
  cmp "$out/diagnostics/$file" "../docs/matching-phase-8/diagnostics/$file"
done
```

The measured run used the Python functions behind these commands.
Collection, control replay and grid generation were staged with a private
temporary copy of the same real development inputs outside Git. The
checkpoint revision was checked on both loads. The original regression used
the cached real encoder with both weights. The standalone command regenerates
the inputs in memory. Small numeric differences across CPU or library versions
may change near-tie results. Compare the pinned files before interpreting drift.

- [Grid](grid.csv) lists hits/opportunities, including failures, capacity
  and OCR. `raw_` precedes thresholding. Reciprocal rank is zero if no
  acceptable role survives. An empty veto field means no measured label
  or safety violation in that row. Any veto rules out the configuration.
  A 0/0 rate is unobserved.
- [Paired](paired.csv) gives English-only / Arabic-only / denominator for
  directional events. Score differences are mean / maximum absolute values.
  Higher-score counts use the same language order. Jaccard is mean / count
  over nonempty unions. Joint absence is separate. `capacity_only` gives
  directional switches with identical filtered lists and the same nonempty
  ample-seat choice. Assignment comparisons use jointly processed,
  reference-placeable people. Coverage in the grid includes scans.
- [Cases](cases.csv) records all 51 reference-placeable people per pool,
  weight and version at 0.45. The suffixes 0–4 denote backend, data, RF,
  cloud and frontend in generation order. The ledger checks exact evidence
  and vector equality before sharing fields between paths. Blank qualified
  lists are empty. Blank cutoff gaps mean no competition beyond available
  seats or a skipped scan. The [candidate](candidate.json) records the
  evaluation-only selection and source hashes separately.

## Verification and recovery

| Check | Observed |
| --- | --- |
| Original 24 × 6 real regression, D and E at 0.45 | 19/19 at both ranks, MRR 1, 18/18 acceptable, 18/19 coverage, 5/5 unassigned reasons |
| Development replay | Both configuration and full result comparisons passed, including paired and review data |
| Full Python suite | 643 passed plus 4 subtests, including the six new diagnostic tests and all 68 approved alias directions |
| Laravel Matching on SQLite | 61 passed, 961 assertions, three MySQL-only checks below |
| MySQL 8.4.13 | 57 features, two review/publication races, one attendance race and two audit tests passed. Migration, rollback and reapplication passed. |
| Frontend | 31 Matching tests passed on isolated retry with original limits after a timeout during concurrent setup. Production build passed with the existing chunk warning. |
| Hygiene | Ruff and Git whitespace checks passed |

The [contract suite](../../../matching-service/tests/integration/test_contracts.py)
covers all 68 approved directions including AI and Artificial Intelligence,
unknowns, assessment, lock and solve. Laravel tests include pending-CV
blocks at queue and worker, stale locks and decisions, and unresolved
reviews alongside eligible pairs. The new tests exercise missing ranks,
OCR, bidirectional switches, integer ties, cache separation, input alignment,
evidence mismatches and safety vetoes. Application tests use doubles.
The MySQL races use real transactions.

Reproduce the [Laravel and MySQL checks](../../matching-phase-3.md#reproduce-checks)
with PHP 8.5.14, locked Composer dependencies, qpdf 12.2.0 and separate
guarded local schemas. Use the Phase 7 terminology migration last. Run
`npm ci`, `npm test -- Matching --maxWorkers=1` and `npm run build` in
`frontend/main`. Run `git diff --check 123c7a5 HEAD` from the root.
No runtime integration changed, so no connected workflow or shared staging
run was performed for 8B.

To withdraw the experiment, stop using the diagnostic candidate and keep
hybrid-v1 at 0.45. Preserve the evidence, original labels and reviewed
safeguards. No production data, index, migration or cache needs rollback.
Changing an actual role description would require its normal position
re-embedding and reassessment before use.

**GO for Phase 8C independent evaluation only.** The smallest next step
is a blind comparison on independent, adjudicated evidence with a
pre-agreed language comparison and coverage tolerance. Do not tune again
on these cases or reuse exposed groups as release evidence. This work
stops at Phase 8B. **Production remains on HOLD.**
