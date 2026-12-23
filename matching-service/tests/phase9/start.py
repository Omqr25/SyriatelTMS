"""Verify the offline checkpoint, launch a fresh process and measure time to readiness."""
import subprocess
import sys
import time
from pathlib import Path

import httpx

from tests.phase8c.seal import verify_checkpoint, verify_config
from tests.phase9.stage import SERVICE, configure, record


def start(root):
    verify_checkpoint(verify_config())
    with httpx.Client(base_url=SERVICE, trust_env=False) as client:
        try:
            client.get("/health")
        except httpx.ConnectError:
            pass
        else:
            raise RuntimeError("Service port already in use")
        before = time.monotonic()
        process = subprocess.Popen([sys.executable, "-m", "tests.phase9.service", str(root)])
        try:
            while process.poll() is None and time.monotonic() - before < 120:
                try:
                    if client.get("/ready").status_code == 200:
                        record(root, "allocation-startup" if (root / "service.jsonl").exists() else "startup", total_s=time.monotonic() - before)
                        process.wait()
                        return
                except httpx.ConnectError:
                    pass
                time.sleep(0.1)
            raise RuntimeError("Pinned service failed to start")
        finally:
            process.terminate()
            process.wait()


if __name__ == "__main__":
    start(configure(Path(sys.argv[1])))
