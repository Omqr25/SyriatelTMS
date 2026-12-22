"""Pin source, documents, qualifications and reference decisions before any prediction."""

import json
import os
import re
import subprocess
from collections import Counter
from hashlib import file_digest, sha1, sha256
from pathlib import Path
from types import SimpleNamespace

from app.core.config import settings
from app.schemas.allocation import AllocationSolveRequest, ScoringWeights
from tests.phase8 import runner
from tests.phase8b.inputs import ARCHIVE
from tests.phase8c import documents, history

HERE = Path(__file__).resolve().parent
OUT = ARCHIVE.parent / "independent-evaluation"
PIN = ARCHIVE.parent / "diagnostics/candidate.json"
BASE = "7c2ef9c4d28ff842fa147acff4fed22a092b9f56"
POOLS = ("primary", "en", "ar")


def digest(value):
    return sha256(
        json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":"), allow_nan=False).encode()
    ).hexdigest()


def file_hash(path):
    with path.open("rb") as f:
        return file_digest(f, "sha256").hexdigest()


def git(*args):
    return subprocess.check_output(["git", *args], cwd=HERE).decode().strip()


def verify_config():
    if file_hash(PIN) != "370af26094ea2619d33da440fa5f46ca29ca3b8f0e8d2a27702f31ef8cb9412c":
        raise ValueError("Phase 8B candidate changed")
    pin = json.loads(PIN.read_text())
    model = SimpleNamespace(model_version=runner.MODEL, revision=runner.BGE_REVISION)
    config = runner.configuration(model, ScoringWeights(**pin["weights"]), pin["threshold"])
    config["groups"] = {"development": config["groups"]["development"]}
    if (
        any(pin[k] != v for k, v in config.items())
        or settings.EXTRACTION_LLM_BASE_URL
        or AllocationSolveRequest.model_fields["min_match_threshold"].default != pin["control"]["threshold"]
        or pin["diagnostics_sha256"] != {p.name: file_hash(p) for p in (HERE.parent / "phase8b").glob("*.py")}
    ):
        raise ValueError("Frozen sources, extraction or configuration changed")
    return pin


def verify_checkpoint(pin):
    from huggingface_hub.constants import HF_HUB_CACHE

    if os.getenv("HF_HUB_OFFLINE") != "1":
        raise ValueError("Offline checkpoint required")
    root = Path(HF_HUB_CACHE) / "models--BAAI--bge-m3" / "snapshots" / pin["revision"]
    files = json.loads((HERE / "checkpoint.json").read_text())
    if (
        files["pytorch_model.bin"] != pin["weights_sha256"]
        or {str(p.relative_to(root)) for p in root.rglob("*") if p.is_file()} != files.keys()
    ):
        raise ValueError("Unexpected checkpoint inventory")
    for name, expected in files.items():
        path = root / name
        actual = (
            file_hash(path)
            if len(expected) == 64
            else sha1(f"blob {path.stat().st_size}\0".encode() + path.read_bytes()).hexdigest()
        )
        if actual != expected:
            raise ValueError(f"Bad checkpoint file {name}")


def write(path, value):
    with path.open("x") as stream:
        body = json.dumps(value, ensure_ascii=False, indent=2, allow_nan=False)
        # Keep each interval on one line in the review diff.
        body = re.sub(r"\[[\d.eE+,\snull-]+\]", lambda m: json.dumps(json.loads(m[0])), body)
        stream.write(body + "\n")


def dataset():
    from tests.phase8c import fixtures

    cases, jobs = fixtures.cohort(), fixtures.positions()
    labels = fixtures.references(cases, jobs)
    ids = [c["id"] for c in cases]
    positions = {job["position_id"] for job in jobs}
    if (
        len(ids) != len(set(ids))
        or len(ids) < 100
        or set(ids) != labels.keys()
        or not 20 <= len(positions) == len(jobs) <= 30
    ):
        raise ValueError("Cohort size or identity")
    for c in cases:
        label = labels[c["id"]]
        variants = c["variants"]
        if (
            set(label["pairs"]) != positions
            or not set(label["acceptable"]) <= set(label["admissible"]) <= positions
            or set(label["unacceptable"]) != positions - set(label["acceptable"])
            or any(
                v["metadata"] != variants["en"]["metadata"] or v["metadata"]["candidate_id"] != c["id"]
                for v in variants.values()
            )
        ):
            raise ValueError("Incomplete labels or unpaired application")
        for p, row in label["pairs"].items():
            open_rules = {
                k for k, v in row["rules"].items() if v == "needs_review" and row["state"] == "needs_review"
            }
            actions = row["resolutions"]
            if open_rules != {r for r, a in actions.items() if a in ("approved", "declined")} or (
                p in label["admissible"]
            ) != (row["state"] != "ineligible" and "declined" not in actions.values()):
                raise ValueError("Reference decisions inconsistent")
    return cases, jobs, labels


def identity(cases, jobs, labels):
    return {
        "dataset": digest(cases),
        "jobs": digest(jobs),
        "references": digest(labels),
        "harness": {p.name: file_hash(p) for p in sorted(HERE.iterdir()) if p.is_file()},
        "candidate_json": file_hash(PIN),
        "method": file_hash(OUT / "protocol.md"),
    }


def language(case, pool):
    return case["language"] if pool == "primary" else pool


def freeze():
    from tests.phase8c import fixtures

    pin = verify_config()
    verify_checkpoint(pin)
    if git("status", "--porcelain") or (OUT / "manifest.json").exists():
        raise ValueError("Require clean committed protocol and unused archive")
    cases, jobs, labels = dataset()
    summary = {
        "people": len(cases),
        "translation_checks": fixtures.validate_translations(cases),
        "families": Counter(c["family"] for c in cases),
        "languages": Counter(c["language"] for c in cases),
        "scripts": Counter(
            a
            for label in labels.values()
            for pair in label["pairs"].values()
            for a in pair["resolutions"].values()
        ),
        "files": Counter(c["extension"] for c in cases),
        "layouts": Counter(c["layout"] + "/" + c["extension"] for c in cases),
        "acceptable_counts": Counter(len(v["acceptable"]) for v in labels.values()),
        "expected_ingestion": Counter(v["extraction_status"] for v in labels.values()),
        "reference_states": Counter(p["state"] for v in labels.values() for p in v["pairs"].values()),
        "nonplacement": Counter(v["nonplacement"] for v in labels.values() if not v["acceptable"]),
        "independence": history.check(cases),
    }
    prints = {
        pool: {c["id"]: documents.fingerprint(documents.render(c, language(c, pool))) for c in cases}
        for pool in POOLS
    }
    manifest = {
        "phase": "8C",
        "tested_commit": git("rev-parse", "HEAD"),
        "runtime_base": BASE,
        "seed": fixtures.SEED,
        "groups": {c["id"]: c["family"] for c in cases},
        "sha256": identity(cases, jobs, labels),
        "summary_sha256": digest(summary),
        "document_fingerprints": prints,
        "distribution": summary["layouts"],
        "positions": jobs,
        "dimensions": 1024,
        "phase8b": pin,
        "scoring": {"control": pin["control"], "candidate": {k: pin[k] for k in ("weights", "threshold")}},
        "protocol": (OUT / "protocol.md").read_text().splitlines(),
    }
    write(OUT / "cohort-summary.json", summary)
    write(OUT / "manifest.json", manifest)


if __name__ == "__main__":
    freeze()
