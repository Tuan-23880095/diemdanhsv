-- db/phpmyadmin/014-oppm-gd3.sql — BẢN DÁN VÀO phpMyAdmin: giống hệt db/migrations/014-oppm-gd3.sql (không có thủ tục). Chạy SAU 012, 013.
-- =====================================================================
--  db/migrations/014-oppm-gd3.sql — OPPM giai đoạn 3: chấm điểm, đánh giá chéo, tổng hợp (docs/04 mục 48, docs/08 mục 5)
--
--  oppm_assignments.PeerOpen         : GV mở/đóng đánh giá chéo & tự nhìn lại cuối kỳ cho bài giao.
--  oppm_results.PeerFactorOverride   : hệ số đóng góp f do GV sửa tay (NULL = dùng f tính theo đánh giá chéo).
--  oppm_results.SourceJSON           : bài giao dùng để tính (nhóm, cá nhân cuối kỳ, đầu kỳ) và tỉ trọng lúc tính.
--  oppm_rubric_scores.Seq            : số thứ tự tăng dần — sổ điểm chỉ ghi thêm, mức hiện hành = dòng có Seq lớn nhất
--                                      (CreatedAt chỉ tới giây, hai lần chấm trong cùng giây không phân biệt được).
--
--  Cần MariaDB ("ADD COLUMN IF NOT EXISTS"); không có thủ tục nên dán thẳng vào phpMyAdmin được.
--  Chạy lại nhiều lần an toàn. Cách chạy: php tools/migrate.php --yes. Phải chạy SAU 012 và 013.
-- =====================================================================

SET NAMES utf8mb4;

ALTER TABLE oppm_assignments ADD COLUMN IF NOT EXISTS PeerOpen TINYINT(1) NOT NULL DEFAULT 0 AFTER CurrentPeriod;

ALTER TABLE oppm_results ADD COLUMN IF NOT EXISTS PeerFactorOverride DECIMAL(4,3) NULL AFTER PeerFactor;

ALTER TABLE oppm_results ADD COLUMN IF NOT EXISTS SourceJSON TEXT NULL AFTER DetailJSON;

ALTER TABLE oppm_rubric_scores ADD COLUMN IF NOT EXISTS Seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT UNIQUE AFTER ScoreID;
