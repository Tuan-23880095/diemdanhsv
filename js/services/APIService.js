/* js/services/APIService.js — Lớp duy nhất được phép gọi fetch */

class APIService {

  constructor(baseUrl) {
    this.baseUrl = baseUrl;
    this.deviceId = APIService.maMay();
  }

  /* Mã máy ngẫu nhiên, giữ trong localStorage — phiếu thi có giám sát chỉ cho một máy / MSSV (docs/04 mục 39d). */
  static maMay() {
    const moi = () => (crypto && crypto.randomUUID ? crypto.randomUUID() : Date.now().toString(36) + Math.random().toString(36).slice(2)).replace(/[^A-Za-z0-9_-]/g, '');
    try {
      let m = localStorage.getItem('khtd_may');
      if (!m || m.length < 8) { m = moi(); localStorage.setItem('khtd_may', m); }
      return m;
    } catch (e) { return APIService._mayTam || (APIService._mayTam = moi()); }
  }

  /**
   * Bóc phong bì { status, message, data } của backend.
   * Ném Error khi status === 'error' để controller bắt một chỗ.
   */
  _unwrap(json) {
    if (!json || typeof json !== 'object') {
      throw new Error('Máy chủ trả về dữ liệu không đọc được.');
    }
    if (json.status === 'error') throw new Error(json.message);
    return json.data;
  }

  async get(action, params = {}) {
    const url = new URL(this.baseUrl);
    url.searchParams.set('action', action);
    if (/^khtd/.test(action) && params.deviceId === undefined) url.searchParams.set('deviceId', this.deviceId);
    Object.keys(params).forEach(k => {
      if (params[k] !== undefined && params[k] !== null) url.searchParams.set(k, params[k]);
    });

    const res = await fetch(url.toString(), { method: 'GET', redirect: 'follow' });
    if (!res.ok) throw new Error('Không kết nối được máy chủ (HTTP ' + res.status + ').');
    return this._unwrap(await res.json());
  }

  /**
   * QUAN TRỌNG — hai điều không được đổi:
   *
   * 1. Content-Type là 'text/plain', KHÔNG phải 'application/json'.
   *    Apps Script không trả lời được request preflight OPTIONS;
   *    'text/plain' là kiểu không kích hoạt preflight.
   *
   * 2. KHÔNG dùng mode:'no-cors'. Đó là nợ kỹ thuật số 2 của bản cũ —
   *    với no-cors trình duyệt luôn trả response rỗng, nên trang báo
   *    "Thành công" kể cả khi máy chủ lỗi. Phải đọc được phản hồi thật.
   */
  async post(action, payload = {}) {
    const res = await fetch(this.baseUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'text/plain;charset=utf-8' },
      redirect: 'follow',
      body: JSON.stringify(Object.assign({ action }, /^khtd/.test(action) ? { deviceId: this.deviceId } : {}, payload))
    });
    if (!res.ok) throw new Error('Không kết nối được máy chủ (HTTP ' + res.status + ').');
    return this._unwrap(await res.json());
  }

  /* ---- Các lời gọi cụ thể ---- */

  ping()                              { return this.get('ping'); }
  studentHistory(mssv, classId)       { return this.get('studentHistory', { mssv, classId }); }
  liveRoster(token, sessionId)        { return this.get('liveRoster', { token, sessionId }); }
  listClasses(token)                  { return this.get('listClasses', { token }); }
  listSessions(token, classId)        { return this.get('listSessions', { token, classId }); }

  login(username, password)           { return this.post('login', { username, password }); }
  logout(token)                       { return this.post('logout', { token }); }
  openAttendance(token, sessionId, o) { return this.post('openAttendance', Object.assign({ token, sessionId }, o || {})); }
  closeAttendance(token, sessionId)   { return this.post('closeAttendance', { token, sessionId }); }
  checkin(payload)                    { return this.post('checkin', payload); }

  /* ---- Xem điểm: xác minh hai bước qua email ----
     myGrades KHÔNG nhận mssv. Danh tính nằm trong token đã xác minh, nên
     không thể truyền MSSV của bạn khác vào để xem trộm điểm. */
  requestGradeCode(mssv)              { return this.post('requestGradeCode', { mssv }); }
  verifyGradeCode(mssv, code)         { return this.post('verifyGradeCode', { mssv, code }); }
  myGrades(token)                     { return this.get('myGrades', { token }); }

  /* ---- Quản trị (GĐ7, api/lib/admin.php) — mọi lời gọi đều cần token giảng viên/admin ---- */
  adminListCourses(token)             { return this.get('adminListCourses', { token }); }
  adminListLecturers(token)           { return this.get('adminListLecturers', { token }); }
  adminListClasses(token)             { return this.get('adminListClasses', { token }); }
  adminListRoster(token, classId)     { return this.get('adminListRoster', { token, classId }); }
  adminListSessions(token, classId)   { return this.get('adminListSessions', { token, classId }); }
  adminSaveCourse(token, c)           { return this.post('adminSaveCourse', Object.assign({ token }, c)); }

  /* ---- Tài khoản giảng viên — chỉ ADMIN; mọi lệnh ghi cần confirmPassword (api/lib/admin_users.php) ---- */
  adminListUsers(token)               { return this.get('adminListUsers', { token }); }
  adminCreateUser(token, u)           { return this.post('adminCreateUser', Object.assign({ token }, u)); }
  adminUpdateUser(token, u)           { return this.post('adminUpdateUser', Object.assign({ token }, u)); }
  adminResetUserPassword(token, u)    { return this.post('adminResetUserPassword', Object.assign({ token }, u)); }
  adminSetUserStatus(token, u)        { return this.post('adminSetUserStatus', Object.assign({ token }, u)); }
  adminSaveClass(token, c)            { return this.post('adminSaveClass', Object.assign({ token }, c)); }
  adminSaveSession(token, s)          { return this.post('adminSaveSession', Object.assign({ token }, s)); }
  adminSaveStudent(token, s)          { return this.post('adminSaveStudent', Object.assign({ token }, s)); }
  adminEnroll(token, classId, s)      { return this.post('adminEnroll', Object.assign({ token, classId }, s)); }
  adminUnenroll(token, classId, mssv) { return this.post('adminUnenroll', { token, classId, mssv }); }
  adminImportRoster(token, classId, csv, dryRun) {
    return this.post('adminImportRoster', { token, classId, csv, dryRun: !!dryRun });
  }

  /* ---- Điểm & chuyên cần (GĐ8, api/lib/grading.php) ---- */
  adminAttendanceReport(token, classId)     { return this.get('adminAttendanceReport', { token, classId }); }
  adminApplyAttendanceScore(token, classId) { return this.post('adminApplyAttendanceScore', { token, classId }); }
  adminGradesReport(token, classId)         { return this.get('adminGradesReport', { token, classId }); }
  adminImportGrades(token, classId, csv, dryRun) {
    return this.post('adminImportGrades', { token, classId, csv, dryRun: !!dryRun });
  }
  adminSessionAttendance(token, sessionId)  { return this.get('adminSessionAttendance', { token, sessionId }); }
  adminSetAttendance(token, sessionId, marks) { return this.post('adminSetAttendance', { token, sessionId, marks }); }
  /* ---- Điểm & CLO (api/lib/clo.php) ---- */
  cloCourseSetup(token, courseId)        { return this.get('cloCourseSetup', { token, courseId }); }
  cloClassSetup(token, classId)          { return this.get('cloClassSetup', { token, classId }); }
  cloScores(token, classId, columnId)    { return this.get('cloScores', { token, classId, columnId }); }
  cloReport(token, scope)                { return this.get('cloReport', Object.assign({ token }, scope)); }
  cloSaveClo(token, courseId, c)         { return this.post('cloSaveClo', Object.assign({ token, courseId }, c)); }
  cloSaveSettings(token, courseId, s)    { return this.post('cloSaveSettings', Object.assign({ token, courseId }, s)); }
  cloSaveColumn(token, classId, c)       { return this.post('cloSaveColumn', Object.assign({ token, classId }, c)); }
  cloCopyStructure(token, fromClassId, toClassId) { return this.post('cloCopyStructure', { token, fromClassId, toClassId }); }
  cloSaveGroups(token, classId, assignments) { return this.post('cloSaveGroups', { token, classId, assignments }); }
  cloKtExams(token, classId)             { return this.get('cloKtExams', { token, classId }); }
  cloKtScores(token, classId, examId)    { return this.get('cloKtScores', { token, classId, examId }); }
  cloImportKtClos(token, courseId)       { return this.post('cloImportKtClos', { token, courseId }); }
  cloSaveScores(token, classId, columnId, rows) { return this.post('cloSaveScores', { token, classId, columnId, rows }); }
  adminCheckinAudit(token, scope)           { return this.get('adminCheckinAudit', Object.assign({ token }, scope)); }

  /* ---- GĐ11: phiếu học tập online KHTĐ (api/lib/khtd.php) ---- */
  khtdLogin(mssv, code)                       { return this.post('khtdLogin', { mssv, code }); }
  khtdListWorksheets(token)                   { return this.get('khtdListWorksheets', { token }); }
  khtdGetWorksheet(token, worksheetId)        { return this.get('khtdGetWorksheet', { token, worksheetId }); }
  khtdSaveDraft(token, worksheetId, answers)  { return this.post('khtdSaveDraft', { token, worksheetId, answers }); }
  khtdSubmit(token, worksheetId, answers)     { return this.post('khtdSubmit', { token, worksheetId, answers }); }
  khtdSeedWorksheets(token, classId, bo, chiSo) { return this.post('khtdSeedWorksheets', Object.assign({ token, classId }, bo ? { bo } : {}, chiSo ? { chiSo } : {})); }
  khtdMoPhongThi(token, worksheetId)          { return this.post('khtdMoPhongThi', { token, worksheetId }); }
  khtdGuiEmailBai(token, submissionId)        { return this.post('khtdGuiEmailBai', { token, submissionId }); }
  khtdSetWorksheetStatus(token, worksheetId, status, closeAt) { return this.post('khtdSetWorksheetStatus', { token, worksheetId, status, closeAt }); }
  khtdLecturerList(token, classId)            { return this.get('khtdLecturerList', { token, classId }); }
  khtdLecturerSubmission(token, submissionId) { return this.get('khtdLecturerSubmission', { token, submissionId }); }
  khtdLecturerGrade(token, submissionId, finalScore, note, sendEmail) { return this.post('khtdLecturerGrade', { token, submissionId, finalScore, note, sendEmail: !!sendEmail }); }
  khtdExportCsv(token, classId)               { return this.get('khtdExportCsv', { token, classId }); }
  khtdRegrade(token, submissionId)            { return this.post('khtdRegrade', { token, submissionId }); }
  khtdAiTest(token, fresh)                    { return this.get('khtdAiTest', { token, fresh: fresh ? 1 : '' }); }
  khtdActiveCode(token, classId)              { return this.get('khtdActiveCode', { token, classId }); }
  khtdRetake(token, worksheetId)              { return this.post('khtdRetake', { token, worksheetId }); }
  khtdSetWorksheetPolicy(token, worksheetId, maxAttempts, scorePolicy) { return this.post('khtdSetWorksheetPolicy', { token, worksheetId, maxAttempts, scorePolicy }); }
  khtdGrantRetake(token, submissionId)        { return this.post('khtdGrantRetake', { token, submissionId }); }
  khtdUploadPhoto(token, worksheetId, sectionId, row, image) { return this.post('khtdUploadPhoto', { token, worksheetId, sectionId, row, image }); }
  khtdLogEvent(token, worksheetId, type, detail) { return this.post('khtdLogEvent', { token, worksheetId, type, detail }); }
  khtdGsUnlock(token, worksheetId, pin)       { return this.post('khtdGsUnlock', { token, worksheetId, pin }); }
  khtdGsBoard(token, worksheetId)             { return this.get('khtdGsBoard', { token, worksheetId }); }
  khtdThi(token, worksheetId, op, extra)      { return this.post('khtdThi', Object.assign({ token, worksheetId, op }, extra || {})); }
  khtdReviewLogin(mssv, code)                 { return this.post('khtdReviewLogin', { mssv, code }); }
  khtdReviewCode(token, classId, op, days)    { return this.post('khtdReviewCode', { token, classId, op, days }); }
  khtdStats(token, classId)                   { return this.get('khtdStats', { token, classId }); }
  /* ---- Phiếu luyện thi cuối khóa (api/lib/khtd_exam.php, docs/04 mục 33) ---- */
  khtdStartExam(token, worksheetId, count)    { return this.post('khtdStartExam', { token, worksheetId, count }); }
  khtdSetExamKey(token, worksheetId, text)    { return this.post('khtdSetExamKey', { token, worksheetId, text }); }
  khtdPracticeBoard(token, worksheetId)       { return this.get('khtdPracticeBoard', { token, worksheetId }); }
  /* ---- GĐ12: lưu trữ cuối học kỳ (api/lib/archive.php) ---- */
  archivePreview(token, classId)              { return this.get('archivePreview', { token, classId }); }
  archiveList(token)                          { return this.get('archiveList', { token }); }
  archiveReset(token, classId, password, confirmCode) { return this.post('archiveReset', { token, classId, password, confirmCode }); }
}
