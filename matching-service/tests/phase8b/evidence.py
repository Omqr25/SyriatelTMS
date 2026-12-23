"""Anonymous, development-only evidence at the archived threshold."""

from tests.phase8b.comparison import independent_cutoffs


def audit(pool, request, scores, cases, version, language, weights):
    gaps = independent_cutoffs(request, cases)
    rows = []
    roles = request.positions
    for i, candidate in enumerate(request.candidates):
        key = candidate.candidate_id
        card = pool.references[key]
        case = cases[key]
        if card.admissible != case.scores.keys():
            raise ValueError("Reviewed eligibility differs from reference")
        if not card.acceptable:
            continue
        (target,) = card.acceptable
        j = scores.position_ids.index(target)
        pair = request.reviewed_pairs[i * len(roles) + j]
        rules = " ".join(
            f"{r.rule}={r.concept_id or r.reason}" + (f"/{resolution}" if resolution else "")
            for r, resolution in zip(pair.assessment.rules, pair.resolutions, strict=True)
        )
        rows.append(
            {
                "version": version,
                "pool": language,
                "weights": weights,
                "case": f"D{list(pool.references).index(key) + 1:02}",
                "expected": target,
                "rules": rules,
                "seats": roles[j].max_seats,
                "cutoff_gap_units": gaps.get(target),
                "result": case.assigned or case.reason,
                "margin": round(case.scores[target] - 0.45, 7),
                **{k: round(v, 7) for k, v in scores.breakdown(i, j).model_dump().items()},
                "eligible": " ".join(f"{p}={v:.7f}" for p, v in case.scores.items()),
                "qualified": " ".join(case.ranking),
            }
        )
    return rows


def verify_evidence(pools, roles):
    for position in roles:
        if not (
            position.required_skills
            and position.preferred_skills
            and all(any(vector) for _, vector in position.vectors)
        ):
            raise ValueError("Inactive role weight")
    for lang in ("mixed", "en", "ar"):
        structured, documents = pools[lang, "structured"], pools[lang, "parsed"]
        by_key = {c.candidate_id: c for c in structured.candidates}
        for candidate in by_key.values():
            if not all(any(vector) for _, vector in candidate.vectors):
                raise ValueError("Zero candidate facet")
        for candidate in documents.candidates:
            if candidate != by_key[candidate.candidate_id]:
                raise ValueError("Extraction or vectors differ from structured reference")


def combine(rows, pools):
    """Retain both solves but only one copy of identical rankings, scores and evidence."""
    combined = {}
    for row in rows:
        key = tuple(row[k] for k in ("version", "pool", "weights", "case"))
        facts = {k: v for k, v in row.items() if k not in ("path", "result", "cutoff_gap_units")}
        if row["path"] == "structured":
            documents = pools[row["pool"], "parsed"]
            card_id = list(documents.references)[int(row["case"][1:]) - 1]
            combined[key] = {
                **facts,
                "structured": row["result"],
                "gap": row["cutoff_gap_units"],
                "parsed": documents.skipped.get(card_id),
                "parsed_gap": None,
            }
        else:
            record = combined[key]
            if any(record[k] != v for k, v in facts.items()):
                raise ValueError("Structured and parsed evidence differ")
            record.update(parsed=row["result"], parsed_gap=row["cutoff_gap_units"])
    if any(row["parsed"] is None for row in combined.values()):
        raise ValueError("Missing document outcome")
    return list(combined.values())


def vetoes(quality, gates):
    """A failure in any pool vetoes that configuration, regardless of aggregate gains."""
    reasons = []
    for name in ("acceptable_assigned", "correct_nonplacement"):
        hits, total = quality[name][:2]
        if hits != total:
            reasons.append(name)
    if quality["unauthorized_assignments"][0]:
        reasons.append("unauthorized")
    for name in ("false_hard_exclusions", "false_auto_approvals"):
        if gates[name][0]:
            reasons.append(name)
    for name in ("expected_reviews_found", "expected_rules_found"):
        if gates[name][0] != gates[name][1]:
            reasons.append(name)
    return " ".join(reasons)
