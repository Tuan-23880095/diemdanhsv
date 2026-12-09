-- db/phpmyadmin/015-oppm-gd4.sql — BẢN DÁN VÀO phpMyAdmin: giống hệt db/migrations/015-oppm-gd4.sql (không có thủ tục). Chạy SAU 012, 013, 014.
-- =====================================================================
--  db/migrations/015-oppm-gd4.sql — OPPM giai đoạn 4: khảo sát cuối kỳ, kiểm định thang (docs/04 mục 49, docs/09)
--
--  oppm_cohorts.SurveyOpen : GV mở/đóng khảo sát cuối kỳ cho lớp OPPM.
--  oppm_surveys (bảng mới) : phiếu khảo sát của người học — thang SUS 10 câu (mức dễ dùng), mức hữu ích của từng phần,
--                            câu hỏi mở. Chỉ dùng ở dạng tổng hợp/ẩn danh; phân tích nghiên cứu chỉ lấy người đồng ý.
--
--  Cần MariaDB ("ADD COLUMN IF NOT EXISTS"); không có thủ tục nên dán thẳng vào phpMyAdmin được.
--  Chạy lại nhiều lần an toàn. Cách chạy: php tools/migrate.php --yes. Phải chạy SAU 012, 013, 014.
-- =====================================================================

SET NAMES utf8mb4;

ALTER TABLE oppm_cohorts ADD COLUMN IF NOT EXISTS SurveyOpen TINYINT(1) NOT NULL DEFAULT 0 AFTER JoinCodeExpiresAt;

CREATE TABLE IF NOT EXISTS oppm_surveys (
  CohortID    VARCHAR(40) NOT NULL,
  LearnerID   VARCHAR(40) NOT NULL,
  Code        VARCHAR(30) NOT NULL,                  -- phiên bản bảng hỏi, vd OPPM-KS-v1
  AnswersJSON TEXT NOT NULL,                         -- {sus:{S1..S10:1–5}, use:{U1..U6:1–5}, open:{O1..O3}}
  SusScore    DECIMAL(5,2) NULL,                     -- điểm SUS 0–100
  CreatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UpdatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (CohortID, LearnerID, Code),
  CONSTRAINT fk_oppm_sv_cohort  FOREIGN KEY (CohortID)  REFERENCES oppm_cohorts(CohortID),
  CONSTRAINT fk_oppm_sv_learner FOREIGN KEY (LearnerID) REFERENCES oppm_learners(LearnerID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
