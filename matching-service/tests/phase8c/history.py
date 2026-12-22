"""Fingerprint old inputs only. No old split is passed through a matcher."""

import re
import subprocess
from hashlib import sha256
from itertools import chain
from types import ModuleType
from unicodedata import normalize

from tests.phase8 import cohort
from tests.unit.test_golden_eval import _load_parsed_golden_fixture


def tokens(metadata, cv):
    values = [
        *metadata.technical_skills,
        metadata.major,
        metadata.field,
        metadata.additional_info,
        *cv.skills,
        *cv.certifications,
        cv.education_summary,
        cv.projects_summary,
        cv.experience_summary,
    ]
    return frozenset(re.findall(r"\w+", normalize("NFKC", " ".join(values)).casefold()))


def historical():
    path = "matching-service/tests/phase8/cohort.py"
    source = subprocess.check_output(["git", "show", f"84376d310c89942a4537ee87e90cbbe30ab60306:{path}"])
    # Import only the exact archived generator, never code from a supplied path.
    if sha256(source).hexdigest() != "dc35393620354284a3d6691369adcc4e47bc7fec108c5ee556892b46f967aa15":
        raise ValueError("Phase 8 v1 source mismatch")
    original = ModuleType("original")
    exec(compile(source, path, "exec"), original.__dict__)  # noqa: S102 - digest pinned above
    old = {}
    for split in cohort.SPLITS:
        old["v1_" + split] = list(original.cards(split))
        for lang in (None, "en", "ar"):
            old[f"v2_{split}_{lang or 'primary'}"] = list(cohort.cards(split, document_language=lang))
    rows = {name: [tokens(card.metadata, card.truth) for card in cards] for name, cards in old.items()}
    golden = _load_parsed_golden_fixture()
    rows["golden"] = [
        tokens(m, c) for m, c in zip(golden.candidate_metadata, golden.candidate_parsed_cvs, strict=True)
    ]
    return rows, set(chain(*original.SPLITS.values(), *cohort.SPLITS.values()))


def nearest(left, right):
    return max(len(a & b) / len(a | b) for a in left for b in right)


def check(cases):
    from app.schemas.assessment import AssessmentMetadata
    from app.schemas.candidate import ParsedCV

    old, families = historical()
    fresh = {
        case["id"]: [
            tokens(AssessmentMetadata(**v["metadata"]), ParsedCV(**v["parsed_cv"]))
            for v in case["variants"].values()
        ]
        for case in cases
    }
    if len(fresh) != len(cases) or families.intersection(c["family"] for c in cases):
        raise ValueError("Group reuse")
    all_variants = list(chain.from_iterable(fresh.values()))
    scores = {name: nearest(all_variants, records) for name, records in old.items()}
    scores["within_new_distinct_people"] = max(
        nearest(a, b) for i, a in fresh.items() for j, b in fresh.items() if i < j
    )
    if max(scores.values()) >= 0.85:
        raise ValueError(f"Possible duplicate: {scores}")
    return {
        "fingerprints": {name: len(rows) for name, rows in old.items()},
        "method": "NFKC casefolded word set Jaccard on skills, major, field, additional text, certifications, education, projects and experience. No IDs, headings or language labels. Reject >=0.85 and historical project family reuse.",
        "max_jaccard": scores,
        "exact_or_near_matches": 0,
    }
