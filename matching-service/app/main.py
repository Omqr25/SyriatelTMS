import asyncio
from contextlib import asynccontextmanager, suppress
import logging

from fastapi import FastAPI
from starlette.concurrency import run_in_threadpool

from app.api.v1 import allocations, candidates, health, positions
from app.core.config import settings
from app.core.logging import setup_logging
from app.core.request_context import request_id_middleware
from app.services.suggestions import SuggestionIndex

setup_logging()
logger = logging.getLogger(__name__)

DEFAULT_DEV_API_KEY = "change-me-in-production"
MIN_PRODUCTION_API_KEY_LENGTH = 16


def validate_runtime_security() -> None:
    """Refuse startup in production when INTERNAL_API_KEY is missing, default, or weak."""
    app_env = (settings.APP_ENV or "").strip().lower()
    if app_env != "production":
        return

    api_key = (settings.INTERNAL_API_KEY or "").strip()
    if (
        not api_key
        or api_key.lower() == DEFAULT_DEV_API_KEY
        or len(api_key) < MIN_PRODUCTION_API_KEY_LENGTH
    ):
        logger.error(
            "Startup blocked: invalid INTERNAL_API_KEY configuration for APP_ENV=%r.",
            app_env,
        )
        raise RuntimeError(
            "Refusing startup in production: INTERNAL_API_KEY must be set to a "
            f"non-default secret of at least {MIN_PRODUCTION_API_KEY_LENGTH} characters."
        )


async def _load_embedding_model_into_state(app: FastAPI, model_name: str) -> None:
    """Load the embedding model without blocking server startup (/ready stays 503 while booting)."""
    try:
        from app.services.embedder import EmbeddingModel

        model = await run_in_threadpool(EmbeddingModel, model_name)
        app.state.embedding_model = model
        app.state.embedding_model_version = model.model_version
        app.state.models_loaded = True
        logger.info(
            "Embedding model loaded: %s (dim=%d)",
            model.model_version,
            model.dimension,
        )
    except asyncio.CancelledError:
        logger.info("Embedding model loading cancelled during shutdown")
        raise
    except Exception:
        logger.exception(
            "Failed to load embedding model '%s'; the service will run "
            "without embedding capabilities",
            model_name,
        )


@asynccontextmanager
async def lifespan(app: FastAPI):
    validate_runtime_security()
    app.state.suggestion_index = SuggestionIndex()
    app.state.models_loaded = False
    app.state.embedding_model = None
    app.state.embedding_model_version = "none"
    load_task: asyncio.Task[None] | None = None

    if settings.EMBEDDING_MODEL:
        load_task = asyncio.create_task(
            _load_embedding_model_into_state(app, settings.EMBEDDING_MODEL)
        )
        app.state.model_load_task = load_task

    try:
        yield
    finally:
        if load_task is not None and not load_task.done():
            load_task.cancel()
            with suppress(asyncio.CancelledError):
                await load_task


app = FastAPI(
    title=settings.APP_NAME,
    version="0.1.0",
    lifespan=lifespan,
)


app.middleware("http")(request_id_middleware)

app.include_router(health.router)
app.include_router(positions.router)
app.include_router(candidates.router)
app.include_router(allocations.router)
