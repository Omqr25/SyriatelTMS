# Phase 1 · Read-only eligibility assessment

The [Phase 0 baseline](matching-phase-0.md) reached development GO and merged in
[PR #221](https://github.com/Omqr25/SyriatelTMS/pull/221). Main at
`e0c4649ecb141fb3e5094503577e56ce77856f41` reproduced all 44 baseline contracts.
An AI declaration can still score 1.0 and fail the legacy required-major rule.
Shadow assessment returns `needs_review` for AI against Artificial Intelligence.

## Isolated use and recovery

`ELIGIBILITY_SHADOW_ENABLED` defaults to `false`. For synthetic comparisons, set
it to `true` on FastAPI and Laravel, refresh cached configuration and restart
the affected processes including the matching worker. The matching Compose
overlay passes the same value to all three. Use the updated service before
sending nullable metadata. Rebuild inputs from the application records. Old
payloads can contain a manufactured false that cannot be distinguished from
a real answer. Existing stored false defaults also cannot be reconstructed.

Enabling the switch opens an internal endpoint. Nothing calls it automatically.
Use only a single authorized program snapshot with ready positions and completed
extractions. The caller still owns program scope, readiness and model compatibility.
There is no public HR endpoint or new UI copy. Keep the API key private and
use synthetic inputs without identifying text. Never log request bodies.

To recover, turn the flag off on all three processes and refresh configuration.
Repeat the disabled-route and legacy response comparison below. There are no
assessment rows, locks, migrations or model changes to undo. Do not use a
legacy rejection to resolve a review case.

## Contract

POST `/api/v1/allocations/assess` with `X-API-Key` and JSON. Send
`policy_version` equal to `shadow-v1` plus nonempty `candidates` and `positions`
in their allocation shapes. Supply `constraints` explicitly, even if empty.
Do not send locks, scoring options, registry versions or decisions.
The [typed contract](../matching-service/app/schemas/assessment.py) defines
the allowed fields. An internal caller can flag known contradictions by
including `conflicting_rules` on a candidate, a list of affected rule codes.

Missing credentials return 401. With valid credentials a disabled route returns
404. Invalid batches, duplicate IDs, unsupported policy versions and malformed
requirements return 422. Treat any failure as a failed assessment. Never
display a successful empty queue or silently switch policies.

The response contains one entry in `pairs` per candidate and position, keyed
by `candidate_id` and `position_id`. Each entry carries the policy revision
and all active `rules`. Rule decisions inherit those IDs and revision. They
include a state, rule code, reason, source field and comparison method.
`keyword_index` refers to the zero-based requirement in the original list.
The service does not return the submitted CV text.

A confirmed failure gives `ineligible`, then unresolved evidence gives
`needs_review`, otherwise the pair is `eligible`. The first rule of the winning
severity in the following order supplies `primary_reason`. It is null for a
pass, including when there are no mandatory requirements.

| Order | Development evidence policy |
|---|---|
| City | Compare exact Laravel City enum values. An unknown applicant city requires review. An unknown policy ID invalidates the request. |
| GPA | Accept JSON numbers from 0 through 100. The minimum is inclusive. |
| Academic year | Use the six Laravel year codes mapped to integers 1 through 6, with inclusive minimum. |
| Commitment | Only a verified boolean qualifies. False fails a mandatory requirement. Null, omission and invalid answers require review. |
| Major | Compare normalized whole declarations against any required alternative. Use field only when major is absent. CV education cannot substitute. A mismatch requires review. |
| Mandatory keywords | Check every term against whole declared technical skills. Missing, ambiguous short alphabetic tokens and CV-only evidence require review. Explicit negation near a repeated declaration can also raise a conflict. |

These are conservative development defaults. The negation check works at text
segment granularity and can overflag unrelated terms or miss other phrasing.
Supply known conflicts explicitly. HR still owns evidence policy and terminology.
There is no alias registry, suggestion service or automatic learning.

The [assessment projection](../matching-service/app/services/assessment.py)
uses the same `evaluate_eligibility` comparisons as solve and check-lock.
Shadow decisions never enter the solver mask. Legacy omission of commitment
still passes that legacy gate. An explicit null from the updated Laravel path
keeps the old negative gate result for solve and check-lock. The assignment
warning flag for score or CV quality stays independent of pair state.

## Reproduce the handoff

Use Python 3.12 with the project dependencies and dev extra, PHP 8.5 with
Composer's lock file, SQLite in memory and qpdf. Start with both switches
off. The contract tests toggle them locally. Run from the repository root.

```sh
(cd matching-service && python -m pytest -q tests/integration/test_contracts.py)
(cd matching-service && python -m pytest -q && python -m tests.unit.test_golden_eval)
(
  cd backend
  export APP_KEY="base64:$(openssl rand -base64 32)" DB_CONNECTION=sqlite DB_DATABASE=:memory:
  php vendor/bin/phpunit --filter Matching --display-skipped
  php vendor/bin/phpunit --filter 'Tests\\Feature\\Matching'
  php vendor/bin/phpunit --filter ApplicantReuseTest
)
git diff --check e0c4649ecb141fb3e5094503577e56ce77856f41 HEAD
```

| Case | Executable evidence and expected result |
|---|---|
| B | `test_shadow_unknowns_survive_without_suggestions` checks four declarations at both vector extremes. All eight require review. |
| C | `test_shadow_evidence` keeps JavaScript, C++, ambiguous IT and negated claims from satisfying distinct requirements. |
| D | The same table exercises inclusive limits, zero, empty, unknown, null and false. `test_shadow_multiple_failures_and_score_warnings_are_independent` checks precedence and a separate low-completeness warning. |
| E | `test_shadow_complete_batch_precedence_and_permutations` compares all four pairs by ID and checks both keywords. The Phase 0 Laravel payload test keeps target majors and description outside hard rules. |
| H | `test_shadow_invalid_batch_never_returns_partial_success` rejects ten bad batches. The tests run without suggestion providers. |
| Missing evidence | `MatchingCvIngestionTest`, `MatchingAllocationTest` and `test_shadow_ingest_keeps_missing_declarations_separate_from_cv` preserve unknowns through ingestion and allocation. |
| Recovery | `test_shadow_is_read_only_and_disable_restores_contract` compares solve and lock bodies before, during and after enabling assessment and checks the authenticated route closes again. |

Use the PR verification table for tested revisions, observed counts and limitations.
