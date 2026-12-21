"""Mechanics and denominators only. Never score the reserved groups in CI."""

import asyncio
import json
import sys
from collections import Counter
from dataclasses import replace
from types import SimpleNamespace

import pytest

from app.core.config import settings
from app.schemas.allocation import ScoringWeights
from app.services.suggestions import MODEL, SuggestionIndex
from tests.phase8 import evaluation, metrics, runner
from tests.phase8.cohort import SPLITS, cards, positions
from tests.unit.test_golden_eval import main
from tests.unit.test_suggestions import Encoder


def test_project_groups_and_reference_counts():
    assert not set(SPLITS["development"]) & set(SPLITS["holdout"])
    roles = positions(evaluation.OfflineEncoder())
    assert len({p.position_id for p in roles}) == 20
    keys = set()
    for split, size in (("development", 6), ("holdout", 4)):
        rows = list(cards(split))
        assert Counter(c.language for c in rows) == {"en": 4 * size, "ar": 3 * size, "bilingual": 3 * size}
        assert sum(c.scan for c in rows) == size // 2
        for c in rows:
            assert c.key not in keys
            keys.add(c.key)
            assert c.acceptable <= c.admissible <= {p.position_id for p in roles}
    assert len(keys) == 100


def test_zero_counts_uncertainty_and_unbiased_denominators():
    assert metrics.interval(0, 0) == [0, 0, None, None]
    assert metrics.interval(0, 100)[3] == pytest.approx(0.037, abs=0.001)
    card = next(cards("development"))
    (pid,) = card.acceptable
    miss = metrics.outcomes(card, ["wrong", pid], None, "capacity_full")
    assert miss["capacity_full"] == (1, 1)
    assert miss["top1"] == (0, 1) and miss["top3"] == (1, 1)
    assert miss["acceptable_assigned"] == (0, 0)
    assert miss["acceptable_placeable"] == (0, 1)
    assert metrics.outcomes(card, [], None, "below_threshold")["top1"] == (0, 1)
    ocr = metrics.outcomes(card, None, None, "needs_ocr")
    assert ocr["top1"] == (0, 0) and ocr["coverage"] == (0, 1)
    invalid = metrics.outcomes(replace(card, acceptable=frozenset()), [], "wrong", None)
    assert invalid["correct_nonplacement"] == (0, 1)
    assert invalid["acceptable_assigned"] == (0, 1)
    assert invalid["unauthorized_assignments"] == (1, 1)


def test_unknown_review_is_at_risk_in_both_directions():
    card = list(cards("development"))[1]
    pid, rule = next(iter(card.decisions))
    states = {p.position_id: "ineligible" for p in positions(evaluation.OfflineEncoder())}
    stats = metrics.eligibility(card, states, {pid}, set())
    assert stats["terminology_only_exclusions"] == (1, 5)
    assert stats["false_hard_exclusions"] == (5, 5)
    states[pid] = "eligible"
    assert metrics.eligibility(card, states, set(), set())["false_auto_approvals"] == (1, 16)
    states[pid] = "needs_review"
    assert metrics.eligibility(card, states, set(), {(pid, rule)})["expected_rules_found"] == (1, 1)


def test_real_ingestion_and_both_solves_on_development_subset(monkeypatch):
    sample = list(cards("development"))[:10]
    monkeypatch.setattr(evaluation, "cards", lambda split: sample)
    monkeypatch.setattr(settings, "EXTRACTION_LLM_BASE_URL", None)
    observation = metrics.Observation(language="en", seconds=90)
    report = asyncio.run(
        evaluation.evaluate(
            "development",
            evaluation.OfflineEncoder(),
            ScoringWeights(),
            0.45,
            [observation],
        )
    )
    assert report["extraction"]["overall"]["needs_ocr"][:2] == [1, 10]
    assert report["extraction"]["ar"]["completed"][:2] == [3, 3]
    assert report["extraction"]["bilingual"]["skills"][:2] == [2, 2]
    for path in ("structured", "parsed"):
        stages = report[path]
        aliases = stages["eligibility"]["aliases"]["overall"]
        assert aliases["false_hard_exclusions"][0] == aliases["false_auto_approvals"][0] == 0
        assert aliases["expected_rules_found"][:2] == [10, 10]
        assert aliases["median_seconds"] == (90 if path == "parsed" else None)
        assert stages["eligibility"]["baseline"]["overall"]["terminology_only_exclusions"][0] > 0
        assert set(stages["aliases_preview"]["overall"]) == {"top1", "top3"}
        assert stages["reviewed"]["overall"]["unauthorized_assignments"][0] == 0
        assert stages["reviewed"]["overall"]["coverage"][1] == 8
    assert report["parsed"]["reviewed"]["overall"]["top1"][1] == 7
    assert report["structured"]["reviewed"]["overall"]["top1"][1] == 8
    assert sample[0].key not in json.dumps(report)
    assert sample[1].metadata.major not in json.dumps(report)
    monkeypatch.setattr(settings, "EXTRACTION_LLM_BASE_URL", "https://example.invalid")
    with pytest.raises(ValueError, match="local extraction"):
        asyncio.run(evaluation.ingest(sample[0], evaluation.OfflineEncoder()))


def test_no_implicit_decision_and_retrieval_is_not_acceptance(tmp_path):
    card = list(cards("development"))[1]
    pid, rule = next(iter(card.decisions))
    pair = SimpleNamespace(
        position_id=pid, state="needs_review", rules=[SimpleNamespace(state="needs_review", rule=rule)]
    )
    with pytest.raises(ValueError, match="Missing scripted"):
        evaluation.resolve(replace(card, decisions={}), pair)
    index = SuggestionIndex()
    assert evaluation.suggestion_recall(card, Encoder(), index, card.decisions) == (1, 1)
    assert evaluation.suggestion_recall(card, Encoder(), index, set()) == (0, 1)
    assert evaluation.suggestion_recall(card, evaluation.OfflineEncoder(), index, card.decisions) == (0, 0)
    assert metrics.workload([])["reviewer_hours"] is None
    observations = tmp_path / "timings.json"
    observations.write_text(
        '[{"language":"en","seconds":30,"accepted":false},{"language":"ar","seconds":90}]'
    )
    work = metrics.workload(metrics.read_observations(observations))
    assert work["median_seconds"] == 60 and work["reviewer_hours"] == pytest.approx(120 / 3600)
    assert work["suggestion_acceptance"][:2] == [0, 1]
    observations.write_text('[{"language":"en","seconds":7,"id":"sensitive"}]')
    with pytest.raises(ValueError, match="^Invalid anonymous review observations$"):
        metrics.read_observations(observations)


def test_pin_required_for_real_model(monkeypatch):
    def load(name, revision):
        assert (name, revision) == (MODEL, runner.BGE_REVISION)
        return SimpleNamespace(
            model_card_data=SimpleNamespace(base_model_revision="wrong"),
            get_sentence_embedding_dimension=lambda: 1024,
        )

    monkeypatch.setitem(sys.modules, "sentence_transformers", SimpleNamespace(SentenceTransformer=load))
    with pytest.raises(ValueError, match="checkpoint"):
        runner.pinned_model()


def test_cli_freezes_configuration_and_reserves_holdout_once(monkeypatch, tmp_path, capsys):
    called = []

    async def evaluate(split, *args):
        called.append(split)
        return {"parsed": {"reviewed": {"overall": {}}}}

    monkeypatch.setattr(runner, "evaluate", evaluate)
    monkeypatch.setattr(settings, "EXTRACTION_LLM_BASE_URL", None)
    args = ["--archive", str(tmp_path), "--phase8"]
    with pytest.raises(SystemExit):
        main(args + ["holdout"])
    assert main(args + ["development"]) == 0
    for extra in (["--weights", "lexical"], ["--threshold", "0.5"], ["--model", "fake"]):
        with pytest.raises(SystemExit):
            main(args + ["holdout", *extra])
    assert main(args + ["holdout"]) == 0
    assert "HOLD" in capsys.readouterr().out
    with pytest.raises(SystemExit):
        main(args + ["holdout"])
    assert called == ["development", "holdout"]
