"""Group every exclusion change without making up HR decisions for the golden CVs."""

from collections import Counter

from app.schemas.assessment import TerminologyRequest
from app.services.assessment import assess
from app.services.constraints import evaluate_eligibility
from app.services.terminology import load_registry
from tests.unit.test_golden_eval import load_golden_entities


def test_reviewed_golden_exclusions():
    data = load_golden_entities()
    legacy = evaluate_eligibility(data.candidates, data.positions)
    # This fixture predates the controlled City IDs. Map only its known display labels.
    cities = {
        "دمشق": "damascus", "حلب": "aleppo", "حمص": "homs", "حماة": "hama",
        "حماه": "hama", "اللاذقية": "latakia", "اللاذقيه": "latakia", "طرطوس": "tartus",
    }

    def city(label):
        return cities.get(label, label.lower()) if label else None

    candidates = [c.model_dump() for c in data.candidates]
    positions = [p.model_dump() for p in data.positions]
    for candidate in candidates:
        meta = candidate["metadata"]
        meta["city"] = city(meta["city"])
    for position in positions:
        rules = position["constraints"]
        rules["allowed_cities"] = list(dict.fromkeys(map(city, rules["allowed_cities"])))
    batch = TerminologyRequest(
        policy_version="shadow-v2", registry_version="test-v1", candidates=candidates, positions=positions,
    )
    pairs = assess(batch, load_registry(batch.registry_version)).pairs
    changes = Counter()
    for i, pair in enumerate(pairs):
        key = divmod(i, len(positions))
        previous = tuple(sorted({r.rule for r in legacy.disqualifications.get(key, [])}))
        current = tuple(sorted({r.rule for r in pair.rules if r.state == "ineligible"}))
        assert set(current) <= set(previous)
        removed = tuple(sorted(set(previous) - set(current)))
        changes[(bool(previous), pair.state, removed)] += 1
    both = ("must_have_keywords", "required_majors")
    missing = ("allowed_cities", "min_gpa", "min_year_of_study")
    assert changes == {
        (False, "eligible", ()): 20,
        (False, "needs_review", ()): 21,
        (True, "ineligible", ()): 13,
        (True, "ineligible", both): 19,
        (True, "ineligible", ("must_have_keywords",)): 8,
        (True, "ineligible", ("required_majors",)): 2,
        (True, "needs_review", both): 38,
        (True, "needs_review", ("must_have_keywords",)): 10,
        (True, "needs_review", ("required_majors",)): 7,
        (True, "needs_review", missing): 1,
        (True, "needs_review", missing + both): 5,
    }
