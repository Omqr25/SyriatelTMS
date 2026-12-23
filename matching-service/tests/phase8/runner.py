"""Write a development result and reserve a single holdout evaluation per archive."""

import asyncio
import json
from hashlib import sha256
from importlib.metadata import version
from pathlib import Path

from app.core.config import settings
from app.schemas.allocation import ScoringWeights
from app.services.embedder import EmbeddingModel
from app.services.suggestions import MODEL, PREPROCESSING
from app.services.terminology import SEED_DIGEST
from tests.phase8.cohort import SPLITS
from tests.phase8.evaluation import OfflineEncoder, evaluate
from tests.phase8.metrics import read_observations

BGE_REVISION = "5617a9f61b028005a4858fdac845db406aefb181"


def pinned_model():
    from sentence_transformers import SentenceTransformer

    encoder = SentenceTransformer(MODEL, revision=BGE_REVISION)
    model = EmbeddingModel(MODEL, _model=encoder)
    if model.revision != BGE_REVISION:
        raise ValueError("Unverified BGE checkpoint revision")
    return model


def configuration(model, weights, threshold):
    tests = Path(__file__).resolve().parents[1]
    sources = [
        *tests.parent.joinpath("app").rglob("*.py"),
        *tests.joinpath("phase8").glob("*.py"),
        tests / "conftest.py",
        tests / "unit/test_golden_eval.py",
    ]
    return {
        "source_sha256": sha256(b"".join(path.read_bytes() for path in sorted(sources))).hexdigest(),
        "labels": "synthetic-v2, no independent HR labels",
        "groups": SPLITS,
        "dependencies": {
            name: version(name)
            for name in ("PyMuPDF", "PyMuPDF4LLM", "python-docx", "numpy", "ortools", "sentence-transformers")
        },
        "control": {"weights": ScoringWeights().model_dump(), "threshold": 0.45},
        "cohort_sha256": sha256(Path(__file__).with_name("cohort.py").read_bytes()).hexdigest(),
        "scoring": "hybrid-v1" if weights == ScoringWeights() and threshold == 0.45 else "experiment",
        "weights": weights.model_dump(),
        "threshold": threshold,
        "policy": "shadow-v2",
        "registry": "test-v1",
        "registry_sha256": SEED_DIGEST,
        "model": model.model_version,
        "revision": model.revision,
        "suggestion_preprocessing": PREPROCESSING if model.model_version == MODEL else None,
        "extractor": "fallback_heuristic",
        "minimum_characters": settings.CV_MIN_EXTRACTED_TEXT_CHARS,
        "max_markdown_characters": settings.EXTRACTION_MAX_MARKDOWN_CHARS,
    }


def run(split, directory, model_name, weights, threshold, observations_path=None):
    if model_name not in (None, "offline", MODEL):
        raise ValueError("Phase 8 requires offline or pinned BAAI/bge-m3")
    if settings.EXTRACTION_LLM_BASE_URL:
        raise ValueError("Phase 8 requires local extraction")
    observations = read_observations(observations_path)
    model = pinned_model() if model_name == MODEL else OfflineEncoder()
    if model.model_version != MODEL and any(o.accepted is not None for o in observations):
        raise ValueError("Offline evaluation cannot show semantic suggestions")
    config = configuration(model, weights, threshold)
    directory.mkdir(parents=True, exist_ok=True)
    frozen = directory / "configuration.json"
    development = directory / "development.json"
    if split == "development":
        with frozen.open("x") as output:
            json.dump(config, output, indent=2)
            output.write("\n")
    else:
        if not development.is_file() or json.loads(frozen.read_text()) != config:
            raise ValueError("Complete development and keep its frozen configuration")
        if not json.loads(development.read_text()).get("parsed"):
            raise ValueError("Incomplete development result")
    # Reserve before looking at any holdout outcomes, including on failure.
    target = directory / f"{split}.json"
    with target.open("x") as output:
        result = asyncio.run(evaluate(split, model, weights, threshold, observations))
        json.dump(result, output, allow_nan=False, sort_keys=True, indent=2)
        output.write("\n")
    print(f"Synthetic {split} · {model.model_version} · HOLD · {target}")
    print(json.dumps(result["parsed"]["reviewed"]["overall"], indent=2))
