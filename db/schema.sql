-- =====================================================================
--  db/schema.sql — CSDL MySQL/MariaDB cho Web điểm danh (bản độc lập)
--  Thay cho 12 sheet của Google Sheets (gas/01-Schema.gs).
--
--  Cách dùng trên Hostinger:
--    hPanel → Websites → Manage → Databases → phpMyAdmin → chọn CSDL
--    → tab Import → chọn file này → Go.
--
--  Nguyên tắc giữ nguyên từ thiết kế (docs/01-THIETKE-kien-truc.md):
--    - ID dạng chuỗi có tiền tố (STD_xxx, CLS_xxx…), KHÔNG dùng số dòng (C.1)
--    - Cặp StudentID + SessionID là duy nhất (D.8 lớp 3) → UNIQUE KEY
--    - Xoá mềm bằng cột Status, giữ CreatedAt
--    - 12_AUDIT_LOG bắt buộc (D.8 lớp 6)
--  Tên bảng/cột giữ đúng như tên sheet/cột cũ để chuyển dữ liệu 1-1.
--  Chạy lại nhiều lần an toàn (IF NOT EXISTS).
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- 01 — Tài khoản giảng viên / admin
CREATE TABLE IF NOT EXISTS users (
  UserID        VARCHAR(40)  NOT NULL,
  Username      VARCHAR(60)  NOT NULL,
  FullName      VARCHAR(120) NOT NULL,
  Email         VARCHAR(160) NULL,
  PasswordHash  VARCHAR(255) NOT NULL,          -- dùng password_hash() của PHP
  Salt          VARCHAR(64)  NULL,              -- chỉ để nhận hash cũ từ Apps Script
  Role          ENUM('ADMIN','LECTURER','STUDENT') NOT NULL DEFAULT 'LECTURER',
  Status        ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (UserID),
  UNIQUE KEY uq_users_username (Username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 02 — Môn học (Course ≠ Class, thiết kế C.1)
CREATE TABLE IF NOT EXISTS courses (
  CourseID      VARCHAR(40)  NOT NULL,
  CourseCode    VARCHAR(30)  NOT NULL,
  CourseName    VARCHAR(200) NOT NULL,
  Credits       DECIMAL(4,1) NULL,
  TheoryHours   INT NULL,
  PracticeHours INT NULL,
  Status        ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (CourseID),
  KEY idx_courses_code (CourseCode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 03 — Lớp mở trong học kỳ; toạ độ phòng học theo lớp (D.3)
CREATE TABLE IF NOT EXISTS classes (
  ClassID        VARCHAR(40) NOT NULL,
  CourseID       VARCHAR(40) NOT NULL,
  LecturerID     VARCHAR(40) NOT NULL,
  ClassCode      VARCHAR(40) NOT NULL,
  Semester       VARCHAR(10) NULL,
  AcademicYear   VARCHAR(20) NULL,
  RoomLat        DECIMAL(10,7) NULL,
  RoomLng        DECIMAL(10,7) NULL,
  AllowedRadiusM INT NOT NULL DEFAULT 100,
  Status         ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (ClassID),
  KEY idx_classes_lecturer (LecturerID),
  KEY idx_classes_course (CourseID),
  -- KHÔNG đặt khoá ngoại trên LecturerID: cột này lưu DANH SÁCH UserID cách
  -- nhau bởi dấu phẩy ("1607,2015" — thiết kế D.9, gas/11-FixRealData.gs,
  -- docs/04-API-PHP.md mục 4). Khoá ngoại sẽ từ chối mọi lớp có 2 giảng viên.
  -- Ứng dụng tự kiểm từng UserID khi ghi (api/lib/admin.php adminSaveClass).
  -- CSDL đã tạo trước đó: chạy db/migrations/003-classes-lecturerid-csv.sql.
  CONSTRAINT fk_classes_course   FOREIGN KEY (CourseID)   REFERENCES courses(CourseID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 04 — Sinh viên (MSSV lưu dạng CHUỖI để không mất số 0 đầu)
CREATE TABLE IF NOT EXISTS students (
  StudentID  VARCHAR(40)  NOT NULL,
  MSSV       VARCHAR(12)  NOT NULL,
  FullName   VARCHAR(120) NOT NULL,
  Email      VARCHAR(160) NULL,
  Status     ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (StudentID),
  UNIQUE KEY uq_students_mssv (MSSV)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 05 — Ghi danh: nhiều-nhiều Student ↔ Class (D.8 lớp 2)
CREATE TABLE IF NOT EXISTS enrollments (
  EnrollmentID VARCHAR(40) NOT NULL,
  StudentID    VARCHAR(40) NOT NULL,
  ClassID      VARCHAR(40) NOT NULL,
  Status       ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (EnrollmentID),
  UNIQUE KEY uq_enroll (StudentID, ClassID),
  KEY idx_enroll_class (ClassID),
  CONSTRAINT fk_enroll_student FOREIGN KEY (StudentID) REFERENCES students(StudentID),
  CONSTRAINT fk_enroll_class   FOREIGN KEY (ClassID)   REFERENCES classes(ClassID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 06 — Buổi học / thời khoá biểu
CREATE TABLE IF NOT EXISTS sessions (
  SessionID  VARCHAR(40) NOT NULL,
  ClassID    VARCHAR(40) NOT NULL,
  SessionNo  INT NOT NULL,
  `Date`     DATE NULL,
  DayOfWeek  VARCHAR(20) NULL,
  StartTime  VARCHAR(5)  NULL,     -- 'HH:MM'
  EndTime    VARCHAR(5)  NULL,
  Content    TEXT NULL,
  Status     ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (SessionID),
  KEY idx_sessions_class (ClassID, SessionNo),
  CONSTRAINT fk_sessions_class FOREIGN KEY (ClassID) REFERENCES classes(ClassID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 07 — Điểm danh; khoá nghiệp vụ StudentID + SessionID (D.8 lớp 3)
CREATE TABLE IF NOT EXISTS attendance (
  AttendanceID VARCHAR(40) NOT NULL,
  StudentID    VARCHAR(40) NOT NULL,
  SessionID    VARCHAR(40) NOT NULL,
  Status       ENUM('PRESENT','LATE','ABSENT','EXCUSED') NOT NULL,
  CheckInTime  DATETIME NULL,
  GpsLat       DECIMAL(10,7) NULL,
  GpsLng       DECIMAL(10,7) NULL,
  GpsAccuracy  DECIMAL(8,1)  NULL,
  DistanceM    DECIMAL(9,1)  NULL,
  GpsFlag      ENUM('VALID','OUT_OF_RANGE','LOW_ACCURACY','NO_GPS') NULL,
  IP           VARCHAR(45) NULL,   -- đủ cho IPv6; PHP lấy từ REMOTE_ADDR
  OS           VARCHAR(40) NULL,
  Browser      VARCHAR(40) NULL,
  DeviceType   VARCHAR(20) NULL,
  DeviceHash   VARCHAR(64) NULL,
  Note         VARCHAR(500) NULL,
  CreatedAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (AttendanceID),
  UNIQUE KEY uq_att_student_session (StudentID, SessionID),
  KEY idx_att_session (SessionID),
  KEY idx_att_device (SessionID, DeviceHash),
  CONSTRAINT fk_att_student FOREIGN KEY (StudentID) REFERENCES students(StudentID),
  CONSTRAINT fk_att_session FOREIGN KEY (SessionID) REFERENCES sessions(SessionID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 08 — Mã điểm danh 4 ký tự; LateAfter tách khỏi EndTime (D.2)
CREATE TABLE IF NOT EXISTS attendance_keys (
  KeyID     VARCHAR(40) NOT NULL,
  SessionID VARCHAR(40) NOT NULL,
  Code      CHAR(4)     NOT NULL,
  StartTime DATETIME NOT NULL,
  LateAfter DATETIME NOT NULL,
  EndTime   DATETIME NOT NULL,
  Status    ENUM('OPEN','CLOSED') NOT NULL DEFAULT 'OPEN',
  CreatedBy VARCHAR(40) NULL,
  CreatedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (KeyID),
  KEY idx_keys_session (SessionID, Status),
  KEY idx_keys_code (Code, Status),
  CONSTRAINT fk_keys_session FOREIGN KEY (SessionID) REFERENCES sessions(SessionID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 09 — Cột điểm động (C.4)
CREATE TABLE IF NOT EXISTS grade_columns (
  GradeColumnID VARCHAR(40) NOT NULL,
  ClassID       VARCHAR(40) NOT NULL,
  Name          VARCHAR(100) NOT NULL,
  Weight        DECIMAL(5,2) NOT NULL DEFAULT 0,
  SortOrder     INT NOT NULL DEFAULT 0,
  CloMode       ENUM('NONE','MAP','DIRECT') NOT NULL DEFAULT 'NONE',  -- migration 011
  Status        ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  CreatedAt     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (GradeColumnID),
  -- Một lớp không có hai đầu điểm cùng tên: grading_ensure_column() tra theo
  -- (ClassID, Name) nên trùng tên sẽ sinh hai cột, cộng trọng số hai lần
  -- (GĐ9 review lần 2, L6). CSDL đã tạo trước: migration 004.
  UNIQUE KEY uq_gcol_class_name (ClassID, Name),
  KEY idx_gcol_class (ClassID, SortOrder),
  CONSTRAINT fk_gcol_class FOREIGN KEY (ClassID) REFERENCES classes(ClassID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10 — Điểm
CREATE TABLE IF NOT EXISTS grades (
  GradeID       VARCHAR(40) NOT NULL,
  StudentID     VARCHAR(40) NOT NULL,
  ClassID       VARCHAR(40) NOT NULL,
  GradeColumnID VARCHAR(40) NOT NULL,
  Score         DECIMAL(5,2) NULL,
  UpdatedBy     VARCHAR(40) NULL,
  UpdatedAt     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (GradeID),
  UNIQUE KEY uq_grade (StudentID, GradeColumnID),
  KEY idx_grades_class (ClassID),
  CONSTRAINT fk_grades_student FOREIGN KEY (StudentID)     REFERENCES students(StudentID),
  CONSTRAINT fk_grades_class   FOREIGN KEY (ClassID)       REFERENCES classes(ClassID),
  CONSTRAINT fk_grades_col     FOREIGN KEY (GradeColumnID) REFERENCES grade_columns(GradeColumnID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11 — Khiếu nại
CREATE TABLE IF NOT EXISTS complaints (
  ComplaintID VARCHAR(40) NOT NULL,
  StudentID   VARCHAR(40) NOT NULL,
  ClassID     VARCHAR(40) NULL,
  Type        ENUM('ATTENDANCE','GRADE','OTHER') NOT NULL,
  TargetID    VARCHAR(40) NULL,
  Content     TEXT NOT NULL,
  CreatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  Status      ENUM('PENDING','PROCESSING','RESOLVED','REJECTED') NOT NULL DEFAULT 'PENDING',
  Response    TEXT NULL,
  ResolvedBy  VARCHAR(40) NULL,
  ResolvedAt  DATETIME NULL,
  PRIMARY KEY (ComplaintID),
  KEY idx_compl_student (StudentID),
  KEY idx_compl_status (Status),
  CONSTRAINT fk_compl_student FOREIGN KEY (StudentID) REFERENCES students(StudentID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12 — Nhật ký — BẮT BUỘC (D.8 lớp 6). Chỉ INSERT, không UPDATE/DELETE.
CREATE TABLE IF NOT EXISTS audit_log (
  LogID      VARCHAR(40) NOT NULL,
  `Time`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  Actor      VARCHAR(40) NULL,
  ActorRole  VARCHAR(20) NULL,
  Action     VARCHAR(60) NOT NULL,
  TargetType VARCHAR(30) NULL,
  TargetID   VARCHAR(40) NULL,
  Data       JSON NULL,
  IP         VARCHAR(45) NULL,
  PRIMARY KEY (LogID),
  KEY idx_audit_time (`Time`),
  KEY idx_audit_target (TargetType, TargetID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  Hai bảng MỚI, thay cho CacheService của Apps Script
-- ---------------------------------------------------------------------

-- Token đăng nhập giảng viên (6 giờ) và token xem điểm của sinh viên
CREATE TABLE IF NOT EXISTS auth_tokens (
  Token      CHAR(64)    NOT NULL,           -- bin2hex(random_bytes(32))
  Kind       ENUM('LECTURER','GRADE','KHTD','OPPM') NOT NULL,   -- KHTD: phiếu online (GĐ11); OPPM: migration 012
  SubjectID  VARCHAR(40) NOT NULL,           -- UserID hoặc StudentID
  ExpiresAt  DATETIME    NOT NULL,
  CreatedAt  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (Token),
  KEY idx_tokens_exp (ExpiresAt)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mã xác minh gửi qua email khi sinh viên xem điểm (requestGradeCode).
-- SendCount/WindowStartAt thay 'gcount_' (giới hạn 5 lần gửi / 24h cuộn),
-- LastSentAt thay 'gsent_' (cooldown 60s chống bấm trùng) của bản Apps
-- Script cũ (gas/08-GradeService.gs) — bổ sung ở GĐ3, xem docs/04-API-PHP.md
-- mục 10.1. Một dòng/sinh viên, ghi đè mỗi lần xin mã mới (không xoá dòng
-- khi mã hết hạn, để giữ được lịch sử gửi cho giới hạn 24h).
CREATE TABLE IF NOT EXISTS grade_codes (
  StudentID     VARCHAR(40) NOT NULL,
  CodeHash      VARCHAR(255) NOT NULL,     -- hash('sha256', mã) — không lưu mã thô
  Attempts      INT NOT NULL DEFAULT 0,
  ExpiresAt     DATETIME NOT NULL,
  SendCount     INT NOT NULL DEFAULT 0,    -- số lần gửi trong cửa sổ 24h hiện tại
  WindowStartAt DATETIME NULL,             -- mốc bắt đầu cửa sổ 24h (cuộn, không theo ngày lịch)
  LastSentAt    DATETIME NULL,             -- lần gửi gần nhất — cooldown 60s
  CreatedAt     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (StudentID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bộ đếm giới hạn tần suất theo IP / tên đăng nhập (M4 — review bảo mật,
-- docs/05-GD5-smoke-review.md; code api/lib/ratelimit.php; docs/04 mục 19).
-- Bảng thứ 15, thêm sau GĐ9 — CSDL đã chạy schema cũ dùng
-- db/migrations/005-rate-limits.sql. Không chứa dữ liệu sinh viên; dòng cũ
-- hơn 1 ngày được code tự dọn.
CREATE TABLE IF NOT EXISTS rate_limits (
  Bucket      VARCHAR(32) NOT NULL,            -- login_ip | login_user | checkin_ip | gradecode_req_ip | gradecode_ver_ip
  ClientKey   VARCHAR(64) NOT NULL,            -- IP hoặc tên đăng nhập (chữ thường)
  WindowStart DATETIME    NOT NULL,            -- mốc mở cửa sổ hiện tại
  Hits        INT         NOT NULL DEFAULT 0,  -- số lượt trong cửa sổ
  PRIMARY KEY (Bucket, ClientKey),
  KEY idx_rl_window (WindowStart)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GĐ11 — phiếu học tập online KHTĐ (xem db/migrations/006-khtd-worksheets.sql)


CREATE TABLE IF NOT EXISTS khtd_worksheets (
  WorksheetID VARCHAR(40) NOT NULL,                 -- WSH_xxxxxxxxxxxx
  ClassID     VARCHAR(40) NOT NULL,
  No          TINYINT     NOT NULL,                 -- số thứ tự phiếu (1..6)
  Title       VARCHAR(200) NOT NULL,
  SchemaJSON  MEDIUMTEXT  NOT NULL,                 -- cấu trúc phiếu: sections, rubric, answer_hints
  OpenAt      DATETIME NULL,                        -- NULL = mở ngay
  CloseAt     DATETIME NULL,                        -- NULL = không hạn
  Status      ENUM('OPEN','CLOSED','HIDDEN') NOT NULL DEFAULT 'OPEN',
  MaxAttempts TINYINT UNSIGNED NOT NULL DEFAULT 1,  -- số lần nộp tối đa; 0 = không giới hạn (migration 007)
  ScorePolicy ENUM('BEST','LAST') NOT NULL DEFAULT 'BEST', -- điểm tính: cao nhất / lần cuối
  CreatedBy   VARCHAR(40) NULL,
  CreatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UpdatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (WorksheetID),
  UNIQUE KEY uq_ws_class_no (ClassID, No),
  KEY idx_ws_class (ClassID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS khtd_submissions (
  SubmissionID VARCHAR(40) NOT NULL,                -- SUB_xxxxxxxxxxxx
  WorksheetID  VARCHAR(40) NOT NULL,
  StudentID    VARCHAR(40) NOT NULL,
  AttemptNo    TINYINT UNSIGNED NOT NULL DEFAULT 1,  -- lần làm thứ mấy (migration 007)
  AnswersJSON  MEDIUMTEXT  NOT NULL,                -- bài làm (nháp hoặc đã nộp)
  Status       ENUM('DRAFT','SUBMITTED','AI_GRADED','FINAL') NOT NULL DEFAULT 'DRAFT',
  SubmittedAt  DATETIME NULL,
  AiScore      DECIMAL(4,2) NULL,                   -- điểm Gemini đề xuất (0–10)
  AiJSON       MEDIUMTEXT NULL,                     -- điểm từng tiêu chí + nhận xét (JSON)
  AiModel      VARCHAR(60) NULL,
  AiGradedAt   DATETIME NULL,
  FinalScore   DECIMAL(4,2) NULL,                   -- điểm GV duyệt
  FinalNote    TEXT NULL,
  GradedBy     VARCHAR(40) NULL,
  GradedAt     DATETIME NULL,
  EmailSentAt  DATETIME NULL,
  EmailTo      VARCHAR(190) NULL,
  CreatedAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UpdatedAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (SubmissionID),
  UNIQUE KEY uq_sub_student_ws_attempt (StudentID, WorksheetID, AttemptNo),
  KEY idx_sub_ws (WorksheetID, Status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lượt làm lại giảng viên cấp thêm cho từng sinh viên (migration 007)
CREATE TABLE IF NOT EXISTS khtd_extra_attempts (
  WorksheetID VARCHAR(40) NOT NULL,
  StudentID   VARCHAR(40) NOT NULL,
  Extra       TINYINT UNSIGNED NOT NULL DEFAULT 0,
  GrantedBy   VARCHAR(40) NULL,
  UpdatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (WorksheetID, StudentID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ảnh chụp mẫu vật trong phiếu online (migration 008)
CREATE TABLE IF NOT EXISTS khtd_photos (
  PhotoID     VARCHAR(40)  NOT NULL,
  WorksheetID VARCHAR(40)  NOT NULL,
  StudentID   VARCHAR(40)  NOT NULL,
  SectionID   VARCHAR(40)  NOT NULL,
  RowIdx      TINYINT UNSIGNED NOT NULL,
  FileName    VARCHAR(80)  NOT NULL,
  Mime        VARCHAR(40)  NOT NULL,
  Bytes       INT UNSIGNED NOT NULL,
  Width       SMALLINT UNSIGNED NULL,
  Height      SMALLINT UNSIGNED NULL,
  CreatedAt   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (PhotoID),
  KEY idx_photo_owner (WorksheetID, StudentID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lưu trữ cuối học kỳ: thống kê ẩn danh của lớp đã kết thúc (migration 009)
CREATE TABLE IF NOT EXISTS class_archives (
  ArchiveID     VARCHAR(40)  NOT NULL,              -- ARC_xxxxxxxxxxxx
  ClassID       VARCHAR(40)  NOT NULL,
  ClassCode     VARCHAR(40)  NOT NULL,
  CourseCode    VARCHAR(30)  NULL,
  CourseName    VARCHAR(200) NULL,
  Semester      VARCHAR(10)  NULL,
  AcademicYear  VARCHAR(20)  NULL,
  LecturerName  VARCHAR(120) NULL,
  StudentsCount INT NOT NULL DEFAULT 0,
  Status        ENUM('PACKAGED','RESET') NOT NULL DEFAULT 'PACKAGED',
  StatsJSON     MEDIUMTEXT NULL,                    -- ảnh chụp thống kê ẩn danh
  PackageName   VARCHAR(160) NULL,
  PackageBytes  BIGINT NULL,
  PackageSha256 CHAR(64) NULL,
  PackagedAt    DATETIME NULL,
  PackagedBy    VARCHAR(40) NULL,
  DeletedJSON   TEXT NULL,                          -- số dòng/tệp đã xoá theo bảng
  SafetyFile    VARCHAR(200) NULL,                  -- bản cứu dữ liệu chữ (giữ 30 ngày)
  ResetAt       DATETIME NULL,
  ResetBy       VARCHAR(40) NULL,
  CreatedAt     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (ArchiveID),
  UNIQUE KEY uq_archive_class (ClassID),
  KEY idx_archive_course (CourseCode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Phòng tương tác trực tiếp của trang trình chiếu bài giảng (dkv/trinhchieu.html ↔ dkv/sv.html),
-- docs/04-API-PHP.md mục 36; code api/lib/liveroom.php. CSDL đã có dùng
-- db/migrations/010-live-rooms.sql. Mỗi phòng có mã 5 ký tự riêng; câu trả lời luôn lọc
-- theo RoomID nên các lớp học song song không lẫn dữ liệu. Phòng quá 14 ngày tự xoá.
CREATE TABLE IF NOT EXISTS live_rooms (
  RoomID      VARCHAR(40)  NOT NULL,                 -- LRM_xxxxxxxxxxxx
  Code        CHAR(5)      NOT NULL,                 -- mã phòng sinh viên nhập / quét QR
  HostKeyHash CHAR(64)     NOT NULL,                 -- sha256(khoá trang trình chiếu)
  LessonCode  VARCHAR(20)  NOT NULL,                 -- mã bài giảng, vd 4-1
  ClassID     VARCHAR(40)  NULL,                     -- gắn qua mã điểm danh (tuỳ chọn)
  SessionID   VARCHAR(40)  NULL,
  Label       VARCHAR(120) NULL,                     -- tên lớp hiển thị
  Status      ENUM('OPEN','CLOSED') NOT NULL DEFAULT 'OPEN',
  CreatedIp   VARCHAR(45)  NULL,
  CreatedAt   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ExpiresAt   DATETIME     NOT NULL,
  ClosedAt    DATETIME     NULL,
  PRIMARY KEY (RoomID),
  KEY idx_live_code (Code, Status),
  KEY idx_live_created (CreatedAt)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS live_responses (
  ResponseID  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  RoomID      VARCHAR(40)  NOT NULL,
  Kind        ENUM('quiz','group','qa') NOT NULL,
  LessonCode  VARCHAR(20)  NOT NULL,
  MSSV        VARCHAR(15)  NOT NULL,
  StudentName VARCHAR(80)  NOT NULL,
  InRoster    TINYINT(1)   NULL,                     -- 1/0 khi phòng gắn lớp; NULL khi không gắn
  QIndex      SMALLINT     NULL,                     -- quiz: số thứ tự câu (từ 0)
  Choice      CHAR(1)      NULL,                     -- quiz: A/B/C/D
  GroupName   VARCHAR(80)  NULL,                     -- bài nhóm
  Body        TEXT         NULL,                     -- nội dung nhóm / câu hỏi
  ClientIp    VARCHAR(45)  NULL,
  CreatedAt   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (ResponseID),
  UNIQUE KEY uq_live_quiz (RoomID, LessonCode, QIndex, MSSV),
  KEY idx_live_room (RoomID, ResponseID),
  CONSTRAINT fk_live_room FOREIGN KEY (RoomID) REFERENCES live_rooms(RoomID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- CLO + nhóm sinh viên (migration 011, docs/04 mục 44)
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

-- ---------------------------------------------------------------------
--  Phân hệ OPPM — thực hành quản lý dự án trên một trang (migration 012,
--  docs/08-THIETKE-OPPM.md). Bảng tiền tố oppm_.
-- ---------------------------------------------------------------------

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
  SurveyOpen  TINYINT(1)   NOT NULL DEFAULT 0,       -- mở khảo sát cuối kỳ (migration 015)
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
  CurrentPeriod TINYINT UNSIGNED NOT NULL DEFAULT 0, -- kỳ đang mở (migration 013)
  PeerOpen      TINYINT(1) NOT NULL DEFAULT 0,       -- mở đánh giá chéo & tự nhìn lại (migration 014)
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
  UpdatedBy    VARCHAR(40) NULL,                     -- người học sửa gần nhất (migration 013)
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

-- 8b — Sổ minh chứng từng nhiệm vụ (chỉ ghi thêm): giao việc (khi nào, cuộc họp nào, hạn, tiêu chí) → người A xác nhận nhận việc →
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
  Seq           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, -- thứ tự ghi (migration 014): mức hiện hành = Seq lớn nhất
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
  UNIQUE KEY uq_oppm_rs_seq (Seq),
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

-- 13b — Khảo sát cuối kỳ (migration 015): SUS 10 câu, mức hữu ích từng phần, câu hỏi mở. docs/09.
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

-- 14 — Kết quả tổng hợp mỗi người học (công thức docs/08 mục 5). DetailJSON giữ cách tính và căn cứ.
CREATE TABLE IF NOT EXISTS oppm_results (
  CohortID        VARCHAR(40) NOT NULL,
  LearnerID       VARCHAR(40) NOT NULL,
  GroupScore      DECIMAL(4,2) NULL,                 -- điểm phiếu nhóm (GV duyệt)
  PeerFactor      DECIMAL(4,3) NULL,                 -- hệ số đóng góp, đã giới hạn
  PeerFactorOverride DECIMAL(4,3) NULL,              -- f do GV sửa tay (migration 014)
  IndividualScore DECIMAL(4,2) NULL,                 -- phiếu cá nhân cuối kỳ
  PreScore        DECIMAL(4,2) NULL,                 -- phiếu cá nhân đầu kỳ (chỉ để đo tiến bộ)
  BasicScore      DECIMAL(4,2) NULL,                 -- C: bộ kỹ năng cơ bản (KC1–KC4, từ bài tập online)
  SkillScore      DECIMAL(4,2) NULL,                 -- K: kỹ năng làm việc nhóm & tự học (KN1–KN6)
  AttitudeScore   DECIMAL(4,2) NULL,                 -- T: thái độ (TD1–TD3)
  FinalScore      DECIMAL(4,2) NULL,
  DetailJSON      TEXT NULL,
  SourceJSON      TEXT NULL,                         -- bài giao + tỉ trọng dùng để tính (migration 014)
  ComputedAt      DATETIME NULL,
  PublishedAt     DATETIME NULL,                     -- lúc đẩy vào grades
  PublishedBy     VARCHAR(40) NULL,
  PRIMARY KEY (CohortID, LearnerID),
  CONSTRAINT fk_oppm_res_cohort  FOREIGN KEY (CohortID)  REFERENCES oppm_cohorts(CohortID),
  CONSTRAINT fk_oppm_res_learner FOREIGN KEY (LearnerID) REFERENCES oppm_learners(LearnerID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
