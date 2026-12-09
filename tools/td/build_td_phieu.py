#!/usr/bin/env python3
"""Sinh api/lib/td_phieu.json — 9 phiếu online Thực tập Trắc địa (module phiếu học tập khtd).
Chạy: python3 tools/td/build_td_phieu.py  (sửa nội dung ở đây rồi chạy lại, không sửa tay tệp JSON)."""
import json, pathlib

MON = {"ma": "TĐ", "ten": "Thực tập Trắc địa", "hoc_phan": "Trắc địa (thực hành)", "url": "https://diemdanhsv.com/td/online.html"}
CHAM = {
    "vai_tro": "Bạn là trợ giảng môn Trắc địa (phần thực hành, Khoa Địa chất, Trường ĐH Khoa học Tự nhiên, ĐHQG-HCM), chấm phiếu báo cáo thực hành đo đạc ngoài trời của sinh viên ngành Địa chất.",
    "quy_tac_bang": "Bảng số liệu: mỗi nhóm đo ở trạm và mục tiêu RIÊNG nên KHÔNG so với một đáp số cố định. Hãy TỰ TÍNH LẠI các đại lượng dẫn xuất từ chính số đọc thô sinh viên ghi theo công thức ở 'reference': góc nhập theo độ-phút-giây; 2C = T − (P ± 180°) đưa về (−180°, 180°]; hướng TB = T − 2C/2; góc bằng β = hướng phải − hướng trái đưa về [0°, 360°); MO = (T + P − 360°)/2 với bàn độ thiên đỉnh, V = 90° − Z; S = 100·n·cos²V; h = a(sau) − b(trước); fh = Σh (tuyến khép kín), fcp = 50√L mm. Lệch ≤ 1\" (góc) hoặc ≤ 1 mm (chênh cao) hoặc ≤ 0,5 % (khoảng cách) là đúng; lệch do làm tròn là đúng một phần; sai công thức hoặc nhầm dấu là sai. Kiểm tra tính hợp lý: |2C| thường ≤ 60\", chỉ giữa ≈ (trên + dưới)/2 trong ±2 mm, các lần đo chênh cao lệch nhau ≤ 3–5 mm. Một ô sai kéo theo các ô sau thì chỉ trừ ở ô gốc nếu các bước sau làm đúng phương pháp. Số liệu quá 'đẹp' (2C = 0 mọi hướng, các lần đo trùng tuyệt đối) ghi vào 'sua_bai' để giảng viên kiểm tra.",
    "quy_tac_sua": "Ở 'sua_bai' chỉ rõ ô nào (vd 'Bảng II – Hướng B, cột 2C'), sai thế nào (công thức, đơn vị độ-phút-giây, dấu, làm tròn) và cách tự kiểm lại; không chép nguyên đáp số. Hàng không có ảnh minh chứng thì ghi là thiếu minh chứng (không trừ quá 0,25 điểm mỗi bảng).",
}
INFO = {"id": "thongtin", "type": "table", "title": "Thông tin nhóm thực hành", "columns": ["Nội dung"],
        "rows": ["Nhóm / tổ", "Thành viên cùng đo (họ tên, MSSV)", "Ngày đo, thời tiết", "Loại máy và số hiệu máy"], "photos": False}
ANH = {"photo_label": "Ảnh minh chứng"}

def tbl(id, title, cols, rows, hint=None):
    d = {"id": id, "type": "table", "title": title, "columns": cols, "rows": rows, "photos": bool(hint)}
    if hint: d.update(ANH, photo_hint=hint)
    return d

def q(title, items):
    return {"id": "vandung", "type": "questions", "title": title, "items": [{"id": f"q{i+1}", "text": t} for i, t in enumerate(items)]}

def self_(items):
    return {"id": "tdg", "type": "self", "title": "Tự đánh giá (Chưa / Tạm được / Tự tin)", "items": items}

def phieu(buoi, title, cdr, sections, rubric, key, ref, hints=""):
    return {"title": title, "buoi": buoi, "cdr": cdr, "sections": [INFO] + sections,
            "rubric": {"criteria": [{"id": i, "name": n, "max": m} for i, n, m in rubric]},
            "answer_key": key, "reference": ref, "answer_hints": hints, "mon": MON, "cham": CHAM,
            "max_attempts": 2, "score_policy": "BEST"}

P = {}
P[1] = phieu("Buổi 1", "Giới thiệu máy kinh vĩ và máy thủy bình", "G1.1, G2.1", [
    tbl("caotao", "I. Nhận diện bộ phận máy kinh vĩ", ["Bộ phận (gọi đúng tên)", "Công dụng"],
        ["Ốc cân máy", "Bọt thủy tròn / bọt thủy dài", "Ốc hãm và vi động ngang", "Ốc hãm và vi động đứng", "Ống kính, ốc điều quang, ốc điều ảnh màng chữ thập", "Bàn độ ngang, bàn độ đứng (hoặc màn hình máy điện tử)", "Bộ định tâm quang học / laser"],
        "Chụp máy, khoanh hoặc ghi chú từng bộ phận đã nhận diện."),
    tbl("thuybinh", "II. Nhận diện bộ phận máy thủy bình", ["Bộ phận (gọi đúng tên)", "Công dụng"],
        ["Ốc cân máy và bọt thủy tròn", "Bộ tự cân bằng (compensator) / bọt thủy dài", "Ốc vi động ngang", "Ống kính và ốc điều quang", "Mia và cách đọc chỉ trên, giữa, dưới"],
        "Chụp máy thủy bình và mia, ghi chú bộ phận."),
    tbl("docthu", "III. Đọc thử bàn độ và mia (3 lần đọc tới cùng một mục tiêu)", ["Lần 1", "Lần 2", "Lần 3", "Trung bình"],
        ["Số đọc bàn độ ngang (° ' \")", "Số đọc mia chỉ giữa (mm)"], "Chụp màn hình / ống kính khi đọc số."),
    q("Câu hỏi phân tích – vận dụng", [
        "Phân biệt chức năng ốc hãm và ốc vi động. Vì sao phải khoá ốc hãm trước khi dùng vi động?",
        "Trục ngắm, trục quay (trục đứng) và trục quay ống kính (trục ngang) của máy kinh vĩ phải thoả các điều kiện hình học nào?",
        "Vì sao ba lần đọc mia tới cùng một mục tiêu lại có thể khác nhau vài mm? Nêu ít nhất hai nguyên nhân."]),
    self_(["Gọi đúng tên các bộ phận máy", "Dùng đúng ốc hãm, vi động", "Điều quang rõ màng chữ thập và mục tiêu", "Đọc số bàn độ, đọc mia"])],
    [("caotao", "Nhận diện đúng bộ phận máy kinh vĩ, có ảnh", 3.5), ("thuybinh", "Nhận diện máy thủy bình và mia", 2.5), ("docthu", "Đọc thử hợp lý, trung bình đúng", 2), ("vd", "Câu hỏi vận dụng", 2)],
    {"q1": "Ốc hãm khoá chuyển động thô; ốc vi động chỉ có tác dụng khi đã hãm, dùng để ngắm chính xác. Vặn vi động khi chưa hãm không có tác dụng, vặn hãm khi vi động đã hết hành trình làm hỏng ren.",
     "q2": "Trục bọt thủy dài vuông góc trục đứng; trục ngắm vuông góc trục ngang (sai số 2C); trục ngang vuông góc trục đứng; màng chữ thập đứng thẳng; (máy thủy bình: trục ngắm song song trục bọt thủy dài – sai số i).",
     "q3": "Thị sai do chưa điều quang hết; mia nghiêng hoặc rung; ảnh hưởng chiết quang, khí rung khi nắng; máy lún, chân máy chưa chặt; đọc ước lượng mm khác nhau."},
    "Trung bình = (x1 + x2 + x3)/3. Ba lần đọc mia tới cùng một điểm thường lệch ≤ 2 mm; bàn độ ngang lệch vài giây với máy điện tử, ≤ 30\" với máy quang học.")

P[2] = phieu("Buổi 2", "Cân bằng máy và định tâm", "G1.2, G2.1", [
    tbl("quytrinh", "I. Quy trình dựng máy (ghi thao tác đã làm ở từng bước)", ["Thao tác và kết quả kiểm tra"],
        ["Dựng chân máy sơ bộ trên mốc, mặt đế gần nằm ngang", "Định tâm sơ bộ (dịch chân máy)", "Cân bọt thủy tròn bằng chân máy", "Cân bọt thủy dài bằng 3 ốc cân (quy tắc hai ngón cái)", "Kiểm tra bọt dài khi quay máy 90° và 180°", "Định tâm chính xác (trượt đế máy), kiểm lại bọt thủy", "Khoá chặt, kiểm tra lần cuối"],
        "Chụp bọt thủy tròn, bọt thủy dài và vòng định tâm trên mốc sau khi dựng xong."),
    tbl("thoigian", "II. Ba lần dựng máy liên tiếp", ["Thời gian (giây)", "Độ lệch tâm ước tính (mm)", "Bọt dài lệch khi quay 180° (vạch)"],
        ["Lần 1", "Lần 2", "Lần 3", "Trung bình"], "Ảnh đồng hồ bấm giờ / ảnh mốc qua bộ định tâm."),
    q("Câu hỏi phân tích – vận dụng", [
        "Quy tắc 'hai ngón cái' khi cân bọt thủy dài bằng hai ốc cân là gì? Bọt di chuyển theo chiều ngón nào?",
        "Khi quay máy 180° bọt thủy dài lệch 2 vạch. Nguyên nhân và cách xử lý tại hiện trường (chưa kiểm nghiệm máy) là gì?",
        "Định tâm lệch 5 mm ảnh hưởng thế nào tới góc bằng khi cạnh ngắm dài 20 m và 200 m?"]),
    self_(["Dựng chân máy chắc, đế gần nằm ngang", "Cân bọt thủy tròn và dài", "Định tâm chính xác ≤ 2 mm", "Dựng máy dưới 3 phút"])],
    [("quytrinh", "Quy trình đúng thứ tự, có ảnh minh chứng", 4), ("thoigian", "Ba lần dựng máy, thời gian và độ lệch hợp lý", 2.5), ("vd", "Câu hỏi vận dụng", 3.5)],
    {"q1": "Hai ngón cái vặn hai ốc cân ngược chiều nhau cùng lúc; bọt nước di chuyển theo chiều ngón cái tay trái. Sau đó dùng ốc thứ ba cho hướng vuông góc.",
     "q2": "Trục bọt dài không vuông góc trục đứng. Tại hiện trường: dùng ốc cân đưa bọt về một nửa độ lệch (1 vạch), khi đó trục đứng thẳng đứng; kiểm lại ở các hướng; ghi chú để kiểm nghiệm máy sau.",
     "q3": "Sai số góc do lệch tâm e ≈ e/S (rad): 5 mm/20 m = 2,5·10⁻⁴ rad ≈ 52\"; 5 mm/200 m ≈ 5\". Cạnh ngắn càng phải định tâm kỹ."},
    "Yêu cầu: dựng máy ≤ 180 s; lệch tâm ≤ 2 mm; bọt dài lệch ≤ 1 vạch khi quay 180°. 1 rad = 206 265\".")

P[3] = phieu("Buổi 3", "Đo góc bằng (phương pháp đo đơn, thuận – đảo kính)", "G1.2, G2.2, G3.1", [
    tbl("sodo", "I. Sổ đo góc bằng — trạm O, hướng A (trái) và B (phải)", ["Số đọc thuận kính T (° ' \")", "Số đọc đảo kính P (° ' \")", "2C (\")", "Hướng TB (° ' \")"],
        ["Hướng A – lần đo 1", "Hướng B – lần đo 1", "Hướng A – lần đo 2 (đặt bàn độ lệch 90°)", "Hướng B – lần đo 2"],
        "Chụp màn hình/bàn độ ở mỗi lần đọc thuận, đảo kính."),
    tbl("ketqua", "II. Kết quả góc bằng β = hướng B − hướng A", ["Giá trị (° ' \")"],
        ["β lần đo 1", "β lần đo 2", "Chênh lệch giữa 2 lần (\")", "β trung bình"]),
    q("Câu hỏi phân tích – vận dụng", [
        "2C là gì? Vì sao lấy trung bình thuận – đảo kính thì loại được sai số 2C?",
        "Số đọc thuận kính 359°59'50\", đảo kính 180°00'10\". Tính 2C và hướng trung bình, giải thích cách xử lý khi vắt qua 0°.",
        "Vì sao lần đo thứ hai đặt bàn độ lệch 180°/n (ở đây 90°)?"]),
    self_(["Ngắm chính xác tâm tiêu", "Đọc và ghi sổ độ-phút-giây", "Tính 2C, hướng TB", "Tính β và kiểm tra hạn sai"])],
    [("sodo", "Sổ đo đủ số đọc, 2C và hướng TB tính đúng, có ảnh", 4.5), ("ketqua", "β từng lần và β TB đúng, đạt hạn sai", 3), ("vd", "Câu hỏi vận dụng", 2.5)],
    {"q1": "2C là hai lần sai số trục ngắm không vuông góc trục quay ống kính (sai số chuẩn trực). Ở thuận và đảo kính sai số này có cùng độ lớn, ngược dấu nên trung bình triệt tiêu.",
     "q2": "P + 180° = 360°00'10\" ≡ 0°00'10\"; 2C = 359°59'50\" − 0°00'10\" = −20\" (đưa về ±180°); hướng TB = T − 2C/2 = 0°00'00\". Không được lấy (T+P±180)/2 trực tiếp vì sẽ ra 180°.",
     "q3": "Để số đọc phân bố đều trên bàn độ, giảm ảnh hưởng sai số khắc vạch bàn độ; đồng thời là lần đo độc lập để kiểm tra."},
    "2C = T − (P ± 180°) đưa về (−180°, 180°]; hướng TB = T − 2C/2; β = hướng B − hướng A (+360° nếu âm). Hạn sai: |2C| ≤ 20\" (máy 2\"–5\") hoặc ≤ 60\" (máy quang học 30\"); chênh β giữa 2 lần đo ≤ 2t (t = độ chính xác máy).")

P[4] = phieu("Buổi 4", "Đo góc đứng và chênh cao lượng giác", "G1.2, G2.2, G3.1", [
    tbl("gocdung", "I. Sổ đo góc đứng (bàn độ thiên đỉnh)", ["Thuận kính T (° ' \")", "Đảo kính P (° ' \")", "MO (\")", "Z (° ' \")", "V = 90° − Z"],
        ["Mục tiêu 1 (đỉnh tiêu)", "Mục tiêu 2 (chỉ giữa trên mia)", "Mục tiêu 3"], "Chụp màn hình góc đứng ở thuận và đảo kính."),
    tbl("chenhcao", "II. Chênh cao lượng giác h = S·tanV + i − l", ["Giá trị"],
        ["Chiều cao máy i (m)", "Chỉ giữa l hoặc chiều cao tiêu (m)", "Khoảng cách ngang S (m, thước dây hoặc máy)", "Góc đứng V (° ' \")", "Chênh cao h (m)"], "Ảnh đo chiều cao máy bằng thước."),
    q("Câu hỏi phân tích – vận dụng", [
        "MO là gì? Từ 3 mục tiêu đo được, MO có ổn định không và vì sao phải kiểm tra?",
        "Máy có bàn độ đứng ghi thiên đỉnh: T = 85°00'10\", P = 275°00'10\". Tính MO, Z, V.",
        "Khi nào phải cộng thêm hiệu chỉnh độ cong Trái đất và chiết quang cho chênh cao lượng giác?"]),
    self_(["Đọc góc đứng thuận – đảo kính", "Tính MO, Z, V", "Đo chiều cao máy i", "Tính chênh cao lượng giác"])],
    [("gocdung", "Sổ góc đứng đủ, MO – Z – V tính đúng, MO ổn định", 4.5), ("chenhcao", "Chênh cao lượng giác đúng công thức, có ảnh đo i", 3), ("vd", "Câu hỏi vận dụng", 2.5)],
    {"q1": "MO (sai số chỉ tiêu) là số đọc bàn độ đứng khi trục ngắm nằm ngang lệch khỏi giá trị lý thuyết. MO là hằng số của máy nên các mục tiêu phải cho MO gần bằng nhau (dao động ≤ 2t); MO dao động lớn cho thấy ngắm hoặc đọc sai.",
     "q2": "MO = (T + P − 360°)/2 = (360°00'20\" − 360°)/2 = +10\"; Z = (T − P + 360°)/2 = 85°00'00\"; V = 90° − Z = +5°00'00\".",
     "q3": "Khi cạnh dài (thường S > 300 m): f = 0,42·S²/R ≈ 6,6 mm với S = 300 m; ở thực tập cạnh < 100 m nên bỏ qua."},
    "Bàn độ thiên đỉnh: MO = (T + P − 360°)/2; Z = (T − P + 360°)/2; V = 90° − Z. Máy ghi góc đứng (0° ở nằm ngang): MO = (T + P)/2, V = (T − P)/2 — ghi rõ loại máy. Hạn sai MO dao động ≤ 2t. h = S·tanV + i − l.")

P[5] = phieu("Buổi 5", "Đo khoảng cách bằng chỉ lượng cự", "G1.2, G2.2, G3.1", [
    tbl("luongcu", "I. Sổ đo khoảng cách lượng cự (đọc mia, mm)", ["Chỉ trên (mm)", "Chỉ giữa (mm)", "Chỉ dưới (mm)", "n = trên − dưới (m)", "Góc đứng V", "S = 100·n·cos²V (m)"],
        ["Điểm 1 – thuận", "Điểm 1 – đo lại", "Điểm 2 – thuận", "Điểm 2 – đo lại", "Điểm 3 – thuận", "Điểm 3 – đo lại"],
        "Chụp ảnh mia qua ống kính (thấy 3 chỉ) hoặc ghi chú vị trí."),
    tbl("sosanh", "II. So sánh với thước dây", ["S lượng cự TB (m)", "S thước dây (m)", "ΔS (m)", "1/T = ΔS/S"],
        ["Điểm 1", "Điểm 2", "Điểm 3"], "Ảnh đo thước dây."),
    q("Câu hỏi phân tích – vận dụng", [
        "Vì sao phải kiểm tra chỉ giữa ≈ (chỉ trên + chỉ dưới)/2 trước khi tính khoảng cách?",
        "Chỉ trên 1600, chỉ dưới 1300, V = 10°. Tính S và nêu sai lầm thường gặp khi bỏ qua cos²V.",
        "Độ chính xác đo dài lượng cự khoảng bao nhiêu (1/T)? Khi nào dùng được trong khảo sát địa chất?"]),
    self_(["Đọc 3 chỉ trên mia", "Kiểm tra chỉ giữa", "Tính S có hiệu chỉnh góc đứng", "So sánh thước dây và đánh giá"])],
    [("luongcu", "Sổ lượng cự đúng, kiểm tra chỉ giữa, S tính đúng", 4.5), ("sosanh", "So sánh thước dây, 1/T hợp lý", 3), ("vd", "Câu hỏi vận dụng", 2.5)],
    {"q1": "Để phát hiện đọc nhầm (nhầm dm, đọc sai chỉ): chỉ giữa lệch trung bình hai chỉ quá ±2 mm thì phải đọc lại; đây là kiểm tra nội tại của số đọc.",
     "q2": "n = 0,300 m; S = 100·0,3·cos²10° = 29,10 m (không hiệu chỉnh là 30,00 m, sai 0,9 m ≈ 3 %). Sai lầm: quên cos², dùng cos một lần hoặc nhập V theo độ thập phân sai.",
     "q3": "Khoảng 1/300 – 1/500. Dùng cho đo vẽ chi tiết, định vị điểm lộ, hố khoan, khảo sát sơ bộ; không dùng cho lưới khống chế."},
    "n = (chỉ trên − chỉ dưới)/1000 (m); S = K·n·cos²V, K = 100. Kiểm tra |chỉ giữa − (trên + dưới)/2| ≤ 2 mm. Yêu cầu 1/T ≥ 1/300 so với thước dây.")

P[6] = phieu("Buổi 6", "Đo cao hình học từ giữa (một trạm máy thủy bình)", "G1.2, G2.2, G3.1", [
    tbl("tram", "I. Sổ đo chênh cao một trạm — mia sau A, mia trước B", ["Mia sau a (mm)", "Mia trước b (mm)", "h = a − b (mm)", "Khoảng cách sau / trước (m)"],
        ["Lần 1", "Lần 2 (thay đổi chiều cao máy ≥ 10 cm)", "Lần 3", "Trung bình"],
        "Chụp ảnh mia qua ống kính ở mỗi lần đọc."),
    tbl("kiemtra", "II. Kiểm tra", ["Giá trị"],
        ["Chênh lệch lớn nhất giữa các lần đo (mm)", "Chênh khoảng cách sau − trước (m)", "Kết luận đạt / không đạt và lý do"]),
    q("Câu hỏi phân tích – vận dụng", [
        "Vì sao đặt máy ở giữa hai mia (khoảng cách sau ≈ trước) lại loại được sai số góc i của máy thủy bình?",
        "Đổi chiều cao máy giữa các lần đo nhằm kiểm tra điều gì?",
        "Mia sau 1523, mia trước 1987. Điểm B cao hơn hay thấp hơn A bao nhiêu?"]),
    self_(["Đặt máy cân bằng ở giữa hai mia", "Đọc chỉ giữa chính xác mm", "Tính h và kiểm tra các lần đo", "Ghi sổ đúng mẫu"])],
    [("tram", "Sổ đo đủ 3 lần, h tính đúng, có ảnh", 4.5), ("kiemtra", "Kiểm tra hạn sai và kết luận đúng", 2.5), ("vd", "Câu hỏi vận dụng", 3)],
    {"q1": "Sai số góc i làm số đọc lệch một lượng tỷ lệ với khoảng cách (S·tan i). Khi S_sau = S_trước, hai số đọc lệch như nhau nên h = a − b triệt tiêu sai số này (cả độ cong Trái đất, chiết quang).",
     "q2": "Kiểm tra số đọc độc lập: hai lần cho h gần bằng nhau chứng tỏ không đọc nhầm; phát hiện sai số thô.",
     "q3": "h = 1523 − 1987 = −464 mm: B thấp hơn A 0,464 m."},
    "h = a − b. Hạn sai: các lần đo lệch nhau ≤ 3 mm (máy kỹ thuật); chênh khoảng cách sau – trước ≤ 2 m; khoảng cách máy – mia ≤ 50 m.")

P[7] = phieu("Buổi 7", "Dẫn chuyền độ cao tuyến thủy chuẩn khép kín", "G2.2, G3.1, G4.1", [
    tbl("tuyen", "I. Sổ đo tuyến thủy chuẩn khép kín (xuất phát và kết thúc tại mốc gốc)", ["Điểm sau – trước", "Mia sau a (mm)", "Mia trước b (mm)", "h = a − b (mm)", "Chiều dài đoạn (m)"],
        ["Trạm 1", "Trạm 2", "Trạm 3", "Trạm 4", "Trạm 5", "Trạm 6", "Tổng"],
        "Chụp ảnh mia mỗi trạm, ảnh mốc và điểm chuyển (cóc mia)."),
    tbl("khep", "II. Sai số khép", ["Giá trị"],
        ["Tổng chiều dài tuyến L (km)", "fh = Σh (mm)", "fcp = ±50√L (mm)", "Kết luận |fh| ≤ fcp?"]),
    q("Câu hỏi phân tích – vận dụng", [
        "Vì sao tuyến khép kín lý thuyết có Σh = 0? fh khác 0 do những nguồn sai số nào?",
        "Tuyến dài 0,5 km có fh = +18 mm. Tuyến có đạt yêu cầu thủy chuẩn kỹ thuật không?",
        "Vì sao điểm chuyển phải dùng cóc mia và không được di chuyển mia khi máy chuyển trạm?"]),
    self_(["Bố trí trạm đo và điểm chuyển", "Ghi sổ tuyến liên tục", "Tính fh, fcp", "Phối hợp nhóm"])],
    [("tuyen", "Sổ tuyến đủ trạm, h và tổng đúng, có ảnh", 4.5), ("khep", "fh, fcp tính đúng, kết luận đúng", 2.5), ("vd", "Câu hỏi vận dụng", 3)],
    {"q1": "Đi và về cùng một mốc nên tổng chênh cao lý thuyết bằng 0. fh khác 0 do sai số đọc mia, mia nghiêng, máy/mia lún, sai số góc i khi khoảng cách sau – trước không bằng, chiết quang.",
     "q2": "fcp = 50√0,5 ≈ 35 mm; |fh| = 18 mm ≤ 35 mm → đạt.",
     "q3": "Điểm chuyển là điểm nối hai trạm (đọc trước ở trạm này, đọc sau ở trạm kia). Mia xê dịch hoặc lún làm chênh cao hai trạm không liên kết, tạo sai số không phát hiện được."},
    "fh = Σh (tuyến khép kín); fcp = ±50√L mm (thủy chuẩn kỹ thuật, L km) hoặc ±10√n mm theo số trạm — ghi rõ tiêu chuẩn giảng viên công bố.")

P[8] = phieu("Buổi 8", "Bình sai tuyến thủy chuẩn và tính độ cao", "G2.2, G3.1, G4.1", [
    tbl("binhsai", "I. Bảng bình sai (dùng số liệu Buổi 7)", ["h đo (mm)", "Chiều dài (m)", "Số hiệu chỉnh v (mm)", "h hiệu chỉnh (mm)", "Độ cao H (m)"],
        ["Mốc gốc (H₀ giả định)", "Đoạn 1", "Đoạn 2", "Đoạn 3", "Đoạn 4", "Đoạn 5", "Đoạn 6", "Tổng / kiểm tra"],
        "Ảnh bảng tính Excel hoặc bản tính tay."),
    tbl("kiemtra", "II. Kiểm tra", ["Giá trị"],
        ["fh (mm)", "Σv (mm) — phải bằng −fh", "Độ cao tính về mốc gốc (m) — phải bằng H₀", "Nhận xét"]),
    q("Câu hỏi phân tích – vận dụng", [
        "Nguyên tắc phân phối số hiệu chỉnh v theo chiều dài (hoặc số trạm) là gì? Viết công thức.",
        "Khi làm tròn v đến mm mà Σv ≠ −fh thì xử lý thế nào?",
        "Độ cao các điểm đã bình sai được dùng thế nào trong khảo sát địa chất (vd cao độ miệng hố khoan)?"]),
    self_(["Phân phối số hiệu chỉnh đúng", "Tính độ cao các điểm", "Kiểm tra khép về mốc gốc", "Trình bày bảng tính"])],
    [("binhsai", "Bảng bình sai đúng, v tỷ lệ chiều dài, H đúng", 5), ("kiemtra", "Σv = −fh, khép đúng về H₀", 2), ("vd", "Câu hỏi vận dụng", 3)],
    {"q1": "Sai số tích luỹ tỷ lệ với chiều dài (hoặc số trạm) nên vᵢ = −fh·Lᵢ/ΣL (hoặc −fh·nᵢ/Σn); Σv = −fh.",
     "q2": "Dồn phần dư 1–2 mm vào các đoạn dài nhất (hoặc đoạn có nhiều trạm) để Σv = −fh tuyệt đối.",
     "q3": "Làm cao độ miệng hố khoan, điểm lộ, mực nước ngầm; dựng mặt cắt địa chất; quy đổi độ sâu lớp đất đá về cao độ tuyệt đối."},
    "vᵢ = −fh·Lᵢ/ΣL (làm tròn mm, phần dư dồn đoạn dài nhất); h hiệu chỉnh = h đo + v; Hᵢ = Hᵢ₋₁ + h hiệu chỉnh/1000. Kiểm tra: Σv = −fh, H cuối = H₀.",
    "Giảng viên quy định Buổi 8; nếu lớp học nội dung 'đo vẽ chi tiết' thay vì bình sai thì sửa phiếu này trong tools/td/build_td_phieu.py.")

P[9] = phieu("Buổi 9", "Thi thực hành tổng hợp", "G1.2, G2.2, G3.1, G4.1", [
    tbl("dungmay", "I. Dựng máy (giám khảo ghi thời gian)", ["Kết quả"],
        ["Thời gian dựng máy (giây)", "Lệch tâm (mm)", "Bọt dài khi quay 180° (vạch)"], "Ảnh máy đã dựng trên mốc."),
    tbl("goc", "II. Đo góc bằng một lần đo đủ", ["T (° ' \")", "P (° ' \")", "2C (\")", "Hướng TB"],
        ["Hướng A", "Hướng B", "β = B − A"], "Ảnh số đọc."),
    tbl("cao", "III. Đo chênh cao một trạm và khoảng cách lượng cự", ["Mia sau / chỉ trên (mm)", "Mia trước / chỉ dưới (mm)", "Kết quả"],
        ["Chênh cao h (mm)", "Khoảng cách S tới mia sau (m)"], "Ảnh mia qua ống kính."),
    q("Câu hỏi nhanh", ["Nêu ba sai số chính được loại khi đo thuận – đảo kính và đo cao từ giữa."]),
    self_(["Dựng máy nhanh và chính xác", "Đo góc bằng đạt hạn sai", "Đo cao và khoảng cách đúng"])],
    [("dungmay", "Dựng máy ≤ 180 s, lệch tâm ≤ 2 mm", 3), ("goc", "Góc bằng đúng, 2C đạt hạn sai", 3.5), ("cao", "Chênh cao và khoảng cách đúng", 2.5), ("vd", "Câu hỏi nhanh", 1)],
    {"q1": "Thuận – đảo kính: sai số trục ngắm (2C), sai số trục ngang, sai số lệch tâm bàn độ (và MO với góc đứng). Đo từ giữa: sai số góc i, độ cong Trái đất, chiết quang."},
    "Tiêu chí như các buổi 2, 3, 5, 6. Giảng viên có thể đặt giờ thi và giới hạn lần nộp ở trang quản lý.")

out = pathlib.Path(__file__).resolve().parents[2] / "api" / "lib" / "td_phieu.json"
out.write_text(json.dumps({str(k): v for k, v in P.items()}, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
for k, v in P.items():
    tot = sum(c["max"] for c in v["rubric"]["criteria"]); assert abs(tot - 10) < 1e-9, (k, tot)
    ids = [s["id"] for s in v["sections"]]; assert len(ids) == len(set(ids)), k
print("Đã ghi", out, "—", len(P), "phiếu, mỗi rubric 10 điểm")
