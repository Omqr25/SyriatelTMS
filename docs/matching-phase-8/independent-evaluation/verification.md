# Phase 8C verification and audit

## Branch, scope and environment

[PR #254](https://github.com/Omqr25/SyriatelTMS/pull/254) began this phase at
`7c2ef9c4d28ff842fa147acff4fed22a092b9f56`. The attached 8B report matched
the checked-in diagnosis byte for byte. Graphify was unavailable. Direct
inspection of the actual branch covered the Phase 5–8B protocols, generators,
diagnostic ledgers, split guards, real encoder, ingestion, review, scoring,
explanation and allocation paths. Main at `e929558`, rechecked at `9518354` after employability and homepage changes, has no matching-service
changes since the merge base. Its Railway worker startup, optional Laravel
bearer token and applicant UI changes were outside this test. No integration
of main, deployment, runtime configuration edits or changes to prior evidence.

The [protocol and code](https://github.com/Omqr25/SyriatelTMS/commit/a243e456d27475cd2478440060b13dadc58243aa)
precede the manifest commit [8640cc4](https://github.com/Omqr25/SyriatelTMS/commit/8640cc464472eccb855c57561b350010acc98061). All stages used Debian 13 on an AMD EPYC
9V74, a two-CPU quota, 8 GiB RAM and Python 3.12.14. Recreate the environment
with the [8A CPU installation](../real-model/README.md#reproduce-the-runs)
including Torch 2.8.0+cpu, Transformers 5.27.1, tokenizers 0.23.3,
huggingface-hub 2.8.0, PyMuPDF, PyMuPDF4LLM and pymupdf-layout 2.3,
onnxruntime 1.32.0, FastAPI 0.168.3, Pydantic 2.14.4, pytest 9.2.0 and
Uvicorn 0.58.0. SciPy 1.18.1 accompanied the model dependencies. Remaining
pins are in the manifest.

The checkpoint was absent locally. Downloaded the exact revision's PyTorch
files via HTTPS from Hugging Face, including both auxiliary heads, pooling and
tokenizer. Compared sizes and Git blob IDs or LFS SHA-256 against the [revision
inventory](https://huggingface.co/api/models/BAAI/bge-m3/revision/5617a9f61b028005a4858fdac845db406aefb181?blobs=true).
The [inventory subset](../../../matching-service/tests/phase8c/checkpoint.json)
excludes illustrations and ONNX. The runner checks these values again,
including the 2,271,145,830-byte PyTorch file, and verifies the revision
returned by the loaded encoder. Distinct unit-length 1,024-dimensional
embeddings of an English and an Arabic probe were required before reservation.

## Commands and checks

Use a private HF_HOME with the exact snapshot and no other files under its
revision directory. These checks do not score the reserved groups.

```sh
cd matching-service
unset EXTRACTION_LLM_BASE_URL
export HF_HUB_OFFLINE=1 HF_HUB_DISABLE_PROGRESS_BARS=1 TOKENIZERS_PARALLELISM=false
export OMP_NUM_THREADS=1 MKL_NUM_THREADS=1 OPENBLAS_NUM_THREADS=1 PYTHONHASHSEED=0
python -m pytest -q
python -m pytest -q tests/unit/test_phase8c.py
ruff check tests/phase8 tests/phase8b tests/phase8c tests/unit/test_phase8*.py
python -m tests.unit.test_golden_eval
python -m tests.unit.test_golden_eval --model BAAI/bge-m3
python -c 'from tests.phase8c.seal import verify_config,verify_checkpoint; verify_checkpoint(verify_config())'
```

| Check | Observed |
| --- | --- |
| Python | 654 tests and four subtests passed. The 11 new tests include a temporary end-to-end harness rehearsal with unrelated inputs, archive guards, exact ties, translation drift, paired denominators and suppression. |
| Golden regression | Offline and pinned BGE-M3 at defaults each had 19/19 at both ranks, MRR 1, 18/18 acceptable, 18/19 coverage and 5/5 expected non-placement reasons. |
| Contracts | All 68 approved ordered label combinations including identical labels, across 5 concepts. AI and Artificial Intelligence, Arabic forms, unknown and missing evidence, confirmed failures, locks and full reviewed solve. The 13-position case protects edges beyond 12. |
| Laravel on SQLite | 61 passed, 961 assertions and three MySQL-only skips covered separately. Includes status and pending-CV filters, invalid embeddings, stale review evidence, override confirmation and justification, admission and capacity. |
| MySQL 8.4.13 | 57 matching features (873 assertions), 2 review and publication races (25), attendance race (12), 2 matching audit tests (36). Fresh migration, terminology rollback and reapplication succeeded. |
| Frontend | 31 matching tests passed. Vite production build passed with a large-chunk warning. |
| Hygiene | Ruff and Git whitespace checks passed. |

Backend used PHP 8.5.14, the Composer lock, PHPUnit 12.5.49 and qpdf 12.2.0.
Run the [Phase 3 guarded commands](../../matching-phase-3.md#reproduce-checks)
with separate fresh local schemas per suite, actual disposable server UUID,
non-root credentials, PCNTL and permission to read performance_schema.
Use `--force` for the noninteractive migration checks on the disposable
schema with the Phase 7 terminology migration last. Initially the guest
upload test returned 422 on SQLite and MySQL because this machine lacks
`/usr/bin/qpdf`. Set `QPDF_BINARY` to the actual local executable and reran
both suites, using a fresh MySQL schema. No validator or limits changed.
Frontend used Node 24.22.3, Vitest 4.1.12 and Vite 6.4.5 in `frontend/main`
with `npm ci --no-audit --no-fund`, `npm test -- Matching --maxWorkers=1`
and `npm run build`. Check whitespace from the root with
`git diff --check 7c2ef9c HEAD`.

## Connected smoke check

Separately bootstrapped Laravel in testing mode and used its actual
MatchingServiceClient against loopback Uvicorn with a shared temporary API
key, test registry, shadow enabled and embedding loading disabled. This
transport check used precomputed vectors only. It contributes no model
accuracy observations. No browser, queue-to-database or shared staging run.

To reproduce, use the Phase 5 local service settings, one seat requiring
الذكاء الاصطناعي and GPA ≥70, with Go as a required scoring skill.
Send three synthetic candidates with Go listed in parsed skills. Use [1,0]
for skills and academic, [0,1] for practical for everyone and the role.
Use majors AI, ZZQ, AI and GPAs 80, 81, 60 in that order. Assess with
`shadow-v2` and `test-v1`, then solve with the original pairs, aligned
resolution lists, an empty locked_overrides list and a 64-hex snapshot.
The initial smoke request omitted the required empty lock list and was
corrected before testing the review block. With the complete payload the
three states were eligible, needs_review and ineligible. Null decisions
blocked solve (422). Approving the second major allowed that candidate to
win the tied seat. Declining it gave the first candidate the seat. Both
solves were OPTIMAL with three explanations and matching snapshot echoes.
The GPA failure stayed excluded.

## One-shot evidence

The historical execution sequence was `python -m tests.phase8c.seal`
on the clean code commit, followed by committing only the manifest and
summary, then `python -m tests.phase8c.run` on that clean seal commit.
The latter requires the exact parent and file list, rechecks identities,
rebuilds the files and compares their fingerprints, then exclusively creates
the exposure marker before scoring. The guard prevents ordinary accidental
replay in this checkout. Git history is the durable record across clones.

**All groups in the manifest are exposed.** Do not remove markers, change
labels or recreate this holdout to evaluate a correction. For a new claim
use newly authored scenarios, new labels and a separate reviewed archive.
Review this result without inference using the committed JSON and case
ledger. Check the synthetic source and reference seal from `matching-service`
with the same dependencies.

```sh
python - <<'PY'
import json
from tests.phase8c import seal
m = json.loads((seal.OUT / "manifest.json").read_text())
assert m["sha256"] == seal.identity(*seal.dataset())
assert seal.digest(json.loads((seal.OUT / "cohort-summary.json").read_text())) == m["summary_sha256"]
for name in ("control", "candidate"):
    r = json.loads((seal.OUT / (name + "-results.json")).read_text())
    assert r["manifest"] == seal.digest(m)
PY
```

## Execution record

The first download watcher checked the completion log before the weights
hash had been written. After verification, the real golden command ran
successfully. No Phase 8C case was scored during setup. The only fresh
invocation completed normally. The alternative-optimum checks use the
same recorded inputs and scores. The table defect reproduction uses a
throwaway case. No fresh cohort replay or post-exposure label change.

A separate read-only reconciliation checked 1,200 ledger rows against the
references and both scoring configurations, including descending score order,
component reconstruction, inclusive survivors, identical ingestion hashes,
reviewed permissions, seats, placement precision, coverage and rank counts.
The initial reader expected component arrays for OCR referrals. Those rows
have no scores. The reader was corrected to check components only when present.
No archived output or runner changed. The 1,200 rows describe 100 people.
