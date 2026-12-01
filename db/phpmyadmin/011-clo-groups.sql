-- =====================================================================
--  db/phpmyadmin/011-clo-groups.sql — BẢN DÁN VÀO phpMyAdmin của migration 011
--  (cùng nội dung db/migrations/011-clo-groups.sql nhưng KHÔNG dùng CREATE PROCEDURE:
--  tab SQL của phpMyAdmin cắt câu ở dấu ; bên trong BEGIN…END nên bản gốc bị lỗi giữa chừng).
--
--  Cách chạy: hPanel → Databases → phpMyAdmin → chọn CSDL của diemdanhsv → tab SQL →
--  dán TOÀN BỘ file → Go. Chạy lại nhiều lần an toàn. Cần MariaDB (Hostinger dùng MariaDB)
--  vì câu ALTER cuối dùng "ADD COLUMN IF NOT EXISTS".
--  Kiểm tra sau khi chạy:  SHOW COLUMNS FROM grade_columns LIKE 'CloMode';  → phải ra 1 dòng.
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

ALTER TABLE grade_columns ADD COLUMN IF NOT EXISTS CloMode ENUM('NONE','MAP','DIRECT') NOT NULL DEFAULT 'NONE' AFTER SortOrder;
