#!/usr/bin/env python3
"""Sinh tools/td/lop-mau-trac-dia.sql — LỚP MẪU chạy thử môn Trắc địa trên CSDL Hostinger.
Gồm: học phần + lớp "Thực tập Trắc địa – LỚP MẪU (chạy thử)", 4 sinh viên GIẢ (MSSV 99900000xx, không phải người thật),
một buổi học có mã vào lớp TDMU mở 60 ngày, 9 phiếu (từ api/lib/td_phieu.json) và bài nộp mẫu của cả 4 SV cho 9 phiếu
(số đọc sinh ngẫu nhiên có kiểm soát; SV04 cố ý vượt hạn sai để thử chấm).
Chạy lại được nhiều lần (INSERT IGNORE). Gỡ bỏ: tools/td/xoa-lop-mau-trac-dia.sql.
Chạy: python3 tools/td/lop_mau.py"""
import json, math, pathlib, random

ROOT = pathlib.Path(__file__).resolve().parents[2]
PHIEU = json.loads((ROOT / "api/lib/td_phieu.json").read_text(encoding="utf-8"))
CLS, CRS, SES, KEY, CODE = "CLS_TDMAU0001", "CRS_TDMAU0001", "SES_TDMAU0001", "KEY_TDMAU0001", "TDMU"
SV = [("9990000001", "Sinh viên Mẫu 01", "Nhóm 1"), ("9990000002", "Sinh viên Mẫu 02", "Nhóm 1"),
      ("9990000003", "Sinh viên Mẫu 03", "Nhóm 2"), ("9990000004", "Sinh viên Mẫu 04", "Nhóm 2")]

def q(s):  # chuỗi SQL
    return "NULL" if s is None else "'" + str(s).replace("\\", "\\\\").replace("'", "''") + "'"

def dms(deg, dp=0):
    neg = deg < 0; deg = abs(deg); t = round(deg * 3600, dp)
    d = int(t // 3600); m = int((t - d * 3600) // 60); s = t - d * 3600 - m * 60
    return ("-" if neg else "") + f"{d} {m:02d} {s:0{3 + dp if dp else 2}.{dp}f}"

def n360(a): a %= 360; return 0.0 if 360 - a < 1e-9 else a
def n180(a): a = n360(a); return a - 360 if a > 180 else a
def vn(x, d): return f"{x:.{d}f}".replace(".", ",")

def bai(no, i, r):
    """Trả answers cho phiếu `no` của SV thứ i (0..3); r = random.Random riêng."""
    ten, nhom = SV[i][1], SV[i][2]
    tt = [[nhom], [f"{SV[0][1]}, {SV[1][1]}" if i < 2 else f"{SV[2][1]}, {SV[3][1]}"], ["Sáng, nắng nhẹ"], ["Máy kinh vĩ điện tử 5\" / máy thủy bình tự động"]]
    loi = (i == 3)  # SV04 cố ý có lỗi
    A = {"thongtin": tt}
    tdg = [r.choice([1, 2]) for _ in range(5)]
    if no == 1:
        A["caotao"] = [["Ốc cân máy", "Cân bằng máy, đưa bọt thủy vào giữa"], ["Bọt thủy tròn / dài", "Cân sơ bộ / cân chính xác"], ["Ốc hãm, vi động ngang", "Khoá và ngắm chính xác theo phương ngang"], ["Ốc hãm, vi động đứng", "Khoá và ngắm chính xác theo phương đứng"], ["Ống kính, ốc điều quang", "Làm rõ ảnh mục tiêu và màng chữ thập"], ["Bàn độ / màn hình", "Đọc góc bằng, góc đứng"], ["Định tâm quang học", "Đưa tâm máy trùng tâm mốc"]]
        A["thuybinh"] = [["Ốc cân, bọt thủy tròn", "Cân bằng sơ bộ"], ["Bộ tự cân bằng", "Giữ trục ngắm nằm ngang"], ["Vi động ngang", "Ngắm chính xác mia"], ["Ống kính, điều quang", "Làm rõ ảnh mia"], ["Mia", "Đọc chỉ trên, giữa, dưới đến mm"]]
        g = r.uniform(0, 360); m = r.randint(1200, 1800)
        gs = [g + r.uniform(-3, 3) / 3600 for _ in range(3)]; ms = [m + r.choice([-1, 0, 1]) for _ in range(3)]
        A["docthu"] = [[dms(x) for x in gs] + [dms(sum(gs) / 3)], [str(x) for x in ms] + [vn(sum(ms) / 3, 1)]]
    elif no == 2:
        A["quytrinh"] = [["Đã dựng, đế gần ngang"], ["Lệch tâm ~1 cm"], ["Bọt tròn vào giữa"], ["Cân bằng 2 ốc rồi ốc thứ 3"], ["Bọt dài lệch ≤ 1 vạch"], ["Trượt đế, lệch tâm ≤ 1 mm"], ["Đã khoá chặt"]]
        ts = [r.randint(150, 260) if loi else r.randint(95, 170) for _ in range(3)]
        A["thoigian"] = [[str(t), vn(r.uniform(0.5, 1.8), 1), str(r.choice([0, 1]))] for t in ts] + [[vn(sum(ts) / 3, 0), "", ""]]
    elif no == 3:
        rows = []; huong = {}
        for lan, goc0 in ((1, r.uniform(0, 5)), (2, 90 + r.uniform(0, 5))):
            beta = 62.5 + r.uniform(-0.002, 0.002)
            for ten_h, val in (("A", goc0), ("B", goc0 + beta)):
                c2 = r.uniform(-15, 15) / 3600 if not loi else r.uniform(35, 50) / 3600
                T = n360(val + c2 / 2); P = n360(val - c2 / 2 + 180)
                c2s = n180(T - (P + 180)) * 3600; tb = n360(T - c2s / 7200)
                huong[(lan, ten_h)] = tb
                rows.append([dms(T), dms(P), vn(c2s, 0), dms(tb)])
        A["sodo"] = rows
        b1 = n360(huong[(1, "B")] - huong[(1, "A")]); b2 = n360(huong[(2, "B")] - huong[(2, "A")])
        A["ketqua"] = [[dms(b1)], [dms(b2)], [vn(abs(b1 - b2) * 3600, 0)], [dms((b1 + b2) / 2)]]
    elif no == 4:
        mo = r.uniform(-12, 12) / 3600; rows = []
        for z in (85 + r.uniform(0, 2), 88 + r.uniform(0, 1.5), 92 + r.uniform(0, 2)):
            mo_i = mo + (r.uniform(-3, 3) / 3600 if not loi else r.uniform(-30, 30) / 3600)
            T = z + mo_i; P = 360 - z + mo_i
            rows.append([dms(T), dms(P), vn(((T + P - 360) / 2) * 3600, 0), dms((T - P + 360) / 2), dms(90 - (T - P + 360) / 2)])
        A["gocdung"] = rows
        S = r.uniform(25, 45); V = 90 - (88 + 0.6); i_ = r.uniform(1.40, 1.55); l = r.uniform(1.3, 1.7)
        A["chenhcao"] = [[vn(i_, 3)], [vn(l, 3)], [vn(S, 2)], [dms(V)], [vn(S * math.tan(math.radians(V)) + i_ - l, 3)]]
    elif no == 5:
        rows = []; cmp = []
        for k in range(3):
            S0 = r.uniform(20, 60); V = r.uniform(-4, 4); n = S0 / 100 / math.cos(math.radians(V)) ** 2
            giua = r.randint(1300, 1700); res = []
            for _ in range(2):
                nn = n + r.uniform(-0.001, 0.001); tr = giua + nn * 500; du = giua - nn * 500
                gi = giua + (r.choice([-1, 0, 1]) if not loi else r.choice([-4, 4]))
                S = 100 * (round(tr) - round(du)) / 1000 * math.cos(math.radians(V)) ** 2; res.append(S)
                rows.append([str(round(tr)), str(gi), str(round(du)), vn((round(tr) - round(du)) / 1000, 3), dms(V), vn(S, 2)])
            st = sum(res) / 2; th = S0 * (1 + r.uniform(-0.002, 0.002)); d = abs(st - th)
            cmp.append([vn(st, 2), vn(th, 2), vn(d, 3), "1/" + str(round(st / d)) if d else "—"])
        A["luongcu"] = rows; A["sosanh"] = cmp
    elif no == 6:
        a0 = r.randint(1300, 1700); h0 = r.randint(-600, 600); hs = []; rows = []
        for k in range(3):
            dh = k * 120; e = r.choice([-1, 0, 1]) if not loi else r.choice([-4, 0, 4])
            a = a0 + dh; b = a - h0 + e; hs.append(a - b)
            rows.append([str(a), str(b), str(a - b), f"{vn(r.uniform(18, 25), 1)} / {vn(r.uniform(18, 25), 1)}"])
        rows.append(["", "", vn(sum(hs) / 3, 1), ""])
        A["tram"] = rows
        A["kiemtra"] = [[str(max(hs) - min(hs))], [vn(r.uniform(0.2, 1.5), 1)], ["Đạt" if max(hs) - min(hs) <= 3 else "Không đạt, lệch > 3 mm"]]
    elif no in (7, 8):
        r7 = random.Random(1000 + i)  # buổi 7 và 8 dùng chung số liệu tuyến
        h_true = [r7.randint(-900, 900) for _ in range(5)]; h_true.append(-sum(h_true))
        L = [r7.randint(60, 120) for _ in range(6)]
        fh_goal = r7.randint(-12, 12) if not loi else r7.choice([-45, 45])
        err = [0] * 6
        for k in range(abs(fh_goal)): err[k % 6] += 1 if fh_goal > 0 else -1
        h = [t + e for t, e in zip(h_true, err)]
        if no == 7:
            rows = []
            for k in range(6):
                a = r7.randint(1200, 2600) if h[k] < 0 else r7.randint(1200 + h[k], 2900)
                b = a - h[k]
                if b < 200: a += 500; b += 500
                rows.append([f"{'M0' if k == 0 else 'C' + str(k)} – {'M0' if k == 5 else 'C' + str(k + 1)}", str(a), str(b), str(h[k]), str(L[k])])
            rows.append(["", "", "", str(sum(h)), str(sum(L))])
            A["tuyen"] = rows
            Lkm = sum(L) / 1000; fcp = 50 * math.sqrt(Lkm)
            A["khep"] = [[vn(Lkm, 3)], [str(sum(h))], [vn(fcp, 1)], ["Đạt" if abs(sum(h)) <= fcp else "Không đạt, phải đo lại"]]
        else:
            fh = sum(h); v = [round(-fh * x / sum(L)) for x in L]; du = round(-fh) - sum(v); v[L.index(max(L))] += du
            H = [10.0]; rows = [["", "", "", "", "10,000"]]
            for k in range(6):
                H.append(H[-1] + (h[k] + v[k]) / 1000); rows.append([str(h[k]), str(L[k]), str(v[k]), str(h[k] + v[k]), vn(H[-1], 3)])
            rows.append([str(fh), str(sum(L)), str(sum(v)), str(sum(hh + vv for hh, vv in zip(h, v))), vn(H[-1], 3)])
            A["binhsai"] = rows
            A["kiemtra"] = [[str(fh)], [str(sum(v))], [vn(H[-1], 3)], ["Khép đúng về mốc gốc"]]
    elif no == 9:
        t = r.randint(110, 170) if not loi else r.randint(200, 240)
        A["dungmay"] = [[str(t)], [vn(r.uniform(0.5, 1.8), 1)], [str(r.choice([0, 1]))]]
        a0 = r.uniform(0, 3); beta = r.uniform(40, 120); rows = []; tbs = []
        for val in (a0, a0 + beta):
            c2 = r.uniform(-15, 15) / 3600; T = val + c2 / 2; P = val - c2 / 2 + 180
            c2s = n180(T - (P + 180)) * 3600; tb = n360(T - c2s / 7200); tbs.append(tb)
            rows.append([dms(T), dms(P), vn(c2s, 0), dms(tb)])
        rows.append(["", "", "", dms(n360(tbs[1] - tbs[0]))])
        A["goc"] = rows
        a = r.randint(1300, 1700); b = r.randint(1100, 1900)
        A["cao"] = [[str(a), str(b), str(a - b)], ["1612", "1388", vn(22.4, 2)]]
    # câu hỏi: trả lời ngắn, có SV trả lời sơ sài để thử chấm
    for sec in PHIEU[str(no)]["sections"]:
        if sec["type"] == "questions":
            for it in sec["items"]:
                key = PHIEU[str(no)]["answer_key"].get(it["id"], "")
                A[it["id"]] = (key.split(". ")[0] + ".") if loi else key
        if sec["type"] == "self":
            A[sec["id"]] = tdg[:len(sec["items"])]
    # kiểm tra khớp cấu trúc bảng
    for sec in PHIEU[str(no)]["sections"]:
        if sec["type"] == "table":
            rows = A[sec["id"]]
            assert len(rows) == len(sec["rows"]), (no, sec["id"], len(rows), len(sec["rows"]))
            for row in rows: assert len(row) == len(sec["columns"]), (no, sec["id"], row, sec["columns"])
    return A

out = ["-- LỚP MẪU chạy thử môn Thực tập Trắc địa (sinh bởi tools/td/lop_mau.py — KHÔNG sửa tay).",
       "-- Chạy trong phpMyAdmin của CSDL diemdanhsv trên Hostinger. Chạy lại nhiều lần không sao (INSERT IGNORE).",
       "-- Dữ liệu GIẢ: 4 sinh viên MSSV 9990000001–9990000004, không phải người thật. Gỡ: xoa-lop-mau-trac-dia.sql",
       "SET NAMES utf8mb4;",
       "-- Giảng viên phụ trách lớp mẫu: tài khoản giảng viên có tên chứa 'Tuấn' (nếu không có thì lấy ADMIN đầu tiên).",
       "SET @gv := COALESCE((SELECT UserID FROM users WHERE Role IN ('LECTURER','ADMIN') AND FullName LIKE '%Tuấn%' AND Status='ACTIVE' ORDER BY Role='LECTURER' DESC LIMIT 1),",
       "                    (SELECT UserID FROM users WHERE Role='ADMIN' AND Status='ACTIVE' LIMIT 1));",
       f"INSERT IGNORE INTO courses (CourseID, CourseCode, CourseName, Status) VALUES ({q(CRS)}, 'TRDIA-MAU', 'Thực tập Trắc địa', 'ACTIVE');",
       f"INSERT IGNORE INTO classes (ClassID, CourseID, LecturerID, ClassCode, Semester, AcademicYear, Status) SELECT {q(CLS)}, {q(CRS)}, @gv, 'Thực tập Trắc địa – LỚP MẪU (chạy thử)', 'HK2', '2026-2027', 'ACTIVE' FROM DUAL WHERE @gv IS NOT NULL;",
       "SELECT IF(@gv IS NULL, 'LỖI: không tìm thấy tài khoản giảng viên — sửa dòng SET @gv rồi chạy lại', CONCAT('OK — giảng viên lớp mẫu: ', @gv)) AS kiem_tra;"]
for k, (mssv, ten, _) in enumerate(SV, 1):
    sid = f"STU_TDMAU{k:04d}"
    out.append(f"INSERT IGNORE INTO students (StudentID, MSSV, FullName, Email, Status) VALUES ({q(sid)}, {q(mssv)}, {q(ten)}, NULL, 'ACTIVE');")
    out.append(f"INSERT IGNORE INTO enrollments (EnrollmentID, StudentID, ClassID, Status) VALUES ({q(f'ENR_TDMAU{k:04d}')}, {q(sid)}, {q(CLS)}, 'ACTIVE');")
out.append(f"INSERT IGNORE INTO sessions (SessionID, ClassID, SessionNo, `Date`, Content, Status) VALUES ({q(SES)}, {q(CLS)}, 1, CURDATE(), 'Buổi chạy thử lớp mẫu Trắc địa', 'ACTIVE');")
out.append(f"INSERT IGNORE INTO attendance_keys (KeyID, SessionID, Code, StartTime, LateAfter, EndTime, Status, CreatedBy) VALUES ({q(KEY)}, {q(SES)}, {q(CODE)}, NOW(), NOW(), NOW() + INTERVAL 60 DAY, 'OPEN', @gv);")
for no_s, d in PHIEU.items():
    no = int(no_s); d = dict(d); maxA = d.pop("max_attempts", 1); pol = d.pop("score_policy", "BEST"); d.pop("status", None)
    wid = f"WSH_TDMAU{no:04d}"
    out.append(f"INSERT IGNORE INTO khtd_worksheets (WorksheetID, ClassID, No, Title, SchemaJSON, Status, MaxAttempts, ScorePolicy, CreatedBy) VALUES ({q(wid)}, {q(CLS)}, {no}, {q(d['title'])}, {q(json.dumps(d, ensure_ascii=False))}, 'OPEN', {maxA}, {q(pol)}, @gv);")
    for i in range(len(SV)):
        A = bai(no, i, random.Random(no * 100 + i))
        out.append(f"INSERT IGNORE INTO khtd_submissions (SubmissionID, WorksheetID, StudentID, AttemptNo, AnswersJSON, Status, SubmittedAt) VALUES ({q(f'SUB_TDMAU{no:02d}{i + 1:02d}')}, (SELECT WorksheetID FROM khtd_worksheets WHERE ClassID = {q(CLS)} AND No = {no}), {q(f'STU_TDMAU{i + 1:04d}')}, 1, {q(json.dumps(A, ensure_ascii=False))}, 'SUBMITTED', NOW() - INTERVAL {10 - no} DAY);")
(ROOT / "tools/td/lop-mau-trac-dia.sql").write_text("\n".join(out) + "\n", encoding="utf-8")
(ROOT / "tools/td/xoa-lop-mau-trac-dia.sql").write_text("""-- Gỡ LỚP MẪU chạy thử Trắc địa (chỉ xoá các bản ghi có mã TDMAU do lop-mau-trac-dia.sql tạo).
SET NAMES utf8mb4;
DELETE FROM khtd_photos WHERE WorksheetID IN (SELECT WorksheetID FROM khtd_worksheets WHERE ClassID = 'CLS_TDMAU0001');
DELETE FROM khtd_submissions WHERE WorksheetID IN (SELECT WorksheetID FROM khtd_worksheets WHERE ClassID = 'CLS_TDMAU0001');
DELETE FROM khtd_extra_attempts WHERE WorksheetID IN (SELECT WorksheetID FROM khtd_worksheets WHERE ClassID = 'CLS_TDMAU0001');
DELETE FROM khtd_worksheets WHERE ClassID = 'CLS_TDMAU0001';
DELETE FROM attendance WHERE SessionID = 'SES_TDMAU0001';
DELETE FROM attendance_keys WHERE SessionID = 'SES_TDMAU0001';
DELETE FROM sessions WHERE ClassID = 'CLS_TDMAU0001';
DELETE FROM enrollments WHERE ClassID = 'CLS_TDMAU0001';
DELETE FROM students WHERE StudentID LIKE 'STU_TDMAU%';
DELETE FROM classes WHERE ClassID = 'CLS_TDMAU0001';
DELETE FROM courses WHERE CourseID = 'CRS_TDMAU0001';
""", encoding="utf-8")
print("Đã ghi tools/td/lop-mau-trac-dia.sql và xoa-lop-mau-trac-dia.sql")
