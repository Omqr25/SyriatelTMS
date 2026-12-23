import pytest

from tests.phase9.report import distribution, summary
from tests.phase9.run import audit

ELIGIBLE = '{"1":{"state":"eligible"}}'
ROW = (7, 1, False, .45, ELIGIBLE, "{}", None)


def test_distribution_includes_slowest_and_nearest_rank():
    assert distribution(range(20, 0, -1)) == [10.5, 19, 20]
    assert distribution([1.5]) == [1.5] * 3


def test_incomplete_warm_series_cannot_be_reported():
    with pytest.raises(ValueError):
        summary([{"case": "warm"}] * 19, [])


def test_audit_reconciles_locks_and_unassigned():
    locked = (7, 1, True, .45, ELIGIBLE, "{}", None)
    waiting = (8, None, False, None, ELIGIBLE, "{}", "capacity_full")
    assert audit([locked, waiting], {7, 8}, {1: 1}, {7: 1}) == (1, {"capacity_full": 1})


@pytest.mark.parametrize(("rows", "applicants", "locks"), [
    ([], {7}, {}),
    ([ROW, ROW], {7}, {}),
    ([ROW, (8, *ROW[1:])], {7, 8}, {}),
    ([ROW], {7}, {7: 1}),
    ([(7, 1, False, .449, ELIGIBLE, "{}", None)], {7}, {}),
    ([(7, 1, False, .5, ELIGIBLE.replace("eligible", "needs_review"), "{}", None)], {7}, {}),
    ([(7, 1, False, .5, ELIGIBLE, None, None)], {7}, {}),
])
def test_audit_rejects_unsafe_or_incomplete_results(rows, applicants, locks):
    with pytest.raises(RuntimeError):
        audit(rows, applicants, {1: 1}, locks)


def test_seat_audit_respects_failed_edges_and_locked_choices():
    from types import SimpleNamespace

    import numpy as np

    from tests.phase9.service import best_objective

    seats = [SimpleNamespace(position_id=k, min_seats=0, max_seats=1) for k in ("a", "b")]
    scores = np.array([[.9, .7], [.8, .7], [.5, 1.]])
    allowed = np.array([[True, True], [True, True], [True, False]])
    args = (scores, allowed, ["x", "y", "z"], seats)
    assert best_objective(*args, []) == 16000
    assert best_objective(*args, [SimpleNamespace(candidate_id="x", position_id="b")]) == 15000


def test_warm_runs_alone_cannot_substitute_for_controls_and_recovery():
    with pytest.raises(ValueError, match="Missing probes"):
        summary([{"case": "warm"}] * 20, [])
