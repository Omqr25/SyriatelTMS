"""Exact, domain-scoped terminology for synthetic shadow comparisons only."""

from functools import cached_property
from hashlib import sha256
from pathlib import Path
import re
from typing import Annotated, Literal

from pydantic import BaseModel, ConfigDict, Field, model_validator

from app.schemas.assessment import RegistryVersion
from app.services.text_matching import compile_phrase_pattern, normalize_text

Domain = Literal["major", "skill"]
REGISTRY_PATH = Path(__file__).parents[1] / "data" / "terminology.test-v1.json"
SEED_DIGEST = "5c1cd4d9ea055c928593b8120471a99d7b480e037f6beb8dc61fae2448a0045c"
UNKNOWN = {"", "unknown", "n/a", "غير معروف"}
V1_NEGATION = re.compile(r"\b(no|not|never|without|لا|ليس|بدون|لم|غير)\b")
NEGATION = re.compile(
    r"\b(no|not|never|without|cannot|\w+n['’]t|lacks?|لا|ليس|لست|بدون|دون|لم|لن|غير)\b"
)


class Concept(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True, frozen=True)

    id: str = Field(pattern=r"^(major|skill)\.[a-z][a-z0-9_]{0,63}$")
    domain: Domain
    en: str = Field(pattern="[A-Za-z]", max_length=150)
    ar: str = Field(pattern="[ء-ي]", max_length=150)
    aliases: tuple[Annotated[str, Field(max_length=150)], ...] = Field(max_length=100)
    scope: Literal["test-only"]
    status: Literal["approved", "draft"]
    revision: int = Field(ge=1)

    @cached_property
    def terms(self) -> tuple[str, ...]:
        return tuple(normalize_text(label) for label in (self.en, self.ar, *self.aliases))

    @model_validator(mode="after")
    def validate_labels(self):
        if not self.id.startswith(self.domain + "."):
            raise ValueError("Concept ID and domain disagree")
        if any(t in UNKNOWN or NEGATION.search(t) or not any(c.isalnum() for c in t) for t in self.terms):
            raise ValueError("Invalid concept label")
        return self


class _Snapshot(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    version: Literal["test-v1"]
    concepts: list[Concept] = Field(min_length=1, max_length=500)


class _Publication(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    parent: RegistryVersion
    concepts: list[Concept] = Field(min_length=1, max_length=500)


class AliasCollision(ValueError):
    pass


class Registry:
    def __init__(self, snapshot: _Snapshot | _Publication, version: RegistryVersion = "test-v1"):
        self.version = version
        self.concepts = tuple(snapshot.concepts)
        self.approved = tuple(c for c in snapshot.concepts if c.status == "approved")
        self._index: dict[tuple[Domain, str], Concept] = {}
        ids = set()
        for concept in snapshot.concepts:
            if len(set(concept.terms)) != len(concept.terms):
                raise AliasCollision("Duplicate normalized label")
            if concept.id in ids:
                raise ValueError("Duplicate concept ID")
            ids.add(concept.id)
            if concept.status != "approved":
                continue
            for term in concept.terms:
                key = (concept.domain, term)
                if key in self._index:
                    raise AliasCollision("Conflicting active alias")
                self._index[key] = concept

    def resolve(self, domain: Domain, label: str) -> Concept | None:
        return self._index.get((domain, normalize_text(label)))


def load_registry(version: RegistryVersion, snapshot_text: str | None = None) -> Registry:
    # Hash the exact stored bytes, including the parent so restore is a new revision.
    if snapshot_text is not None:
        if sha256(snapshot_text.encode()).hexdigest()[:32] != version:
            raise ValueError("Registry digest mismatch")
        return Registry(_Publication.model_validate_json(snapshot_text), version)
    raw = REGISTRY_PATH.read_bytes()
    if sha256(raw).hexdigest() != SEED_DIGEST:
        raise ValueError("Seed changed without publication")
    snapshot = _Snapshot.model_validate_json(raw)
    if snapshot.version != version:
        raise ValueError("Unknown registry version")
    return Registry(snapshot)


def negated(
    terms: tuple[str, ...], segments: tuple[str, ...], pattern: re.Pattern[str] = NEGATION,
) -> bool:
    return any(
        pattern.search(segment)
        and any(compile_phrase_pattern(term).search(segment) for term in terms)
        for segment in segments
    )
