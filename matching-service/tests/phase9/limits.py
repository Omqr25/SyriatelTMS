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


def replay(root, kind, table, limit=256):
    directory = root / kind
    path = directory / "phase9.sqlite"
    env = dict(os.environ, PHASE9_DIR=str(directory), DB_DATABASE=str(path))
    with sqlite3.connect(path) as db:
        if db.execute("select count(*) from jobs where queue='matching'").fetchone()[0] != 1:
            raise RuntimeError("Expected one queued job in the disposable copy")
        result = subprocess.run(
            ["php", "-d", f"memory_limit={limit}M", "artisan", "queue:work", "matching",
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
        return exhausted


def recover(root):
    """Keep the original failed copy intact. Retry the same job after lease expiry."""
    kind = "memory-recovery"
    with sqlite3.connect(root / "generation-256M/phase9.sqlite") as failed:
        capture(root, failed, kind)
    with sqlite3.connect(root / kind / "phase9.sqlite") as retry:
        updated = retry.execute("update jobs set reserved_at=reserved_at-1891 where queue='matching' "
                                "and attempts=1 and reserved_at is not null")
        if updated.rowcount != 1:
            raise RuntimeError("Expected an interrupted first attempt")
    replay(root, kind, "allocation_runs", limit=1024)
    query = ("select application_id,position_id,unassigned_reason from allocation_results "
             "where run_id=(select min(id) from allocation_runs) order by application_id")
    with sqlite3.connect(root / "phase9.sqlite") as original:
        expected = original.execute(query).fetchall()
    if (len(expected) != 500 or retry.execute(query).fetchall() != expected
            or retry.execute("select status from allocation_runs").fetchall() != [("completed",)]
            or retry.execute("select count(*) from jobs where queue='matching'").fetchone()[0]):
        raise RuntimeError("Memory recovery did not reconcile to the cold run")


if __name__ == "__main__":
    root = configure(Path(sys.argv[1]))
    replay(root, "assessment-256M", "matching_assessments")
    if replay(root, "generation-256M", "allocation_runs"):
        recover(root)
