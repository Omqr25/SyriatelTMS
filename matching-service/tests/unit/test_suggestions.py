"""Run as a module with HF_HUB_OFFLINE=1 for the real checkpoint smoke test."""

from concurrent.futures import ThreadPoolExecutor
from threading import Event

import pytest

from app.services import suggestions
from app.services.embedder import EmbeddingModel
from app.services.suggestions import MODEL, SuggestionIndex, SuggestionRequest
from app.services.terminology import load_registry


class Encoder:
    revision = "a" * 40
    model_version = MODEL
    dimension = 2

    def __init__(self):
        self.batches = []

    def encode_texts(self, texts):
        self.batches.append(texts)
        # Deliberately invert similarity for an equivalent and an unrelated term.
        high = {"artificial intelligence", "الذكاء الاصطناعي", "botany"}
        return [[1, 0] if t in high else [-1, 0] for t in texts]


def lookup(index, model, terms, domain="major"):
    registry = load_registry("test-v1")
    request = SuggestionRequest(terms=terms, domain=domain, registry_version=registry.version)
    return index.retrieve(request, registry, model)["groups"]


def test_batch_privacy_same_domain_ties_and_revision_invalidation(monkeypatch):
    index, model = SuggestionIndex(), Encoder()
    terms = ["Botany", " BOTANY ", "هندسة الأنظمة الذكية", "AI", "A.I.", "No AI", "Homs",
             "دمشق", "person@example.invalid", "000000000", "", "unknown"]
    groups = lookup(index, model, terms)
    assert [(g["index"], g["language"]) for g in groups] == [(0, "en"), (2, "ar")]
    assert [c["id"] for c in groups[0]["concepts"]] == ["major.ai", "major.it", "major.ml"]
    assert len(model.batches) == index.inference_calls == 1
    assert len(set(model.batches[0])) == len(model.batches[0]) == 8
    assert model.batches[0][:2] == ["botany", "هندسه الانظمه الذكيه"]
    assert lookup(index, model, terms) == groups
    assert lookup(index, model, ["AI", "ML", "N/A"]) == []
    assert index.inference_calls == 1
    skills, = lookup(index, model, ["Botany"], "skill")
    assert [c["id"] for c in skills["concepts"]] == ["skill.javascript", "skill.python"]
    assert model.batches[1][0] == "botany"
    model.revision = "b" * 40
    assert lookup(index, model, terms) == groups
    assert index.invalidations == 13
    monkeypatch.setattr(suggestions, "PREPROCESSING", "new")
    assert lookup(index, model, terms) == groups
    assert (index.inference_calls, index.invalidations) == (4, 21)
    registry = load_registry("test-v1")
    registry.version = "new-registry"
    request = SuggestionRequest(terms=terms, domain="major", registry_version="test-v1")
    with pytest.raises(RuntimeError):
        index.retrieve(request, registry, model)
    index.retrieve(request.model_copy(update={"registry_version": registry.version}), registry, model)
    assert (index.inference_calls, index.invalidations) == (5, 29)


def test_invalid_vectors_and_unpinned_models_are_never_reused(monkeypatch):
    index, model = SuggestionIndex(), Encoder()
    model.revision = "main"
    with pytest.raises(RuntimeError):
        lookup(index, model, ["Botany"])
    assert not model.batches
    model.revision = "b" * 40
    with monkeypatch.context() as patch:
        patch.setattr(model, "encode_texts", lambda texts: [[float("nan"), 0]] * len(texts))
        with pytest.raises(ValueError):
            lookup(index, model, ["Botany"])
    assert lookup(index, model, ["Botany"])
    assert len(model.batches[0]) == 7


def test_busy_encoder_never_queues_another_batch_or_caches_a_failure(monkeypatch):
    index, model = SuggestionIndex(), Encoder()
    started, release = Event(), Event()

    def timeout(texts):
        started.set()
        release.wait(5)
        raise TimeoutError

    with monkeypatch.context() as patch, ThreadPoolExecutor(1) as pool:
        patch.setattr(model, "encode_texts", timeout)
        task = pool.submit(lookup, index, model, ["Botany"])
        assert started.wait(3)
        with pytest.raises(RuntimeError):
            lookup(index, model, ["Botany"])
        release.set()
        with pytest.raises(TimeoutError):
            task.result()
    assert lookup(index, model, ["Botany"])
    assert index.inference_calls == 2


if __name__ == "__main__":
    model = EmbeddingModel(MODEL)
    index = SuggestionIndex()
    for domain, terms in [("major", ["Intelligent Systems Engineering", "هندسة الأنظمة الذكية"]),
                          ("skill", ["Python scripting", "برمجة بايثون"])]:
        groups = lookup(index, model, terms, domain)
        assert len(groups) == 2 and groups == lookup(index, model, terms, domain)
        for group in groups:
            ids = [c["id"] for c in group["concepts"]]
            assert 0 < len(ids) <= 3 and all(i.startswith(domain + ".") for i in ids)
            print(domain, group["language"], ids)
    assert index.inference_calls == 2 and not index.invalidations
    print(MODEL, model.revision, index.inference_calls, index.invalidations)
