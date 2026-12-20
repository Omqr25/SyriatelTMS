# Phase 2 · Bilingual terminology in shadow mode

[Phase 0](matching-phase-0.md) and [Phase 1](matching-phase-1.md) merged in
[#221](https://github.com/Omqr25/SyriatelTMS/pull/221) and
[#228](https://github.com/Omqr25/SyriatelTMS/pull/228). Main at
`d48f5e23aa407c6d8f76b0457c941b8ee95e3729` reproduced 138/138 HTTP contracts.
With identical unit vectors, AI against Artificial Intelligence still gives
a legacy lock warning at 1.0 and a shadow-v1 review. The new pinned shadow
comparison gives an eligible major and no warning for that rule.

## Fixture scope

[The test-v1 registry](../matching-service/app/data/terminology.test-v1.json)
is a development fixture. Every approval applies only to synthetic tests.
HR has not approved any entry for use with applicants. HR owns decisions
about exact equivalents, ambiguous terms, evidence and closed lists.

| ID | English | Arabic | Basis for the sample |
|---|---|---|---|
| major.ai | Artificial Intelligence | الذكاء الاصطناعي | Roadmap case A plus an explicit bilingual label |
| major.ml | Machine Learning | تعلم الآلة | [AWS terminology](https://aws.amazon.com/ar/what-is/machine-learning/), distinct from AI |
| major.it | Information Technology | تكنولوجيا المعلومات | [AWS terminology](https://aws.amazon.com/ar/what-is/it-infrastructure/), IT only as a whole major |
| skill.python | Python | بايثون | [Python documentation](https://docs.python.org/3/) and existing Arabic parser fixtures |
| skill.javascript | JavaScript | جافا سكريبت | [MDN](https://developer.mozilla.org/en-US/docs/Web/JavaScript) and [AWS](https://aws.amazon.com/ar/what-is/javascript/), distinct from Java |

The [Python loader](../matching-service/app/services/terminology.py) validates
the complete snapshot on each request. Stable IDs include their domain.
Each concept has a positive revision, both display labels, explicit aliases,
test-only scope and approved or draft status. Draft entries never resolve.
Keep the original labels. Normalize both inputs with the shared Unicode,
Arabic, whitespace and case rules. Preserve punctuation. Conflicting active
labels within a domain invalidate the snapshot, including collisions after
normalization. A mixed declaration like AI/ML stays unresolved.

## Read-only comparison

Use the existing internal API key, synthetic records and an isolated development
service. Set `ELIGIBILITY_SHADOW_ENABLED=true` on FastAPI and on any Laravel
process preparing the inputs. The default is off. Use `APP_ENV=development`,
`local`, `test` or `testing` on FastAPI. The production Compose configuration
blocks the fixture even with shadow enabled. Keep the existing authorization,
program scope, CV readiness and model compatibility checks. Never log the body.

Send the following pins together on both requests. See the
[typed contract](../matching-service/app/schemas/assessment.py).

```json
{"policy_version": "shadow-v2", "registry_version": "test-v1"}
```

* POST `/api/v1/allocations/assess` with the pins and the same candidates and
  positions as shadow-v1. Supply constraints explicitly. Every pair carries
  both versions. A matched terminology rule includes `match_method=registry`
  and the stable `concept_id`. Original spellings stay in the source records.
* POST `/api/v1/allocations/check-lock` with both pins, one candidate, one position
  and weights (an empty object selects the defaults). The preview returns
  the same pair, confirmed `failed_rules`, separate `review_rules` and a score.
  A review still requires attention even with no confirmed failures. This
  comparison cannot authorize a lock. Laravel's existing confirmation, reason,
  freshness and capacity checks continue on the ordinary contract.
* Missing credentials return 401. Disabled or out-of-scope previews return
  404. Missing or mismatched pins on the versioned request return 422.
  A missing or invalid snapshot returns 503 with `invalid_terminology_registry`.
  Stop the comparison on error. Never substitute an empty assessment.
* Ordinary check-lock and solve have no pins. Solve rejects the new fields.
  No review writes, placement changes, migrations, new UI messages, external
  providers or embedding changes are involved.

## Decision and scoring rules

Use the declared major, falling back to field only if absent. Any approved
alternative suffices. Each mandatory keyword requires a whole declared
technical skill. Keep a separate result for every original keyword index.
Unlisted labels, even identical ones, require review. Related majors stay
distinct. Missing or contradictory evidence requires review. Confirmed
failures such as insufficient GPA still determine the primary reason.

Prose cannot establish a mandatory skill. Negation in the same segment as
any spelling can contradict a declaration. This conservative English and
Arabic check can miss phrasing or flag unrelated statements. Use the
existing explicit conflict field for known contradictions.

The preview scores lexical skills separately. Long labels use token boundaries
in skill and experience evidence. Academic declarations and education text
are excluded. Short alphabetic aliases such as JS require an approved whole
skill declaration. Unlisted longer terms retain literal lexical comparison.
Deduplicate approved concepts before computing coverage. If a concept appears
in both lists, count it once in required skills. Empty facets use existing
weight renormalization. Default weights remain 35/15/20/20/10 percent,
the placement threshold remains 0.45 and the configured model remains
BAAI/bge-m3. No shadow state enters a solver mask.

## Reproduce and recover

Use the [Phase 1 development dependencies](matching-phase-1.md#reproduce-the-handoff).
Run from the repository root with both switches off. HTTP tests toggle them
locally. The PR verification table records results for the tested commit.

```sh
(
  cd matching-service
  python -m pytest -q tests/integration/test_contracts.py tests/unit/test_terminology.py tests/unit/test_scorer.py
  python -m pytest -q
  python -m tests.unit.test_golden_eval
)
(
  cd backend
  export APP_KEY="base64:$(openssl rand -base64 32)" DB_CONNECTION=sqlite DB_DATABASE=:memory:
  php vendor/bin/phpunit --filter Matching --display-skipped
  php vendor/bin/phpunit --filter 'Tests\\Feature\\Matching'
)
git diff --check d48f5e2 HEAD
```

For MySQL use separate disposable databases per suite, following the
[isolated database guard](../backend/tests/Support/IsolatedTestDatabase.php).
The attendance concurrency test selected by the broad filter commits data.
Run it separately on a migrated database with performance schema read access
and `RUN_MYSQL_ATTENDANCE_CONCURRENCY=1`. The security audit foundation
test creates its own table and needs an empty database.

To recover, stop comparisons, restore the last validated service and matching
registry file together, discard derived previews and rerun the full batch.
There are no persisted assessments or caches. The recovery test removes
AI and JS from a temporary copy, observes both reviews, restores the validated
bytes and rechecks eligibility and score. If no validated snapshot is available,
explicitly use shadow-v1 without a registry pin for three-state review.
Never treat a legacy rejection as a resolution. Disable the shadow switch
and restart affected processes to close the experiment.
