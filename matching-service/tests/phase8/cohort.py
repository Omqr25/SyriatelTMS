"""Synthetic reference cards. No production files or model-derived labels."""

from dataclasses import dataclass
from io import BytesIO

import pymupdf
from docx import Document

from app.schemas.assessment import AssessmentMetadata, AssessmentPosition
from app.schemas.candidate import ParsedCV
from app.schemas.position import PositionEmbedRequest
from app.services.embedder import build_position_vectors

# Freeze whole project families, including all related document variants.
SPLITS = {
    "development": ["billing", "inventory", "routing", "training", "energy", "traffic"],
    "holdout": ["telemetry", "scheduling", "metering", "provisioning"],
}
AR_PROJECTS = [
    "الفوترة",
    "المخزون",
    "التوجيه",
    "التدريب",
    "الطاقة",
    "حركة المرور",
    "القياس عن بعد",
    "الجدولة",
    "العدادات",
    "تجهيز الخدمات",
]
CITIES = ("damascus", "homs", "aleppo", "latakia")
# English and Arabic project descriptions, core skills, preferred skill.
TRACKS = (
    ("Backend services", "خدمات الواجهات البرمجية", ["FastAPI", "PostgreSQL"], "Redis"),
    ("Data analysis", "تحليل البيانات", ["SQL", "Pandas"], "Tableau"),
    ("RF planning", "تخطيط الشبكات الخليوية", ["LTE", "5G"], "MATLAB"),
    ("Cloud infrastructure", "البنية التحتية السحابية", ["Docker", "Linux"], "Terraform"),
    ("Frontend applications", "تطبيقات الموبايل", ["React", "TypeScript"], "Playwright"),
)
PAIRED_TITLES = (
    "خدمات الواجهة الخلفية",
    "تحليل البيانات",
    "تخطيط الترددات الراديوية",
    "البنية التحتية السحابية",
    "تطبيقات الواجهة الأمامية",
)
HEADINGS = {
    "skills": ("Skills", "المهارات"),
    "education_summary": ("Education", "التعليم"),
    "experience_summary": ("Experience", "الخبرة"),
    "projects_summary": ("Projects", "المشاريع"),
    "languages": ("Languages", "اللغات"),
    "certifications": ("Certifications", "الشهادات"),
}


def positions(model):
    result = []
    for city in CITIES:
        for i, (title, arabic, skills, preferred) in enumerate(TRACKS):
            role = PositionEmbedRequest(
                position_id=f"{city}-{i}",
                title=title,
                description=arabic,
                required_skills=skills,
                preferred_skills=[preferred],
                target_majors=["AI" if i == 1 else "Computer Science"],
            )
            result.append(
                AssessmentPosition(
                    **role.model_dump(
                        include={"position_id", "title", "required_skills", "preferred_skills"}
                    ),
                    max_seats=1 if i < 2 else 2,
                    constraints={
                        "allowed_cities": [city],
                        "min_gpa": 70,
                        "required_majors": ["AI"] if i == 1 else [],
                        "must_have_keywords": ["Python"] if i == 0 else [],
                    },
                    vectors=build_position_vectors(role, model),
                )
            )
    return result


@dataclass(frozen=True)
class Card:
    language: str
    metadata: AssessmentMetadata
    truth: ParsedCV
    pdf: bool
    scan: bool
    acceptable: frozenset[str]
    admissible: frozenset[str]
    # Scripted actions keyed by exact position and rule. No implicit approval.
    decisions: dict[tuple[str, str], str]
    concept: str | None

    @property
    def key(self):
        return self.metadata.candidate_id

    def document(self):
        lines = []
        for field, labels in HEADINGS.items():
            value = getattr(self.truth, field)
            if value:
                lines += [
                    labels[self.language == "ar"],
                    ", ".join(value) if isinstance(value, list) else value,
                ]
        if not self.pdf:
            doc = Document()
            for line in lines:
                doc.add_paragraph(line)
            stream = BytesIO()
            doc.save(stream)
            return "cv.docx", stream.getvalue()

        with pymupdf.open() as pdf:
            page = pdf.new_page()
            for n, line in enumerate(lines):
                y = 60 + n * 30
                if line.isascii():
                    page.insert_text((50, y), line, fontsize=11)
                else:
                    page.insert_htmlbox((50, y - 16, 545, y + 10), f'<div dir="rtl">{line}</div>')
            if not self.scan:
                return "cv.pdf", pdf.tobytes()
            with pymupdf.open() as scan:
                scan.new_page().insert_image(page.rect, pixmap=page.get_pixmap())
                return "cv.pdf", scan.tobytes()


def cards(split, *, document_language=None):
    """For paired probes change only document language, retaining application metadata."""
    for batch, project in enumerate(SPLITS["development"] + SPLITS["holdout"]):
        if project not in SPLITS[split]:
            continue
        city = CITIES[batch % 4]
        local = [f"{city}-{i}" for i in range(5)]
        for case in range(10):
            language = (["en"] * 4 + ["ar"] * 3 + ["bilingual"] * 3)[(case + batch) % 10]
            ar = language == "ar"
            # New families rotate responsibilities and document formats independently.
            variant = split == "holdout"
            track = ((3 * case + batch + 1) if variant else (case + 2 * batch)) % 5
            title, arabic, skills, preferred = TRACKS[track]
            major = "الذكاء الاصطناعي" if ar else "A.I."
            unfamiliar = {
                1: "هندسة الأنظمة الذكية" if ar else "Intelligent Systems Engineering",
                2: "هندسة خيالية" if ar else "Invented Degree",
                3: "الذكاء الصناعي" if ar else "Artifical Intelligence",
                4: "ه ن ذ" if ar else "ISE",
            }
            python = "بايثون" if ar else "Python programming language"
            meta = AssessmentMetadata(
                candidate_id=f"{project}-{case}",
                city=city,
                major=unfamiliar.get(case, major),
                technical_skills=[] if case == 5 else [python],
                gpa={6: None, 7: 65, 8: 70}.get(case, 85),
            )
            if document_language:
                language = document_language
                ar = language == "ar"
                arabic = PAIRED_TITLES[track]
            sparse = case == 9
            education = "بكالوريوس هندسة معلوماتية" if ar else "Bachelor of Computer Science"
            experience = (
                f"عملت على تطوير واختبار {arabic} ضمن فريق من المهندسين"
                if ar
                else f"Developed and tested {title} for an engineering team"
            )
            project_text = (
                f"مشروع {AR_PROJECTS[batch]} في مجال {arabic}"
                if ar
                else f"{title} for {project} using {preferred}"
            )
            if variant:
                experience = (
                    f"شاركت في تصميم واختبار {arabic} مع فريق المشروع"
                    if ar
                    else f"Designed and tested {title} with the project team"
                )
                project_text = (
                    f"تطوير {arabic} لدعم مشروع {AR_PROJECTS[batch]}"
                    if ar
                    else f"Implemented {title} to support {project} using {preferred}"
                )
            if document_language:
                education = "بكالوريوس علوم الحاسوب" if ar else "Bachelor of Computer Science"
                project_text = (
                    f"مشروع {AR_PROJECTS[batch]} في مجال {arabic}"
                    if ar
                    else f"Project on {project} in the field of {title}"
                )
            if language == "bilingual":
                education = "بكالوريوس هندسة معلوماتية"
                project_text += f" ضمن مشروع {AR_PROJECTS[batch]}"
            truth = ParsedCV(
                skills=[] if sparse else skills + [preferred],
                education_summary=education,
                projects_summary=project_text,
                experience_summary="" if sparse else experience,
                languages=[("الإنجليزية" if document_language else "العربية") if ar else "English"],
                certifications=[] if sparse else [preferred],
                cv_completeness_score=0.45 if sparse else 1.0,
            )
            # Separate synthetic reference policy, chosen before measuring the resolver.
            admissible = set(local) if case != 7 else set()
            decisions = {}
            if case in unfamiliar:
                decisions[local[1], "required_majors"] = "declined" if case == 2 else "approved"
                if case == 2:
                    admissible.remove(local[1])
            if case == 5:
                decisions[local[0], "must_have_keywords"] = "declined"
                admissible.remove(local[0])
            if case == 6:
                decisions.update({(pid, "min_gpa"): "approved" for pid in local})
            scan = (batch, case) in {(0, 0), (2, 3), (4, 4), (7, 0), (9, 3)}
            yield Card(
                language,
                meta,
                truth,
                scan or case in ((0, 2, 5, 8, 9) if variant else (0, 1, 5, 6, 9)),
                scan,
                frozenset({local[track]} & admissible),
                frozenset(admissible),
                decisions,
                "major.ai" if case in (1, 3, 4) else None,
            )
