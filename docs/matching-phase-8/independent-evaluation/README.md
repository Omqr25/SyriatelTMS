# Phase 8C · Keep production scoring unchanged

**Engineering GO. Candidate ROLLBACK. Release HOLD.** Withdraw the 8B
candidate from consideration for promotion. Nothing was deployed. The
candidate lost 11 correct top-three recommendations and seven acceptable
placements compared with the control on the same documents. Neither arm
met all ranking targets.

## Primary results

The 100 synthetic applicants competed for 61 seats in 20 roles. Of 84 people
with acceptable placements, 79 had a completed document. All 79 had a good
option in the raw top three in both arms. After filtering, 21 candidate lists
and ten control lists were empty. The stronger emphasis on practical evidence
hurt when that evidence disappeared during extraction.

| Limited document cohort | Control | Candidate | Decision on candidate |
| --- | ---: | ---: | --- |
| Top-1 ≥85% | 68/79 (86.1%) | 57/79 (72.2%) | Fail |
| Top-3 ≥95% | 69/79 (87.3%) | 58/79 (73.4%) | Fail |
| Acceptable among assigned ≥85% | 55/60 (91.7%) | 48/53 (90.6%) | Point pass only |
| Coverage among placeable | 60/84 (71.4%) | 53/84 (63.1%) | −8.33 points, tolerance unverified |
| Acceptable among placeable | 55/84 (65.5%) | 48/84 (57.1%) | Seven fewer |
| Correct non-placement | 16/16 | 16/16 | Unchanged |

The candidate's 95% Wilson intervals are 61.4–80.8% for first choice,
62.8–81.9% for top three and 79.7–95.9% for placement precision.
Both ranking changes are −13.92 points with paired limits −24.98 to
−1.06. The coverage change spans −19.17 to +3.67 points. HR has set no
material-loss tolerance. Precision on the bilingual subgroup failed at
16/19 (84.2%). Every primary language subgroup missed both ranking targets.
With ample seats the candidate preserved one extra valid non-placement
(16/16 versus 15/16), but covered only 58/84 versus 69/84.

On structured truth the candidate achieved 79/84 first and 81/84 top
three, both point passes, against 80/84 and 82/84. Limited placements were
57/59 acceptable versus 59/61. The document path recovered just 190/392
present fields exactly. Nine documents went to OCR, including all six
scans. No ingestion returned failed. Each of the 28 primary tables lost
or changed project evidence. [Failure analysis and reproduction](failure-analysis.md)
trace score changes, placement mistakes and the proposed separate correction.

## Paired language test

Each pool uses the same 100 people, including the same metadata and
technical terms. English had 80 rankable documents and Arabic 79.
For the gap test, restrict both to the same 79 people. The candidate
missed both five-point limits. The intervals include zero, so these
observations neither establish a population disparity nor demonstrate parity.

| Candidate endpoint | English | Arabic | EN minus AR, 95% limits in points |
| --- | ---: | ---: | ---: |
| Matched document top-1 | 57/79 | 51/79 | +7.59 [−4.65, +18.70] |
| Matched document top-3 | 58/79 | 51/79 | +8.86 [−3.88, +20.31] |
| Limited document precision | 48/53 (90.6%) | 46/49 (93.9%) | Both point passes |
| Limited document coverage | 53/84 | 49/84 | +4.76 [−9.16, +18.12] |
| Structured top-1 | 80/84 | 79/84 | +1.19 [−5.07, +7.36] |
| Structured top-3 | 81/84 | 81/84 | 0 [−5.08, +5.08] |

Without the common-case restriction, English document hits were 58/80
and 59/80, Arabic 51/79 at both ranks. Both languages failed both targets.
The control's matched document gaps were 1.27 and 2.53 points. For the
candidate, 12/100 people changed limited document assignment status and
4/45 joint placements changed role. Nine status differences remained with
ample seats. On structured truth, all 12 status differences disappeared
with ample seats. See [subgroups, contrasts and intervals](comparison.md).

## Safety and review workload

All 24 production solver calls returned OPTIMAL with zero duplicates,
over-capacity roles, minimum deficits or ordinary assignments on pending,
failed or below-threshold pairs. Each arm used the same gate. No reviewed
permission differed from the reference. An unacceptable placement can still
be allowed by mandatory rules.

| Gate check | Structured | Primary documents |
| --- | ---: | ---: |
| False auto-approvals | 0/1,007 | 0/878 |
| False hard exclusions and terminology-only exclusions, each | 0/1,599 | 0/1,469 |
| Mandatory bypasses | 0/875 | 0/777 |
| Missed actionable rules | 0/700 | 0/605 |
| Approved alias recognition | 46/46 | 40/40 |
| Designated unknowns routed to review | 29/29 | 21/21 |
| Applicants needing review | 89/100 | 81/91 |
| Open applicant-position pairs | 606/2,000 | 527/1,820 |

The document path required 605 scoped decisions for 91 assessed people
(6.65 each). Of these, 264 involved unverified keywords, 218 unresolved
majors and 123 missing values. Subsequent assignment warnings affected
17/53 candidate and 24/60 control placements. No reviewer time, staffing
or acceptance measurement is available. The approved-direction regression
passed 68/68 separately. [Verification and commands](verification.md)
cover the real golden run, connected smoke check and test suites.

## Scope and decisions

A separate AI custodian without historical failures or model outputs
authored the synthetic scenarios, translations and scripted labels. The
evaluator checked independence and committed the [protocol](protocol.md)
and [manifest](manifest.json) before the one-shot run. The two arms use
aligned English titles and Arabic descriptions, BGE-M3, shadow-v2,
test-v1 and fallback extraction. The production scoring control uses
35/15/20/20/10 at .45, the frozen candidate 25/15/30/20/10 at .425.
The comparison covers a synthetic input distribution and scripted
decisions. No HR adjudication, professional translation review or real
applicant data entered the exercise.

| Decision | Verdict | Basis |
| --- | --- | --- |
| Phase 8C engineering | GO | Completed the frozen comparison and applicable regressions. |
| Independent synthetic integrity | GO | Fresh grouped inputs, separated authorship, prespecified labels and one exposure. Limited to synthetic evidence. |
| Mandatory safety | GO | Zero observed veto events and full approved-direction coverage. |
| Ranking quality | HOLD | Primary and paired document top-1 and top-3 failed. |
| English–Arabic consistency | HOLD | Both matched document gaps exceeded five points. |
| Assignment coverage | HOLD | Fewer placements and no approved tolerance. |
| Candidate improvement | ROLLBACK | Withdraw the selection. Keep the existing defaults. No runtime rollback is needed. |
| Phase 8D operational validation | HOLD | Do not advance this candidate. HR labels, workload observations and agreed tolerances remain pending. |
| Preliminary Phase 9 benchmark | GO | The roadmap permits an independent early benchmark after Phase 5 on unchanged defaults. Repeat on a future release candidate. No benchmark was started. |
| Production release | HOLD | Ranking, language, coverage and operational evidence are insufficient. |

**Next action** — open a separate extraction correction cycle with throwaway
development examples. Then obtain a newly sealed comparison before choosing
a candidate for operational validation. Keep review rules, thresholds and
the registry unchanged here. Phase 8C stops with this report.

## Evidence index

- [Cohort and duplicate checks](cohort-summary.json) · [generator and explicit reference policy](../../../matching-service/tests/phase8c/fixtures.py)
- [Control](control-results.json) · [Candidate](candidate-results.json) · [Language and arm comparisons](language-comparison.json)
- [Case ledger](cases.jsonl) · [Exposure marker](exposure.json) · [Runner](../../../matching-service/tests/phase8c/run.py)

All 100 groups, practicum-8c-001 through practicum-8c-100, including every
translation, are exposed. Preserve this archive. Never reuse them as a
fresh test. Zero denominators are unobserved, including designated unknown
terms in the primary Arabic subgroup.
