"""Exact, domain-scoped terminology for synthetic shadow comparisons only."""

from functools import cached_property
from pathlib import Path
import re
from typing import Literal

from pydantic import BaseModel, ConfigDict, Field, model_validator

from app.schemas.assessment import RegistryVersion
from app.services.text_matching import compile_phrase_pattern, normalize_text

Domain = Literal["major", "skill"]
REGISTRY_PATH = Path(__file__).parents[1] / "data" / "terminology.test-v1.json"
UNKNOWN = {"", "unknown", "n/a", "غير معروف"}
V1_NEGATION = re.compile(r"\b(no|not|never|without|لا|ليس|بدون|لم|غير)\b")
NEGATION = re.compile(
    r"\b(no|not|never|without|cannot|\w+n['’]t|lacks?|لا|ليس|لست|بدون|دون|لم|لن|غير)\b"
)


class Concept(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True, frozen=True)

    id: str = Field(pattern=r"^(major|skill)\.[a-z][a-z0-9_]*$")
    domain: Domain
    en: str = Field(pattern="[A-Za-z]")
    ar: str = Field(pattern="[ء-ي]")
    aliases: tuple[str, ...]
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
        if len(set(self.terms)) != len(self.terms):
            raise ValueError("Duplicate normalized label")
        return self


class _Snapshot(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    version: RegistryVersion
    concepts: list[Concept] = Field(min_length=1)


class Registry:
    def __init__(self, snapshot: _Snapshot):
        self.version = snapshot.version
        self.approved = tuple(c for c in snapshot.concepts if c.status == "approved")
        self._index: dict[tuple[Domain, str], Concept] = {}
        ids = set()
        for concept in snapshot.concepts:
            if concept.id in ids:
                raise ValueError("Duplicate concept ID")
            ids.add(concept.id)
            if concept.status != "approved":
                continue
            for term in concept.terms:
                key = (concept.domain, term)
                if key in self._index:
                    raise ValueError("Conflicting active alias")
                self._index[key] = concept

    def resolve(self, domain: Domain, label: str) -> Concept | None:
        return self._index.get((domain, normalize_text(label)))


def load_registry(version: RegistryVersion) -> Registry:
    snapshot = _Snapshot.model_validate_json(REGISTRY_PATH.read_bytes())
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
