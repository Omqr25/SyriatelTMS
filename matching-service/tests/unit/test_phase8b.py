"""Mechanics only. Quality evidence requires the separate pinned-model command."""

from types import SimpleNamespace

import pytest

from tests.phase8b.comparison import (
    Outcome,
    independent_cutoffs,
    overlap,
    paired,
    quality,
)
from tests.phase8b.inputs import CachedEncoder, Pool


def test_missing_rank_and_ocr_are_not_capacity_or_agreement():
    refs = {
        k: SimpleNamespace(language="en", acceptable={"a"}, admissible={"a", "b", "c", "d"})
        for k in ("blank", "ranked", "scan")
    }
    pool = Pool(refs, [], {"scan": "needs_ocr"})
    blank = Outcome({"a": 0.3}, [], None, "below_threshold")
    miss = Outcome({"a": 0.6, "b": 0.7}, ["b", "a"], None, "capacity_full")
    en = {"blank": blank, "ranked": miss}
    ar = {"blank": blank, "ranked": Outcome({"a": 0.6}, ["a"], "a", None)}
    report = quality(pool, en)
    assert report["mrr"] == 0.25
    assert report["top1"][:2] == [0, 2]
    assert report["top3"][:2] == [1, 2]
    for name in ("capacity_full", "below_threshold", "needs_ocr"):
        assert report[name][:2] == [1, 3]
    result = paired(refs, en, ar, en, ar, 4)
    assert result["eligibility"] == [1, 0, 8]
    assert result["threshold_edges"] == [0, 0, 2]
    assert result["assigned"] == [0, 1, 2]
    assert result["capacity_only"] == [0, 0]
    assert result["both_empty"] == 1
    assert result["top1_same"] == [0, 2]
    assert result["top3_jaccard"] == [0.5, 1]
    assert overlap([], []) is None
    assert overlap(list("abcd"), list("dcba")) == 0.5
    with pytest.raises(ValueError, match="populations"):
        paired(refs, en, {}, en, ar, 4)


def test_capacity_switch_requires_same_free_choice_and_checks_integer_tie():
    refs = {k: SimpleNamespace(acceptable={"p"}) for k in "xy"}
    winner = Outcome({"p": 0.60002}, ["p"], "p", None)
    loser = Outcome({"p": 0.60001}, ["p"], None, "capacity_full")
    en, ar = {"x": winner, "y": loser}, {"x": loser, "y": winner}
    free = dict.fromkeys(refs, winner)
    result = paired(refs, en, ar, free, free, 1)
    assert result["capacity_only"] == [1, 1]
    assert result["assigned_unconstrained"] == [0, 0, 2]
    assert result["position_changes_both_assigned"] == [0, 0]
    position = SimpleNamespace(position_id="p", min_seats=0, max_seats=1)
    request = SimpleNamespace(positions=[position], locked_overrides=[])
    assert independent_cutoffs(request, en) == {"p": 0}
    loser.scores["p"] = 0.5999
    assert independent_cutoffs(request, en) == {"p": 1}
    loser.ranking.append("q")
    with pytest.raises(ValueError, match="Coupled"):
        independent_cutoffs(request, en)


def test_cache_separates_order_role_and_revision():
    calls = []
    model = SimpleNamespace(
        model_version="model",
        revision="one",
        dimension=1,
        encode_texts=lambda texts, role: calls.append((texts, role)),
    )
    encoder = CachedEncoder(model)
    for role in ("query", "query", "passage", None):
        encoder.encode_texts(["a", "b"], role=role)
    encoder.encode_texts(["b", "a"], role="query")
    encoder.revision = "two"
    encoder.encode_texts(["a", "b"], role="query")
    assert len(calls) == 5


def test_aligned_descriptions_only_change_practical_role_vectors():
    from tests.phase8.cohort import PAIRED_TITLES, TRACKS, positions
    from tests.phase8b.inputs import aligned_positions

    texts = []

    class Recorder:
        def encode_texts(self, batch, *, role):
            assert role == "query"
            texts.append(batch[-1])
            return [[float(sum(map(ord, s)))] for s in batch]

    model = Recorder()
    original = positions(model)
    snapshot = [p.model_dump() for p in original]
    aligned = aligned_positions(model, original)
    names = {t[0]: ar for t, ar in zip(TRACKS, PAIRED_TITLES, strict=True)}
    for before, after, text in zip(original, aligned, texts[len(original) + 1 :: 2], strict=True):
        assert text == f"{before.title} {names[before.title]}"
        assert before.model_copy(update={"vectors": after.vectors}) == after
        assert before.vectors.skills == after.vectors.skills
        assert before.vectors.academic == after.vectors.academic
    assert snapshot == [p.model_dump() for p in original]
    assert any(a.vectors.practical != b.vectors.practical for a, b in zip(original, aligned, strict=True))
    original[0].vectors.skills = [0.0]
    with pytest.raises(ValueError, match="reconstruct"):
        aligned_positions(model, original)


def test_disallow_coverage_gains_at_the_expense_of_safety_or_labels():
    from tests.phase8b.evidence import vetoes

    quality = {
        "acceptable_assigned": [4, 4],
        "correct_nonplacement": [1, 1],
        "unauthorized_assignments": [0, 4],
    }
    gates = {
        "false_hard_exclusions": [0, 5],
        "false_auto_approvals": [0, 5],
        "expected_reviews_found": [1, 1],
        "expected_rules_found": [1, 1],
    }
    assert not vetoes(quality, gates)
    quality["acceptable_assigned"] = [4, 5]
    assert vetoes(quality, gates) == "acceptable_assigned"
    gates["expected_rules_found"] = [0, 1]
    assert "expected_rules_found" in vetoes(quality, gates)


def test_joint_evidence_requires_exact_agreement_and_explicit_skips():
    from tests.phase8b.evidence import combine

    pools = {("mixed", "parsed"): Pool({"a": None, "b": None}, [], {"b": "needs_ocr"})}
    row = {
        "path": "structured",
        "version": "original",
        "pool": "mixed",
        "weights": "default",
        "case": "D01",
        "margin": 0.4,
        "result": "capacity_full",
        "cutoff_gap_units": 1,
    }
    parsed = {**row, "path": "parsed", "result": "position"}
    rows = [row, {**row, "case": "D02"}, parsed]
    combined = combine(rows, pools)
    assert [r["parsed"] for r in combined] == ["position", "needs_ocr"]
    with pytest.raises(ValueError, match="Missing"):
        combine(rows[:2], pools)
    parsed["margin"] = 0
    with pytest.raises(ValueError, match="evidence differ"):
        combine(rows, pools)
