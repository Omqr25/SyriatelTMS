import unittest
from unittest.mock import patch
from uuid import UUID, uuid4

from fastapi import FastAPI
from fastapi.testclient import TestClient

from app.core.config import settings
from app.core.logging import request_id_ctx
from app.core.request_context import request_id_middleware


class RequestContextTest(unittest.TestCase):
    def test_only_authenticated_valid_ids_are_propagated(self):
        app = FastAPI()
        app.middleware("http")(request_id_middleware)

        @app.get("/")
        async def read_context():
            return {"request_id": request_id_ctx.get()}

        incoming = str(uuid4())
        key = "test-key-not-a-production-credential"
        with patch.object(settings, "INTERNAL_API_KEY", key), TestClient(app) as client:
            trusted = client.get("/", headers={"X-API-Key": key, "X-Request-ID": incoming})
            self.assertEqual(trusted.headers["X-Request-ID"], incoming)
            self.assertEqual(trusted.json()["request_id"], incoming)

            for headers in (
                {"X-Request-ID": incoming},
                {"X-API-Key": "wrong", "X-Request-ID": incoming},
                {"X-API-Key": key, "X-Request-ID": "sensitive user input"},
                {},
            ):
                with self.subTest(headers=headers):
                    response = client.get("/", headers=headers)
                    generated = response.headers["X-Request-ID"]
                    self.assertEqual(UUID(generated).version, 4)
                    self.assertNotEqual(generated, incoming)
                    self.assertEqual(response.json()["request_id"], generated)
        self.assertIsNone(request_id_ctx.get())
