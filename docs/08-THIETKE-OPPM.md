# 08 — THIẾT KẾ: Phân hệ thực hành quản lý dự án trên một trang (OPPM)

Chủ nhiệm: Đinh Quốc Tuấn — Khoa Địa chất, Trường ĐH Khoa học Tự nhiên, ĐHQG-HCM
Ngày chốt bản này: 09/12/2026 · Tóm tắt trong `docs/01` PHẦN K · CSDL: `db/migrations/012-oppm.sql`

> Bản này chốt **thiết kế và CSDL**. Chưa có API (`api/lib/oppm.php`) và giao diện (`oppm/`);
> hai phần đó làm theo lộ trình ở mục 11, mỗi giai đoạn một pull request.

---

## 1. Mục đích

Sinh viên (sau này cả học sinh) **thực hành lập và vận hành một phiếu OPPM** cho một dự án mô phỏng
hoặc dự án thật, theo nhóm và cá nhân. Mọi thao tác được ghi lại để:

1. Đánh giá **cá nhân và nhóm cùng lúc**, ra điểm đưa thẳng vào sổ điểm của lớp (và CLO nếu lớp dùng).
2. Đo **mức tiến bộ kỹ năng quản lý dự án** (phiếu cá nhân đầu kỳ – cuối kỳ) phục vụ nghiên cứu giáo dục.

Người học dùng **tài khoản điểm danh sẵn có** (MSSV, lớp, nhóm trong diemdanhsv), không tạo tài khoản mới.

## 2. Khung OPPM dùng trong phân hệ

Theo C. A. Campbell, *The One-Page Project Manager* (Wiley). Phiếu truyền thống có 5 phần cốt lõi,
dựng qua 12 bước và cập nhật qua 5 bước báo cáo:

| Phần | Trên phiếu | Bảng / trường lưu |
|---|---|---|
| Mục tiêu | Danh sách mục tiêu đo được | `oppm_sheets.ContentJSON.objectives` |
| Nhiệm vụ | Các dòng công việc chính | `oppm_tasks` + `ContentJSON.tasks` |
| Thời gian | Lưới tuần/kỳ, vạch "hôm nay" | `oppm_tasks.PlanStart/PlanEnd`, `oppm_task_status` |
| Người phụ trách | Cột chủ trì (A) / hỗ trợ (B, C) | `oppm_tasks.OwnerLearnerID`, `ContentJSON.matrix` |
| Chi phí | Cột dự kiến – thực tế, ba màu | `oppm_tasks.PlanCost`, `oppm_task_status.ActualCost` |
| Ma trận chữ X | Nối mục tiêu ↔ nhiệm vụ ↔ thời gian ↔ người | `ContentJSON.matrix` |
| Tóm tắt & dự báo | Ô chữ cuối phiếu | `ContentJSON.summary` |

Trạng thái nhiệm vụ dùng ba màu (đúng tiến độ / có nguy cơ / trễ) + "xong".

**Bản quyền:** giao diện phiếu do dự án **tự thiết kế**; không chép mẫu đồ họa của sách/OPPMi.
Trang hướng dẫn ghi nguồn sách.

## 3. Nguyên tắc thiết kế (bổ sung cho docs/01 PHẦN B, C)

1. **Tiền tố `oppm_`** cho mọi bảng; ID chuỗi có tiền tố (`LRN_`, `OCH_`, `OTM_`, `OSC_`, `ORB_`, `OAS_`, `OPJ_`, `OSH_`, `OTK_`, `OEV_`, `ORS_`).
2. **Lõi không trỏ thẳng vào `students`.** Người học đi qua `oppm_learners` (`Source` = `SV` → `students.StudentID`;
   `HS` → tài khoản học sinh, mở sau). Nhờ vậy mở cho học sinh chỉ cần thêm một cách đăng nhập.
3. **Phần chấm tự động gọi là "hệ thống".** Cột `SysScore`, `SysJSON`, nguồn điểm `SYS`. Trên giao diện, tài liệu,
   email: ghi "hệ thống đề xuất", không nêu tên công cụ hay mô hình. Điểm chỉ chính thức khi GV duyệt (`FinalScore`).
4. **Thu thập tối thiểu.** Bảng `oppm_*` không lưu IP, thiết bị, GPS. Nhật ký `oppm_activity` chỉ ghi ai – làm gì – trên đối tượng nào.
5. **Xoá mềm bằng `Status`; nhật ký chỉ INSERT** (giống `audit_log`). Thao tác của GV vẫn ghi `audit_log` như các mục khác.
6. Tái dùng sẵn có: lớp (`classes`), ghi danh (`enrollments`), nhóm (`student_groups`), cột điểm (`grade_columns`, CLO), token (`auth_tokens` thêm `Kind = 'OPPM'`).

## 4. Ba chế độ dùng

| Chế độ | Ai làm | Nội dung | `oppm_assignments.Mode` |
|---|---|---|---|
| **Học** | Cá nhân | Đi qua 12 bước dựng phiếu, mỗi bước có hướng dẫn và ví dụ (vd chuyến thực địa Địa chất). Không chấm. | — (trang tĩnh) |
| **Thực hành mô phỏng** | Nhóm | Nhận tình huống, lập phiếu (kỳ 0), rồi mỗi kỳ hệ thống phát **biến cố** (trễ, vượt chi phí, thiếu người…); nhóm cập nhật phiếu theo 5 bước báo cáo. | `GROUP` |
| **Phiếu cá nhân đầu/cuối kỳ** | Cá nhân | Một tình huống ngắn, làm 2 lần cùng độ khó: đầu kỳ (đo đầu vào) và cuối kỳ (tính điểm). | `INDIVIDUAL_PRE`, `INDIVIDUAL_POST` |
| **Dự án thật** | Nhóm | Nhóm dùng phiếu cho đồ án/seminar của chính mình (vd seminar GTN-ĐC). Không có biến cố mô phỏng. | `GROUP` (tình huống loại "dự án thật") |

## 5. Đánh giá cá nhân + nhóm

### 5.1 Thành phần và tỉ trọng mặc định (đã duyệt 09/12/2026)

| Ký hiệu | Thành phần | Nguồn dữ liệu | Tỉ trọng |
|---|---|---|---|
| G | Điểm phiếu **nhóm** (thang 10) | Trung bình các kỳ đã GV duyệt (`oppm_sheets.FinalScore`) | **50%** (nhân hệ số f) |
| f | Hệ số đóng góp cá nhân | Đánh giá chéo `oppm_peer_reviews` | giới hạn **0,8 – 1,1** |
| I | Phiếu **cá nhân cuối kỳ** | `INDIVIDUAL_POST` đã duyệt | **30%** |
| P | Minh chứng **quá trình** | `oppm_tasks`, `oppm_task_status`, `oppm_events`, `oppm_activity` | **10%** |
| S | **Tự nhìn lại** | `oppm_reflections` | **10%** |

```
Điểm cuối = 0,5 × min(10; G × f) + 0,3 × I + 0,1 × P + 0,1 × S
```

Phiếu đầu kỳ (`INDIVIDUAL_PRE`) **không tính điểm**, chỉ dùng đo tiến bộ (I − Pre). Tỉ trọng lưu ở
`oppm_assignments.WeightsJSON`, GV đổi được cho từng lớp:
`{"group":50,"individual":30,"process":10,"self":10,"peer_min":0.8,"peer_max":1.1}`.

### 5.2 Hệ số đóng góp f (theo cách của WebPA)

Mỗi thành viên chấm mọi người trong nhóm, kể cả mình, theo 4 tiêu chí 1–5: hoàn thành phần việc nhận,
đúng hạn, hỗ trợ người khác, đóng góp ý tưởng/giải pháp.

- Mỗi người chấm được chuẩn hoá: điểm người đó cho từng bạn chia cho tổng điểm người đó đã cho (tổng = 1).
- `f(i) = (tổng phần chuẩn hoá i nhận được) × (số thành viên) / (số người đã nộp đánh giá)` → giới hạn trong [0,8; 1,1].
  Khi mọi người đều nộp, trung bình f của nhóm bằng 1.
- Người không nộp đánh giá chéo vẫn được người khác chấm; GV được sửa f bằng tay (ghi `audit_log`).

### 5.3 Điểm quá trình P (thang 10)

| Chỉ số | Cách tính | Phần |
|---|---|---|
| Nhiệm vụ mình chủ trì xong đúng kỳ dự kiến | % nhiệm vụ `OwnerLearnerID = i` có `DONE` ở kỳ ≤ `PlanEnd` | 4 |
| Phản hồi biến cố | % biến cố của nhóm mà i là người phản hồi hoặc cập nhật phiếu sau biến cố, trong hạn kỳ | 3 |
| Đều đặn | Số kỳ có ít nhất một thao tác `edited`/`submitted` của i / tổng số kỳ | 3 |

### 5.4 Tự nhìn lại S

Chấm **mức độ hoàn thành và độ sâu** của phiếu tự nhìn lại (GV duyệt, hệ thống gợi ý), **không** lấy mức tự xếp
`SelfLevel` làm điểm (tránh tự cho điểm cao). `SelfLevel` chỉ dùng so với mức GV chấm để đo khả năng tự đánh giá.

## 6. Thang đánh giá năng lực

Mỗi năng lực 4 mức: **1 Mới bắt đầu · 2 Đang phát triển · 3 Đạt · 4 Thành thạo**. Lưu ở `oppm_rubrics.CriteriaJSON`,
điểm từng phiếu ở `oppm_rubric_scores` (nguồn `SYS`, `GV`, `SELF`).

### 6.1 Bậc đại học — `OPPM-DH-v1` (6 năng lực)

| Mã | Năng lực | Hệ thống kiểm tự động được | GV chấm định tính |
|---|---|---|---|
| NL1 | Xác định mục tiêu | Có 2–5 mục tiêu; mỗi mục tiêu có con số/hạn | Mục tiêu đúng trọng tâm tình huống |
| NL2 | Chia nhỏ công việc | Mọi nhiệm vụ nối ≥ 1 mục tiêu; mọi mục tiêu có ≥ 1 nhiệm vụ | Độ chi tiết vừa phải, không trùng lặp |
| NL3 | Lập lịch | Mọi nhiệm vụ có PlanStart ≤ PlanEnd trong số kỳ; không dồn hết vào kỳ cuối | Thứ tự hợp lý, có mốc kiểm tra |
| NL4 | Phân vai | Mỗi nhiệm vụ có đúng 1 người chủ trì; tải việc không lệch quá 2 lần | Phân vai theo thế mạnh |
| NL5 | Kiểm soát chi phí & rủi ro | Tổng dự kiến ≤ ngân sách; cập nhật thực tế mỗi kỳ | Phản ứng biến cố hợp lý |
| NL6 | Báo cáo & dự báo | Ô tóm tắt có nội dung mỗi kỳ; màu trạng thái khớp số liệu | Dự báo có căn cứ, nêu được việc cần làm |

### 6.2 Bậc phổ thông — `OPPM-THPT-v1` (4 năng lực, dùng khi mở cho học sinh)

Gộp NL1+NL2 thành **Mục tiêu & việc cần làm**, giữ **Lập lịch**, **Phân vai**, gộp NL5+NL6 thành
**Theo dõi & báo cáo**. Chi phí đơn giản (ngân sách một buổi dã ngoại/hội trại), ít biến cố hơn.

## 7. Mở rộng cho học sinh

1. **Tài khoản:** thêm cách đăng nhập `Source = 'HS'` (đề xuất: dùng tài khoản lớp của BDVH); lõi OPPM không đổi.
2. **Nội dung:** tình huống và thang có trường `Level` (`DH`, `THPT`, `THCS`); GV chỉ thấy tình huống đúng cấp của lớp.
3. **Dữ liệu vị thành niên:** không IP/thiết bị/GPS (đã đúng từ thiết kế); không email kết quả trực tiếp cho học sinh
   nếu chưa có email phụ huynh/nhà trường; dùng cho nghiên cứu cần **đồng ý của phụ huynh hoặc nhà trường**
   (`oppm_learners.ResearchConsent`).

## 8. Dữ liệu phục vụ nghiên cứu

- Chỉ người học có `ResearchConsent = 1` mới vào tập dữ liệu nghiên cứu; xuất **ẩn danh** (mã ngẫu nhiên thay MSSV/tên).
- Biến có sẵn: điểm năng lực theo kỳ (NL1–NL6), Pre/Post cá nhân, f, P, S, nhật ký thao tác theo thời gian.
- Phân tích dự kiến: tiến bộ Pre → Post (kiểm định ghép cặp), độ tin cậy thang (Cronbach α), độ nhất quán
  giữa điểm hệ thống đề xuất và điểm GV (ICC), mẫu hành vi từ `oppm_activity` (phân tích học tập).
- Xuất CSV/Excel từ trang GV; không đưa dữ liệu chưa ẩn danh ra khỏi hệ thống.

## 9. Mô hình dữ liệu (migration 012)

```
oppm_learners ──< oppm_cohort_members >── oppm_cohorts ──(ClassID)── classes
      │                                        │
      ├──< oppm_team_members >── oppm_teams ───┤──(SourceGroupID)── student_groups
      │                              │         │
      │                              │   oppm_assignments ──(GradeColumnID)── grade_columns
      │                              │    │  │  └─ oppm_scenarios, oppm_rubrics
      │                              └──< oppm_projects (TeamID hoặc LearnerID, đúng một)
      │                                    ├──< oppm_sheets (một bản/kỳ) ──< oppm_rubric_scores
      │                                    ├──< oppm_tasks ──< oppm_task_status
      │                                    ├──< oppm_events
      │                                    └──< oppm_activity (chỉ INSERT)
      ├──< oppm_peer_reviews, oppm_reflections
      └──< oppm_results (một dòng / người học / lớp OPPM)
```

| Bảng | Vai trò |
|---|---|
| `oppm_learners` | Người học (SV/HS), cấp học, đồng ý nghiên cứu |
| `oppm_cohorts`, `oppm_cohort_members` | Lớp OPPM; SV gắn `classes.ClassID` |
| `oppm_teams`, `oppm_team_members` | Nhóm; SV đồng bộ từ `student_groups` |
| `oppm_scenarios`, `oppm_rubrics` | Tình huống (kèm kho biến cố) và thang đánh giá, có `Level` |
| `oppm_assignments` | Giao tình huống cho lớp theo chế độ; tỉ trọng; cột điểm đích |
| `oppm_projects` | Bài làm của một nhóm **hoặc** một người (ràng buộc CHECK) |
| `oppm_sheets` | Phiếu theo kỳ; điểm hệ thống đề xuất `Sys*`, điểm GV `Final*` |
| `oppm_tasks`, `oppm_task_status` | Nhiệm vụ, người chủ trì, trạng thái và chi phí thực tế theo kỳ |
| `oppm_events` | Biến cố đã phát và phản hồi |
| `oppm_activity` | Nhật ký học tập kiểu xAPI |
| `oppm_peer_reviews` | Đánh giá chéo, tự đánh giá |
| `oppm_rubric_scores` | Mức từng năng lực theo nguồn SYS/GV/SELF |
| `oppm_reflections` | Tự nhìn lại theo kỳ |
| `oppm_results` | Tổng hợp G, f, I, Pre, P, S, điểm cuối; lúc đẩy vào `grades` |

## 10. Đăng nhập người học (cần chốt ở giai đoạn 1)

Token `auth_tokens.Kind = 'OPPM'`. Hai phương án, đều dùng MSSV có trong lớp:

- **A (đề xuất):** MSSV + **mã ôn tập/mã lớp OPPM** do GV phát, giống `khtdReviewLogin` — làm được ở nhà, nhiều tuần.
- **B:** MSSV + mã gửi qua email (như xem điểm) — chắc chắn hơn nhưng tốn lượt gửi email.

## 11. Lộ trình

| Giai đoạn | Việc | Trạng thái |
|---|---|---|
| 0 | Thiết kế (tài liệu này), migration 012, cập nhật docs/00, docs/01 | PR này |
| 1 | `api/lib/oppm.php` (đăng nhập, lớp, nhóm, lập phiếu kỳ 0), `oppm/index.html` (SV), `oppm/gv.html`; phiếu vẽ SVG in A4 | |
| 2 | Chế độ mô phỏng: phát biến cố theo kỳ, 5 bước báo cáo, nhật ký `oppm_activity` | |
| 3 | Chấm: hệ thống đề xuất theo thang, GV duyệt; đánh giá chéo, tự nhìn lại; tổng hợp `oppm_results`, đẩy vào sổ điểm/CLO; xuất CSV | |
| 4 | Thử với một lớp, thu dữ liệu, kiểm định thang | Theo học kỳ |

## 12. Việc cần chốt

1. Phương án đăng nhập (mục 10).
2. Lớp dùng thử đầu tiên và 3 tình huống mẫu bậc đại học.
3. Nội dung phiếu tự nhìn lại (3–5 câu hỏi).
