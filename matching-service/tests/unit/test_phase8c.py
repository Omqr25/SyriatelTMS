"""Throwaway inputs only. CI never opens the sealed cohort for scoring."""

import asyncio
from copy import deepcopy

import pymupdf
import pytest

from app.core.config import settings
from app.schemas.allocation import ScoringWeights
from tests.phase8.evaluation import OfflineEncoder
from tests.phase8c import evaluate, report
from tests.phase8c.documents import fingerprint, render


def sample():
    variant = {
        "metadata": {"candidate_id": "demo", "major": "ABC", "gpa": 85, "technical_skills": ["Python"]},
        "parsed_cv": {
            "skills": ["Python", "Linux"],
            "education_summary": "Degree in computing and systems",
            "projects_summary": "Programmed service integration tools for a temporary lab",
            "experience_summary": "Wrote adapters for a test bench",
        },
    }
    return {"id": "demo", "extension": "docx", "layout": "single", "variants": {"en": variant}}


def label():
    return {
        "acceptable": ["job"],
        "admissible": ["job"],
        "extraction_status": "completed",
        "pairs": {
            "job": {
                "state": "needs_review",
                "rules": {"required_majors": "needs_review"},
                "aliases": [],
                "unknown": ["required_majors"],
                "resolutions": {"required_majors": "approved"},
            }
        },
    }


@pytest.mark.parametrize("layout", ["single", "columns", "table", "sparse", "scan"])
def test_repeatable_documents(layout):
    case = sample()
    for extension in ("docx", "pdf"):
        case.update(extension=extension, layout=layout)
        doc = render(case, "en")
        assert fingerprint(doc) == fingerprint(render(case, "en"))
        if extension == "pdf":
            with pymupdf.open(stream=doc[1], filetype="pdf") as pdf:
                assert bool(pdf[0].get_text()) == (layout != "scan")


def test_review_and_reporting(monkeypatch):
    monkeypatch.setattr(settings, "EXTRACTION_LLM_BASE_URL", None)
    ref = evaluate.card(sample(), label(), "en")
    refs = {ref.key: ref}
    model = OfflineEncoder()
    jobs = evaluate.positions(
        [
            {
                "position_id": "job",
                "title": "Test",
                "description": "اختبار",
                "max_seats": 1,
                "required_skills": ["Python"],
                "constraints": {"required_majors": ["AI"]},
            }
        ],
        model,
    )
    configs = {"test": {"weights": ScoringWeights().model_dump(), "threshold": 0.45}}
    for docs in (False, True):
        data = asyncio.run(evaluate.collect(refs, model, docs))
        result = evaluate.compare(model, refs, jobs, data, configs)["test"]
        group = report.summarize(result, list(refs))
        assert group["eligibility"]["unknown_review"][:2] == [1, 1]
        assert group["eligibility"]["mandatory_bypass"][:2] == [0, 0]
        if docs:
            assert group["extraction"]["completed"][:2] == [1, 1]
        assert result[1]["limited"]["solver"] == "OPTIMAL"
        same = report.language(result, result, 1)
        assert not same["changes"]
        assert same["ranking"]["top3"]["delta_pp"][0] == 0
        assert same["ranking"]["top3"]["delta_pp"][2] > 0
        changed = deepcopy(result)
        changed[2]["demo"]["limited"]["position"] = "other"
        assert "limited_different" in report.language(result, changed, 1)["changes"]["demo"]
    ref.decisions.clear()
    with pytest.raises(ValueError, match="Missing scripted"):
        evaluate.prepare(refs, data[0], jobs)


def test_paired_contrasts_and_suppression():
    gap = report.paired_binary([(True, False), (False, True), (False, True)])
    assert gap["left_only"][:2] == [1, 3] and gap["right_only"][:2] == [2, 3]
    assert gap["delta_pp"][0] == -33.3333
    assert report.paired_binary([])["delta_pp"] is None
    ref = evaluate.card(sample(), label(), "en")
    row = evaluate.ranking(ref, ["other", "job"], ["other"])
    assert row["suppressed_options"] == (1, 1) and row["lost_last_correct"] == (True, 1)
    assert row["raw_mrr"] == (0.5, 1) and row["top3"] == (False, 1)


def test_archive_guard_and_identity(tmp_path):
    from tests.phase8c.run import reserve
    from tests.phase8c.seal import digest

    reserve(tmp_path, {"seed": 1})
    with pytest.raises(FileExistsError):
        reserve(tmp_path, {"seed": 2})
    assert digest([{"seat": 1}]) != digest([{"seat": 2}])


def test_same_objective_or_unique_winner():
    jobs = [{"position_id": "a", "min_seats": 1, "max_seats": 1}]
    ledger = {
        k: {"status": "completed", "scores": {"a": 0.55}, "qualified": ["a"], "limited": {"position": p}}
        for k, p in [("one", "a"), ("two", None)]
    }
    assert report.alternate_optima(ledger, jobs, "limited") == ["one", "two"]
    ledger["two"]["scores"]["a"] = 0.54
    assert report.alternate_optima(ledger, jobs, "limited") == []
    ledger["two"]["scores"]["a"] = 0.56
    with pytest.raises(ValueError, match="objective"):
        report.alternate_optima(ledger, jobs, "limited")


def test_translation_and_reference_integrity():
    from tests.phase8c import fixtures, seal

    cases, jobs, labels = seal.dataset()
    assert len(labels) == 100 and len(jobs) == 20
    assert len({c["family"] for c in cases}) == 100
    assert sum(not v["acceptable"] for v in labels.values()) == 16
    cases[0]["variants"]["ar"]["parsed_cv"]["skills"].clear()
    with pytest.raises(ValueError):
        fixtures.validate_translations(cases)


def test_one_complete_comparison_on_throwaway_inputs(tmp_path, monkeypatch):
    import json
    from types import SimpleNamespace

    from tests.phase8c import run, seal

    cases, refs = [], {}
    for lang in ("en", "ar", "mixed"):
        case = sample()
        case.update(id=lang, language=lang)
        variant = case["variants"]["en"]
        variant["metadata"]["candidate_id"] = lang
        case["variants"] = {l: variant for l in ("en", "ar", "mixed")}
        cases.append(case)
        refs[lang] = label()
    jobs = [
        {
            "position_id": "job",
            "title": "Test",
            "description": "اختبار",
            "min_seats": 1,
            "max_seats": 1,
            "required_skills": ["Python"],
            "constraints": {"required_majors": ["AI"]},
        }
    ]
    configs = {
        name: {"weights": ScoringWeights().model_dump(), "threshold": t}
        for name, t in (("control", 0.45), ("candidate", 0.425))
    }
    prints = {
        pool: {c["id"]: fingerprint(render(c, seal.language(c, pool))) for c in cases} for pool in seal.POOLS
    }
    monkeypatch.setattr(
        run, "verify", lambda: ({"scoring": configs, "document_fingerprints": prints}, (cases, jobs, refs))
    )
    monkeypatch.setattr(run, "OUT", tmp_path)
    monkeypatch.setattr(settings, "EXTRACTION_LLM_BASE_URL", None)
    # Exercise archive formatting independently of the checkpoint.
    model = OfflineEncoder()
    encoder = model.encode_texts

    def encode(texts, *, role):
        if texts[0] == "qualification check":
            return [[1, 0] + [0] * 1022, [0, 1] + [0] * 1022]
        return encoder(texts, role=role)

    fake = SimpleNamespace(model_version="unit", revision=None, dimension=1024, encode_texts=encode)
    monkeypatch.setattr(run.runner, "pinned_model", lambda: fake)
    asyncio.run(run.run())
    assert len((tmp_path / "cases.jsonl").read_text().splitlines()) == 36
    results = json.loads((tmp_path / "candidate-results.json").read_text())
    assert results["ar_documents"]["overall"]["eligibility"]["applicants_needing_review"][:2] == [3, 3]
    assert results["primary_structured"]["audit"]["limited"]["solver"] == "OPTIMAL"
    assert (tmp_path / "language-comparison.json").is_file()
