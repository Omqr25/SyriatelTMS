# Phase 10 verification and handoff

Branch `codex/matching-phase-10-pilot` starts at
[03e401b](https://github.com/Omqr25/SyriatelTMS/commit/03e401bdbd5176b3f47067a0bcc7141bca21d57e),
the remote main tip checked before edits. Phases 0–7 are present through
merges #221, #228, #229, #236, #239, #247, #249 and #251 for development.
The [Phase 8C release HOLD](../matching-phase-8/independent-evaluation/README.md)
is merged in #254. The [Phase 9 HOLD](https://github.com/Omqr25/SyriatelTMS/blob/869a7eb9f134359ab63adf0c7c1673a12bb4a091/docs/matching-phase-9.md)
is on a separate branch based on the same main. Its five additional commits
contain benchmark support, tests and reports, with no application changes.
Neither release prerequisite passed. No earlier phase was modified.

Tested checker commit `3b5e2e64bd862afefd9d9228f28ec7b9653b99ed` adds
[the offline tool](../../matching-service/tools/pilot_cycle.py),
[39 tests](../../matching-service/tests/unit/test_pilot_cycle.py) and
[one fabricated worksheet](synthetic.json). Remaining changes are the
[runbook](../matching-phase-10.md), [monitoring instructions and bilingual HR card](monitoring.md),
this record and a [guide link](../../backend/docs/matching.md). Application,
service, workers, UI and database contracts, migrations, permissions,
translations in the UI, flags, model and registry are unchanged. The PR
contains the final documentation revision and link.

## Reproduce the regressions

Use an isolated checkout with no application env file or cached configuration.
Use Python 3.12.14 with the [CPU dependencies](../matching-phase-8/real-model/README.md#reproduce-the-runs)
and dev extra. Observed FastAPI 0.168.4, Pydantic 2.14.4, Uvicorn 0.58.0,
Torch 2.8.0+cpu, sentence-transformers 6.3.0 and OR-Tools 9.15.6755.
Use the [sealed model inventory](../../matching-service/tests/phase8c/checkpoint.json)
at BAAI/bge-m3 revision `5617a9f61b028005a4858fdac845db406aefb181`
in a private offline cache. Do not replay the Phase 8 holdout.

```sh
cd matching-service
export HF_HUB_OFFLINE=1 TOKENIZERS_PARALLELISM=false
export OMP_NUM_THREADS=1 MKL_NUM_THREADS=1 OPENBLAS_NUM_THREADS=1 PYTHONHASHSEED=0
python -m pytest -q
python -m pytest -q tests/unit/test_pilot_cycle.py
python -m tools.pilot_cycle < ../docs/matching-phase-10/synthetic.json
python -m tests.unit.test_golden_eval
python -c 'from tests.phase8c.seal import verify_config,verify_checkpoint; verify_checkpoint(verify_config())'
python -m tests.unit.test_golden_eval --model BAAI/bge-m3
ruff check tools/pilot_cycle.py tests/unit/test_pilot_cycle.py
ruff format --check tools/pilot_cycle.py tests/unit/test_pilot_cycle.py
```

From the repository root use PHP 8.5.14, qpdf 12.2.0 with `QPDF_BINARY`
set to the executable, Laravel 13.47.0, PHPUnit 12.5.49 and Node 24.22.3.
Follow [Phase 3's guarded MySQL commands](../matching-phase-3.md#reproduce-checks)
on MySQL 8.4.13 with a fresh disposable schema per suite and correct server
UUID. For the empty upgrade schema only, use `php artisan migrate --force`,
`php artisan migrate:rollback --step=3 --force`, then migrate again.
This includes the terminology migration and both later plan migrations.

```sh
(
  cd backend
  composer install --no-progress --no-interaction
  export APP_KEY="base64:$(openssl rand -base64 32)" DB_CONNECTION=sqlite DB_DATABASE=:memory:
  php vendor/bin/phpunit --filter Matching --display-skipped
)
(cd frontend/main && npm ci --no-audit --no-fund && npm test -- Matching --maxWorkers=1 && npm run build)
git diff --check origin/main HEAD
```

| Check | Expected | Observed aggregate evidence | Result |
| --- | --- | --- | --- |
| Python including solve, check-lock, aliases, precedence, scope and 13 seats | Baseline plus checker | 654 baseline, 693 with checker and four subtests | Pass |
| Worksheet example | Counts balance, no release verdict | 66 in scope, 60 completed, 180 pairs, 24 cases, 45 assigned, 15 unassigned. Sign-off required | Pass |
| Worksheet negative controls | Reject bad totals, incomplete review and six incident types. Suppress small cells and invalid input | 39/39 focused tests including the example. No input echo | Pass |
| Offline 24 × 6 golden | Preserve labelled rankings and reasons | 19/19 top one and three, MRR 1, 18/18 acceptable, 18/19 coverage, 5/5 reasons | Pass |
| Pinned 24 × 6 golden | Inventory and same regression | Inventory verified. Same five metrics as offline | Pass |
| Laravel SQLite | All portable Matching checks | 61 passed, 961 assertions. Three MySQL-only skips exercised below | Pass |
| MySQL matching features | Preserve permissions and contracts | 57 passed, 873 assertions | Pass |
| MySQL concurrent review and publication | One winner each | 2 passed, 25 assertions | Pass |
| MySQL attendance race selected by filter | One notification | 1 passed, 12 assertions | Pass |
| MySQL matching audit | Preserve audit scope | 2 passed, 36 assertions | Pass |
| Disposable migration reversal and reapplication | Clean schema restored | All three steps passed | Pass |
| Clean frontend install, Vitest 4.1.12 and Vite 6.4.5 | Matching tests and build | 31 passed, build passed with large chunk warning | Pass |
| Ruff and Git whitespace | No errors | Clean on changed files | Pass |

Python contract fixtures use test encoders. Laravel features use HTTP and
queue fakes and frontend tests mock API clients. These results include
overlapping coverage and should not be added together as independent trials.

## Connected local rehearsal

Used the unchanged application from `03e401b` in a private copy with just the
[Phase 9 stage utilities](https://github.com/Omqr25/SyriatelTMS/tree/869a7eb9f134359ab63adf0c7c1673a12bb4a091/matching-service/tests/phase9)
and [PHP fixture and worker](https://github.com/Omqr25/SyriatelTMS/blob/869a7eb9f134359ab63adf0c7c1673a12bb4a091/backend/tests/Support/phase9.php)
added outside the PR. Debian 13 host processes, no deployment images.
Playwright 1.66.1, Chromium 156.0.8078.79, SQLite, database queue, local
shared secret and no external LLM or mail delivery. Testing environment,
shadow and suggestions switches on, isolated allowlist from the fixture,
`shadow-v2`, `test-v1`, `hybrid-v1` 35/15/20/20/10, threshold 0.45,
10 s solver budget, 60 s client timeout, 1,800 s run timeout. PHP used
the harness's diagnostic **1,024 MiB** cap. The pinned encoder loaded and
passed readiness. These seeded controls used precomputed 1,024-dimensional
vectors. No inference quality or capacity conclusion follows from them.

In a clean private copy with those utilities use the
[stage setup](https://github.com/Omqr25/SyriatelTMS/blob/869a7eb9f134359ab63adf0c7c1673a12bb4a091/docs/matching-phase-9/reproduction.md)
with a new absolute `B` outside Git. Substitute the following small seed for
the large prepare and ingestion steps. Run service, web and Vite in separate
shells. Use the same offline settings as above.

```sh
# matching-service
python -c 'from tests.phase9.stage import *; configure(Path(os.environ["B"]),True); seed("small",fresh=True)'
python -m tests.phase9.service "$B"
python -m tests.phase9.stage web "$B"
# frontend/main
VITE_API_URL=http://127.0.0.1:8515/api/v1 npm run dev -- --host 127.0.0.1 --port 5182 --strictPort
```

Use the stage's authenticated Benchmark client, `configure` and `work()`
in a separate shell. Take offline SQLite backups with the backup API at
quiescent boundaries. Keep secrets and scenario details out of logs.
The following rows are the redacted record of manual drill actions.

| Action and input | Expected | Observed | Result |
| --- | --- | --- | --- |
| GET /ready and try supervisor access to matching runs | Pinned model ready, wrong role denied | 200 after startup, supervisor 403 | Pass |
| Back up seeded DB, mark one CV pending, run `python -m tests.phase9.browser "$B" pending` and try HR generation | Loading failure, disabled generation, keyboard retry, pending guard in both languages | Induced timeout and Enter retry passed in EN desktop and AR mobile RTL. POST returned 409 | Pass |
| Restore the backup and check integrity. Request a run before assessment | No pending edit survives, no bypass | Integrity OK, assessment required | Pass |
| Assess 50 × 5, run worker, lock first applicant to last position, enqueue twice and process once | 250 eligible pairs, no duplicate, seat limits and lock retained | Second submit blocked, OPTIMAL 50/50 unique, max 10 per role, unchanged admissions | Pass |
| Back up history, enqueue again, restart web and worker with review-only true | No completed result for paused job, reviews available | Active conflict first. Worker failed queued run with generation paused, zero results. Next submit 409, 250 pairs readable | Pass |
| Restore test configuration, submit fresh run and drain. Compare history and placements | Identical replay, immutable history | 50/50 identical including lock. Zero missing or altered prior run, result or pair rows versus backup | Pass |
| Run `python -m tests.phase9.browser "$B" results` after completion | English and Arabic solver and version display | Both passed. An earlier probe while the second job was queued timed out looking for completed results | Pass after completion |
| Seed another small cycle, set one invented major, assess, decline five cases, request exception | Review blocks first. Require fresh confirmation and reason | Five actionable rules. Generation 409, lock warning 409, absent reason 422. Confirmed exception retained in completed 50-row run | Pass |
| Reopen and decline again | Reblock, invalidate old lock, preserve history | Pending then stale lock conflicts, historical reason preserved | Pass |
| Reconcile both cycles | No stranded work | 500 pairs, three OPTIMAL runs, 150 results, one intentionally failed run, zero waiting matching jobs and zero failed queue jobs | Pass |

The drill client initially read the version outside the nested case and
expected the pause conflict ahead of the active run conflict. Both probes
were corrected without changing the product. No live backup, real storage
restore, target-stack promotion, real-data comparison or sign-off occurred.

## Acceptance and next action

| Criterion | Status |
| --- | --- |
| Approved release quality | **Fail**. Both document ranking arms missed the top-three target. |
| Approved deployment capacity | **Fail**. Generation exhausted the image memory limit. |
| Named owner, reviewer coverage and reviewed deployment plan | **Open**. Requires accountable people and change approval. |
| Approved pins, compatible production contract and target recovery | **Open**. Local checks only. Test-only guards retained. |
| Independent HR shadow comparison | **Open**. No authorized cohort or labels for a pilot. |
| First cycle inspections, regression triage and monitoring | **Open**. Worksheet and procedure tested with synthetic inputs only. |
| HR and operations reconciliation, workload, accuracy, recovery and next named cycle | **Open**. No signatures. |

**HOLD.** Resolve the Phase 8 and 9 release gates and obtain owner review
before any pilot. No expansion or unattended placement is authorized.
