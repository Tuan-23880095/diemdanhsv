/* js/controllers/AdminController.js — Trang quản trị (GĐ7): nối AdminView với APIService */

class AdminController {

  constructor(api, view) {
    this.api = api;
    this.view = view;
    this.token = null;
    this.role = null;
    this.classes = [];
    this.courses = [];
    this.sessions = [];
    this.rosterClassId = '';
    this.sessionClassId = '';
    this.gradeClassId = '';
    this.manualSessionId = null;
    this.audit = (typeof AuditView !== 'undefined') ? new AuditView() : null;
    this.auditSeq = 0;
    this.users = (typeof UserAdminView !== 'undefined') ? new UserAdminView() : null;
  }

  init() {
    const v = this.view;
    v.onLogin((u, p) => this.login(u, p));
    v.onLogout(() => this.logout());
    v.onTab(name => this.onTab(name));

    v.onClassNew(() => v.showClassForm(null));
    v.onClassCancel(() => v.hideClassForm());
    v.onClassEdit(id => v.showClassForm(this.classes.find(c => c.ClassID === id)));
    v.onClassSubmit(d => this.saveClass(d));

    v.onRosterClassChange(id => this.loadRoster(id));
    v.onEnrollSubmit(d => this.enroll(d));
    v.onUnenroll(mssv => this.unenroll(mssv));
    v.onCsvFile(csv => this.importRoster(csv, true));
    v.onCsvPreview(csv => this.importRoster(csv, true));
    v.onCsvImport(csv => this.importRoster(csv, false));

    v.onSessionClassChange(id => this.loadSessions(id));
    v.onSessionNew(() => v.showSessionForm(null, this.sessions.length + 1));
    v.onSessionCancel(() => v.hideSessionForm());
    v.onSessionEdit(id => v.showSessionForm(this.sessions.find(s => s.SessionID === id)));
    v.onSessionSubmit(d => this.saveSession(d));

    v.onManualOpen(id => this.openManual(id));
    v.onManualSave(marks => this.saveManual(marks));
    v.onManualClose(() => v.hideManual());
    v.onManualAllPresent();

    v.onGradeClassChange(id => this.loadGrades(id));
    v.onAttPreview(() => this.attendancePreview());
    v.onAttApply(() => this.attendanceApply());
    v.onGradeFile(csv => this.importGrades(csv, true));
    v.onGradePreview(csv => this.importGrades(csv, true));
    v.onGradeImport(csv => this.importGrades(csv, false));
    v.onGradeRefresh(() => this.loadGrades(this.gradeClassId));

    if (this.audit) {
      this.audit.onCourseChange(id => this.auditCourse(id));
      this.audit.onClassChange(id => this.auditClass(id));
      this.audit.onSessionChange(() => this.auditLoad());
      this.audit.onReload(() => this.auditLoad());
    }

    v.onCourseNew(() => v.showCourseForm(null));
    v.onCourseCancel(() => v.hideCourseForm());
    v.onCourseEdit(id => v.showCourseForm(this.courses.find(c => c.CourseID === id)));
    v.onCourseSubmit(d => this.saveCourse(d));

    if (this.users && this.users.ready) {
      this.users.onSubmit(d => this.saveUser(d));
      this.users.onActSubmit(d => this.userAction(d));
      this.users.onRowAction((act, id) => {
        const u = this.users.find(id);
        if (!u) return;
        if (act === 'edit') this.users.showForm(u); else this.users.showAct(act, u);
      });
    }

    // Cùng khoá sessionStorage với trang điểm danh → đăng nhập một lần dùng cả hai trang
    const saved = sessionStorage.getItem('dd_token');
    if (saved) {
      this.token = saved;
      this.role = sessionStorage.getItem('dd_role') || 'LECTURER';
      v.enterDashboard(sessionStorage.getItem('dd_name') || '', this.role);
      this.loadAll();
    }
  }

  /* ---- Phiên ---- */
  async login(username, password) {
    this.view.showLoginError('');
    try {
      const data = await this.api.login(username, password);
      this.token = data.token;
      this.role = data.role;
      sessionStorage.setItem('dd_token', data.token);
      sessionStorage.setItem('dd_name', data.fullName);
      sessionStorage.setItem('dd_role', data.role);
      this.view.enterDashboard(data.fullName, data.role);
      await this.loadAll();
    } catch (err) {
      this.view.showLoginError(err.message);
    }
  }

  logout() {
    if (this.token) this.api.logout(this.token).catch(() => {});
    this.token = null;
    ['dd_token', 'dd_name', 'dd_role'].forEach(k => sessionStorage.removeItem(k));
    if (this.users) this.users.reset();
    this.view.exitDashboard();
  }

  /** Mọi lỗi API đi qua đây: hết hạn phiên → đăng xuất, còn lại → toast. */
  fail(err) {
    this.view.toast(err.message, 'error');
    if (/hết hạn/.test(err.message)) this.logout();
  }

  onTab(name) {
    if (name === 'roster' && this.rosterClassId) this.loadRoster(this.rosterClassId);
    if (name === 'sessions' && this.sessionClassId) this.loadSessions(this.sessionClassId);
    if (name === 'grades' && this.gradeClassId) this.loadGrades(this.gradeClassId);
    if (name === 'audit' && this.audit && this.audit.data) this.auditLoad();
    if (name === 'users' && this.role === 'ADMIN') this.loadUsers();
  }

  /* ---- Nạp dữ liệu ---- */
  async loadAll() {
    try {
      await this.loadCourses();
      if (this.role === 'ADMIN') this.view.fillLecturerOptions(await this.api.adminListLecturers(this.token));
      await this.loadClasses();
    } catch (err) { this.fail(err); }
  }

  async loadCourses() {
    this.courses = await this.api.adminListCourses(this.token);
    this.view.renderCourses(this.courses);
    this.view.fillCourseOptions(this.courses);
  }

  async loadClasses() {
    this.classes = await this.api.adminListClasses(this.token);
    this.view.renderClasses(this.classes);
    this.view.fillClassPickers(this.classes);
    if (this.audit) this.audit.fillCourses(this.courses, this.classes);
  }

  /* ---- Đối chiếu giờ điểm danh (js/views/AuditView.js, api adminCheckinAudit) ---- */
  async auditCourse(courseId) {
    const a = this.audit;
    a.fillClasses(courseId ? this.classes.filter(c => c.CourseID === courseId) : []);
    if (!courseId) { a.fillSessions(null); a.clear(''); return; }
    await this.auditClass(a.el.cls.value);
  }

  async auditClass(classId) {
    const a = this.audit;
    if (!classId) {
      a.fillSessions(null); // cả môn → mọi buổi của mọi lớp
    } else {
      try { a.fillSessions(await this.api.adminListSessions(this.token, classId)); }
      catch (err) { this.fail(err); return; }
    }
    await this.auditLoad();
  }

  async auditLoad() {
    const a = this.audit, scope = a.scope();
    if (!scope.courseId && !scope.classId) return;
    const seq = ++this.auditSeq; // bỏ phản hồi cũ nếu người dùng đổi lựa chọn nhanh
    a.setLoading(true);
    try {
      const data = await this.api.adminCheckinAudit(this.token, scope);
      if (seq === this.auditSeq) a.render(data);
    } catch (err) {
      if (seq === this.auditSeq) { a.clear(''); this.fail(err); }
    } finally {
      if (seq === this.auditSeq) a.setLoading(false);
    }
  }

  async loadRoster(classId) {
    this.rosterClassId = classId;
    this.view.setRosterVisible(!!classId);
    if (!classId) return;
    try { this.view.renderRoster(await this.api.adminListRoster(this.token, classId)); }
    catch (err) { this.fail(err); }
  }

  async loadSessions(classId) {
    this.sessionClassId = classId;
    this.view.setSessionsVisible(!!classId);
    if (!classId) return;
    try {
      this.sessions = await this.api.adminListSessions(this.token, classId);
      this.view.renderSessions(this.sessions);
    } catch (err) { this.fail(err); }
  }

  /* ---- Ghi ---- */
  async saveClass(d) {
    try {
      const r = await this.api.adminSaveClass(this.token, d);
      this.view.hideClassForm();
      this.view.toast(r.action === 'INSERTED' ? 'Đã tạo lớp.' : 'Đã lưu lớp.');
      await this.loadClasses();
    } catch (err) { this.fail(err); }
  }

  /* ---- Tài khoản giảng viên (chỉ ADMIN — js/views/UserAdminView.js, api/lib/admin_users.php) ---- */
  async loadUsers() {
    if (!this.users || !this.users.ready || this.role !== 'ADMIN') return;
    try { this.users.render(await this.api.adminListUsers(this.token)); } catch (err) { this.fail(err); }
  }

  async saveUser(d) {
    const isNew = !d.userId;
    try {
      const r = isNew ? await this.api.adminCreateUser(this.token, d) : await this.api.adminUpdateUser(this.token, d);
      this.users.hideForm();
      if (isNew) this.users.showResult(r.username, r.password);
      this.view.toast(isNew ? 'Đã tạo tài khoản ' + r.username + '.' : 'Đã lưu tài khoản.');
      await this.loadUsers();
      if (this.view.fillLecturerOptions) this.view.fillLecturerOptions(await this.api.adminListLecturers(this.token));
    } catch (err) { this.fail(err); }
  }

  async userAction(d) {
    try {
      if (d.kind === 'reset') {
        const r = await this.api.adminResetUserPassword(this.token, { userId: d.userId, newPassword: d.newPassword, confirmPassword: d.confirmPassword });
        this.users.hideAct();
        this.users.showResult(r.username, r.password);
        this.view.toast('Đã đặt lại mật khẩu.');
      } else {
        await this.api.adminSetUserStatus(this.token, { userId: d.userId, status: d.status, confirmPassword: d.confirmPassword });
        this.users.hideAct();
        this.view.toast(d.status === 'INACTIVE' ? 'Đã khoá tài khoản.' : 'Đã mở khoá tài khoản.');
      }
      await this.loadUsers();
    } catch (err) { this.fail(err); }
  }

  async saveCourse(d) {
    try {
      const r = await this.api.adminSaveCourse(this.token, d);
      this.view.hideCourseForm();
      this.view.toast(r.action === 'INSERTED' ? 'Đã tạo môn.' : 'Đã lưu môn.');
      await this.loadCourses();
    } catch (err) { this.fail(err); }
  }

  async saveSession(d) {
    try {
      const r = await this.api.adminSaveSession(this.token, Object.assign({ classId: this.sessionClassId }, d));
      this.view.hideSessionForm();
      this.view.toast(r.action === 'INSERTED' ? 'Đã tạo buổi học.' : 'Đã lưu buổi học.');
      await this.loadSessions(this.sessionClassId);
    } catch (err) { this.fail(err); }
  }

  async enroll(d) {
    try {
      const r = await this.api.adminEnroll(this.token, this.rosterClassId, d);
      this.view.resetEnrollForm();
      this.view.toast(r.enroll === 'UNCHANGED' ? 'MSSV ' + r.mssv + ' đã có trong lớp.' : 'Đã thêm ' + r.mssv + ' vào lớp.');
      await this.loadRoster(this.rosterClassId);
    } catch (err) { this.fail(err); }
  }

  async unenroll(mssv) {
    try {
      await this.api.adminUnenroll(this.token, this.rosterClassId, mssv);
      this.view.toast('Đã gỡ ' + mssv + ' khỏi lớp.');
      await this.loadRoster(this.rosterClassId);
    } catch (err) { this.fail(err); }
  }

  /* ---- Điểm danh tay ---- */
  async openManual(sessionId) {
    try {
      const info = await this.api.adminSessionAttendance(this.token, sessionId);
      this.manualSessionId = sessionId;
      this.view.showManual(info);
    } catch (err) { this.fail(err); }
  }

  async saveManual(marks) {
    if (!marks.length) { this.view.toast('Chưa đổi dòng nào.', 'error'); return; }
    try {
      const r = await this.api.adminSetAttendance(this.token, this.manualSessionId, marks);
      this.view.toast('Đã ghi: thêm ' + r.inserted + ', đổi ' + r.updated + ', giữ nguyên ' + r.unchanged + '.');
      await this.openManual(this.manualSessionId);
    } catch (err) { this.fail(err); }
  }

  /* ---- Điểm & chuyên cần ---- */
  async loadGrades(classId) {
    this.gradeClassId = classId;
    this.view.setGradesVisible(!!classId);
    if (!classId) return;
    try { this.view.renderGradesReport(await this.api.adminGradesReport(this.token, classId)); }
    catch (err) { this.fail(err); }
  }

  async attendancePreview() {
    try { this.view.renderAttendanceReport(await this.api.adminAttendanceReport(this.token, this.gradeClassId), false); }
    catch (err) { this.fail(err); }
  }

  async attendanceApply() {
    try {
      const r = await this.api.adminApplyAttendanceScore(this.token, this.gradeClassId);
      this.view.renderAttendanceReport(Object.assign({ bannedCount: r.rows.filter(x => x.banned).length }, r), true);
      this.view.toast('Đã ghi điểm chuyên cần cho ' + r.written + ' sinh viên.');
      await this.loadGrades(this.gradeClassId);
    } catch (err) { this.fail(err); }
  }

  async importGrades(csv, dryRun) {
    if (!csv || !csv.trim()) { this.view.toast('Chưa có nội dung CSV.', 'error'); return; }
    try {
      const rep = await this.api.adminImportGrades(this.token, this.gradeClassId, csv, dryRun);
      this.view.renderGradeCsvReport(rep);
      if (rep.written) {
        this.view.toast('Đã nhập ' + rep.counts.scoresWritten + ' ô điểm.');
        await this.loadGrades(this.gradeClassId);
      }
    } catch (err) { this.fail(err); }
  }

  /**
   * Nhập CSV hai bước, đúng tinh thần previewImport()/runImport() cũ:
   * kiểm tra trước (dryRun) → xem báo cáo → mới "Nhập thật".
   */
  async importRoster(csv, dryRun) {
    if (!csv || !csv.trim()) { this.view.toast('Chưa có nội dung CSV.', 'error'); return; }
    try {
      const rep = await this.api.adminImportRoster(this.token, this.rosterClassId, csv, dryRun);
      this.view.renderCsvReport(rep);
      if (rep.written) {
        this.view.toast('Đã nhập ' + rep.validRows + ' dòng.');
        await this.loadRoster(this.rosterClassId);
      }
    } catch (err) { this.fail(err); }
  }
}
