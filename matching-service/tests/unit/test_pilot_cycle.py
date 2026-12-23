import json
from io import StringIO
from pathlib import Path

import pytest

from tools.pilot_cycle import Cycle, Incidents, Inspection, main, reconcile


@pytest.fixture
def sheet():
    sample = Path(__file__).parents[3] / "docs/matching-phase-10/synthetic.json"
    return json.loads(sample.read_text())


def check(sheet):
    return reconcile(Cycle.model_validate(sheet))


def test_example_requires_signoff_and_withholds_small_cells(sheet, capsys):
    assert main(StringIO(json.dumps(sheet))) == 0
    report = json.loads(capsys.readouterr().out)
    assert report["status"] == "reconciled_requires_signoff"
    metrics = report["metrics"]
    assert metrics["acceptable_among_assigned"]["ar"]["percent"] == 60
    assert metrics["unknown_major"] == {"count": 10, "of": 60, "percent": 16.67}
    assert metrics["unverified_skill"] is metrics["reversal"] is None
    assert "reviewer_minutes" not in metrics
    assert metrics["elapsed_ms"] == 8500


@pytest.mark.parametrize("count", [0, 4, 11, 15])
def test_suppress_whole_language_breakdown_including_complements(sheet, count):
    sheet["results"]["en"]["acceptable"] = count
    assert check(sheet)[1]["acceptable_among_assigned"] is None


@pytest.mark.parametrize("field", Incidents.model_fields)
def test_incident_always_stops_even_before_assessment(sheet, field):
    sheet["incidents"][field] = True
    sheet.update(assessment=None, results=None, inspection=None)
    assert check(sheet) == ("pause_and_escalate", {})


@pytest.mark.parametrize(
    ("section", "field"),
    [
        ("intake", "failed"),
        ("assessment", "pairs"),
        ("assessment", "positions"),
        ("assessment", "expected_cases"),
        ("assessment", "approved"),
        ("assessment", "eligible"),
        ("results", "applied_overrides"),
        ("results", "distinct_applications"),
        ("results", "capacity_full"),
        ("results", "all_ineligible"),
        ("results", "below_threshold"),
        ("results", "assigned"),
        ("inspection", "exceptions"),
    ],
)
def test_mismatches_never_emit_metrics(sheet, section, field):
    sheet[section][field] += 1
    assert check(sheet) == (section.rstrip("s") + "_mismatch", {})


def test_pending_and_open_cases_block_even_if_run_totals_balance(sheet):
    sheet["intake"].update(pending=1, eligible_applications=67)
    assert check(sheet)[0] == "assessment_mismatch"
    sheet["intake"].update(pending=0, eligible_applications=66)
    sheet["assessment"].update(
        approved=13,
        unresolved=1,
        open_rules=2,
        decided_cases=22,
        affected_applicants=1,
        oldest_open_minutes=8,
    )
    assert check(sheet)[0] == "result_mismatch"
    sheet.update(results=None, inspection=None)
    assert check(sheet) == ("resolve_reviews", {})
    sheet["assessment"]["oldest_open_minutes"] = None
    assert check(sheet)[0] == "assessment_mismatch"
    sheet["assessment"] = None
    assert check(sheet) == ("await_assessment", {})


@pytest.mark.parametrize("field", set(Inspection.model_fields) - {"reviewer_minutes"})
def test_every_required_inspection(sheet, field):
    sheet["inspection"][field] -= 1
    assert check(sheet) == ("finish_inspection", {})


def test_each_language_needs_an_ordinary_sample_and_consistent_totals(sheet):
    sheet["results"]["bilingual"]["sampled"] = 0
    assert check(sheet)[0] == "finish_inspection"
    sheet["results"]["ar"]["completed"] += 1
    assert check(sheet)[0] == "result_mismatch"


@pytest.mark.parametrize("bad", [True, -1, 2.5, "private"])
def test_strict_counts_and_no_echo(sheet, capsys, bad):
    sheet["assessment"]["open_rules"] = bad
    for raw in (json.dumps(sheet), '{"private":', '{"private": 1, "private": 2}'):
        assert main(StringIO(raw)) != 0
        captured = capsys.readouterr()
        assert json.loads(captured.out) == {
            "status": "invalid_worksheet",
            "metrics": {},
        }
        assert not captured.err


def test_decline_makes_sibling_open_rule_inactive_but_keeps_it_in_inspection(sheet):
    sheet["assessment"].update(decided_cases=23, inactive_open_rules=1)
    assert check(sheet)[0] == "reconciled_requires_signoff"
    sheet["inspection"]["review_cases"] -= 1
    assert check(sheet)[0] == "finish_inspection"
    sheet["assessment"].update(declined=0, approved=20)
    assert check(sheet)[0] == "assessment_mismatch"


def test_whole_small_cycle_and_empty_denominators(sheet):
    sheet["intake"].update(eligible_applications=10, completed=4)
    sheet["assessment"].update(
        pairs=12,
        eligible=12,
        ineligible=0,
        review_pairs=0,
        approved=0,
        declined=0,
        expected_cases=0,
        cases=0,
        unknown_major_applicants=0,
        unverified_skill_applicants=0,
        decided_cases=0,
        decided_applicants=0,
        reversed_applicants=0,
        position_exceptions=0,
    )
    sheet["results"].update(
        distinct_applications=4,
        assigned=4,
        all_ineligible=0,
        below_threshold=0,
        capacity_full=0,
        unexpected_unassigned=0,
        confirmed_overrides=0,
        applied_overrides=0,
    )
    for language, size in (("en", 3), ("ar", 1), ("bilingual", 0)):
        sheet["results"][language] = dict.fromkeys(sheet["results"][language], size)
    sheet["inspection"].update(
        independent_hr_comparisons=4,
        automatic_rejections=0,
        review_cases=0,
        exceptions=0,
        unexpected_unassigned=0,
    )
    assert check(sheet) == ("reconciled_requires_signoff", {})


def test_no_results_or_inspection_is_never_complete(sheet):
    sheet["inspection"] = None
    assert check(sheet) == ("await_inspection", {})
    sheet["results"] = None
    assert check(sheet) == ("await_results", {})


def test_unknown_and_duplicate_keys_reject_an_otherwise_valid_report(sheet, capsys):
    text = json.dumps(sheet)
    for extra in ('"private": "sensitive",', '"results":null,'):
        assert main(StringIO("{" + extra + text[1:])) == 1
        assert json.loads(capsys.readouterr().out)["status"] == "invalid_worksheet"
