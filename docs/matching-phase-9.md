# Phase 9 · Capacity and recovery

**HOLD for Phase 10.** In the recorded run, the image's prior 256 MiB PHP budget
failed during generation. At a diagnostic 1,024 MiB, both all-qualified controls
filled 500 seats and the representative warm p95 was 12.445 seconds. A follow-up
commit raised `backend/php.ini` to `512M` (see [Follow-up limit change](#follow-up-512-mib-php-limit));
that change has not yet been re-verified in a live connected replay.

## Scope and prerequisites

Branch `codex/matching-phase-9-capacity` started at
[03e401b](https://github.com/Omqr25/SyriatelTMS/commit/03e401bdbd5176b3f47067a0bcc7141bca21d57e),
the verified remote main tip and merge of #254. The measured driver is
[3bac027](https://github.com/Omqr25/SyriatelTMS/commit/3bac0276438190ec49f487a6f0102f0c41078709).
[The browser and report revision](https://github.com/Omqr25/SyriatelTMS/commit/dfbcd6caeface244065dcd0014ad45f3197d10b3)
adds timing for scripted HR decisions.
[Reproduction commands, environment and measurement definitions](matching-phase-9/reproduction.md)
and [redacted results](matching-phase-9/results.json) accompany this report.

Verified first-parent merges #221, #228, #229, #236, #239, #247, #249, #251
and #254. [Phase 5](matching-phase-5.md) permits this early development
benchmark. [Phase 8C](matching-phase-8/independent-evaluation/README.md)
withdrew the candidate because it lost eleven top-three hits and seven
acceptable placements. Release remains on hold. Main keeps the production
control. Its ranking quality, the fixture registry and the hardware are
unapproved for pilot use.

Only test and documentation files changed during the benchmark. The follow-up
commit also updated `backend/php.ini` from `256M` to `512M`. The PHP fixture and worker are
in [backend/tests/Support](../backend/tests/Support/phase9.php), the driver
and probes in [tests/phase9](../matching-service/tests/phase9), and audit
tests in [test_phase9.py](../matching-service/tests/unit/test_phase9.py).
No application logic, API contract, database schema, deployment flags,
admission decisions or UI strings changed. Existing English and Arabic
translations were exercised. No production rollout or Phase 10 work.

The approved scope was synthetic load testing. The local stack used
`hybrid-v1` (35/15/20/20/10, inclusive 0.45), `shadow-v2`, the digest-checked
`test-v1` registry and offline BAAI/bge-m3 at
`5617a9f61b028005a4858fdac845db406aefb181`. Test-only shadow and review
allowlisting were enabled. Suggestions were enabled for the separate
on-demand measurement. Allocation uses reviewed local explanations and
no external model. A new test registry digest was injected only in the
final fault case.

## Indexing and assessment

| Check | Expected | Observed | Result |
| --- | --- | --- | --- |
| Pinned cold start | Verified revision, 1,024 dimensions and ready | 18.29 s for indexing, 12.24 s for a fresh allocation process | Pass |
| CV ingestion | 500 completed documents | 500/500. Service median 0.906 s, p95 3.179 s, worst 11.720 s, sum 604.04 s | Pass |
| Position indexing | 30 completed positions | 30/30. Service median 0.348 s, p95 0.446 s, worst 0.448 s, sum 10.74 s | Pass |
| Queue drain | No failed or lost indexing jobs | 530 jobs and 530 requests in 632.49 s, 6,309 worker queries, 18,686,149 request bytes | Pass |
| Reviewed assessment | Complete 500 × 30 product | 15,000 pairs in 10.31 s, 1.84 s at FastAPI, 15,033 worker queries, 34,878,228 request bytes | Pass |
| HR and supervisor | Only HR can access the review workflow | Authenticated HR operated the cycle. Supervisor received 403 on the runs endpoint | Pass |

The 500 generated DOCX files use short repeated templates. Indexing shared
the CPU with regressions, browser checks and fixture rehearsals on another
database. Those rehearsals are excluded from the allocation series. The
service was restarted after indexing. Cold means a fresh process with
cached weights on disk. The model download is excluded. One assessment
was reused across the 21 measured allocations. No human reviewer time was
collected. These samples cannot establish staffing effort or matching
accuracy.

## Representative allocation

All 21 generations returned OPTIMAL with objective and upper bound 4,104,288.
Each had 13,086 qualifying edges and 1,914 GPA failures. Of the 500 applicants,
468 received a placement. All 32 without placements had a GPA below the
lowest minimum of 70. No capacity or threshold failures occurred. Every run
included 500 explanations and 453 score or CV warnings. These warnings
are separate from unresolved mandatory rules. This is one synthetic cohort
repeated, so the counts do not represent 10,500 different people.

| Stage, seconds | Cold | Warm median | Warm p95 | Warm worst |
| --- | ---: | ---: | ---: | ---: |
| Generation POST through worker exit | 12.122 | 11.447 | 12.445 | 12.522 |
| Laravel submission | 1.874 | 1.902 | 2.049 | 2.216 |
| Queue pickup | 0.307 | 0.234 | 0.355 | 0.359 |
| Worker execution | 9.975 | 9.418 | 10.311 | 10.340 |
| Snapshot | 1.948 | 2.014 | 2.213 | 2.740 |
| Serialization and request setup | 2.013 | 1.597 | 1.758 | 1.775 |
| Solve HTTP | 4.015 | 3.515 | 3.854 | 4.380 |
| Transfer and protocol overhead, estimated | 0.020 | 0.025 | 0.041 | 0.052 |
| FastAPI | 3.995 | 3.493 | 3.830 | 4.352 |
| Reviewed eligibility | 0.977 | 1.142 | 1.310 | 1.507 |
| Scoring | 0.130 | 0.114 | 0.131 | 0.149 |
| CP-SAT model construction | 0.132 | 0.126 | 0.152 | 0.180 |
| CP-SAT search | 0.548 | 0.520 | 0.573 | 0.588 |
| Explanations | 0.012 | 0.013 | 0.019 | 0.032 |
| Revalidation and persistence | 1.886 | 2.042 | 2.299 | 2.372 |
| Dashboard API, separate | 1.964 | 1.884 | 2.054 | 2.145 |

Each solve request was 45,774,498 bytes. The worker executed 555 queries
per generation. No normal request was throttled, retried or timed out
(0/21 each). The 10-second solver limit applies only to search. The
60-second solve HTTP and 1,800-second worker deadlines are distinct.
All three warm p95 values passed the proposed 80% margins of 8, 48
and 1,440 seconds. The web client's 30-second deadline applies to the
submission and read calls. No overall execution window was agreed with
operations.

The allocation worker peaked at 350.5 MiB in the PHP allocator and 427.1
MiB process RSS. The allocator peak was 34.2% of the diagnostic limit but
136.9% of the image's 256 MiB limit. Even assessment used 222.5 MiB
(86.9%). The Python allocation process peaked at 1,235.2 MiB RSS during
the warm series. There was no separate Python process cap. The shared
8 GiB host limit does not establish a deployment memory margin. Profile the full pair
history, payload and revalidation before any memory changes. Retain all
qualifying edges when profiling memory.

## Stress and review evidence

Each row below is a separate connected control with constructed vectors.
The total excludes assessment and dashboard reads. All seven solves
were OPTIMAL. The exact tie used 82.1% of the CP-SAT budget. A single
stress sample cannot estimate p95. Record this as a margin concern for
operations even though no assignment was lost.

| Input | Expected | Observed | Total s | CP-SAT s | Result |
| --- | --- | --- | ---: | ---: | --- |
| 50 × 5, ten seats each | Fill 50 | 50 placed | 0.515 | 0.008 | Pass |
| Varied, all qualified | Fill 500 | 500 placed | 5.990 | 0.769 | Pass |
| Identical scores | Fill 500 | 500 placed, 500 near-tie warnings | 13.139 | 8.206 | Pass for coverage |
| Near ties | Preserve competition | 500 placed, 500 near-tie warnings | 8.184 | 3.272 | Pass |
| One in five below GPA minimum | Only 400 can compete | 400 placed, 100 all ineligible | 5.758 | 0.538 | Pass |
| 360 seats | Only 140 excluded by capacity | 360 placed, 140 capacity full | 5.307 | 0.620 | Pass |
| One checked placement lock | Honor lock within capacity | 500 placed including the checked lock | 5.438 | 0.686 | Pass |

All 500 unfamiliar degrees remained visible, with 15,000 unresolved pairs
and 15,000 open rules after a 4.29-second assessment. Generating before and
after suggestion retrieval returned `409 reviews_pending`. First and cached
suggestions took 2.749 and 0.279 seconds via Laravel, including 2.466 and
0.003 seconds in FastAPI. The client deadline is four seconds. The server
used the pinned model. Python RSS reached 2,285,612 KiB during suggestion
retrieval. Two calls cannot establish a suggestion latency percentile.

| Live Chromium check | Expected | Observed | Result |
| --- | --- | --- | --- |
| English desktop and Arabic mobile RTL, failed overview with pending CVs | Show failure and accept keyboard retry. Keep generation disabled | Alert and Enter retry restored the pending guard in 5.82 s and 4.97 s | Pass |
| Load latest 500-person result | Show solver status, scoring version and available generation | Visible in 5.39 s and 4.03 s | Pass |
| Load unresolved cycle | Show review requirement and disable generation | Visible in 3.32 s and 2.93 s | Pass |
| Two scripted decision paths | Each changes one pair and no seat. No approval by similarity | Queue opened in 1.46 s and 1.40 s. Inspect through confirmed decline took 1.75 s and 1.70 s. 14,998 rules remained open, two declined, generation still returned 409 | Pass |
| Human review effort | Observe time with actual HR staff | No authorized reviewers or staffing observations. Script time omits thinking and evidence gathering | Unverified |

Two browser selectors required correction during verification. The retry
alert includes button text and the review dialog contains a separate
terminology rationale. The [corrected test](https://github.com/Omqr25/SyriatelTMS/commit/c3e178d33e9957e6c99a93087a7ad6f10ff651d7)
uses the localized decision reason. The failed selector attempt saved zero
decisions. The browser check was rerun, then recovery continued from the
same fixtures. No warm observations were discarded or repeated.

## Failure and recovery observations

The matching job overrides the CLI's three tries with two attempts,
30-second backoff and failure on worker timeout. Each solve allows three
HTTP attempts with a 500 ms delay. The database queue lease is 1,890 seconds.
Only the reservation timestamp on a disposable copy or the deliberately
killed job was aged. The tests did not wait 31½ minutes for natural expiry.

| Injection | Expected | Observed | Result |
| --- | --- | --- | --- |
| Duplicate POST before pickup | One accepted run | 202 then 409 `run_in_progress`, one job and 50 results | Pass |
| Kill worker after running transition | No false success, recover existing job | SIGKILL, active with zero results. Attempt two completed the same run with 50 results | Pass |
| 61-second service delay | Active during failure, retry only once | Active at five seconds. First 60-second deadline expired. Two HTTP attempts, 61.13 s combined, 50 results and one completed run | Pass |
| One CV pending after enqueue | Refuse both generation paths | Failed `applications_pending` before solve with zero rows. Direct retry returned 409. Restoring completed status allowed 50 results | Pass |
| Change registry digest after enqueue | Require fresh assessment | Failed `review_stale` before solve with zero rows. New request returned 409. Reassessment then generation produced 50 results | Pass |
| Uninstrumented assessment at 256 MiB | Complete within 80% memory margin | Completed. Instrumented assessment exceeded the margin | Fail for margin |
| Uninstrumented generation at 256 MiB | Complete with no exhaustion | PHP exhausted memory and exited 255. Run still running with its first reservation and zero result rows | Fail |

The main test database contained **33 completed runs, all OPTIMAL, zero
FEASIBLE**, and the two expected failed runs. All 13,800 result rows
reconciled to 12,888 placements and 912 unassigned. No qualifying free
seat accompanied a capacity reason. No duplicate applicant, excess seat,
admission change, unexpected eligibility failure, or below-threshold
placement was found. The 21 representative runs also preserved every
individual placement. The matching queue drained with zero failed jobs.
The 33 default-queue jobs remained isolated. External delivery was outside
this test. Separate rehearsal and limit databases are excluded from totals.

### Memory recovery and remaining gates

On a separate copy of the interrupted job, aging the lease and running
the second attempt with 1,024 MiB completed one run with 500 results.
Every position and unassigned reason matched the cold run. The failed
copy remained untouched. The [recovery and reporting revision](https://github.com/Omqr25/SyriatelTMS/commit/a38b7ba3001e42101fa77e833e9b18ac1e5c12de)
contains this check. Peak service RSS across all observations, including
the separate recovery replay, was 2,399,252 KiB. There were no cgroup OOM
kills. PHP enforced its own limit. The higher diagnostic cap is not an
approved deployment change.

| Release criterion | Verdict | Evidence or outstanding decision |
| --- | --- | --- |
| Phase 5 prerequisite and early benchmark | Pass | Development GO on merged code and a complete connected series |
| Approved Phase 8 candidate and target hardware | Open | The withdrawn 8B candidate was excluded. Repeat on an approved release and intended hardware |
| Agreed execution window | Open | No operations-approved window supplied. Local warm p95 was 12.445 s |
| No unplanned timeout or OOM at intended settings | Fail | No normal timeout, but the image-limit worker failed before writing results |
| No duplicates, excess seats or false capacity | Pass | Zero across all 33 completed main-series runs |
| Both all-qualified controls fill all seats | Pass | 500/500 in each |
| Solver status and solution quality | Pass | 33 OPTIMAL, 0 FEASIBLE, no incumbent gap. This concerns the solver objective only |
| 80% latency and memory headroom | Fail | Representative time margins passed. PHP missed its memory margin and the single tie search exceeded eight seconds. Operations has not accepted either risk |
| Connected recovery | Pass in isolation | Duplicate, kill, service delay, pending CV and registry changes exercised. Lease expiry accelerated and failed memory replay recovered only with a larger budget |
| Reviewer effort | Open | Actual HR time unavailable |

## Regression evidence

See the [commands and isolated database settings](matching-phase-9/reproduction.md#release-regression-commands).
The unit and feature suites use fixture encoders, HTTP and queue fakes or
mocked frontend clients where specified in those suites. The connected
benchmark uses real processes. The browser network failure and service delay
are intentional faults.

| Check and input | Expected | Observation | Result |
| --- | --- | --- | --- |
| Python including solve, check-lock, approved terms, unknowns, precedence and 13 seats | No regressions | 666 tests and 4 subtests passed | Pass |
| Phase 9 unit probes | Reject missing, duplicate, over-capacity, unsupported, unlocked and below-threshold results. Verify quantiles and an independent seat optimum | 12 passed | Pass |
| Offline 24 × 6 golden | Preserve rank, placement and reason labels | Top-1 and top-3 each 19/19, MRR 1, acceptable 18/18, coverage 18/19, reasons 5/5 | Pass |
| Pinned real 24 × 6 golden | Same original regression | Top-1 and top-3 each 19/19, MRR 1, acceptable 18/18, coverage 18/19, reasons 5/5 | Pass |
| Laravel Matching, SQLite | Portable tests pass | 61 passed, 961 assertions. Three MySQL-only skips exercised below | Pass |
| Disposable MySQL matching features | Contracts, permissions, review, lock and generation safeguards | 57 passed, 873 assertions | Pass |
| MySQL review and registry publication races | Each conflict has one winner | 2 passed, 25 assertions | Pass |
| MySQL attendance race selected by Matching | No duplicate outbox record | 1 passed, 12 assertions | Pass |
| MySQL matching audit | Audit behavior preserved | 2 passed, 36 assertions | Pass |
| Clean npm install, Matching and build | Bilingual UI and production build succeed | 31 tests passed. Build passed with a chunk-size warning above 500 kB | Pass |
| Ruff, PHP lint, Pint and Git whitespace | No errors in added code or diff | Clean | Pass |

### Follow-up: 512 MiB PHP limit

`backend/php.ini` was updated from `memory_limit = 256M` to `memory_limit = 512M`
after the benchmark run. Both `backend/Dockerfile` and `backend/Dockerfile.railway`
copy this file to `/usr/local/etc/php/conf.d/uploads.ini`, so it covers the
matching queue worker as well as the matching web endpoints (`AllocationRuns::queue()`
and `MatchingAssessments::queue()`) that call `MatchingInputs::capture()`.
Explicitly capped child/worker paths (`UploadValidator`, `EnglishScoreWorkbook`,
`CertificatePackageBuild` and `WorkCertificates`) keep their own `256M` limit in
PHP code.

The archived measurements in [`results.json`](matching-phase-9/results.json)
were left unchanged as historical evidence from the `256M`/`1024M` runs. Against
`512M`, the recorded PHP allocator peaks drop to `222.5 / 512 = 43.5%`
(assessment) and `350.5 / 512 = 68.5%` (generation), both below the 80% margin
(`409.6 MiB`), though matching worker process RSS peaked at `427.1 MiB` (`83.4%`
of `512 MiB`). No fresh connected `512M` replay was executed when updating
`backend/php.ini` because PHP and a running Docker daemon were unavailable in
that environment.

Operational caveats remaining for `512M`:
- Non-Docker hosts running `sh start-worker.sh matching` directly do not load
  `backend/php.ini` automatically and must configure `memory_limit=512M`.
- `backend/Dockerfile.railway` leaves backgrounded workers unsupervised; if
  Laravel's default `--memory=128` between-job recycle threshold exits the
  matching worker after a heavy job, the container will not restart it.
- Container/cgroup limits must stay comfortably above `512 MiB` to cover the
  `427.1 MiB` worker RSS plus concurrent processes.

## Decision

Keep rollout paused. Engineering should verify the `512M` setting with a fresh
connected replay and profile the overlapping PHP copies of assessment evidence,
embeddings and serialized requests. Operations must set the execution window,
review memory and tie headroom, and confirm the real worker and service limits.
Repeat the full series with the approved model, policy, scoring settings,
database and deployment hardware. Collect observed HR time on approved cases.
Preserve the full graph and every mandatory review.

**HOLD.** Continue Phase 9 capacity work only. Phase 10 is unsafe until the
`512M` replay passes on target hardware, Phase 8 release approval is granted,
and the remaining operations gates are closed.
