-- =====================================================================
--  db/migrations/012-oppm.sql — Phân hệ "Thực hành quản lý dự án trên một trang (OPPM)"
--  Thiết kế: docs/08-THIETKE-OPPM.md · docs/01 PHẦN K.
--
--  Nguyên tắc riêng của phân hệ (docs/08 mục 3):
--    - Mọi bảng mang tiền tố oppm_.
--    - Lõi OPPM KHÔNG trỏ thẳng vào bảng students: người học đi qua oppm_learners
--      (Source = 'SV' → students.StudentID; 'HS' → tài khoản học sinh, mở sau).
--    - Phần chấm tự động gọi là "hệ thống" (cột Sys*); GV duyệt mới thành điểm chính thức.
--    - Không lưu IP, thiết bị, GPS trong các bảng oppm_ (dữ liệu có thể của học sinh vị thành niên).
--    - Xoá mềm bằng Status; nhật ký thao tác chỉ INSERT.
--
--  Cách chạy: php tools/migrate.php --yes (SSH), hoặc hPanel → phpMyAdmin → chọn CSDL →
--  tab SQL → dán toàn bộ file → Go. Chạy lại an toàn (IF NOT EXISTS; ALTER ENUM ghi đè cùng giá trị).
-- =====================================================================

SET NAMES utf8mb4;

-- Token đăng nhập phân hệ OPPM cho người học (hạn do api quyết định).
ALTER TABLE auth_tokens MODIFY Kind ENUM('LECTURER','GRADE','KHTD','OPPM') NOT NULL;

-- 1 — Người học: lớp trung gian giữa lõi OPPM và nguồn tài khoản
CREATE TABLE IF NOT EXISTS oppm_learners (
  LearnerID   VARCHAR(40)  NOT NULL,                 -- LRN_xxxxxxxxxxxx
  Source      ENUM('SV','HS') NOT NULL DEFAULT 'SV',
  RefID       VARCHAR(40)  NOT NULL,                 -- SV: students.StudentID · HS: mã tài khoản học sinh
  DisplayName VARCHAR(120) NOT NULL,
  Level       ENUM('DH','THPT','THCS') NOT NULL DEFAULT 'DH',
  ResearchConsent TINYINT(1) NOT NULL DEFAULT 0,      -- 1 = đồng ý dùng dữ liệu ẩn danh cho nghiên cứu
  ConsentAt   DATETIME NULL,
  Status      ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (LearnerID),
  UNIQUE KEY uq_oppm_learner_ref (Source, RefID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2 — Lớp OPPM (SV: gắn với classes.ClassID; HS: lớp bên ngoài, chỉ có nhãn)
CREATE TABLE IF NOT EXISTS oppm_cohorts (
  CohortID    VARCHAR(40)  NOT NULL,                 -- OCH_xxxxxxxxxxxx
  Source      ENUM('SV','HS') NOT NULL DEFAULT 'SV',
  ClassID     VARCHAR(40)  NULL,                     -- chỉ dùng khi Source = 'SV'
  Label       VARCHAR(120) NOT NULL,
  Level       ENUM('DH','THPT','THCS') NOT NULL DEFAULT 'DH',
  OwnerUserID VARCHAR(40)  NOT NULL,                 -- users.UserID của GV phụ trách
  Status      ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (CohortID),
  KEY idx_oppm_cohort_class (ClassID),
  CONSTRAINT fk_oppm_cohort_class FOREIGN KEY (ClassID) REFERENCES classes(ClassID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oppm_cohort_members (
  CohortID   VARCHAR(40) NOT NULL,
  LearnerID  VARCHAR(40) NOT NULL,
  Status     ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (CohortID, LearnerID),
  KEY idx_oppm_cm_learner (LearnerID),
  CONSTRAINT fk_oppm_cm_cohort  FOREIGN KEY (CohortID)  REFERENCES oppm_cohorts(CohortID),
  CONSTRAINT fk_oppm_cm_learner FOREIGN KEY (LearnerID) REFERENCES oppm_learners(LearnerID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3 — Nhóm làm dự án. SV: đồng bộ từ student_groups (SourceGroupID); HS: tạo trực tiếp.
CREATE TABLE IF NOT EXISTS oppm_teams (
  TeamID        VARCHAR(40) NOT NULL,                -- OTM_xxxxxxxxxxxx
  CohortID      VARCHAR(40) NOT NULL,
  SourceGroupID VARCHAR(40) NULL,                    -- student_groups.GroupID nếu lấy từ nhóm có sẵn
  Name          VARCHAR(60) NOT NULL,
  Status        ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (TeamID),
  UNIQUE KEY uq_oppm_team_name (CohortID, Name),
  CONSTRAINT fk_oppm_team_cohort FOREIGN KEY (CohortID) REFERENCES oppm_cohorts(CohortID),
  CONSTRAINT fk_oppm_team_group  FOREIGN KEY (SourceGroupID) REFERENCES student_groups(GroupID) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oppm_team_members (
  TeamID     VARCHAR(40) NOT NULL,
  LearnerID  VARCHAR(40) NOT NULL,
  Role       ENUM('LEADER','MEMBER') NOT NULL DEFAULT 'MEMBER',
  PRIMARY KEY (TeamID, LearnerID),
  KEY idx_oppm_tm_learner (LearnerID),
  CONSTRAINT fk_oppm_tm_team    FOREIGN KEY (TeamID)    REFERENCES oppm_teams(TeamID) ON DELETE CASCADE,
  CONSTRAINT fk_oppm_tm_learner FOREIGN KEY (LearnerID) REFERENCES oppm_learners(LearnerID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4 — Tình huống và thang đánh giá (có cấp độ để mở rộng cho học sinh)
CREATE TABLE IF NOT EXISTS oppm_scenarios (
  ScenarioID  VARCHAR(40)  NOT NULL,                 -- OSC_xxxxxxxxxxxx
  Code        VARCHAR(30)  NOT NULL,                 -- vd THUC-DIA-01
  Title       VARCHAR(200) NOT NULL,
  Level       ENUM('DH','THPT','THCS') NOT NULL DEFAULT 'DH',
  BriefJSON   MEDIUMTEXT   NOT NULL,                 -- bối cảnh, mục tiêu gợi ý, ngân sách, số kỳ báo cáo
  EventsJSON  MEDIUMTEXT   NULL,                     -- kho biến cố mô phỏng theo kỳ
  Status      ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedBy   VARCHAR(40)  NULL,
  CreatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UpdatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (ScenarioID),
  UNIQUE KEY uq_oppm_scenario_code (Code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oppm_rubrics (
  RubricID     VARCHAR(40)  NOT NULL,                -- ORB_xxxxxxxxxxxx
  Code         VARCHAR(30)  NOT NULL,                -- vd OPPM-DH-v1, OPPM-THPT-v1
  Level        ENUM('DH','THPT','THCS') NOT NULL DEFAULT 'DH',
  CriteriaJSON MEDIUMTEXT   NOT NULL,                -- danh sách năng lực, mô tả 4 mức, trọng số
  Status       ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (RubricID),
  UNIQUE KEY uq_oppm_rubric_code (Code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5 — Bài giao: một tình huống giao cho một lớp, theo một chế độ
CREATE TABLE IF NOT EXISTS oppm_assignments (
  AssignmentID  VARCHAR(40)  NOT NULL,               -- OAS_xxxxxxxxxxxx
  CohortID      VARCHAR(40)  NOT NULL,
  ScenarioID    VARCHAR(40)  NOT NULL,
  RubricID      VARCHAR(40)  NOT NULL,
  Mode          ENUM('GROUP','INDIVIDUAL_PRE','INDIVIDUAL_POST','INDIVIDUAL') NOT NULL DEFAULT 'GROUP',
  Title         VARCHAR(200) NOT NULL,
  PeriodCount   TINYINT UNSIGNED NOT NULL DEFAULT 4, -- số kỳ báo cáo (kỳ 0 = lập phiếu)
  WeightsJSON   TEXT NULL,                           -- tỉ trọng điểm, mặc định docs/08 mục 5
  GradeColumnID VARCHAR(40)  NULL,                   -- đẩy điểm cuối vào cột điểm của lớp (tuỳ chọn)
  OpenAt        DATETIME NULL,
  CloseAt       DATETIME NULL,
  Status        ENUM('DRAFT','OPEN','CLOSED','HIDDEN') NOT NULL DEFAULT 'DRAFT',
  CreatedBy     VARCHAR(40)  NULL,
  CreatedAt     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UpdatedAt     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (AssignmentID),
  KEY idx_oppm_asg_cohort (CohortID, Status),
  CONSTRAINT fk_oppm_asg_cohort   FOREIGN KEY (CohortID)      REFERENCES oppm_cohorts(CohortID),
  CONSTRAINT fk_oppm_asg_scenario FOREIGN KEY (ScenarioID)    REFERENCES oppm_scenarios(ScenarioID),
  CONSTRAINT fk_oppm_asg_rubric   FOREIGN KEY (RubricID)      REFERENCES oppm_rubrics(RubricID),
  CONSTRAINT fk_oppm_asg_gcol     FOREIGN KEY (GradeColumnID) REFERENCES grade_columns(GradeColumnID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6 — Dự án: bài làm của MỘT nhóm (Mode GROUP) hoặc MỘT người học (Mode INDIVIDUAL_*)
CREATE TABLE IF NOT EXISTS oppm_projects (
  ProjectID    VARCHAR(40) NOT NULL,                 -- OPJ_xxxxxxxxxxxx
  AssignmentID VARCHAR(40) NOT NULL,
  TeamID       VARCHAR(40) NULL,
  LearnerID    VARCHAR(40) NULL,
  CurrentPeriod TINYINT UNSIGNED NOT NULL DEFAULT 0,
  Status       ENUM('ACTIVE','DONE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (ProjectID),
  UNIQUE KEY uq_oppm_prj_team (AssignmentID, TeamID),
  UNIQUE KEY uq_oppm_prj_learner (AssignmentID, LearnerID),
  CONSTRAINT fk_oppm_prj_asg     FOREIGN KEY (AssignmentID) REFERENCES oppm_assignments(AssignmentID),
  CONSTRAINT fk_oppm_prj_team    FOREIGN KEY (TeamID)       REFERENCES oppm_teams(TeamID),
  CONSTRAINT fk_oppm_prj_learner FOREIGN KEY (LearnerID)    REFERENCES oppm_learners(LearnerID),
  CONSTRAINT ck_oppm_prj_owner CHECK ((TeamID IS NULL) <> (LearnerID IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7 — Phiếu OPPM: một phiên bản cho mỗi kỳ (kỳ 0 = lập phiếu, 1..n = báo cáo)
CREATE TABLE IF NOT EXISTS oppm_sheets (
  SheetID      VARCHAR(40) NOT NULL,                 -- OSH_xxxxxxxxxxxx
  ProjectID    VARCHAR(40) NOT NULL,
  PeriodNo     TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ContentJSON  MEDIUMTEXT  NOT NULL,                 -- mục tiêu, nhiệm vụ, ma trận, thời gian, chủ trì, chi phí, tóm tắt & dự báo
  Status       ENUM('DRAFT','SUBMITTED','SYS_GRADED','FINAL') NOT NULL DEFAULT 'DRAFT',
  SubmittedBy  VARCHAR(40) NULL,                     -- oppm_learners.LearnerID
  SubmittedAt  DATETIME NULL,
  SysScore     DECIMAL(4,2) NULL,                    -- điểm hệ thống đề xuất (0–10)
  SysJSON      MEDIUMTEXT  NULL,                     -- mức từng năng lực + nhận xét của hệ thống
  SysGradedAt  DATETIME NULL,
  FinalScore   DECIMAL(4,2) NULL,                    -- điểm GV duyệt
  FinalNote    TEXT NULL,
  GradedBy     VARCHAR(40) NULL,
  GradedAt     DATETIME NULL,
  CreatedAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UpdatedAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (SheetID),
  UNIQUE KEY uq_oppm_sheet_period (ProjectID, PeriodNo),
  KEY idx_oppm_sheet_status (Status),
  CONSTRAINT fk_oppm_sheet_prj FOREIGN KEY (ProjectID) REFERENCES oppm_projects(ProjectID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8 — Nhiệm vụ (tách khỏi JSON để tính đóng góp cá nhân và tiến độ)
CREATE TABLE IF NOT EXISTS oppm_tasks (
  TaskID         VARCHAR(40)  NOT NULL,              -- OTK_xxxxxxxxxxxx
  ProjectID      VARCHAR(40)  NOT NULL,
  Code           VARCHAR(10)  NOT NULL,              -- T1, T2…
  Title          VARCHAR(200) NOT NULL,
  OwnerLearnerID VARCHAR(40)  NULL,                  -- người chủ trì (cột "A" trên phiếu)
  PlanStart      TINYINT UNSIGNED NULL,              -- tuần bắt đầu dự kiến
  PlanEnd        TINYINT UNSIGNED NULL,
  PlanCost       DECIMAL(12,2) NULL,
  SortOrder      INT NOT NULL DEFAULT 0,
  Status         ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (TaskID),
  UNIQUE KEY uq_oppm_task_code (ProjectID, Code),
  KEY idx_oppm_task_owner (OwnerLearnerID),
  CONSTRAINT fk_oppm_task_prj   FOREIGN KEY (ProjectID)      REFERENCES oppm_projects(ProjectID),
  CONSTRAINT fk_oppm_task_owner FOREIGN KEY (OwnerLearnerID) REFERENCES oppm_learners(LearnerID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Trạng thái nhiệm vụ ở từng kỳ báo cáo (ba màu + xong)
CREATE TABLE IF NOT EXISTS oppm_task_status (
  TaskID      VARCHAR(40) NOT NULL,
  PeriodNo    TINYINT UNSIGNED NOT NULL,
  Status      ENUM('NOT_STARTED','ON_TRACK','AT_RISK','LATE','DONE') NOT NULL DEFAULT 'NOT_STARTED',
  ActualCost  DECIMAL(12,2) NULL,
  Note        VARCHAR(500) NULL,
  UpdatedBy   VARCHAR(40) NULL,                      -- oppm_learners.LearnerID
  UpdatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (TaskID, PeriodNo),
  CONSTRAINT fk_oppm_ts_task FOREIGN KEY (TaskID) REFERENCES oppm_tasks(TaskID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9 — Biến cố mô phỏng phát ra cho dự án và cách người học phản ứng
CREATE TABLE IF NOT EXISTS oppm_events (
  EventID      VARCHAR(40) NOT NULL,                 -- OEV_xxxxxxxxxxxx
  ProjectID    VARCHAR(40) NOT NULL,
  PeriodNo     TINYINT UNSIGNED NOT NULL,
  EventCode    VARCHAR(30) NOT NULL,                 -- mã trong oppm_scenarios.EventsJSON
  PayloadJSON  TEXT NULL,
  ReleasedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  RespondedAt  DATETIME NULL,
  RespondedBy  VARCHAR(40) NULL,                     -- oppm_learners.LearnerID
  ResponseJSON TEXT NULL,
  PRIMARY KEY (EventID),
  KEY idx_oppm_evt_prj (ProjectID, PeriodNo),
  CONSTRAINT fk_oppm_evt_prj FOREIGN KEY (ProjectID) REFERENCES oppm_projects(ProjectID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10 — Nhật ký học tập kiểu xAPI (ai · làm gì · trên đối tượng nào). Chỉ INSERT. Không IP/thiết bị.
CREATE TABLE IF NOT EXISTS oppm_activity (
  ActivityID  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ProjectID   VARCHAR(40) NOT NULL,
  LearnerID   VARCHAR(40) NULL,                      -- NULL = do hệ thống phát sinh
  Verb        VARCHAR(30) NOT NULL,                  -- created | edited | submitted | responded | reviewed | viewed
  ObjectType  VARCHAR(30) NOT NULL,                  -- sheet | task | objective | cost | event | summary
  ObjectID    VARCHAR(40) NULL,
  PeriodNo    TINYINT UNSIGNED NULL,
  DataJSON    TEXT NULL,
  CreatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (ActivityID),
  KEY idx_oppm_act_prj (ProjectID, CreatedAt),
  KEY idx_oppm_act_learner (LearnerID, CreatedAt)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11 — Đánh giá chéo trong nhóm (tính hệ số đóng góp)
CREATE TABLE IF NOT EXISTS oppm_peer_reviews (
  AssignmentID VARCHAR(40) NOT NULL,
  ReviewerID   VARCHAR(40) NOT NULL,                 -- oppm_learners.LearnerID
  RevieweeID   VARCHAR(40) NOT NULL,                 -- tự đánh giá: ReviewerID = RevieweeID
  TeamID       VARCHAR(40) NOT NULL,
  ScoresJSON   TEXT NOT NULL,                        -- điểm theo từng tiêu chí đóng góp (1–5)
  Total        DECIMAL(5,2) NOT NULL,
  Comment      VARCHAR(1000) NULL,
  CreatedAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UpdatedAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (AssignmentID, ReviewerID, RevieweeID),
  KEY idx_oppm_pr_team (TeamID),
  CONSTRAINT fk_oppm_pr_asg  FOREIGN KEY (AssignmentID) REFERENCES oppm_assignments(AssignmentID),
  CONSTRAINT fk_oppm_pr_team FOREIGN KEY (TeamID)       REFERENCES oppm_teams(TeamID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12 — Điểm theo từng năng lực của thang đánh giá
CREATE TABLE IF NOT EXISTS oppm_rubric_scores (
  ScoreID       VARCHAR(40) NOT NULL,                -- ORS_xxxxxxxxxxxx
  SheetID       VARCHAR(40) NOT NULL,
  LearnerID     VARCHAR(40) NULL,                    -- NULL = điểm của cả nhóm
  CriterionCode VARCHAR(20) NOT NULL,                -- NL1…NL6
  LevelNo       TINYINT UNSIGNED NOT NULL,           -- 1–4
  Source        ENUM('SYS','GV','SELF') NOT NULL,
  ScoredBy      VARCHAR(40) NULL,
  Note          VARCHAR(500) NULL,
  CreatedAt     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (ScoreID),
  KEY idx_oppm_rs_sheet (SheetID, Source),
  CONSTRAINT fk_oppm_rs_sheet FOREIGN KEY (SheetID) REFERENCES oppm_sheets(SheetID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13 — Tự nhìn lại sau mỗi kỳ báo cáo
CREATE TABLE IF NOT EXISTS oppm_reflections (
  AssignmentID VARCHAR(40) NOT NULL,
  LearnerID    VARCHAR(40) NOT NULL,
  PeriodNo     TINYINT UNSIGNED NOT NULL,
  AnswersJSON  TEXT NOT NULL,
  SelfLevel    TINYINT UNSIGNED NULL,                -- tự xếp mức 1–4
  CreatedAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UpdatedAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (AssignmentID, LearnerID, PeriodNo),
  CONSTRAINT fk_oppm_rf_asg     FOREIGN KEY (AssignmentID) REFERENCES oppm_assignments(AssignmentID),
  CONSTRAINT fk_oppm_rf_learner FOREIGN KEY (LearnerID)    REFERENCES oppm_learners(LearnerID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14 — Kết quả tổng hợp mỗi người học (công thức docs/08 mục 5)
CREATE TABLE IF NOT EXISTS oppm_results (
  CohortID        VARCHAR(40) NOT NULL,
  LearnerID       VARCHAR(40) NOT NULL,
  GroupScore      DECIMAL(4,2) NULL,                 -- điểm phiếu nhóm (GV duyệt)
  PeerFactor      DECIMAL(4,3) NULL,                 -- hệ số đóng góp, đã giới hạn
  IndividualScore DECIMAL(4,2) NULL,                 -- phiếu cá nhân cuối kỳ
  PreScore        DECIMAL(4,2) NULL,                 -- phiếu cá nhân đầu kỳ (chỉ để đo tiến bộ)
  ProcessScore    DECIMAL(4,2) NULL,
  SelfScore       DECIMAL(4,2) NULL,
  FinalScore      DECIMAL(4,2) NULL,
  DetailJSON      TEXT NULL,
  ComputedAt      DATETIME NULL,
  PublishedAt     DATETIME NULL,                     -- lúc đẩy vào grades
  PublishedBy     VARCHAR(40) NULL,
  PRIMARY KEY (CohortID, LearnerID),
  CONSTRAINT fk_oppm_res_cohort  FOREIGN KEY (CohortID)  REFERENCES oppm_cohorts(CohortID),
  CONSTRAINT fk_oppm_res_learner FOREIGN KEY (LearnerID) REFERENCES oppm_learners(LearnerID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
