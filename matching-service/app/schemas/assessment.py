"""Internal shadow contract. Evidence references are relative to the submitted pair."""

from typing import Annotated, Literal

from pydantic import BaseModel, ConfigDict, Field, StrictBool, field_validator

from app.schemas.allocation import (
    AllocationSolveRequest, AllocationSolveResponse, CandidateExplanation, LockedOverride, ScoringWeights,
)
from app.schemas.candidate import CandidateForAllocation, CandidateMetadata
from app.schemas.position import PositionConstraints, PositionForAllocation

PolicyVersion = Literal["shadow-v1", "shadow-v2"]
RegistryVersion = Annotated[str, Field(pattern=r"^(test-v1|[a-f0-9]{32})$")]


class RegistryPin(BaseModel):
    model_config = ConfigDict(extra="forbid")

    registry_version: RegistryVersion
    registry_snapshot: str | None = Field(default=None, max_length=500_000)


RuleCode = Literal[
    "allowed_cities", "min_gpa", "min_year_of_study", "requires_full_time_commitment",
    "required_majors", "must_have_keywords",
]
State = Literal["eligible", "needs_review", "ineligible"]

# Values of Laravel's App\Enums\City, never display names or free-form addresses.
CITY_IDS = frozenset({
    "damascus", "rural damascus", "aleppo", "homs", "hama", "latakia", "tartus",
    "idlib", "deir ez zor", "raqqa", "hasakah", "dara", "quneitra", "as sweida",
    "jableh", "qamishli",
})


class AssessmentMetadata(CandidateMetadata):
    # Do not let Pydantic turn false into GPA 0, or "yes" into a verified answer.
    @field_validator("gpa", mode="before")
    @classmethod
    def known_gpa(cls, value):
        return value if type(value) in (int, float) and 0 <= value <= 100 else None

    @field_validator("year_of_study", mode="before")
    @classmethod
    def known_year(cls, value):
        return value if type(value) is int and 1 <= value <= 6 else None

    @field_validator("full_time_commitment", mode="before")
    @classmethod
    def known_commitment(cls, value):
        return value if isinstance(value, bool) else None

    @field_validator("city", mode="before")
    @classmethod
    def known_city(cls, value):
        return value if isinstance(value, str) and value in CITY_IDS else None

    @field_validator("major", "field", mode="before")
    @classmethod
    def missing_text(cls, value):
        return "" if value is None else value

    @field_validator("technical_skills", mode="before")
    @classmethod
    def missing_skills(cls, value):
        return [] if value is None else value


class AssessmentCandidate(CandidateForAllocation):
    metadata: AssessmentMetadata
    conflicting_rules: set[RuleCode] = Field(default_factory=set)


class AssessmentConstraints(PositionConstraints):
    model_config = ConfigDict(extra="forbid", strict=True)

    @field_validator("allowed_cities")
    @classmethod
    def validate_city_ids(cls, values):
        if not CITY_IDS.issuperset(values):
            raise ValueError("Unknown city ID")
        return values

    @field_validator("required_majors", "must_have_keywords")
    @classmethod
    def validate_terms(cls, values):
        if any(not term.strip() for term in values):
            raise ValueError("Empty mandatory term")
        return values


class AssessmentPosition(PositionForAllocation):
    accepted_majors: list[str] = Field(default_factory=list)
    constraints: AssessmentConstraints


class _Batch(BaseModel):
    model_config = ConfigDict(extra="forbid")

    candidates: list[AssessmentCandidate] = Field(min_length=1)
    positions: list[AssessmentPosition] = Field(min_length=1)


class AssessmentRequest(_Batch):
    policy_version: Literal["shadow-v1"]


class TerminologyRequest(_Batch, RegistryPin):
    policy_version: Literal["shadow-v2"]


class RegistryPreviewRequest(TerminologyRequest):
    previous: RegistryPin
    weights: ScoringWeights


class ShadowLockRequest(RegistryPin):
    model_config = ConfigDict(extra="forbid")

    policy_version: Literal["shadow-v2"]
    candidate: AssessmentCandidate
    position: AssessmentPosition
    weights: ScoringWeights


class RuleDecision(BaseModel):
    rule: RuleCode
    state: State
    evidence_source: Literal[
        "metadata.city", "metadata.gpa", "metadata.year_of_study",
        "metadata.full_time_commitment", "metadata.major", "metadata.field",
        "metadata.technical_skills",
    ]
    match_method: Literal["city_id", "inclusive_minimum", "boolean", "exact_term", "registry", "position_exception"]
    concept_id: str | None = None
    reason: Literal[
        "matched", "missing_or_invalid", "conflicting_evidence", "city_not_allowed",
        "below_minimum", "commitment_declined", "unresolved_major", "unverified_keyword",
    ]
    keyword_index: int | None = None


class PairDecision(BaseModel):
    candidate_id: str
    position_id: str
    policy_version: PolicyVersion
    registry_version: RegistryVersion | None = None
    state: State
    primary_reason: RuleCode | None
    rules: list[RuleDecision]


class AssessmentResponse(BaseModel):
    pairs: list[PairDecision]


class ShadowLockResponse(BaseModel):
    pair: PairDecision
    failed_rules: list[RuleCode]
    review_rules: list[RuleCode]
    score: float = Field(ge=0, le=1)


class ReviewedPair(BaseModel):
    model_config = ConfigDict(extra="forbid")

    assessment: PairDecision
    # Same order as the assessed rules, including a separate slot for each keyword.
    resolutions: list[Literal["approved", "declined"] | None]


class ReviewedLockRequest(ShadowLockRequest):
    reviewed_pair: ReviewedPair


class ReviewedLock(LockedOverride):
    checked_score: float = Field(ge=0, le=1)
    confirmed_exception: StrictBool


class ReviewedSolveRequest(AllocationSolveRequest, TerminologyRequest):
    snapshot_version: str = Field(pattern=r"^[a-f0-9]{64}$")
    candidates: list[AssessmentCandidate] = Field(min_length=1)
    positions: list[AssessmentPosition] = Field(min_length=1)
    reviewed_pairs: list[ReviewedPair]
    locked_overrides: list[ReviewedLock]


class ReviewedSolveResponse(AllocationSolveResponse):
    snapshot_version: str
    explanations: list[CandidateExplanation]


class ReviewedLockResponse(ShadowLockResponse):
    model_version: str


class IndividualRequest(AssessmentRequest):
    candidates: list[AssessmentCandidate] = Field(min_length=1, max_length=1)
    weights: ScoringWeights
    refresh_vectors: StrictBool = False


class IndividualTerminologyRequest(TerminologyRequest):
    candidates: list[AssessmentCandidate] = Field(min_length=1, max_length=1)
    weights: ScoringWeights
    refresh_vectors: StrictBool = False
