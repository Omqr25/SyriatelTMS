import hashlib
import io
import json
import math
import sys
import threading
import time
import types

import pymupdf
import pytest
from docx import Document
from fastapi.testclient import TestClient
from ortools.sat.python import cp_model

from app.api.v1 import candidates as candidate_routes
from app.core.config import settings
from app.main import app
from app.schemas.allocation import CandidateExplanation, ExplanationItemInput
from app.schemas.candidate import ParsedCV
from app.services.parser import CVParsingError
from tests.conftest import FakeSentenceTransformer, make_fake_embedding_model

AUTH_HEADERS = {"X-API-Key": settings.INTERNAL_API_KEY}


@pytest.fixture
def client(monkeypatch):
    # Prevent integration tests from downloading the real model or calling a
    # live LLM when local .env defines their settings.
    monkeypatch.setattr(settings, "EMBEDDING_MODEL", "")
    monkeypatch.setattr(settings, "EXTRACTION_LLM_BASE_URL", None)
    monkeypatch.setattr(settings, "EXTRACTION_LLM_MODEL", None)
    monkeypatch.setattr(settings, "EXTRACTION_LLM_API_KEY", None)
    monkeypatch.setattr(settings, "EXPLANATION_LLM_BASE_URL", None)
    monkeypatch.setattr(settings, "EXPLANATION_LLM_MODEL", None)
    monkeypatch.setattr(settings, "EXPLANATION_LLM_API_KEY", None)
    with TestClient(app) as test_client:
        fake_model = make_fake_embedding_model(dimension=4)
        app.state.embedding_model = fake_model
        app.state.embedding_model_version = fake_model.model_version
        app.state.models_loaded = True
        yield test_client


def make_docx(*, text: str | None = None) -> bytes:
    document = Document()
    if text is not None:
        document.add_paragraph(text)
    else:
        document.add_heading("Skills", level=1)
        document.add_paragraph("Python, FastAPI, PostgreSQL")
        document.add_heading("Experience", level=1)
        document.add_paragraph(
            "Built and maintained backend APIs, automated integration tests, and "
            "deployment pipelines. Collaborated with engineering teams on production "
            "services and documented reliable release processes."
        )
        document.add_heading("Education", level=1)
        document.add_paragraph("BSc Computer Science")
    stream = io.BytesIO()
    document.save(stream)
    return stream.getvalue()


def make_pdf_cv() -> bytes:
    document = pymupdf.open()
    page = document.new_page()
    sections = [
        ("Skills", ["Python, FastAPI, Socket.io, ML.NET"]),
        (
            "Experience",
            [
                "Built backend APIs and maintained automated deployment pipelines across production services.",
                "Contact: 0944 123456 | person@example.com | 12345678901",
            ],
        ),
        ("Education", ["BSc Computer Science, 2020-2024"]),
    ]
    y = 72
    for heading, body_lines in sections:
        page.insert_text((72, y), heading, fontsize=15, fontname="hebo")
        y += 22
        for line in body_lines:
            page.insert_text((72, y), line, fontsize=11, fontname="helv")
            y += 18
        y += 18
    content = document.tobytes()
    document.close()
    return content


def _sample_candidate(candidate_id: str = "c1", meta_id: str | None = None) -> dict:
    return {
        "candidate_id": candidate_id,
        "metadata": {"candidate_id": meta_id or candidate_id},
        "parsed_cv": {},
        "vectors": {"skills": [1.0], "academic": [1.0], "practical": [1.0]},
    }


def _sample_position(position_id: str = "p1", min_seats: int = 0, max_seats: int = 2) -> dict:
    return {
        "position_id": position_id,
        "title": "AI Intern",
        "min_seats": min_seats,
        "max_seats": max_seats,
        "vectors": {"skills": [1.0], "academic": [1.0], "practical": [1.0]},
    }


# ── Health, Lifespan & Auth ────────────────────────────────────────────────


def test_lock_check_uses_current_rules_and_unlocked_score(client):
    candidate = _sample_candidate()
    position = _sample_position()
    payload = {"candidate": candidate, "position": position, "weights": {}}
    url = "/api/v1/allocations/check-lock"
    assert client.post(url, json=payload).status_code == 401
    assert client.post(url, json=payload, headers=AUTH_HEADERS).json() == {
        "failed_rules": [], "score": 1.0,
    }
    position["constraints"] = {"min_gpa": 80, "must_have_keywords": ["Python"]}
    candidate["vectors"] = {key: [0.0] for key in candidate["vectors"]}
    assert client.post(url, json=payload, headers=AUTH_HEADERS).json() == {
        "failed_rules": ["min_gpa", "must_have_keywords"], "score": 0.0,
    }


def test_health_and_ready_probes(client):
    health_res = client.get("/health")
    assert health_res.status_code == 200
    assert "X-Request-ID" in health_res.headers

    assert client.get("/ready").status_code == 200
    app.state.models_loaded = False
    assert client.get("/ready").status_code == 503
    app.state.models_loaded = True
    assert client.get("/ready").status_code == 200


def test_lifespan_loads_model_asynchronously_and_transitions_ready(monkeypatch):
    load_started = threading.Event()
    allow_load_finish = threading.Event()

    class StubSentenceTransformer(FakeSentenceTransformer):
        def __init__(self, model_name: str) -> None:
            load_started.set()
            assert allow_load_finish.wait(timeout=5.0)
            super().__init__(dimension=4)

    fake_st_module = types.ModuleType("sentence_transformers")
    fake_st_module.SentenceTransformer = StubSentenceTransformer
    monkeypatch.setitem(sys.modules, "sentence_transformers", fake_st_module)
    monkeypatch.setattr(settings, "EMBEDDING_MODEL", "BAAI/bge-m3")
    monkeypatch.setattr(settings, "EXTRACTION_LLM_BASE_URL", None)
    monkeypatch.setattr(settings, "EXTRACTION_LLM_MODEL", None)
    monkeypatch.setattr(settings, "EXTRACTION_LLM_API_KEY", None)

    with TestClient(app) as live_client:
        assert load_started.wait(timeout=2.0)
        # While loading in background, /health is alive and /ready reports 503.
        assert live_client.get("/health").status_code == 200
        assert live_client.get("/ready").status_code == 503

        allow_load_finish.set()
        deadline = time.monotonic() + 5.0
        while time.monotonic() < deadline:
            if live_client.get("/ready").status_code == 200:
                break
            time.sleep(0.01)

        assert live_client.get("/ready").status_code == 200
        res = live_client.post(
            "/api/v1/positions/embed",
            json={
                "position_id": "pos-live",
                "title": "Backend Intern",
                "required_skills": ["Python"],
            },
            headers=AUTH_HEADERS,
        )
        assert res.status_code == 200
        assert res.json()["model_version"] == "BAAI/bge-m3"


def test_lifespan_keeps_ready_at_503_when_model_load_fails(monkeypatch):
    load_attempted = threading.Event()

    def failing_loader(model_name: str):
        load_attempted.set()
        raise RuntimeError("weights missing")

    fake_st_module = types.ModuleType("sentence_transformers")
    fake_st_module.SentenceTransformer = failing_loader
    monkeypatch.setitem(sys.modules, "sentence_transformers", fake_st_module)
    monkeypatch.setattr(settings, "EMBEDDING_MODEL", "BAAI/bge-m3")

    with TestClient(app) as live_client:
        assert load_attempted.wait(timeout=2.0)
        deadline = time.monotonic() + 2.0
        while time.monotonic() < deadline and not live_client.app.state.model_load_task.done():
            time.sleep(0.01)
        assert live_client.get("/health").status_code == 200
        assert live_client.get("/ready").status_code == 503


def test_protected_routes_reject_missing_or_wrong_api_key(client):
    res_missing = client.post("/api/v1/positions/embed", json={})
    res_wrong = client.post(
        "/api/v1/positions/embed",
        json={},
        headers={"X-API-Key": "wrong-key"},
    )
    assert res_missing.status_code == 401
    assert res_wrong.status_code == 401


# ── Position embedding ─────────────────────────────────────────────────────


def test_position_embed_rejects_invalid_payload(client):
    bad = client.post("/api/v1/positions/embed", json={}, headers=AUTH_HEADERS)
    assert bad.status_code == 422


def test_position_embed_requires_more_than_a_title(client):
    response = client.post(
        "/api/v1/positions/embed",
        json={"position_id": "p", "title": "Intern", "required_skills": ["  "]},
        headers=AUTH_HEADERS,
    )
    assert response.status_code == 422


def test_position_embed_rejects_all_zero_result(client, monkeypatch):
    monkeypatch.setattr(
        app.state.embedding_model, "encode_texts", lambda *args, **kwargs: [[0.0]] * 3
    )
    response = client.post(
        "/api/v1/positions/embed",
        json={"position_id": "p", "title": "Intern", "description": "Build APIs"},
        headers=AUTH_HEADERS,
    )
    assert response.status_code == 500


def test_position_embed_returns_503_without_model(client):
    saved = app.state.embedding_model
    app.state.embedding_model = None
    try:
        res = client.post(
            "/api/v1/positions/embed",
            json={
                "position_id": "pos-1",
                "title": "Backend Intern",
                "required_skills": ["PHP", "Laravel", "MySQL"],
            },
            headers=AUTH_HEADERS,
        )
        assert res.status_code == 503
    finally:
        app.state.embedding_model = saved


def test_position_embed_returns_500_when_embedding_raises(client, monkeypatch):
    def boom(*args, **kwargs):
        raise RuntimeError("encoder error")

    monkeypatch.setattr(app.state.embedding_model, "encode_texts", boom)
    res = client.post(
        "/api/v1/positions/embed",
        json={
            "position_id": "pos-1",
            "title": "Backend Intern",
            "required_skills": ["Python"],
        },
        headers=AUTH_HEADERS,
    )
    assert res.status_code == 500


def test_position_embed_returns_vectors_with_model(client):
    res = client.post(
        "/api/v1/positions/embed",
        json={
            "position_id": "pos-1",
            "title": "Backend Intern",
            "required_skills": ["Python", "FastAPI"],
            "preferred_skills": ["Docker"],
            "target_majors": ["Computer Science"],
            "academic_level": "Bachelor",
            "responsibilities": "Build and maintain APIs",
            "experience_level": "Junior",
        },
        headers=AUTH_HEADERS,
    )
    assert res.status_code == 200, res.text
    payload = res.json()
    assert payload["position_id"] == "pos-1"
    assert len(payload["vectors"]["skills"]) == 4
    assert len(payload["vectors"]["academic"]) == 4
    assert len(payload["vectors"]["practical"]) == 4
    assert payload["model_version"] == "fake-test-model"


# ── Candidate ingestion ───────────────────────────────────────────────────


def test_candidate_ingest_multipart_contract(client):
    content = make_docx()
    meta = json.dumps(
        {
            "candidate_id": "cand-1",
            "city": "Damascus",
            "gpa": 85.5,
            "technical_skills": ["Python", "FastAPI"],
        }
    )
    res = client.post(
        "/api/v1/candidates/ingest",
        headers=AUTH_HEADERS,
        files={"cv_file": ("cv.docx", content, "application/octet-stream")},
        data={"metadata": meta},
    )

    assert res.status_code == 200, res.text
    payload = res.json()
    assert payload["candidate_id"] == "cand-1"
    assert payload["cv_hash"] == hashlib.sha256(content).hexdigest()
    assert payload["extraction_status"] == "completed"
    assert payload["extraction_method"] == "fallback_heuristic"
    assert payload["parsed_cv"]["skills"] == ["Python", "FastAPI", "PostgreSQL"]
    assert payload["vectors"] is not None
    assert len(payload["vectors"]["skills"]) == 4
    assert len(payload["vectors"]["academic"]) == 4
    assert len(payload["vectors"]["practical"]) == 4
    assert payload["model_version"] == "fake-test-model"


def test_candidate_ingest_returns_503_without_embedding_model(client):
    saved = app.state.embedding_model
    app.state.embedding_model = None
    try:
        res = client.post(
            "/api/v1/candidates/ingest",
            headers=AUTH_HEADERS,
            files={"cv_file": ("cv.docx", make_docx(), "application/octet-stream")},
            data={"metadata": json.dumps({"candidate_id": "cand-unready"})},
        )
        assert res.status_code == 503
    finally:
        app.state.embedding_model = saved


def test_candidate_ingest_embedding_failure_returns_500(client, monkeypatch):
    def boom(*args, **kwargs):
        raise RuntimeError("OOM during encode")

    monkeypatch.setattr(app.state.embedding_model, "encode_texts", boom)
    res = client.post(
        "/api/v1/candidates/ingest",
        headers=AUTH_HEADERS,
        files={"cv_file": ("cv.docx", make_docx(), "application/octet-stream")},
        data={"metadata": json.dumps({"candidate_id": "cand-oom"})},
    )
    assert res.status_code == 500


def test_candidate_ingest_real_pdf_end_to_end(client):
    content = make_pdf_cv()
    res = client.post(
        "/api/v1/candidates/ingest",
        headers=AUTH_HEADERS,
        files={"cv_file": ("cv.pdf", content, "application/pdf")},
        data={"metadata": json.dumps({"candidate_id": "cand-pdf"})},
    )

    assert res.status_code == 200, res.text
    payload = res.json()
    assert payload["extraction_status"] == "completed"
    assert payload["extraction_method"] == "fallback_heuristic"
    assert payload["cv_hash"] == hashlib.sha256(content).hexdigest()
    assert "Socket.io" in payload["parsed_cv"]["skills"]
    assert "ML.NET" in payload["parsed_cv"]["skills"]
    assert "0944 123456" not in payload["parsed_cv"]["experience_summary"]
    assert "2020-2024" in payload["parsed_cv"]["education_summary"]
    assert payload["vectors"] is not None
    assert payload["model_version"] == "fake-test-model"


def test_candidate_ingest_arabic_docx_end_to_end(client):
    document = Document()
    document.add_paragraph("المهارات التقنية")
    document.add_paragraph("بايثون، فاست أي بي آي، دوكر")
    document.add_paragraph("الخبرة العملية")
    document.add_paragraph(
        "تطوير واجهات برمجية خلفية واختبار الأنظمة الموزعة والعمل مع فرق هندسية لبناء خدمات مستقرة."
    )
    document.add_paragraph("التعليم")
    document.add_paragraph("بكالوريوس هندسة معلوماتية من جامعة دمشق")
    stream = io.BytesIO()
    document.save(stream)

    res = client.post(
        "/api/v1/candidates/ingest",
        headers=AUTH_HEADERS,
        files={"cv_file": ("arabic_cv.docx", stream.getvalue(), "application/octet-stream")},
        data={"metadata": json.dumps({"candidate_id": "cand-ar"})},
    )

    assert res.status_code == 200, res.text
    payload = res.json()
    assert payload["extraction_status"] == "completed"
    assert payload["extraction_method"] == "fallback_heuristic"
    assert payload["parsed_cv"]["skills"] == ["بايثون", "فاست أي بي آي", "دوكر"]
    assert "جامعة دمشق" in payload["parsed_cv"]["education_summary"]
    assert payload["parsed_cv"]["cv_completeness_score"] > 0.0
    assert payload["vectors"] is not None
    assert payload["model_version"] == "fake-test-model"


def test_candidate_pii_is_scrubbed_before_provider_call(client, monkeypatch):
    class CapturingProvider:
        received_markdown = None

        async def extract(self, scrubbed_markdown: str) -> ParsedCV:
            self.received_markdown = scrubbed_markdown
            return ParsedCV(skills=["Python"], cv_completeness_score=0.2)

    provider = CapturingProvider()
    monkeypatch.setattr(app.state, "cv_extraction_provider", provider, raising=False)
    content = make_docx(
        text=(
            "Experienced developer with Python, Socket.io, and API skills. Contact: "
            "private.person@example.com, https://portfolio.example.com/me, "
            "+963 944 123 456, 0944 123456, national id 12345678901. "
            "Built services, wrote automated tests, and supported deployments."
        )
    )
    res = client.post(
        "/api/v1/candidates/ingest",
        headers=AUTH_HEADERS,
        files={"cv_file": ("cv.docx", content, "application/octet-stream")},
        data={"metadata": json.dumps({"candidate_id": "cand-pii"})},
    )

    assert res.status_code == 200, res.text
    assert res.json()["extraction_method"] == "llm"
    assert provider.received_markdown is not None
    assert "Socket.io" in provider.received_markdown
    for secret in (
        "private.person@example.com",
        "https://portfolio.example.com/me",
        "+963 944 123 456",
        "0944 123456",
        "12345678901",
    ):
        assert secret not in provider.received_markdown


def test_candidate_ingest_short_document_returns_needs_ocr(client):
    content = make_docx(text="Too short")
    res = client.post(
        "/api/v1/candidates/ingest",
        headers=AUTH_HEADERS,
        files={
            "cv_file": (
                "cv.docx",
                content,
                "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
            )
        },
        data={"metadata": json.dumps({"candidate_id": "cand-short"})},
    )
    assert res.status_code == 200, res.text
    payload = res.json()
    assert payload["extraction_status"] == "needs_ocr"
    assert payload["extraction_method"] == "none"
    assert payload["parsed_cv"] is None
    assert payload["vectors"] is None
    assert "OCR" in payload["extraction_error"]


def test_candidate_ingest_surfaces_document_conversion_failure(client, monkeypatch):
    def fail_parse(*args, **kwargs):
        raise CVParsingError(
            "The validated DOCX file could not be converted.",
            cv_hash="a" * 64,
        )

    monkeypatch.setattr(candidate_routes, "parse_cv", fail_parse)
    res = client.post(
        "/api/v1/candidates/ingest",
        headers=AUTH_HEADERS,
        files={"cv_file": ("cv.docx", make_docx(), "application/octet-stream")},
        data={"metadata": json.dumps({"candidate_id": "cand-broken"})},
    )
    assert res.status_code == 200, res.text
    payload = res.json()
    assert payload["extraction_status"] == "failed"
    assert payload["extraction_method"] == "none"
    assert payload["cv_hash"] == "a" * 64
    assert payload["vectors"] is None
    assert "could not be converted" in payload["extraction_error"]


def test_candidate_ingest_rejects_mime_extension_mismatch(client):
    content = make_docx()
    res = client.post(
        "/api/v1/candidates/ingest",
        headers=AUTH_HEADERS,
        files={"cv_file": ("cv.pdf", content, "application/pdf")},
        data={"metadata": json.dumps({"candidate_id": "cand-1"})},
    )
    assert res.status_code == 415


def test_candidate_ingest_rejects_oversized_file(client, monkeypatch):
    monkeypatch.setattr(settings, "CV_MAX_FILE_SIZE_BYTES", 512)
    res = client.post(
        "/api/v1/candidates/ingest",
        headers=AUTH_HEADERS,
        files={"cv_file": ("cv.docx", b"x" * 513, "application/octet-stream")},
        data={"metadata": json.dumps({"candidate_id": "cand-large"})},
    )
    assert res.status_code == 413


def test_candidate_ingest_rejects_malformed_json_metadata(client):
    res = client.post(
        "/api/v1/candidates/ingest",
        headers=AUTH_HEADERS,
        files={"cv_file": ("cv.docx", make_docx(), "application/octet-stream")},
        data={"metadata": "{not-valid-json"},
    )
    assert res.status_code == 422


# ── Allocation & explanation (Phase 6) ─────────────────────────────────────


def _alloc_candidate(
    candidate_id: str,
    *,
    skills_vec: list[float],
    city: str | None = "Damascus",
    gpa: float | None = 90.0,
    technical_skills: list[str] | None = None,
    cv_skills: list[str] | None = None,
    cv_completeness_score: float = 0.90,
) -> dict:
    skills_list = [] if technical_skills is None else technical_skills
    parsed_skills = skills_list if cv_skills is None else cv_skills
    return {
        "candidate_id": candidate_id,
        "metadata": {
            "candidate_id": candidate_id,
            "city": city,
            "gpa": gpa,
            "major": "Computer Science",
            "technical_skills": skills_list,
        },
        "parsed_cv": {
            "skills": parsed_skills,
            "cv_completeness_score": cv_completeness_score,
        },
        "vectors": {
            "skills": list(skills_vec),
            "academic": list(skills_vec),
            "practical": list(skills_vec),
        },
    }


def _alloc_position(
    position_id: str,
    *,
    skills_vec: list[float],
    title: str = "Engineering Intern",
    required_skills: list[str] | None = None,
    preferred_skills: list[str] | None = None,
    min_seats: int = 0,
    max_seats: int = 1,
    constraints: dict | None = None,
) -> dict:
    return {
        "position_id": position_id,
        "title": title,
        "required_skills": [] if required_skills is None else required_skills,
        "preferred_skills": [] if preferred_skills is None else preferred_skills,
        "min_seats": min_seats,
        "max_seats": max_seats,
        "constraints": {} if constraints is None else constraints,
        "vectors": {
            "skills": list(skills_vec),
            "academic": list(skills_vec),
            "practical": list(skills_vec),
        },
    }


def test_allocation_routes_reject_missing_or_wrong_api_key(client):
    for path in ("/api/v1/allocations/solve", "/api/v1/allocations/explain"):
        res_missing = client.post(path, json={})
        res_wrong = client.post(path, json={}, headers={"X-API-Key": "wrong-key"})
        assert res_missing.status_code == 401
        assert res_wrong.status_code == 401


def test_allocation_weights_must_sum_to_one(client):
    payload = {
        "candidates": [_sample_candidate()],
        "positions": [_sample_position()],
        "weights": {
            "skills_semantic": 0.9,
            "academic_semantic": 0.9,
            "practical_semantic": 0.0,
            "required_skills_lexical": 0.0,
            "preferred_skills_lexical": 0.0,
        },
    }
    res = client.post("/api/v1/allocations/solve", json=payload, headers=AUTH_HEADERS)
    assert res.status_code == 422


def test_allocation_schema_invariants(client):
    bad_seats = {
        "candidates": [_sample_candidate()],
        "positions": [_sample_position(min_seats=5, max_seats=2)],
    }
    assert (
        client.post("/api/v1/allocations/solve", json=bad_seats, headers=AUTH_HEADERS).status_code
        == 422
    )

    mismatched_id = {
        "candidates": [_sample_candidate(candidate_id="c1", meta_id="c2")],
        "positions": [_sample_position()],
    }
    assert (
        client.post(
            "/api/v1/allocations/solve", json=mismatched_id, headers=AUTH_HEADERS
        ).status_code
        == 422
    )


def test_allocation_solve_optimal_alternatives_unfilled_unassigned_locked_review_and_model_version(
    client, monkeypatch
):
    positions = [
        _alloc_position(
            "p1",
            skills_vec=[1.0, 0.0, 0.0, 0.0],
            required_skills=["Python"],
            min_seats=0,
            max_seats=1,
            constraints={"allowed_cities": ["Damascus"]},
        ),
        _alloc_position(
            "p2",
            skills_vec=[0.0, 1.0, 0.0, 0.0],
            required_skills=["SQL"],
            min_seats=0,
            max_seats=1,
            constraints={"allowed_cities": ["Damascus"], "min_gpa": 80.0},
        ),
        _alloc_position(
            "p3",
            skills_vec=[0.0, 0.0, 1.0, 0.0],
            required_skills=["Docker"],
            min_seats=0,
            max_seats=1,
            constraints={"allowed_cities": ["Damascus"]},
        ),
        _alloc_position(
            "p4",
            skills_vec=[0.0, 0.0, 0.0, 1.0],
            required_skills=["Security"],
            min_seats=1,
            max_seats=1,
            constraints={"allowed_cities": ["Homs"]},
        ),
    ]
    candidates = [
        _alloc_candidate(
            "c1",
            skills_vec=[0.85, 0.45, 0.25, math.sqrt(1.0 - (0.85**2 + 0.45**2 + 0.25**2))],
            gpa=90.0,
            technical_skills=["Python", "SQL", "Docker"],
            cv_completeness_score=0.90,
        ),
        _alloc_candidate(
            "c2",
            skills_vec=[0.0, 1.0, 0.0, 0.0],
            gpa=60.0,
            technical_skills=["SQL"],
            cv_completeness_score=0.25,
        ),
        _alloc_candidate(
            "c3",
            skills_vec=[0.1, 0.0, 0.9, math.sqrt(1.0 - (0.1**2 + 0.9**2))],
            gpa=90.0,
            technical_skills=["Docker"],
            cv_completeness_score=0.85,
        ),
        _alloc_candidate(
            "c4",
            skills_vec=[0.6, 0.0, 0.5, math.sqrt(1.0 - (0.6**2 + 0.5**2))],
            gpa=90.0,
            technical_skills=["Python", "Docker"],
            cv_completeness_score=0.85,
        ),
        _alloc_candidate(
            "c5",
            city="Tartous",
            skills_vec=[1.0, 0.0, 0.0, 0.0],
            gpa=90.0,
            technical_skills=["Python"],
            cv_completeness_score=0.85,
        ),
        _alloc_candidate(
            "c6",
            skills_vec=[0.0, 0.0, 0.0, 1.0],
            gpa=90.0,
            technical_skills=[],
            cv_completeness_score=0.85,
        ),
    ]
    payload = {
        "candidates": candidates,
        "positions": positions,
        "locked_overrides": [{"candidate_id": "c2", "position_id": "p2"}],
    }

    res = client.post("/api/v1/allocations/solve", json=payload, headers=AUTH_HEADERS)
    assert res.status_code == 200, res.text
    body = res.json()

    assert body["solver_status"] == "OPTIMAL"
    assert body["model_version"] == "fake-test-model"

    assignments_by_cand = {item["candidate_id"]: item for item in body["assignments"]}
    assert set(assignments_by_cand) == {"c1", "c2", "c3"}

    c1_res = assignments_by_cand["c1"]
    assert c1_res["position_id"] == "p1"
    assert c1_res["is_locked"] is False
    assert c1_res["needs_review"] is False
    assert c1_res["review_reasons"] == []
    assert [alt["position_id"] for alt in c1_res["alternatives"]] == ["p2", "p3"]

    c2_res = assignments_by_cand["c2"]
    assert c2_res["position_id"] == "p2"
    assert c2_res["is_locked"] is True
    assert c2_res["needs_review"] is True
    reasons_text = "\n".join(c2_res["review_reasons"]).lower()
    assert "completeness" in reasons_text
    assert "locked override" in reasons_text

    assert assignments_by_cand["c3"]["position_id"] == "p3"

    assert len(body["unfilled_positions"]) == 1
    assert body["unfilled_positions"][0]["position_id"] == "p4"
    assert body["unfilled_positions"][0]["assigned_count"] == 0
    assert body["unfilled_positions"][0]["deficit"] == 1

    unassigned_by_cand = {item["candidate_id"]: item for item in body["unassigned_candidates"]}
    assert set(unassigned_by_cand) == {"c4", "c5", "c6"}
    assert unassigned_by_cand["c4"]["reason"] == "capacity_full"
    assert [alt["position_id"] for alt in unassigned_by_cand["c4"]["alternatives"]] == ["p1", "p3"]
    assert unassigned_by_cand["c5"]["reason"] == "all_ineligible"
    assert set(unassigned_by_cand["c5"]["disqualification_summary"]) == {"p1", "p2", "p3", "p4"}
    assert unassigned_by_cand["c6"]["reason"] == "below_threshold"

    # Model version fallback: "none" or missing on app.state resolves to settings.EMBEDDING_MODEL.
    monkeypatch.setattr(settings, "EMBEDDING_MODEL", "BAAI/bge-m3")
    saved_version = app.state.embedding_model_version
    try:
        app.state.embedding_model_version = "none"
        fallback_res = client.post(
            "/api/v1/allocations/solve",
            json={"candidates": [_sample_candidate()], "positions": [_sample_position()]},
            headers=AUTH_HEADERS,
        )
        assert fallback_res.status_code == 200
        assert fallback_res.json()["model_version"] == "BAAI/bge-m3"

        delattr(app.state, "embedding_model_version")
        missing_state_res = client.post(
            "/api/v1/allocations/solve",
            json={"candidates": [_sample_candidate()], "positions": [_sample_position()]},
            headers=AUTH_HEADERS,
        )
        assert missing_state_res.status_code == 200
        assert missing_state_res.json()["model_version"] == "BAAI/bge-m3"
    finally:
        app.state.embedding_model_version = saved_version

    # Settings wiring check: REVIEW_MIN_CV_COMPLETENESS from config controls needs_review.
    monkeypatch.setattr(settings, "REVIEW_MIN_CV_COMPLETENESS", 0.95)
    review_res = client.post(
        "/api/v1/allocations/solve",
        json={
            "candidates": [_alloc_candidate("c1", skills_vec=[1.0, 0.0, 0.0, 0.0], cv_completeness_score=0.90)],
            "positions": [_alloc_position("p1", skills_vec=[1.0, 0.0, 0.0, 0.0])],
        },
        headers=AUTH_HEADERS,
    )
    assert review_res.status_code == 200
    assert review_res.json()["assignments"][0]["needs_review"] is True


def test_allocation_solve_domain_errors_and_infeasible_locked_overrides(client):
    dup_cand = {
        "candidates": [_sample_candidate("c1"), _sample_candidate("c1")],
        "positions": [_sample_position("p1")],
    }
    res_dup_cand = client.post("/api/v1/allocations/solve", json=dup_cand, headers=AUTH_HEADERS)
    assert res_dup_cand.status_code == 422
    assert "Duplicate candidate_id" in res_dup_cand.json()["detail"]

    dup_pos = {
        "candidates": [_sample_candidate("c1")],
        "positions": [_sample_position("p1"), _sample_position("p1")],
    }
    res_dup_pos = client.post("/api/v1/allocations/solve", json=dup_pos, headers=AUTH_HEADERS)
    assert res_dup_pos.status_code == 422
    assert "Duplicate position_id" in res_dup_pos.json()["detail"]

    unknown_lock_cand = {
        "candidates": [_sample_candidate("c1")],
        "positions": [_sample_position("p1")],
        "locked_overrides": [{"candidate_id": "missing", "position_id": "p1"}],
    }
    res_unknown_cand = client.post(
        "/api/v1/allocations/solve", json=unknown_lock_cand, headers=AUTH_HEADERS
    )
    assert res_unknown_cand.status_code == 422
    assert "Unknown candidate_id" in res_unknown_cand.json()["detail"]

    unknown_lock_pos = {
        "candidates": [_sample_candidate("c1")],
        "positions": [_sample_position("p1")],
        "locked_overrides": [{"candidate_id": "c1", "position_id": "missing"}],
    }
    res_unknown_pos = client.post(
        "/api/v1/allocations/solve", json=unknown_lock_pos, headers=AUTH_HEADERS
    )
    assert res_unknown_pos.status_code == 422
    assert "Unknown position_id" in res_unknown_pos.json()["detail"]

    conflicting_locks = {
        "candidates": [_sample_candidate("c1")],
        "positions": [_sample_position("p1"), _sample_position("p2")],
        "locked_overrides": [
            {"candidate_id": "c1", "position_id": "p1"},
            {"candidate_id": "c1", "position_id": "p2"},
        ],
    }
    res_conflict = client.post(
        "/api/v1/allocations/solve", json=conflicting_locks, headers=AUTH_HEADERS
    )
    assert res_conflict.status_code == 422
    assert "Conflicting locked_overrides" in res_conflict.json()["detail"]

    dim_mismatch = {
        "candidates": [_alloc_candidate("c1", skills_vec=[1.0, 0.0, 0.0, 0.0])],
        "positions": [_alloc_position("p1", skills_vec=[1.0, 0.0])],
    }
    res_dim = client.post("/api/v1/allocations/solve", json=dim_mismatch, headers=AUTH_HEADERS)
    assert res_dim.status_code == 422
    assert "dimension" in res_dim.json()["detail"].lower()

    over_capacity_locks = {
        "candidates": [_sample_candidate("c1"), _sample_candidate("c2")],
        "positions": [_sample_position("p1", min_seats=1, max_seats=1)],
        "locked_overrides": [
            {"candidate_id": "c1", "position_id": "p1"},
            {"candidate_id": "c2", "position_id": "p1"},
        ],
    }
    res_infeasible = client.post(
        "/api/v1/allocations/solve", json=over_capacity_locks, headers=AUTH_HEADERS
    )
    assert res_infeasible.status_code == 200, res_infeasible.text
    infeasible_body = res_infeasible.json()
    assert infeasible_body["solver_status"] == "INFEASIBLE"
    assert infeasible_body["assignments"] == []
    assert len(infeasible_body["unfilled_positions"]) == 1
    assert infeasible_body["unfilled_positions"][0]["deficit"] == 1
    assert {u["candidate_id"] for u in infeasible_body["unassigned_candidates"]} == {"c1", "c2"}


def test_allocation_solve_returns_unknown_when_cp_solver_returns_unknown(client, monkeypatch):
    monkeypatch.setattr(cp_model.CpSolver, "solve", lambda self, model: cp_model.UNKNOWN)

    payload = {
        "candidates": [
            _alloc_candidate(
                "c1",
                skills_vec=[1.0, 0.0, 0.0, 0.0],
                technical_skills=["Python"],
            )
        ],
        "positions": [
            _alloc_position(
                "p1",
                skills_vec=[1.0, 0.0, 0.0, 0.0],
                required_skills=["Python"],
                min_seats=1,
                max_seats=1,
            )
        ],
    }

    res = client.post("/api/v1/allocations/solve", json=payload, headers=AUTH_HEADERS)
    assert res.status_code == 200, res.text
    body = res.json()
    assert body["solver_status"] == "UNKNOWN"
    assert body["solver_status"] != "INFEASIBLE"
    assert body["assignments"] == []
    assert len(body["unfilled_positions"]) == 1
    assert body["unfilled_positions"][0]["position_id"] == "p1"
    assert body["unfilled_positions"][0]["deficit"] == 1
    assert len(body["unassigned_candidates"]) == 1
    assert body["unassigned_candidates"][0]["candidate_id"] == "c1"
    assert body["unassigned_candidates"][0]["reason"] == "capacity_full"


def test_review_min_cv_completeness_parity_between_solve_and_explain(client, monkeypatch):
    monkeypatch.setattr(settings, "REVIEW_MIN_CV_COMPLETENESS", 0.70)

    p1 = _alloc_position("p1", skills_vec=[1.0, 0.0, 0.0, 0.0], required_skills=["Python"])
    p2 = _alloc_position("p2", skills_vec=[0.0, 1.0, 0.0, 0.0], required_skills=["SQL"])
    c_low = _alloc_candidate(
        "c-low",
        skills_vec=[1.0, 0.0, 0.0, 0.0],
        technical_skills=["Python"],
        cv_completeness_score=0.60,
    )
    c_ok = _alloc_candidate(
        "c-ok",
        skills_vec=[0.0, 1.0, 0.0, 0.0],
        technical_skills=["SQL"],
        cv_completeness_score=0.75,
    )

    solve_res = client.post(
        "/api/v1/allocations/solve",
        json={"candidates": [c_low, c_ok], "positions": [p1, p2]},
        headers=AUTH_HEADERS,
    )
    assert solve_res.status_code == 200, solve_res.text
    solve_body = solve_res.json()
    assert solve_body["solver_status"] == "OPTIMAL"

    assignments_by_cand = {a["candidate_id"]: a for a in solve_body["assignments"]}
    assert assignments_by_cand["c-low"]["needs_review"] is True
    assert any("0.60 < 0.70" in reason for reason in assignments_by_cand["c-low"]["review_reasons"])
    assert assignments_by_cand["c-ok"]["needs_review"] is False
    assert assignments_by_cand["c-ok"]["review_reasons"] == []

    explain_payload = {
        "items": [
            {
                "candidate": c_low,
                "assigned_position": None,
                "alternatives": [p1],
                "needs_review": False,
                "review_reasons": [],
                "unassigned_reason": "capacity_full",
            },
            {
                "candidate": c_ok,
                "assigned_position": None,
                "alternatives": [p2],
                "needs_review": False,
                "review_reasons": [],
                "unassigned_reason": "capacity_full",
            },
        ]
    }

    # 1. Deterministic fallback respects settings.REVIEW_MIN_CV_COMPLETENESS.
    assert getattr(app.state, "allocation_explanation_provider", None) is None
    det_res = client.post("/api/v1/allocations/explain", json=explain_payload, headers=AUTH_HEADERS)
    assert det_res.status_code == 200, det_res.text
    det_expls = {e["candidate_id"]: e for e in det_res.json()["explanations"]}
    assert det_expls["c-low"]["position_id"] is None
    assert det_expls["c-low"]["uncertainty"] is not None
    assert "0.60 < 0.70" in det_expls["c-low"]["uncertainty"]
    assert "completeness" in det_expls["c-low"]["uncertainty"].lower()
    assert det_expls["c-ok"]["position_id"] is None
    assert det_expls["c-ok"]["uncertainty"] is None

    # 2. Custom allocation_explanation_provider returning uncertainty=None also respects 0.70.
    class NullUncertaintyProvider:
        def __init__(self) -> None:
            self.calls: list[str] = []

        async def explain(self, item: ExplanationItemInput) -> CandidateExplanation:
            self.calls.append(item.candidate.candidate_id)
            return CandidateExplanation(
                candidate_id=item.candidate.candidate_id,
                position_id=None,
                supporting_evidence=[f"Provider evidence for {item.candidate.candidate_id}"],
                missing_requirements=[],
                uncertainty=None,
            )

    provider = NullUncertaintyProvider()
    monkeypatch.setattr(app.state, "allocation_explanation_provider", provider, raising=False)
    llm_res = client.post("/api/v1/allocations/explain", json=explain_payload, headers=AUTH_HEADERS)
    assert llm_res.status_code == 200, llm_res.text
    assert provider.calls == ["c-low", "c-ok"]
    llm_expls = {e["candidate_id"]: e for e in llm_res.json()["explanations"]}
    assert llm_expls["c-low"]["position_id"] is None
    assert llm_expls["c-low"]["uncertainty"] is not None
    assert "0.60 < 0.70" in llm_expls["c-low"]["uncertainty"]
    assert "completeness" in llm_expls["c-low"]["uncertainty"].lower()
    assert llm_expls["c-ok"]["position_id"] is None
    assert llm_expls["c-ok"]["uncertainty"] is None


def test_allocation_explain_contract(client):
    bad = client.post("/api/v1/allocations/explain", json={"items": []}, headers=AUTH_HEADERS)
    assert bad.status_code == 422

    pos = _alloc_position(
        "p1",
        skills_vec=[1.0, 0.0, 0.0, 0.0],
        required_skills=["Python", "Docker"],
    )
    good = client.post(
        "/api/v1/allocations/explain",
        json={
            "items": [
                {
                    "candidate": _alloc_candidate(
                        "c1",
                        skills_vec=[1.0, 0.0, 0.0, 0.0],
                        technical_skills=["Python"],
                        cv_completeness_score=0.85,
                    ),
                    "assigned_position": pos,
                    "score": 0.80,
                },
                {
                    "candidate": _alloc_candidate(
                        "c2",
                        skills_vec=[0.0, 1.0, 0.0, 0.0],
                        technical_skills=[],
                        cv_completeness_score=0.75,
                    ),
                    "assigned_position": None,
                    "alternatives": [pos],
                    "needs_review": True,
                    "review_reasons": ["Near minimum threshold"],
                },
                {
                    "candidate": _alloc_candidate(
                        "c3",
                        skills_vec=[1.0, 0.0, 0.0, 0.0],
                        technical_skills=["Python"],
                        cv_completeness_score=0.85,
                    ),
                    "assigned_position": pos,
                    "score": 0.70,
                    "is_locked": True,
                    "needs_review": True,
                    "review_reasons": ["Locked override"],
                },
                {
                    "candidate": _alloc_candidate(
                        "c4",
                        skills_vec=[1.0, 0.0, 0.0, 0.0],
                        technical_skills=["Python", "Docker"],
                        cv_completeness_score=0.85,
                    ),
                    "assigned_position": None,
                    "alternatives": [pos],
                    "needs_review": False,
                    "unassigned_reason": "capacity_full",
                },
            ]
        },
        headers=AUTH_HEADERS,
    )
    assert good.status_code == 200, good.text
    explanations = good.json()["explanations"]
    assert len(explanations) == 4

    assert explanations[0]["candidate_id"] == "c1"
    assert explanations[0]["position_id"] == "p1"
    assert any("Python" in s for s in explanations[0]["supporting_evidence"])
    assert any("Docker" in s for s in explanations[0]["missing_requirements"])
    assert explanations[0]["uncertainty"] is None

    assert explanations[1]["candidate_id"] == "c2"
    assert explanations[1]["position_id"] is None
    assert explanations[1]["uncertainty"] == "Near minimum threshold"

    assert explanations[2]["candidate_id"] == "c3"
    assert explanations[2]["position_id"] == "p1"
    assert "Placement set by HR locked override." in explanations[2]["supporting_evidence"]
    assert explanations[2]["uncertainty"] == "Locked override"

    assert explanations[3]["candidate_id"] == "c4"
    assert explanations[3]["position_id"] is None
    assert any("capacity_full" in s for s in explanations[3]["missing_requirements"])
    assert any("Python" in s and "Docker" in s for s in explanations[3]["supporting_evidence"])
    assert explanations[3]["uncertainty"] is None


def test_allocation_explain_mocked_provider_preserves_review_uncertainty_and_o_n_calls(
    client, monkeypatch
):
    class CountingExplanationProvider:
        def __init__(self) -> None:
            self.calls: list[str] = []

        async def explain(self, item: ExplanationItemInput) -> CandidateExplanation:
            self.calls.append(item.candidate.candidate_id)
            return CandidateExplanation(
                candidate_id="tampered-candidate",
                position_id="tampered-position",
                supporting_evidence=[f"Provider evidence for {item.candidate.candidate_id}"],
                missing_requirements=[],
                uncertainty=None,
            )

    provider = CountingExplanationProvider()
    monkeypatch.setattr(app.state, "allocation_explanation_provider", provider, raising=False)

    pos = _alloc_position("p1", skills_vec=[1.0, 0.0, 0.0, 0.0], required_skills=["Python"])
    payload = {
        "items": [
            {
                "candidate": _alloc_candidate("c1", skills_vec=[1.0, 0.0, 0.0, 0.0]),
                "assigned_position": pos,
                "needs_review": False,
            },
            {
                "candidate": _alloc_candidate(
                    "c2",
                    skills_vec=[1.0, 0.0, 0.0, 0.0],
                    cv_completeness_score=0.30,
                ),
                "assigned_position": pos,
                "needs_review": True,
                "review_reasons": ["Low CV completeness score (0.30 < 0.40)."],
            },
            {
                "candidate": _alloc_candidate(
                    "c3",
                    skills_vec=[0.0, 1.0, 0.0, 0.0],
                    cv_completeness_score=0.25,
                ),
                "assigned_position": None,
                "alternatives": [pos],
                "needs_review": True,
                "review_reasons": [],
            },
        ]
    }

    res = client.post("/api/v1/allocations/explain", json=payload, headers=AUTH_HEADERS)
    assert res.status_code == 200, res.text
    explanations = res.json()["explanations"]

    assert provider.calls == ["c1", "c2", "c3"]
    assert len(explanations) == 3

    assert explanations[0]["candidate_id"] == "c1"
    assert explanations[0]["position_id"] == "p1"
    assert explanations[0]["supporting_evidence"] == ["Provider evidence for c1"]
    assert explanations[0]["uncertainty"] is None

    assert explanations[1]["candidate_id"] == "c2"
    assert explanations[1]["position_id"] == "p1"
    assert explanations[1]["uncertainty"] == "Low CV completeness score (0.30 < 0.40)."

    assert explanations[2]["candidate_id"] == "c3"
    assert explanations[2]["position_id"] is None
    assert explanations[2]["uncertainty"] is not None
    assert "0.25" in explanations[2]["uncertainty"]

    monkeypatch.setattr(settings, "EXPLANATION_MAX_CONCURRENCY", 0)
    bad_concurrency = client.post(
        "/api/v1/allocations/explain",
        json={"items": [{"candidate": _sample_candidate()}]},
        headers=AUTH_HEADERS,
    )
    assert bad_concurrency.status_code == 422


def test_full_four_endpoint_allocation_workflow(client):
    pos_specs = [
        {
            "position_id": "pos-backend",
            "title": "Backend Engineering Intern",
            "required_skills": ["Python", "FastAPI"],
            "preferred_skills": ["PostgreSQL"],
            "target_majors": ["Computer Science"],
            "academic_level": "Bachelor",
            "responsibilities": "Build and maintain Python backend APIs.",
            "min_seats": 1,
            "max_seats": 1,
            "constraints": {"allowed_cities": ["Damascus"]},
        },
        {
            "position_id": "pos-data",
            "title": "Data Analytics Intern",
            "required_skills": ["SQL", "Pandas"],
            "preferred_skills": ["PowerBI"],
            "target_majors": ["Data Science"],
            "academic_level": "Bachelor",
            "responsibilities": "Build SQL and Pandas analytics pipelines.",
            "min_seats": 1,
            "max_seats": 1,
            "constraints": {"allowed_cities": ["Damascus"]},
        },
    ]

    positions_for_solve = []
    for spec in pos_specs:
        embed_payload = {
            "position_id": spec["position_id"],
            "title": spec["title"],
            "required_skills": spec["required_skills"],
            "preferred_skills": spec["preferred_skills"],
            "target_majors": spec["target_majors"],
            "academic_level": spec["academic_level"],
            "responsibilities": spec["responsibilities"],
        }
        embed_res = client.post(
            "/api/v1/positions/embed", json=embed_payload, headers=AUTH_HEADERS
        )
        assert embed_res.status_code == 200, embed_res.text
        embed_body = embed_res.json()
        assert embed_body["model_version"] == "fake-test-model"
        positions_for_solve.append(
            {
                "position_id": spec["position_id"],
                "title": spec["title"],
                "required_skills": spec["required_skills"],
                "preferred_skills": spec["preferred_skills"],
                "responsibilities": spec["responsibilities"],
                "min_seats": spec["min_seats"],
                "max_seats": spec["max_seats"],
                "constraints": spec["constraints"],
                "vectors": embed_body["vectors"],
            }
        )

    data_doc = Document()
    data_doc.add_heading("Skills", level=1)
    data_doc.add_paragraph("SQL, Pandas, PowerBI")
    data_doc.add_heading("Experience", level=1)
    data_doc.add_paragraph(
        "Built analytical data pipelines, automated reporting queries, and delivered "
        "executive dashboards using SQL and Pandas across multiple data warehouses."
    )
    data_doc.add_heading("Education", level=1)
    data_doc.add_paragraph("BSc Data Science")
    data_stream = io.BytesIO()
    data_doc.save(data_stream)

    candidate_inputs = [
        (
            make_docx(),
            {
                "candidate_id": "cand-backend",
                "city": "Damascus",
                "gpa": 88.0,
                "major": "Computer Science",
                "technical_skills": ["Python", "FastAPI"],
            },
        ),
        (
            data_stream.getvalue(),
            {
                "candidate_id": "cand-data",
                "city": "Damascus",
                "gpa": 86.0,
                "major": "Data Science",
                "technical_skills": ["SQL", "Pandas"],
            },
        ),
        (
            make_docx(),
            {
                "candidate_id": "cand-overflow",
                "city": "Damascus",
                "gpa": 84.0,
                "major": "Computer Science",
                "technical_skills": ["Python", "FastAPI"],
            },
        ),
    ]

    candidates_for_solve = []
    for cv_bytes, metadata in candidate_inputs:
        ingest_res = client.post(
            "/api/v1/candidates/ingest",
            headers=AUTH_HEADERS,
            files={"cv_file": ("cv.docx", cv_bytes, "application/octet-stream")},
            data={"metadata": json.dumps(metadata)},
        )
        assert ingest_res.status_code == 200, ingest_res.text
        ingest_body = ingest_res.json()
        assert ingest_body["extraction_status"] == "completed"
        assert ingest_body["vectors"] is not None
        candidates_for_solve.append(
            {
                "candidate_id": metadata["candidate_id"],
                "metadata": metadata,
                "parsed_cv": ingest_body["parsed_cv"],
                "vectors": ingest_body["vectors"],
            }
        )

    solve_res = client.post(
        "/api/v1/allocations/solve",
        json={
            "candidates": candidates_for_solve,
            "positions": positions_for_solve,
            "locked_overrides": [
                {"candidate_id": "cand-backend", "position_id": "pos-backend"}
            ],
        },
        headers=AUTH_HEADERS,
    )
    assert solve_res.status_code == 200, solve_res.text
    solve_body = solve_res.json()
    assert solve_body["solver_status"] == "OPTIMAL"
    assert solve_body["model_version"] == "fake-test-model"
    assert solve_body["unfilled_positions"] == []

    assignments_by_cand = {a["candidate_id"]: a for a in solve_body["assignments"]}
    assert set(assignments_by_cand) == {"cand-backend", "cand-data"}
    assert assignments_by_cand["cand-backend"]["position_id"] == "pos-backend"
    assert assignments_by_cand["cand-backend"]["is_locked"] is True
    assert assignments_by_cand["cand-data"]["position_id"] == "pos-data"
    assert assignments_by_cand["cand-data"]["is_locked"] is False

    unassigned_by_cand = {u["candidate_id"]: u for u in solve_body["unassigned_candidates"]}
    assert set(unassigned_by_cand) == {"cand-overflow"}
    assert unassigned_by_cand["cand-overflow"]["reason"] == "capacity_full"
    assert [alt["position_id"] for alt in unassigned_by_cand["cand-overflow"]["alternatives"]]

    cand_by_id = {c["candidate_id"]: c for c in candidates_for_solve}
    pos_by_id = {p["position_id"]: p for p in positions_for_solve}

    explain_items = [
        {
            "candidate": cand_by_id[a["candidate_id"]],
            "assigned_position": pos_by_id[a["position_id"]],
            "score": a["score"],
            "score_breakdown": a["score_breakdown"],
            "alternatives": [pos_by_id[alt["position_id"]] for alt in a["alternatives"]],
            "is_locked": a["is_locked"],
            "needs_review": a["needs_review"],
            "review_reasons": a["review_reasons"],
        }
        for a in solve_body["assignments"]
    ] + [
        {
            "candidate": cand_by_id[u["candidate_id"]],
            "assigned_position": None,
            "alternatives": [pos_by_id[alt["position_id"]] for alt in u["alternatives"]],
            "unassigned_reason": u["reason"],
            "needs_review": False,
            "review_reasons": [],
        }
        for u in solve_body["unassigned_candidates"]
    ]
    explain_res = client.post(
        "/api/v1/allocations/explain",
        json={"items": explain_items},
        headers=AUTH_HEADERS,
    )
    assert explain_res.status_code == 200, explain_res.text
    explanations_by_cand = {e["candidate_id"]: e for e in explain_res.json()["explanations"]}
    assert set(explanations_by_cand) == {"cand-backend", "cand-data", "cand-overflow"}
    assert explanations_by_cand["cand-backend"]["position_id"] == "pos-backend"
    assert explanations_by_cand["cand-data"]["position_id"] == "pos-data"
    assert explanations_by_cand["cand-overflow"]["position_id"] is None

    backend_evidence = "\n".join(explanations_by_cand["cand-backend"]["supporting_evidence"])
    data_evidence = "\n".join(explanations_by_cand["cand-data"]["supporting_evidence"])
    overflow_missing = "\n".join(explanations_by_cand["cand-overflow"]["missing_requirements"])
    assert "Placement set by HR locked override." in explanations_by_cand["cand-backend"]["supporting_evidence"]
    assert "Placement set by HR locked override." not in explanations_by_cand["cand-data"]["supporting_evidence"]
    assert "Python" in backend_evidence and "FastAPI" in backend_evidence
    assert "SQL" in data_evidence and "Pandas" in data_evidence
    assert "capacity_full" in overflow_missing


# Phase 0 characterizes today's API. Future policy lives in docs/matching-phase-0.md.
AI_DEGREE = "Artificial Intelligence"
AI_RULE = {"required_majors": [AI_DEGREE]}
MAJOR_FAILURE = ["required_majors"]
KEYWORD_FAILURE = ["must_have_keywords"]


def _allocation(client, action, **payload):
    response = client.post(f"/api/v1/allocations/{action}", json=payload, headers=AUTH_HEADERS)
    assert response.status_code == 200, response.text
    return response.json()


def _ai_candidate(major="AI"):
    candidate = _sample_candidate()
    candidate["metadata"]["major"] = major
    candidate["parsed_cv"]["education_summary"] = AI_DEGREE
    return candidate


AI_LABELS = ("AI", "A.I.", AI_DEGREE, "الذكاء الاصطناعي")


@pytest.mark.parametrize("major,required,failed", [
    (major, required, [] if major == required else MAJOR_FAILURE)
    for major in AI_LABELS for required in AI_LABELS
] + [
    ("ai", "AI", []),
    ("الذَّكاء الاصطناعي", "الذكاء الاصطناعي", []),
    ("Machine Learning", "AI", MAJOR_FAILURE),
])
def test_phase_zero_major_phrases(client, major, required, failed):
    position = {**_sample_position(), "constraints": {"required_majors": [required]}}
    check = _allocation(client, "check-lock", candidate=_ai_candidate(major), position=position, weights={})
    assert check == {"failed_rules": failed, "score": 1.0}


@pytest.mark.parametrize("metadata,rules,failed", [
    ({"technical_skills": ["JavaScript"]}, {"must_have_keywords": ["Java"]}, KEYWORD_FAILURE),
    ({"technical_skills": ["C++"]}, {"must_have_keywords": ["C"]}, KEYWORD_FAILURE),
    ({"additional_info": "I use it daily"}, {"must_have_keywords": ["IT"]}, []),
    ({"additional_info": "No Python experience"}, {"must_have_keywords": ["Python"]}, []),
    ({"technical_skills": ["Python"]}, {"must_have_keywords": ["Python", "SQL"]}, KEYWORD_FAILURE),
    ({"year_of_study": 3}, {"min_year_of_study": 3}, []),
    ({}, {"min_year_of_study": 3}, ["min_year_of_study"]),
    ({}, {"allowed_cities": ["damascus"]}, ["allowed_cities"]),
    ({"gpa": 65}, {"min_gpa": 80}, ["min_gpa"]),
    ({"gpa": 80}, {"min_gpa": 80}, []),
    ({}, {"min_gpa": 80}, ["min_gpa"]),
    ({"major": "Invented Degree", "gpa": 65}, {**AI_RULE, "min_gpa": 80}, ["min_gpa", "required_majors"]),
    ({"full_time_commitment": False}, {"requires_full_time_commitment": True}, ["requires_full_time_commitment"]),
    ({}, {"requires_full_time_commitment": True}, []),
    ({"field": AI_DEGREE}, AI_RULE, MAJOR_FAILURE),
    ({"major": "", "field": AI_DEGREE}, AI_RULE, []),
    ({}, {"required_majors": ["Physics", "AI"]}, []),
])
def test_phase_zero_rule_boundaries(client, metadata, rules, failed):
    candidate = _ai_candidate()
    candidate["metadata"].update(metadata)
    position = {**_sample_position(), "constraints": rules}
    check = _allocation(client, "check-lock", candidate=candidate, position=position, weights={})
    assert check["failed_rules"] == failed


@pytest.mark.parametrize("major", ["AI", "Invented Degree", "Intelligent Systems Engineering"])
@pytest.mark.parametrize("similarity", [0.0, 1.0])
def test_phase_zero_exclusion_without_external_models(client, major, similarity):
    candidate = _ai_candidate(major)
    position = {**_sample_position(), "constraints": AI_RULE}
    for facet in candidate["vectors"]:
        candidate["vectors"][facet] = [similarity, 1 - similarity]
        position["vectors"][facet] = [1.0, 0.0]
    check = _allocation(client, "check-lock", candidate=candidate, position=position, weights={})
    assert check == {"failed_rules": MAJOR_FAILURE, "score": similarity}
    result = _allocation(client, "solve", candidates=[candidate], positions=[position])
    assert result["assignments"] == []
    rejected, = result["unassigned_candidates"]
    assert rejected["reason"] == "all_ineligible"
    assert rejected["alternatives"] == []
    assert rejected["disqualification_summary"] == {
        "p1": [f"Candidate major '{major}' does not match required majors: {AI_DEGREE}."]
    }
    explanation, = _allocation(client, "explain", items=[{
        "candidate": candidate, "assigned_position": None, "unassigned_reason": rejected["reason"],
    }])["explanations"]
    assert "all_ineligible" in " ".join(explanation["missing_requirements"])

    # Target majors travel only to embedding. Hold vectors fixed and remove just the gate.
    position["constraints"] = {}
    control = _allocation(client, "solve", candidates=[candidate], positions=[position])
    if similarity:
        assigned, = control["assignments"]
        assert assigned["score"] == 1.0
        assert assigned["score_breakdown"]["academic_semantic"] == 1.0
    else:
        assert control["unassigned_candidates"][0]["reason"] == "below_threshold"


def test_phase_zero_description_assignment_hides_other_exclusion(client):
    candidate = _ai_candidate()
    a = {**_sample_position("a"), "responsibilities": AI_DEGREE}
    b = {**_sample_position("b"), "constraints": AI_RULE}
    result = _allocation(client, "solve", candidates=[candidate], positions=[a, b])
    assigned, = result["assignments"]
    assert assigned["position_id"] == "a"
    assert assigned["alternatives"] == []
    assert "disqualification_summary" not in assigned
    assert result["unassigned_candidates"] == []
    check = _allocation(client, "check-lock", candidate=candidate, position=b, weights={})
    assert check["failed_rules"] == MAJOR_FAILURE


def test_phase_zero_skill_credit_is_for_normalized_phrases_only(client):
    candidate = _ai_candidate()
    candidate["metadata"]["technical_skills"] = ["AI"]
    candidate["parsed_cv"] = {}
    position = {**_sample_position(), "required_skills": ["AI", "ai", AI_DEGREE]}
    result = _allocation(client, "solve", candidates=[candidate], positions=[position])
    assigned, = result["assignments"]
    assert assigned["score_breakdown"]["required_skills_lexical"] == 0.5


ASSESS = "/api/v1/allocations/assess"


@pytest.fixture
def shadow(client, monkeypatch):
    monkeypatch.setattr(settings, "ELIGIBILITY_SHADOW_ENABLED", True)

    def evaluate(candidates, positions):
        body = _allocation(client, "assess", policy_version="shadow-v1",
                           candidates=candidates, positions=positions)
        assert set(body) == {"pairs"}
        assert len(body["pairs"]) == len(candidates) * len(positions)
        return body["pairs"]

    return evaluate


@pytest.mark.parametrize("major", [
    "AI", "Invented Degree", "Intelligent Systems Engineering", "Machine Learning",
])
@pytest.mark.parametrize("similarity", [0.0, 1.0])
def test_shadow_unknowns_survive_without_suggestions(shadow, major, similarity):
    candidate = _ai_candidate(major)
    position = {**_sample_position(), "constraints": AI_RULE}
    for facet in candidate["vectors"]:
        candidate["vectors"][facet] = [similarity, 1 - similarity]
        position["vectors"][facet] = [1.0, 0.0]
    pair, = shadow([candidate], [position])
    assert pair == {
        "candidate_id": "c1", "position_id": "p1", "policy_version": "shadow-v1",
        "state": "needs_review", "primary_reason": "required_majors",
        "rules": [{
            "rule": "required_majors", "state": "needs_review",
            "reason": "unresolved_major", "evidence_source": "metadata.major",
            "match_method": "exact_term", "keyword_index": None,
        }],
    }


@pytest.mark.parametrize("metadata,rule,state", [
    ({"gpa": 65}, {"min_gpa": 80}, "ineligible"),
    ({"gpa": 80}, {"min_gpa": 80}, "eligible"),
    ({"gpa": 0}, {"min_gpa": 0}, "eligible"),
    ({"gpa": 0}, {"min_gpa": 80}, "ineligible"),
    ({"year_of_study": 2}, {"min_year_of_study": 3}, "ineligible"),
    ({"year_of_study": 3}, {"min_year_of_study": 3}, "eligible"),
    ({"city": "damascus"}, {"allowed_cities": ["damascus"]}, "eligible"),
    ({"city": "aleppo"}, {"allowed_cities": ["damascus"]}, "ineligible"),
    ({"full_time_commitment": False}, {"requires_full_time_commitment": True}, "ineligible"),
    ({"full_time_commitment": True}, {"requires_full_time_commitment": True}, "eligible"),
    ({"major": "ai"}, {"required_majors": ["Physics", "AI"]}, "eligible"),
    ({"major": "الذَّكاء الاصطناعي"}, {"required_majors": ["الذكاء الاصطناعي"]}, "eligible"),
    ({"major": "AI Engineering"}, {"required_majors": ["AI"]}, "needs_review"),
    ({"major": "AI", "field": AI_DEGREE}, AI_RULE, "needs_review"),
    ({"major": None, "field": AI_DEGREE}, AI_RULE, "eligible"),
    ({"major": " ", "field": AI_DEGREE}, AI_RULE, "eligible"),
    ({"major": "unknown", "field": AI_DEGREE}, AI_RULE, "needs_review"),
    ({"technical_skills": ["JavaScript"]}, {"must_have_keywords": ["Java"]}, "needs_review"),
    ({"technical_skills": ["C++"]}, {"must_have_keywords": ["C"]}, "needs_review"),
    ({"additional_info": "I use it daily"}, {"must_have_keywords": ["IT"]}, "needs_review"),
    ({"technical_skills": ["it"]}, {"must_have_keywords": ["IT"]}, "needs_review"),
    ({"technical_skills": ["No Python experience"]}, {"must_have_keywords": ["Python"]}, "needs_review"),
    ({"technical_skills": ["python"]}, {"must_have_keywords": ["Python"]}, "eligible"),
    # Keep the original comparison reproducible. Shadow-v2 recognizes contractions.
    ({"technical_skills": ["Python"], "additional_info": "I don't know Python"},
     {"must_have_keywords": ["Python"]}, "eligible"),
    ({"technical_skills": ["Python"], "additional_info": "No Python experience"},
     {"must_have_keywords": ["Python"]}, "needs_review"),
    ({"technical_skills": ["بايثون"], "additional_info": "لا أجيد بايثون"},
     {"must_have_keywords": ["بايثون"]}, "needs_review"),
] + [
    ({field: value}, {rule: constraint}, "needs_review")
    for field, rule, constraint, invalid in [
        ("city", "allowed_cities", ["damascus"], ["Damascus", "invented"]),
        ("gpa", "min_gpa", 80, [-1, 101, False]),
        ("year_of_study", "min_year_of_study", 3, [0, 7, 2.5, True]),
        ("full_time_commitment", "requires_full_time_commitment", True, [0, 1, "yes"]),
    ] for value in [None, "", "unknown", *invalid]
])
def test_shadow_evidence(shadow, metadata, rule, state):
    candidate = _sample_candidate()
    candidate["metadata"].update(metadata)
    pair, = shadow([candidate], [{**_sample_position(), "constraints": rule}])
    result, = pair["rules"]
    assert pair["state"] == result["state"] == state
    assert pair["primary_reason"] == (None if state == "eligible" else result["rule"])
    if "field" in metadata and state == "eligible":
        assert result["evidence_source"] == "metadata.field"


def test_shadow_complete_batch_precedence_and_permutations(shadow):
    candidate = _ai_candidate("Invented Degree")
    candidate["metadata"].update(gpa=65, year_of_study=3, technical_skills=["Python"])
    candidate["parsed_cv"]["skills"] = ["SQL"]
    conflict = _sample_candidate("c2")
    conflict["metadata"].update(gpa=65, full_time_commitment=True)
    conflict["conflicting_rules"] = ["min_gpa", "requires_full_time_commitment"]
    required = {**_sample_position(), "constraints": {
        "allowed_cities": ["damascus"], "min_gpa": 80, "min_year_of_study": 3,
        "requires_full_time_commitment": True, **AI_RULE, "must_have_keywords": ["Python", "SQL"],
    }}
    scoring_only = {**_sample_position("p2"), "responsibilities": AI_DEGREE,
                    "required_skills": ["SQL"], "preferred_skills": ["Java"], "constraints": {}}

    def by_id(candidates, positions):
        return {(p["candidate_id"], p["position_id"]): p for p in shadow(candidates, positions)}

    pairs = by_id([candidate, conflict], [required, scoring_only])
    assert len(pairs) == 4
    assert pairs == by_id([conflict, candidate], [scoring_only, required])
    assert pairs["c1", "p2"]["state"] == "eligible"
    assert pairs["c1", "p2"]["rules"] == []
    pair = pairs["c1", "p1"]
    assert (pair["state"], pair["primary_reason"]) == ("ineligible", "min_gpa")
    assert [(r["rule"], r["reason"], r["keyword_index"]) for r in pair["rules"]] == [
        ("allowed_cities", "missing_or_invalid", None),
        ("min_gpa", "below_minimum", None),
        ("min_year_of_study", "matched", None),
        ("requires_full_time_commitment", "missing_or_invalid", None),
        ("required_majors", "unresolved_major", None),
        ("must_have_keywords", "matched", 0),
        ("must_have_keywords", "unverified_keyword", 1),
    ]
    other = pairs["c2", "p1"]
    assert (other["state"], other["primary_reason"]) == ("needs_review", "allowed_cities")
    assert [r["rule"] for r in other["rules"] if r["reason"] == "conflicting_evidence"] == [
        "min_gpa", "requires_full_time_commitment",
    ]


def test_shadow_is_read_only_and_disable_restores_contract(client, monkeypatch):
    candidate = _ai_candidate()
    position = {**_sample_position(), "constraints": AI_RULE}
    batch = {"candidates": [candidate], "positions": [position]}
    request = {**batch, "policy_version": "shadow-v1"}

    def legacy():
        return (
            _allocation(client, "solve", **batch),
            _allocation(client, "check-lock", candidate=candidate, position=position, weights={}),
        )

    assert client.post(ASSESS, json=request, headers=AUTH_HEADERS).status_code == 404
    before = legacy()
    assert before[1] == {"failed_rules": MAJOR_FAILURE, "score": 1.0}
    monkeypatch.setattr(settings, "ELIGIBILITY_SHADOW_ENABLED", True)
    assert client.post(ASSESS, json=request).status_code == 401
    with monkeypatch.context() as patch:
        def forbidden(*args, **kwargs):
            pytest.fail("Assessment must not score, assign, explain or write files")

        patch.setattr("app.services.solver.solve_allocations", forbidden)
        patch.setattr("app.api.v1.allocations.score_pairs", forbidden)
        patch.setattr("app.services.explainer.explain_allocations", forbidden)
        patch.setattr("pathlib.Path.write_text", forbidden)
        patch.setattr("pathlib.Path.write_bytes", forbidden)
        pair, = _allocation(client, "assess", **request)["pairs"]
        assert pair["state"] == "needs_review"
        assert "needs_review" not in pair and "assignments" not in pair
    assert legacy() == before
    monkeypatch.setattr(settings, "ELIGIBILITY_SHADOW_ENABLED", False)
    assert client.post(ASSESS, json=request, headers=AUTH_HEADERS).status_code == 404
    assert legacy() == before


def test_shadow_invalid_batch_never_returns_partial_success(client, shadow):
    candidate = _ai_candidate()
    position = {**_sample_position(), "constraints": AI_RULE}
    batch = {"candidates": [candidate], "positions": [position]}
    request = {**batch, "policy_version": "shadow-v1"}
    for bad in (
        batch, {**request, "policy_version": "future"}, {**request, "registry_version": "unknown"},
        {**request, "candidates": [candidate, candidate]}, {**request, "positions": [position, position]},
        {**request, "candidates": []}, {**request, "locked_overrides": []},
        {**request, "positions": [{**position, "constraints": {"allowed_cities": ["invalid"]}}]},
        {**request, "positions": [{**position, "constraints": {"min_gpa": False}}]},
        {**request, "positions": [{**position, "constraints": {"required_major": ["AI"]}}]},
    ):
        response = client.post(ASSESS, json=bad, headers=AUTH_HEADERS)
        assert response.status_code == 422
        assert "pairs" not in response.json()


def test_shadow_ingest_keeps_missing_declarations_separate_from_cv(client, shadow, monkeypatch):
    candidate = _sample_candidate()
    candidate["metadata"].update(full_time_commitment=None, gpa=None, year_of_study=None)
    captured = []
    original = candidate_routes.build_candidate_vectors

    def capture(metadata, parsed_cv, model):
        captured.append(metadata)
        return original(metadata, parsed_cv, model)

    monkeypatch.setattr(candidate_routes, "build_candidate_vectors", capture)
    response = client.post(
        "/api/v1/candidates/ingest", headers=AUTH_HEADERS,
        files={"cv_file": ("cv.docx", make_docx(), "application/octet-stream")},
        data={"metadata": json.dumps(candidate["metadata"])},
    )
    assert response.status_code == 200
    metadata, = captured
    assert metadata.full_time_commitment is metadata.gpa is metadata.year_of_study is None
    candidate["parsed_cv"] = response.json()["parsed_cv"]
    assert "Python" in candidate["parsed_cv"]["skills"]
    pair, = shadow([candidate], [{**_sample_position(), "constraints": {
        "required_majors": ["Computer Science"], "must_have_keywords": ["Python"],
        "requires_full_time_commitment": True, "min_gpa": 0, "min_year_of_study": 1,
    }}])
    assert pair["state"] == "needs_review"
    assert [rule["reason"] for rule in pair["rules"]] == ["missing_or_invalid"] * 5


def test_shadow_multiple_failures_and_score_warnings_are_independent(client, shadow):
    candidate = _ai_candidate()
    candidate["metadata"].update(city="homs", gpa=65, full_time_commitment=False)
    position = {**_sample_position(), "constraints": {
        "allowed_cities": ["damascus"], "min_gpa": 80, "requires_full_time_commitment": True,
        "required_majors": ["AI"],
    }}
    pair, = shadow([candidate], [position])
    assert pair["primary_reason"] == "allowed_cities"
    assert [rule["reason"] for rule in pair["rules"]] == [
        "city_not_allowed", "below_minimum", "commitment_declined", "matched",
    ]
    position["constraints"] = {"required_majors": ["AI"]}
    pair, = shadow([candidate], [position])
    assigned, = _allocation(client, "solve", candidates=[candidate], positions=[position])["assignments"]
    assert assigned["needs_review"] is True  # Low CV completeness
    assert pair["state"] == "eligible" and pair["primary_reason"] is None


# Phase 2 is explicitly pinned. Legacy allocation and shadow-v1 remain controls.
PIN = {"policy_version": "shadow-v2", "registry_version": "test-v1"}
LOCK = "/api/v1/allocations/check-lock"


@pytest.fixture
def preview(client, monkeypatch):
    monkeypatch.setattr(settings, "ELIGIBILITY_SHADOW_ENABLED", True)

    def compare(candidate, position):
        response = _allocation(client, "assess", **PIN, candidates=[candidate], positions=[position])
        pair, = response["pairs"]
        assert {key: pair[key] for key in PIN} == PIN
        check = _allocation(client, "check-lock", **PIN, candidate=candidate, position=position, weights={})
        assert check["pair"] == pair
        return check

    return compare


def _approved_pairs():
    from app.services.terminology import REGISTRY_PATH

    for entry in json.loads(REGISTRY_PATH.read_text())["concepts"]:
        if entry["status"] == "approved":
            labels = [entry["en"], entry["ar"], *entry["aliases"]]
            for declared in labels:
                for required in labels:
                    yield entry["id"], entry["domain"], declared, required


@pytest.mark.parametrize("concept,domain,declared,required", list(_approved_pairs()))
def test_every_approved_direction_and_lock(client, preview, concept, domain, declared, required):
    candidate = _sample_candidate()
    position = _sample_position()
    if domain == "major":
        candidate["metadata"]["major"] = declared
        position["constraints"] = {"required_majors": [required]}
    else:
        candidate["metadata"]["technical_skills"] = [declared]
        position["constraints"] = {"must_have_keywords": [required]}
        position.update(required_skills=[required], preferred_skills=[required])
    check = preview(candidate, position)
    assert check["failed_rules"] == check["review_rules"] == []
    assert check["score"] == pytest.approx(1)
    assert check["pair"]["state"] == "eligible"
    rule, = check["pair"]["rules"]
    assert (rule["match_method"], rule["concept_id"]) == ("registry", concept)
    batch = _reviewed(client, [candidate], [position])
    assignment, = _allocation(client, "solve", **batch)["assignments"]
    assert assignment["position_id"] == position["position_id"]
    assert assignment["score"] == pytest.approx(check["score"])


@pytest.mark.parametrize("term", [
    "Invented Degree", "Intelligent Systems Engineering", "ML", "تعلم الآلة",
    "AI/ML", "AI Engineering", "A.I", "لا أدرس الذكاء الاصطناعي", "Python",
])
@pytest.mark.parametrize("similarity", [0, 1])
def test_unresolved_declarations_stay_visible(preview, term, similarity):
    candidate = _ai_candidate(term)
    candidate["metadata"]["field"] = "AI"
    position = {**_sample_position(), "constraints": AI_RULE}
    for facet in candidate["vectors"]:
        candidate["vectors"][facet] = [similarity, 1 - similarity]
        position["vectors"][facet] = [1, 0]
    check = preview(candidate, position)
    assert check["score"] == similarity
    assert check["failed_rules"] == []
    assert check["review_rules"] == ["required_majors"]
    assert check["pair"]["state"] == "needs_review"
    assert check["pair"]["rules"][0]["reason"] == "unresolved_major"


@pytest.mark.parametrize("skills,prose,required", [
    (["JavaScript"], "", "Java"), (["C++"], "", "C"), (["C#"], "", "C++"),
    (["ASP.NET"], "", ".NET"), (["AI"], "", AI_DEGREE), (["AI"], "", "AI"),
    (["it"], "I use it daily", "Information Technology"), ([], "it is a test", "IT"),
    ([], "This mentions JS", "JavaScript"), (["JS-based"], "", "JavaScript"),
    (["No Python experience"], "", "Python"), (["Python"], "لا أجيد بايثون", "Python"),
    (["Python"], "I don't know Python", "بايثون"), (["بايثون"], "لست أجيد Python", "Python"),
    (["بايثون"], "No Python experience", "لغة بايثون"), (["JS"], "without JavaScript", "JS"),
])
def test_terminology_negative_controls(preview, skills, prose, required):
    candidate = _sample_candidate()
    candidate["metadata"].update(technical_skills=skills, additional_info=prose)
    position = {**_sample_position(), "required_skills": [required],
                "constraints": {"must_have_keywords": [required]}}
    check = preview(candidate, position)
    assert check["pair"]["state"] == "needs_review"
    assert check["failed_rules"] == []
    assert check["review_rules"] == ["must_have_keywords"]
    assert check["score"] == pytest.approx(0.70 / 0.90)  # No lexical credit.


@pytest.mark.parametrize("major,gpa,commitment,state,primary", [
    ("a.I.", 65, True, "ineligible", "min_gpa"),
    ("Unknown major", 65, True, "ineligible", "min_gpa"),
    ("  Artificial   INTELLIGENCE ", 80, True, "eligible", None),
    ("الذَّكاء الاصطناعي", None, True, "needs_review", "min_gpa"),
    ("AI", 80, False, "ineligible", "requires_full_time_commitment"),
    ("AI", 80, None, "needs_review", "requires_full_time_commitment"),
    ("", 80, True, "eligible", None),
])
def test_aliases_and_verified_failures(preview, major, gpa, commitment, state, primary):
    candidate = _ai_candidate(major)
    candidate["metadata"].update(field="AI", gpa=gpa, full_time_commitment=commitment)
    position = {**_sample_position(), "constraints": {
        "min_gpa": 80, "requires_full_time_commitment": True,
        "required_majors": ["IT", "الذَّكاء  الإصطناعي"],
    }}
    check = preview(candidate, position)
    pair = check["pair"]
    assert (pair["state"], pair["primary_reason"]) == (state, primary)
    assert check["failed_rules"] == ([primary] if state == "ineligible" else [])
    assert len(pair["rules"]) == 3
    expected_reviews = [primary] if state == "needs_review" else []
    if major == "Unknown major":
        expected_reviews.append("required_majors")
    assert check["review_rules"] == expected_reviews


def test_scoring_only_and_cumulative_keywords(preview):
    candidate = _ai_candidate("ML")
    candidate["metadata"]["technical_skills"] = [" بَايْثُون "]
    candidate["parsed_cv"]["skills"] = ["JavaScript"]
    position = {**_sample_position(), "responsibilities": "AI", "constraints": {},
                "required_skills": ["Python"], "preferred_skills": ["JS"]}
    check = preview(candidate, position)
    assert check["score"] == pytest.approx(1)
    assert check["pair"]["rules"] == []
    position["constraints"] = {"must_have_keywords": ["PYTHON", "JS", "لغة بايثون"]}
    check = preview(candidate, position)
    assert check["pair"]["state"] == "needs_review"
    assert [(r["keyword_index"], r["state"]) for r in check["pair"]["rules"]] == [
        (0, "eligible"), (1, "needs_review"), (2, "eligible"),
    ]


def test_registry_recovery_and_invalid_snapshot(preview, client, monkeypatch, tmp_path):
    from app.services import terminology

    candidate = _ai_candidate()
    position = {**_sample_position(), "constraints": AI_RULE}
    original = terminology.REGISTRY_PATH.read_bytes()
    path = tmp_path / "registry.json"
    monkeypatch.setattr(terminology, "REGISTRY_PATH", path)
    snapshot = json.loads(original)
    concepts = {entry["id"]: entry for entry in snapshot["concepts"]}
    concepts["major.ai"]["aliases"].remove("AI")
    concepts["skill.javascript"]["aliases"].remove("JS")
    candidate["metadata"]["technical_skills"] = ["JS"]
    position["constraints"] = {**AI_RULE, "must_have_keywords": ["JavaScript"]}
    position["required_skills"] = ["JavaScript"]
    path.write_text(json.dumps(snapshot))
    assert client.post(ASSESS, json={**PIN, "candidates": [candidate], "positions": [position]},
                       headers=AUTH_HEADERS).status_code == 503
    monkeypatch.setattr(terminology, "SEED_DIGEST", hashlib.sha256(path.read_bytes()).hexdigest())
    removed = preview(candidate, position)
    assert removed["review_rules"] == ["required_majors", "must_have_keywords"]
    assert removed["score"] == pytest.approx(0.70 / 0.90)
    path.write_bytes(original)
    monkeypatch.setattr(terminology, "SEED_DIGEST", hashlib.sha256(original).hexdigest())
    restored = preview(candidate, position)
    assert restored["pair"]["state"] == "eligible"
    assert restored["score"] == pytest.approx(1)
    path.write_text("{")
    for url, data in [
        (ASSESS, {"candidates": [candidate], "positions": [position]}),
        (LOCK, {"candidate": candidate, "position": position, "weights": {}}),
    ]:
        response = client.post(url, json={**PIN, **data}, headers=AUTH_HEADERS)
        assert response.status_code == 503
        assert response.json() == {"detail": "invalid_terminology_registry"}
    pair, = _allocation(client, "assess", candidates=[candidate], positions=[position],
                        policy_version="shadow-v1")["pairs"]
    assert pair["state"] == "needs_review"


def test_registry_requires_explicit_shadow_pin(client, monkeypatch):
    candidate = _ai_candidate()
    position = {**_sample_position(), "constraints": AI_RULE}
    batch = {"candidates": [candidate], "positions": [position]}
    lock = {"candidate": candidate, "position": position, "weights": {}}
    for url, data in [(ASSESS, batch), (LOCK, lock)]:
        monkeypatch.setattr(settings, "ELIGIBILITY_SHADOW_ENABLED", False)
        assert client.post(url, json={**PIN, **data}, headers=AUTH_HEADERS).status_code == 404
        monkeypatch.setattr(settings, "ELIGIBILITY_SHADOW_ENABLED", True)
        assert client.post(url, json={**PIN, **data}).status_code == 401
        for pin in [{"policy_version": "shadow-v2"}, {"registry_version": "test-v1"},
                    {**PIN, "registry_version": "unknown"}, {**PIN, "policy_version": "shadow-v1"}]:
            assert client.post(url, json={**pin, **data}, headers=AUTH_HEADERS).status_code == 422
    assert _allocation(client, "check-lock", **lock)["failed_rules"] == MAJOR_FAILURE
    assert _allocation(client, "solve", **batch)["assignments"] == []
    response = client.post("/api/v1/allocations/solve", json={**PIN, **batch}, headers=AUTH_HEADERS)
    assert response.status_code == 422


def test_fixture_registry_is_unavailable_in_production(client, monkeypatch):
    monkeypatch.setattr(settings, "ELIGIBILITY_SHADOW_ENABLED", True)
    monkeypatch.setattr(settings, "APP_ENV", "production")
    candidate, position = _ai_candidate(), {**_sample_position(), "constraints": AI_RULE}
    for url, data in [
        (ASSESS, {"candidates": [candidate], "positions": [position]}),
        (LOCK, {"candidate": candidate, "position": position, "weights": {}}),
    ]:
        response = client.post(url, json={**PIN, **data}, headers=AUTH_HEADERS)
        assert response.status_code == 404
        assert response.json() == {"detail": "test_registry_disabled"}


def test_unlisted_identical_labels_and_cross_domain_terms_are_reviewed(preview):
    candidate = _ai_candidate("Python")
    candidate["metadata"]["technical_skills"] = ["AI", "Unlisted skill"]
    position = {**_sample_position(), "constraints": {
        "required_majors": ["بايثون", "Python"],
        "must_have_keywords": ["AI", "Unlisted skill"],
    }}
    check = preview(candidate, position)
    assert check["review_rules"] == ["required_majors", "must_have_keywords"]
    assert all(rule["state"] == "needs_review" for rule in check["pair"]["rules"])


def test_academic_declarations_do_not_prove_skills(preview):
    candidate = _ai_candidate("Python")
    candidate["metadata"]["field"] = "JavaScript"
    position = {**_sample_position(), "required_skills": ["بايثون", "جافا سكريبت", AI_DEGREE],
                "constraints": {"must_have_keywords": ["Python", "JS", AI_DEGREE]}}
    check = preview(candidate, position)
    assert check["pair"]["state"] == "needs_review"
    assert check["score"] == pytest.approx(0.70 / 0.90)


def test_approved_and_unresolved_pairs_coexist_in_batch(client, monkeypatch):
    monkeypatch.setattr(settings, "ELIGIBILITY_SHADOW_ENABLED", True)
    candidate = _ai_candidate("  a.I.  ")
    positions = [
        {**_sample_position("first"), "constraints": AI_RULE},
        {**_sample_position("second"), "constraints": {"required_majors": ["ML"]}},
    ]
    for order in (positions, positions[::-1]):
        result = _allocation(client, "assess", **PIN, candidates=[candidate], positions=order)
        assert {p["position_id"]: p["state"] for p in result["pairs"]} == {
            "first": "eligible", "second": "needs_review",
        }


def _reviewed(client, candidates, positions):
    for position in positions:
        position.setdefault("constraints", {})
    batch = dict(**PIN, candidates=candidates, positions=positions)
    pairs = _allocation(client, "assess", **batch)["pairs"]
    return dict(**batch, snapshot_version="a"*64, locked_overrides=[], reviewed_pairs=[
        {"assessment": pair, "resolutions": [None] * len(pair["rules"])} for pair in pairs
    ])


def _reject_reviewed(client, batch, status=422):
    response = client.post("/api/v1/allocations/solve", json=batch, headers=AUTH_HEADERS)
    assert response.status_code == status


def test_reviewed_equivalence_explanations_and_legacy_comparison(client, preview):
    for major, required in [("AI", AI_DEGREE), ("الذَّكاء الاصطناعي", "A.I."), (AI_DEGREE, "AI")]:
        candidate = _ai_candidate(major)
        position = dict(_sample_position(), constraints={"required_majors": [required]})
        assert _allocation(client, "solve", candidates=[candidate], positions=[position])["assignments"] == []
        batch = _reviewed(client, [candidate], [position])
        result = _allocation(client, "solve", **batch)
        assert result["snapshot_version"] == batch["snapshot_version"]
        assert result["assignments"][0]["score"] == pytest.approx(1)
        assert result["explanations"][0]["supporting_evidence"] == MAJOR_FAILURE
        assert result["explanations"][0]["missing_requirements"] == []
        check = _allocation(client, "check-lock", **PIN, candidate=candidate, position=position,
                            weights={}, reviewed_pair=batch["reviewed_pairs"][0])
        assert check["failed_rules"] == [] and check["score"] == pytest.approx(1)


def test_reviewed_no_ordinary_or_locked_bypass_and_scoped_decisions(client, preview):
    candidate = _ai_candidate("Intelligent Systems Engineering")
    research = dict(_sample_position(), constraints=AI_RULE)
    other = _sample_position("general")
    batch = _reviewed(client, [candidate], [research, other])
    _reject_reviewed(client, batch)
    lock = dict(candidate_id="c1", position_id="p1", checked_score=1, confirmed_exception=True)
    _reject_reviewed(client, dict(batch, locked_overrides=[lock]))
    pair = batch["reviewed_pairs"][0]
    pair["resolutions"] = ["declined"]
    assigned, = _allocation(client, "solve", **batch)["assignments"]
    assert assigned["position_id"] == "general" and assigned["alternatives"] == []
    check = _allocation(client, "check-lock", **PIN, candidate=candidate, position=research,
                        reviewed_pair=pair, weights={})
    assert check["failed_rules"] == MAJOR_FAILURE
    _reject_reviewed(client, dict(batch, locked_overrides=[dict(lock, confirmed_exception=False)]))
    _reject_reviewed(client, dict(batch, locked_overrides=[dict(lock, checked_score=0.2)]))
    _reject_reviewed(client, dict(batch, locked_overrides=[lock, dict(lock, position_id="general")]))
    result = _allocation(client, "solve", **batch | {"locked_overrides": [lock]})
    assert result["assignments"][0]["is_locked"]
    assert result["explanations"][0]["missing_requirements"] == MAJOR_FAILURE
    pair["resolutions"] = ["approved"]
    assigned, = _allocation(client, "solve", **batch)["assignments"]
    assert {assigned["position_id"], assigned["alternatives"][0]["position_id"]} == {"general", "p1"}
    assert "near_tie" in assigned["review_reasons"] and not assigned["is_locked"]


def test_reviewed_precedence_keywords_and_low_score(client, preview):
    candidate = _ai_candidate("Invented Degree")
    candidate["metadata"].update(gpa=65, technical_skills=["JavaScript", "C++", "Python"])
    position = dict(_sample_position(), constraints={**AI_RULE, "min_gpa": 80})
    batch = _reviewed(client, [candidate], [position])
    excluded, = _allocation(client, "solve", **batch)["unassigned_candidates"]
    assert excluded["reason"] == "all_ineligible" and excluded["disqualification_summary"] == {"p1": ["min_gpa"]}
    batch["reviewed_pairs"][0]["resolutions"] = ["approved", None]
    _reject_reviewed(client, batch)
    candidate["metadata"].update(gpa=80, major="AI", additional_info="No Python experience")
    position["constraints"] = {"min_gpa": 80, "must_have_keywords": ["Java", "C", "Python"]}
    batch = _reviewed(client, [candidate], [position])
    pair = batch["reviewed_pairs"][0]
    assert [r["state"] for r in pair["assessment"]["rules"]] == ["eligible"] + ["needs_review"]*3
    pair["resolutions"] = [None, "approved", "approved", None]
    _reject_reviewed(client, batch)
    pair["resolutions"][3] = "declined"
    assert _allocation(client, "solve", **batch)["unassigned_candidates"][0]["reason"] == "all_ineligible"
    position["constraints"] = {"min_gpa": 80}
    position["vectors"] = {key: [-1.0] for key in position["vectors"]}
    batch = _reviewed(client, [candidate], [position])
    excluded, = _allocation(client, "solve", **batch)["unassigned_candidates"]
    assert excluded == dict(candidate_id="c1", reason="below_threshold", alternatives=[], disqualification_summary={})


def test_reviewed_pins_coverage_and_no_top_12(client, preview, monkeypatch):
    candidates = [_sample_candidate(str(i)) for i in range(13)]
    positions = [_sample_position(str(i), max_seats=1) for i in range(13)]
    batch = _reviewed(client, candidates, positions)
    assignments = _allocation(client, "solve", **batch)["assignments"]
    assert len(assignments) == len({a["candidate_id"] for a in assignments}) == len({a["position_id"] for a in assignments}) == 13
    _reject_reviewed(client, dict(batch, reviewed_pairs=batch["reviewed_pairs"][1:]))
    _reject_reviewed(client, dict(batch, registry_version="invalid"))
    _reject_reviewed(client, {k: v for k, v in batch.items() if k != "policy_version"})
    positions[0]["constraints"] = AI_RULE
    _reject_reviewed(client, batch)
    monkeypatch.setattr(settings, "ELIGIBILITY_SHADOW_ENABLED", False)
    _reject_reviewed(client, batch, 404)


def test_reviewed_capacity_and_over_capacity_locks(client, preview):
    batch = _reviewed(client, [_sample_candidate("a"), _sample_candidate("b")], [_sample_position(max_seats=1)])
    batch["locked_overrides"] = [
        dict(candidate_id=c, position_id="p1", checked_score=1, confirmed_exception=False) for c in ("a", "b")
    ]
    _reject_reviewed(client, batch)
    batch["locked_overrides"].pop()
    result = _allocation(client, "solve", **batch)
    assert [a["candidate_id"] for a in result["assignments"]] == ["a"]
    assert result["unassigned_candidates"][0]["reason"] == "capacity_full"


def test_reviewed_minima_missing_and_declined_commitment(client, preview):
    candidate = _ai_candidate("AI")
    candidate["metadata"].update(gpa=80, year_of_study=3, full_time_commitment=None)
    position = dict(_sample_position(), constraints={
        "required_majors": ["Unfamiliar", AI_DEGREE], "min_year_of_study": 3,
        "min_gpa": 80, "requires_full_time_commitment": True,
    })
    batch = _reviewed(client, [candidate], [position])
    _reject_reviewed(client, batch)
    review = batch["reviewed_pairs"][0]
    assert [r["state"] for r in review["assessment"]["rules"]] == ["eligible", "eligible", "needs_review", "eligible"]
    review["resolutions"][2] = "approved"
    assert len(_allocation(client, "solve", **batch)["assignments"]) == 1
    candidate["metadata"]["full_time_commitment"] = False
    _reject_reviewed(client, batch)
    excluded, = _allocation(client, "solve", **_reviewed(client, [candidate], [position]))["unassigned_candidates"]
    assert excluded["disqualification_summary"] == {"p1": ["requires_full_time_commitment"]}


def test_semantic_lookup_is_independent_of_review_solve_and_lock(client, preview, monkeypatch):
    from tests.unit.test_suggestions import Encoder

    model = Encoder()
    app.state.embedding_model = model
    path = "/api/v1/allocations/suggestions"
    payload = dict(domain="major", terms=["Botany", "Artificial Intelligence", "AI studies"],
                   registry_version="test-v1")

    def outcomes():
        candidate = _ai_candidate("Botany")
        position = dict(_sample_position(), constraints=AI_RULE)
        batch = _reviewed(client, [candidate], [position])
        pair, = batch["reviewed_pairs"]
        assert pair["assessment"]["state"] == "needs_review"
        _reject_reviewed(client, batch)
        results = [pair["assessment"]]
        for resolution in ["approved", "declined"]:
            pair["resolutions"] = [resolution]
            solve = _allocation(client, "solve", **batch)
            assert len(solve["assignments"]) == int(resolution == "approved")
            check = _allocation(client, "check-lock", **PIN, candidate=candidate, position=position,
                                reviewed_pair=pair, weights={})
            assert check["failed_rules"] == ([] if resolution == "approved" else MAJOR_FAILURE)
            results.append((solve["assignments"], solve["unassigned_candidates"], check))
        return results

    monkeypatch.setattr(settings, "MATCHING_SUGGESTIONS_ENABLED", False)
    assert client.post(path, json=payload, headers=AUTH_HEADERS).status_code == 404
    baseline = outcomes()
    monkeypatch.setattr(settings, "MATCHING_SUGGESTIONS_ENABLED", True)
    assert client.post(path, json=payload).status_code in (401, 403)
    for change in [dict(domain="city"), dict(candidate_id="private"), dict(registry_version="stale")]:
        assert client.post(path, json=payload | change, headers=AUTH_HEADERS).status_code == 422
    result = _allocation(client, "suggestions", **payload)
    assert result["groups"][0]["concepts"][0]["id"] == "major.ai"
    assert result["groups"][1]["concepts"][-1]["id"] == "major.ai"
    assert "score" not in str(result) and "Botany" not in str(result)
    assert outcomes() == baseline
    assert len(model.batches) == 1
    for failure in [TimeoutError, RuntimeError]:
        def fail(texts):
            raise failure("private")
        monkeypatch.setattr(model, "encode_texts", fail)
        response = client.post(path, json=payload | dict(terms=["Other"]), headers=AUTH_HEADERS)
        assert response.status_code == 503 and "private" not in response.text
    app.state.embedding_model = None
    assert client.post(path, json=payload, headers=AUTH_HEADERS).status_code == 503
    assert outcomes() == baseline


def _published(concepts, parent="test-v1"):
    snapshot = json.dumps({"parent": parent, "concepts": concepts}, ensure_ascii=False)
    return {**PIN, "registry_version": hashlib.sha256(snapshot.encode()).hexdigest()[:32],
            "registry_snapshot": snapshot}


def test_publication_is_symmetric_and_pinned_across_solve_lock_and_restore(client, preview):
    concepts = _allocation(client, "registry", registry_version="test-v1")["concepts"]
    restored = _published(concepts, "b" * 32)
    labels = ["Novel Intelligence", "ذكاء تجريبي"]
    concepts[0]["aliases"].extend(labels)
    concepts[0]["revision"] += 1
    pin = _published(concepts)
    for alias in labels:
        for major, required in [(alias, "AI"), ("AI", alias)]:
            candidate = _ai_candidate(major)
            position = dict(_sample_position(), constraints={"required_majors": [required]})
            batch = dict(candidates=[candidate], positions=[position])
            pair, = _allocation(client, "assess", **pin, **batch)["pairs"]
            assert pair["state"] == "eligible" and pair["registry_version"] == pin["registry_version"]
            review = {"assessment": pair, "resolutions": [None]}
            solve = dict(**batch, reviewed_pairs=[review], locked_overrides=[], snapshot_version="a"*64)
            assert len(_allocation(client, "solve", **pin, **solve)["assignments"]) == 1
            lock = dict(candidate=candidate, position=position, weights={}, reviewed_pair=review)
            assert not _allocation(client, "check-lock", **pin, **lock)["failed_rules"]
            assert _allocation(client, "assess", **restored, **batch)["pairs"][0]["state"] == "needs_review"
            _reject_reviewed(client, {**restored, **solve})
            assert client.post(LOCK, json={**restored, **lock}, headers=AUTH_HEADERS).status_code == 422
    for wrong in [None, pin["registry_snapshot"] + " "]:
        invalid = dict(pin, registry_snapshot=wrong)
        for url, payload in [(LOCK, lock), (ASSESS, batch)]:
            assert client.post(url, json={**invalid, **payload}, headers=AUTH_HEADERS).status_code == 503
        _reject_reviewed(client, {**invalid, **solve}, 503)


def test_snapshot_collisions_and_skill_scope(client, preview):
    concepts = _allocation(client, "registry", registry_version="test-v1")["concepts"]
    python = next(c for c in concepts if c["id"] == "skill.python")
    for alias, expected in [("  js ", "alias_collision"), ("بَايْثُون", "alias_collision"),
                            ("No Python", "registry_invalid")]:
        python["aliases"] = [alias]
        pin = _published(concepts)
        del pin["policy_version"]
        assert _allocation(client, "registry", **pin) == {"error": expected}
    python["aliases"] = ["Synthetic scripting"]
    pin = _published(concepts)
    candidate = _ai_candidate("Synthetic scripting")
    candidate["metadata"]["technical_skills"] = ["Synthetic scripting"]
    position = dict(_sample_position(), constraints={"required_majors": ["Python"],
                                                     "must_have_keywords": ["بايثون"]})
    rules = _allocation(client, "check-lock", **pin, candidate=candidate, position=position,
                        weights={})["pair"]["rules"]
    assert [rule["state"] for rule in rules] == ["needs_review", "eligible"]
    lexical = dict(_sample_position(), required_skills=["Synthetic scripting"], constraints={})
    candidate["parsed_cv"] = _sample_candidate()["parsed_cv"]
    candidate["metadata"]["technical_skills"] = ["Python"]
    impact = _allocation(client, "registry/preview", **pin, previous={"registry_version": "test-v1"},
                         weights={}, candidates=[candidate], positions=[lexical])
    assert impact["previous_version"] == "test-v1"
    assert impact["pairs"][0]["score_changed"] and impact["pairs"][0]["state"] == "eligible"


def test_related_major_exception_only_applies_to_the_exact_position(client, preview):
    candidate = _ai_candidate("Related major")
    position = dict(_sample_position(), constraints=AI_RULE, accepted_majors=["related major"])
    other = dict(_sample_position("other"), constraints=AI_RULE)
    pairs = _allocation(client, "assess", **PIN, candidates=[candidate], positions=[position, other])["pairs"]
    assert [pair["state"] for pair in pairs] == ["eligible", "needs_review"]
    assert pairs[0]["rules"][0]["match_method"] == "position_exception"
    assert "concept_id" not in pairs[0]["rules"][0]
    candidate["conflicting_rules"] = ["required_majors"]
    assert preview(candidate, position)["review_rules"] == ["required_majors"]


@pytest.mark.parametrize("registry", [False, True])
def test_individual_recommendations_match_existing_gate_and_scores(client, monkeypatch, registry):
    from app.services import solver
    from app.services.scorer import score_pairs
    from app.schemas.assessment import IndividualRequest, IndividualTerminologyRequest
    from app.services.terminology import load_registry

    monkeypatch.setattr(solver, "solve_allocations", lambda *a, **k: pytest.fail("unexpected solve"))
    url = "/api/v1/allocations/recommend"
    candidate = _sample_candidate()
    candidate["metadata"].update(gpa=65, technical_skills=["JavaScript"])
    positions = [_sample_position(str(i)) for i in range(3)]
    positions[0]["constraints"] = {}
    positions[0]["required_skills"] = ["JS", "Kubernetes"]
    positions[1]["constraints"] = {"min_gpa": 75}
    positions[2]["constraints"] = {"requires_full_time_commitment": True}
    payload = {"policy_version": "shadow-v1", "candidates": [candidate], "positions": positions, "weights": {}}
    if registry:
        payload.update(policy_version="shadow-v2", registry_version="test-v1")
    assert client.post(url, json=payload).status_code == 401
    monkeypatch.setattr(settings, "ELIGIBILITY_SHADOW_ENABLED", False)
    if registry:
        assert client.post(url, headers=AUTH_HEADERS, json=payload).status_code == 404
        monkeypatch.setattr(settings, "ELIGIBILITY_SHADOW_ENABLED", True)
    response = client.post(url, headers=AUTH_HEADERS, json=payload)
    assert response.status_code == 200
    data = response.json()
    assert data["model_version"] == "fake-test-model"
    assert [p["state"] for p in data["pairs"]] == ["eligible", "ineligible", "needs_review"]
    assert data["pairs"][0]["missing_required_indices"] == ([1] if registry else [0, 1])
    inputs = (IndividualTerminologyRequest if registry else IndividualRequest)(**payload)
    expected = score_pairs(inputs.candidates, inputs.positions, registry=load_registry("test-v1") if registry else None)
    for i, pair in enumerate(data["pairs"]):
        assert pair["score"] == expected.total_scores[0, i]
        assert pair["score_breakdown"] == expected.breakdown(0, i).model_dump()
    positions[0]["max_seats"] = 100
    assert client.post(url, headers=AUTH_HEADERS, json=payload).json() == data
    payload["candidates"].append(_sample_candidate("c2"))
    assert client.post(url, headers=AUTH_HEADERS, json=payload).status_code == 422


def test_individual_recommendations_refresh_metadata_vectors_and_reject_duplicate_positions(client, monkeypatch):
    url = "/api/v1/allocations/recommend"
    candidate = _sample_candidate()
    candidate["metadata"]["technical_skills"] = ["Python"]
    candidate["vectors"] = {key: [0.0] * 4 for key in candidate["vectors"]}
    position = _sample_position()
    position["constraints"] = {}
    position["vectors"] = {key: [1.0] * 4 for key in position["vectors"]}
    payload = {"policy_version": "shadow-v1", "candidates": [candidate], "positions": [position], "weights": {}}
    assert client.post(url, headers=AUTH_HEADERS, json=payload).json()["pairs"][0]["score"] == 0
    payload["refresh_vectors"] = True
    assert client.post(url, headers=AUTH_HEADERS, json=payload).json()["pairs"][0]["score"] > 0
    payload["positions"].append(position)
    assert client.post(url, headers=AUTH_HEADERS, json=payload).status_code == 422
    payload["positions"].pop()
    monkeypatch.setattr(app.state, "embedding_model", None)
    assert client.post(url, headers=AUTH_HEADERS, json=payload).status_code == 503
