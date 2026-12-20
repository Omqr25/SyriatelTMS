# Matching Phase 0 — why a perfect score can still exclude an applicant

**Handoff status — GO for Phase 1 development after merge or explicit base approval.** The original major rejection remains reproducible with synthetic data. The keyboard blocker is resolved in both English and Arabic.

This is the first phase. There is no predecessor. [PR #221](https://github.com/Omqr25/SyriatelTMS/pull/221) on `codex/matching-phase-0-baseline` began at main `3f946db`. The original tests and documentation recorded a keyboard blocker at `d202968`. The separately authorized accessibility follow-up incorporated main `6fc2002182fefe56cc72b1b1f25bc0acc68be460`, including applicant identity changes. The retest covers `53d6e96bc7ff3d60dde536efbe8d1f6ec7c3723f`.

The only runtime change is in [Modal.jsx](../frontend/main/src/components/ui/Modal.jsx). The focus trap now includes the first native summary in each disclosure. The matching logic, translations, API contracts, schema, flags, admission states, model and registry revisions are unchanged by this PR.

## Reproduce on an isolated checkout

Use project dependencies from `matching-service/pyproject.toml` including pytest, Composer's lock file, a throwaway Laravel app key and qpdf. Keep the test database in memory. No live model or CV upload is necessary. From the repository root, run the focused comparison first.

```sh
(cd matching-service && python -m pytest -q tests/integration/test_contracts.py -k phase_zero -v)
(cd matching-service && python -m pytest -q && python -m tests.unit.test_golden_eval)
(cd backend && APP_KEY="base64:$(openssl rand -base64 32)" DB_CONNECTION=sqlite DB_DATABASE=:memory: php vendor/bin/phpunit --filter Matching --display-skipped)
(cd frontend/main && npm ci && npm test -- Matching && npm run build)
git diff --check 6fc2002182fefe56cc72b1b1f25bc0acc68be460 HEAD
```

Set `QPDF_BINARY` if qpdf is outside /usr/bin. For the simplest comparison, run just `-k phase_zero_exclusion` in the first command. The assertions capture both HTTP responses and the counterfactual for each input. The test names in the matrix below refer to the following files.

- **P** — [FastAPI contracts](../matching-service/tests/integration/test_contracts.py), using TestClient, fixed vectors, a fake embedding model and the local explanation fallback. OR-Tools actually solves the problem.
- **L** — [guest submission](../backend/tests/Feature/MatchingCvIngestionTest.php) and [allocation](../backend/tests/Feature/MatchingAllocationTest.php), using SQLite, synthetic factories, intercepted HTTP and test queues. The lock responses are simulated. P independently checks the Python responses.
- **F** — [HR placements](../frontend/main/src/roles/hr/pages/MatchingPlacementsPage.test.jsx), using mocked program and matching APIs with the real translations.

## Controlled evidence and trace

1. The guest test submits `academic_major=AI` via the application endpoint and reads back the raw column. The allocation test reloads a synthetic completed record with that same value and `cv_structured_data.education_summary="Artificial Intelligence"`. Laravel's `CandidateMetadata::allocationPayload` keeps `metadata.major="AI"` separate from `parsed_cv.education_summary`. Python's `compose_candidate_academic_text` includes both in academic text.
2. L's `test_matching_major_baseline_preserves_stored_input_and_separates_embedding_fields` checks the complete outgoing lock position against the stored configuration for each variant. `Position::embeddingPayload` supplies target majors to academic text and description to practical text when responsibilities are blank. `Position::allocationPayload` feeds both `AllocationRuns::lockInputs` and the worker's `AllocationSnapshot::captureInputs`. The following is the required-only position with a synthetic key. Candidate vectors equal position vectors.

```json
{
  "position_id": "p1", "title": "Networks",
  "required_skills": [], "preferred_skills": [], "responsibilities": "",
  "min_seats": 0, "max_seats": 1,
  "constraints": {
    "allowed_cities": [], "min_gpa": null, "min_year_of_study": null,
    "requires_full_time_commitment": false,
    "required_majors": ["Artificial Intelligence"], "must_have_keywords": []
  },
  "vectors": {"skills": [1, 0], "academic": [1, 0], "practical": [0, 1]}
}
```

3. P uses equivalent unit vectors, schema defaults and a free seat. No lexical lists are active. Each active cosine is 1.0, so the renormalized hybrid score is 1.0. With the default 0.45 threshold, the only relevant difference is the gate. No real model similarity is claimed.

| Position configuration | Submitted allocation difference | check-lock with identical vectors | Ordinary solve |
|---|---|---|---|
| Required only | As above | 1.0, failed_rules = [required_majors] | No assignment or alternatives, all_ineligible |
| Remove only that requirement | required_majors = [] | Same score, no failure | Assigned at 1.0 |
| Target only | Same as removal. target_majors travels only to embedding | No hard major rule | Same as removal at fixed vectors |
| Description only | Empty requirements, responsibilities = Artificial Intelligence | No hard major rule | Assigned even when another position excludes the applicant |

4. In `app/services/constraints.py`, `_prepare_candidate` picks the normalized major, falling back to field only if blank. `_check_required_majors` uses boundary-aware phrase matching from `text_matching.py`. Case folding and Arabic normalization cannot expand AI. Education summary never enters this comparison. `allocations.py` returns score and failed rules independently for check-lock. `scorer.prune_sparse_graph` intersects eligibility with the threshold before ordinary assignment. `solver.py` distinguishes all_ineligible, below_threshold and capacity_full. The exclusion disappears with only the hard rule removed. Orthogonal vectors then give below_threshold instead.
5. The rejected pair's summary reads **Candidate major 'AI' does not match required majors: Artificial Intelligence.** The fallback explanation gives the generic all_ineligible reason. `RunAllocationJob` persists the validated snapshot. `AllocationSnapshot` keeps disqualifications for unassigned rows and clears them for assigned ones. `MatchingAllocationController` exposes run details through the program-scoped API. `MatchingResults.jsx` translates the category and shows raw service text under Eligibility checks, including English evidence in Arabic. It offers locks for available results and alternatives only. Direct lock requests with a failed rule return HTTP 409 and require current confirmation and a reason even at 1.0.

## Rule matrix

The middle column records **observed baseline assertions**. The last column is a **future specification only**. Passing a characterization test does not certify the future behavior.

| Case and executable evidence | Current result | Required future behavior |
|---|---|---|
| A · P major_phrases | All 16 ordered combinations of AI, A.I., Artificial Intelligence and الذكاء الاصطناعي give four self-matches and 12 exclusions. Case and diacritics normalize. | Once HR approves these equivalents, all directions pass. |
| B · P exclusion_without_external_models | Invented Degree and Intelligent Systems Engineering fail against Artificial Intelligence at both 0 and 1. | Review either unknown at either score. Only HR can resolve an unapproved relationship. |
| C · P rule_boundaries and major_phrases | JavaScript misses Java, C++ misses C, but prose “it” satisfies IT and “No Python experience” satisfies Python. Machine Learning fails against AI. | Keep boundaries. Ambiguity, negation, absence and related degrees need review without authoritative evidence. |
| D · P rule_boundaries and L missing_metadata | GPA 65 fails 80, equality passes, absent fails. Unknown plus 65 reports both failures. Year equality passes. Missing year or city fails. See coercions below. | Verified failure wins over uncertainty, naming GPA. Preserve every result. Use inclusive minima, controlled city IDs and verified booleans. Missing, conflicting or invalid mandatory evidence needs review. |
| E · P rule_boundaries, skill_credit, description_assignment and L payload test | Either allowed major suffices. One of two keywords fails. AI and ai deduplicate but the long form counts separately, giving 0.5 lexical credit. Target and description create no hard rule. | Count approved equivalents once. Require all keywords with adequate evidence. Keep required and preferred skills as separate scoring inputs. |
| F · P description_assignment, L overrides and F lock tests | A is assigned. B disappears from alternatives and the assigned summary, yet checking B reports required_majors. Locks require fresh confirmation and reason on override. | Keep B reviewable. Approval permits competition only. Rejection affects only B. A lock remains a separate forced placement subject to safeguards. |
| G · L MatchingAllocationTest and MatchingPositionTest, P test_solver.py | Pending CVs block queue and worker. Rejected or terminal records, mixed models, empty position vectors, stale inputs, cross-cycle locks and excess locks are guarded. The 13-by-13 regression fills all 13 seats. | Preserve guards, history, one seat per applicant and no top-12 cutoff. Reject duplicate concurrent, stale or cross-cycle decisions. Invalidate on applicant, extraction, position or rule revision changes. |
| H · P exclusion_without_external_models, L incomplete_explanations and F failed overview | Offline unknowns still fail. A malformed explanation fails the run without partial rows. Failed overview shows retry without false empty history. | Suggestion outage must preserve review. Missing policy or invalid registry must visibly block generation. Never represent a failed request as an empty successful queue. |

Pair decisions, concurrency on those decisions, registry validation, suggestion outages and deferral have no implementation on this base. The G and H tests exercise existing guards and failure paths only.

### Missing values

The ordinary guest request requires major, field, city, year, GPA and boolean commitment. Missing-data fixtures deliberately probe lower layers. The creation migration defaults commitment to false. Laravel's `filter_var(... ?? false, FILTER_VALIDATE_BOOL)` also collapses absence and unrecognized strings to false. Python's `CandidateMetadata` defaults an omitted commitment to true and rejects explicit null. A supplied false fails a full-time requirement. Laravel sends unknown cities, unmapped years and invalid or absent GPA as null, absent major and field as empty text. Python retains null numeric values but the boolean gate excludes missing mandatory evidence. Position null lists become empty, absent minima stay null and an omitted full-time requirement becomes false.

## Policy awaiting HR ownership

| Open decision | Owner | Isolated development default |
|---|---|---|
| Which lists are closed and which distinct majors are excluded? Which equivalents apply by domain, language and cycle? | HR policy owner | Major first, field only when absent. One approved match suffices. Review unfamiliar terms unless an explicit exclusion applies. |
| Which sources verify each rule and how are conflicts resolved? | HR policy owner | CV education can support review. Casual mentions cannot replace declarations. Record every rule per pair. Confirmed mandatory failure precedes needs_review, then eligible. |
| Which rules may be overridden, who resolves cases and who authorizes deferral? | HR program owner | Only eligible pairs compete above or at threshold. Block final generation on unresolved cases. Preview is provisional. No deferral or bypass of pending CVs. Keep score warnings separate. |
| Who can approve a reusable alias and its scope? | HR terminology owner | No learning from individual decisions or locks. Require explicit approval, scoped permissions and auditing. |

Preserve admission status, cycle permissions, extraction readiness, model compatibility and capacity. Keep evidence restricted to authorized views and future reason codes stable and bilingual. HR approval remains necessary before production activation.

## Verification record

Local Linux development checkout with Python 3.12.14, pytest 9.2.0, FastAPI 0.141.1, OR-Tools 9.15.6755, PyMuPDF4LLM 2.2, CPU Torch 2.16.0, PHP 8.5.13, PHPUnit 12.5.49, qpdf 12.2.0, Node 24.22.3 and npm 11.19.1. The commands above and matrix identify the evidence for each check.

| Check | Expected | Observed |
|---|---|---|
| P focused | Pin current outputs independently of proposed policy | PASS 44/44 including solve, explain and check-lock |
| P full | No regressions, including the 13-seat case | PASS 402/402 and four subtests. One AnyIO pytest deprecation warning. See timing note below |
| Offline golden evaluation | Compare the 24 synthetic CVs and six positions with fixture labels | PASS top-1 and top-3 both 19/19, MRR 1.0, placement 18/18, coverage 18/19, expected unassigned 5/5. Default offline-concept-encoder and hybrid-v1 weights |
| L broad filter | No matching failures | 30 passed, 397 assertions. One unrelated AttendanceMysqlConcurrencyTest skipped on SQLite because “matching” appears in its method name |
| L matching classes only | Verify actual matching suites without incidental name matches | PASS 26/26, 309 assertions with `php vendor/bin/phpunit --filter 'Tests\\Feature\\Matching'` |
| F clean install, Matching and production build | Install lock file, render localized results and recover from errors, compile | PASS 330 packages installed, 9/9 tests and successful build. Vite warned about chunks over 500 kB |
| Chromium 156.0.8078.79 | English LTR and Arabic RTL loading, error, keyboard retry, open and dismiss | PASS 2/2 locales with synthetic API responses |
| Modal regression | `npm test -- Modal` and the bilingual Matching tests | PASS 35/35 modal tests. Both Matching keyboard cases failed before the selector change and passed afterwards |
| Chromium disclosure | Reach the summary in both directions, expand and close it, restore focus | PASS 2/2 locales after the fix. Previously 0/2 reachable. Pointer expansion also passed in both |
| Git diff check against source | Clean whitespace and only the authorized modal change, tests and report | PASS |

The first concurrent verification run passed 401/402 Python tests. The existing `test_queued_items_do_not_time_out_waiting_for_semaphore` returned fallback evidence for some simulated calls with a 40 ms timeout. The full suite passed when run alone on the same commit with no changes to Python, tests or timeouts. Timing under contention remains a test reliability risk.

### Browser replay

Use an isolated Vite session and mount MatchingPlacementsPage under BrowserRouter with the normal i18n initializer. Mock only the shell and HTTP boundary. In each language use the program and completed run shape in the F test above with one completed position, no locks, one all_ineligible row, no alternatives and the major summary. Open the run by program and run query parameters.

1. Delay the program list, check the loading text and document direction, then respond with HTTP 503. Tab to retry, press Enter and return the program list and run data successfully.
2. Tab to the sample row's details button and press Enter. Verify the localized exclusion heading. From Close, press Tab twice and then Shift+Tab twice. Focus should cycle between Close and “Eligibility checks” or “نتائج التحقق من الأهلية” in both directions. Previously focus stayed on Close because the dialog has no lock selector and the focus trap omitted the summary.
3. Tab to the summary and press Enter. Check the English service message. Press Space to collapse, verify the message is hidden, then click the summary to reopen. Escape must close the dialog and restore focus to the opening button.

### Limits and recovery

These are separate contract tests. Connected Laravel, worker, FastAPI and authenticated HR staging, disposable MySQL concurrency, real BGE-M3 embeddings, external explanation services and production data remain unverified. No persistence or locking behavior changed. The small synthetic sample cannot establish real-world accuracy or review volume.

No rollout occurred. Exercised recovery by clearing only the hard rule on the controlled request and by retrying the failed UI read. Neither is a production workaround. Reverting the isolated accessibility commit would restore the old focus loop without changing stored results. No rollback was needed.

**GO** — the Phase 0 baseline is reproducible and the previously blocked keyboard path passed in both languages. Begin Phase 1 only from the merged commit or an explicitly approved base. This verdict does not authorize production use.
