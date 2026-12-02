#!/usr/bin/env python3
"""hinh.py — phía máy sinh đề (PC RTX 3060 hoặc Hostinger) của hệ thống hình cho đề thi online.

Biến mọi nguồn hình thành một đoạn chữ nhúng được vào câu hỏi, để hinh.js trên trang thi vẽ lại:

  python hinh.py goi  hinh.hh  --loai hh      # nén → [[hinh z]]…[[/hinh]] (dán vào CSV/JSON)
  python hinh.py mo   "[[hinh z]]…[[/hinh]]"  # xem lại nội dung gói
  python hinh.py svg  hinh.svg                 # làm sạch SVG (matplotlib, d2, dvisvgm…) rồi nén
  python hinh.py tikz hinh.tex                 # TikZ → SVG bằng latex + dvisvgm (MiKTeX/TeX Live trên PC)
  python hinh.py anh  anh.png                  # ảnh raster (ComfyUI…) → WebP base64 nhỏ gọn
  python hinh.py ai   "Tam giác ABC vuông tại A, AB=3, AC=4, đường cao AH"  # mô tả → ngôn ngữ HH (Ollama hoặc in prompt)

Không cần thư viện ngoài cho goi/mo/svg/ai. tikz cần latex+dvisvgm; anh cần Pillow (tuỳ chọn).
"""
from __future__ import annotations

import argparse
import base64
import io
import json
import re
import shutil
import subprocess
import sys
import tempfile
import urllib.request
import zlib
from pathlib import Path

TOKEN = re.compile(r"\[\[hinh(?:\s+([a-z]+))?\s*\]\]([\s\S]*?)\[\[/hinh\]\]")
LOAI = {"hh", "svg", "jsx", "tikz", "anh"}


# ---------------- gói nhị phân: deflate-raw + base64url (giống CompressionStream('deflate-raw')) -------------
def goi(loai: str, noi_dung: str) -> str:
    if loai not in LOAI:
        raise ValueError(f"loại hình không hợp lệ: {loai}")
    c = zlib.compressobj(9, zlib.DEFLATED, -15)
    z = c.compress(f"{loai}\n{noi_dung}".encode("utf-8")) + c.flush()
    return "[[hinh z]]" + base64.urlsafe_b64encode(z).decode().rstrip("=") + "[[/hinh]]"


def mo(token: str) -> tuple[str, str]:
    m = TOKEN.search(token)
    if not m:
        raise ValueError("không thấy [[hinh …]]…[[/hinh]]")
    loai, body = (m.group(1) or "hh"), m.group(2)
    if loai != "z":
        return loai, body.strip()
    b = re.sub(r"\s+", "", body)
    b += "=" * (-len(b) % 4)
    raw = zlib.decompress(base64.urlsafe_b64decode(b), -15).decode("utf-8")
    loai, _, noi = raw.partition("\n")
    return loai.strip(), noi


def nhung(loai: str, noi_dung: str, nen: bool = True) -> str:
    """Trả về token để nhúng. Nén khi có lợi (SVG dài) hoặc khi nội dung có dấu phẩy/ngoặc kép/xuống dòng (an toàn cho CSV)."""
    tho = f"[[hinh {loai}]]{noi_dung}[[/hinh]]"
    if not nen:
        return tho
    z = goi(loai, noi_dung)
    return z if (len(z) < len(tho) or re.search(r'[,"\n]', noi_dung)) else tho


# ---------------- SVG ----------------
_BO_THE = re.compile(r"<(script|foreignObject|iframe)\b[\s\S]*?</\1\s*>", re.I)
_BO_ON = re.compile(r"\s+on[a-z]+\s*=\s*(\"[^\"]*\"|'[^']*')", re.I)
_BO_HREF = re.compile(r"\s+(xlink:)?href\s*=\s*(\"(?!#|data:image/)[^\"]*\"|'(?!#|data:image/)[^']*')", re.I)


def lam_sach_svg(svg: str) -> str:
    svg = re.sub(r"<\?xml[^>]*\?>|<!DOCTYPE[^>]*>|<!--[\s\S]*?-->", "", svg)
    svg = _BO_THE.sub("", svg)
    svg = _BO_ON.sub("", svg)
    svg = _BO_HREF.sub("", svg)
    svg = re.sub(r">\s+<", "><", svg.strip())
    if not svg.startswith("<svg"):
        raise ValueError("không phải SVG")
    return svg


def svg_tu_matplotlib(fig) -> str:
    """fig: matplotlib Figure → chuỗi SVG gọn (chữ giữ dạng path để in đẹp mọi máy)."""
    buf = io.StringIO()
    fig.savefig(buf, format="svg", bbox_inches="tight")
    return lam_sach_svg(buf.getvalue())


def svg_tu_tikz(tikz: str) -> str:
    """TikZ → SVG bằng latex + dvisvgm (có sẵn trong MiKTeX/TeX Live). Chạy trên PC, không cần TikZJax ở trình duyệt."""
    if not (shutil.which("latex") and shutil.which("dvisvgm")):
        raise RuntimeError("cần latex và dvisvgm (cài MiKTeX trên Windows) — hoặc dùng loại 'tikz' để TikZJax dịch trên trình duyệt")
    if "\\begin{tikzpicture}" not in tikz:
        tikz = "\\begin{tikzpicture}\n" + tikz + "\n\\end{tikzpicture}"
    doc = ("\\documentclass[tikz,border=2pt]{standalone}\n\\usepackage[utf8]{vietnam}\n"
           "\\usetikzlibrary{calc,angles,quotes,arrows.meta}\n\\begin{document}\n" + tikz + "\n\\end{document}\n")
    with tempfile.TemporaryDirectory() as d:
        Path(d, "h.tex").write_text(doc, encoding="utf-8")
        subprocess.run(["latex", "-interaction=nonstopmode", "h.tex"], cwd=d, check=True, capture_output=True)
        subprocess.run(["dvisvgm", "--no-fonts", "--exact-bbox", "h.dvi", "-o", "h.svg"], cwd=d, check=True, capture_output=True)
        return lam_sach_svg(Path(d, "h.svg").read_text(encoding="utf-8"))


# ---------------- ảnh raster ----------------
def anh_base64(duong_dan: str, rong_toi_da: int = 640) -> str:
    p = Path(duong_dan)
    try:
        from PIL import Image  # type: ignore
        im = Image.open(p)
        if im.width > rong_toi_da:
            im = im.resize((rong_toi_da, round(im.height * rong_toi_da / im.width)))
        b = io.BytesIO()
        im.save(b, "WEBP", quality=80)
        return "data:image/webp;base64," + base64.b64encode(b.getvalue()).decode()
    except ImportError:
        mime = {"png": "png", "jpg": "jpeg", "jpeg": "jpeg", "webp": "webp", "gif": "gif"}[p.suffix.lower().lstrip(".")]
        return f"data:image/{mime};base64," + base64.b64encode(p.read_bytes()).decode()


# ---------------- AI: mô tả bằng lời → ngôn ngữ HH ----------------
PROMPT_HH = """Bạn chuyển mô tả hình học/đồ thị thành NGÔN NGỮ HH (mỗi lệnh một dòng). Chỉ in mã HH, không giải thích.
Lệnh:
A=(x,y) | S=(x,y,z)   định nghĩa điểm (3D tự chiếu xiên; trục y là chiều sâu); _P=(x,y) điểm phụ, không ghi tên
diem A B | ten A B    chấm+tên | chỉ tên
doan A B [dut]        đoạn thẳng (dut = nét đứt, dùng cho cạnh khuất)
duong A B C           gấp khúc     | dagiac A B C [to] đa giác (to = tô nhạt)
vecto A B             | tron O r  hoặc  tron O A
vuong A H B           ký hiệu góc vuông tại H
goc B A C "α"         cung góc tại A | canh A B "3 cm" ghi độ dài
chu x y "chữ"         | truc [luoi]  hệ trục Oxy
ham y=x^2-2x-3 -2 4   đồ thị trên [-2;4] (biểu thức KHÔNG có dấu cách)
cot "A"=3 "B"=5 "Tiêu đề"   biểu đồ cột
Màu/kiểu cuối lệnh: dut day to do xanh luc cam tim xam
Quy tắc: tự tính toạ độ đúng số liệu (độ dài, góc vuông, trung điểm, chân đường cao); cạnh khuất của hình không gian dùng dut;
không thêm dữ kiện ngoài mô tả; không ghi đáp án lên hình.

Ví dụ: "Tam giác ABC vuông tại A, AB=3, AC=4"
A=(0,0)
B=(3,0)
C=(0,4)
dagiac A B C
vuong B A C
canh A B "3"
canh A C "4"

Mô tả: {mo_ta}
"""


def hh_tu_mo_ta(mo_ta: str, model: str = "qwen2.5:14b", ollama: str = "http://localhost:11434") -> str:
    """Gọi Ollama trên máy nhà (RTX 3060). Không có Ollama → ném lỗi, kèm prompt để dán cho Claude/Gemini."""
    body = json.dumps({"model": model, "prompt": PROMPT_HH.format(mo_ta=mo_ta), "stream": False,
                       "options": {"temperature": 0.1}}).encode()
    req = urllib.request.Request(ollama + "/api/generate", body, {"Content-Type": "application/json"})
    with urllib.request.urlopen(req, timeout=180) as r:
        txt = json.loads(r.read())["response"]
    txt = re.sub(r"^```[a-z]*\n|```$", "", txt.strip(), flags=re.M).strip()
    return txt


# ---------------- quét một đề: liệt kê/kiểm mọi hình ----------------
def liet_ke(van_ban: str):
    for m in TOKEN.finditer(van_ban):
        yield mo(m.group(0))


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sp = ap.add_subparsers(dest="lenh", required=True)
    a = sp.add_parser("goi"); a.add_argument("tep"); a.add_argument("--loai", default="hh")
    a = sp.add_parser("mo"); a.add_argument("token")
    a = sp.add_parser("svg"); a.add_argument("tep")
    a = sp.add_parser("tikz"); a.add_argument("tep")
    a = sp.add_parser("anh"); a.add_argument("tep"); a.add_argument("--rong", type=int, default=640)
    a = sp.add_parser("ai"); a.add_argument("mo_ta"); a.add_argument("--model", default="qwen2.5:14b")
    a.add_argument("--prompt", action="store_true", help="chỉ in prompt (dán cho Claude/Gemini)")
    x = ap.parse_args(argv)

    if x.lenh == "goi":
        print(goi(x.loai, Path(x.tep).read_text(encoding="utf-8")))
    elif x.lenh == "mo":
        loai, noi = mo(x.token)
        print(f"# loại: {loai}\n{noi}")
    elif x.lenh == "svg":
        print(nhung("svg", lam_sach_svg(Path(x.tep).read_text(encoding="utf-8"))))
    elif x.lenh == "tikz":
        print(nhung("svg", svg_tu_tikz(Path(x.tep).read_text(encoding="utf-8"))))
    elif x.lenh == "anh":
        print(f"[[hinh anh]]{anh_base64(x.tep, x.rong)}[[/hinh]]")
    elif x.lenh == "ai":
        if x.prompt:
            print(PROMPT_HH.format(mo_ta=x.mo_ta)); return
        try:
            hh = hh_tu_mo_ta(x.mo_ta, x.model)
        except Exception as e:  # noqa: BLE001
            print(f"# Không gọi được Ollama ({e}). Dán prompt sau cho Claude/Gemini:\n", file=sys.stderr)
            print(PROMPT_HH.format(mo_ta=x.mo_ta)); return
        print(hh, "\n\n# token:", nhung("hh", hh), sep="\n")


if __name__ == "__main__":
    main()
