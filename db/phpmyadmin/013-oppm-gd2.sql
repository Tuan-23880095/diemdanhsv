-- db/phpmyadmin/013-oppm-gd2.sql — BẢN DÁN VÀO phpMyAdmin: giống hệt db/migrations/013-oppm-gd2.sql (không có thủ tục). Chạy SAU 012.
-- =====================================================================
--  db/migrations/013-oppm-gd2.sql — OPPM giai đoạn 2: phiếu OPPM theo kỳ báo cáo (docs/04 mục 47, docs/08)
--
--  oppm_assignments.CurrentPeriod : kỳ báo cáo đang mở của bài giao (0 = lập phiếu; GV mở kỳ tiếp theo).
--  oppm_sheets.UpdatedBy          : người học sửa phiếu gần nhất (cả nhóm cùng sửa — báo "bạn X vừa sửa").
--  oppm_task_logs (bảng mới)      : sổ minh chứng từng nhiệm vụ — giao, nhận, tôi đã làm gì, nộp, kiểm tra, trả lại, duyệt.
--
--  Cần MariaDB (Hostinger dùng MariaDB) vì dùng "ADD COLUMN IF NOT EXISTS" — không cần thủ tục, nên
--  dán thẳng file này vào phpMyAdmin (tab SQL) cũng được. Chạy lại nhiều lần an toàn.
--  Cách chạy: php tools/migrate.php --yes (SSH). Phải chạy SAU migration 012.
-- =====================================================================

SET NAMES utf8mb4;

ALTER TABLE oppm_assignments ADD COLUMN IF NOT EXISTS CurrentPeriod TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER PeriodCount;

ALTER TABLE oppm_sheets ADD COLUMN IF NOT EXISTS UpdatedBy VARCHAR(40) NULL AFTER ContentJSON;

-- Sổ minh chứng từng nhiệm vụ (chỉ ghi thêm): giao việc (khi nào, cuộc họp nào, hạn, tiêu chí) → người A xác nhận nhận việc →
-- mỗi thành viên ghi "tôi đã làm gì" → người A nộp kết quả (lần thứ mấy, minh chứng, tự đánh giá %) → thành viên khác kiểm tra
-- (đạt bao nhiêu %, chưa đạt gì, duyệt hay trả lại cần sửa, hạn sửa) → nộp lại … đến khi duyệt. docs/08 mục 6.3.
CREATE TABLE IF NOT EXISTS oppm_task_logs (
  LogID          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  TaskID         VARCHAR(40) NOT NULL,
  ProjectID      VARCHAR(40) NOT NULL,
  Kind           ENUM('ASSIGNED','RECEIVED','WORK','SUBMITTED','REVIEWED') NOT NULL,
  AttemptNo      TINYINT UNSIGNED NULL,               -- lần nộp (SUBMITTED, REVIEWED)
  ActorLearnerID VARCHAR(40) NULL,                    -- người thực hiện bước này
  OwnerLearnerID VARCHAR(40) NULL,                    -- người A tại thời điểm ghi
  MeetingID      VARCHAR(40) NULL,                    -- biên bản họp liên quan (giao/nhận việc)
  PeriodNo       TINYINT UNSIGNED NULL,
  Body           TEXT NULL,                           -- yêu cầu/tiêu chí · cách nhận · tôi đã làm gì · kết quả · nhận xét
  EvidenceJSON   TEXT NULL,                           -- [{url, label}] minh chứng
  Percent        TINYINT UNSIGNED NULL,               -- tự đánh giá (nộp) hoặc mức đạt (kiểm tra), 0–100
  Decision       ENUM('APPROVED','REVISE') NULL,      -- kết quả kiểm tra
  FixRequest     TEXT NULL,                           -- yêu cầu sửa khi trả lại
  DueAt          DATETIME NULL,                       -- hạn hoàn thành / hạn sửa
  Source         ENUM('SHEET','MANUAL') NOT NULL DEFAULT 'MANUAL',
  CreatedAt      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (LogID),
  KEY idx_oppm_tl_task (TaskID, LogID),
  KEY idx_oppm_tl_prj (ProjectID, CreatedAt),
  CONSTRAINT fk_oppm_tl_task FOREIGN KEY (TaskID) REFERENCES oppm_tasks(TaskID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
