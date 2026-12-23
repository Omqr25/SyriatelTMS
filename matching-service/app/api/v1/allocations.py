from fastapi import APIRouter, Depends, HTTPException, Request, status
from starlette.concurrency import run_in_threadpool

from app.core.config import settings
from app.core.security import verify_api_key
from app.schemas.allocation import (
    AllocationExplainRequest,
    AllocationExplainResponse,
    AllocationSolveRequest,
    AllocationSolveResponse,
    LockCheckRequest,
    LockCheckResponse,
)
from app.schemas.assessment import (
    AssessmentRequest,
    AssessmentResponse,
    IndividualRequest,
    IndividualTerminologyRequest,
    RegistryPin,
    RegistryPreviewRequest,
    ReviewedLockRequest,
    ReviewedLockResponse,
    ReviewedSolveRequest,
    ReviewedSolveResponse,
    ShadowLockRequest,
    ShadowLockResponse,
    TerminologyRequest,
)
from app.services import explainer as explainer_service
from app.services import solver as solver_service
from app.services.assessment import assess, reviewed_eligibility
from app.services.constraints import evaluate_eligibility
from app.services.embedder import build_candidate_vectors
from app.services.scorer import score_pairs
from app.services.suggestions import SuggestionRequest
from app.services.terminology import AliasCollision, Registry, load_registry

router = APIRouter(
    prefix="/api/v1/allocations",
    tags=["Allocations"],
    dependencies=[Depends(verify_api_key)],
)


def _resolve_model_version(request: Request) -> str:
    state_version = getattr(request.app.state, "embedding_model_version", None)
    if isinstance(state_version, str) and state_version and state_version != "none":
        return state_version
    return settings.EMBEDDING_MODEL


def _require_shadow() -> None:
    if not settings.ELIGIBILITY_SHADOW_ENABLED:
        raise HTTPException(status_code=404, detail="shadow_disabled")


def _registry(pin: RegistryPin) -> Registry:
    if settings.APP_ENV.strip().lower() not in {"development", "local", "test", "testing"}:
        raise HTTPException(status_code=404, detail="test_registry_disabled")
    try:
        return load_registry(pin.registry_version, pin.registry_snapshot)
    except (OSError, ValueError) as exc:
        raise HTTPException(status_code=503, detail="invalid_terminology_registry") from exc


@router.post("/registry", dependencies=[Depends(_require_shadow)])
def validate_registry(payload: RegistryPin) -> dict:
    try:
        registry = _registry(payload)
    except HTTPException as error:
        if error.status_code != 503 or payload.registry_snapshot is None:
            raise
        collision = isinstance(error.__cause__, AliasCollision)
        return {"error": "alias_collision" if collision else "registry_invalid"}
    return {"registry_version": registry.version, "concepts": registry.concepts}


@router.post("/registry/preview", dependencies=[Depends(_require_shadow)])
def preview_registry(payload: RegistryPreviewRequest) -> dict:
    current, proposed = _registry(payload.previous), _registry(payload)
    try:
        pairs = assess(payload, proposed).pairs
        before, after = (
            score_pairs(payload.candidates, payload.positions, payload.weights, registry=registry)
            for registry in (current, proposed)
        )
    except ValueError as exc:
        raise HTTPException(status_code=422, detail="invalid_assessment_batch") from exc
    changed = (
        (before.required_skills_lexical != after.required_skills_lexical)
        | (before.preferred_skills_lexical != after.preferred_skills_lexical)
        | (before.total_scores != after.total_scores)
    )
    return {"previous_version": current.version, "pairs": [
        {**pair.model_dump(), "score_changed": bool(flag)}
        for pair, flag in zip(pairs, changed.flat, strict=True)
    ]}


@router.post("/suggestions", dependencies=[Depends(_require_shadow)])
def suggest_concepts(payload: SuggestionRequest, request: Request) -> dict:
    if not settings.MATCHING_SUGGESTIONS_ENABLED:
        raise HTTPException(status_code=404, detail="suggestions_disabled")
    registry = _registry(payload)
    state = request.app.state
    try:
        return state.suggestion_index.retrieve(payload, registry, state.embedding_model)
    except Exception:
        # Encoder errors can contain input text. Keep review independent of retrieval.
        raise HTTPException(status_code=503, detail="suggestions_unavailable") from None


@router.post("/assess", dependencies=[Depends(_require_shadow)], response_model_exclude_unset=True)
def assess_allocations(payload: AssessmentRequest | TerminologyRequest) -> AssessmentResponse:
    registry = _registry(payload) if isinstance(payload, TerminologyRequest) else None
    try:
        return assess(payload, registry)
    except ValueError as exc:
        raise HTTPException(status_code=422, detail="invalid_assessment_batch") from exc


@router.post("/recommend")
def recommend(
    payload: IndividualRequest | IndividualTerminologyRequest, request: Request,
) -> dict:
    registry = None
    if isinstance(payload, IndividualTerminologyRequest):
        _require_shadow()
        registry = _registry(payload)
    if payload.refresh_vectors:
        # Metadata edits can change the semantic facets without changing the CV.
        model = getattr(request.app.state, "embedding_model", None)
        if model is None:
            raise HTTPException(status_code=503, detail="model_unavailable")
        candidate = payload.candidates[0]
        try:
            candidate.vectors = build_candidate_vectors(candidate.metadata, candidate.parsed_cv, model)
        except Exception:
            # Encoder failures can contain private text.
            raise HTTPException(status_code=503, detail="model_unavailable") from None
    try:
        pairs = assess(payload, registry).pairs
        missing: list[list[int]] = []
        scores = score_pairs(
            payload.candidates, payload.positions, payload.weights, registry=registry, missing_required=missing,
        )
    except ValueError as exc:
        raise HTTPException(status_code=422, detail="invalid_recommendation_inputs") from exc
    return {
        "model_version": _resolve_model_version(request),
        "pairs": [
            {
                **pair.model_dump(),
                "missing_required_indices": missing[index],
                "score": float(scores.total_scores[0, index]),
                "score_breakdown": scores.breakdown(0, index).model_dump(),
            }
            for index, pair in enumerate(pairs)
        ],
    }


@router.post("/check-lock", response_model_exclude_unset=True)
def check_lock(
    payload: ReviewedLockRequest | ShadowLockRequest | LockCheckRequest, request: Request,
) -> ReviewedLockResponse | ShadowLockResponse | LockCheckResponse:
    candidates, positions = [payload.candidate], [payload.position]
    if isinstance(payload, ShadowLockRequest):
        _require_shadow()
        registry = _registry(payload)
        batch = TerminologyRequest(
            policy_version=payload.policy_version, registry_version=registry.version,
            candidates=candidates, positions=positions,
        )
        try:
            if isinstance(payload, ReviewedLockRequest):
                eligibility = reviewed_eligibility(batch, [payload.reviewed_pair], registry)
                scoring = score_pairs(candidates, positions, weights=payload.weights, registry=registry)
                return ReviewedLockResponse(
                    pair=payload.reviewed_pair.assessment,
                    failed_rules=eligibility.reasons_for_pair(0, 0), review_rules=[],
                    score=float(scoring.total_scores[0, 0]), model_version=_resolve_model_version(request),
                )
            pair, = assess(batch, registry).pairs
            scoring = score_pairs(candidates, positions, weights=payload.weights, registry=registry)
        except ValueError as exc:
            raise HTTPException(status_code=422, detail="invalid_shadow_lock") from exc
        return ShadowLockResponse(
            pair=pair,
            failed_rules=[r.rule for r in pair.rules if r.state == "ineligible"],
            review_rules=list(dict.fromkeys(r.rule for r in pair.rules if r.state == "needs_review")),
            score=float(scoring.total_scores[0, 0]),
        )

    try:
        eligibility = evaluate_eligibility(candidates, positions)
        scoring = score_pairs(candidates, positions, weights=payload.weights)
    except ValueError as exc:
        raise HTTPException(status_code=422, detail=str(exc)) from exc

    return LockCheckResponse(
        failed_rules=[reason.rule for reason in eligibility.disqualifications.get((0, 0), [])],
        score=float(scoring.total_scores[0, 0]),
    )


@router.post("/solve")
async def solve_allocations(
    payload: ReviewedSolveRequest | AllocationSolveRequest,
    request: Request,
) -> ReviewedSolveResponse | AllocationSolveResponse:
    registry = None
    if isinstance(payload, ReviewedSolveRequest):
        _require_shadow()
        registry = _registry(payload)
    model_version = _resolve_model_version(request)
    try:
        return await run_in_threadpool(
            solver_service.solve_allocations,
            payload,
            model_version=model_version,
            registry=registry,
            unfilled_penalty=settings.SOLVER_UNFILLED_PENALTY,
            max_time_seconds=settings.SOLVER_MAX_TIME_SECONDS,
            low_cv_completeness_threshold=settings.REVIEW_MIN_CV_COMPLETENESS,
            near_threshold_margin=settings.REVIEW_THRESHOLD_MARGIN,
            near_tie_gap=settings.REVIEW_ALTERNATIVE_GAP,
        )
    except ValueError as exc:
        raise HTTPException(
            status_code=status.HTTP_422_UNPROCESSABLE_CONTENT,
            detail="invalid_review_snapshot" if registry else str(exc),
        ) from exc


@router.post("/explain", response_model=AllocationExplainResponse)
async def explain_allocations(
    payload: AllocationExplainRequest,
    request: Request,
) -> AllocationExplainResponse:
    provider = getattr(request.app.state, "allocation_explanation_provider", None)
    try:
        return await explainer_service.explain_allocations(
            payload.items,
            provider=provider,
            max_concurrency=settings.EXPLANATION_MAX_CONCURRENCY,
            low_cv_completeness_threshold=settings.REVIEW_MIN_CV_COMPLETENESS,
        )
    except ValueError as exc:
        raise HTTPException(
            status_code=status.HTTP_422_UNPROCESSABLE_CONTENT,
            detail=str(exc),
        ) from exc