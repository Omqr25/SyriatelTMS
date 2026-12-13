import logging
import re
import time
import uuid

from fastapi import Request

from app.core.logging import request_id_ctx
from app.core.security import has_valid_api_key

logger = logging.getLogger(__name__)
REQUEST_ID = re.compile(r"[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}")


async def request_id_middleware(request: Request, call_next):
    req_id = request.headers.get("X-Request-ID", "")
    if not REQUEST_ID.fullmatch(req_id) or not has_valid_api_key(request.headers.get("X-API-Key")):
        req_id = str(uuid.uuid4())

    token = request_id_ctx.set(req_id)
    start = time.perf_counter()
    try:
        response = await call_next(request)
    finally:
        try:
            duration_ms = round((time.perf_counter() - start) * 1000, 2)
            route = getattr(request.scope.get("route"), "path", "<unmatched>")
            logger.info("%s %s (%.2fms)", request.method, route, duration_ms)
        finally:
            request_id_ctx.reset(token)

    response.headers["X-Request-ID"] = req_id
    return response
