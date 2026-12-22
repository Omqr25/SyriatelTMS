"""Phase 8 comparison using the actual ingestion, eligibility, scoring and solver paths."""

from collections import Counter
from hashlib import sha256
from io import BytesIO
from types import SimpleNamespace

import numpy as np
from fastapi import UploadFile

from app.api.v1.candidates import ingest_candidate
from app.core.config import settings
from app.schemas.allocation import AllocationSolveRequest
from app.schemas.assessment import (
    AssessmentCandidate,
    ReviewedPair,
    ReviewedSolveRequest,
    TerminologyRequest,
)
from app.services.assessment import assess, reviewed_eligibility
from app.services.constraints import evaluate_eligibility
from app.services.embedder import build_candidate_vectors
from app.services.scorer import score_pairs
from app.services.solver import solve_allocations
from app.services.suggestions import MODEL, SuggestionIndex, SuggestionRequest
from app.services.terminology import load_registry
from tests.conftest import offline_concept_encode
from tests.phase8 import metrics
from tests.phase8.cohort import cards, positions

REGISTRY = load_registry("test-v1")
TERMS = {"required_majors", "must_have_keywords"}


class OfflineEncoder:
    model_version = "offline-concept-encoder"
    revision = None

    def encode_texts(self, texts, *, role):
        return [offline_concept_encode(text) for text in texts]


async def ingest(card, model):
    if settings.EXTRACTION_LLM_BASE_URL:
        raise ValueError("Phase 8 requires local extraction")
    request = SimpleNamespace(app=SimpleNamespace(state=SimpleNamespace(embedding_model=model)))
    filename, content = card.document()
    return await ingest_candidate(
        request, UploadFile(BytesIO(content), filename=filename), card.metadata.model_dump_json()
    )


def resolve(card, pair):
    resolutions = []
    for rule in pair.rules:
        action = None
        if pair.state == rule.state == "needs_review":
            action = card.decisions.get((pair.position_id, rule.rule))
            if action is None:
                raise ValueError("Missing scripted resolution. Keep the case open for review.")
        resolutions.append(action)
    return ReviewedPair(assessment=pair, resolutions=resolutions)


def review_summary(rows, observations=()):
    result = metrics.summarize([(card.language, row) for card, row, _ in rows])
    for language, group in result.items():
        counts = [n for card, _, n in rows if language in ("overall", card.language)]
        group["rules_per_applicant"] = [sum(counts), len(counts)]
        timed = [o for o in observations if language in ("overall", o.language)]
        if len(timed) > sum(counts):
            raise ValueError("More timed observations than actionable rules")
        group.update(metrics.workload(timed))
    return result


def suggestion_recall(card, model, index, rules):
    if not card.concept or model.model_version != MODEL:
        return 0, 0
    if not any(rule == "required_majors" for _, rule in rules):
        return 0, 1
    request = SuggestionRequest(
        domain="major",
        terms=[card.metadata.major],
        registry_version=REGISTRY.version,
    )
    groups = index.retrieve(request, REGISTRY, model)["groups"]
    return any(c["id"] == card.concept for group in groups for c in group["concepts"]), 1


def compare(batch, references, model, observations):
    pairs = assess(batch, REGISTRY).pairs
    legacy = evaluate_eligibility(batch.candidates, batch.positions)
    reviews, before, after = [], [], []
    mask = np.zeros_like(legacy.eligibility_matrix, dtype=bool)
    index = SuggestionIndex()
    width = len(batch.positions)
    for i, candidate in enumerate(batch.candidates):
        card = references[candidate.candidate_id]
        old, current, old_terms, new_terms, rules = {}, {}, set(), set(), set()
        for j, pair in enumerate(pairs[i * width : (i + 1) * width]):
            if (pair.candidate_id, pair.position_id) != (card.key, batch.positions[j].position_id):
                raise ValueError("Assessment order changed")
            pid = pair.position_id
            previous = {r.rule for r in legacy.disqualifications.get((i, j), [])}
            failures = {r.rule for r in pair.rules if r.state == "ineligible"}
            if previous and previous <= TERMS:
                old_terms.add(pid)
            if failures and failures <= TERMS:
                new_terms.add(pid)
            old[pid] = "ineligible" if previous else "eligible"
            current[pid] = pair.state
            mask[i, j] = pair.state == "eligible"
            if pair.state == "needs_review":
                rules.update((pid, r.rule) for r in pair.rules if r.state == "needs_review")
            reviews.append(resolve(card, pair))
        before.append((card, metrics.eligibility(card, old, old_terms, set()), 0))
        row = metrics.eligibility(card, current, new_terms, rules)
        row["suggestion_top3"] = suggestion_recall(card, model, index, rules)
        after.append((card, row, len(rules)))
    gates = {"baseline": review_summary(before), "aliases": review_summary(after, observations)}
    return reviews, legacy.eligibility_matrix, mask, gates


def solve_and_check(request, model, registry, mask, scores, skipped):
    reasons = dict(skipped)
    solved = solve_allocations(request, registry=registry, model_version=model.model_version)
    if solved.solver_status not in {"OPTIMAL", "FEASIBLE"}:
        raise RuntimeError("No feasible evaluation result")
    assigned = {a.candidate_id: a.position_id for a in solved.assignments}
    reasons.update({u.candidate_id: u.reason for u in solved.unassigned_candidates})
    seats = Counter(assigned.values())
    for i, candidate in enumerate(request.candidates):
        pid = assigned.get(candidate.candidate_id)
        if pid is not None:
            j = scores.position_ids.index(pid)
            if not mask[i, j] or scores.total_scores[i, j] < request.min_match_threshold:
                raise RuntimeError("Unauthorized solver edge")
    if (
        len(assigned) != len(solved.assignments)
        or assigned.keys() & reasons.keys()
        or len(reasons) != len(solved.unassigned_candidates) + len(skipped)
        or assigned.keys() | reasons.keys() != set(scores.candidate_ids) | skipped.keys()
        or any(seats[p.position_id] > p.max_seats for p in request.positions)
    ):
        raise RuntimeError("Invalid allocation accounting")
    return assigned, reasons, solved.solver_status


def evaluate_path(candidates, roles, references, skipped, model, weights, threshold, observations=()):
    batch = TerminologyRequest(
        candidates=candidates,
        positions=roles,
        policy_version="shadow-v2",
        registry_version=REGISTRY.version,
    )
    reviews, old, eligible, gates = compare(batch, references, model, observations)
    baseline = AllocationSolveRequest(candidates=candidates, positions=roles)
    reviewed = ReviewedSolveRequest(
        **batch.model_dump(),
        weights=weights,
        min_match_threshold=threshold,
        reviewed_pairs=reviews,
        locked_overrides=[],
        snapshot_version=sha256(batch.model_dump_json().encode()).hexdigest(),
    )
    control = reviewed.model_copy(
        update={"weights": baseline.weights, "min_match_threshold": baseline.min_match_threshold}
    )
    final = reviewed_eligibility(batch, reviews, REGISTRY).eligibility_matrix
    report = {"eligibility": gates}
    outcomes = {}
    for stage, mask, request, registry in (
        ("baseline", old, baseline, None),
        ("aliases_preview", eligible, None, REGISTRY),
        ("reviewed_default", final, control, REGISTRY),
        ("reviewed", final, reviewed, REGISTRY),
    ):
        scoring = request or baseline
        scores = score_pairs(candidates, roles, scoring.weights, registry=registry)
        ranks = {
            c.candidate_id: [
                p.position_id
                for p in scores.top_eligible_alternatives(
                    i,
                    mask,
                    limit=3,
                    min_score=scoring.min_match_threshold,
                )
            ]
            for i, c in enumerate(candidates)
        }
        assigned, reasons = {}, {}
        # A provisional ranking is the only valid output with actionable cases open.
        if request is not None:
            assigned, reasons, report[stage + "_status"] = solve_and_check(
                request, model, registry, mask, scores, skipped
            )
        rows = []
        for key, card in references.items():
            row = metrics.outcomes(card, ranks.get(key), assigned.get(key), reasons.get(key))
            if request is None:
                row = {name: row[name] for name in ("top1", "top3")}
            if stage == "reviewed":
                outcomes[key] = row
            rows.append((card.language, row))
        report[stage] = metrics.summarize(rows)
    return report, outcomes


async def documents(references, roles, model, weights, threshold, observations=()):
    parsed, fields, skipped = [], [], {}
    for card in references.values():
        response = await ingest(card, model)
        fields.append((card.language, metrics.extraction(card, response)))
        if response.extraction_status != "completed":
            skipped[card.key] = response.extraction_status
            continue
        parsed.append(
            AssessmentCandidate(
                candidate_id=card.key,
                metadata=card.metadata,
                parsed_cv=response.parsed_cv,
                vectors=response.vectors,
            )
        )
    report, outcomes = evaluate_path(parsed, roles, references, skipped, model, weights, threshold, observations)
    return metrics.summarize(fields), report, outcomes


def structured(references, roles, model, weights, threshold):
    candidates = [
        AssessmentCandidate(
            candidate_id=card.key,
            metadata=card.metadata,
            parsed_cv=card.truth,
            vectors=build_candidate_vectors(card.metadata, card.truth, model),
        )
        for card in references.values()
    ]
    return evaluate_path(candidates, roles, references, {}, model, weights, threshold)


async def evaluate(split, model, weights, threshold, observations):
    roles = positions(model)
    references = {card.key: card for card in cards(split)}
    control, _ = structured(references, roles, model, weights, threshold)
    fields, parsed, _ = await documents(references, roles, model, weights, threshold, observations)
    # Separate solves keep translations out of competition for the same seats.
    paired, paired_truth, checks = {}, {}, {}
    for language in ("en", "ar"):
        translated = {card.key: card for card in cards(split, document_language=language)}
        truth, paired_truth[language] = structured(translated, roles, model, weights, threshold)
        extraction, report, paired[language] = await documents(translated, roles, model, weights, threshold)
        checks[language] = {
            "structured": truth["reviewed"]["overall"],
            "structured_status": truth["reviewed_status"],
            "extraction": extraction["overall"],
            "reviewed": report["reviewed"]["overall"],
            "status": report["reviewed_status"],
            "eligibility": report["eligibility"]["aliases"]["overall"],
        }
    return {
        "extraction": fields,
        "structured": control,
        "parsed": parsed,
        "paired_checks": checks,
        "paired_structured": metrics.paired_documents(paired_truth["en"], paired_truth["ar"]),
        "paired_documents": metrics.paired_documents(paired["en"], paired["ar"]),
    }
