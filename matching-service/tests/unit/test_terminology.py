import hashlib
import json

import pytest

from app.services import terminology


@pytest.fixture
def snapshot(monkeypatch, tmp_path):
    data = json.loads(terminology.REGISTRY_PATH.read_text())
    path = tmp_path / "test.json"
    monkeypatch.setattr(terminology, "REGISTRY_PATH", path)

    def load(version="test-v1"):
        path.write_text(json.dumps(data))
        monkeypatch.setattr(terminology, "SEED_DIGEST", hashlib.sha256(path.read_bytes()).hexdigest())
        return terminology.load_registry(version)

    return data, load


@pytest.mark.parametrize("change", [
    {"id": "major.ml"}, {"domain": "skill"}, {"domain": "other"},
    {"en": " "}, {"ar": "English"}, {"aliases": ["َ"]}, {"aliases": ["No Python"]}, {"aliases": ["unknown"]},
    {"aliases": ["  MACHINE   Learning "]}, {"aliases": ["تِكْنُولُوجيا المعلومات"]},
    {"aliases": ["AI", "ai"]}, {"scope": "production"}, {"status": "pending"},
    {"revision": 0}, {"revision": True}, {"revision": "1"}, {"extra": 1},
])
def test_reject_invalid_concepts_and_active_collisions(snapshot, change):
    data, load = snapshot
    data["concepts"][0].update(change)
    with pytest.raises(ValueError):
        load()


def test_reject_unsupported_versions_and_missing_fields(snapshot):
    data, load = snapshot
    with pytest.raises(ValueError):
        load("future")
    data["version"] = "future"
    with pytest.raises(ValueError):
        load()
    data["version"] = "test-v1"
    del data["concepts"][0]["scope"]
    with pytest.raises(ValueError):
        load()


def test_draft_is_inactive_and_original_labels_survive_normalization(snapshot):
    data, load = snapshot
    data["concepts"][1].update(status="draft", aliases=["AI"])
    registry = load()
    assert registry.resolve("major", "ML") is None
    assert registry.resolve("major", "Machine Learning") is None
    assert registry.resolve("skill", "AI") is None
    ai = registry.resolve("major", "  a.i. ")
    assert ai.id == "major.ai"
    assert ai.en == "Artificial Intelligence"
    assert ai.ar == "الذكاء الاصطناعي"
    assert "A.I." in ai.aliases
    assert registry.resolve("major", "الذَّكاء الاصطناعي") is ai
