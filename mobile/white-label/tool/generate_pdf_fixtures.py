#!/usr/bin/env python3
"""Generates the PDF fixture corpus the device PDF comparison needs (LIC-3, OI-047).

The three selectable preview engines (`PDF_PREVIEW_ENGINE=syncfusion|native|platform`)
cannot be compared in this container: no device, no emulator, and `pdfx` refuses to
run on a Linux host at all. What *can* be prepared here is the input side of that
comparison, so that whoever holds a phone can execute it in minutes instead of
hunting for documents: a small, reproducible corpus covering each case the owner's
acceptance list names, plus a manifest that says what to look for and what each
engine is expected to do.

Everything is generated from code and from fonts already in this repository
(IBM Plex Sans Arabic, OFL, `assets/fonts/`), so the corpus carries no provenance
question of its own (OI-041). Nothing here is a merchant's document.

Determinism: reportlab runs in `invariant` mode (no creation timestamp, no random
document id) and the page images are rendered by Pillow from fixed inputs, so a
re-run produces byte-identical files. `--check` (the default) recomputes every
digest, page count, encryption flag and image-only verdict and compares them with
`test/fixtures/pdf/index.json`; `--write` regenerates the corpus and the manifest.

    python3 tool/generate_pdf_fixtures.py            # check (CI)
    python3 tool/generate_pdf_fixtures.py --write    # regenerate

Requires Pillow with raqm (Arabic shaping), reportlab and pypdf. Without raqm the
Arabic case would be rendered unshaped, which would make it a misleading fixture,
so the script refuses to write in that case.
"""

from __future__ import annotations

import argparse
import hashlib
import io
import json
import os
import sys

REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT_DIR = os.path.join(REPO, "test", "fixtures", "pdf")
INDEX = os.path.join(OUT_DIR, "index.json")

# A test-only password for one fixture. It protects nothing: the document is
# generated, public and carries no data. It exists so that the one *known*
# limitation of the platform renderer can be observed on a device rather than
# argued about (pdfx forwards a password in Dart and both native sides drop it).
FIXTURE_PASSWORD = "fixture-password"

ARABIC_LINES = [
    "صفحة اختبار لعارض ملفات PDF",
    "هذا نص عربي من اليمين إلى اليسار.",
    "يجب أن تظهر الحروف متصلة وبالترتيب الصحيح.",
    "الأرقام ١٢٣٤٥٦٧٨٩ والأرقام 123456789.",
    "علامات الترقيم: فاصلة، نقطة. سؤال؟",
    "نص مختلط  Arabic and English  في سطر واحد.",
]

LATIN_PARAGRAPH = (
    "This page exists to be looked at on a real device. Scroll it, pinch it, "
    "rotate the phone, and compare what each of the three preview engines does "
    "with the same bytes. The corpus is generated, so nothing here belongs to a "
    "merchant and nothing has to be licensed."
)


def _sha256(path: str) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as fh:
        for chunk in iter(lambda: fh.read(65536), b""):
            h.update(chunk)
    return h.hexdigest()


# --------------------------------------------------------------------------- #
# page images (Pillow): the Arabic and the scanned cases
# --------------------------------------------------------------------------- #

def _arabic_page_image(lines, width=1240, height=1754, scale=1):
    """Renders shaped Arabic text to an image, right-aligned, at ~150 dpi."""
    from PIL import Image, ImageDraw, ImageFont

    font_path = os.path.join(
        REPO, "assets", "fonts", "IBM_Plex_Sans_Arabic", "IBMPlexSansArabic-Regular.ttf"
    )
    if not os.path.exists(font_path):  # the Light weight is the fallback
        font_path = os.path.join(
            REPO, "assets", "fonts", "IBM_Plex_Sans_Arabic", "IBMPlexSansArabic-Light.ttf"
        )
    img = Image.new("RGB", (width, height), "white")
    draw = ImageDraw.Draw(img)
    font = ImageFont.truetype(font_path, 44)
    y = 140
    for line in lines:
        # direction="rtl" + language="ar" makes HarfBuzz/raqm shape and order the
        # run properly; without raqm this would be isolated letters in the wrong
        # order, which is why write() refuses to run without it.
        draw.text((width - 110, y), line, font=font, fill="black",
                  anchor="ra", direction="rtl", language="ar")
        y += 96
    draw.line([(110, y + 30), (width - 110, y + 30)], fill="black", width=3)
    return img


def _scan_page_image(index: int, width=1000, height=1414):
    """A page that looks like a scan: grey background, speckle, slight rotation."""
    from PIL import Image, ImageDraw, ImageFont, ImageFilter

    img = Image.new("L", (width, height), 243)
    draw = ImageDraw.Draw(img)
    font_path = os.path.join(REPO, "assets", "fonts", "ubuntu")
    ttf = None
    if os.path.isdir(font_path):
        for name in sorted(os.listdir(font_path)):
            if name.lower().endswith(".ttf"):
                ttf = os.path.join(font_path, name)
                break
    font = ImageFont.truetype(ttf, 40) if ttf else ImageFont.load_default()
    draw.text((90, 110), f"SCAN PAGE {index}", font=font, fill=40)
    body = [
        "This page has no text layer at all: it is an image,",
        "the way a scanned invoice or prescription arrives.",
        "A viewer that renders it must rasterise the image;",
        "text selection and search cannot work here.",
    ]
    y = 220
    for line in body:
        draw.text((90, y), line, font=font, fill=60)
        y += 64
    # deterministic speckle: a fixed pattern, not random
    for i in range(0, width, 37):
        for j in range(0, height, 53):
            if (i * j + index) % 7 == 0:
                draw.point((i, j), fill=205)
    img = img.rotate(0.7 if index % 2 else -0.5, expand=False, fillcolor=243)
    return img.filter(ImageFilter.GaussianBlur(0.4))


# --------------------------------------------------------------------------- #
# the documents
# --------------------------------------------------------------------------- #

def _canvas(path, encrypt=None):
    from reportlab.pdfgen import canvas
    from reportlab.lib.pagesizes import A4

    return canvas.Canvas(path, pagesize=A4, invariant=1, encrypt=encrypt)


def _text_page(c, title, lines, page_label=None, big=None):
    from reportlab.lib.pagesizes import A4

    width, height = A4
    c.setFont("Helvetica-Bold", 20)
    c.drawString(56, height - 72, title)
    c.setFont("Helvetica", 12)
    y = height - 110
    for line in lines:
        c.drawString(56, y, line)
        y -= 18
    if big is not None:
        c.setFont("Helvetica-Bold", 160)
        c.drawCentredString(width / 2, height / 2 - 60, str(big))
    if page_label:
        c.setFont("Helvetica-Oblique", 9)
        c.drawCentredString(width / 2, 40, page_label)


def _wrap(text, width=84):
    words, line, out = text.split(), "", []
    for w in words:
        if len(line) + len(w) + 1 > width:
            out.append(line)
            line = w
        else:
            line = f"{line} {w}".strip()
    if line:
        out.append(line)
    return out


def _image_pdf(path, images, dpi=150, jpeg=False):
    """Writes image-only pages (no text layer) at the given dpi."""
    from reportlab.lib.utils import ImageReader

    c = _canvas(path)
    for img in images:
        w_pt = img.width * 72.0 / dpi
        h_pt = img.height * 72.0 / dpi
        c.setPageSize((w_pt, h_pt))
        buf = io.BytesIO()
        if jpeg:
            img.convert("L").save(buf, format="JPEG", quality=70, optimize=True)
        else:
            img.save(buf, format="PNG", optimize=True)
        buf.seek(0)
        c.drawImage(ImageReader(buf), 0, 0, width=w_pt, height=h_pt)
        c.showPage()
    c.save()


def build_standard(path):
    c = _canvas(path)
    _text_page(
        c,
        "Standard PDF - one page",
        _wrap(LATIN_PARAGRAPH) + [
            "",
            "Expected: opens immediately, one page, no page controls needed.",
            "Check: the loading indicator disappears and the page is legible.",
        ],
        page_label="standard-1page.pdf - page 1 of 1",
    )
    c.showPage()
    c.save()


def build_multipage(path, pages=12):
    c = _canvas(path)
    for i in range(1, pages + 1):
        _text_page(
            c,
            f"Multipage - page {i} of {pages}",
            _wrap(
                "Use the viewer's own navigation to reach the last page, then jump "
                "back to the first. The big number is the page number, so a wrong "
                "jump is visible without counting."
            ),
            page_label=f"multipage-{pages}.pdf - page {i} of {pages}",
            big=i,
        )
        c.showPage()
    c.save()


def build_large(path, pages=80):
    c = _canvas(path)
    for i in range(1, pages + 1):
        _text_page(
            c,
            f"Long document - page {i} of {pages}",
            _wrap(
                "A longer document, to watch memory and scrolling behaviour while "
                "paging quickly. Nothing on the page matters except that it renders "
                "and that the page number follows the scroll position."
            ),
            page_label=f"large-{pages}page.pdf - page {i} of {pages}",
            big=i,
        )
        c.showPage()
    c.save()


def build_arabic(path):
    img1 = _arabic_page_image(ARABIC_LINES)
    img2 = _arabic_page_image(
        [
            "الصفحة الثانية",
            "تحقق من اتجاه القراءة ومن ترتيب الصفحات.",
            "يجب أن تبدأ القراءة من اليمين.",
        ]
    )
    _image_pdf(path, [img1, img2], dpi=150, jpeg=False)


def build_scanned(path, pages=3):
    _image_pdf(path, [_scan_page_image(i) for i in range(1, pages + 1)], dpi=150, jpeg=True)


def build_password(path):
    from reportlab.lib import pdfencrypt

    enc = pdfencrypt.StandardEncryption(
        userPassword=FIXTURE_PASSWORD,
        ownerPassword=FIXTURE_PASSWORD,
        canPrint=1,
        canModify=0,
        canCopy=1,
        canAnnotate=0,
        strength=128,
    )
    c = _canvas(path, encrypt=enc)
    for i in (1, 2):
        _text_page(
            c,
            f"Password-protected - page {i} of 2",
            _wrap(
                "This document is encrypted with a user password. The password is "
                f"'{FIXTURE_PASSWORD}' and it protects nothing: the file is generated "
                "and public. It exists to make one known limitation observable."
            ) + [
                "",
                "Expected: Syncfusion asks for the password and opens it;",
                "the platform (pdfx) engine fails to open it on Android and iOS,",
                "because the password is forwarded in Dart and dropped natively.",
            ],
            page_label=f"password-user.pdf - page {i} of 2",
        )
        c.showPage()
    c.save()


def build_mixed_sizes(path):
    """Pages of different sizes, which is how real scans and invoices arrive.

    It is also the one documented `pdfx` behaviour with no other way to observe
    it: `PdfControllerPinch` lays every page out at page 1's size and corrects
    a page only when it first scrolls into view, so a mixed-size document
    reflows while the reader scrolls. Syncfusion and flutter_pdfview are
    expected to size each page from the start.
    """
    from reportlab.lib.pagesizes import A3, A4, A5, A6, LETTER, landscape

    sizes = [
        ("A4 portrait", A4),
        ("A5 portrait", A5),
        ("A4 landscape", landscape(A4)),
        ("A3 portrait", A3),
        ("Letter", LETTER),
        ("A6 portrait", A6),
    ]
    c = _canvas(path)
    for i, (name, size) in enumerate(sizes, start=1):
        c.setPageSize(size)
        width, height = size
        c.setFont("Helvetica-Bold", 16)
        c.drawString(36, height - 50, f"Page {i} of {len(sizes)} - {name}")
        c.setFont("Helvetica", 10)
        c.drawString(36, height - 70,
                     f"{int(width)} x {int(height)} points. The page frame below is the page edge.")
        c.rect(18, 18, width - 36, height - 36)
        c.setFont("Helvetica-Bold", min(120, height / 6))
        c.drawCentredString(width / 2, height / 2 - 30, str(i))
        c.showPage()
    c.save()


def build_corrupt(path, source):
    """A valid PDF cut mid-object: the error state, not a missing file."""
    data = open(source, "rb").read()
    with open(path, "wb") as fh:
        fh.write(data[: int(len(data) * 0.55)])


# --------------------------------------------------------------------------- #
# measurement
# --------------------------------------------------------------------------- #

def measure(path):
    """Page count, encryption flag and whether the pages carry a text layer."""
    out = {"bytes": os.path.getsize(path), "sha256": _sha256(path)}
    try:
        from pypdf import PdfReader

        reader = PdfReader(path)
        out["encrypted"] = bool(reader.is_encrypted)
        if reader.is_encrypted:
            # the fixture password is public; opening it proves the encryption is real
            opened = reader.decrypt(FIXTURE_PASSWORD)
            out["password_opens"] = bool(opened)
            out["pages"] = len(reader.pages)
            out["has_text_layer"] = bool((reader.pages[0].extract_text() or "").strip())
        else:
            out["pages"] = len(reader.pages)
            text = "".join((p.extract_text() or "") for p in reader.pages[:3]).strip()
            out["has_text_layer"] = bool(text)
    except Exception as exc:  # a truncated file is supposed to fail here
        out["pages"] = None
        out["encrypted"] = None
        out["has_text_layer"] = None
        out["unreadable"] = type(exc).__name__
    return out


CASES = [
    {
        "name": "standard-1page",
        "file": "standard-1page.pdf",
        "purpose": "a standard, single-page, text-layer document",
        "serves": "DEVICE-SMOKE-TEST check 11 (all three engines open it)",
        "expected": "all three engines render page 1 immediately; no password prompt",
        "build": build_standard,
    },
    {
        "name": "multipage-12",
        "file": "multipage-12.pdf",
        "purpose": "multipage navigation and page-change reporting",
        "serves": "DEVICE-SMOKE-TEST check 11 (page count, jump to last page and back)",
        "expected": "page count 12 in every engine; the page indicator follows the scroll",
        "build": build_multipage,
    },
    {
        "name": "arabic-rtl",
        "file": "arabic-rtl.pdf",
        "purpose": "Arabic / right-to-left content, shaped and ordered correctly",
        "serves": "DEVICE-SMOKE-TEST check 11 and the RTL half of check 3",
        "expected": "letters joined, lines right-aligned, page 1 before page 2; "
                    "no text selection (the pages are images)",
        "build": build_arabic,
    },
    {
        "name": "scanned-3page",
        "file": "scanned-3page.pdf",
        "purpose": "an image-only document, as a scan arrives (no text layer)",
        "serves": "DEVICE-SMOKE-TEST check 11 (scanned documents)",
        "expected": "renders as images in all three engines; search and selection find nothing",
        "build": build_scanned,
    },
    {
        "name": "password-user",
        "file": "password-user.pdf",
        "purpose": "a user-password-protected document (the known platform-engine limit)",
        "serves": "DEVICE-SMOKE-TEST check 11 and OI-047 / D-039",
        "expected": "Syncfusion prompts and opens with the fixture password; the "
                    "platform (pdfx) engine fails to open it on Android and iOS",
        "build": build_password,
    },
    {
        "name": "large-80page",
        "file": "large-80page.pdf",
        "purpose": "a long document, for scrolling and memory behaviour",
        "serves": "DEVICE-SMOKE-TEST check 11 (performance observations)",
        "expected": "fast paging, no crash, no unbounded memory growth while paging",
        "build": build_large,
    },
    {
        "name": "mixed-pages-6",
        "file": "mixed-pages-6.pdf",
        "purpose": "six pages of six different sizes, portrait and landscape",
        "serves": "DEVICE-SMOKE-TEST check 11 (page sizing and reflow while scrolling)",
        "expected": "each page is framed to its own edge from the first draw; "
                    "the platform (pdfx) engine is expected to lay pages out at "
                    "page 1's size and correct them as they scroll into view, "
                    "which is visible as a reflow",
        "build": build_mixed_sizes,
    },
    {
        "name": "corrupt-truncated",
        "file": "corrupt-truncated.pdf",
        "purpose": "a document cut mid-object: the failure state",
        "serves": "DEVICE-SMOKE-TEST check 11 (error and retry state)",
        "expected": "the shell's error state with a retry button; no crash, no blank screen",
        "build": None,  # derived from standard-1page
    },
]


def write_corpus():
    os.makedirs(OUT_DIR, exist_ok=True)
    from PIL import features

    if not features.check("raqm"):
        sys.stderr.write(
            "refusing to write: Pillow has no raqm, so the Arabic page would be "
            "unshaped and the fixture would be misleading\n"
        )
        return 2
    for case in CASES:
        path = os.path.join(OUT_DIR, case["file"])
        if case["build"] is not None:
            case["build"](path)
    build_corrupt(
        os.path.join(OUT_DIR, "corrupt-truncated.pdf"),
        os.path.join(OUT_DIR, "standard-1page.pdf"),
    )
    index = {
        "generator": "tool/generate_pdf_fixtures.py",
        "purpose": "inputs for the on-device comparison of the three PDF preview engines",
        "provenance": "generated in this repository from code and from the OFL "
                      "IBM Plex Sans Arabic font already in assets/fonts/; no "
                      "third-party document and no merchant data",
        "fixture_password": FIXTURE_PASSWORD,
        "fixture_password_note": "a test-only password for password-user.pdf; it "
                                 "protects nothing and is not a credential",
        "cases": [],
    }
    for case in CASES:
        path = os.path.join(OUT_DIR, case["file"])
        row = {k: case[k] for k in ("name", "file", "purpose", "serves", "expected")}
        row.update(measure(path))
        index["cases"].append(row)
    with open(INDEX, "w", encoding="utf-8") as fh:
        json.dump(index, fh, indent=1, ensure_ascii=False, sort_keys=True)
        fh.write("\n")
    total = sum(c["bytes"] for c in index["cases"])
    print(f"wrote {len(index['cases'])} fixtures ({total:,} bytes) and index.json")
    return 0


def check_corpus():
    if not os.path.exists(INDEX):
        sys.stderr.write(f"missing {os.path.relpath(INDEX, REPO)}; run with --write\n")
        return 1
    with open(INDEX, encoding="utf-8") as fh:
        index = json.load(fh)
    problems = []
    for row in index["cases"]:
        path = os.path.join(OUT_DIR, row["file"])
        if not os.path.exists(path):
            problems.append(f"{row['file']}: missing")
            continue
        now = measure(path)
        for key in ("bytes", "sha256", "pages", "encrypted", "has_text_layer"):
            if key in row and row[key] != now.get(key):
                problems.append(f"{row['file']}: {key} is {now.get(key)}, index says {row[key]}")
    if problems:
        sys.stderr.write("PDF fixture corpus is stale:\n")
        for p in problems:
            sys.stderr.write(f"  {p}\n")
        sys.stderr.write("regenerate with: python3 tool/generate_pdf_fixtures.py --write\n")
        return 1
    total = sum(c["bytes"] for c in index["cases"])
    print(f"PDF fixture corpus is current ({len(index['cases'])} cases, {total:,} bytes)")
    return 0


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--write", action="store_true", help="regenerate the corpus")
    args = parser.parse_args(argv)
    return write_corpus() if args.write else check_corpus()


if __name__ == "__main__":
    raise SystemExit(main())
