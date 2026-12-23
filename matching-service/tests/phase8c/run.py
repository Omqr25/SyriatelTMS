"""One fixed archive, without model, weight, split or destination switches."""

import asyncio
import json
from hashlib import sha256

import numpy as np

from tests.phase8 import runner
from tests.phase8b.inputs import CachedEncoder
from tests.phase8c import evaluate, report, seal
from tests.phase8c.documents import fingerprint
from tests.phase8c.seal import OUT, POOLS, digest, git, language, write


def reserve(directory, manifest):
    if any(
        (directory / name).exists()
        for name in (
            "control-results.json",
            "candidate-results.json",
            "cases.jsonl",
            "language-comparison.json",
        )
    ):
        raise FileExistsError("Exposed")
    write(
        directory / "exposure.json",
        {
            "manifest_sha256": digest(manifest),
            "all_groups": "reserved and exposed on entry, including failures",
        },
    )


def verify():
    manifest = json.loads((OUT / "manifest.json").read_text())
    summary = json.loads((OUT / "cohort-summary.json").read_text())
    if (
        git("status", "--porcelain")
        or git("rev-parse", "HEAD^") != manifest["tested_commit"]
        or git("diff", "--name-only", "HEAD^", "HEAD").splitlines()
        != [
            "docs/matching-phase-8/independent-evaluation/" + n
            for n in ("cohort-summary.json", "manifest.json")
        ]
    ):
        raise ValueError("Only the clean original seal commit may run")
    pin = seal.verify_config()
    seal.verify_checkpoint(pin)
    data = seal.dataset()
    if (
        manifest["sha256"] != seal.identity(*data)
        or digest(summary) != manifest["summary_sha256"]
        or manifest["phase8b"] != pin
        or manifest["positions"] != data[1]
        or manifest["scoring"]
        != {"control": pin["control"], "candidate": {k: pin[k] for k in ("weights", "threshold")}}
    ):
        raise ValueError("Sealed inputs changed")
    return manifest, data


def prepare_documents(cases, labels, manifest):
    pools = {}
    for pool in POOLS:
        refs = {}
        for case in cases:
            key = case["id"]
            ref = evaluate.card(case, labels[key], language(case, pool))
            document = ref.document()
            if fingerprint(document) != manifest["document_fingerprints"][pool][key]:
                raise ValueError("Document drift")
            ref.document = lambda doc=document: doc
            refs[key] = ref
        pools[pool] = refs
    return pools


async def run():
    manifest, (cases, jobs, labels) = verify()
    pools = prepare_documents(cases, labels, manifest)
    model = CachedEncoder(runner.pinned_model())
    probe = model.encode_texts(["qualification check", "فحص المؤهلات"], role="passage")
    if (
        model.dimension != 1024
        or np.shape(probe) != (2, 1024)
        or not np.allclose(np.linalg.norm(probe, axis=1), 1)
        or np.allclose(*probe)
    ):
        raise ValueError("Real inference probe failed")
    reserve(OUT, manifest)
    roles = evaluate.positions(jobs, model)
    configs = manifest["scoring"]
    results = {name: {"manifest": digest(manifest), "probe_sha256": digest(probe)} for name in configs}
    comparisons = {"candidate_minus_control": {}, "english_minus_arabic": {}}
    with (OUT / "cases.jsonl").open("x") as stream:
        for path in ("structured", "documents"):
            by_pool = {}
            for pool, refs in pools.items():
                key = pool + "_" + path
                print(key, flush=True)
                data = await evaluate.collect(refs, model, path == "documents")
                paired = evaluate.compare(model, refs, roles, data, configs)
                by_pool[pool] = paired
                groups = {"overall": list(refs)}
                if pool == "primary":
                    for lang in ("en", "ar", "mixed"):
                        groups[lang] = [k for k, r in refs.items() if r.language == lang]
                comparisons["candidate_minus_control"][key] = {
                    g: report.difference(paired["candidate"][0], paired["control"][0], ids)
                    for g, ids in groups.items()
                }
                for name, result in paired.items():
                    _, audit, ledger, _ = result
                    for capacity in evaluate.CAPACITIES:
                        audit[capacity]["alternate_optima"] = report.alternate_optima(ledger, jobs, capacity)
                    results[name][key] = {
                        "audit": audit,
                        **{g: report.summarize(result, ids) for g, ids in groups.items()},
                    }
                    for k, row in ledger.items():
                        record = {"config": name, "pool": key, "id": k, **row}
                        if path == "documents":
                            record["file_sha256"] = sha256(refs[k].document()[1]).hexdigest()
                        stream.write(json.dumps(record, allow_nan=False, separators=(",", ":")) + "\n")
                    stream.flush()
            comparisons["english_minus_arabic"][path] = {
                name: report.language(by_pool["en"][name], by_pool["ar"][name], len(jobs)) for name in configs
            }
    for name, value in results.items():
        write(OUT / (name + "-results.json"), value)
    write(OUT / "language-comparison.json", comparisons)


if __name__ == "__main__":
    asyncio.run(run())
