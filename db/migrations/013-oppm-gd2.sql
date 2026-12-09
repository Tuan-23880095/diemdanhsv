-- =====================================================================
--  db/migrations/013-oppm-gd2.sql — OPPM giai đoạn 2: phiếu OPPM theo kỳ báo cáo (docs/04 mục 47, docs/08)
--
--  oppm_assignments.CurrentPeriod : kỳ báo cáo đang mở của bài giao (0 = lập phiếu; GV mở kỳ tiếp theo).
--  oppm_sheets.UpdatedBy          : người học sửa phiếu gần nhất (cả nhóm cùng sửa — báo "bạn X vừa sửa").
--
--  Cần MariaDB (Hostinger dùng MariaDB) vì dùng "ADD COLUMN IF NOT EXISTS" — không cần thủ tục, nên
--  dán thẳng file này vào phpMyAdmin (tab SQL) cũng được. Chạy lại nhiều lần an toàn.
--  Cách chạy: php tools/migrate.php --yes (SSH). Phải chạy SAU migration 012.
-- =====================================================================

SET NAMES utf8mb4;

ALTER TABLE oppm_assignments ADD COLUMN IF NOT EXISTS CurrentPeriod TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER PeriodCount;

ALTER TABLE oppm_sheets ADD COLUMN IF NOT EXISTS UpdatedBy VARCHAR(40) NULL AFTER ContentJSON;
