"""Replay the two queued jobs on isolated SQLite copies with the image's PHP budget."""
import os
import sqlite3
import subprocess
import sys
from pathlib import Path

from tests.phase9.stage import BACKEND, configure, record


def capture(root, db, kind):
    directory = root / kind
    directory.mkdir()
    with sqlite3.connect(directory / "phase9.sqlite") as target:
        db.backup(target)


def replay(root, kind, table):
    directory = root / kind
    path = directory / "phase9.sqlite"
    env = dict(os.environ, PHASE9_DIR=str(directory), DB_DATABASE=str(path))
    with sqlite3.connect(path) as db:
        if db.execute("select count(*) from jobs where queue='matching'").fetchone()[0] != 1:
            raise RuntimeError("Expected one queued job in the disposable copy")
        result = subprocess.run(
            ["php", "-d", "memory_limit=256M", "artisan", "queue:work", "matching",
             "--queue=matching", "--tries=3", "--timeout=1800", "--once"],
            check=False, cwd=BACKEND, env=env, capture_output=True,
        )
        status = db.execute(f"select status from {table} order by id desc limit 1").fetchone()[0]
        rows = db.execute("select count(*) from allocation_results").fetchone()[0]
        exhausted = b"Allowed memory size" in result.stderr + result.stdout
        record(root, kind, status=status, memory_exhausted=exhausted, results=rows,
               exit_code=result.returncode)
        if status != "completed" and not exhausted:
            raise RuntimeError("Unexpected limit probe failure")


if __name__ == "__main__":
    root = configure(Path(sys.argv[1]))
    replay(root, "assessment-256M", "matching_assessments")
    replay(root, "generation-256M", "allocation_runs")
