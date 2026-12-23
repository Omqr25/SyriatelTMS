"""Serial, authenticated Phase 9 load and fault probes on the private stage."""
import hashlib
import json
import os
import secrets
import sqlite3
import subprocess
import sys
import time
from collections import Counter
from pathlib import Path

import httpx

from tests.phase9.limits import capture
from tests.phase9.stage import API, BACKEND, WORK, configure, record, seed, work


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def audit(rows, applicants, seats, locks):
    used, reasons = Counter(), Counter()
    seen = set()
    for applicant, position, locked, score, evidence, explanation, reason in rows:
        require(applicant in applicants and applicant not in seen, "Unexpected or duplicate result")
        seen.add(applicant)
        require(explanation and len(json.loads(evidence)) == len(seats), "Incomplete evidence")
        require(bool(locked) == (applicant in locks) and locks.get(applicant, position) == position,
                "Lock mismatch")
        if position is None:
            reasons[reason] += 1
        else:
            require(json.loads(evidence)[str(position)]["state"] == "eligible" and score >= 0.45,
                    "Ineligible or below threshold")
            used[position] += 1
            require(used[position] <= seats.get(position, 0), "Over capacity")
    require(seen == applicants, "Missing applicant")
    return sum(used.values()), dict(reasons)


class Benchmark:
    def __init__(self, root, client):
        self.root = root
        self.client = client
        self.db = sqlite3.connect(root / "phase9.sqlite")
        self.program = 1
        self.offset = (root / "service.jsonl").stat().st_size
        self.throttles = 0

    def call(self, method, path, expected=200, **body):
        for attempt in range(2):
            response = self.client.request(method, path, json=body or None, headers={
                "X-Request-Timestamp": str(int(time.time())), "X-Request-Nonce": secrets.token_hex(16),
            })
            if response.status_code != 429 or attempt:
                break
            self.throttles += 1
            time.sleep(int(response.headers["Retry-After"]) + 1)
        require(response.status_code == expected, f"Expected HTTP {expected}, got {response.status_code}")
        return response.json().get("data")

    def login(self, role):
        self.client.headers.pop("Authorization", None)
        token = self.call("POST", "auth/login", email=f"{role}@example.test", password=os.environ["PHASE9_PASSWORD"])["token"]
        self.client.headers["Authorization"] = "Bearer " + token

    def scalar(self, query, *args):
        return self.db.execute(query, args).fetchone()[0]

    def matching(self, path, method="GET", expected=200, **body):
        return self.call(method, f"training-programs/{self.program}/matching/{path}", expected, **body)

    def blocked(self, reason):
        before = self.scalar("select count(*) from allocation_runs")
        require(self.matching("runs", "POST", 409)["reason"] == reason, "Wrong conflict reason")
        require(before == self.scalar("select count(*) from allocation_runs"), "Conflict created history")

    def service_sample(self, route):
        log = self.root / "service.jsonl"
        with log.open() as stream:
            stream.seek(self.offset)
            samples = [json.loads(line) for line in stream.readlines()]
            self.offset = stream.tell()
        row, = [sample for sample in samples if sample["route"] == route]
        require(row["http"] == 200, "Service failed")
        return row

    def assessment(self, name):
        start = time.monotonic()
        number = self.matching("assessments", "POST", 202)["assessment_id"]
        if name == "representative":
            capture(self.root, self.db, "assessment-256M")
        stats = work()
        state = self.scalar("select status from matching_assessments where id=?", number)
        require(state == "completed", "Assessment failed")
        pairs = self.scalar("select count(*) from matching_pairs where assessment_id=?", number)
        require(pairs == (250 if self.program == 2 else 15000), "Incomplete assessment")
        record(self.root, name + "-assessment", total_s=time.monotonic() - start, pairs=pairs,
               worker=stats, service=self.service_sample("assess"))

    def reconcile(self, number, name, service):
        applicants = {r[0] for r in self.db.execute(
            "select id from applications where training_program_id=? and status='pending'", (self.program,))}
        seats = dict(self.db.execute("select id,max_seats from positions where training_program_id=?", (self.program,)))
        locks = dict(self.db.execute("select application_id,position_id from allocation_locks where program_id=?", (self.program,)))
        rows = self.db.execute("select application_id,position_id,is_locked,score,eligibility,explanation,unassigned_reason "
                          "from allocation_results where run_id=?", (number,))
        assigned, reasons = audit(rows, applicants, seats, locks)
        if name == "locks":
            require(len(locks) == 1, "Lock missing")
        if name in ("small", "fewer"):
            require(set(seats.values()) == ({10} if name == "small" else {12}), "Wrong control capacity")
        if len(seats) == 30 and name != "fewer":
            require(Counter(seats.values()) == {17: 20, 16: 10}, "Wrong capacity distribution")
        require(len(seats) == (5 if self.program == 2 else 30), "Wrong position count")
        require(len(applicants) == (50 if self.program == 2 else 500), "Admission or fixture changed")
        require(service["explanations"] == len(applicants) and service["false_capacity"] == 0, "Unsafe solve")
        if self.program != 1:
            expected = {"partial": 400, "fewer": 360}.get(name, len(applicants))
            require(assigned == expected, "Unexpected control coverage")
            require(service["edges"] == (400 if name == "partial" else len(applicants)) * len(seats),
                    "Unexpected qualifying edge count")
        if name in ("near", "identical"):
            require(self.scalar("select count(*) from allocation_results where run_id=? and review_reasons like '%near_tie%'", number)
                    == assigned, "Missing near-tie warning")
        if name == "partial":
            require(reasons == {"all_ineligible": 100}, "Incorrect partial eligibility reasons")
        if name == "fewer":
            require(reasons == {"capacity_full": 140}, "Incorrect scarcity reasons")
        return assigned, reasons

    def submit(self):
        require(self.scalar("select count(*) from jobs where queue='matching'") == 0, "Queue not drained")
        number = self.matching("runs", "POST", 202)["id"]
        require(self.scalar("select count(*) from jobs where queue='matching'") == 1, "Missing or duplicate job")
        return number

    def kill_worker(self, number):
        with subprocess.Popen(WORK, cwd=BACKEND, stdout=subprocess.DEVNULL) as child:
            deadline = time.monotonic() + 20
            while time.monotonic() < deadline:
                if self.scalar("select status from allocation_runs where id=?", number) == "running":
                    child.kill()
                    child.wait()
                    break
                time.sleep(.002)
            require(child.returncode == -9, "Missed worker kill")
        require(self.scalar("select count(*) from allocation_results where run_id=?", number) == 0, "Partial history")
        require(self.matching("runs")["active_run_id"] == number, "Interrupted run reported success")
        # Age only the dead worker's reservation instead of sleeping through the 1,890 s lease.
        with self.db:
            changed = self.db.execute("update jobs set reserved_at=reserved_at-1891 "
                                 "where queue='matching' and reserved_at is not null and attempts=1")
            require(changed.rowcount == 1, "Missing reservation")

    def allocate(self, name):
        self.throttles = 0
        before = self.scalar("select count(*) from allocation_runs")
        start = time.time()
        number = self.submit()
        queued = time.time()
        if name == "cold":
            capture(self.root, self.db, "generation-256M")
        if name == "kill":
            self.kill_worker(number)
        if name == "duplicate":
            self.blocked("run_in_progress")
        if name == "timeout":
            (self.root / "timeout").touch()
            with subprocess.Popen(WORK, cwd=BACKEND, stdout=subprocess.PIPE) as child:
                time.sleep(5)
                require(not (self.root / "timeout").exists() and self.matching("runs")["active_run_id"] == number,
                        "Timeout did not leave the run in progress")
                result, _ = child.communicate(timeout=90)
                require(child.returncode == 0, "Timeout worker failed")
                stats = json.loads(result)
        else:
            stats = work()
        end = time.time()
        overview = self.matching("runs")
        run = self.matching(f"runs/{number}")
        dashboard = time.time() - end
        require(run["status"] == "completed" and overview["active_run_id"] is None, "Run failed or stuck")
        require(self.scalar("select count(*) from allocation_runs") == before + 1, "Duplicate history")
        require(stats["jobs"] == 1 and stats["attempt"] == (2 if name == "kill" else 1), "Unexpected attempts")
        require(stats["requests"] == (2 if name == "timeout" else 1), "Unexpected HTTP retries")
        service = self.service_sample("solve")
        require(run["solver_status"] == service["status"] in ("OPTIMAL", "FEASIBLE"), "Solver status")
        assigned, reasons = self.reconcile(number, name, service)
        require(assigned == run["counts"]["assigned"] and run["review_snapshot"]["unresolved"] == 0,
                "Run counts disagree")
        http = stats["received"] - stats["send"]
        if name == "timeout":
            require(http >= 60 and not (self.root / "timeout").exists(), "Timeout not exercised")
        record(self.root, name, total_s=end - start, throttles=self.throttles, submit_s=queued - start,
               pickup_s=stats["first_pickup"] - queued, dashboard_s=dashboard,
               snapshot_s=stats["solve_start"] - stats["snapshot_start"],
               serialize_s=stats["send"] - stats["solve_start"], http_s=http,
               transport_s=http - service["server_s"], persistence_s=stats["end"] - stats["persist_start"],
               worker=stats, service=service, assigned=assigned, unassigned=reasons, warnings=run["counts"]["needs_review"])

    def invalidation(self, kind):
        number = self.submit()
        with self.db:
            if kind == "pending":
                self.db.execute("update applications set extraction_status='pending' where id=(select min(id) from applications where training_program_id=?)", (self.program,))
            else:
                # Inject a new, valid digest in the disposable database. No production publication.
                concepts = json.loads(Path("app/data/terminology.test-v1.json").read_text())["concepts"]
                snapshot = json.dumps({"parent": "test-v1", "concepts": concepts})
                revision = hashlib.sha256(snapshot.encode()).hexdigest()[:32]
                self.db.execute("insert into matching_terminology (program_id,action,base,revision,snapshot,proposed_by,"
                           "reason,created_at,published_from) values (?,'restore','test-v1',?,?,1,'synthetic',"
                           "CURRENT_TIMESTAMP,'test-v1')", (self.program, revision, snapshot))
        stats = work()
        run = self.matching(f"runs/{number}")
        reason = "applications_pending" if kind == "pending" else "review_stale"
        require(run["status"] == "failed" and run["error"] == reason and not run["results"]
                and not stats["requests"], "Stale run was not safely stopped")
        self.blocked(reason)
        if kind == "pending":
            with self.db:
                self.db.execute("update applications set extraction_status='completed' where training_program_id=?", (self.program,))
        else:
            self.assessment("revised")
        record(self.root, kind, outcome=reason, results=0)
        self.allocate(kind + "-recovery")
        failed = self.matching(f"runs/{number}")
        require(failed["status"] == "failed" and not failed["results"], "Previous failure overwritten")

    def stress(self, name):
        seed(name)
        self.program = self.scalar("select max(id) from training_programs")
        self.assessment(name)
        if name == "open":
            self.blocked("reviews_pending")
            review = self.matching("reviews")
            require(review["counts"]["open_rules"] == 15000, "Missing open rules")
            case = review["cases"][0]["id"]
            for label in ["first", "cached"]:
                start = time.monotonic()
                response = self.matching(f"reviews/{case}/suggestions")
                record(self.root, label + "-suggestions", total_s=time.monotonic() - start,
                       revision=response["model_revision"], service=self.service_sample("suggestions"))
            self.blocked("reviews_pending")
            record(self.root, "open", counts=review["counts"])
            return
        if name == "locks":
            applicant = self.scalar("select min(id) from applications where training_program_id=?", self.program)
            position = self.scalar("select max(id) from positions where training_program_id=?", self.program)
            self.matching(f"locks/{applicant}", "PUT", position_id=position)
        self.allocate(name)

    def run(self):
        self.login("SUPERVISOR")
        self.matching("runs", expected=403)
        self.login("HR")
        require(self.scalar("select count(*) from applications where extraction_status='completed'") == 500,
                "Incomplete ingestion")
        require(self.scalar("select count(*) from positions where embedding_status='completed'") == 30,
                "Incomplete indexing")
        require(self.scalar("select count(*) from applications where json_array_length(cv_embeddings, '$.skills')=1024 "
                       "and embedding_model_version='BAAI/bge-m3'") == 500, "Unexpected index")
        require(self.scalar("select count(*) from failed_jobs") == 0, "Indexing jobs failed")
        self.assessment("representative")
        self.allocate("cold")
        for _ in range(20):
            self.allocate("warm")
        for name in ["small", "varied", "identical", "near", "partial", "fewer", "locks", "open"]:
            self.stress(name)
        for mode in ("results", "open"):
            subprocess.run([sys.executable, "-m", "tests.phase9.browser", str(self.root), mode], check=True)
        self.program = 2
        for name in ["duplicate", "kill", "timeout"]:
            self.allocate(name)
        for kind in ["pending", "registry"]:
            self.invalidation(kind)


if __name__ == "__main__":
    root = configure(Path(sys.argv[1]))
    with httpx.Client(base_url=API + "/", timeout=90, trust_env=False, headers={"Accept": "application/json"}) as client:
        Benchmark(root, client).run()
