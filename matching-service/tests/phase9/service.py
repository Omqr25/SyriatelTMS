"""Time the real FastAPI service in a dedicated loopback process."""
import asyncio
import json
import resource
import sys
import time
from collections import Counter
from contextvars import ContextVar
from functools import wraps
from pathlib import Path

from tests.phase9.stage import configure

sample = ContextVar("sample")


def best_objective(scores, qualifying, candidates, positions, locks):
    """Independent seat expansion for the benchmark's zero-minimum, eligible-lock cases."""
    import numpy as np
    from scipy.optimize import linear_sum_assignment

    from app.services.scorer import SCORE_SCALE_FACTOR

    if any(p.min_seats for p in positions):
        raise ValueError("Seat audit assumes no minimum deficits")
    capacity = {p.position_id: p.max_seats for p in positions}
    remaining = np.ones(len(candidates), dtype=bool)
    weights = np.where(qualifying, np.rint(scores * SCORE_SCALE_FACTOR), 0)
    fixed = 0
    for lock in locks:
        i = candidates.index(lock.candidate_id)
        j = list(capacity).index(lock.position_id)
        fixed += weights[i, j]
        remaining[i] = False
        capacity[lock.position_id] -= 1
    expanded = np.repeat(weights[remaining], list(capacity.values()), axis=1)
    optimum = linear_sum_assignment(expanded, maximize=True)
    return int(fixed + expanded[optimum].sum())


def instrument(owner, method, label):
    original = getattr(owner, method)

    @wraps(original)
    def timed(*args, **kwargs):
        start = time.perf_counter()
        result = original(*args, **kwargs)
        stats = sample.get()
        stats[label + "_s"] = time.perf_counter() - start
        if label == "solver":
            engine = args[0]
            stats.update(objective=engine.objective_value, bound=engine.best_objective_bound,
                         budget_s=engine.parameters.max_time_in_seconds)
        elif label == "score":
            stats["scores"] = result.total_scores
        elif label == "eligibility":
            stats["eligible"] = result.eligibility_matrix
        elif label == "solve":
            payload = args[0]
            free = Counter({p.position_id: p.max_seats for p in payload.positions})
            free.subtract(a.position_id for a in result.assignments)
            scores = stats.pop("scores")
            qualifying = stats.pop("eligible") & (scores >= payload.min_match_threshold)
            if result.solver_status == "FEASIBLE":
                stats["optimal_objective"] = best_objective(
                    scores, qualifying, [c.candidate_id for c in payload.candidates],
                    payload.positions, payload.locked_overrides,
                )
            indexes = {c.candidate_id: i for i, c in enumerate(payload.candidates)}
            seats = [free[p.position_id] > 0 for p in payload.positions]
            stats.update(
                edges=int(qualifying.sum()),
                false_capacity=sum(
                    bool((qualifying[indexes[c.candidate_id]] & seats).any())
                    for c in result.unassigned_candidates if c.reason == "capacity_full"
                ),
                status=result.solver_status,
                explanations=len(result.explanations),
            )
        return result

    setattr(owner, method, timed)


def serve(root):
    import uvicorn
    from fastapi import Response

    from app.main import app
    from app.services import solver
    from tests.phase8.runner import BGE_REVISION

    instrument(solver, "reviewed_eligibility", "eligibility")
    instrument(solver, "score_pairs", "score")
    instrument(solver, "_build_cp_sat_model", "build")
    instrument(solver.cp_model.CpSolver, "solve", "solver")
    instrument(solver, "explain_reviewed", "explain")
    instrument(solver, "solve_allocations", "solve")

    @app.middleware("http")
    async def measure(request, call_next):
        route = request.url.path.rsplit("/", 1)[-1]
        if route == "ready":
            if app.state.models_loaded:
                model = app.state.embedding_model
                if model.revision != BGE_REVISION or model.dimension != 1024:
                    raise RuntimeError("Unexpected encoder")
            return await call_next(request)
        stats = {"route": route}
        sample.set(stats)
        start = time.perf_counter()
        fault = root / "timeout"
        if route == "solve" and fault.exists():
            fault.unlink()
            await request.body()
            await asyncio.sleep(61)
            return Response(status_code=504)
        response = await call_next(request)
        stats.update(server_s=time.perf_counter() - start, http=response.status_code,
                     python_kib=resource.getrusage(resource.RUSAGE_SELF).ru_maxrss)
        with (root / "service.jsonl").open("a") as out:
            print(json.dumps(stats), file=out)
        return response

    uvicorn.run(app, host="127.0.0.1", port=8512, access_log=False)


if __name__ == "__main__":
    serve(configure(Path(sys.argv[1])))
