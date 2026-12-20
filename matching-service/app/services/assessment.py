"""Project the shared gate's comparisons onto the shadow evidence policy."""

import re

from app.schemas.assessment import (
    AssessmentCandidate,
    AssessmentPosition,
    AssessmentRequest,
    AssessmentResponse,
    PairDecision,
    PolicyVersion,
    RuleDecision,
)
from app.services.constraints import evaluate_eligibility
from app.services.text_matching import (
    build_candidate_corpus_segments,
    compile_phrase_pattern,
    normalize_text,
)

_UNKNOWN = {"", "unknown", "n/a", "غير معروف"}
_NEGATION = re.compile(r"\b(no|not|never|without|لا|ليس|بدون|لم|غير)\b")


def _skill_evidence(candidate: AssessmentCandidate) -> dict[str, str | None]:
    declared = {normalize_text(item) for item in candidate.metadata.technical_skills} - _UNKNOWN
    negated = [text for text in build_candidate_corpus_segments(candidate) if _NEGATION.search(text)]
    evidence = {}
    for term in declared:
        # A declaration must be exact. Prose can raise doubt but never establish proof.
        if term.isalpha() and len(term) <= 2:
            evidence[term] = "unverified_keyword"
        elif negated and any(map(compile_phrase_pattern(term).search, negated)):
            evidence[term] = "conflicting_evidence"
        else:
            evidence[term] = None
    return evidence


def _decision(
    candidate: AssessmentCandidate,
    position: AssessmentPosition,
    failed: set[str],
    skills: dict[str, str | None],
    version: PolicyVersion,
) -> PairDecision:
    meta = candidate.metadata
    requirements = position.constraints
    rules: list[RuleDecision] = []

    def record(rule, source, method, known, *, failure=None, review=None, index=None):
        if rule in candidate.conflicting_rules:
            state, reason = "needs_review", "conflicting_evidence"
        elif not known:
            state, reason = "needs_review", "missing_or_invalid"
        elif review is not None:
            state, reason = "needs_review", review
        elif failure is not None and rule in failed:
            state, reason = "ineligible", failure
        else:
            state, reason = "eligible", "matched"
        rules.append(RuleDecision(
            rule=rule, state=state, evidence_source=source,
            match_method=method, reason=reason, keyword_index=index,
        ))

    if requirements.allowed_cities:
        record("allowed_cities", "metadata.city", "city_id", meta.city is not None,
               failure="city_not_allowed")
    if requirements.min_gpa is not None:
        record("min_gpa", "metadata.gpa", "inclusive_minimum", meta.gpa is not None,
               failure="below_minimum")
    if requirements.min_year_of_study is not None:
        record("min_year_of_study", "metadata.year_of_study", "inclusive_minimum",
               meta.year_of_study is not None, failure="below_minimum")
    if requirements.requires_full_time_commitment:
        record("requires_full_time_commitment", "metadata.full_time_commitment",
               "boolean", meta.full_time_commitment is not None, failure="commitment_declined")

    if requirements.required_majors:
        major = normalize_text(meta.major)
        source = "metadata.major" if major else "metadata.field"
        term = major or normalize_text(meta.field)
        matched = any(term == normalize_text(item) for item in requirements.required_majors)
        record("required_majors", source, "exact_term", term not in _UNKNOWN,
               review=None if matched else "unresolved_major")

    for index, item in enumerate(requirements.must_have_keywords):
        review = skills.get(normalize_text(item), "unverified_keyword")
        record("must_have_keywords", "metadata.technical_skills", "exact_term",
               bool(skills), review=review, index=index)

    primary = next(
        (rule for state in ("ineligible", "needs_review") for rule in rules if rule.state == state),
        None,
    )
    return PairDecision(
        candidate_id=candidate.candidate_id,
        position_id=position.position_id,
        policy_version=version,
        state=primary.state if primary else "eligible",
        primary_reason=primary.rule if primary else None,
        rules=rules,
    )


def assess(request: AssessmentRequest) -> AssessmentResponse:
    gate = evaluate_eligibility(request.candidates, request.positions)
    pairs = []
    check_skills = any(p.constraints.must_have_keywords for p in request.positions)
    for i, candidate in enumerate(request.candidates):
        skills = _skill_evidence(candidate) if check_skills else {}
        for j, position in enumerate(request.positions):
            failed = {reason.rule for reason in gate.disqualifications.get((i, j), ())}
            pairs.append(_decision(candidate, position, failed, skills, request.policy_version))
    return AssessmentResponse(pairs=pairs)
