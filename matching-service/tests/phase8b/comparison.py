"""Development-only rank and capacity counterfactuals on reviewed inputs."""

from dataclasses import dataclass
from hashlib import sha256
from statistics import mean

from app.schemas.assessment import ReviewedSolveRequest, TerminologyRequest
from app.services.assessment import reviewed_eligibility
from tests.phase8 import evaluation, metrics
from tests.phase8b.inputs import Pool

REGISTRY = evaluation.REGISTRY


@dataclass
class Outcome:
    scores: dict[str, float]  # All eligible positions in scorer order, even below threshold.
    ranking: list[str]
    assigned: str | None
    reason: str | None


def prepare(pool: Pool, roles, model):
    batch = TerminologyRequest(
        candidates=pool.candidates,
        positions=roles,
        policy_version="shadow-v2",
        registry_version=REGISTRY.version,
    )
    reviews, _, _, gates = evaluation.compare(batch, pool.references, model, [])
    mask = reviewed_eligibility(batch, reviews, REGISTRY).eligibility_matrix
    request = ReviewedSolveRequest(
        **batch.model_dump(),
        reviewed_pairs=reviews,
        locked_overrides=[],
        snapshot_version=sha256(batch.model_dump_json().encode()).hexdigest(),
    )
    return request, mask, gates["aliases"]["overall"]


def ranked(scores, mask):
    return {
        key: {
            p.position_id: p.score
            for p in scores.top_eligible_alternatives(i, mask, limit=len(scores.position_ids))
        }
        for i, key in enumerate(scores.candidate_ids)
    }


def solve(pool, model, request, mask, scores, ranks, threshold):
    run = request.model_copy(update={"min_match_threshold": threshold})
    assigned, reasons, status = evaluation.solve_and_check(run, model, REGISTRY, mask, scores, pool.skipped)
    if status != "OPTIMAL":
        raise RuntimeError("Comparison requires an optimal solve")
    return {
        key: Outcome(
            row, [p for p, score in row.items() if score >= threshold], assigned.get(key), reasons.get(key)
        )
        for key, row in ranks.items()
    }


def quality(pool, outcomes):
    rows, reciprocal = [], []
    for key, card in pool.references.items():
        case = outcomes.get(key)
        if case is None:
            row = metrics.outcomes(card, None, None, pool.skipped[key])
        else:
            row = metrics.outcomes(card, case.ranking, case.assigned, case.reason)
            if card.acceptable:
                reciprocal.append(
                    next((1 / i for i, pid in enumerate(case.ranking, 1) if pid in card.acceptable), 0)
                )
        rows.append((card.language, row))
    result = metrics.summarize(rows)["overall"]
    result["mrr"] = round(mean(reciprocal), 6) if reciprocal else None
    return result


def raw_quality(pool, ranks):
    rows = quality(pool, {key: Outcome(row, list(row), None, None) for key, row in ranks.items()})
    return {
        "raw_top1": "/".join(map(str, rows["top1"][:2])),
        "raw_top3": "/".join(map(str, rows["top3"][:2])),
        "raw_mrr": rows["mrr"],
    }


def overlap(left, right):
    a, b = set(left[:3]), set(right[:3])
    return len(a & b) / len(a | b) if a or b else None


def paired(refs, en, ar, free_en, free_ar, n_positions):
    """Keep joint absences separate from agreement and preserve both directions."""
    if en.keys() != ar.keys() or en.keys() != free_en.keys() or ar.keys() != free_ar.keys():
        raise ValueError("Different completed populations")
    eligible, qualifying, deltas, top, sets, hits = [], [], [], [], [], []
    seats, free, capacity_only, moves = [], [], [], []
    raw_top, raw_sets = [], []
    for key, card in refs.items():
        if key not in en:
            continue
        a, b = en[key], ar[key]
        for pid in sorted(a.scores.keys() & b.scores.keys()):
            qualifying.append((pid in a.ranking, pid in b.ranking))
            deltas.append(a.scores[pid] - b.scores[pid])
        eligible.append((a.scores.keys() - b.scores.keys(), b.scores.keys() - a.scores.keys()))
        if not card.acceptable:
            continue
        raw_top.append((list(a.scores)[:1], list(b.scores)[:1]))
        raw_sets.append(overlap(list(a.scores), list(b.scores)))
        top.append((a.ranking[:1], b.ranking[:1]))
        sets.append(overlap(a.ranking, b.ranking))
        hits.append(
            (
                bool(card.acceptable.intersection(a.ranking[:3])),
                bool(card.acceptable.intersection(b.ranking[:3])),
            )
        )
        seats.append((a.assigned, b.assigned))
        free.append((free_en[key].assigned, free_ar[key].assigned))
        if free[-1][0] == free[-1][1] and free[-1][0] is not None and a.ranking == b.ranking:
            capacity_only.append(seats[-1])
        if a.assigned and b.assigned and a.assigned != b.assigned:
            moves.append((a.assigned, b.assigned))

    def directions(rows):
        return [sum(bool(a) and not b for a, b in rows), sum(bool(b) and not a for a, b in rows), len(rows)]

    def jaccard(values):
        defined = [s for s in values if s is not None]
        return [round(mean(defined), 6) if defined else None, len(defined)]

    return {
        "eligibility": [
            sum(len(a) for a, _ in eligible),
            sum(len(b) for _, b in eligible),
            len(en) * n_positions,
        ],
        "threshold_edges": directions(qualifying),
        "score_abs_mean_max": [round(mean(map(abs, deltas)), 7), round(max(map(abs, deltas)), 7)]
        if deltas
        else None,
        "higher_en_ar": [sum(d > 0 for d in deltas), sum(d < 0 for d in deltas), len(deltas)],
        "raw_top1_same": [sum(a == b and bool(a) for a, b in raw_top), len(raw_top)],
        "raw_top3_jaccard": jaccard(raw_sets),
        "top1_same": [sum(a == b and bool(a) for a, b in top), len(top)],
        "both_empty": sets.count(None),
        "top1_available": directions(top),
        "top3_jaccard": jaccard(sets),
        "top3_hit": directions(hits),
        "assigned": directions(seats),
        "assigned_unconstrained": directions(free),
        "capacity_only": directions(capacity_only)[:2],
        "position_changes_both_assigned": [len(moves), sum(bool(a and b) for a, b in seats)],
        "position_changes_including_absence": [sum(a != b for a, b in seats), len(seats)],
        "position_changes_unconstrained": [sum(a != b for a, b in free), len(free)],
    }


def independent_cutoffs(request, outcomes):
    """Prove optimality per role only when each person has at most one surviving edge."""
    from app.services.scorer import SCORE_SCALE_FACTOR

    if request.locked_overrides or any(p.min_seats for p in request.positions):
        raise ValueError("Cutoff proof requires no locks or seat minima")
    competitors = {p.position_id: [] for p in request.positions}
    for key, case in outcomes.items():
        if len(case.ranking) > 1:
            raise ValueError("Coupled positions require a global optimality check")
        for pid in case.ranking:
            competitors[pid].append((round(case.scores[pid] * SCORE_SCALE_FACTOR), key))
    gaps = {}
    for role in request.positions:
        pid = role.position_id
        scores = sorted(competitors[pid], reverse=True)
        k = role.max_seats
        if any(s <= 0 for s, _ in scores):
            raise ValueError("Positive scaled scores required")
        selected = [s for s, key in scores if outcomes[key].assigned == pid]
        if selected != [s for s, _ in scores[:k]]:
            raise ValueError("Solver did not select the highest scaled scores")
        if len(scores) > k:
            gaps[pid] = scores[k - 1][0] - scores[k][0]
    return gaps
