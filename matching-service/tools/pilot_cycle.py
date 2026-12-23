"""Check one private aggregate worksheet. Never authorize generation or publication."""

import json
import sys

from pydantic import BaseModel, ConfigDict, PositiveInt
from pydantic import NonNegativeInt as Count


class Aggregate(BaseModel):
    model_config = ConfigDict(strict=True, extra="forbid")


class Intake(Aggregate):
    eligible_applications: Count
    completed: Count
    pending: Count
    without_cv: Count
    needs_ocr: Count
    failed: Count

    def consistent(self):
        return self.eligible_applications == (
            self.completed
            + self.pending
            + self.without_cv
            + self.needs_ocr
            + self.failed
        )


class Assessment(Aggregate):
    positions: PositiveInt
    pairs: Count
    eligible: Count
    ineligible: Count
    review_pairs: Count
    approved: Count
    declined: Count
    unresolved: Count
    expected_cases: Count
    cases: Count
    open_rules: Count
    inactive_open_rules: Count
    affected_applicants: Count
    oldest_open_minutes: Count | None
    unknown_major_applicants: Count
    unverified_skill_applicants: Count
    decided_cases: Count
    decided_applicants: Count
    reversed_applicants: Count
    position_exceptions: Count

    def consistent(self, completed):
        if not completed or self.pairs != completed * self.positions:
            return False
        if self.pairs != self.eligible + self.ineligible + self.review_pairs:
            return False
        resolved = self.approved + self.declined
        if self.review_pairs != resolved + self.unresolved:
            return False
        if self.expected_cases != self.cases or self.cases < self.review_pairs:
            return False
        if bool(self.cases) != bool(self.review_pairs) or resolved > self.decided_cases:
            return False
        if (
            self.cases
            != self.decided_cases + self.open_rules + self.inactive_open_rules
        ):
            return False
        # A declined pair can still have open siblings which no longer block generation.
        if self.inactive_open_rules and not self.declined:
            return False
        if not self.affected_applicants <= self.unresolved <= self.open_rules:
            return False
        if self.unresolved > self.affected_applicants * self.positions:
            return False
        if bool(self.open_rules) != bool(self.unresolved):
            return False
        if (self.oldest_open_minutes is not None) != bool(self.open_rules):
            return False
        return (
            self.reversed_applicants <= self.decided_applicants <= self.decided_cases
            and bool(self.decided_applicants) == bool(self.decided_cases)
            and resolved <= self.decided_applicants * self.positions
            and self.position_exceptions <= self.pairs
            and max(
                self.affected_applicants,
                self.decided_applicants,
                self.unknown_major_applicants,
                self.unverified_skill_applicants,
            )
            <= completed
        )


class Language(Aggregate):
    completed: Count
    assigned: Count
    acceptable: Count
    ordinary: Count
    sampled: Count

    def consistent(self):
        return (
            self.sampled <= self.ordinary <= self.assigned <= self.completed
            and self.acceptable <= self.assigned
        )


class Results(Aggregate):
    distinct_applications: Count
    assigned: Count
    all_ineligible: Count
    below_threshold: Count
    capacity_full: Count
    confirmed_overrides: Count
    applied_overrides: Count
    unexpected_unassigned: Count
    en: Language
    ar: Language
    bilingual: Language
    elapsed_ms: PositiveInt
    php_peak_mib: PositiveInt
    python_peak_mib: PositiveInt


class Inspection(Aggregate):
    independent_hr_comparisons: Count
    automatic_rejections: Count
    review_cases: Count
    exceptions: Count
    unexpected_unassigned: Count
    reviewer_minutes: PositiveInt


class Incidents(Aggregate):
    unexplained_exclusion: bool
    unauthorized_placement: bool
    data_exposure: bool
    missing_case: bool
    stale_decision: bool
    unreconciled_result: bool


class Cycle(Aggregate):
    intake: Intake
    assessment: Assessment | None
    results: Results | None
    inspection: Inspection | None
    incidents: Incidents


def safe_rate(numerator, denominator):
    # Withhold small cells and their complements, including homogeneous groups.
    if min(numerator, denominator - numerator) < 5:
        return None
    return {
        "count": numerator,
        "of": denominator,
        "percent": round(100 * numerator / denominator, 2),
    }


def reconcile(cycle: Cycle) -> tuple[str, dict]:
    intake, assessment, results, inspection = (
        cycle.intake,
        cycle.assessment,
        cycle.results,
        cycle.inspection,
    )
    if any(cycle.incidents.model_dump().values()):
        return "pause_and_escalate", {}
    if not intake.consistent():
        return "intake_mismatch", {}
    if not assessment:
        if results or inspection:
            return "unexpected_results", {}
        return "await_assessment", {}
    if intake.pending or not assessment.consistent(intake.completed):
        return "assessment_mismatch", {}
    if not results:
        if inspection:
            return "unexpected_inspection", {}
        return ("resolve_reviews" if assessment.unresolved else "await_results"), {}
    languages = {"en": results.en, "ar": results.ar, "bilingual": results.bilingual}
    unassigned = (
        results.all_ineligible + results.below_threshold + results.capacity_full
    )
    if (
        assessment.unresolved
        or intake.completed != results.distinct_applications
        or intake.completed != results.assigned + unassigned
        or results.unexpected_unassigned > unassigned
        or results.confirmed_overrides != results.applied_overrides
        or results.assigned != sum(group.assigned for group in languages.values())
        or intake.completed != sum(group.completed for group in languages.values())
        or results.assigned - results.applied_overrides
        != sum(group.ordinary for group in languages.values())
        or any(not group.consistent() for group in languages.values())
    ):
        return "result_mismatch", {}
    if not inspection:
        return "await_inspection", {}
    expected = (
        intake.completed,
        assessment.ineligible,
        assessment.cases,
        results.applied_overrides + assessment.position_exceptions,
        results.unexpected_unassigned,
    )
    observed = (
        inspection.independent_hr_comparisons,
        inspection.automatic_rejections,
        inspection.review_cases,
        inspection.exceptions,
        inspection.unexpected_unassigned,
    )
    if any(done > total for done, total in zip(observed, expected)):
        return "inspection_mismatch", {}
    if observed != expected or any(
        group.ordinary and not group.sampled for group in languages.values()
    ):
        return "finish_inspection", {}

    # Never echo the worksheet, case ages, free text or linked marginal totals.
    metrics = {}
    if intake.completed >= 5:
        precision = {
            key: safe_rate(group.acceptable, group.assigned)
            for key, group in languages.items()
        }
        metrics = {
            "acceptable_among_assigned": precision if all(precision.values()) else None,
            "reversal": safe_rate(
                assessment.reversed_applicants, assessment.decided_applicants
            ),
            "unknown_major": safe_rate(
                assessment.unknown_major_applicants, intake.completed
            ),
            "unverified_skill": safe_rate(
                assessment.unverified_skill_applicants, intake.completed
            ),
            "elapsed_ms": results.elapsed_ms,
            "php_peak_mib": results.php_peak_mib,
            "python_peak_mib": results.python_peak_mib,
        }
    return "reconciled_requires_signoff", metrics


def unique_fields(items):
    data = dict(items)
    if len(data) != len(items):
        raise ValueError("Duplicate field")
    return data


def main(stream):
    try:
        cycle = Cycle.model_validate(json.load(stream, object_pairs_hook=unique_fields))
        status, metrics = reconcile(cycle)
    except (ValueError, RecursionError, OSError):
        # Validation errors can contain private input values.
        status, metrics = "invalid_worksheet", {}
    print(json.dumps({"status": status, "metrics": metrics}))
    return 0 if status == "reconciled_requires_signoff" else 1


if __name__ == "__main__":
    sys.exit(main(sys.stdin))
