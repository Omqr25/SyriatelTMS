"""One physical layout per applicant, shared across the three language pools."""

from html import escape
from io import BytesIO
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo

import pymupdf
from docx import Document
from docx.enum.text import WD_BREAK
from docx.oxml import OxmlElement
from docx.oxml.ns import qn

from tests.phase8.cohort import HEADINGS


def sections(cv, lang):
    for field in (
        "education_summary",
        "projects_summary",
        "skills",
        "experience_summary",
        "certifications",
        "languages",
    ):
        value = cv.get(field)
        if value:
            if isinstance(value, list):
                value = ", ".join(value)
            rtl = any("\u0600" <= c <= "\u06ff" for c in value)
            yield HEADINGS[field][lang == "ar" or (lang == "mixed" and rtl)], value


def word(rows, layout):
    doc = Document()
    table = None
    if layout == "table":
        table = doc.add_table(rows=0, cols=2)
        table.style = "Table Grid"
    if layout == "columns":
        doc.sections[0]._sectPr.find(qn("w:cols")).set(qn("w:num"), "2")
    for index, (title, body) in enumerate(rows):
        if layout == "columns" and index == (len(rows) + 1) // 2:
            doc.add_paragraph().add_run().add_break(WD_BREAK.COLUMN)
        if table is not None:
            cells = table.add_row().cells
            cells[0].text, cells[1].text = title, body
            paragraphs = [c.paragraphs[0] for c in cells]
        else:
            paragraphs = [doc.add_heading(title, level=2), doc.add_paragraph(body)]
        for p in paragraphs:
            if any("\u0600" <= c <= "\u06ff" for c in p.text):
                p._p.get_or_add_pPr().append(OxmlElement("w:bidi"))
    raw, result = BytesIO(), BytesIO()
    doc.save(raw)
    # Normalize ZIP timestamps for repeatable pre-inference byte hashes.
    with ZipFile(raw) as source, ZipFile(result, "w") as target:
        for name in source.namelist():
            target.writestr(ZipInfo(name), source.read(name), compress_type=ZIP_DEFLATED)
    return result.getvalue()


def pdf(rows, layout, rtl):
    with pymupdf.open() as doc:
        page = doc.new_page()
        page.draw_rect((32, 30, 563, 37), fill=(0.11, 0.30, 0.45), color=None)
        for i, row in enumerate(rows):
            col, index = divmod(i, (len(rows) + 1) // 2) if layout == "columns" else (0, i)
            x = 35 + (1 - col if layout == "columns" and rtl else col) * 270
            y = 55 + index * (225 if layout == "columns" else 120)
            width = 250 if layout == "columns" else 525
            boxes = [
                (x, y, x + width, y + 28),
                (x, y + 30, x + width, y + (195 if layout == "columns" else 110)),
            ]
            if layout == "table":
                boxes = [(35, y, 170, y + 100), (170, y, 560, y + 100)]
                if rtl:
                    boxes = [(595 - b, t, 595 - a, u) for a, t, b, u in boxes]
            for j, (box, value) in enumerate(zip(boxes, row, strict=True)):
                if layout == "table":
                    page.draw_rect(box, color=(0.55, 0.65, 0.70))
                direction = "rtl" if any("\u0600" <= c <= "\u06ff" for c in value) else "ltr"
                style = "font-size:11pt" if j else "font-size:13pt;color:#174768;font-weight:bold"
                spare, _ = page.insert_htmlbox(
                    box, f'<div dir="{direction}" style="{style}">{escape(value)}</div>', scale_low=0.65
                )
                if spare < 0:
                    raise ValueError("Document overflow")
        if layout != "scan":
            return doc.tobytes(no_new_id=True, deflate=True, garbage=4)
        with pymupdf.open() as scan:
            scan.new_page().insert_image(page.rect, pixmap=page.get_pixmap(dpi=144))
            return scan.tobytes(no_new_id=True, deflate=True, garbage=4)


def render(case, lang):
    rows = list(sections(case["variants"][lang]["parsed_cv"], lang))
    layout = case["layout"]
    if case["extension"] == "docx":
        return "cv.docx", word(rows, layout)
    return "cv.pdf", pdf(rows, layout, lang == "ar")


def fingerprint(doc):
    """PDF resource IDs vary per process. Pin page pixels and positioned text instead."""
    from hashlib import sha256

    name, data = doc
    if name.endswith(".docx"):
        return sha256(data).hexdigest()
    with pymupdf.open(stream=data, filetype="pdf") as pdf:
        if len(pdf) != 1:
            raise ValueError("Unexpected pages")
        page = pdf[0]
        return sha256(page.get_pixmap(dpi=144).samples + repr(page.get_text("words")).encode()).hexdigest()
