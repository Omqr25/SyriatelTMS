"""Optional, process-local retrieval. No allocation or decision inputs."""

from collections import OrderedDict
import re
from threading import Lock
from typing import Annotated

import numpy as np
from pydantic import BaseModel, ConfigDict, Field

from app.schemas.assessment import CITY_IDS, RegistryVersion
from app.services.embedder import EmbeddingModel
from app.services.terminology import NEGATION, UNKNOWN, Domain, Registry
from app.services.text_matching import normalize_text

MODEL = "BAAI/bge-m3"
PREPROCESSING = "qualification-v1"
CITIES = CITY_IDS | set(map(normalize_text, (
    "دمشق", "حلب", "حمص", "حماة", "اللاذقية", "طرطوس", "إدلب", "دير الزور",
    "الرقة", "الحسكة", "درعا", "القنيطرة", "السويداء", "جبلة", "القامشلي",
)))
CITY = re.compile(r"\b(?:" + "|".join(map(re.escape, CITIES)) + r")\b")


class SuggestionRequest(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    registry_version: RegistryVersion
    domain: Domain
    terms: list[Annotated[str, Field(max_length=100)]] = Field(max_length=32)


def _qualification(text: str) -> str | None:
    term = normalize_text(text)
    if (term in UNKNOWN or NEGATION.search(term) or CITY.search(term)
            or not re.fullmatch(r"[a-zء-ي .+#&()-]{1,100}", term)
            or not any(c.isalpha() for c in term) or len(term.split()) > 8):
        return None
    return term


class SuggestionIndex:
    def __init__(self):
        self._lock = Lock()
        self._revision = None
        self._cache = OrderedDict()
        self.inference_calls = 0
        self.invalidations = 0

    def retrieve(self, request: SuggestionRequest, registry: Registry, model: EmbeddingModel | None) -> dict:
        if model is None or model.model_version != MODEL or request.registry_version != registry.version:
            raise RuntimeError("suggestions_unavailable")
        revision = model.revision
        if not re.fullmatch("[a-f0-9]{40}", revision or "") or not self._lock.acquire(blocking=False):
            raise RuntimeError("suggestions_unavailable")
        try:
            pins = (revision, PREPROCESSING, registry.version)
            if pins != self._revision:
                self.invalidations += len(self._cache)
                self._cache.clear()
                self._revision = pins
            return {
                "model": MODEL, "model_revision": revision, "preprocessing": PREPROCESSING,
                "registry_version": registry.version, "domain": request.domain,
                "groups": self._rank(request, registry, model),
            }
        finally:
            self._lock.release()

    def _rank(self, request: SuggestionRequest, registry: Registry, model: EmbeddingModel) -> list[dict]:
        domain = request.domain
        concepts = [c for c in registry.approved if c.domain == domain]
        queries = {}
        for i, raw in enumerate(request.terms):
            term = _qualification(raw)
            if term and registry.resolve(domain, term) is None:
                queries.setdefault(term, i)
        if not queries or not concepts:
            return []

        labels = {c.id: (normalize_text(c.en), normalize_text(c.ar)) for c in concepts}
        terms = dict.fromkeys([*queries, *(t for pair in labels.values() for t in pair)])
        keys = {
            t: (domain, "ar" if re.search("[ء-ي]", t) else "en", t)
            for t in terms
        }
        missing = [t for t in terms if keys[t] not in self._cache]
        if missing:
            self.inference_calls += 1
            vectors = np.asarray(model.encode_texts(missing), dtype=np.float32)
            if (vectors.shape != (len(missing), model.dimension) or not np.isfinite(vectors).all()
                    or not np.allclose(np.linalg.norm(vectors, axis=1), 1, atol=0.01)):
                raise ValueError("invalid_suggestion_vectors")
            self._cache.update((keys[t], v.copy()) for t, v in zip(missing, vectors, strict=True))
        for key in keys.values():
            self._cache.move_to_end(key)
        vectors = {t: self._cache[k] for t, k in keys.items()}
        while len(self._cache) > 2048:
            self._cache.popitem(last=False)

        groups = []
        for term, index in queries.items():
            # Best bilingual label per concept. The score never leaves retrieval.
            def rank(c):
                return -max(vectors[term] @ vectors[label] for label in labels[c.id]), c.id

            groups.append({
                "index": index, "language": keys[term][1],
                "concepts": [c.model_dump(include={"id", "en", "ar", "revision"})
                             for c in sorted(concepts, key=rank)[:3]],
            })
        return groups
