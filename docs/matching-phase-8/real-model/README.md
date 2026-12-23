# Phase 8A · Real-model verification

**Keep production scoring unchanged.** With the verified BGE-M3 model,
the experimental weights gained one acceptable placement among 60
development profiles. The paired English and Arabic probes still missed
the proposed 95% top-three target with both weight sets.

| Decision | Verdict | Basis |
| --- | --- | --- |
| Real-model verification | PASS | Verified checkpoint, local inference on the 24 original CVs and development, and reproducible controls |
| Engineering readiness | PASS for Phase 8A | Both input paths and paired probes completed with optimal solves. Regression checks passed |
| Operational evidence | INSUFFICIENT | Synthetic labels and scripted decisions only. No representative adjudication, reviewer timing or observed suggestion acceptance |
| Production release | HOLD | No approved coverage tolerance or language comparison, no independent HR validation and no fresh release evidence |

Both archives cover development only. The split names describe the frozen
cohort. No holdout was scored. The [v2 archive](../v2) is unchanged.

- Hybrid-v1 [configuration](default/configuration.json) and [results](default/development.json)
- Experimental [configuration](experiment/configuration.json) and [results](experiment/development.json)

## Model and original regression

Hugging Face returned HTTP 200 for the full 2,271,145,830-byte PyTorch
weights. The Hub manifest, snapshot path, and loaded model all identified
`BAAI/bge-m3` at `5617a9f61b028005a4858fdac845db406aefb181`.
The weights matched the published SHA-256
`b5e0ce3470abf5ef3831aa1bd5553b486803e83251590ab7ff35a117cf6aad38`.
All inference ran locally with Hub access disabled. The earlier 403 was
resolved in this environment.

The original 24 CVs competed for six roles under legacy eligibility.
Both real runs produced identical per-candidate CLI reports apart from
the weights line. Each scored **19/19 top-one, 19/19 top-three, MRR 1.0000,
18/18 acceptable placements, 18/19 coverage and 5/5 correct unassigned
reasons**. The separate offline regression also passed. Its embeddings
were never used for the measurements here.

The [Phase 6 smoke test](../../matching-phase-6.md#real-model-and-connected-verification)
reproduced both major rankings (IT, AI, ML in English and ML, AI, IT in
Arabic) and ranked Python before JavaScript in both languages. Repeating
the four queries needed no more inference. There were two encoder calls
and zero cache invalidations in total.

## Development results

Each run used the same 60 synthetic profiles, 20 positions and 32 seats. The reviewed solves use `shadow-v2`, the
development registry `test-v1` and identical scripted decisions. Both
use the inclusive 0.45 threshold. In the [existing order](../../matching-phase-8.md#scope-and-pins),
hybrid-v1 uses 35/15/20/20/10 and the experiment uses 25/15/30/20/10.
Neither eligibility nor application defaults changed.

| Input | Reviewed weights | Top-one | Top-three | Coverage | Acceptable among assigned | Below threshold | Capacity misses |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Structured | Default | 48/51 | 48/51 | 29/51 | 29/29 | 3 | 19 |
| Structured | Experiment | 49/51 | 49/51 | 30/51 | 30/30 | 2 | 19 |
| Extracted | Default | 45/48 | 45/48 | 28/51 | 28/28 | 3 | 17 |
| Extracted | Experiment | 46/48 | 46/48 | 29/51 | 29/29 | 2 | 17 |

The experiment gained one hit at each rank and one acceptable placement
on each path. Extracted top-three moved from 93.75% to 95.83%, just over
the proposed 95% target. The experimental Wilson 95% interval spans
86.0–98.9%. Both cleared the proposed 85% top-one and 85% acceptable
assignment targets on these fixtures. Coverage moved from 54.90% to
56.86%. No HR-approved coverage tolerance was supplied. All four solves preserved
9/9 correct non-placements and had zero unauthorized assignments.

Of 60 documents, 57 completed and three scans required OCR. No conversions
failed. The runner recovered 324/342 present fields, with all 18 misses on
scans, and invented 0/18 absent fields. Each scan was reference-placeable,
so it remains in coverage but drops out of extracted ranks. Separate
solves redistribute seats. Losing three rankable profiles cost only one
assignment on each configuration.

Legacy eligibility with default scoring reached 31/51 at both ranks on
structured inputs and 28/48 on documents. Treat the reviewed default as
the weight control to keep policy and decisions constant.

The reviewed policy found 60/60 expected rules on structured inputs and
58/58 after extraction. It had zero terminology-only exclusions (0/270
and 0/255) and zero false automatic approvals (0/990 and 0/943).
On extracted inputs, 34/57 people had open reviews covering 58/1,140
pairs. Top-three suggestion recall was 18/18 structured and 16/16
extracted. The index contains just three approved majors. These are
scripted retrieval opportunities with no measured reviewer acceptance,
time or staffing estimate.

## English and Arabic

In the original development mix, the extra hit and placement came from
the English subset. These groups contain different people.

| Subset | Structured hits, default → experiment | Extracted hits, default → experiment | Extracted coverage, default → experiment |
| --- | --- | --- | --- |
| English | 19/20 → 20/20 | 18/19 → 19/19 | 14/20 → 15/20 |
| Arabic | 15/16 → 15/16 | 14/15 → 14/15 | 7/16 → 7/16 |
| Bilingual | 14/15 → 14/15 | 13/14 → 13/14 | 7/15 → 7/15 |

For the paired comparison, each of the same 60 people has English and
Arabic versions of their reference fields and corresponding documents.
Each language ran in its own seat pool with fixed application metadata.
These translations change some wording and tool mentions relative to
the primary mix. They add no independent observations.

Both weight sets produced the following paired counts. Top-one and
top-three coincide in each row and in the subset table above.

| Paired input | English hits | Arabic hits | English coverage | Arabic coverage | Covered only in English | Covered only in Arabic |
| --- | --- | --- | --- | --- | --- | --- |
| Structured | 45/51 | 45/51 | 29/51 | 29/51 | 4/51 | 4/51 |
| Extracted | 42/48 | 42/48 | 27/51 | 27/51 | 4/51 | 4/51 |

The absolute rank and coverage gaps were **0 percentage points** against
the proposed five-point limit. No rank hits were unique to one language.
Equal coverage nevertheless hid eight changes in who got a seat in each
comparison. Every assignment was acceptable and both languages retained
9/9 correct non-placements. Each document rendering recovered 324/342
present fields and sent three scans to OCR. Six profiles fell below
threshold in each structured and extracted probe. Top-three fell short of
95% even with structured references (88.24%, versus 87.50% extracted).
These results cannot establish language parity for real applicants.

## Time and memory

| Local CPU run | Wall seconds | Peak RSS (KiB) |
| --- | ---: | ---: |
| Original 24, default | 132.87 | 2,315,888 |
| Original 24, experiment | 129.83 | 2,316,220 |
| Phase 6 suggestions | 27.90 | 1,989,952 |
| Development, default | 1,030.28 | 2,146,740 |
| Development, experiment | 1,030.69 | 2,171,420 |
| Development, experiment replay | 772.87 | 2,144,560 |

Each row measures a fresh Python process with cached weights, including
imports and loading. Development includes primary and paired reference
and document passes, extraction subprocesses, retrieval, scoring and
allocation. Peak RSS is the largest individual process high-water mark,
excluding any sum across processes. Runs shared CPU with other checks.
Use these as observations of this environment only.

The independent development runs matched on extraction, eligibility,
baseline, aliases preview and all reviewed default metrics for both
primary paths. Their paired reports also agreed.
A fresh process repeated the experiment without the concurrent default
run. Both configuration and development files matched byte for byte.
Before array compaction, the SHA-256 of each experimental
`development.json` was
`afab74db3ef23b39026f8f21cec56654224c7029301ed4cbfcbb0e804ec7cc84`.

## Regression checks

The [Phase 8 test](../../../matching-service/tests/unit/test_phase8.py)
verifies that paired structured results count the reference-placeable
scan, while the extracted rank denominator excludes it. The holdout guard
uses a stub. No holdout was scored.

| Check | Observed |
| --- | --- |
| Matching service, full pytest | 637 passed and 4 subtests passed |
| Ruff on `tests/phase8` and `tests/unit/test_phase8.py` | Passed |
| Laravel Matching on in-memory SQLite | 61 passed, 961 assertions. Three MySQL-only tests ran separately |
| MySQL Matching features | 57 passed, 873 assertions |
| MySQL review and publication races, attendance race, audit | 2, 1 and 2 passed respectively, with 25, 12 and 36 assertions |
| MySQL migration recovery | Fresh migration, rollback of the terminology migration and reapplication passed |
| Frontend Matching | 31 passed after `npm ci` and `npm test -- Matching --maxWorkers=1` |

See the [isolated database commands](../../matching-phase-3.md#reproduce-checks).
These checks used PHP 8.5.13, PHPUnit 12.5.49, qpdf 12.3.2, a disposable
MySQL 8.4.8 instance with separate guarded schemas, and Vitest 4.1.12.
The regression suites use test doubles. Only the model-backed CLI and
suggestion runs above establish real inference. No live HR workflow,
shared deployment or production load test was performed.

## Reproduce the runs

Check out PR #254 including this archive. The [evaluation source](https://github.com/Omqr25/SyriatelTMS/commit/abe72a22baac82b42192933c8f865947117cbf02)
is pinned to `abe72a2`. The golden fixture tree is `cd93cf9767316650ee5822749f80f5e61a5bf442`.
Both configurations include the same source, cohort and registry digests.
The only code change since `98ffa72` adds the paired structured comparison
and its assertions. The v2 cards, labels, seats, gates and scoring code are unchanged.

Run from `matching-service` using a fresh Python 3.12.14 environment on Linux.
The measurement host ran Debian 13 on AMD EPYC 9V74 with a two-CPU quota
and 8 GiB RAM. Replay with uv 0.13.9 and the CPU wheel.

```sh
set -eu
uv pip install --index-url https://download.pytorch.org/whl/cpu torch==2.8.0+cpu
uv pip install -r pyproject.toml --extra dev torch==2.8.0+cpu sentence-transformers==6.3.0 transformers==5.27.1 \
  huggingface-hub==2.8.0 tokenizers==0.23.3 numpy==2.5.5 ortools==9.15.6755 \
  PyMuPDF==2.3 PyMuPDF4LLM==2.3 pymupdf-layout==2.3 onnxruntime==1.32.0 \
  python-docx==1.2.0 fastapi==0.168.3 pydantic==2.14.4 pytest==9.2.0 uvicorn==0.58.0
```

The original run used HTTPS downloads from the revision's `resolve` URLs,
checking sizes and Git blob IDs or LFS SHA-256 values against the
[revision manifest](https://huggingface.co/api/models/BAAI/bge-m3/revision/5617a9f61b028005a4858fdac845db406aefb181?blobs=true).
The complete PyTorch checkpoint includes the tokenizer, pooling and module
configuration and both auxiliary heads. SentenceTransformers uses normalized
1,024-dimensional CLS vectors. The alternative ONNX export and illustrations
are unnecessary. The model stays outside Git.

```sh
out=$(mktemp -d)
unset HF_HUB_OFFLINE HF_HUB_CACHE HUGGINGFACE_HUB_CACHE
export HF_HOME="$out/hf"
rev=5617a9f61b028005a4858fdac845db406aefb181
hf download BAAI/bge-m3 --revision "$rev" --exclude 'onnx/*' --exclude 'imgs/*' --exclude '*.jpg'
repo="$HF_HOME/hub/models--BAAI--bge-m3"
bin="$repo/snapshots/$rev/pytorch_model.bin"
test "$(wc -c < "$bin")" -eq 2271145830
echo "b5e0ce3470abf5ef3831aa1bd5553b486803e83251590ab7ff35a117cf6aad38  $bin" | sha256sum -c -

export HF_HUB_OFFLINE=1 HF_HUB_DISABLE_PROGRESS_BARS=1 TOKENIZERS_PARALLELISM=false
export OMP_NUM_THREADS=1 MKL_NUM_THREADS=1 OPENBLAS_NUM_THREADS=1 PYTHONHASHSEED=0
unset EXTRACTION_LLM_BASE_URL
python -m pytest -q
# Only the standalone Phase 6 smoke command looks up main in this isolated cache.
mkdir -p "$repo/refs"
printf %s "$rev" > "$repo/refs/main"
python -m tests.unit.test_suggestions

# Linux wall seconds and maximum individual process RSS in KiB, including startup.
measure() {
  python - "$@" <<'PY'
import resource, subprocess, sys, time
start = time.monotonic()
subprocess.run([sys.executable, "-m", "tests.unit.test_golden_eval",
                "--model", "BAAI/bge-m3", *sys.argv[1:]], check=True)
print(round(time.monotonic() - start, 2), resource.getrusage(resource.RUSAGE_CHILDREN).ru_maxrss)
PY
}
weights=0.25,0.15,0.30,0.20,0.10
measure
measure --weights "$weights"
measure --phase8 development --archive "$out/default"
measure --phase8 development --archive "$out/experiment" --weights "$weights"
measure --phase8 development --archive "$out/replay" --weights "$weights"
cmp "$out/experiment/configuration.json" "$out/replay/configuration.json"
cmp "$out/experiment/development.json" "$out/replay/development.json"
```

Each golden or development command requests the exact commit and fails if the
loaded revision differs. Use an empty output directory for each replay.
Compare the JSON values after parsing, since arrays in the checked-in
reports are compacted for review. Each rate gives the numerator,
denominator and Wilson 95% limits. Zero denominators have undefined limits.

```sh
python - "$out" <<'PY'
import json, sys
from pathlib import Path
archive = Path("../docs/matching-phase-8/real-model")
for mode in ("default", "experiment"):
    for file in ("configuration.json", "development.json"):
        expected = json.loads((archive / mode / file).read_text())
        assert json.loads((Path(sys.argv[1]) / mode / file).read_text()) == expected, (mode, file)
PY
```
