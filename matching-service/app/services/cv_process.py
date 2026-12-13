"""Run untrusted document conversion outside the API process, including on Windows."""

import os
import hashlib
import json
from pathlib import Path
import subprocess
import sys

from app.core.config import settings
from app.services.parser import CVParsingError, CVValidationError, ParsedDocument, parse_cv


def convert_cv(content: bytes, filename: str) -> ParsedDocument:
    if len(content) > settings.CV_MAX_FILE_SIZE_BYTES:
        raise CVValidationError("The uploaded CV exceeds the permitted file size.", status_code=413)
    suffix = Path(filename).suffix.lower()
    if suffix not in {".pdf", ".docx"}:
        raise CVValidationError("Unsupported CV file extension. Only .pdf and .docx are accepted.", status_code=415)
    digest = hashlib.sha256(content).hexdigest()
    try:
        # run() kills and waits for the child on timeout. No CV data in arguments or logs.
        result = subprocess.run(
            [sys.executable, "-m", "app.services.cv_process", suffix],
            env={**os.environ, "CV_MAX_PDF_PAGES": str(settings.CV_MAX_PDF_PAGES)},
            input=content, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
            timeout=settings.CV_CONVERSION_TIMEOUT_SECONDS, check=True,
        )
        output = json.loads(result.stdout)
        if "error" in output:
            raise CVValidationError(output["error"], status_code=output["status"])
        return ParsedDocument(cv_hash=digest, file_type=output["type"], markdown=output["markdown"])
    except CVValidationError:
        raise
    except (OSError, subprocess.SubprocessError, ValueError, KeyError, TypeError) as exc:
        raise CVParsingError("CV conversion failed or exceeded its time limit.", cv_hash=digest) from exc


if __name__ == "__main__":
    # Reserve the pipe for JSON even when native PDF libraries print diagnostics.
    with os.fdopen(os.dup(sys.stdout.fileno()), "wb") as channel:
        os.dup2(sys.stderr.fileno(), sys.stdout.fileno())
        try:
            document = parse_cv(sys.stdin.buffer.read(settings.CV_MAX_FILE_SIZE_BYTES + 1), "cv" + sys.argv[1])
            response = {"type": document.file_type, "markdown": document.markdown}
        except CVValidationError as error:
            response = {"error": str(error), "status": error.status_code}
        channel.write(json.dumps(response, ensure_ascii=False).encode("utf-8"))
