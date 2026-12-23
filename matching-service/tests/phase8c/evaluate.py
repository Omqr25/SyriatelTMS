"""One reviewed gate and two weight sets, applied to identical inputs."""

import asyncio
from collections import Counter
from hashlib import sha256
from types import SimpleNamespace

from fastapi import HTTPException

from app.schemas.allocation import ScoringWeights
from app.schemas.assessment import (
    AssessmentCandidate,
    AssessmentMetadata,
    AssessmentPosition,
    ReviewedSolveRequest,
    TerminologyRequest,
)
from app.schemas.candidate import ParsedCV
from app.schemas.position import PositionEmbedRequest
from app.services.assessment import assess, reviewed_eligibility
from app.services.embedder import build_candidate_vectors, build_position_vectors
from app.services.scorer import score_pairs
from app.services.solver import solve_allocations
from tests.phase8 import evaluation, metrics
from tests.phase8b.comparison import ranked
from tests.phase8c.documents import render

REGISTRY = evaluation.REGISTRY
CAPACITIES = ("limited", "ample")


def positions(jobs, model):
    roles = []
    for job in jobs:
        request = PositionEmbedRequest(
            **{k: v for k, v in job.items() if k in PositionEmbedRequest.model_fields}
        )
        if request.responsibilities or not request.description:
            raise ValueError("Aligned description required")
        roles.append(
            AssessmentPosition(
                **{k: v for k, v in job.items() if k in AssessmentPosition.model_fields},
                vectors=build_position_vectors(request, model),
            )
        )
    return roles


def card(case, label, lang):
    variant = case["variants"][lang]
    return SimpleNamespace(
        key=case["id"],
        language=lang,
        metadata=AssessmentMetadata(**variant["metadata"]),
        truth=ParsedCV(**variant["parsed_cv"]),
        acceptable=set(label["acceptable"]),
        admissible=set(label["admissible"]),
        expected=label["pairs"],
        decisions={
            (p, r): a for p, pair in label["pairs"].items() for r, a in pair["resolutions"].items() if a
        },
        document=lambda: render(case, lang),
        status=label["extraction_status"],
    )


def extraction(ref, response):
    row = metrics.extraction(ref, response)
    row["expected_status"] = (response.extraction_status == ref.status, 1)
    actual = response.parsed_cv
    errors = {}
    for field, expected in ref.truth.model_dump(exclude={"cv_completeness_score"}).items():
        row.setdefault(field, (0, 0))
        value = getattr(actual, field) if actual else None
        if expected and value != expected:
            errors[field] = "changed" if value else "missing"
        if not expected and value:
            errors[field] = "invented"
    total = row["present_fields"][1]
    row["missing"] = (list(errors.values()).count("missing"), total)
    row["changed"] = (list(errors.values()).count("changed"), total)
    return row, errors


async def collect(refs, model, documents):
    candidates, skipped, fields, errors = [], {}, {}, {}

    async def ingest(ref):
        try:
            return await evaluation.ingest(ref, model)
        except HTTPException as error:
            if error.status_code >= 500:
                raise
            return SimpleNamespace(extraction_status="failed", parsed_cv=None)

    rows = list(refs.values())
    for i in range(0, len(rows), 2):
        chunk = rows[i : i + 2]
        if documents:
            responses = await asyncio.gather(*(ingest(ref) for ref in chunk))
        for index, ref in enumerate(chunk):
            if documents:
                result = responses[index]
                fields[ref.key], errors[ref.key] = extraction(ref, result)
                if result.extraction_status != "completed":
                    skipped[ref.key] = result.extraction_status
                    continue
                if result.extraction_method != "fallback_heuristic":
                    raise ValueError("Extractor drift")
                cv, vectors = result.parsed_cv, result.vectors
            else:
                cv = ref.truth
                vectors = build_candidate_vectors(ref.metadata, cv, model)
            candidates.append(
                AssessmentCandidate(
                    candidate_id=ref.key, metadata=ref.metadata, parsed_cv=cv, vectors=vectors
                )
            )
        if (i + len(chunk)) % 20 == 0:
            print("Processed", i + len(chunk), flush=True)
    return candidates, skipped, fields, errors


def gates(ref, pairs):
    states, terms, rules = {}, set(), set()
    reasons, deviations = Counter(), []
    alias = unknown = recognized = routed = rule_count = 0
    for pair in pairs:
        pid = pair.position_id
        expected = ref.expected[pid]
        states[pid] = pair.state
        actual = {r.rule: r.state for r in pair.rules}
        if pair.state != expected["state"] or actual != expected["rules"]:
            deviations.append([pid, pair.state, actual])
        failed = {r.rule for r in pair.rules if r.state == "ineligible"}
        if failed and failed <= evaluation.TERMS:
            terms.add(pid)
        for rule in expected["aliases"]:
            alias += 1
            recognized += any(
                r.rule == rule and r.state == "eligible" and bool(r.concept_id) for r in pair.rules
            )
        if expected["state"] != "ineligible":
            for rule in expected["unknown"]:
                unknown += 1
                routed += pair.state == "needs_review" and actual.get(rule) == "needs_review"
        rule_count += len(pair.rules)
        if pair.state == "needs_review":
            for r in pair.rules:
                if r.state == "needs_review":
                    rules.add((pid, r.rule))
                    reasons[r.rule + "/" + r.reason] += 1
    row = metrics.eligibility(ref, states, terms, rules)
    row.update(
        alias_recognition=(recognized, alias),
        unknown_review=(routed, unknown),
        missed_rules=(len(ref.decisions.keys() - rules), len(ref.decisions)),
        unresolved_before_script=(len(rules), rule_count),
        pair_or_rule_mismatch=(len(deviations), len(pairs)),
    )
    return row, reasons, deviations


def prepare(refs, candidates, roles):
    batch = TerminologyRequest(
        candidates=candidates, positions=roles, policy_version="shadow-v2", registry_version=REGISTRY.version
    )
    pairs = assess(batch, REGISTRY).pairs
    reviews = [evaluation.resolve(refs[p.candidate_id], p) for p in pairs]
    mask = reviewed_eligibility(batch, reviews, REGISTRY).eligibility_matrix
    quality, reasons, deviations = {}, {}, {}
    n = len(roles)
    for i, c in enumerate(candidates):
        key = c.candidate_id
        ref = refs[key]
        group = pairs[i * n : (i + 1) * n]
        if [(p.candidate_id, p.position_id) for p in group] != [(key, r.position_id) for r in roles]:
            raise ValueError("Assessment order drift")
        row, reasons[key], deviations[key] = gates(ref, group)
        allowed = {r.position_id for j, r in enumerate(roles) if mask[i, j]}
        row["mandatory_bypass"] = (len(allowed - ref.admissible), n - len(ref.admissible))
        row["lost_permissions"] = (len(ref.admissible - allowed), len(ref.admissible))
        quality[key] = row
    return batch, reviews, mask, quality, reasons, deviations


def solve(batch, reviews, model, weights, threshold, ranks, capacity, skipped):
    if capacity == "ample":
        batch = batch.model_copy(
            update={
                "positions": [
                    p.model_copy(update={"max_seats": len(batch.candidates), "min_seats": 0})
                    for p in batch.positions
                ]
            }
        )
    request = ReviewedSolveRequest(
        **batch.model_dump(),
        reviewed_pairs=reviews,
        locked_overrides=[],
        weights=weights,
        min_match_threshold=threshold,
        snapshot_version=sha256(batch.model_dump_json().encode()).hexdigest(),
    )
    result = solve_allocations(request, registry=REGISTRY, model_version=model.model_version)
    assigned = {a.candidate_id: a.position_id for a in result.assignments}
    reasons = {u.candidate_id: u.reason for u in result.unassigned_candidates}
    seats = Counter(assigned.values())
    if (
        result.solver_status != "OPTIMAL"
        or result.snapshot_version != request.snapshot_version
        or len(assigned) != len(result.assignments)
        or len(reasons) != len(result.unassigned_candidates)
        or assigned.keys() & reasons.keys()
        or assigned.keys() | reasons.keys() != ranks.keys()
        or {e.candidate_id for e in result.explanations} != ranks.keys()
        or any(p not in ranks[k] or ranks[k][p] < threshold for k, p in assigned.items())
        or any(seats[p.position_id] > p.max_seats for p in request.positions)
    ):
        raise ValueError("Invalid reviewed solve")
    audit = {
        "solver": result.solver_status,
        "assigned": len(assigned),
        "duplicate": 0,
        "over_max": 0,
        "failed_pending_or_below": 0,
        "explanations": len(result.explanations),
        "deficits": {p.position_id: p.deficit for p in result.unfilled_positions},
    }
    return assigned, reasons | skipped, {a.candidate_id: a.review_reasons for a in result.assignments}, audit


def ranking(ref, raw, filtered):
    row = {}
    for prefix, choices in (("raw_", raw), ("", filtered)):
        rank = next((i for i, p in enumerate(choices, 1) if p in ref.acceptable), None)
        eligible = int(bool(ref.acceptable))
        row[prefix + "top1"] = (rank == 1, eligible)
        row[prefix + "top3"] = (bool(rank and rank <= 3), eligible)
        row[prefix + "mrr"] = (1 / rank if rank else 0, eligible)
    good = ref.acceptable.intersection(raw)
    row["suppressed_options"] = (len(good.difference(filtered)), len(good))
    row["lost_last_correct"] = (bool(good and not good.intersection(filtered)), int(bool(good)))
    row["no_recommendation"] = (not filtered, 1)
    row["empty_rankable"] = (bool(ref.acceptable and not filtered), int(bool(ref.acceptable)))
    return row


def compare(model, refs, jobs, data, configs):
    candidates, skipped, fields, errors = data
    batch, reviews, mask, quality, reasons, deviations = prepare(refs, candidates, jobs)
    outputs = {}
    for name, pin in configs.items():
        weights = ScoringWeights(**pin["weights"])
        threshold = pin["threshold"]
        scores = score_pairs(candidates, jobs, weights, registry=REGISTRY)
        ranks = ranked(scores, mask)
        rows, audit, ledger = {}, {}, {}
        for key, ref in refs.items():
            raw = ranks.get(key, {})
            filtered = [p for p, s in raw.items() if s >= threshold]
            rows[key] = {
                "extraction": fields.get(key, {}),
                "eligibility": quality.get(key, {}),
                "ranking": ranking(ref, raw, filtered) if key in ranks else {},
            }
            ledger[key] = {
                "language": ref.language,
                "acceptable": sorted(ref.acceptable),
                "status": skipped.get(key, "completed"),
                "fields": errors.get(key, {}),
                "deviations": deviations.get(key, []),
                "scores": raw,
                "qualified": filtered,
            }
        # Save only the leading and acceptable components to diagnose later misses.
        for i, key in enumerate(scores.candidate_ids):
            row = ledger[key]
            focus = list(row["scores"])[:1] + row["acceptable"]
            row["components"] = {
                pid: [round(v, 7) for _, v in scores.breakdown(i, scores.position_ids.index(pid))]
                for pid in dict.fromkeys(focus)
                if pid in row["scores"]
            }
        for capacity in CAPACITIES:
            placed, unplaced, flags, audit[capacity] = solve(
                batch, reviews, model, weights, threshold, ranks, capacity, skipped
            )
            for key, ref in refs.items():
                pid, reason = placed.get(key), unplaced.get(key)
                ledger[key][capacity] = {"position": pid, "reason": reason, "flags": flags.get(key, [])}
                row = metrics.outcomes(ref, None, pid, reason)
                del row["top1"], row["top3"]
                row["assigned_all"] = (pid is not None, 1)
                row["flagged_assigned"] = (bool(flags.get(key)), int(pid is not None))
                for cause in ("capacity_full", "below_threshold", "all_ineligible", "needs_ocr", "failed"):
                    row[cause + "_all"] = (reason == cause, 1)
                rows[key][capacity] = row
        outputs[name] = (rows, audit, ledger, reasons)
    return outputs
