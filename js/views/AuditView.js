/* js/views/AuditView.js — Tab "Đối chiếu giờ" (admin.html): chỉ đụng DOM, không gọi API.
 * Xếp loại nằm ở js/models/CheckinAudit.js; AdminController lo gọi API. */

class AuditView {

  constructor() {
    const $ = id => document.getElementById(id);
    this.el = {
      course: $('audit-course'), cls: $('audit-class'), session: $('audit-session'),
      basis: $('audit-basis'), late: $('audit-late'), early: $('audit-early'),
      reload: $('audit-reload'), csv: $('audit-csv'), print: $('audit-print'),
      scope: $('audit-scope'), summary: $('audit-summary'), body: $('audit-body'),
      mode: $('audit-mode'), filter: $('audit-filter'), search: $('audit-search'),
      thead: $('audit-thead'), table: $('audit-table'), count: $('audit-count')
    };
    this.data = null;
    this.rows = [];
    this.view = [];
    ['basis', 'late', 'early'].forEach(k => this.el[k].addEventListener('input', () => this.refresh()));
    ['mode', 'filter'].forEach(k => this.el[k].addEventListener('change', () => this.draw()));
    this.el.search.addEventListener('input', () => this.draw());
    this.el.csv.addEventListener('click', () => this.downloadCsv());
    this.el.print.addEventListener('click', () => window.print());
    this.el.summary.addEventListener('click', ev => {
      const b = ev.target.closest('[data-filter]');
      if (b) { this.el.filter.value = b.dataset.filter; this.draw(); }
    });
  }

  _esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])); }
  _dmy(d) { const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(d || ''); return m ? m[3] + '/' + m[2] + '/' + m[1] : ''; }

  /* ---- Khung chọn ---- */
  onCourseChange(h)  { this.el.course.addEventListener('change', () => h(this.el.course.value)); }
  onClassChange(h)   { this.el.cls.addEventListener('change', () => h(this.el.cls.value)); }
  onSessionChange(h) { this.el.session.addEventListener('change', () => h(this.el.session.value)); }
  onReload(h)        { this.el.reload.addEventListener('click', h); }

  /** Chỉ liệt kê môn có ít nhất một lớp người dùng được xem. */
  fillCourses(courses, classes) {
    const has = new Set(classes.map(c => c.CourseID));
    const cur = this.el.course.value;
    this.el.course.innerHTML = '<option value="">— Chọn môn học —</option>' + courses.filter(c => has.has(c.CourseID))
      .map(c => '<option value="' + this._esc(c.CourseID) + '">' + this._esc(c.CourseCode + ' — ' + c.CourseName) + '</option>').join('');
    this.el.course.value = cur;
  }
  fillClasses(classes) {
    this.el.cls.innerHTML = (classes.length > 1 ? '<option value="">Tất cả lớp của môn (' + classes.length + ')</option>' : '') +
      classes.map(c => '<option value="' + this._esc(c.ClassID) + '">' + this._esc(c.ClassCode + ' · ' + (c.Semester || '') + '/' + (c.AcademicYear || '') +
        (c.Status === 'ACTIVE' ? '' : ' (ngưng)')) + '</option>').join('');
    this.el.cls.disabled = !classes.length;
  }
  fillSessions(sessions) {
    this.el.session.innerHTML = '<option value="">Tất cả buổi' + (sessions ? ' (' + sessions.length + ')' : '') + '</option>' +
      (sessions || []).map(s => '<option value="' + this._esc(s.SessionID) + '">' + this._esc('Buổi ' + s.SessionNo +
        (s.Date ? ' — ' + this._dmy(s.Date) : '') + (s.StartTime ? ' ' + s.StartTime : '') + (s.EndTime ? '–' + s.EndTime : '')) + '</option>').join('');
    this.el.session.disabled = !sessions;
  }
  scope() { return { courseId: this.el.course.value, classId: this.el.cls.value, sessionId: this.el.session.disabled ? '' : this.el.session.value }; }
  opts()  { return { basis: this.el.basis.value, lateMin: this.el.late.value, earlyMin: this.el.early.value }; }

  setLoading(on) {
    this.el.reload.disabled = on;
    if (on) this.el.count.textContent = 'Đang tải…';
  }
  clear(msg) {
    this.data = null; this.rows = [];
    this.el.body.hidden = true;
    this.el.scope.textContent = msg || '';
  }

  /* ---- Hiển thị ---- */
  render(data) {
    this.data = data;
    this.el.body.hidden = false;
    // Xem một buổi → mặc định chi tiết; nhiều buổi vẫn chi tiết, đổi được sang "theo sinh viên"
    this.refresh();
  }
  refresh() {
    if (!this.data) return;
    this.rows = CheckinAudit.classify(this.data, this.opts());
    this._drawScope();
    this._drawSummary();
    this.draw();
  }

  _drawScope() {
    const d = this.data, ss = d.sessions;
    const cls = d.classes.map(c => c.classCode).join(', ');
    let html = '<b>' + this._esc(d.classes[0] ? d.classes[0].courseCode + ' — ' + d.classes[0].courseName : '') + '</b> · Lớp ' + this._esc(cls) +
      ' · ' + ss.length + ' buổi';
    if (ss.length === 1) {
      const s = ss[0];
      html += '<br>Buổi ' + s.sessionNo + (s.date ? ', ngày ' + this._dmy(s.date) : '') +
        ' · Lịch: ' + this._esc((s.startTime || '?') + '–' + (s.endTime || '?')) +
        ' · Mở mã: ' + (s.keys.length ? s.keys.map(k => this._esc(CheckinAudit.hhmm(k.start) + ' (trễ sau ' + CheckinAudit.hhmm(k.lateAfter) + ', đóng ' + CheckinAudit.hhmm(k.end) + ')')).join('; ') : 'chưa mở');
    }
    const noSched = ss.filter(s => !(s.date && s.startTime)).length;
    if (noSched && this.el.basis.value === 'schedule') {
      html += '<br><span class="text-amber-700">' + noSched + ' buổi chưa có ngày/giờ bắt đầu trong lịch — các buổi này tự dùng mốc mở mã.</span>';
    }
    html += '<br><span class="text-slate-400">Dữ liệu lúc ' + this._esc(String(d.generatedAt).replace('T', ' ')) + '</span>';
    this.el.scope.innerHTML = html;
  }

  _drawSummary() {
    const c = CheckinAudit.summary(this.rows);
    const chip = (f, label, n, cls) => '<button data-filter="' + f + '" class="rounded-xl border px-3 py-2 text-left ' + cls + '">' +
      '<div class="text-xs">' + label + '</div><div class="text-xl font-bold tabular-nums">' + n + '</div></button>';
    this.el.summary.innerHTML =
      chip('all', 'Tổng lượt', c.total, 'border-slate-200 bg-white') +
      chip('ONTIME', 'Đúng giờ', c.ONTIME, 'border-emerald-200 bg-emerald-50 text-emerald-900') +
      chip('LATE', 'Trễ / sau giờ', c.LATE + c.AFTER, 'border-amber-200 bg-amber-50 text-amber-900') +
      chip('ABSENT', 'Vắng', c.ABSENT, 'border-slate-300 bg-slate-100 text-slate-800') +
      chip('EXCUSED', 'Có phép / tay', c.EXCUSED + c.MANUAL, 'border-sky-200 bg-sky-50 text-sky-900') +
      chip('suspect', 'Nghi vấn (cao)', c.suspect + ' (' + c.high + ')', 'border-red-200 bg-red-50 text-red-900') +
      (c.mismatch ? chip('mismatch', 'Khác hệ thống ghi', c.mismatch, 'border-violet-200 bg-violet-50 text-violet-900') : '');
  }

  _filtered() {
    const f = this.el.filter.value, q = this.el.search.value.trim().toLowerCase();
    return this.rows.filter(r => {
      if (f === 'ONTIME' && r.verdict !== 'ONTIME') return false;
      if (f === 'LATE' && r.verdict !== 'LATE' && r.verdict !== 'AFTER') return false;
      if (f === 'ABSENT' && r.verdict !== 'ABSENT') return false;
      if (f === 'EXCUSED' && r.verdict !== 'EXCUSED' && r.verdict !== 'MANUAL') return false;
      if (f === 'suspect' && !r.suspect) return false;
      if (f === 'high' && r.suspect !== 'high') return false;
      if (f === 'mismatch' && !r.mismatch) return false;
      if (q && (r.mssv + ' ' + r.fullName).toLowerCase().indexOf(q) === -1) return false;
      return true;
    });
  }

  _badge(r) {
    const cls = { ONTIME: 'bg-emerald-100 text-emerald-900', LATE: 'bg-amber-100 text-amber-900', AFTER: 'bg-orange-200 text-orange-900',
      ABSENT: 'bg-slate-200 text-slate-800', EXCUSED: 'bg-sky-100 text-sky-900', MANUAL: 'bg-sky-100 text-sky-900', NOREF: 'bg-slate-100 text-slate-600' }[r.verdict];
    return '<span class="whitespace-nowrap rounded px-2 py-0.5 text-xs font-semibold ' + cls + '">' + this._esc(r.verdictLabel) + '</span>';
  }

  draw() {
    if (!this.data) return;
    const multiClass = this.data.classes.length > 1;
    const rows = this._filtered();
    if (this.el.mode.value === 'student') return this._drawStudents(rows, multiClass);

    this.view = rows;
    this.el.thead.innerHTML = '<tr>' + (multiClass ? '<th class="px-2 py-2">Lớp</th>' : '') +
      '<th class="px-2 py-2">Buổi</th><th class="px-2 py-2">MSSV</th><th class="px-2 py-2">Họ tên</th><th class="px-2 py-2">Giờ chuẩn</th>' +
      '<th class="px-2 py-2">Giờ điểm danh</th><th class="px-2 py-2 text-right">Lệch</th><th class="px-2 py-2">Đánh giá</th>' +
      '<th class="px-2 py-2">Hệ thống ghi</th><th class="px-2 py-2">Nghi vấn</th><th class="px-2 py-2">Thiết bị · IP · GPS</th></tr>';
    this.el.table.innerHTML = rows.length ? rows.map(r => {
      const bg = r.suspect === 'high' ? 'bg-red-50' : (r.suspect ? 'bg-amber-50/60' : '');
      const delta = r.deltaMin == null ? '' : (r.deltaMin > 0 ? '+' : '') + r.deltaMin + "'";
      const dcls = r.deltaMin == null ? '' : (r.verdict === 'ONTIME' ? 'text-emerald-700' : 'text-amber-700 font-semibold');
      const flags = r.flags.map(f => '<div class="' + (f.level === 'high' ? 'font-semibold text-red-700' : 'text-amber-800') + '">• ' + this._esc(f.text) + '</div>').join('');
      const dev = [r.deviceType, r.os, r.browser].filter(Boolean).join(' / ');
      const gps = r.gpsFlag ? r.gpsFlag + (r.distanceM != null ? ' ' + Math.round(r.distanceM) + 'm' : '') : '';
      return '<tr class="border-t border-slate-100 align-top ' + bg + '">' +
        (multiClass ? '<td class="px-2 py-1.5 text-xs">' + this._esc(r.classCode) + '</td>' : '') +
        '<td class="px-2 py-1.5 whitespace-nowrap">B' + this._esc(r.sessionNo) + '<div class="text-xs text-slate-500">' + this._esc(this._dmy(r.sessionDate)) + '</div></td>' +
        '<td class="px-2 py-1.5 font-mono">' + this._esc(r.mssv) + '</td>' +
        '<td class="px-2 py-1.5">' + this._esc(r.fullName) + '</td>' +
        '<td class="px-2 py-1.5 text-xs text-slate-600">' + this._esc(r.refLabel) + '</td>' +
        '<td class="px-2 py-1.5 tabular-nums whitespace-nowrap">' + this._esc(CheckinAudit.hhmm(r.checkInTime)) +
          (r.checkInTime && r.sessionDate && r.checkInTime.slice(0, 10) !== r.sessionDate ? '<div class="text-xs text-red-700">' + this._esc(this._dmy(r.checkInTime)) + '</div>' : '') + '</td>' +
        '<td class="px-2 py-1.5 text-right tabular-nums ' + dcls + '">' + delta + '</td>' +
        '<td class="px-2 py-1.5">' + this._badge(r) + '</td>' +
        '<td class="px-2 py-1.5 text-xs' + (r.mismatch ? ' font-semibold text-violet-800' : ' text-slate-600') + '">' + this._esc(r.statusLabel) + '</td>' +
        '<td class="px-2 py-1.5 text-xs">' + flags + '</td>' +
        '<td class="px-2 py-1.5 text-xs text-slate-500">' + this._esc(dev) + (r.device ? ' <span class="font-mono">#' + this._esc(r.device) + '</span>' : '') +
          (r.ip ? '<div>' + this._esc(r.ip) + '</div>' : '') + (gps ? '<div>' + this._esc(gps) + '</div>' : '') +
          (r.note ? '<div class="text-slate-400" title="Ghi chú hệ thống">' + this._esc(r.note) + '</div>' : '') + '</td></tr>';
    }).join('') : '<tr><td colspan="11" class="px-2 py-4 text-center text-slate-500">Không có lượt nào khớp bộ lọc.</td></tr>';
    this.el.count.textContent = rows.length + ' / ' + this.rows.length + ' lượt';
  }

  _drawStudents(rows, multiClass) {
    const st = CheckinAudit.byStudent(rows);
    this.view = st;
    this.el.thead.innerHTML = '<tr>' + (multiClass ? '<th class="px-2 py-2">Lớp</th>' : '') +
      '<th class="px-2 py-2">MSSV</th><th class="px-2 py-2">Họ tên</th><th class="px-2 py-2 text-right">Buổi</th>' +
      '<th class="px-2 py-2 text-right">Đúng giờ</th><th class="px-2 py-2 text-right">Trễ</th><th class="px-2 py-2 text-right">Phút trễ</th>' +
      '<th class="px-2 py-2 text-right">Vắng</th><th class="px-2 py-2 text-right">Phép/tay</th><th class="px-2 py-2">Nghi vấn</th></tr>';
    this.el.table.innerHTML = st.length ? st.map(s => '<tr class="border-t border-slate-100 align-top ' + (s.high ? 'bg-red-50' : (s.suspect ? 'bg-amber-50/60' : '')) + '">' +
      (multiClass ? '<td class="px-2 py-1.5 text-xs">' + this._esc(s.classCode) + '</td>' : '') +
      '<td class="px-2 py-1.5 font-mono">' + this._esc(s.mssv) + '</td><td class="px-2 py-1.5">' + this._esc(s.fullName) + '</td>' +
      '<td class="px-2 py-1.5 text-right tabular-nums">' + s.sessions + '</td>' +
      '<td class="px-2 py-1.5 text-right tabular-nums text-emerald-700">' + s.ONTIME + '</td>' +
      '<td class="px-2 py-1.5 text-right tabular-nums text-amber-700">' + (s.LATE + s.AFTER) + '</td>' +
      '<td class="px-2 py-1.5 text-right tabular-nums">' + (s.lateMin || '') + '</td>' +
      '<td class="px-2 py-1.5 text-right tabular-nums">' + s.ABSENT + '</td>' +
      '<td class="px-2 py-1.5 text-right tabular-nums">' + (s.EXCUSED + s.MANUAL) + '</td>' +
      '<td class="px-2 py-1.5 text-xs">' + (s.suspect ? '<b class="' + (s.high ? 'text-red-700' : 'text-amber-800') + '">' + s.suspect + ' lượt</b>' +
        s.notes.map(n => '<div class="text-slate-600">' + this._esc(n) + '</div>').join('') : '') + '</td></tr>').join('')
      : '<tr><td colspan="10" class="px-2 py-4 text-center text-slate-500">Không có sinh viên nào khớp bộ lọc.</td></tr>';
    this.el.count.textContent = st.length + ' sinh viên';
  }

  downloadCsv() {
    if (!this.data) return;
    const mode = this.el.mode.value === 'student' ? 'student' : 'detail';
    const csv = CheckinAudit.toCsv(this.view, mode);
    const c = this.data.classes.map(x => x.classCode).join('-');
    const s = this.data.sessions.length === 1 ? '_buoi' + this.data.sessions[0].sessionNo : '';
    const name = ('doi-chieu-gio_' + c + s + (mode === 'student' ? '_theo-sv' : '') + '.csv').replace(/[^\w.\-]+/g, '_');
    const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
    const a = document.createElement('a');
    a.href = url; a.download = name;
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }
}
