"""Descriptive intervals and comparisons. Never pool translations as different people."""

from collections import Counter

import numpy as np
from scipy.stats import beta

from tests.phase8.metrics import interval
from tests.phase8b.comparison import overlap
from tests.phase8c.evaluate import CAPACITIES


def mean_bounds(values):
    if not values:
        return [0, 0, None, None]
    data = np.asarray(values, dtype=float)
    means = np.random.default_rng(815).choice(data, (4000, len(values))).mean(axis=1)
    return [round(float(data.sum()), 8), len(values), *np.quantile(means, [0.025, 0.975]).round(6).tolist()]


def summarize(result, keys):
    rows, _, ledger, reasons = result
    out = {"n": len(keys)}
    for stage in ("extraction", "eligibility", "ranking", *CAPACITIES):
        selected = [rows[k][stage] for k in keys if rows[k][stage]]
        if not selected:
            continue
        summary = {}
        for name in sorted(set().union(*selected)):
            pairs = [r.get(name, (0, 0)) for r in selected]
            if name.endswith("mrr"):
                summary[name] = mean_bounds([a for a, n in pairs if n])
            else:
                summary[name] = interval(sum(int(a) for a, n in pairs), sum(n for a, n in pairs))
        if stage == "eligibility":
            counts = [reasons[k] for k in keys if k in reasons]
            summary["rules_per_applicant"] = mean_bounds([r.total() for r in counts])
            summary["pairs_per_applicant"] = mean_bounds([r["open_pairs"][0] for r in selected])
            summary["reasons"] = sum(counts, Counter())
        if stage in CAPACITIES:
            summary["flag_categories"] = Counter(f for k in keys for f in ledger[k][stage]["flags"])
        out[stage] = summary
    return out


def paired_binary(pairs):
    """Simultaneous 97.5% exact limits on the two directions give a conservative 95% difference."""
    n = len(pairs)
    a = sum(bool(x) and not y for x, y in pairs)
    b = sum(bool(y) and not x for x, y in pairs)

    def lower(k):
        return beta.ppf(0.0125, k, n - k + 1) if k else 0

    def upper(k):
        return beta.ppf(0.9875, k + 1, n - k) if k < n else 1

    return {
        "left_only": interval(a, n),
        "right_only": interval(b, n),
        "left": interval(sum(bool(x) for x, _ in pairs), n),
        "right": interval(sum(bool(y) for _, y in pairs), n),
        "delta_pp": [
            round(100 * float(v), 4) for v in ((a - b) / n, lower(a) - upper(b), upper(a) - lower(b))
        ]
        if n
        else None,
    }


def ratio_difference(pairs):
    """Resample the same people on both sides, allowing assignment denominators to change."""
    data = np.array(pairs, dtype=float)
    totals = data[np.random.default_rng(815).integers(len(data), size=(4000, len(data)))].sum(axis=1)
    a, b, c, d = totals.T
    valid = (b > 0) & (d > 0)
    diffs = (a[valid] / b[valid] - c[valid] / d[valid]) * 100
    x, y, z, w = map(int, data.sum(axis=0))
    return {
        "left": interval(x, y),
        "right": interval(z, w),
        "defined_draws": len(diffs),
        "delta_pp": [round(100 * (x / y - z / w), 4), *np.quantile(diffs, [0.025, 0.975]).round(4).tolist()]
        if y and w
        else None,
    }


def difference(left, right, keys):
    result = {}
    for stage, names in (
        ("ranking", ("raw_top1", "raw_top3", "top1", "top3")),
        *(
            (s, ("coverage", "acceptable_placeable", "correct_nonplacement", "acceptable_assigned"))
            for s in CAPACITIES
        ),
    ):
        result[stage] = {}
        for name in names:
            pairs = [(*left[k][stage].get(name, (0, 0)), *right[k][stage].get(name, (0, 0))) for k in keys]
            if name == "acceptable_assigned":
                result[stage][name] = ratio_difference(pairs)
            else:
                result[stage][name] = paired_binary([(x, y) for x, n, y, m in pairs if n and m])
    return result


def language(en, ar, n_roles):
    rows, _, english, _ = en
    other, _, arabic, _ = ar
    if english.keys() != arabic.keys():
        raise ValueError("Unpaired cases")
    out = difference(rows, other, list(rows))
    changes = {}
    deltas, people, qualifying = [], [], []
    eligibility = joint = 0
    for key, a in english.items():
        b = arabic[key]
        if a["acceptable"] != b["acceptable"]:
            raise ValueError("Reference drift")
        if a["status"] == b["status"] == "completed":
            joint += 1
            x, y = a["scores"], b["scores"]
            eligibility += len(x.keys() ^ y.keys())
            values = [abs(x[p] - y[p]) for p in sorted(x.keys() & y.keys())]
            deltas.extend(values)
            if values:
                people.append(sum(values) / len(values))
            qualifying.extend((p in a["qualified"], p in b["qualified"]) for p in sorted(x.keys() & y.keys()))
        flags = []
        if a["status"] != b["status"]:
            flags.append("availability")
        if a["scores"].keys() != b["scores"].keys():
            flags.append("eligible_set")
        if set(a["qualified"]) != set(b["qualified"]):
            flags.append("qualified_set")
        for field in ("scores", "qualified"):
            if list(a[field])[:3] != list(b[field])[:3]:
                flags.append(field + "_order")
        for cap in CAPACITIES:
            x, y = a[cap]["position"], b[cap]["position"]
            if x != y:
                flags.append(cap + ("_both_acceptable" if {x, y} <= set(a["acceptable"]) else "_different"))
        if flags:
            changes[key] = flags
    out["changes"] = changes
    out["eligibility_disagreement"] = interval(eligibility, joint * n_roles)
    out["qualification"] = paired_binary(qualifying)
    out["threshold_disagreement"] = interval(sum(a != b for a, b in qualifying), len(qualifying))
    out["absolute_score_difference"] = {
        "sum": round(sum(deltas), 8),
        "edges": len(deltas),
        "max": max(deltas, default=None),
        "applicant_mean": mean_bounds(people),
    }
    rankable = [
        (a, arabic[k])
        for k, a in english.items()
        if a["acceptable"] and a["status"] == arabic[k]["status"] == "completed"
    ]
    for field in ("scores", "qualified"):
        pairs = [(list(a[field]), list(b[field])) for a, b in rankable]
        nonempty = [(x, y) for x, y in pairs if x or y]
        out[field] = {
            "both_empty": interval(len(pairs) - len(nonempty), len(pairs)),
            "same_first": interval(sum(x[:1] == y[:1] for x, y in nonempty), len(nonempty)),
            "top3_jaccard": mean_bounds([overlap(x, y) for x, y in nonempty]),
        }
    for cap in CAPACITIES:
        pairs = [(a[cap]["position"], arabic[k][cap]["position"]) for k, a in english.items()]
        both = [(x, y) for x, y in pairs if x and y]
        out[cap]["status_disagreement_all"] = interval(sum(bool(x) != bool(y) for x, y in pairs), len(pairs))
        out[cap]["position_disagreement_both"] = interval(sum(x != y for x, y in both), len(both))
        out[cap]["position_disagreement_all"] = interval(sum(x != y for x, y in pairs), len(pairs))
    return out


def alternate_optima(ledger, jobs, capacity):
    """Check each observed choice against the *same* rounded objective, with that outcome forbidden."""
    from scipy.optimize import linear_sum_assignment

    from app.services.scorer import SCORE_SCALE_FACTOR
    from app.services.solver import DEFAULT_UNFILLED_PENALTY

    cases = {key: row for key, row in ledger.items() if row["status"] == "completed"}
    if capacity == "ample":
        # No coupling: an optimal alternative must have the same rounded best score.
        def tied(row):
            scores = [round(row["scores"][p] * SCORE_SCALE_FACTOR) for p in row["qualified"]]
            return len(scores) > 1 and scores[0] == scores[1]

        return [k for k, r in cases.items() if tied(r)]
    slots = [
        (j["position_id"], DEFAULT_UNFILLED_PENALTY if i < j["min_seats"] else 0)
        for j in jobs
        for i in range(j["max_seats"])
    ]
    slots.extend([(None, 0)] * len(cases))
    weights = np.full((len(cases), len(slots)), -(10**9), dtype=np.int64)
    objective = 0
    used = Counter()
    for i, row in enumerate(cases.values()):
        for j, (p, bonus) in enumerate(slots):
            if p is None:
                weights[i, j] = 0
            elif p in row["qualified"]:
                weights[i, j] = round(row["scores"][p] * SCORE_SCALE_FACTOR) + bonus
        assigned = row[capacity]["position"]
        if assigned:
            used[assigned] += 1
            objective += round(row["scores"][assigned] * SCORE_SCALE_FACTOR)
    objective += sum(min(used[j["position_id"]], j["min_seats"]) * DEFAULT_UNFILLED_PENALTY for j in jobs)

    def optimum(matrix):
        return matrix[linear_sum_assignment(matrix, maximize=True)].sum()

    if optimum(weights) != objective:
        raise ValueError("Seat expansion disagrees with production objective")
    alternatives = []
    for i, (key, row) in enumerate(cases.items()):
        if not row["qualified"]:
            continue
        changed = weights.copy()
        changed[i, [p == row[capacity]["position"] for p, _ in slots]] = -(10**9)
        if optimum(changed) == objective:
            alternatives.append(key)
    return alternatives
