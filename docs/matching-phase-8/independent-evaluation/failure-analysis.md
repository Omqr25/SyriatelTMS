# Why the candidate lost recommendations

All numbers below concern the original language mix unless marked paired.
Three-digit IDs are suffixes of `practicum-8c-` in the [case ledger](cases.jsonl).
Each ledger row contains the exact ranked reviewed scores, surviving role IDs,
field discrepancies, both allocations and diagnostic components for the first
and acceptable roles. Component order is skills, academic, practical, required
lexical and preferred lexical. The [manifest](manifest.json) maps role IDs
to titles and people to synthetic projects.

## The largest regression came from missing practical evidence

All 21 candidate top-three misses among 79 rankable documents still had a
correct option in the raw top three. Every one ended with **no recommendation**.
Control lost ten of the same people and recovered all eleven others. Of these
eleven additional misses, ten came from tables and had zero practical
similarity on the leading acceptable role. The other was 048, with intact
fields. A lower numerical threshold did not offset the transfer of weight
away from skills. On these active role facets the score change is 0.10
times practical minus 0.10 times skills.

| ID | Best acceptable role | Skills | Practical | Control ≥.45 | Candidate ≥.425 |
| --- | --- | ---: | ---: | ---: | ---: |
| 002 | tools | .8082 | 0 | .5036 | .4228 |
| 008 | portal | .6979 | 0 | .4802 | .4104 |
| 028 | map | .8395 | 0 | .4737 | .3898 |
| 031 | test | .7820 | 0 | .4717 | .3935 |
| 043 | soc | .6670 | 0 | .4864 | .4197 |
| 048 | rf | .7647 | .3318 | .4588 | .4155 |
| 062 | risk | .7280 | 0 | .4693 | .3965 |
| 070 | release | .7368 | 0 | .4681 | .3944 |
| 072 | load | .7261 | 0 | .4686 | .3960 |
| 080 | ip | .7462 | 0 | .4771 | .4024 |
| 088 | tools | .8096 | 0 | .4976 | .4167 |

The ten common misses comprise eight more tables (010, 015, 017, 056,
067, 071, 085, 091) and two intact files (059 and 073). Even with structured
truth, 059's sparse fiber project scores only .3315 on its first choice,
radio planning. For 073 the storage role outranks the acceptable cloud role
.4048 to .3932. Applicant 048's tunnel handover project scores .4155 on
radio planning even with structured truth. These three failures are distinct
from extraction damage. They call for fresh evidence after any correction.

## Document handling

Of 100 files, all six scans and three short Arabic text documents were
referred for OCR. The latter were 021 (DOCX), 082 and 096 (PDF). The
80-character rule measures text length. A referral alone does not establish
that the file contains only an image. Five referrals were placeable.
They contribute to lost coverage and stay outside ranking. Of the 91 completed
documents, 50 exactly matched all substantive fields including blanks.

| Completed layout | Files with exact fields | Project field missing or changed |
| --- | ---: | ---: |
| Single DOCX | 12/12 | 0/12 |
| Single PDF | 12/15 | 1/15 |
| Column DOCX | 18/18 | 0/18 |
| Column PDF | 0/10 | 10/10 |
| Table DOCX | 0/12 | 12/12 |
| Table PDF | 0/16 | 16/16 |
| Sparse, both formats | 8/8 | 0/8 |

**Reproduced production extraction defect.** Text can pass the length guard
while table boundaries prevent the fallback from reading the fields.
The [DOCX converter](../../../matching-service/app/services/parser.py)
joins cells with a vertical bar. The [fallback](../../../matching-service/app/services/extractor.py)
interprets headings and sections without a reliable label/value mapping
for this representation. Table-form PDF Markdown can also contain separator
rows, emphasis and merged cells. Column reading order is a separate risk.

Reproduce without scoring any exposed applicant, from `matching-service`.

```sh
python - <<'PY'
from tests.unit.test_phase8c import sample
from tests.phase8c.documents import render
from app.services.parser import parse_cv, scrub_pii
from app.services.extractor import extract_with_heading_fallback

for extension, layout in [('docx','single'), ('docx','table'), ('pdf','table'), ('pdf','columns')]:
    case = sample()
    case.update(extension=extension, layout=layout)
    name, data = render(case, 'en')
    text = scrub_pii(parse_cv(data, name).markdown)
    print(extension, layout, repr(text), extract_with_heading_fallback(text))
PY
```

The throwaway DOCX paragraph version recovered Python, Linux and all three
summaries. The table version reported “Experience” and “Wrote adapters for
a test bench” as skills, dropping every summary. PDF table extraction
returned no fields. The simple column PDF control recovered all four present
fields, so layout failure is content-dependent. A changed, present skills
list can include extraneous entries even when the absent-field invention
count is zero.

## Competition and label errors

The limited candidate covered 53/84, with 21 below threshold, five losing to
competition and five awaiting OCR. Control covered 60/84 with ten below,
nine capacity misses and five OCR. IDs 002, 028, 031, 043, 048, 080 and
088 lost their seats at the candidate gate. Applicant 001 gained a data
engineering seat and 058 lost one despite both qualifying. Applicant 083
changed from radio planning to geospatial analysis, both acceptable.

Five ordinary placements in each arm were permitted under mandatory rules
but outside the acceptable sets. Candidate assignments for 013, 036, 076
and 078 become acceptable with ample seats. Control has the same pattern
for 013, 036, 076 and 037. In particular 037 improved from backend to
database administration while 078 moved from database administration to QA.
The fifth, 100, stays on retention data science with either capacity and
either scoring policy. The candidate rates it .6140 versus .5259 for the
acceptable data engineering role. The bilingual two-column PDF lost the
skills and experience fields and changed the project summary. The declared
Python, Pandas and SQL remain available in metadata.
The same first-choice error appears on 100's structured truth. Extraction
loss alone does not explain that ranking. In the ample control, 052 obtained
an unacceptable map role at .4568. Candidate scoring leaves 052 unassigned,
correctly retaining all 16 non-placements. Neither arm assigned 052 under
competition.

## Same people, different language

On structured inputs both candidate pools hit 81/84 at top three, yet six get
a seat only in English and six only in Arabic. All twelve status differences
disappear with ample seats. For example, 012 beats 030 for voice in English
(.5310 vs .5234) and loses in Arabic (.4918 vs .4986). Five ample placements
change role. Four switches stay within acceptable choices (053, 066, 076,
091). Applicant 054 changes from acceptable security work to database
administration. Both limited pools leave 054 unassigned. For the control,
006 and 040 compete for insight in structured English at .531864 and .531873.
Both round to 5,319. Forbidding the selected outcome independently confirms
equal optima for these two. The candidate had no equal-optimum switches in
any pool. Roles that are equally acceptable to the label author can still
have different rounded solver scores.

On documents, 90 people completed both versions and 79 of those had a
reference placement. Short Arabic text led to extra OCR referrals for
021, 065, 082 and 096. Only 096 was placeable. English ranked map first
at .4605. This person is excluded from the matched rank difference but
remains in coverage. Eligibility differed on 0/1,800 jointly assessed pairs.
Among 1,043 jointly eligible edges, 28 cleared the candidate threshold
only in English and four only in Arabic. Twenty of 79 rankable pairs had
two empty lists. Among the 59 remaining, 49 had the same first choice.

These are **all nine** discordant candidate top-three outcomes on matched
documents. Scores are for the indicated acceptable option.

| ID | Role | English | Arabic | Explanation |
| --- | --- | ---: | ---: | --- |
| 006 | insight | .5228 | .3974 | Column PDF, Arabic loses practical text |
| 030 | voice | .5415 | .4086 | Column PDF, Arabic loses practical text |
| 040 | insight | .5061 | .3872 | Column PDF, Arabic loses practical text |
| 066 | feed | .5050 | .3964 | Single PDF, English intact and Arabic loses all fields |
| 068 | handset | .4931 | .3750 | Column PDF, Arabic loses practical text |
| 092 | handset | .5478 | .3893 | Column PDF, Arabic loses practical text |
| 094 | ip | .4993 | .3867 | Single PDF, English intact and Arabic loses all fields |
| 100 | feed | .4930 | .3824 | Column PDF, second in English. Both choose risk first. |
| 043 | soc | .4197 | .4512 | DOCX table, only Arabic qualifies |

The eight English-only hits all have zero Arabic practical similarity and
positive English practical similarity. In several English column files
the remaining text is itself misclassified. A correct hit need not imply
a faithful extraction. For 043 practical evidence is absent on both sides.
Changed English skills give .6670 semantic similarity. The Arabic list
is missing, leaving declared skills with .8041 similarity. Identical
lexical coverage cannot remove that difference.

Twelve limited document statuses switch. Seven English-only placements
(006, 030, 040, 066, 068, 092, 094) and the Arabic-only placement for 043
persist without competition. Four more switches (036 English only, 009,
058 and 087 Arabic only) disappear with ample seats. For 058 the same
.4900 feed score wins only in Arabic because the other applicants change.
Conversely 096 loses in both limited pools and gains only an English seat
with ample capacity. The four limited role changes among 45 joint placements
are 001 (feed → load), 014 (host → release), 076 (soc → host) and 078
(test → store). Only 014 has two acceptable limited outcomes. With ample
seats, 053 and 076 change roles within their acceptable sets.

## Smallest correction and next evidence

Keep production defaults and retire this selection from promotion. Open a
separate development correction for unambiguous heading/value table rows,
with bilingual positive and negative fixtures for merged cells, nested
headings, prose, redaction and missing data. Investigate column reading
order and short text referrals separately on new development examples.
Preserve OCR, mandatory review, alias and seat guards. Do not infer missing
qualifications from the intended job. Recheck the defaults on a newly
sealed set with balanced formats across languages, multiple independent
templates and enough sparse, non-placeable and contested cases. Any new
candidate requires development-only selection and another fresh comparison.
No production correction or retuning occurred here.
