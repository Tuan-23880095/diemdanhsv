-- =====================================================================
--  db/migrations/011-clo-groups.sql — Nhập/xuất điểm theo CLO và nhóm sinh viên
--  (trang pages/diem-clo.html, api/lib/clo.php, docs/04-API-PHP.md mục 44).
--
--  course_clos         : chuẩn đầu ra học phần (CLO) của MÔN — dùng chung cho mọi lớp của môn.
--  clo_settings        : ngưỡng đạt của môn — PassPct (SV đạt CLO khi điểm CLO ≥ PassPct% thang 10)
--                        và TargetPct (lớp đạt CLO khi ≥ TargetPct% SV đạt).
--  grade_column_clos   : cột điểm (của lớp) đóng góp vào CLO nào, bao nhiêu.
--                        grade_columns.CloMode = 'MAP'    → Share = tỉ lệ % cột này dành cho CLO (tổng 100)
--                                               'DIRECT' → Share = số điểm tối đa phần CLO trong thang 10 (tổng 10);
--                                                          GV chấm từng phần, điểm cột = tổng các phần.
--                                               'NONE'   → không tính vào CLO (vd điểm cộng).
--  grade_clo_scores    : điểm từng phần CLO khi cột ở chế độ DIRECT.
--  student_groups      : nhóm sinh viên trong một lớp (làm bài nhóm).
--  student_group_members: SV thuộc nhóm nào; một SV một nhóm trong một lớp.
--
--  Không đổi dữ liệu cũ: grade_columns chỉ THÊM cột CloMode (mặc định 'NONE').
--  Cách chạy: php tools/migrate.php --yes (SSH), hoặc hPanel → phpMyAdmin → chọn CSDL →
--  tab SQL → dán toàn bộ file → Go. Chạy lại an toàn (IF NOT EXISTS + thủ tục kiểm cột).
-- =====================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS course_clos (
  CloID       VARCHAR(40)  NOT NULL,
  CourseID    VARCHAR(40)  NOT NULL,
  Code        VARCHAR(20)  NOT NULL,          -- CLO1, CLO2…
  Description VARCHAR(500) NOT NULL DEFAULT '',
  PloCode     VARCHAR(60)  NULL,              -- PLO/ELO liên kết (tuỳ chọn, vd "PLO2, PLO5")
  SortOrder   INT NOT NULL DEFAULT 0,
  Status      ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (CloID),
  UNIQUE KEY uq_clo_course_code (CourseID, Code),
  KEY idx_clo_course (CourseID, SortOrder),
  CONSTRAINT fk_clo_course FOREIGN KEY (CourseID) REFERENCES courses(CourseID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS clo_settings (
  CourseID   VARCHAR(40)  NOT NULL,
  PassPct    DECIMAL(5,2) NOT NULL DEFAULT 50,
  TargetPct  DECIMAL(5,2) NOT NULL DEFAULT 70,
  UpdatedBy  VARCHAR(40)  NULL,
  UpdatedAt  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (CourseID),
  CONSTRAINT fk_clos_course FOREIGN KEY (CourseID) REFERENCES courses(CourseID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS grade_column_clos (
  GradeColumnID VARCHAR(40)  NOT NULL,
  CloID         VARCHAR(40)  NOT NULL,
  Share         DECIMAL(6,2) NOT NULL DEFAULT 0,
  PRIMARY KEY (GradeColumnID, CloID),
  KEY idx_gcc_clo (CloID),
  CONSTRAINT fk_gcc_col FOREIGN KEY (GradeColumnID) REFERENCES grade_columns(GradeColumnID),
  CONSTRAINT fk_gcc_clo FOREIGN KEY (CloID) REFERENCES course_clos(CloID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS grade_clo_scores (
  StudentID     VARCHAR(40)  NOT NULL,
  GradeColumnID VARCHAR(40)  NOT NULL,
  CloID         VARCHAR(40)  NOT NULL,
  ClassID       VARCHAR(40)  NOT NULL,
  Score         DECIMAL(5,2) NULL,
  UpdatedBy     VARCHAR(40)  NULL,
  UpdatedAt     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (StudentID, GradeColumnID, CloID),
  KEY idx_gcs_class (ClassID),
  CONSTRAINT fk_gcs_student FOREIGN KEY (StudentID)     REFERENCES students(StudentID),
  CONSTRAINT fk_gcs_col     FOREIGN KEY (GradeColumnID) REFERENCES grade_columns(GradeColumnID),
  CONSTRAINT fk_gcs_clo     FOREIGN KEY (CloID)         REFERENCES course_clos(CloID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_groups (
  GroupID    VARCHAR(40)  NOT NULL,
  ClassID    VARCHAR(40)  NOT NULL,
  Name       VARCHAR(60)  NOT NULL,
  SortOrder  INT NOT NULL DEFAULT 0,
  CreatedAt  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (GroupID),
  UNIQUE KEY uq_group_class_name (ClassID, Name),
  CONSTRAINT fk_group_class FOREIGN KEY (ClassID) REFERENCES classes(ClassID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_group_members (
  ClassID    VARCHAR(40) NOT NULL,
  StudentID  VARCHAR(40) NOT NULL,
  GroupID    VARCHAR(40) NOT NULL,
  PRIMARY KEY (ClassID, StudentID),
  KEY idx_sgm_group (GroupID),
  CONSTRAINT fk_sgm_group   FOREIGN KEY (GroupID)   REFERENCES student_groups(GroupID) ON DELETE CASCADE,
  CONSTRAINT fk_sgm_student FOREIGN KEY (StudentID) REFERENCES students(StudentID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP PROCEDURE IF EXISTS mig011_clomode;
CREATE PROCEDURE mig011_clomode()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'grade_columns' AND COLUMN_NAME = 'CloMode'
  ) THEN
    ALTER TABLE grade_columns ADD COLUMN CloMode ENUM('NONE','MAP','DIRECT') NOT NULL DEFAULT 'NONE' AFTER SortOrder;
  END IF;
END;
CALL mig011_clomode();
DROP PROCEDURE IF EXISTS mig011_clomode;
