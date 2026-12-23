# Reproduce the Phase 9 capacity check

Use an isolated Linux checkout with no application environment files, cached Laravel
configuration, running workers or real data. Keep ports 8512, 8515 and 5182 free.
Use a private directory outside the repository. The runner creates its own SQLite
database, secret keys, synthetic users, DOCX files and queue. Do not point it at
an existing service, storage volume or production database. Never publish that
directory, raw HTTP bodies, screenshots or process logs.

## Software and hardware

The observation host ran Debian 13 x86-64 on an Intel Xeon Platinum 8573C,
three visible logical processors, a two-CPU quota, 8 GiB cgroup memory, no
GPU and no swap. All processes ran on the host. No deployment image was used.
Use PHP CLI 8.5.14 with PCNTL, PDO SQLite 3.46.1, PDO MySQL, Composer lock
(Laravel 13.47.0 and PHPUnit 12.5.49), qpdf 12.2.0, Node 24.22.3, npm 11.19.1,
Vitest 4.1.12, Vite 6.4.5 and Chromium 156.0.8078.79 at `/usr/bin/chromium`.
MySQL Community Server 8.4.13 was used separately for database regressions.

Install the [Phase 8A CPU environment](../matching-phase-8/real-model/README.md#reproduce-the-runs)
using Python 3.12.14 and the exact BGE-M3 PyTorch files from the
[8C inventory](../../matching-service/tests/phase8c/checkpoint.json).
Keep the checkpoint on disk, outside Git. In addition to the revision directory
under `$HF_HOME/hub/models--BAAI--bge-m3/snapshots`, set that model's
`refs/main` file to the 40-character revision with no newline. The launcher
checks the inventory, weights, loaded model revision and dimension. No
Phase 8 holdout is evaluated.

```sh
# From the repository root
(cd backend && composer install --no-interaction --no-progress)
(cd frontend/main && npm ci --no-audit --no-fund)
cd matching-service
source .venv/bin/activate
uv pip install playwright==1.66.1 scipy==1.18.1 httpx==0.29.0 ruff==0.17.8
export HF_HUB_OFFLINE=1 HF_HUB_DISABLE_PROGRESS_BARS=1 TOKENIZERS_PARALLELISM=false
export OMP_NUM_THREADS=1 MKL_NUM_THREADS=1 OPENBLAS_NUM_THREADS=1 PYTHONHASHSEED=0
# Set HF_HOME to the private cache and B to a new absolute path in all shells.
python -m tests.phase9.stage prepare "$B"
```

## Connected series

Run the first three commands in separate terminals, the Python commands
from `matching-service/` in the environment above. Wait for `startup` before
ingestion. This uses Laravel's real web router, database queue, matching client
and jobs, and a single FastAPI process on loopback.

```sh
python -m tests.phase9.start "$B"
python -m tests.phase9.stage web "$B"
(cd ../frontend/main && VITE_API_URL=http://127.0.0.1:8515/api/v1 npm run dev -- --host 127.0.0.1 --port 5182 --strictPort)

# Run in a fourth terminal. During ingestion run the browser command in another shell.
python -m tests.phase9.stage ingest "$B"
python -m tests.phase9.browser "$B" pending

# After indexing finishes, stop only the FastAPI launcher and restart it.
python -m tests.phase9.start "$B"
# In the fourth terminal, after allocation-startup
python -m tests.phase9.run "$B"
python -m tests.phase9.limits "$B"
python -m tests.phase9.report "$B" > "$B/report.json"
```

Read the [aggregate evidence](results.json) alongside the [decision](../matching-phase-9.md).
The report rejects incomplete series. Stop the three local servers when done.
Use a new private directory for each repetition. A failed run is evidence.
Inspect its state before repeating it.

## What the checks cover

- [Fixture and worker](../../backend/tests/Support/phase9.php) and
  [stage setup](../../matching-service/tests/phase9/stage.py) use seed 90210
  for MT19937 and seed plus cycle offset for factory values. Random secrets,
  timestamps, UUIDs and DOCX package bytes can vary. Each of 500 profiles
  has a generated document, Python, SQL, a rotating topic, an English or Arabic
  declaration and GPA 68–99. Thirty positions span six topics, five GPA minima
  (70–74), full-time commitment and the AI major. Twenty have 17 seats and
  ten have 16. Minimum seats are zero. Local fallback extraction and reviewed
  explanations use no LLM. Three normalized 1,024-dimensional facets come from
  the real ingestion and position jobs.
- [Allocation driver](../../matching-service/tests/phase9/run.py) signs in as
  a supervisor and HR, checks denial, assesses all pairs, then submits one cold
  and twenty serial warm runs on one immutable assessment. The queued jobs
  use fresh PHP workers and the same warm model service. The first assessment
  and run include making SQLite backups for the image-limit replay. An HTTP 429
  waits for Retry-After once. The report counts generation throttles.
- The 50 × 5 and stress controls use constructed unit vectors padded to 1,024
  dimensions under the test server's model label. These isolate solver behavior.
  Varied angles range from 0 to 0.7143 radians, near ties from 0 to 0.05, and
  exact ties use zero. All other facets and lexical coverage are held equal
  across positions. Scarcity uses 12 seats each, partial eligibility gives
  every fifth applicant GPA 65, and the lock uses the checked HR API. The
  unresolved cohort uses an invented degree for all pairs. Request suggestions
  twice for one rule and verify both attempts leave generation blocked.
- [Service instrumentation](../../matching-service/tests/phase9/service.py)
  times scoring, evidence revalidation, model construction, CP-SAT search and
  explanations separately. The capacity check uses the full eligibility and
  score matrices before pruning against residual seats. For FEASIBLE solutions
  compare the scaled objective with a separate maximum-weight assignment over
  expanded seats after reserving locks. This audit applies only to these
  zero-minimum fixtures and eligible locks. It adds overhead to service time
  when invoked. Laravel results are checked independently for coverage, admission
  status, duplicates, evidence, score, locks, explanations and seat limits.
- The [browser check](../../matching-service/tests/phase9/browser.py) opens
  the actual HR matching tab in English desktop and Arabic mobile widths,
  checks direction, forces an overview network error during ingestion, retries
  with Enter and verifies generation is disabled. The main series also checks
  the completed results and the unresolved queue before registry invalidation.
  Browser time runs from navigation to a visible result or guard. Automated
  interaction cannot measure human review time. Separately, the runner opens
  the queue and records time from inspecting an open rule to saving a scripted
  decline in each language. The scripted scenario supplies a synthetic check
  of a distinct degree. Verify that exactly two rules changed and placement
  generation is still blocked.
- Use the small control for recovery. Submit a duplicate while queued. Kill the
  PHP child with SIGKILL after it enters running, check the absence of results,
  then age only its reservation past the 1,890-second lease and use the real
  retry path. Delay the first solve response 61 seconds, check the active run
  and require the 60-second HTTP deadline and a single retry. Change one CV
  to pending after enqueue, then separately inject a valid new registry digest
  in the isolated database. Verify both worker failure and API refusal, restore
  readiness or reassess, regenerate, and read the original failed history again.
  No publication, real applicant changes or production rollout occur.
- [Limit replay](../../matching-service/tests/phase9/limits.py) uses two
  disposable copies made just after submission. It runs the uninstrumented
  matching worker once on each with the 256 MiB limit from both Dockerfiles.
  The diagnostic series explicitly uses 1,024 MiB PHP and worker recycle
  settings to expose demand. The deployed queue command leaves Laravel's
  default 128 MiB between-job recycle threshold in place. That threshold
  cannot prevent an individual job from exhausting PHP memory. If the generation
  worker exhausts memory, preserve the failed database, make a new copy, age
  the single interrupted lease and retry with a 1,024 MiB budget. The driver
  compares every assignment and unassigned reason against the cold result.

## Timing conventions

All seconds are wall time. Total runs from generation POST through worker
exit. Dashboard API time covers overview and the first 50 results separately.
Pickup starts when the caller receives 202 and includes worker launch.
Snapshot covers input capture and reviewed payload assembly. Serialization
spans entry to the solve client through Laravel's request-sending event, so
it includes client setup. Request size is the actual outgoing entity length.
HTTP spans request sending through response receipt. Transport is that duration
less FastAPI handler time, including protocol, client and response transfer
overhead. The fault row also includes retry delay. Persistence includes final
revalidation, transaction, notification and job completion. Queries cover the
worker after bootstrap. PHP allocator peak and Linux process high-water RSS
are separate. Python RSS is cumulative for the service process. Warm median,
nearest-rank p95 (19th of 20) and maximum exclude all controls and faults.
Totals include overlapping substeps and should not be summed.

## Release regression commands

Use the same Python environment. Supply an absolute QPDF_BINARY when qpdf
is installed outside the system path. Keep benchmark variables out of these
shells.

```sh
# Repository root
(
  cd matching-service
  python -m pytest -q
  python -m pytest -q tests/unit/test_phase9.py
  python -m tests.unit.test_golden_eval
  python -m tests.unit.test_golden_eval --model BAAI/bge-m3
  ruff check tests/phase9 tests/unit/test_phase9.py
)
(
  cd backend
  export APP_KEY="base64:$(openssl rand -base64 32)" DB_CONNECTION=sqlite DB_DATABASE=:memory:
  php vendor/bin/phpunit --filter Matching --display-skipped
  php -l tests/Support/phase9.php
  php vendor/bin/pint --test tests/Support/phase9.php
)
(cd frontend/main && npm test -- Matching --maxWorkers=1 && npm run build)
git diff --check origin/main HEAD
```

Follow the [Phase 3 isolated test database guard](../matching-phase-3.md#reproduce-checks).
Use separate local schemas for the four suites with non-root credentials,
actual server UUID, PCNTL and SELECT on performance_schema. On this host
MySQL listened on 127.0.0.1 port 33316.

```sh
# backend, after exporting the guarded environment for each schema
php vendor/bin/phpunit --filter MatchingReviewConcurrencyTest
# Switch to the empty attendance schema
php artisan migrate --force -q
RUN_MYSQL_ATTENDANCE_CONCURRENCY=1 php vendor/bin/phpunit --filter test_conflicting_decisions_create_one_matching_notification_and_outbox_entry
# Switch to the empty audit schema
php vendor/bin/phpunit --filter 'SecurityAuditFoundationTest.*matching'
# Switch to the empty features schema
php vendor/bin/phpunit --filter 'Tests\\Feature\\Matching(?!ReviewConcurrency)'
```
