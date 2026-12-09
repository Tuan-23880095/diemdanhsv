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
--    - Người học phải chấp thuận Thỏa thuận tham gia, GV phải ký Cam kết bảo mật trước khi
--      dùng phân hệ (oppm_agreements / oppm_agreement_acceptances).
--    - Mọi điểm theo tiêu chí phải kèm căn cứ từ nhật ký (oppm_rubric_scores.EvidenceJSON).
--
--  Cách chạy: php tools/migrate.php --yes (SSH). Dán vào phpMyAdmin thì dùng db/phpmyadmin/012-oppm.sql
--  (bản không có CREATE PROCEDURE). Chạy lại an toàn (IF NOT EXISTS; ALTER ENUM ghi đè cùng giá trị).
-- =====================================================================

SET NAMES utf8mb4;

-- Nâng cấp từ bản nháp đầu của migration 012 (PR #150, 18 bảng — oppm_cohorts chưa có cột JoinCode).
-- Bản đó chưa có trang nào dùng nên các bảng phải RỖNG: khi đó xoá đi để tạo lại theo cấu trúc hiện hành.
-- Có dữ liệu thì DỪNG, không xoá gì (báo lỗi rõ). CSDL chưa từng chạy 012, hoặc đã là bản hiện hành: không làm gì.
DROP PROCEDURE IF EXISTS mig012_nang_cap;

CREATE PROCEDURE mig012_nang_cap()
BEGIN
  IF EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'oppm_cohorts')
     AND NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'oppm_cohorts' AND COLUMN_NAME = 'JoinCode') THEN
    IF (
      (SELECT COUNT(*) FROM oppm_rubric_scores) +
      (SELECT COUNT(*) FROM oppm_reflections) +
      (SELECT COUNT(*) FROM oppm_peer_reviews) +
      (SELECT COUNT(*) FROM oppm_activity) +
      (SELECT COUNT(*) FROM oppm_events) +
      (SELECT COUNT(*) FROM oppm_task_status) +
      (SELECT COUNT(*) FROM oppm_tasks) +
      (SELECT COUNT(*) FROM oppm_sheets) +
      (SELECT COUNT(*) FROM oppm_projects) +
      (SELECT COUNT(*) FROM oppm_assignments) +
      (SELECT COUNT(*) FROM oppm_rubrics) +
      (SELECT COUNT(*) FROM oppm_scenarios) +
      (SELECT COUNT(*) FROM oppm_team_members) +
      (SELECT COUNT(*) FROM oppm_teams) +
      (SELECT COUNT(*) FROM oppm_results) +
      (SELECT COUNT(*) FROM oppm_cohort_members) +
      (SELECT COUNT(*) FROM oppm_cohorts) +
      (SELECT COUNT(*) FROM oppm_learners)
    ) > 0 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'oppm_* ban cu da co du lieu: khong tu xoa. Sao luu, xoa 18 bang oppm_* bang tay roi chay lai 012.';
    END IF;
    DROP TABLE IF EXISTS oppm_rubric_scores;
    DROP TABLE IF EXISTS oppm_reflections;
    DROP TABLE IF EXISTS oppm_peer_reviews;
    DROP TABLE IF EXISTS oppm_activity;
    DROP TABLE IF EXISTS oppm_events;
    DROP TABLE IF EXISTS oppm_task_status;
    DROP TABLE IF EXISTS oppm_tasks;
    DROP TABLE IF EXISTS oppm_sheets;
    DROP TABLE IF EXISTS oppm_projects;
    DROP TABLE IF EXISTS oppm_assignments;
    DROP TABLE IF EXISTS oppm_rubrics;
    DROP TABLE IF EXISTS oppm_scenarios;
    DROP TABLE IF EXISTS oppm_team_members;
    DROP TABLE IF EXISTS oppm_teams;
    DROP TABLE IF EXISTS oppm_results;
    DROP TABLE IF EXISTS oppm_cohort_members;
    DROP TABLE IF EXISTS oppm_cohorts;
    DROP TABLE IF EXISTS oppm_learners;
  END IF;
END;

CALL mig012_nang_cap();
DROP PROCEDURE IF EXISTS mig012_nang_cap;

-- Token đăng nhập phân hệ OPPM cho người học (hạn do api quyết định).
ALTER TABLE auth_tokens MODIFY Kind ENUM('LECTURER','GRADE','KHTD','OPPM') NOT NULL;

-- 1 — Người học: lớp trung gian giữa lõi OPPM và nguồn tài khoản
CREATE TABLE IF NOT EXISTS oppm_learners (
  LearnerID   VARCHAR(40)  NOT NULL,                 -- LRN_xxxxxxxxxxxx
  Source      ENUM('SV','HS') NOT NULL DEFAULT 'SV',
  RefID       VARCHAR(40)  NOT NULL,                 -- SV: students.StudentID · HS: mã tài khoản học sinh
  DisplayName VARCHAR(120) NOT NULL,
  Level       ENUM('DH','THPT','THCS') NOT NULL DEFAULT 'DH',
  ResearchConsent TINYINT(1) NOT NULL DEFAULT 0,      -- bản sao nhanh của ResearchOptIn mới nhất (oppm_agreement_acceptances)
  ConsentAt   DATETIME NULL,
  Status      ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (LearnerID),
  UNIQUE KEY uq_oppm_learner_ref (Source, RefID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1b — Thỏa thuận tham gia (người học, phụ huynh) và Cam kết bảo mật (giáo viên), có phiên bản
CREATE TABLE IF NOT EXISTS oppm_agreements (
  AgreementID VARCHAR(40)  NOT NULL,                 -- OAG_xxxxxxxxxxxx
  Code        VARCHAR(30)  NOT NULL,                 -- vd TT-NGUOIHOC, CK-BAOMAT-GV
  Version     VARCHAR(10)  NOT NULL,                 -- vd 1.0
  Audience    ENUM('LEARNER','GUARDIAN','TEACHER') NOT NULL,
  Level       ENUM('ALL','DH','THPT','THCS') NOT NULL DEFAULT 'ALL',
  Title       VARCHAR(200) NOT NULL,
  BodyMD      MEDIUMTEXT   NOT NULL,                 -- toàn văn (Markdown) hiển thị khi chấp thuận
  BodySha256  CHAR(64)     NOT NULL,                 -- băm toàn văn, lưu kèm mỗi lần chấp thuận
  EffectiveAt DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  Status      ENUM('ACTIVE','RETIRED') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (AgreementID),
  UNIQUE KEY uq_oppm_agr_code_ver (Code, Version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oppm_agreement_acceptances (
  AcceptanceID VARCHAR(40) NOT NULL,                 -- OAC_xxxxxxxxxxxx
  AgreementID  VARCHAR(40) NOT NULL,
  PartyType    ENUM('LEARNER','GUARDIAN','TEACHER') NOT NULL,
  PartyID      VARCHAR(40) NOT NULL,                 -- LearnerID (người học, phụ huynh của người học đó) hoặc users.UserID
  CohortID     VARCHAR(40) NULL,                     -- chấp thuận cho lớp OPPM nào
  SignerName   VARCHAR(120) NOT NULL,                -- họ tên người bấm chấp thuận (phụ huynh: tên phụ huynh)
  BodySha256   CHAR(64)    NOT NULL,                 -- băm văn bản đúng lúc chấp thuận
  ResearchOptIn TINYINT(1) NOT NULL DEFAULT 0,       -- tuỳ chọn riêng: cho dùng dữ liệu ẩn danh để nghiên cứu
  AcceptedAt   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  WithdrawnAt  DATETIME    NULL,                     -- rút đồng ý nghiên cứu (không rút được phần chấm điểm khi còn học)
  PRIMARY KEY (AcceptanceID),
  UNIQUE KEY uq_oppm_acc (AgreementID, PartyType, PartyID, CohortID),
  KEY idx_oppm_acc_party (PartyType, PartyID),
  CONSTRAINT fk_oppm_acc_agr FOREIGN KEY (AgreementID) REFERENCES oppm_agreements(AgreementID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2 — Lớp OPPM (SV: gắn với classes.ClassID; HS: lớp bên ngoài, chỉ có nhãn)
CREATE TABLE IF NOT EXISTS oppm_cohorts (
  CohortID    VARCHAR(40)  NOT NULL,                 -- OCH_xxxxxxxxxxxx
  Source      ENUM('SV','HS') NOT NULL DEFAULT 'SV',
  ClassID     VARCHAR(40)  NULL,                     -- chỉ dùng khi Source = 'SV'
  Label       VARCHAR(120) NOT NULL,
  Level       ENUM('DH','THPT','THCS') NOT NULL DEFAULT 'DH',
  OwnerUserID VARCHAR(40)  NOT NULL,                 -- users.UserID của GV phụ trách
  JoinCode    CHAR(6)      NULL,                     -- mã lớp OPPM 6 ký tự: người học vào bằng MSSV + mã này
  JoinCodeExpiresAt DATETIME NULL,
  Status      ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (CohortID),
  UNIQUE KEY uq_oppm_cohort_code (JoinCode),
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

-- 10 — Nhật ký học tập kiểu xAPI (ai · làm gì · trên đối tượng nào · lúc nào). Chỉ INSERT. Không IP/thiết bị.
--      Là CĂN CỨ chấm điểm: người học xem được toàn bộ nhật ký của mình.
CREATE TABLE IF NOT EXISTS oppm_activity (
  ActivityID  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  CohortID    VARCHAR(40) NOT NULL,
  ProjectID   VARCHAR(40) NULL,                      -- NULL = hoạt động không gắn dự án (đăng nhập, đọc tài liệu…)
  LearnerID   VARCHAR(40) NULL,                      -- NULL = do hệ thống phát sinh
  Verb        VARCHAR(30) NOT NULL,                  -- docs/08 mục 6.2: logged_in | viewed | read | created | edited | submitted
                                                     -- | responded | commented | attended | reviewed | reflected | studied
  ObjectType  VARCHAR(30) NOT NULL,                  -- sheet | task | objective | cost | event | summary | resource | meeting | study
  ObjectID    VARCHAR(40) NULL,
  PeriodNo    TINYINT UNSIGNED NULL,
  DurationSec INT UNSIGNED NULL,                     -- thời gian thao tác/đọc (ước từ trình duyệt), nếu có
  DataJSON    TEXT NULL,                             -- giá trị trước/sau khi sửa, để truy vết
  CreatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (ActivityID),
  KEY idx_oppm_act_cohort (CohortID, CreatedAt),
  KEY idx_oppm_act_prj (ProjectID, CreatedAt),
  KEY idx_oppm_act_learner (LearnerID, CreatedAt)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11 — Đánh giá chéo trong nhóm (tính hệ số đóng góp)
CREATE TABLE IF NOT EXISTS oppm_peer_reviews (
  AssignmentID VARCHAR(40) NOT NULL,
  ReviewerID   VARCHAR(40) NOT NULL,                 -- oppm_learners.LearnerID
  RevieweeID   VARCHAR(40) NOT NULL,                 -- tự đánh giá: ReviewerID = RevieweeID
  ReviewerRole ENUM('SELF','PEER','LEADER') NOT NULL DEFAULT 'PEER',
  PeriodNo     TINYINT UNSIGNED NOT NULL DEFAULT 0,  -- 0 = cuối kỳ; 1..n = theo kỳ báo cáo
  TeamID       VARCHAR(40) NOT NULL,
  ScoresJSON   TEXT NOT NULL,                        -- mức 1–3 (Kém/Khá/Tốt) cho KN1–KN5, kèm Keep/Change
  Total        DECIMAL(5,2) NOT NULL,
  Comment      VARCHAR(1000) NULL,
  CreatedAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UpdatedAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (AssignmentID, PeriodNo, ReviewerID, RevieweeID),
  KEY idx_oppm_pr_team (TeamID),
  CONSTRAINT fk_oppm_pr_asg  FOREIGN KEY (AssignmentID) REFERENCES oppm_assignments(AssignmentID),
  CONSTRAINT fk_oppm_pr_team FOREIGN KEY (TeamID)       REFERENCES oppm_teams(TeamID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12 — Điểm theo từng năng lực của thang đánh giá
CREATE TABLE IF NOT EXISTS oppm_rubric_scores (
  ScoreID       VARCHAR(40) NOT NULL,                -- ORS_xxxxxxxxxxxx
  CohortID      VARCHAR(40) NOT NULL,
  SheetID       VARCHAR(40) NULL,                    -- NL*: gắn phiếu; KN*, TD*, KC*: NULL
  AssignmentID  VARCHAR(40) NULL,                    -- NL*, KN*, TD*: bài giao; KC*: NULL (căn cứ là bài tập)
  PeriodNo      TINYINT UNSIGNED NOT NULL DEFAULT 0,
  LearnerID     VARCHAR(40) NULL,                    -- NULL = điểm của cả nhóm
  CriterionCode VARCHAR(20) NOT NULL,                -- NL1…NL6 · KN1…KN6 · TD1…TD3 · KC1…KC4 (docs/08 mục 6–7)
  LevelNo       TINYINT UNSIGNED NOT NULL,           -- 1–4
  Source        ENUM('SYS','GV','SELF','PEER','LEADER') NOT NULL,
  ScoredBy      VARCHAR(40) NULL,
  EvidenceJSON  TEXT NULL,                           -- căn cứ: ActivityID, MeetingID, StudyID… và chỉ số đã tính
  Note          VARCHAR(500) NULL,
  CreatedAt     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (ScoreID),
  KEY idx_oppm_rs_sheet (SheetID, Source),
  KEY idx_oppm_rs_learner (CohortID, LearnerID, CriterionCode),
  CONSTRAINT fk_oppm_rs_sheet FOREIGN KEY (SheetID)      REFERENCES oppm_sheets(SheetID) ON DELETE CASCADE,
  CONSTRAINT fk_oppm_rs_asg   FOREIGN KEY (AssignmentID) REFERENCES oppm_assignments(AssignmentID),
  CONSTRAINT fk_oppm_rs_cohort FOREIGN KEY (CohortID)    REFERENCES oppm_cohorts(CohortID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12b — Họp nhóm: biên bản và điểm danh (căn cứ KN1 Tham dự & phối hợp, TD1 Chuyên cần)
CREATE TABLE IF NOT EXISTS oppm_meetings (
  MeetingID   VARCHAR(40) NOT NULL,                  -- OMT_xxxxxxxxxxxx
  ProjectID   VARCHAR(40) NOT NULL,
  PeriodNo    TINYINT UNSIGNED NULL,
  HeldAt      DATETIME NOT NULL,
  Mode        ENUM('OFFLINE','ONLINE') NOT NULL DEFAULT 'OFFLINE',
  MinutesJSON MEDIUMTEXT NULL,                       -- mục tiêu buổi họp, ý kiến, quyết định, phân công
  RecordedBy  VARCHAR(40) NOT NULL,                  -- thư ký (LearnerID)
  CreatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (MeetingID),
  KEY idx_oppm_mt_prj (ProjectID, HeldAt),
  CONSTRAINT fk_oppm_mt_prj FOREIGN KEY (ProjectID) REFERENCES oppm_projects(ProjectID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oppm_meeting_attendance (
  MeetingID   VARCHAR(40) NOT NULL,
  LearnerID   VARCHAR(40) NOT NULL,
  Status      ENUM('PRESENT','LATE','ABSENT_EXCUSED','ABSENT') NOT NULL,
  Contributions TINYINT UNSIGNED NOT NULL DEFAULT 0, -- số ý kiến ghi nhận trong biên bản
  ConfirmedAt DATETIME NULL,                         -- thành viên tự xác nhận biên bản
  PRIMARY KEY (MeetingID, LearnerID),
  CONSTRAINT fk_oppm_ma_mt      FOREIGN KEY (MeetingID) REFERENCES oppm_meetings(MeetingID) ON DELETE CASCADE,
  CONSTRAINT fk_oppm_ma_learner FOREIGN KEY (LearnerID) REFERENCES oppm_learners(LearnerID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12c — Tự học: kế hoạch tuần và nhật ký tự học (căn cứ KN6 Tự học)
CREATE TABLE IF NOT EXISTS oppm_self_study (
  StudyID     VARCHAR(40) NOT NULL,                  -- OST_xxxxxxxxxxxx
  AssignmentID VARCHAR(40) NOT NULL,
  LearnerID   VARCHAR(40) NOT NULL,
  Kind        ENUM('PLAN','LOG') NOT NULL,           -- PLAN: cam kết đầu tuần · LOG: một lần tự học
  WeekNo      TINYINT UNSIGNED NOT NULL,
  Minutes     SMALLINT UNSIGNED NOT NULL DEFAULT 0,  -- PLAN: số phút cam kết · LOG: số phút đã học
  Goal        VARCHAR(500) NULL,                     -- PLAN: mục tiêu học tuần này
  SourceTitle VARCHAR(300) NULL,                     -- LOG: tài liệu/nguồn đã đọc
  SourceURL   VARCHAR(500) NULL,
  CraapJSON   TEXT NULL,                             -- LOG: tự chấm nguồn theo C.R.A.A.P (5 mục, 1–3)
  Learned     TEXT NULL,                             -- LOG: điều học được, áp dụng vào việc nào (TaskID)
  TaskID      VARCHAR(40) NULL,
  CreatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (StudyID),
  KEY idx_oppm_st_learner (AssignmentID, LearnerID, WeekNo),
  CONSTRAINT fk_oppm_st_asg     FOREIGN KEY (AssignmentID) REFERENCES oppm_assignments(AssignmentID),
  CONSTRAINT fk_oppm_st_learner FOREIGN KEY (LearnerID)    REFERENCES oppm_learners(LearnerID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12d — Bộ kỹ năng cơ bản: bài tập – thực hành – chấm online (docs/08 mục 7)
--       KC1 Đặt mục tiêu · KC2 Quản lý thời gian · KC3 Đọc và tìm tài liệu · KC4 Viết và trình bày văn bản
CREATE TABLE IF NOT EXISTS oppm_exercises (
  ExerciseID  VARCHAR(40)  NOT NULL,                 -- OEX_xxxxxxxxxxxx
  SkillCode   ENUM('KC1','KC2','KC3','KC4') NOT NULL,
  Level       ENUM('DH','THPT','THCS') NOT NULL DEFAULT 'DH',
  Code        VARCHAR(30)  NOT NULL,                 -- vd KC1-B01
  Title       VARCHAR(200) NOT NULL,
  Kind        ENUM('QUIZ','PRACTICE','PRODUCT') NOT NULL,  -- trắc nghiệm · thực hành có khuôn · sản phẩm tự do
  SchemaJSON  MEDIUMTEXT   NOT NULL,                 -- câu hỏi/khuôn nhập, đáp án, tiêu chí chấm, gợi ý
  SortOrder   INT NOT NULL DEFAULT 0,
  Status      ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedBy   VARCHAR(40)  NULL,
  CreatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UpdatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (ExerciseID),
  UNIQUE KEY uq_oppm_ex_code (Code),
  KEY idx_oppm_ex_skill (SkillCode, Level, SortOrder)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bài tập giao cho một lớp OPPM (hạn, số lần làm, cách lấy điểm)
CREATE TABLE IF NOT EXISTS oppm_cohort_exercises (
  CohortID    VARCHAR(40) NOT NULL,
  ExerciseID  VARCHAR(40) NOT NULL,
  OpenAt      DATETIME NULL,
  CloseAt     DATETIME NULL,
  MaxAttempts TINYINT UNSIGNED NOT NULL DEFAULT 2,   -- 0 = không giới hạn
  ScorePolicy ENUM('BEST','LAST') NOT NULL DEFAULT 'BEST',
  Status      ENUM('OPEN','CLOSED','HIDDEN') NOT NULL DEFAULT 'OPEN',
  PRIMARY KEY (CohortID, ExerciseID),
  CONSTRAINT fk_oppm_ce_cohort FOREIGN KEY (CohortID)   REFERENCES oppm_cohorts(CohortID),
  CONSTRAINT fk_oppm_ce_ex     FOREIGN KEY (ExerciseID) REFERENCES oppm_exercises(ExerciseID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oppm_exercise_submissions (
  SubmissionID VARCHAR(40) NOT NULL,                 -- OXS_xxxxxxxxxxxx
  CohortID     VARCHAR(40) NOT NULL,
  ExerciseID   VARCHAR(40) NOT NULL,
  LearnerID    VARCHAR(40) NOT NULL,
  AttemptNo    TINYINT UNSIGNED NOT NULL DEFAULT 1,
  AnswersJSON  MEDIUMTEXT  NOT NULL,                 -- bài làm (nháp hoặc đã nộp)
  Status       ENUM('DRAFT','SUBMITTED','SYS_GRADED','FINAL') NOT NULL DEFAULT 'DRAFT',
  StartedAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  SubmittedAt  DATETIME NULL,
  SysScore     DECIMAL(4,2) NULL,                    -- QUIZ: điểm chính thức ngay · PRACTICE/PRODUCT: hệ thống đề xuất
  SysJSON      MEDIUMTEXT  NULL,                     -- điểm từng tiêu chí + nhận xét của hệ thống
  SysGradedAt  DATETIME NULL,
  FinalScore   DECIMAL(4,2) NULL,                    -- điểm GV duyệt
  FinalNote    TEXT NULL,
  GradedBy     VARCHAR(40) NULL,
  GradedAt     DATETIME NULL,
  UpdatedAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (SubmissionID),
  UNIQUE KEY uq_oppm_xs_attempt (CohortID, ExerciseID, LearnerID, AttemptNo),
  KEY idx_oppm_xs_status (ExerciseID, Status),
  CONSTRAINT fk_oppm_xs_ce      FOREIGN KEY (CohortID, ExerciseID) REFERENCES oppm_cohort_exercises(CohortID, ExerciseID),
  CONSTRAINT fk_oppm_xs_learner FOREIGN KEY (LearnerID) REFERENCES oppm_learners(LearnerID)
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

-- 14 — Kết quả tổng hợp mỗi người học (công thức docs/08 mục 5). DetailJSON giữ cách tính và căn cứ.
CREATE TABLE IF NOT EXISTS oppm_results (
  CohortID        VARCHAR(40) NOT NULL,
  LearnerID       VARCHAR(40) NOT NULL,
  GroupScore      DECIMAL(4,2) NULL,                 -- điểm phiếu nhóm (GV duyệt)
  PeerFactor      DECIMAL(4,3) NULL,                 -- hệ số đóng góp, đã giới hạn
  IndividualScore DECIMAL(4,2) NULL,                 -- phiếu cá nhân cuối kỳ
  PreScore        DECIMAL(4,2) NULL,                 -- phiếu cá nhân đầu kỳ (chỉ để đo tiến bộ)
  BasicScore      DECIMAL(4,2) NULL,                 -- C: bộ kỹ năng cơ bản (KC1–KC4, từ bài tập online)
  SkillScore      DECIMAL(4,2) NULL,                 -- K: kỹ năng làm việc nhóm & tự học (KN1–KN6)
  AttitudeScore   DECIMAL(4,2) NULL,                 -- T: thái độ (TD1–TD3)
  FinalScore      DECIMAL(4,2) NULL,
  DetailJSON      TEXT NULL,
  ComputedAt      DATETIME NULL,
  PublishedAt     DATETIME NULL,                     -- lúc đẩy vào grades
  PublishedBy     VARCHAR(40) NULL,
  PRIMARY KEY (CohortID, LearnerID),
  CONSTRAINT fk_oppm_res_cohort  FOREIGN KEY (CohortID)  REFERENCES oppm_cohorts(CohortID),
  CONSTRAINT fk_oppm_res_learner FOREIGN KEY (LearnerID) REFERENCES oppm_learners(LearnerID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
