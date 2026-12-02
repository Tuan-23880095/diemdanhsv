#!/usr/bin/env python3
"""kiem_hinh.py — vẽ thử mọi hình [[hinh …]] trong một file đề (CSV/JSON/HTML/TXT) bằng Chrome không giao diện,
dùng đúng hinh.js của trang thi. Xuất ảnh PNG từng hình + báo lỗi, để người (hoặc AI kiểu MatPlotAgent) xem lại.

  pip install playwright && playwright install chromium
  python kiem_hinh.py de.csv --ra xem-hinh/
Mã thoát 1 nếu có hình lỗi.
"""
import argparse
import json
import re
import sys
from pathlib import Path

from playwright.sync_api import sync_playwright

TOKEN = re.compile(r"\[\[hinh(?:\s+[a-z]+)?\s*\]\][\s\S]*?\[\[/hinh\]\]")
GOC = Path(__file__).resolve().parent
# hinh.js / vendor: cạnh file này (bộ hinh-de) hoặc trong repo (bdvh: assets/, diemdanhsv: js/ui/)
def _tim(*ung_vien):
    for p in ung_vien:
        if p.exists():
            return p
    return ung_vien[0]
HINH_JS = _tim(GOC / "hinh.js", GOC.parent / "assets" / "hinh.js", GOC.parent / "js" / "ui" / "hinh.js")
VENDOR = _tim(GOC / "vendor", GOC.parent / "vendor" / "jsxgraph", GOC.parent / "js" / "vendor" / "jsxgraph")


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("tep")
    ap.add_argument("--ra", default="xem-hinh")
    x = ap.parse_args()
    van_ban = Path(x.tep).read_text(encoding="utf-8-sig")
    if x.tep.lower().endswith(".json"):
        chuoi = []
        def duyet(o):
            if isinstance(o, str): chuoi.append(o)
            elif isinstance(o, dict): [duyet(v) for v in o.values()]
            elif isinstance(o, list): [duyet(v) for v in o]
        duyet(json.loads(van_ban))
        tokens = [t for c in chuoi for t in TOKEN.findall(c)]
    elif x.tep.lower().endswith(".csv"):
        import csv, io
        tokens = [t for r in csv.reader(io.StringIO(van_ban)) for o in r for t in TOKEN.findall(o)]
    else:
        tokens = TOKEN.findall(van_ban)
    if not tokens:
        print("Không có hình nào."); return
    ra = Path(x.ra); ra.mkdir(parents=True, exist_ok=True)
    loi = 0
    with sync_playwright() as p:
        b = p.chromium.launch()
        pg = b.new_page(device_scale_factor=2)
        # dùng bản JSXGraph cục bộ nếu có (vendor/), tránh phụ thuộc mạng khi kiểm
        vj = VENDOR / "jsxgraphcore.js"
        if vj.exists():
            pg.route("**/jsxgraphcore.js", lambda r: r.fulfill(path=str(vj), content_type="application/javascript"))
            pg.route("**/jsxgraph.css", lambda r: r.fulfill(path=str(VENDOR / "jsxgraph.css"), content_type="text/css"))
        pg.set_content("<html><body style='margin:0;background:#fff'><div id=o style='display:inline-block;padding:8px'></div></body></html>")
        pg.add_script_tag(path=str(HINH_JS))
        for i, t in enumerate(tokens, 1):
            kq = pg.evaluate("""async t => { const o=document.getElementById('o'); await Hinh.chen(o,t);
                await new Promise(r=>setTimeout(r,300));
                const e=o.querySelector('.hinh-loi'); return e? e.textContent : ''; }""", t)
            anh = ra / f"hinh-{i:03d}.png"
            pg.locator("#o").screenshot(path=str(anh))
            trang_thai = "LỖI " + kq if kq else "ok"
            loi += bool(kq)
            print(f"{i:3d}. {trang_thai:<50} {anh}")
        b.close()
    print(f"\n{len(tokens)} hình, {loi} lỗi.")
    sys.exit(1 if loi else 0)


if __name__ == "__main__":
    main()
