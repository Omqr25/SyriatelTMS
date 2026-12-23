"""Aggregate only. Rates with no observations stay undefined."""

import math
from collections import Counter
from statistics import median
from typing import Literal

from pydantic import BaseModel, ConfigDict, Field, TypeAdapter


class Observation(BaseModel):
    """One anonymous timed rule. Leave acceptance empty unless a list was shown."""

    model_config = ConfigDict(extra="forbid", strict=True, allow_inf_nan=False)
    language: Literal["en", "ar", "bilingual"]
    seconds: float = Field(gt=0)
    accepted: bool | None = None


def read_observations(path):
    if path is None:
        return []
    try:
        return TypeAdapter(list[Observation]).validate_json(path.read_bytes())
    except ValueError:
        raise ValueError("Invalid anonymous review observations") from None


def interval(hits, total):
    """Numerator, denominator, approximate Wilson 95% limits as proportions."""
    if not total:
        return [0, 0, None, None]
    z = 1.959964
    center = (hits + z**2 / 2) / (total + z**2)
    radius = z * math.sqrt(hits * (1 - hits / total) + z**2 / 4) / (total + z**2)
    return [hits, total, round(max(0, center - radius), 5), round(min(1, center + radius), 5)]


def workload(observations):
    seconds = [o.seconds for o in observations]
    accepted = [o.accepted for o in observations if o.accepted is not None]
    return {
        "timed_rules": len(seconds),
        "median_seconds": median(seconds) if seconds else None,
        "reviewer_hours": sum(seconds) / 3600 if seconds else None,
        "suggestion_acceptance": interval(sum(accepted), len(accepted)),
    }


def summarize(rows):
    """Each row contains observed events as (hits, opportunities) per profile."""
    result = {}
    for language in ("overall", "en", "ar", "bilingual"):
        group = [row for lang, row in rows if language in ("overall", lang)]
        totals = Counter()
        denominators = Counter()
        for row in group:
            for name, (hits, total) in row.items():
                totals[name] += hits
                denominators[name] += total
        result[language] = {key: interval(totals[key], total) for key, total in denominators.items()}
    return result


def extraction(card, response):
    parsed = response.parsed_cv
    row = {
        status: (response.extraction_status == status, 1) for status in ("completed", "needs_ocr", "failed")
    }
    hits = total = absent = spurious = 0
    for field, expected in card.truth.model_dump(exclude={"cv_completeness_score"}).items():
        actual = getattr(parsed, field) if parsed else None
        if not expected:
            absent += parsed is not None
            spurious += bool(actual)
            continue
        correct = actual == expected
        row[field] = (correct, 1)
        hits += correct
        total += 1
    row["spurious_fields"] = (spurious, absent)
    row["present_fields"] = (hits, total)
    return row


def eligibility(card, states, terms_only, open_rules):
    """Use reference review actions and admissibility independently of predicted states."""
    pending = {pid for pid, _ in card.decisions}
    expected_pass = card.admissible - pending
    failed = {pid for pid, state in states.items() if state == "ineligible"}
    passed = {pid for pid, state in states.items() if state == "eligible"}
    open_pairs = {pid for pid, state in states.items() if state == "needs_review"}
    at_risk = expected_pass | pending
    return {
        "false_hard_exclusions": (len(failed & at_risk), len(at_risk)),
        "false_auto_approvals": (len(passed - expected_pass), len(states) - len(expected_pass)),
        "terminology_only_exclusions": (len(terms_only & at_risk), len(at_risk)),
        "expected_reviews_found": (len(open_pairs & pending), len(pending)),
        "applicants_needing_review": (bool(open_pairs), 1),
        "open_pairs": (len(open_pairs), len(states)),
        "expected_rules_found": (len(open_rules & card.decisions.keys()), len(card.decisions)),
    }


def outcomes(card, ranking, assigned, reason):
    placeable = bool(card.acceptable)
    rankable = placeable and ranking is not None
    ranking = ranking or []
    hit = assigned in card.acceptable
    return {
        "top1": (bool(card.acceptable.intersection(ranking[:1])), int(rankable)),
        "top3": (bool(card.acceptable.intersection(ranking[:3])), int(rankable)),
        "coverage": (assigned is not None and placeable, int(placeable)),
        "acceptable_assigned": (hit, int(assigned is not None)),
        "acceptable_placeable": (hit, int(placeable)),
        "correct_nonplacement": (not placeable and assigned is None, int(not placeable)),
        "unauthorized_assignments": (
            assigned is not None and assigned not in card.admissible,
            int(assigned is not None),
        ),
        **{
            name: (placeable and reason == name, int(placeable))
            for name in ("capacity_full", "below_threshold", "all_ineligible", "needs_ocr", "failed")
        },
    }


def paired_documents(english, arabic):
    """Compare corresponding profiles only where both denominators apply."""
    if english.keys() != arabic.keys():
        raise ValueError("Mismatched paired profiles")
    report = {}
    for name in ("top1", "top3", "coverage", "acceptable_placeable", "correct_nonplacement"):
        pairs = Counter(
            (row[name][0], arabic[key][name][0])
            for key, row in english.items()
            if row[name][1] and arabic[key][name][1]
        )
        n = pairs.total()
        both = pairs[True, True]
        en = pairs[True, False]
        ar = pairs[False, True]
        report[name] = {
            "en": interval(both + en, n),
            "ar": interval(both + ar, n),
            "en_only": interval(en, n),
            "ar_only": interval(ar, n),
            "absolute_gap_pp": round(100 * abs(en - ar) / n, 2) if n else None,
        }
    return report
