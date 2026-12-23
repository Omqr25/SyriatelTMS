"""Aggregate only, with nearest-rank p95. No applicant, program or run identifiers."""
import json
import sys
from collections import Counter
from math import ceil
from pathlib import Path
from statistics import median


def distribution(values):
    ordered = sorted(values)
    return [round(v, 4) for v in (median(ordered), ordered[ceil(.95 * len(ordered)) - 1], ordered[-1])]


def summary(rows, service):
    warm = [r for r in rows if r["case"] == "warm"]
    singles = {r["case"]: r for r in rows if r["case"] != "warm"}
    if len(warm) < 20 or len(singles) + len(warm) != len(rows):
        raise ValueError("Need 20 warm runs and unique single probes")
    required = {
        "startup", "allocation-startup", "ingestion", "representative-assessment", "cold",
        "small", "varied", "identical", "fewer", "near", "partial", "locks", "open",
        "scripted-review-en", "scripted-review-ar", "after-reviews", "first-suggestions", "cached-suggestions", "duplicate", "kill", "timeout",
        "pending", "pending-recovery", "registry", "registry-recovery", "assessment-256M", "generation-256M",
    }
    required.update(f"browser-{mode}-{lang}" for mode in ("pending", "results", "open") for lang in ("en", "ar"))
    if singles.get("generation-256M", {}).get("memory_exhausted"):
        required.add("memory-recovery")
    if missing := required - singles.keys():
        raise ValueError(f"Missing probes: {sorted(missing)}")
    if Counter(s["route"] for s in service if s["route"] in {"embed", "ingest"}) != {"embed": 30, "ingest": 500}:
        raise ValueError("Incomplete or retried indexing calls")
    stages = [r for r in rows if "assigned" in r]
    normal = [singles["cold"], *warm]
    metrics = {}
    for group in ("", "service", "worker"):
        first = warm[0][group] if group else warm[0]
        for key in first:
            if key.endswith("_s") or key in ("bytes", "queries", "php_bytes", "rss_kib", "python_kib"):
                metrics[key] = distribution((r[group] if group else r)[key] for r in warm)

    def detail(row):
        result = {k: v for k, v in row.items() if k not in ("case", "worker", "service")}
        if "worker" in row:
            result.update({k: row["worker"][k] for k in ("jobs", "attempt", "requests", "queries",
                                                         "bytes", "php_bytes", "rss_kib")})
        result.update(row.get("service", {}))
        return {k: round(v, 5) if isinstance(v, float) else v for k, v in result.items()}

    return {
        "summary_order": ["median", "p95", "worst"],
        "warm": metrics,
        "normal_attempts": len(normal),
        "max_service_rss_kib": max(s["python_kib"] for s in service),
        "assigned": sum(r["assigned"] for r in stages),
        "unassigned": sum(sum(r["unassigned"].values()) for r in stages),
        "normal_status": Counter(r["service"]["status"] for r in normal),
        "normal_worker_retries": sum(r["worker"]["attempt"] - 1 for r in normal),
        "normal_throttles": sum(r["throttles"] for r in normal),
        "normal_http_retries": sum(r["worker"]["requests"] - 1 for r in normal),
        "solver_status": Counter(r["service"]["status"] for r in stages),
        "false_capacity": sum(r["service"]["false_capacity"] for r in stages),
        "warm_samples": [detail(r) for r in warm],
        "probes": {name: detail(row) for name, row in singles.items()},
        "indexing": {route: {
            "count": len(samples), "server_s": distribution(samples), "total_server_s": round(sum(samples), 4),
        } for route in ("embed", "ingest")
            if (samples := [s["server_s"] for s in service if s["route"] == route])},
    }


if __name__ == "__main__":
    def load(name):
        return [json.loads(line) for line in (Path(sys.argv[1]) / name).read_text().splitlines()]

    result = summary(load("measurements.jsonl"), load("service.jsonl"))
    print(json.dumps(result, indent=2, allow_nan=False))
