#!/usr/bin/env python3
"""Build docs/Ward_Manager_User_Guide.pdf from docs/guide_src/guide.html.

Usage:  python3 docs/guide_src/build.py [output.pdf]
Needs:  PyMuPDF (pip install pymupdf) and Pillow.

Why PyMuPDF and not a browser's print-to-PDF: headless Chrome/Brave hangs on
some Macs. MuPDF's HTML engine is simpler, so this script:
  * uses its own print CSS (no flexbox, CSS variables or @page rules),
  * turns the "flow" boxes into a table and figures into sized images,
  * starts every <section class="chapter"> on a new page (and splits at <div class="pagebreak">),
  * draws the cover, contents (with page numbers), page footers and bookmarks,
  * removes stray table-header fills MuPDF sometimes paints on the next page.
"""
import io
import os
import re
import sys

import fitz  # PyMuPDF
from PIL import Image

HERE = os.path.dirname(os.path.abspath(__file__)) + os.sep
OUT = sys.argv[1] if len(sys.argv) > 1 else os.path.join(HERE, '..', 'Ward_Manager_User_Guide.pdf')
COVER_LINE = 'Screenshots use a sample ward with fictional members.  ·  January 2027'

NAVY, ACC, INK, MUTED, LINE, SOFT = '#14213a', '#2f5d8a', '#1f2733', '#5b6676', '#dfe4ea', '#f3f6f9'
CSS = f'''
body {{ font-family: sans-serif; color:{INK}; font-size:10.5pt; line-height:1.45; }}
h2 {{ font-size:20pt; color:{NAVY}; margin:0 0 4pt 0; padding-bottom:4pt; border-bottom:2.5pt solid {NAVY}; }}
h2 span.num {{ color:{ACC}; }}
h3 {{ font-size:13pt; color:{NAVY}; margin:14pt 0 4pt 0; }}
h4 {{ font-size:11pt; margin:10pt 0 3pt 0; }}
p {{ margin:4pt 0 6pt 0; }}
p.lead {{ font-size:11.5pt; color:{MUTED}; margin-bottom:8pt; }}
ul, ol {{ margin:4pt 0 8pt 0; padding-left:18pt; }}
li {{ margin:2pt 0; }}
span.ui {{ font-weight:bold; background-color:#eef2f6; color:#111820; }}
p.cap {{ font-size:9pt; color:{MUTED}; text-align:center; margin-top:3pt; margin-bottom:10pt; }}
div.tip, div.note, div.warn {{ padding:6pt 9pt; margin:8pt 0 10pt 0; font-size:10pt; }}
div.tip {{ background-color:#eaf5ec; border-left:3pt solid #3f8f4f; }}
div.note {{ background-color:#eef3f9; border-left:3pt solid {ACC}; }}
div.warn {{ background-color:#fdf4e3; border-left:3pt solid #c98a12; }}
b.l {{ display:block; font-size:8.5pt; text-transform:uppercase; }}
div.tip b.l {{ color:#2f6e3c; }} div.note b.l {{ color:{ACC}; }} div.warn b.l {{ color:#9a6a0b; }}
table.t {{ width:100%; border-collapse:collapse; margin:6pt 0 10pt 0; font-size:9.5pt; }}
table.t td.h {{ background-color:{NAVY}; color:white; text-align:left; padding:4pt 6pt; font-weight:bold; }}
table.t td {{ border-bottom:0.75pt solid {LINE}; padding:4pt 6pt; vertical-align:top; }}
tr.alt td {{ background-color:{SOFT}; }}
td.yes {{ color:#2f7a3e; font-weight:bold; }} td.no {{ color:#b23b3b; font-weight:bold; }}
table.flow {{ width:100%; margin:6pt 0 10pt 0; border-collapse:separate; }}
table.flow td {{ background-color:{SOFT}; border:0.75pt solid {LINE}; padding:5pt 4pt; text-align:center; font-size:8.8pt; width:20%; }}
table.flow b {{ color:{NAVY}; font-size:9.5pt; }}
'''
TOC_NOTE = ('<b class="l">About this guide</b>It is written for users with <b>full access</b> (the Bishop role). '
            'Counselors and leaders see the same app with a few pages and details hidden. Section 13 lists exactly '
            'what each role can do. Every name in the screenshots is fictional.')

# Image width as a fraction of the 504pt text width.
CONTENT_W = 504
CLASS_FRAC = {'narrow': 0.62, 'phone': 0.27}
IMAGE_FRAC = {  # per-image overrides, tuned so boxes and tables don't split across pages
    '01_login.jpg': 0.8, '18_admin_menu.jpg': 0.5, '25_change_password.jpg': 0.5,
    '16_interview_history.jpg': 0.52, '23_add_user.jpg': 0.6, '27_add_member.jpg': 0.8,
}


def prepare(body):
    # "flow" boxes -> one-row table
    def flow(m):
        cells = re.findall(r'<div><b>(.*?)</b>(.*?)</div>', m.group(1))
        return '<table class="flow"><tr>' + ''.join(f'<td><b>{a}</b><br>{b}</td>' for a, b in cells) + '</tr></table>'
    body = re.sub(r'<div class="flow">(.*?)</div>\s*(?=<h3)', flow, body, flags=re.S)
    body = body.replace('<ol class="steps">', '<ol>')

    # header cells as styled <td> (MuPDF misplaces <th> fills), zebra rows
    body = re.sub(r'<th( style="[^"]*")?>', lambda m: '<td class="h"' + (m.group(1) or '') + '>', body).replace('</th>', '</td>')

    def zebra(m):
        out, n = [], 0
        for r in re.split(r'(?=<tr>)', m.group(0)):
            if r.startswith('<tr>') and 'class="h"' not in r:
                n += 1
                if n % 2 == 0:
                    r = r.replace('<tr>', '<tr class="alt">', 1)
            out.append(r)
        return ''.join(out)
    body = re.sub(r'<table class="t">.*?</table>', zebra, body, flags=re.S)

    # figures -> centred image with explicit size + caption paragraph
    def fig(m):
        cls, src, cap = (m.group(1) or '').strip(), m.group(2), m.group(3)
        w, h = Image.open(HERE + src).size
        frac = IMAGE_FRAC.get(os.path.basename(src), CLASS_FRAC.get(cls, 1.0))
        iw = CONTENT_W * frac
        return (f'<div style="text-align:center;margin-top:8pt"><img src="{src}" width="{iw:.0f}" '
                f'height="{iw * h / w:.0f}"></div><p class="cap">{cap}</p>')
    body = re.sub(r'<figure(?: class="([a-z ]+)")?>\s*<img src="([^"]+)"[^>]*>\s*<figcaption>(.*?)</figcaption>\s*</figure>',
                  fig, body, flags=re.S)

    # space between chapter number and title
    return re.sub(r'(<span class="num">\d+)</span>', r'\1&nbsp;&nbsp;</span>', body)


def main():
    html = open(HERE + 'guide.html', encoding='utf-8').read()
    body = prepare(re.search(r'<body>(.*)</body>', html, re.S).group(1))
    chapters = re.findall(r'<section class="chapter" id="(c\d+)">(.*?)</section>', body, re.S)
    titles = [(cid, re.sub(r'<.*?>', '', re.search(r'<h2><span class="num">\d+(?:&nbsp;)*</span>(.*?)</h2>', c).group(1)))
              for cid, c in chapters]

    W, H = fitz.paper_size('letter')
    where = fitz.Rect(54, 50, W - 54, H - 58)
    arch = fitz.Archive(HERE)

    def render(doc, chunk):
        bio = io.BytesIO()
        wr = fitz.DocumentWriter(bio)
        st = fitz.Story(chunk, user_css=CSS, archive=arch)
        more = 1
        while more:
            dev = wr.begin_page(fitz.Rect(0, 0, W, H))
            more, _ = st.place(where)
            st.draw(dev)
            wr.end_page()
        wr.close()
        start = len(doc)
        doc.insert_pdf(fitz.open('pdf', bio.getvalue()))
        return start

    def build(toc_pages):
        doc = fitz.open()
        pg = doc.new_page(width=W, height=H)  # cover
        pg.draw_rect(pg.rect, color=None, fill=(0x14 / 255, 0x21 / 255, 0x3a / 255))
        pg.insert_text((65, 130), 'USER GUIDE', fontsize=11, fontname='helv', color=(0.62, 0.71, 0.82))
        pg.insert_text((62, 190), 'Ward Manager', fontsize=46, fontname='hebo', color=(1, 1, 1))
        pg.insert_textbox(fitz.Rect(65, 210, W - 65, 280),
                          'A complete guide for bishops and other users with full access: callings, releases, '
                          'youth interviews, membership and users.', fontsize=14, fontname='helv', color=(0.84, 0.89, 0.94))
        r = fitz.Rect(65, 330, W - 65, 330 + (W - 130) * 720 / 1152)
        pg.draw_rect(r + (-1, -1, 1, 1), color=(0.3, 0.38, 0.5), width=1)
        pg.insert_image(r, filename=HERE + 'img/02_dashboard.jpg')
        pg.insert_text((65, H - 50), COVER_LINE, fontsize=9.5, fontname='helv', color=(0.62, 0.71, 0.82))

        cell = 'padding:4.5pt 2pt;border-bottom:0.6pt dotted #c9d1db'
        rows = ''.join(f'<tr><td style="{cell};width:26pt;color:{ACC};font-weight:bold">{i + 1}</td>'
                       f'<td style="{cell}">{t}</td>'
                       f'<td style="{cell};text-align:right;color:{MUTED}">{toc_pages.get(cid, "")}</td></tr>'
                       for i, (cid, t) in enumerate(titles))
        render(doc, f'<h2>Contents</h2><table style="width:100%;font-size:11pt;border-collapse:collapse">{rows}</table>'
                    f'<div class="note" style="margin-top:14pt">{TOC_NOTE}</div>')
        starts = {}
        for cid, c in chapters:
            parts = c.split('<div class="pagebreak"></div>')
            starts[cid] = render(doc, parts[0]) + 1
            for part in parts[1:]:
                render(doc, part)
        return doc, starts

    doc, starts = build({})
    doc, starts2 = build(starts)  # second pass fills in contents page numbers
    assert starts == starts2, 'contents changed the page count'

    # MuPDF Story sometimes repaints a table's cell fills on a following page. Remove any
    # filled box with no text on it, and any dark box that doesn't carry white (header) text.
    for i, pg in enumerate(doc):
        if i < 2:
            continue
        words = pg.get_text('words')
        spans = [sp for bl in pg.get_text('dict')['blocks'] for ln in bl.get('lines', []) for sp in ln['spans']]
        n = 0
        for d in pg.get_drawings():
            f, r = d.get('fill'), d['rect']
            if not f or min(f) > 0.99 or r.height <= 3 or r.width < 20:
                continue
            if max(f) < 0.4:
                if any(fitz.Rect(sp['bbox']).intersects(r) and sp['color'] == 0xffffff for sp in spans):
                    continue
            elif any(fitz.Rect(w[:4]).intersects(r) for w in words):
                continue
            pg.add_redact_annot(r, fill=False)
            n += 1
        if n:
            pg.apply_redactions(images=fitz.PDF_REDACT_IMAGE_NONE,
                                graphics=fitz.PDF_REDACT_LINE_ART_REMOVE_IF_COVERED,
                                text=fitz.PDF_REDACT_TEXT_NONE)

    for i, pg in enumerate(doc):
        if i >= 2:
            pg.insert_textbox(fitz.Rect(0, H - 38, W, H - 20), f'Ward Manager User Guide  ·  {i + 1}',
                              fontsize=8.5, fontname='helv', color=(0.54, 0.58, 0.64), align=1)
    doc.set_toc([[1, 'Cover', 1], [1, 'Contents', 2]] +
                [[1, f'{n + 1}. {t}', starts[cid]] for n, (cid, t) in enumerate(titles)])
    doc.set_metadata({'title': 'Ward Manager User Guide', 'subject': 'How to use Ward Manager', 'creator': 'Ward Manager'})
    doc.save(OUT, garbage=4, deflate=True)
    print(f'{OUT}: {len(doc)} pages; chapters start on', starts)


if __name__ == '__main__':
    main()
