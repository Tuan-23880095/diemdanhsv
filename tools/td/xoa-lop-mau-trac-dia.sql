-- Gỡ LỚP MẪU chạy thử Trắc địa (chỉ xoá các bản ghi có mã TDMAU do lop-mau-trac-dia.sql tạo).
SET NAMES utf8mb4;
DELETE FROM khtd_photos WHERE WorksheetID IN (SELECT WorksheetID FROM khtd_worksheets WHERE ClassID = 'CLS_TDMAU0001');
DELETE FROM khtd_submissions WHERE WorksheetID IN (SELECT WorksheetID FROM khtd_worksheets WHERE ClassID = 'CLS_TDMAU0001');
DELETE FROM khtd_extra_attempts WHERE WorksheetID IN (SELECT WorksheetID FROM khtd_worksheets WHERE ClassID = 'CLS_TDMAU0001');
DELETE FROM khtd_worksheets WHERE ClassID = 'CLS_TDMAU0001';
DELETE FROM attendance WHERE SessionID = 'SES_TDMAU0001';
DELETE FROM attendance_keys WHERE SessionID = 'SES_TDMAU0001';
DELETE FROM sessions WHERE ClassID = 'CLS_TDMAU0001';
DELETE FROM enrollments WHERE ClassID = 'CLS_TDMAU0001';
DELETE FROM students WHERE StudentID LIKE 'STU_TDMAU%';
DELETE FROM classes WHERE ClassID = 'CLS_TDMAU0001';
DELETE FROM courses WHERE CourseID = 'CRS_TDMAU0001';
