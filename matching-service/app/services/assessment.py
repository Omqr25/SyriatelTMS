"""Project the shared gate's comparisons onto the shadow evidence policy."""

from app.schemas.assessment import (
    AssessmentCandidate,
    AssessmentPosition,
    AssessmentRequest,
    AssessmentResponse,
    PairDecision,
    PolicyVersion,
    RuleDecision,
    TerminologyRequest,
)
from app.services.constraints import evaluate_eligibility
from app.services.terminology import NEGATION, UNKNOWN, V1_NEGATION, Registry, negated
from app.services.text_matching import build_candidate_corpus_segments, normalize_text


def _skill_evidence(
    candidate: AssessmentCandidate, registry: Registry | None,
) -> dict[str, str | None]:
    declared = {normalize_text(item) for item in candidate.metadata.technical_skills} - UNKNOWN
    segments = build_candidate_corpus_segments(candidate)
    pattern = NEGATION if registry else V1_NEGATION
    evidence = {}
    for term in declared:
        # Only whole declarations establish proof. Prose can contradict any spelling.
        concept = registry.resolve("skill", term) if registry else None
        if not concept and (registry or (term.isalpha() and len(term) <= 2)):
            evidence[term] = "unverified_keyword"
        else:
            terms = concept.terms if concept else (term,)
            reason = "conflicting_evidence" if negated(terms, segments, pattern) else None
            for label in terms:
                evidence[label] = reason
    return evidence


def _decision(
    candidate: AssessmentCandidate,
    position: AssessmentPosition,
    failed: set[str],
    skills: dict[str, str | None],
    version: PolicyVersion,
    registry: Registry | None,
) -> PairDecision:
    meta = candidate.metadata
    requirements = position.constraints
    rules: list[RuleDecision] = []

    def record(rule, source, method, known, *, failure=None, review=None, index=None, concept=None):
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
            **({"concept_id": concept.id} if concept and state == "eligible" else {}),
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

    method = "registry" if registry else "exact_term"
    if requirements.required_majors:
        major = normalize_text(meta.major)
        source = "metadata.major" if major else "metadata.field"
        term = major or normalize_text(meta.field)
        concept = registry.resolve("major", term) if registry else None
        if registry:
            matched = concept is not None and any(
                registry.resolve("major", item) is concept for item in requirements.required_majors
            )
        else:
            matched = any(term == normalize_text(item) for item in requirements.required_majors)
        record("required_majors", source, method, term not in UNKNOWN, concept=concept,
               review=None if matched else "unresolved_major")

    for index, item in enumerate(requirements.must_have_keywords):
        review = skills.get(normalize_text(item), "unverified_keyword")
        record("must_have_keywords", "metadata.technical_skills", method,
               bool(skills), review=review, index=index,
               concept=registry.resolve("skill", item) if registry else None)

    primary = next(
        (rule for state in ("ineligible", "needs_review") for rule in rules if rule.state == state),
        None,
    )
    return PairDecision(
        candidate_id=candidate.candidate_id,
        position_id=position.position_id,
        policy_version=version,
        **({"registry_version": registry.version} if registry else {}),
        state=primary.state if primary else "eligible",
        primary_reason=primary.rule if primary else None,
        rules=rules,
    )


def assess(
    request: AssessmentRequest | TerminologyRequest, registry: Registry | None = None,
) -> AssessmentResponse:
    expected = request.registry_version if isinstance(request, TerminologyRequest) else None
    if expected != (registry.version if registry else None):
        raise ValueError("Assessment registry mismatch")
    gate = evaluate_eligibility(request.candidates, request.positions)
    pairs = []
    check_skills = any(p.constraints.must_have_keywords for p in request.positions)
    for i, candidate in enumerate(request.candidates):
        skills = _skill_evidence(candidate, registry) if check_skills else {}
        for j, position in enumerate(request.positions):
            failed = {reason.rule for reason in gate.disqualifications.get((i, j), ())}
            pairs.append(_decision(candidate, position, failed, skills, request.policy_version, registry))
    return AssessmentResponse(pairs=pairs)
