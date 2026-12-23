"""Collect development inputs once and require a full Phase 8A replay before comparisons."""

import asyncio
import json
from dataclasses import dataclass, replace
from pathlib import Path

from app.schemas.allocation import ScoringWeights
from app.schemas.assessment import AssessmentCandidate
from app.services.embedder import build_candidate_vectors
from tests.phase8 import evaluation, metrics, runner
from tests.phase8.cohort import Card, cards

ARCHIVE = Path(__file__).resolve().parents[3] / "docs/matching-phase-8/real-model"
CONTROLS = {
    name: json.loads((ARCHIVE / name / "configuration.json").read_text())
    for name in ("default", "experiment")
}


class CachedEncoder:
    """Keep exact ordered batches (including padding context) in this run only."""

    def __init__(self, model):
        self.model = model
        self.model_version = model.model_version
        self.revision = model.revision
        self.dimension = model.dimension
        self.cache = {}

    def encode_texts(self, texts, *, role=None):
        preprocessing = runner.PREPROCESSING if role is None else "strip-v1"
        key = (self.model_version, self.revision, preprocessing, "faceted-v1", role, tuple(texts))
        if key not in self.cache:
            self.cache[key] = self.model.encode_texts(texts, role=role)
        return self.cache[key]


@dataclass
class Pool:
    references: dict[str, Card]
    candidates: list[AssessmentCandidate]
    skipped: dict[str, str]


async def collect(model):
    pools, extraction = {}, {}
    for lang in ("mixed", "en", "ar"):
        refs = {c.key: c for c in cards("development", document_language=None if lang == "mixed" else lang)}
        if lang != "mixed":
            for original, card in zip(
                pools["mixed", "structured"].references.values(), refs.values(), strict=True
            ):
                if replace(card, language=original.language, truth=original.truth) != original:
                    raise ValueError("Translation changed application or labels")
        structured = []
        for card in refs.values():
            structured.append(
                AssessmentCandidate(
                    candidate_id=card.key,
                    metadata=card.metadata,
                    parsed_cv=card.truth,
                    vectors=build_candidate_vectors(card.metadata, card.truth, model),
                )
            )
        pools[lang, "structured"] = Pool(refs, structured, {})
        print(lang, "structured complete", flush=True)
    for lang in ("mixed", "en", "ar"):
        refs = pools[lang, "structured"].references
        parsed, skipped, fields = [], {}, {}
        rows = list(refs.values())
        # Bound the number of simultaneous document conversion subprocesses.
        for start in range(0, len(rows), 2):
            batch = rows[start : start + 2]
            results = await asyncio.gather(*(evaluation.ingest(c, model) for c in batch))
            for card, response in zip(batch, results, strict=True):
                fields[card.key] = (card.language, metrics.extraction(card, response))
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
        pools[lang, "parsed"] = Pool(refs, parsed, skipped)
        extraction[lang] = metrics.summarize(list(fields.values()))
        print(lang, "documents complete", flush=True)
    return pools, extraction


def replay(model, roles, pools, extraction):
    for name, pin in CONTROLS.items():
        weights = ScoringWeights(**pin["weights"])
        if runner.configuration(model, weights, pin["threshold"]) != pin:
            raise ValueError("Phase 8A configuration drift")
        reports, outcomes = {}, {}
        for key, pool in pools.items():
            reports[key], outcomes[key] = evaluation.evaluate_path(
                pool.candidates, roles, pool.references, pool.skipped, model, weights, pin["threshold"]
            )
        result = {"extraction": extraction["mixed"], "paired_checks": {}}
        for path, comparison in (("structured", "paired_structured"), ("parsed", "paired_documents")):
            result[path] = reports["mixed", path]
            result[comparison] = metrics.paired_documents(outcomes["en", path], outcomes["ar", path])
        for lang in ("en", "ar"):
            ref, doc = reports[lang, "structured"], reports[lang, "parsed"]
            result["paired_checks"][lang] = {
                "structured": ref["reviewed"]["overall"],
                "structured_status": ref["reviewed_status"],
                "extraction": extraction[lang]["overall"],
                "reviewed": doc["reviewed"]["overall"],
                "status": doc["reviewed_status"],
                "eligibility": doc["eligibility"]["aliases"]["overall"],
            }
        if result != json.loads((ARCHIVE / name / "development.json").read_text()):
            raise ValueError(f"Phase 8A {name} results changed")
        print(name, "matched Phase 8A", flush=True)


def aligned_positions(model, roles):
    """Use the same bilingual role names as the paired CVs, preserving the frozen control."""
    from app.schemas.position import PositionEmbedRequest
    from app.services.embedder import build_position_vectors
    from tests.phase8.cohort import PAIRED_TITLES, TRACKS

    translations = {
        track[0]: (track[1], aligned) for track, aligned in zip(TRACKS, PAIRED_TITLES, strict=True)
    }
    result = []
    for p in roles:
        original, aligned = translations[p.title]
        # The frozen assessment drops description and target majors after embedding.
        request = PositionEmbedRequest(
            position_id=p.position_id,
            title=p.title,
            description=original,
            required_skills=p.required_skills,
            preferred_skills=p.preferred_skills,
            target_majors=p.constraints.required_majors or ["Computer Science"],
        )
        if build_position_vectors(request, model) != p.vectors:
            raise ValueError("Cannot reconstruct original role inputs")
        vectors = build_position_vectors(request.model_copy(update={"description": aligned}), model)
        # Keep even batch-padding roundoff out of the other two facets.
        updated = p.vectors.model_copy(update={"practical": vectors.practical})
        result.append(p.model_copy(update={"vectors": updated}))
    return result
