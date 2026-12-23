"""Local synthetic stage. Keep the private working directory outside version control."""
import base64
import json
import os
import secrets
import subprocess
import sys
import time
from pathlib import Path

from docx import Document

BACKEND = Path(__file__).resolve().parents[3] / "backend"
PHP = ["php", "-d", "memory_limit=1024M"]
WORK = PHP + ["tests/Support/phase9.php", "work"]
SERVICE = "http://127.0.0.1:8512"
API = "http://127.0.0.1:8515/api/v1"
TOPICS = ["networks", "analytics", "databases", "security", "automation", "reporting"]


def configure(root, fresh=False):
    root = root.resolve()
    if fresh:
        root.mkdir(mode=0o700)
        (root / "phase9.sqlite").touch()
        (root / "private.json").write_text(json.dumps({
            "APP_KEY": "base64:" + base64.b64encode(secrets.token_bytes(32)).decode(),
            "JWT_SECRET": secrets.token_hex(64),
            "PHASE9_PASSWORD": secrets.token_hex(18),
            "INTERNAL_API_KEY": secrets.token_hex(32),
        }))
    if (BACKEND / "bootstrap/cache/config.php").exists() or (BACKEND / ".env").exists():
        raise RuntimeError("Use a clean checkout without Laravel config cache or .env")
    os.environ.update(json.loads((root / "private.json").read_text()))
    os.environ.update(
        PHASE9_DIR=str(root), APP_ENV="testing", APP_DEBUG="false", LOG_CHANNEL="null",
        DB_CONNECTION="sqlite", DB_DATABASE=str(root / "phase9.sqlite"), DB_URL="",
        CACHE_STORE="database", QUEUE_CONNECTION="database", MAIL_MAILER="array",
        MATCHING_REVIEW_PROGRAMS="1,2,3,4,5,6,7,8,9", MATCHING_SERVICE_URL=SERVICE,
        MATCHING_SERVICE_API_KEY=os.environ["INTERNAL_API_KEY"], MATCHING_RUN_TIMEOUT="1800",
        MATCHING_SUGGESTIONS_ENABLED="true", ELIGIBILITY_SHADOW_ENABLED="true",
        HF_HUB_OFFLINE="1", EMBEDDING_MODEL="BAAI/bge-m3",
        EXTRACTION_LLM_BASE_URL="", EXPLANATION_LLM_BASE_URL="",
    )
    return root


def seed(scenario, fresh=False):
    response = subprocess.run(
        PHP + ["tests/Support/phase9.php", "init" if fresh else "seed", scenario],
        cwd=BACKEND, capture_output=True, check=True,
    )
    if response.stdout.strip() or response.stderr.strip():
        raise RuntimeError("Unexpected output during synthetic cycle creation")


def prepare(root):
    seed("representative", fresh=True)
    for i in range(500):
        topic = TOPICS[i % len(TOPICS)]
        doc = Document()
        doc.add_heading("Skills", 1)
        doc.add_paragraph(f"Python, SQL, {topic}")
        doc.add_heading("Education", 1)
        doc.add_paragraph("Artificial Intelligence" if i % 2 else "الذكاء الاصطناعي")
        doc.add_heading("Projects", 1)
        doc.add_paragraph(f"Built and tested {topic} tools using Python and SQL for a university project. "
                          f"Analyzed {20 + i} samples and documented results.")
        doc.save(root / f"profile-{i}.docx")


def work():
    result = subprocess.check_output(WORK, cwd=BACKEND)
    return json.loads(result)


def record(root, name, **data):
    with (root / "measurements.jsonl").open("a") as stream:
        print(json.dumps({"case": name, **data}), file=stream)
    print(name, round(data.get("total_s", 0), 2), flush=True)


if __name__ == "__main__":
    action, directory = sys.argv[1:]
    root = configure(Path(directory), action == "prepare")
    if action == "prepare":
        prepare(root)
    elif action == "web":
        os.chdir(BACKEND)
        os.execvp("php", PHP + ["-S", "127.0.0.1:8515", "-t", "public", "server.php"])
    elif action == "ingest":
        start = time.monotonic()
        stats = work()
        if stats["jobs"] != 530 or stats["requests"] != 530:
            raise RuntimeError("Unexpected indexing job or request count")
        record(root, "ingestion", total_s=time.monotonic() - start, worker=stats)
    else:
        raise ValueError(action)
