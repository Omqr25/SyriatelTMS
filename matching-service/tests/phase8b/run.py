"""Run from matching-service with python -m tests.phase8b.run NEW_DIRECTORY."""

import argparse
import asyncio
import csv
import os
from pathlib import Path

from app.schemas.allocation import ScoringWeights
from app.services.scorer import score_pairs
from tests.phase8 import cohort, runner
from tests.phase8b import comparison, evidence, inputs

THRESHOLDS = (0.35, 0.40, 0.425, 0.45, 0.475, 0.50)


def write(path, rows):
    with path.open("x", newline="") as stream:
        writer = csv.DictWriter(stream, rows[0].keys(), lineterminator="\n")
        writer.writeheader()
        writer.writerows(rows)


def counts(data):
    return {
        name: "/".join(map(str, value[:2])) if isinstance(value, list) else value
        for name, value in data.items()
    }


def compare_path(pools, roles, model, path, version):
    results, pairs, cases_log = [], [], []
    scenarios = {}
    for lang in ("mixed", "en", "ar"):
        pool = pools[lang, path]
        request, mask, gates = comparison.prepare(pool, roles, model)
        free_roles = [p.model_copy(update={"max_seats": len(pool.candidates)}) for p in roles]
        free, free_mask, _ = comparison.prepare(pool, free_roles, model)
        if not (mask == free_mask).all() or free.reviewed_pairs != request.reviewed_pairs:
            raise ValueError("Capacity changed eligibility")
        for name, pin in inputs.CONTROLS.items():
            weights = ScoringWeights(**pin["weights"])
            scores = score_pairs(pool.candidates, roles, weights, registry=comparison.REGISTRY)
            ranks = comparison.ranked(scores, mask)
            before = comparison.raw_quality(pool, ranks)
            for threshold in THRESHOLDS:
                label = {"version": version, "path": path, "weights": name, "threshold": threshold}
                outcomes = []
                for capacity, batch in (("limited", request), ("ample", free)):
                    cases = comparison.solve(
                        pool,
                        model,
                        batch.model_copy(update={"weights": weights}),
                        mask,
                        scores,
                        ranks,
                        threshold,
                    )
                    outcomes.append(cases)
                    if capacity == "limited" and threshold == 0.45:
                        for row in evidence.audit(pool, request, scores, cases, version, lang, name):
                            cases_log.append({"path": path, **row})
                    quality = comparison.quality(pool, cases)
                    row = {
                        **label,
                        "pool": lang,
                        "seats": capacity,
                        "veto": evidence.vetoes(quality, gates),
                        **before,
                        **counts(quality),
                        **counts({k: v for k, v in gates.items() if isinstance(v, list)}),
                    }
                    results.append(row)
                scenarios[lang, name, threshold] = outcomes

    for name in inputs.CONTROLS:
        for threshold in THRESHOLDS:
            en, free_en = scenarios["en", name, threshold]
            ar, free_ar = scenarios["ar", name, threshold]
            report = comparison.paired(pools["en", path].references, en, ar, free_en, free_ar, len(roles))
            pairs.append(
                {
                    "version": version,
                    "path": path,
                    "weights": name,
                    "threshold": threshold,
                    **{k: "/".join(map(str, v)) if isinstance(v, list) else v for k, v in report.items()},
                }
            )

    return results, pairs, cases_log


def measure(output, model, roles, pools):
    results, pairs, cases = [], [], []
    for version, positions in (("original", roles), ("aligned", inputs.aligned_positions(model, roles))):
        evidence.verify_evidence(pools, positions)
        for path in ("structured", "parsed"):
            grid, paired, rows = compare_path(pools, positions, model, path, version)
            results.extend(grid)
            pairs.extend(paired)
            cases.extend(rows)
            print(version, path, "complete", flush=True)
    write(output / "grid.csv", results)
    write(output / "paired.csv", pairs)
    write(output / "cases.csv", evidence.combine(cases, pools))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("directory", type=Path)
    output = parser.parse_args().directory
    if os.getenv("HF_HUB_OFFLINE") != "1":
        parser.error("Use the verified offline checkpoint")
    output.mkdir(parents=True)
    model = inputs.CachedEncoder(runner.pinned_model())
    roles = cohort.positions(model)
    pools, extraction = asyncio.run(inputs.collect(model))
    inputs.replay(model, roles, pools, extraction)
    measure(output, model, roles, pools)


if __name__ == "__main__":
    main()
