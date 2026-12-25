# 08 — THIẾT KẾ: Phân hệ thực hành quản lý dự án trên một trang (OPPM)

Chủ nhiệm: Đinh Quốc Tuấn — Khoa Địa chất, Trường ĐH Khoa học Tự nhiên, ĐHQG-HCM
Ngày chốt bản này: 09/12/2026 · Tóm tắt trong `docs/01` PHẦN K · CSDL: `db/migrations/012-oppm.sql` (26 bảng `oppm_*`) + `013-oppm-gd2.sql` (27 bảng) + `014-oppm-gd3.sql` + `015-oppm-gd4.sql`

> Giai đoạn 0 (thiết kế, CSDL) và giai đoạn 1 (bài tập KC1–KC4 chấm online, Thỏa thuận/Cam kết, nhật ký — hợp đồng API
> ở docs/04 mục 46) đã làm. Giai đoạn 2 (dự án theo tình huống, phiếu OPPM theo kỳ, biến cố, họp nhóm, tự học, sổ minh chứng
> từng nhiệm vụ — docs/04 mục 47, migration 013) đã làm. Giai đoạn 3 (GV duyệt phiếu NL1–NL6, đánh giá chéo WebPA + tự nhìn lại,
> gợi ý KN/TD từ nhật ký, tổng hợp điểm, đẩy vào sổ điểm, CSV ẩn danh — docs/04 mục 48, migration 014) đã làm. Giai đoạn 4:
> công cụ khảo sát, kiểm định thang, dữ liệu nghiên cứu, lớp mô phỏng đã có (docs/04 mục 49, migration 015); kế hoạch
> chạy thử với lớp thật ở **docs/09**.

---

## 1. Mục đích

Sinh viên (sau này cả học sinh) **rèn bộ kỹ năng cơ bản** qua bài tập chấm online, rồi **thực hành lập và vận hành
một phiếu OPPM** cho dự án mô phỏng hoặc dự án thật, theo nhóm và cá nhân. **Mọi hoạt động được lưu vết** và là
căn cứ để:

1. Chấm điểm **cá nhân và nhóm cùng lúc**, đưa thẳng vào sổ điểm của lớp (và CLO nếu lớp dùng).
2. Đánh giá **năng lực quản lý dự án, kỹ năng làm việc nhóm, kỹ năng tự học, bộ kỹ năng cơ bản và thái độ**.
3. Đo **mức tiến bộ** (phiếu cá nhân đầu kỳ – cuối kỳ) phục vụ nghiên cứu giáo dục, với người học đã đồng ý.

Người học dùng **tài khoản điểm danh sẵn có** (MSSV, lớp, nhóm trong diemdanhsv), không tạo tài khoản mới.

## 2. Khung OPPM dùng trong phân hệ

Theo C. A. Campbell, *The One-Page Project Manager* (Wiley). Phiếu truyền thống có 5 phần cốt lõi,
dựng qua 12 bước và cập nhật qua 5 bước báo cáo:

| Phần | Trên phiếu | Bảng / trường lưu |
|---|---|---|
| Mục tiêu | Mục tiêu đo được; tách **mục tiêu đề tài** (chuyên môn) và **mục tiêu kỹ năng** | `oppm_sheets.ContentJSON.objectives` |
| Nhiệm vụ | Các dòng công việc chính | `oppm_tasks` + `ContentJSON.tasks` |
| Thời gian | Lưới tuần/kỳ, vạch "hôm nay" | `oppm_tasks.PlanStart/PlanEnd`, `oppm_task_status` |
| Người phụ trách | Mỗi việc **đúng 1 người A** (chịu trách nhiệm), 1–3 người B (thực hiện); không ghi "cả nhóm" | `oppm_tasks.OwnerLearnerID`, `ContentJSON.matrix` |
| Chi phí / Nguồn lực | Bậc đại học: chi phí dự kiến – thực tế. **Năm nhất và phổ thông: thay bằng "Nguồn lực học tập"** (giờ tự học cam kết/tuần, công cụ, tư liệu) | `oppm_tasks.PlanCost`, `oppm_task_status.ActualCost`, `oppm_self_study` |
| Ma trận chữ X | Nối mục tiêu ↔ nhiệm vụ ↔ thời gian ↔ người | `ContentJSON.matrix` |
| Tóm tắt & dự báo | Ô chữ cuối phiếu | `ContentJSON.summary` |

Màu tiến độ 4 cấp (theo khung OPPM rút gọn K2026): **xám** chưa đến hạn · **xanh** xong đúng hạn ·
**vàng** chậm < 24 giờ hoặc còn thiếu · **đỏ** trễ > 24 giờ / mất liên lạc / bế tắc (báo nhóm trưởng và GV ngay).

**Bản quyền:** giao diện phiếu do dự án **tự thiết kế**; không chép mẫu đồ họa của sách/OPPMi. Trang hướng dẫn ghi nguồn sách.

## 3. Nguyên tắc thiết kế (bổ sung cho docs/01 PHẦN B, C)

1. **Tiền tố `oppm_`** cho mọi bảng; ID chuỗi có tiền tố (`LRN_`, `OAG_`, `OAC_`, `OCH_`, `OTM_`, `OSC_`, `ORB_`, `OAS_`, `OPJ_`, `OSH_`, `OTK_`, `OEV_`, `ORS_`, `OMT_`, `OST_`, `OEX_`, `OXS_`).
2. **Lõi không trỏ thẳng vào `students`.** Người học đi qua `oppm_learners` (`Source` = `SV` → `students.StudentID`;
   `HS` → tài khoản học sinh, mở sau).
3. **Phần chấm tự động gọi là "hệ thống".** Cột `SysScore`, `SysJSON`, nguồn điểm `SYS`. Trên giao diện, tài liệu,
   email: ghi "hệ thống đề xuất", không nêu tên công cụ hay mô hình. Trừ trắc nghiệm, điểm chỉ chính thức khi GV duyệt.
4. **Không chấp thuận thì không dùng được.** Người học chưa chấp thuận Thỏa thuận tham gia, GV chưa ký Cam kết bảo mật
   → API từ chối mọi thao tác của phân hệ (mục 4).
5. **Mọi điểm phải có căn cứ.** Mỗi dòng `oppm_rubric_scores` có `EvidenceJSON` trỏ về nhật ký, biên bản họp, nhật ký
   tự học, bài nộp. Không có căn cứ thì không lưu được điểm (API kiểm).
6. **Thu thập tối thiểu.** Bảng `oppm_*` không lưu IP, thiết bị, GPS. Lưu vết = ai · làm gì · trên đối tượng nào · lúc nào.
7. **Xoá mềm bằng `Status`; nhật ký chỉ INSERT.** Thao tác của GV (xem dữ liệu, sửa điểm, xuất file) ghi thêm `audit_log`.
8. Tái dùng sẵn có: lớp (`classes`), ghi danh (`enrollments`), nhóm (`student_groups`), cột điểm (`grade_columns`, CLO),
   token (`auth_tokens` thêm `Kind = 'OPPM'`), khiếu nại (`complaints`).

## 4. Thỏa thuận tham gia và Cam kết bảo mật

Lưu ở `oppm_agreements` (có phiên bản, toàn văn, mã băm) và `oppm_agreement_acceptances` (ai, lúc nào, văn bản nào).
Đổi nội dung → tạo phiên bản mới → mọi người phải chấp thuận lại ở lần vào kế tiếp.

### 4.1 Thỏa thuận tham gia — người học (`TT-NGUOIHOC`)

Người học xác nhận đã đọc và đồng ý:

1. **Cung cấp thông tin cá nhân** cần cho học tập: họ tên, MSSV, email, lớp, nhóm (đã có sẵn trong hệ thống điểm danh).
2. **Mọi hoạt động trong phân hệ được lưu vết** (mục 6) và **dùng làm căn cứ chấm điểm** kỹ năng, thái độ, mức tham gia.
3. Bài làm phải là **của chính mình/nhóm mình**; được dùng công cụ hỗ trợ nhưng phải ghi rõ; GV có quyền hỏi chéo
   bất kỳ thành viên nào về phần việc người đó đứng tên A.
4. **Quyền của người học:** xem toàn bộ nhật ký và điểm của mình kèm căn cứ; khiếu nại điểm (qua `complaints`);
   biết dữ liệu được giữ đến khi nào (mục 11).
5. **Tuỳ chọn riêng, không bắt buộc:** cho phép dùng dữ liệu **đã ẩn danh** cho nghiên cứu (`ResearchOptIn`).
   Không đồng ý mục này **không ảnh hưởng điểm**; rút lại được bất kỳ lúc nào (`WithdrawnAt`).

Học sinh (khi mở rộng): thêm **xác nhận của phụ huynh** (`TT-PHUHUYNH`, `PartyType = 'GUARDIAN'`) trước khi dùng.

### 4.2 Cam kết bảo mật — giáo viên (`CK-BAOMAT-GV`)

GV (và trợ giảng) ký trước khi xem dữ liệu người học:

1. Chỉ dùng dữ liệu cho **giảng dạy, chấm điểm, hỗ trợ người học** của lớp mình phụ trách.
2. **Không chia sẻ** dữ liệu định danh ra ngoài lớp/khoa; không đăng ảnh chụp màn hình có tên, MSSV.
3. Xuất dữ liệu nghiên cứu **chỉ ở dạng ẩn danh** và chỉ của người học đã đồng ý.
4. Mọi lần xem, sửa điểm, xuất file đều **được ghi `audit_log`**; GV chấp nhận việc này.
5. Hết thời hạn lưu (mục 11) thì cho phép hệ thống ẩn danh hoá/xoá theo quy trình lưu trữ cuối kỳ.

## 5. Đánh giá cá nhân + nhóm

### 5.1 Thành phần và tỉ trọng mặc định

> **Đã duyệt 09/12/2026.** Thay bản 50/30/10/10 trước đó, để chứa bộ kỹ năng cơ bản, kỹ năng làm việc nhóm & tự học,
> và thái độ. "Quá trình" và "tự nhìn lại" cũ được gộp vào K và T.

| Ký hiệu | Thành phần | Nguồn dữ liệu | Tỉ trọng |
|---|---|---|---|
| G | Phiếu OPPM **nhóm** (NL1–NL6) | Trung bình các kỳ đã GV duyệt (`oppm_sheets.FinalScore`) | **35%** (nhân hệ số f) |
| f | Hệ số đóng góp cá nhân | Đánh giá chéo KN1–KN5 (`oppm_peer_reviews`) | giới hạn **0,8 – 1,1** |
| I | Phiếu OPPM **cá nhân cuối kỳ** | `INDIVIDUAL_POST` đã duyệt | **20%** |
| C | **Bộ kỹ năng cơ bản** KC1–KC4 | Bài tập online (`oppm_exercise_submissions`) | **15%** |
| K | **Kỹ năng làm việc nhóm & tự học** KN1–KN6 | Tự đánh giá, nhóm trưởng, bạn cùng nhóm, GV + căn cứ nhật ký | **15%** |
| T | **Thái độ** TD1–TD3 | GV chấm theo căn cứ nhật ký, điểm danh họp, hạn nộp | **15%** |

```
Điểm cuối = 0,35 × min(10; G × f) + 0,20 × I + 0,15 × C + 0,15 × K + 0,15 × T
```

Phiếu đầu kỳ (`INDIVIDUAL_PRE`) **không tính điểm**, chỉ đo tiến bộ (I − Pre). Tỉ trọng lưu ở
`oppm_assignments.WeightsJSON`, GV đổi được cho từng lớp:
`{"group":35,"individual":20,"basic":15,"skill":15,"attitude":15,"peer_min":0.8,"peer_max":1.1}`.

### 5.2 Hệ số đóng góp f (theo cách của WebPA)

Mỗi thành viên chấm mọi người trong nhóm, kể cả mình, theo KN1–KN5 (mức Kém/Khá/Tốt như Bảng 1 KNLVN), kèm
một **lời khen (Keep)** và một **lời khuyên (Change)** bắt buộc.

- Mỗi người chấm được chuẩn hoá: điểm người đó cho từng bạn chia cho tổng điểm người đó đã cho (tổng = 1).
- `f(i) = (tổng phần chuẩn hoá i nhận được) × (số thành viên) / (số người đã nộp đánh giá)` → giới hạn trong [0,8; 1,1].
  Khi mọi người đều nộp, trung bình f của nhóm bằng 1.
- Người không nộp đánh giá chéo vẫn được người khác chấm, nhưng bị ghi nhận ở TD3. GV sửa f bằng tay được (0,5–1,5; ghi `audit_log`).
- Điểm mỗi người chấm = tổng KN1–KN4 đã quy đổi (Kém 1, Khá 2,5, Tốt 4); KN5 chỉ chấm cho nhóm trưởng nên **không** tính vào f.
  Chưa ai nộp → f = 1.

### 5.3 Quy ước chấm khi vận hành (giai đoạn 3)

- **Phiếu mỗi kỳ:** GV chọn mức 1–4 cho NL1–NL6 (mặc định lấy mức hệ thống gợi ý); điểm phiếu = trung bình mức × 2,5
  (mức 4 → 10; 3 → 7,5; 2 → 5; 1 → 2,5). GV sửa điểm được; lệch quá 1 điểm so với quy đổi phải ghi nhận xét làm căn cứ.
- **K, T:** mỗi tiêu chí lấy mức GV chốt, chưa chốt thì lấy mức gợi ý làm tròn; K (hoặc T) = trung bình mức × 2,5.
- **Thành phần thiếu** (chưa giao phiếu cá nhân, chưa giao bài KC…) tính 0 và được báo ở cột "Cần xem"; GV có thể đổi
  tỉ trọng trong `WeightsJSON` của bài giao nhóm.
- **Chỉ người đã chấp thuận Thỏa thuận** được tính, đẩy điểm, xuất dữ liệu. Người được xếp nhóm nhưng chưa vào lớp OPPM:
  GV tự cho điểm ở sổ điểm.
- Người học thấy điểm tổng hợp và lời khen/khuyên của bạn (không tên) **chỉ sau khi GV đẩy điểm**.

## 6. Lưu vết hoạt động — căn cứ chấm điểm

### 6.1 Những gì được lưu

| Nhóm | Ví dụ | Bảng |
|---|---|---|
| Truy cập | đăng nhập, mở phiếu, mở tài liệu (kèm thời lượng đọc ước tính) | `oppm_activity` |
| Làm phiếu | tạo/sửa mục tiêu, nhiệm vụ, người A/B, màu trạng thái, chi phí, tóm tắt (lưu giá trị trước – sau) | `oppm_activity`, `oppm_sheets`, `oppm_task_status` |
| Biến cố | nhận biến cố, ai phản hồi, phản hồi gì, sau bao lâu | `oppm_events`, `oppm_activity` |
| Họp nhóm | biên bản, có mặt/trễ/vắng, số ý kiến, thành viên tự xác nhận biên bản | `oppm_meetings`, `oppm_meeting_attendance` |
| Tự học | kế hoạch tuần (phút cam kết), mỗi lần tự học (nguồn, đánh giá C.R.A.A.P, điều học được, áp dụng vào việc nào) | `oppm_self_study` |
| Bài tập kỹ năng | mỗi lần làm, thời điểm bắt đầu/nộp, điểm hệ thống, điểm GV | `oppm_exercise_submissions` |
| Đánh giá | tự đánh giá, nhóm trưởng, bạn cùng nhóm, Keep/Change, tự nhìn lại | `oppm_peer_reviews`, `oppm_reflections` |

### 6.2 Quy tắc

1. **Minh bạch:** người học xem được toàn bộ nhật ký của chính mình, theo dòng thời gian.
2. **Có căn cứ:** điểm từng tiêu chí ghi `EvidenceJSON` (chỉ số đã tính + mã bản ghi gốc). GV bấm vào điểm là thấy căn cứ.
3. **Truy vết chống đối phó** (theo Hướng dẫn đánh giá chéo tuần 7–8): hệ thống chỉ ra phiếu/bài được làm **rải đều**
   hay **dồn vào đêm trước hạn**; GV chọn ngẫu nhiên một việc trên phiếu và hỏi đúng người đứng tên A.
4. Nhật ký **chỉ ghi thêm**, không sửa, không xoá trong học kỳ.

### 6.3 Mỗi ô trên phiếu đều có giải trình — sổ minh chứng nhiệm vụ (`oppm_task_logs`)

Phiếu OPPM chỉ là bề mặt; mỗi nhiệm vụ có một sổ trả lời được: *giao khi nào, ở cuộc họp số mấy, ai nhận và nhận thế nào,
đã làm gì, nộp lúc nào và lần thứ mấy, ai kiểm tra, đạt bao nhiêu %, chưa đạt gì, trả lại yêu cầu sửa gì và hạn nào, duyệt ở lần nào*.

| Bước | Ai ghi | Bắt buộc |
|---|---|---|
| Giao việc | hệ thống (khi phiếu đổi người A) hoặc thành viên bổ sung | cuộc họp liên quan, hạn, yêu cầu (tuỳ chọn) |
| Nhận việc | người A | cách nhận, cuộc họp số mấy |
| Tôi đã làm | người A hoặc B | ≥ 10 chữ, minh chứng tuỳ chọn |
| Nộp kết quả lần n | người A | ≥ 10 chữ, ≥ 1 đường dẫn minh chứng, tự đánh giá % |
| Kiểm tra lần n | thành viên khác người nộp | Duyệt / Trả lại, mức đạt %, đạt gì – chưa đạt gì; trả lại thì yêu cầu sửa + hạn sửa |

Trạng thái suy ra: Chưa giao → Chờ người A nhận → Đang làm → Chờ kiểm tra → Cần sửa (quay lại nộp lần n+1) → Đã duyệt.
Việc chỉ được báo **Xong** trên phiếu khi đã duyệt (NL6). Bản in có cột *Kiểm tra* (vd "✓ duyệt L2"). Sổ là căn cứ chấm
KN (làm việc nhóm, phản hồi), TD (đúng hạn, trách nhiệm) và đối chiếu "ai đứng tên A có thật làm không" (mục 6.2 ý 3).

## 7. Bộ kỹ năng cơ bản (KC1–KC4): bài tập – thực hành – chấm online

Mỗi kỹ năng có 3 loại bài (`oppm_exercises.Kind`): **QUIZ** trắc nghiệm, chấm ngay · **PRACTICE** thực hành theo khuôn,
hệ thống đề xuất điểm theo tiêu chí rồi GV duyệt · **PRODUCT** sản phẩm tự do, GV chấm theo thang, hệ thống gợi ý.
GV giao bài cho lớp qua `oppm_cohort_exercises` (hạn, số lần làm, lấy điểm cao nhất hay lần cuối).

| Mã | Kỹ năng | Bài tập mẫu (bậc đại học) | Chấm online | Nối với |
|---|---|---|---|---|
| KC1 | **Đặt mục tiêu** | Phân biệt mục tiêu tốt/chưa tốt (QUIZ); viết lại 3 mục tiêu mơ hồ thành mục tiêu SMART (PRACTICE); tách mục tiêu đề tài và mục tiêu kỹ năng cho dự án nhóm (PRODUCT) | Kiểm đủ 5 yếu tố S-M-A-R-T, có con số và hạn | NL1 |
| KC2 | **Quản lý thời gian** | Xếp 10 việc vào ma trận Eisenhower (QUIZ); lập lịch tuần có khối Pomodoro và mốc nộp (PRACTICE); đối chiếu kế hoạch tuần với thực tế từ nhật ký tự học (PRODUCT) | Đúng ô Eisenhower; lịch không chồng chéo, có thời gian dự phòng; % thực hiện so với cam kết | NL3, KN2 |
| KC3 | **Đọc và tìm tài liệu** | Chọn nguồn đáng tin trong 6 nguồn (QUIZ); chấm 3 nguồn theo C.R.A.A.P và quy trình S.I.F.T (PRACTICE); lập danh mục 5 tài liệu có tóm tắt 3 câu mỗi tài liệu (PRODUCT) | Đúng/sai nguồn; đủ 5 mục C.R.A.A.P; trích dẫn đúng định dạng | KN6, NL2 |
| KC4 | **Viết và trình bày văn bản** | Tìm lỗi trình bày trong văn bản mẫu (QUIZ); viết báo cáo tiến độ 1 trang theo khuôn (PRACTICE); viết báo cáo tổng kết dự án có trích dẫn (PRODUCT) | Đúng khuôn (tiêu đề, mục, trích dẫn), độ dài, lỗi chính tả; nội dung GV chấm | NL6, KN3 |

Điểm C = trung bình KC1–KC4 (mỗi kỹ năng = trung bình các bài đã giao, theo `ScorePolicy`).
Bản cho học sinh dùng cùng 4 kỹ năng, bài ngắn hơn, ví dụ gần gũi (`Level = 'THPT'/'THCS'`).

## 8. Thang đánh giá

Mỗi tiêu chí 4 mức: **1 Mới bắt đầu · 2 Đang phát triển · 3 Đạt · 4 Thành thạo** (đánh giá chéo dùng 3 mức
Kém/Khá/Tốt như Bảng 1 KNLVN, quy đổi 1→1, 2→2,5, 3→4). Lưu ở `oppm_rubrics.CriteriaJSON`,
điểm ở `oppm_rubric_scores` (nguồn `SYS`, `GV`, `SELF`, `PEER`, `LEADER`).

### 8.1 Năng lực quản lý dự án — NL1–NL6 (chấm trên phiếu OPPM)

| Mã | Năng lực | Hệ thống kiểm tự động | GV chấm định tính |
|---|---|---|---|
| NL1 | Xác định mục tiêu | 2–5 mục tiêu; mỗi mục tiêu có con số/hạn; có cả mục tiêu đề tài và mục tiêu kỹ năng | Đúng trọng tâm tình huống |
| NL2 | Chia nhỏ công việc | Mọi nhiệm vụ nối ≥ 1 mục tiêu; mọi mục tiêu có ≥ 1 nhiệm vụ | Độ chi tiết vừa phải |
| NL3 | Lập lịch | PlanStart ≤ PlanEnd; không dồn hết vào kỳ cuối | Thứ tự hợp lý, có mốc kiểm tra |
| NL4 | Phân vai | Mỗi việc đúng 1 người A; mỗi thành viên là A ở ≥ 1 việc; tải không lệch quá 2 lần | Phân vai theo thế mạnh |
| NL5 | Kiểm soát chi phí/nguồn lực & rủi ro | Dự kiến ≤ ngân sách/nguồn lực; cập nhật thực tế mỗi kỳ | Phản ứng biến cố hợp lý |
| NL6 | Báo cáo & dự báo | Ô tóm tắt có nội dung mỗi kỳ; màu khớp số liệu | Dự báo có căn cứ |

### 8.2 Kỹ năng làm việc nhóm & tự học — KN1–KN6 (theo Bảng 1, 3 KNLVN)

| Mã | Kỹ năng | Ai chấm | Căn cứ tự động (gợi ý mức) |
|---|---|---|---|
| KN1 | Tham dự & phối hợp | Tự, bạn, nhóm trưởng | % buổi họp có mặt (≥ 90% Tốt, 80–90% Khá); số ý kiến trong biên bản |
| KN2 | Quản lý công việc | Tự, bạn, nhóm trưởng | % việc mình đứng A xong đúng hạn; số lần trễ hạn; hỗ trợ việc của người khác |
| KN3 | Giao tiếp | Tự, bạn, GV | Báo cáo tiến độ đúng hạn, rõ ràng; trả lời câu hỏi của thành viên khác |
| KN4 | Giải quyết vấn đề | Tự, bạn, GV | Phản hồi biến cố: phát hiện vấn đề, nêu nguyên nhân, đề xuất và chọn giải pháp |
| KN5 | Lãnh đạo (chỉ nhóm trưởng) | Thành viên, GV | Phân việc cân bằng; số việc đỏ được gỡ kịp |
| KN6 | **Tự học** | Tự, GV | % phút tự học thực hiện / cam kết; số nguồn đạt C.R.A.A.P; điều học được có áp dụng vào việc trên phiếu; tự nhìn lại đủ và sâu |

Điểm K: mỗi KN lấy **trung bình cắt** các nguồn (bỏ cao nhất và thấp nhất khi có ≥ 4 nguồn), GV chốt; K = trung bình KN.

### 8.3 Thái độ — TD1–TD3 (theo Bảng 2 KNLVN, GV chấm có căn cứ)

| Mã | Thái độ | Căn cứ từ nhật ký |
|---|---|---|
| TD1 | Chuyên cần | Điểm danh lớp (diemdanhsv), điểm danh họp nhóm, số kỳ có cập nhật phiếu |
| TD2 | Nghiêm túc | Đúng hạn nộp phiếu, bài tập; làm rải đều hay dồn cuối; không vi phạm Thỏa thuận tham gia |
| TD3 | Mức độ tham gia đóng góp | Số đóng góp trên phiếu, ý kiến họp, nộp đủ đánh giá chéo và tự nhìn lại |

### 8.4 Bậc phổ thông

NL gộp còn 4 (Mục tiêu & việc cần làm · Lập lịch · Phân vai · Theo dõi & báo cáo); KN bỏ KN5 nếu nhóm nhỏ;
TD giữ nguyên; KC giữ 4 kỹ năng với bài dễ hơn.

## 9. Ba chế độ dự án

| Chế độ | Ai làm | Nội dung | `oppm_assignments.Mode` |
|---|---|---|---|
| **Thực hành mô phỏng** | Nhóm | Lập phiếu (kỳ 0), mỗi kỳ hệ thống phát **biến cố** (trễ, vượt chi phí, thiếu người…); nhóm cập nhật theo 5 bước báo cáo. | `GROUP` |
| **Phiếu cá nhân đầu/cuối kỳ** | Cá nhân | Một tình huống ngắn, làm 2 lần cùng độ khó. | `INDIVIDUAL_PRE`, `INDIVIDUAL_POST` |
| **Dự án thật** | Nhóm | Nhóm dùng phiếu cho đồ án/seminar của mình (vd seminar GTN-ĐC). Không có biến cố mô phỏng. | `GROUP` |

Trình tự gợi ý trong học kỳ: Thỏa thuận → phiếu cá nhân đầu kỳ → bài tập KC1–KC4 → dự án nhóm (họp, tự học, báo cáo
theo kỳ) → đánh giá chéo → phiếu cá nhân cuối kỳ → tổng hợp.

## 10. Mở rộng cho học sinh

1. **Tài khoản:** thêm cách đăng nhập `Source = 'HS'` (đề xuất: tài khoản lớp của BDVH); lõi OPPM không đổi.
2. **Nội dung:** tình huống, bài tập, thang có `Level` (`DH`, `THPT`, `THCS`).
3. **Vị thành niên:** cần **xác nhận của phụ huynh** (`TT-PHUHUYNH`); không IP/thiết bị/GPS; không gửi email kết quả
   trực tiếp nếu chưa có email phụ huynh/nhà trường; nghiên cứu cần đồng ý của phụ huynh hoặc nhà trường.

## 11. Bảo vệ và thời hạn lưu dữ liệu

| Dữ liệu | Giữ đến | Sau đó |
|---|---|---|
| Định danh + nhật ký + bài làm | Hết học kỳ + 30 ngày khiếu nại | Đóng gói theo quy trình lưu trữ cuối kỳ (`class_archives`), xoá khỏi CSDL chạy |
| Dữ liệu nghiên cứu | Theo đề tài | **Chỉ bản ẩn danh** của người học `ResearchOptIn = 1` và chưa rút |
| Thỏa thuận đã chấp thuận | Cùng hồ sơ lớp | Lưu cùng gói lưu trữ |

## 12. Mô hình dữ liệu (migration 012 — 26 bảng)

| Nhóm | Bảng | Vai trò |
|---|---|---|
| Người học & thỏa thuận | `oppm_learners` | Người học (SV/HS), cấp học, cờ đồng ý nghiên cứu |
| | `oppm_agreements`, `oppm_agreement_acceptances` | Văn bản có phiên bản; ai chấp thuận, lúc nào, mã băm văn bản |
| Lớp & nhóm | `oppm_cohorts`, `oppm_cohort_members` | Lớp OPPM; SV gắn `classes.ClassID` |
| | `oppm_teams`, `oppm_team_members` | Nhóm; SV đồng bộ từ `student_groups` |
| Nội dung | `oppm_scenarios`, `oppm_rubrics` | Tình huống (kèm kho biến cố), thang đánh giá, có `Level` |
| Bộ kỹ năng cơ bản | `oppm_exercises`, `oppm_cohort_exercises`, `oppm_exercise_submissions` | Bài tập KC1–KC4, giao cho lớp, bài làm và điểm |
| Dự án | `oppm_assignments`, `oppm_projects` | Giao tình huống theo chế độ; bài làm của 1 nhóm **hoặc** 1 người (CHECK) |
| | `oppm_sheets`, `oppm_tasks`, `oppm_task_status` | Phiếu theo kỳ (`Sys*` / `Final*`), nhiệm vụ, người A, trạng thái và chi phí theo kỳ |
| | `oppm_events` | Biến cố đã phát và phản hồi |
| Lưu vết | `oppm_activity` | Nhật ký học tập kiểu xAPI, chỉ INSERT |
| | `oppm_meetings`, `oppm_meeting_attendance` | Biên bản họp, điểm danh họp, số ý kiến |
| | `oppm_self_study` | Kế hoạch và nhật ký tự học |
| Đánh giá | `oppm_peer_reviews` | Tự / bạn / nhóm trưởng, theo kỳ, Keep–Change |
| | `oppm_rubric_scores` | Mức từng tiêu chí NL/KN/TD/KC, nguồn, **căn cứ** |
| | `oppm_reflections` | Tự nhìn lại theo kỳ |
| | `oppm_results` | Tổng hợp G, f, I, Pre, C, K, T, điểm cuối; lúc đẩy vào `grades` |

## 13. Lộ trình

| Giai đoạn | Việc | Trạng thái |
|---|---|---|
| 0 | Thiết kế (tài liệu này), migration 012, cập nhật docs/00, docs/01 | PR #150 |
| 1 | `api/lib/oppm.php`: đăng nhập, Thỏa thuận/Cam kết, lớp, nhật ký; **bài tập KC1–KC4 chấm online** (12 bài mẫu); `oppm/index.html`, `oppm/gv.html` | Đã làm (docs/04 mục 46) |
| 2 | Tình huống mẫu (3), chia nhóm, giao dự án, phiếu OPPM theo kỳ (soạn chung, bản in A4 ngang), kỳ 0 lập phiếu, mở kỳ, biến cố mô phỏng, họp nhóm có xác nhận, tự học C.R.A.A.P, sổ minh chứng nhiệm vụ (mục 6.3), hệ thống kiểm tra NL1–NL6 | Đã làm (docs/04 mục 47, migration 013) |
| 3 | Chấm: hệ thống đề xuất theo thang, GV duyệt có căn cứ; đánh giá chéo; tổng hợp `oppm_results`, đẩy vào sổ điểm/CLO; xuất CSV ẩn danh | Đã làm (docs/04 mục 48, migration 014) |
| 4 | Thử với một lớp, thu dữ liệu, kiểm định thang | Công cụ đã làm (docs/04 mục 49: khảo sát SUS, tab Kiểm định thang, xuất dạng dài, lớp mô phỏng); **chạy thử lớp thật theo docs/09** |

## 14. Quyết định đã chốt (09/12/2026)

1. Tỉ trọng mục 5.1: **35/20/15/15/15**.
2. Đăng nhập người học: **phương án A** — MSSV (có trong lớp) + **mã lớp OPPM** 6 ký tự do GV phát, token `OPPM`.
3. Thỏa thuận tham gia và Cam kết bảo mật: dùng nội dung mục 4 làm bản 1.0.
4. Còn mở: lớp dùng thử, 3 tình huống mẫu; bộ bài tập KC1–KC4 bản đầu làm ở giai đoạn 1.

## 15. Nguồn tham khảo nội bộ

Kho `D:\2026-KNLVN` của chủ nhiệm: *Bảng đánh giá kỹ năng làm việc nhóm* (Bảng 1–3), *Tiêu chí đánh giá KNLVN*,
*Hướng dẫn kiểm tra và đánh giá chéo tiến độ dự án (tuần 7–8)*, *Nhật ký hoạt động nhóm*,
*Kế hoạch 4 buổi KNLVN qua OPPM — Nhóm 12, 13* (khung OPPM rút gọn K2026), *Trích xuất tri thức KNLVN cho seminar*
(Eisenhower, Pomodoro, C.R.A.A.P, S.I.F.T, phản biện "sandwich").

## Nơi lưu file và link đường dẫn (bổ sung 2026-12-26)

- Minh chứng nhiệm vụ không lưu trên máy chủ: người học dán đường dẫn (Drive, Docs…) vào sổ nhiệm vụ. Giao diện hiện link 📎 "Kết quả đã duyệt" (hoặc lần nộp gần nhất) ngay cạnh tên từng nhiệm vụ, ở trang sinh viên và trang giảng viên (`OppmSheet.resultChip`).
- Tab **Kho minh chứng** trong một dự án (sinh viên và giảng viên) gom kết quả từng nhiệm vụ, mọi đường dẫn trong sổ và nguồn tự học (`OppmSheet.vaultHtml`). Chỉ đọc, không gọi API mới.
- Tab **Tài liệu & file** ở trang sinh viên và giảng viên (`OppmSheet.filesHtml`) ghi nơi lưu từng loại file: hướng dẫn sử dụng (`/oppm/huong-dan-oppm.pdf`), phiếu in PDF, CSV xuất (thư mục Tải xuống), gói ZIP lưu trữ (`pages/luu-tru.html`).
- Trang quản trị có thêm nút OPPM, Lưu trữ, Hướng dẫn OPPM.
- `oppm/huong-dan-oppm.pdf` là bản xuất của tài liệu hướng dẫn; cập nhật tài liệu thì xuất PDF lại và thay tệp này.
