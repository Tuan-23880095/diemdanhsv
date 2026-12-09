# 09 — KẾ HOẠCH CHẠY THỬ VÀ KIỂM ĐỊNH THANG: Phân hệ OPPM (giai đoạn 4)

Chủ nhiệm: Đinh Quốc Tuấn — Khoa Địa chất, Trường ĐH Khoa học Tự nhiên, ĐHQG-HCM
Ngày lập: 09/12/2026 · Thiết kế: `docs/08` · API: `docs/04` mục 46–49 · CSDL: migration 012–015

> Mục đích: dùng phân hệ OPPM trọn một vòng với **một lớp thật**, thu dữ liệu có đồng ý, và kiểm định thang đánh giá
> (NL1–NL6, KN1–KN6, TD1–TD3, KC1–KC4) trước khi dùng rộng. Phần mềm cho giai đoạn này đã có (tab **Kiểm định thang**
> ở `oppm/gv.html`, khảo sát cuối kỳ, xuất dữ liệu nghiên cứu dạng dài); phần còn lại là việc của người chạy thử.

---

## 1. Câu hỏi cần trả lời

| # | Câu hỏi | Chỉ số (tab Kiểm định thang) | Ngưỡng chấp nhận (gợi ý) |
|---|---|---|---|
| Q1 | Thang NL1–NL6 có nhất quán nội tại không? | Cronbach α trên mức GV, đơn vị = phiếu | α ≥ 0,70 |
| Q2 | Phần kiểm tra tự động của hệ thống có đủ tin để làm gợi ý cho GV? | Kappa trọng số bậc hai hệ thống–GV từng NL; khớp ±1 | κ ≥ 0,60; khớp ±1 ≥ 90% |
| Q3 | Thang KN, TD có nhất quán không? | α KN1–KN4, KN6; α TD1–TD3 | α ≥ 0,70 (TD chỉ 3 mục: ≥ 0,60 chấp nhận tạm) |
| Q4 | Người học tự chấm có lệch so với bạn chấm không? | Độ lệch "tự − bạn", r tự–bạn | lệch ≤ 0,5 mức; r ≥ 0,3 |
| Q5 | Hệ số đóng góp f có phân biệt được mà không quá cực đoan? | Phân bố f, số người chạm sàn/trần | ≤ 20% người chạm sàn hoặc trần |
| Q6 | Các thành phần điểm đo những điều khác nhau? | Ma trận tương quan G, I, C, K, T | không cặp nào r > 0,9 |
| Q7 | Người học có tiến bộ về lập kế hoạch dự án? | Phiếu cá nhân đầu kỳ → cuối kỳ: chênh lệch, d_z, t | d_z ≥ 0,5 (hiệu ứng vừa) |
| Q8 | Câu trắc nghiệm KC có tốt không? | Độ khó p, độ phân biệt r, KR-20 | 0,2 ≤ p ≤ 0,9; r ≥ 0,2 |
| Q9 | Người học thấy công cụ dễ dùng, hữu ích? | SUS trung bình, mức hữu ích U1–U6, câu hỏi mở | SUS ≥ 68 (mức trung bình chung); ≥ 60% đồng ý U1, U2 |

Các ngưỡng là quy ước phổ biến để đọc nhanh. Với lớp nhỏ (n < 30), coi kết quả là **tín hiệu để sửa thang**, không
phải kết luận; báo cáo luôn kèm n.

## 2. Lớp chạy thử đề xuất

- Một lớp có dự án nhóm thật trong 3–4 tuần. Ứng viên phù hợp: **seminar môn Giới thiệu ngành Địa chất**
  (tân sinh viên K2026, các nhóm 4–8 người, tình huống mẫu `SEM-GTN-01`). Có thể thêm một lớp thứ hai để so sánh.
- Cỡ mẫu: tối thiểu 20 người đồng ý nghiên cứu để α và kappa có ý nghĩa tham khảo; 40+ nếu muốn báo cáo.
- Đạo đức: Thỏa thuận tham gia đã có tuỳ chọn **đồng ý dùng dữ liệu ẩn danh cho nghiên cứu**; người không đồng ý
  vẫn học và được chấm bình thường, chỉ không có mặt trong số liệu kiểm định và tệp xuất. Nếu công bố, xin ý kiến
  hội đồng đạo đức/khoa theo quy định của Trường trước khi chạy.

## 3. Lịch chạy (mẫu 4 tuần)

| Thời điểm | Giảng viên | Người học | Dữ liệu sinh ra |
|---|---|---|---|
| Tuần 0 | Ký Cam kết; tạo lớp OPPM, mã lớp; giao KC1–KC4; chia nhóm; giao **phiếu cá nhân đầu kỳ** và dự án nhóm (kỳ 0) | Vào lớp, chấp thuận Thỏa thuận (chọn có/không cho nghiên cứu); làm bài KC; làm phiếu đầu kỳ | KC, Pre |
| Tuần 1 | Duyệt phiếu đầu kỳ, phiếu nhóm kỳ 0; bấm **Mở kỳ 1** | Họp nhóm, ghi biên bản; giao/nhận việc, ghi "tôi đã làm gì"; tự học | NL kỳ 0, KN (nhật ký) |
| Tuần 2 | Duyệt kỳ 1; **Mở kỳ 2** (biến cố) | Báo cáo kỳ 1, xử lý biến cố | NL kỳ 1, KN4 |
| Tuần 3 | Duyệt kỳ 2; giao **phiếu cá nhân cuối kỳ**; **Mở đánh giá chéo**; **Mở khảo sát** | Báo cáo kỳ 2; phiếu cuối kỳ; đánh giá chéo + tự nhìn lại; khảo sát | I, f, KN tự/bạn, SUS |
| Tuần 4 | Chốt KN/TD; Tính điểm; đẩy vào sổ điểm; xem **Kiểm định thang**; xuất dữ liệu dạng dài | Xem kết quả, lời khen/khuyên | Kết quả, tệp nghiên cứu |

Hai phiếu cá nhân đầu/cuối kỳ nên dùng **cùng một tình huống** (vd `TRUNG-BAY-01`) để so sánh được.

## 4. Quy tắc khi chấm (để số liệu kiểm định có ý nghĩa)

1. GV chấm NL theo mô tả mức ở `docs/08` mục 8.1, **xem kết quả hệ thống sau khi đã tự quyết** nếu có thể (giảm
   neo theo gợi ý). Mức mặc định trong biểu mẫu là mức hệ thống — với lớp chạy thử, nên chọn lại từng mức.
2. Chốt KN/TD cho ít nhất KN1, KN2, TD1 của mọi người (có gợi ý hệ thống) để đo đồng thuận hệ thống–GV.
3. Nếu có hai người chấm (GV + trợ giảng), chấm độc lập 10–20% phiếu rồi so (độ tin cậy giữa người chấm) —
   phần mềm chưa có màn hình riêng cho việc này; dùng tệp dạng dài và tính ngoài.
4. Không sửa f bằng tay trong lớp chạy thử trừ khi có lý do ghi rõ (để đo được phân bố f thật).

## 5. Xem trước bằng lớp mô phỏng (CSDL THỬ)

```
php tools/sim_oppm_pilot.php --config=../private/config.test.php [--n=24] [--seed=7]
php tools/sim_oppm_pilot.php --config=../private/config.test.php --clean
```

Sinh lớp `SIM-01` (giảng viên `sim_gv` / `demo123`) đi qua đúng API như người dùng thật; mỗi người học mô phỏng có
một "năng lực ẩn" chi phối mọi hành vi, nên mọi bảng ở tab Kiểm định thang đều có số liệu. **Không phải dữ liệu thật,
không dùng cho báo cáo.** Công cụ từ chối chạy khi cấu hình giống CSDL thật.

## 6. Phân tích sau chạy thử

- Tab **Kiểm định thang**: đọc lần lượt mục 1–5 theo bảng câu hỏi ở mục 1. Ghi lại số liệu cùng n.
- **Xuất dữ liệu nghiên cứu (dạng dài)**: `ma_gia, nhom_gia, loai, tieu_chi, ky, nguon, gia_tri` — một dòng một quan sát
  (NL theo phiếu và nguồn SYS/GV; KN/TD theo nguồn SELF/PEERn/SYS/GV/FINAL; câu KC 0/1; khảo sát; thành phần điểm).
  Phù hợp cho R/Python/JASP: α, ω, phân tích nhân tố khẳng định, mô hình đa tầng (người lồng trong nhóm),
  độ tin cậy giữa người chấm (ICC), Rasch cho câu KC.
- Quyết định sửa thang sau chạy thử:
  - NL có κ thấp → bổ sung kiểm tra tự động hoặc viết lại mô tả mức; NL có phân bố dồn một mức → mô tả mức chưa phân biệt.
  - Câu KC "quá dễ/khó/phân biệt kém" → sửa đáp án nhiễu hoặc thay câu (`api/lib/oppm_seed_exercises.json`, tăng phiên bản).
  - Tự chấm cao hơn bạn > 0,5 mức → giảm trọng số nguồn SELF trong gợi ý, thêm hướng dẫn tự đánh giá.
  - f chạm sàn/trần nhiều → điều chỉnh `peer_min`, `peer_max` trong `WeightsJSON`.
  - SUS < 68 → xem câu hỏi mở O2, ưu tiên sửa giao diện điện thoại.

## 7. Việc sau giai đoạn 4

- Mở rộng cho học sinh (Source `HS`, Thỏa thuận phụ huynh `TT-PHUHUYNH`, thang bậc phổ thông — `docs/08` mục 8.4, 10).
- Màn hình so sánh hai người chấm (độ tin cậy giữa người chấm) nếu lớp chạy thử có trợ giảng.
- Báo cáo kết quả chạy thử (số liệu mục 1, quyết định sửa thang) — lưu kèm gói lưu trữ cuối kỳ của lớp.
