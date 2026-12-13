import hmac

from fastapi import HTTPException, Security, status
from fastapi.security import APIKeyHeader

from app.core.config import settings

api_key_header = APIKeyHeader(name="X-API-Key", auto_error=False)


def _unauthorized_error() -> HTTPException:
    return HTTPException(
        status_code=status.HTTP_401_UNAUTHORIZED,
        detail="Invalid or missing X-API-Key header.",
        headers={"WWW-Authenticate": "ApiKey"},
    )


def has_valid_api_key(api_key: str | None) -> bool:
    expected = settings.INTERNAL_API_KEY
    if not isinstance(expected, str) or not expected.strip() or not isinstance(api_key, str) or not api_key:
        return False

    try:
        return hmac.compare_digest(api_key.encode("utf-8"), expected.encode("utf-8"))
    except UnicodeEncodeError:
        return False


async def verify_api_key(api_key: str | None = Security(api_key_header)) -> str:
    """Validate the X-API-Key header using constant-time UTF-8 byte comparison."""
    if api_key is None or not has_valid_api_key(api_key):
        raise _unauthorized_error()
    return api_key
