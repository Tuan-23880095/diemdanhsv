/* js/controllers/DiemCloController.js — Trang Nhập & xuất điểm — CLO (pages/diem-clo.html).
 * API: api/lib/clo.php (docs/04-API-PHP.md mục 44). Xuất file: js/models/GradeBook.js + js/ui/XlsxWriter.js. */

class DiemCloController {

  constructor(api) {
    this.api = api;
    this.token = null; this.role = null;
    this.courses = []; this.classes = [];
    this.courseId = ''; this.classId = '';
    this.course = null;      // cloCourseSetup
    this.setup = null;       // cloClassSetup
    this.entry = null;       // cloScores
    this.report = null;      // cloReport
    this.tab = 'clo';
    this.dirty = new Set();
    const $ = id => document.getElementById(id);
    this.$ = $;
  }

  /* ================= Khởi động ================= */
  init() {
    const $ = this.$;
    $('login-form').addEventListener('submit', ev => { ev.preventDefault(); this.login(); });
    $('logout-btn').addEventListener('click', () => this.logout());
    $('sel-course').addEventListener('change', () => this.pickCourse($('sel-course').value));
    $('sel-class').addEventListener('change', () => this.pickClass($('sel-class').value));
    document.querySelectorAll('#tabs .tab-btn').forEach(b => b.addEventListener('click', () => this.showTab(b.dataset.tab)));

    $('clo-new').addEventListener('click', () => this.cloForm(null));
    $('clo-cancel').addEventListener('click', () => { $('clo-form').hidden = true; });
    $('clo-form').addEventListener('submit', ev => { ev.preventDefault(); this.saveClo(); });
    $('clo-table').addEventListener('click', ev => { const b = ev.target.closest('[data-edit]'); if (b) this.cloForm(this.course.clos.find(c => c.cloId === b.dataset.edit)); });
    $('set-form').addEventListener('submit', ev => { ev.preventDefault(); this.saveSettings(); });

    $('col-new').addEventListener('click', () => this.structAddRow());
    $('struct-table').addEventListener('click', ev => {
      const b = ev.target.closest('[data-save]'); if (b) this.saveColumn(b.closest('tr'));
      const h = ev.target.closest('[data-hide]'); if (h) this.saveColumn(h.closest('tr'), 'INACTIVE');
    });
    $('struct-table').addEventListener('input', ev => this.structRowCheck(ev.target.closest('tr')));
    $('struct-table').addEventListener('change', ev => { if (ev.target.name === 'cloMode') this.structRowMode(ev.target.closest('tr')); });
    $('copy-btn').addEventListener('click', () => this.copyStructure());

    $('grp-save').addEventListener('click', () => this.saveGroups());
    $('grp-auto').addEventListener('click', () => this.autoGroups());
    $('grp-apply').addEventListener('click', () => this.pasteGroups());
    $('grp-table').addEventListener('input', () => this.groupSummary());

    $('ent-col').addEventListener('change', () => this.loadEntry());
    $('ent-bygroup').addEventListener('change', () => this.drawEntry());
    $('ent-reload').addEventListener('click', () => this.loadEntry());
    $('ent-save').addEventListener('click', () => this.saveEntry());
    $('ent-table').addEventListener('input', ev => this.entryInput(ev.target));
    $('ent-table').addEventListener('keydown', ev => this.entryKey(ev));
    $('ent-table').addEventListener('paste', ev => this.entryPaste(ev));
    $('ent-table').addEventListener('click', ev => { const b = ev.target.closest('[data-gapply]'); if (b) this.groupApply(b.dataset.gapply); });

    $('rep-reload').addEventListener('click', () => this.loadReport());
    $('xls-grade').addEventListener('click', () => this.exportGrades());
    $('xls-clo').addEventListener('click', () => this.exportClo());
    $('print-btn').addEventListener('click', () => this.printA4());
    $('pdt-btn').addEventListener('click', () => this.toast('Chưa có mẫu của Phòng Đào tạo. Gửi file mẫu (Excel) để bổ sung nút xuất đúng mẫu.'));
    this.loadHeader();
    $('hdr-form').addEventListener('input', () => this.saveHeader());

    window.addEventListener('beforeunload', ev => { if (this.dirty.size) { ev.preventDefault(); ev.returnValue = ''; } });

    const saved = sessionStorage.getItem('dd_token');
    if (saved) { this.token = saved; this.role = sessionStorage.getItem('dd_role') || 'LECTURER'; this.enter(sessionStorage.getItem('dd_name') || ''); }
    else { $('login-box').hidden = false; }
  }

  async login() {
    const $ = this.$;
    $('login-error').hidden = true;
    try {
      const d = await this.api.login($('username').value.trim(), $('password').value);
      this.token = d.token; this.role = d.role;
      sessionStorage.setItem('dd_token', d.token); sessionStorage.setItem('dd_name', d.fullName); sessionStorage.setItem('dd_role', d.role);
      $('password').value = '';
      this.enter(d.fullName);
    } catch (err) { $('login-error').textContent = err.message; $('login-error').hidden = false; }
  }
  logout() {
    if (this.token) this.api.logout(this.token).catch(() => {});
    ['dd_token', 'dd_name', 'dd_role'].forEach(k => sessionStorage.removeItem(k));
    location.reload();
  }
  async enter(name) {
    const $ = this.$;
    $('who').textContent = name + (this.role === 'ADMIN' ? ' (quản trị)' : '');
    $('logout-btn').hidden = false; $('login-box').hidden = true; $('app').hidden = false;
    try {
      [this.courses, this.classes] = await Promise.all([this.api.adminListCourses(this.token), this.api.adminListClasses(this.token)]);
      const has = new Set(this.classes.map(c => c.CourseID));
      $('sel-course').innerHTML = '<option value="">— Chọn môn học —</option>' + this.courses.filter(c => has.has(c.CourseID))
        .map(c => '<option value="' + this.e(c.CourseID) + '">' + this.e(c.CourseCode + ' — ' + c.CourseName) + '</option>').join('');
      const last = localStorage.getItem('diemclo_course');
      if (last && has.has(last)) { $('sel-course').value = last; await this.pickCourse(last); }
      else this.showTab('clo');
    } catch (err) { this.fail(err); }
  }

  /* ================= Tiện ích ================= */
  e(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])); }
  f(v, d) { return GradeBook.fmt(v, d); }
  num(s) { s = String(s == null ? '' : s).trim().replace(',', '.'); return s === '' ? null : (isFinite(+s) ? +s : NaN); }
  toast(msg, kind) {
    const t = this.$('toast');
    t.textContent = msg;
    t.className = 'fixed bottom-4 left-1/2 z-50 max-w-xl -translate-x-1/2 rounded-lg px-4 py-2 text-sm text-white shadow-lg ' + (kind === 'error' ? 'bg-red-700' : 'bg-slate-900');
    t.hidden = false; clearTimeout(this._t); this._t = setTimeout(() => { t.hidden = true; }, 6000);
  }
  fail(err) { this.toast(err.message, 'error'); if (/hết hạn/.test(err.message)) { ['dd_token', 'dd_name', 'dd_role'].forEach(k => sessionStorage.removeItem(k)); setTimeout(() => location.reload(), 1500); } }
  confirmLeave() { return !this.dirty.size || confirm('Còn ' + this.dirty.size + ' điểm chưa lưu. Bỏ các thay đổi này?'); }

  /* ================= Chọn phạm vi ================= */
  async pickCourse(courseId) {
    const $ = this.$;
    if (!this.confirmLeave()) { $('sel-course').value = this.courseId; return; }
    this.dirty.clear();
    this.courseId = courseId; this.classId = ''; this.setup = null; this.report = null;
    localStorage.setItem('diemclo_course', courseId);
    const cls = this.classes.filter(c => c.CourseID === courseId);
    $('sel-class').innerHTML = (cls.length > 1 ? '<option value="">Tất cả lớp của môn (chỉ dùng cho tab Bảng điểm)</option>' : '') +
      cls.map(c => '<option value="' + this.e(c.ClassID) + '">' + this.e(c.ClassCode + ' · ' + (c.Semester || '') + '/' + (c.AcademicYear || '') + (c.Status === 'ACTIVE' ? '' : ' (ngưng)')) + '</option>').join('');
    $('sel-class').disabled = !courseId;
    if (!courseId) { this.course = null; this.showTab(this.tab); return; }
    try { this.course = await this.api.cloCourseSetup(this.token, courseId); } catch (err) { this.fail(err); return; }
    const lastCls = localStorage.getItem('diemclo_class');
    if (lastCls && cls.some(c => c.ClassID === lastCls)) $('sel-class').value = lastCls;
    await this.pickClass($('sel-class').value, true);
  }

  async pickClass(classId, skipConfirm) {
    if (!skipConfirm && !this.confirmLeave()) { this.$('sel-class').value = this.classId; return; }
    this.dirty.clear();
    this.classId = classId; this.setup = null; this.entry = null; this.report = null;
    if (classId) localStorage.setItem('diemclo_class', classId);
    document.querySelectorAll('.cls-label').forEach(n => { n.textContent = classId ? (this.classes.find(c => c.ClassID === classId) || {}).ClassCode : ''; });
    if (classId) { try { this.setup = await this.api.cloClassSetup(this.token, classId); } catch (err) { this.fail(err); } }
    this.showTab(this.tab);
  }

  showTab(name) {
    const $ = this.$;
    if (name !== this.tab && this.tab === 'entry' && !this.confirmLeave()) return;
    if (name !== 'entry') this.dirty.clear();
    this.tab = name;
    document.querySelectorAll('#tabs .tab-btn').forEach(b => b.classList.toggle('on', b.dataset.tab === name));
    document.querySelectorAll('[data-panel]').forEach(p => { p.hidden = p.dataset.panel !== name; });
    const needClass = ['struct', 'groups', 'entry'].includes(name);
    $('scope-note').textContent = !this.courseId ? 'Chọn môn học trước.' :
      (needClass && !this.classId ? 'Tab này làm việc theo TỪNG lớp — hãy chọn một lớp cụ thể.' :
        'CLO khai báo theo môn, dùng chung mọi lớp; cấu trúc điểm, nhóm và điểm nhập theo từng lớp.');
    $('scope-note').className = 'mt-2 text-xs ' + ((!this.courseId || (needClass && !this.classId)) ? 'font-semibold text-amber-700' : 'text-slate-500');
    if (!this.courseId) { document.querySelectorAll('[data-panel]').forEach(p => { p.hidden = true; }); return; }
    if (needClass && !this.classId) { document.querySelector('[data-panel="' + name + '"]').hidden = true; return; }
    if (name === 'clo') this.drawClo();
    if (name === 'struct') this.drawStruct();
    if (name === 'groups') this.drawGroups();
    if (name === 'entry') this.drawEntryPicker();
    if (name === 'report') this.loadReport();
  }

  /* ================= 1. CLO ================= */
  drawClo() {
    const $ = this.$, c = this.course;
    $('clo-table').innerHTML = c.clos.length ? c.clos.map(x => '<tr class="border-t border-slate-100' + (x.status === 'ACTIVE' ? '' : ' text-slate-400') + '">' +
      '<td class="px-2 py-2 font-semibold">' + this.e(x.code) + '</td><td class="px-2 py-2">' + this.e(x.description) + '</td>' +
      '<td class="px-2 py-2 text-xs">' + this.e(x.ploCode) + '</td><td class="px-2 py-2 text-xs">' + (x.status === 'ACTIVE' ? 'Dùng' : 'Ngưng') + '</td>' +
      '<td class="px-2 py-2 text-right"><button data-edit="' + this.e(x.cloId) + '" class="text-blue-700 hover:underline">Sửa</button></td></tr>').join('')
      : '<tr><td colspan="5" class="px-2 py-4 text-center text-slate-500">Môn chưa có CLO. Bấm "+ CLO mới" để khai báo (vd CLO1, CLO2… theo đề cương).</td></tr>';
    const f = $('set-form');
    f.passPct.value = c.settings.passPct; f.targetPct.value = c.settings.targetPct;
    $('set-note').textContent = 'Hiện tại: SV đạt khi điểm CLO ≥ ' + this.f(c.settings.passPct / 10, 1) + '/10; lớp đạt khi ≥ ' + this.f(c.settings.targetPct, 0) + '% SV đạt.';
  }
  cloForm(x) {
    const f = this.$('clo-form');
    this.$('clo-form-title').textContent = x ? 'Sửa ' + x.code : 'CLO mới';
    f.cloId.value = x ? x.cloId : ''; f.code.value = x ? x.code : 'CLO' + (this.course.clos.length + 1);
    f.sortOrder.value = x ? x.sortOrder : ''; f.ploCode.value = x ? x.ploCode : ''; f.description.value = x ? x.description : '';
    f.status.value = x ? x.status : 'ACTIVE';
    f.hidden = false; f.code.focus();
  }
  async saveClo() {
    const f = this.$('clo-form');
    try {
      const r = await this.api.cloSaveClo(this.token, this.courseId, { cloId: f.cloId.value, code: f.code.value, sortOrder: f.sortOrder.value,
        ploCode: f.ploCode.value, description: f.description.value, status: f.status.value });
      this.course.clos = r.clos; f.hidden = true; this.drawClo();
      if (this.classId) this.setup = await this.api.cloClassSetup(this.token, this.classId);
      this.toast('Đã lưu CLO.');
    } catch (err) { this.fail(err); }
  }
  async saveSettings() {
    const f = this.$('set-form');
    try { this.course.settings = await this.api.cloSaveSettings(this.token, this.courseId, { passPct: f.passPct.value, targetPct: f.targetPct.value }); this.drawClo(); this.toast('Đã lưu ngưỡng đạt.'); }
    catch (err) { this.fail(err); }
  }

  /* ================= 2. Cấu trúc điểm ================= */
  drawStruct() {
    const $ = this.$, s = this.setup;
    if (!s) return;
    const clos = s.clos;
    $('struct-head').innerHTML = '<tr><th class="px-2 py-2">Cột điểm</th><th class="px-2 py-2">Trọng số %</th><th class="px-2 py-2">Tính CLO</th>' +
      clos.map(c => '<th class="px-1 py-2 text-center" title="' + this.e(c.description) + '">' + this.e(c.code) + '</th>').join('') + '<th class="px-2 py-2">Tổng</th><th></th></tr>';
    $('struct-table').innerHTML = s.columns.map(c => this.structRowHtml(c, clos)).join('') ||
      '<tr data-empty><td colspan="' + (5 + clos.length) + '" class="px-2 py-4 text-center text-slate-500">Lớp chưa có cột điểm. Bấm "+ Cột điểm".</td></tr>';
    $('struct-table').querySelectorAll('tr[data-col]').forEach(tr => this.structRowCheck(tr));
    this.structFoot();
    const others = this.classes.filter(c => c.CourseID === this.courseId && c.ClassID !== this.classId);
    $('copy-to').innerHTML = others.length ? others.map(c => '<option value="' + this.e(c.ClassID) + '">→ ' + this.e(c.ClassCode) + '</option>').join('') : '<option value="">(môn chỉ có 1 lớp)</option>';
    $('copy-btn').disabled = !others.length;
    if (!clos.length) this.toast('Môn chưa có CLO — vẫn tạo được cột điểm, nhưng hãy khai báo CLO ở tab 1 để tính CLO.');
  }
  structRowHtml(c, clos) {
    const sh = {}; (c.shares || []).forEach(x => { sh[x.cloId] = x.share; });
    const inp = 'rounded border border-slate-300 px-1 py-1';
    return '<tr data-col="' + this.e(c.columnId || '') + '" class="border-t border-slate-100">' +
      '<td class="px-2 py-1.5"><input name="name" value="' + this.e(c.name || '') + '" placeholder="vd Giữa kỳ" class="w-36 ' + inp + '"></td>' +
      '<td class="px-2 py-1.5"><input name="weight" type="number" min="0" max="100" step="0.5" value="' + this.e(c.weight ?? '') + '" class="w-16 text-center ' + inp + '"></td>' +
      '<td class="px-2 py-1.5"><select name="cloMode" class="bg-white ' + inp + '">' +
        [['NONE', 'Không tính'], ['MAP', 'Gán tỉ lệ %'], ['DIRECT', 'Chấm theo CLO']].map(o => '<option value="' + o[0] + '"' + (c.cloMode === o[0] ? ' selected' : '') + '>' + o[1] + '</option>').join('') + '</select></td>' +
      clos.map(x => '<td class="px-1 py-1.5 text-center"><input data-clo="' + this.e(x.cloId) + '" type="number" min="0" step="0.25" value="' + this.e(sh[x.cloId] ?? '') + '" class="w-14 text-center ' + inp + '"></td>').join('') +
      '<td class="px-2 py-1.5 text-xs" data-sum></td>' +
      '<td class="px-2 py-1.5 whitespace-nowrap text-right"><button data-save class="rounded bg-blue-700 px-2 py-1 text-xs font-semibold text-white hover:bg-blue-800">Lưu</button>' +
      (c.columnId ? ' <button data-hide class="text-xs text-red-700 hover:underline" title="Ẩn cột khỏi bảng điểm (không xoá điểm đã nhập)">Ẩn</button>' : '') + '</td></tr>';
  }
  structAddRow() {
    const tb = this.$('struct-table');
    const empty = tb.querySelector('[data-empty]'); if (empty) empty.remove();
    tb.insertAdjacentHTML('beforeend', this.structRowHtml({ name: '', weight: '', cloMode: this.setup.clos.length ? 'MAP' : 'NONE', shares: [] }, this.setup.clos));
    const tr = tb.lastElementChild; this.structRowMode(tr); tr.querySelector('[name=name]').focus();
  }
  structRowMode(tr) {
    const mode = tr.querySelector('[name=cloMode]').value;
    tr.querySelectorAll('[data-clo]').forEach(i => { i.disabled = mode === 'NONE'; i.max = mode === 'DIRECT' ? 10 : 100; i.placeholder = mode === 'MAP' ? '%' : (mode === 'DIRECT' ? 'đ' : ''); });
    this.structRowCheck(tr);
  }
  structRowCheck(tr) {
    if (!tr || !tr.dataset) return;
    const mode = tr.querySelector('[name=cloMode]').value;
    const sum = Array.from(tr.querySelectorAll('[data-clo]')).reduce((s, i) => s + (this.num(i.value) || 0), 0);
    const cell = tr.querySelector('[data-sum]');
    tr.querySelectorAll('[data-clo]').forEach(i => { i.disabled = mode === 'NONE'; });
    if (mode === 'NONE') { cell.innerHTML = '<span class="text-slate-400">—</span>'; }
    else {
      const need = mode === 'MAP' ? 100 : 10, okSum = Math.abs(sum - need) < 0.01;
      cell.innerHTML = '<span class="' + (okSum ? 'text-emerald-700' : 'font-semibold text-red-700') + '">' + this.f(sum, 2).replace(/,00$/, '') + (mode === 'MAP' ? '%' : 'đ') + ' / ' + need + (mode === 'MAP' ? '%' : 'đ') + '</span>';
    }
    this.structFoot();
  }
  structFoot() {
    const rows = Array.from(this.$('struct-table').querySelectorAll('tr[data-col]'));
    const clos = this.setup.clos;
    let wSum = 0; const cov = clos.map(() => 0);
    rows.forEach(tr => {
      const w = this.num(tr.querySelector('[name=weight]').value) || 0; wSum += w;
      const mode = tr.querySelector('[name=cloMode]').value;
      tr.querySelectorAll('[data-clo]').forEach((i, k) => { const v = this.num(i.value) || 0; if (mode === 'MAP') cov[k] += w * v / 100; if (mode === 'DIRECT') cov[k] += w * v / 10; });
    });
    this.$('struct-foot').innerHTML = '<tr class="border-t-2 border-slate-300"><td class="px-2 py-2 font-semibold">Tổng (theo bảng đang sửa)</td>' +
      '<td class="px-2 py-2 font-semibold ' + (Math.abs(wSum - 100) < 0.01 ? 'text-emerald-700' : 'text-amber-700') + '">' + this.f(wSum, 1) + '%</td><td class="px-2 py-2 text-slate-500">Trọng số CLO →</td>' +
      cov.map(v => '<td class="px-1 py-2 text-center ' + (v > 0 ? '' : 'font-semibold text-red-700') + '">' + this.f(v, 1) + '%</td>').join('') +
      '<td colspan="2" class="px-2 py-2 text-slate-500">' + (cov.some(v => v === 0) && clos.length ? 'CLO 0% = chưa có bài nào đánh giá.' : '') + (Math.abs(wSum - 100) >= 0.01 ? ' Tổng trọng số nên là 100% (trên 100% = có điểm cộng).' : '') + '</td></tr>';
  }
  async saveColumn(tr, status) {
    const shares = Array.from(tr.querySelectorAll('[data-clo]')).map(i => ({ cloId: i.dataset.clo, share: i.value }));
    const body = { columnId: tr.dataset.col, name: tr.querySelector('[name=name]').value, weight: tr.querySelector('[name=weight]').value,
      cloMode: tr.querySelector('[name=cloMode]').value, shares, status: status || 'ACTIVE' };
    if (status === 'INACTIVE' && !confirm('Ẩn cột "' + body.name + '" khỏi bảng điểm? Điểm đã nhập vẫn được giữ trong CSDL.')) return;
    try {
      const r = await this.api.cloSaveColumn(this.token, this.classId, body);
      this.setup.columns = r.columns; this.drawStruct(); this.toast(status ? 'Đã ẩn cột.' : 'Đã lưu cột "' + body.name + '".');
    } catch (err) { this.fail(err); }
  }
  async copyStructure() {
    const to = this.$('copy-to').value; if (!to) return;
    const name = (this.classes.find(c => c.ClassID === to) || {}).ClassCode;
    if (!confirm('Chép toàn bộ cột điểm + gán CLO của lớp này sang lớp ' + name + '? Cột cùng tên ở lớp đích sẽ được cập nhật, điểm đã nhập không bị xoá.')) return;
    try { const r = await this.api.cloCopyStructure(this.token, this.classId, to); this.toast('Đã chép ' + r.copied + ' cột sang ' + name + '.'); }
    catch (err) { this.fail(err); }
  }

  /* ================= 3. Nhóm ================= */
  drawGroups() {
    const $ = this.$, s = this.setup;
    if (!s) return;
    $('grp-table').innerHTML = s.roster.length ? s.roster.map(r => '<tr class="border-t border-slate-100"><td class="px-2 py-1 font-mono">' + this.e(r.mssv) + '</td><td class="px-2 py-1">' + this.e(r.fullName) +
      '</td><td class="px-2 py-1"><input data-mssv="' + this.e(r.mssv) + '" list="grp-names" value="' + this.e(r.group) + '" class="w-40 rounded border border-slate-300 px-2 py-1"></td></tr>').join('')
      : '<tr><td colspan="3" class="px-2 py-4 text-center text-slate-500">Lớp chưa có sinh viên.</td></tr>';
    this.groupSummary();
  }
  groupInputs() { return Array.from(this.$('grp-table').querySelectorAll('input[data-mssv]')); }
  groupSummary() {
    const cnt = {}; let none = 0;
    this.groupInputs().forEach(i => { const g = i.value.trim(); if (g) cnt[g] = (cnt[g] || 0) + 1; else none++; });
    const names = Object.keys(cnt).sort((a, b) => a.localeCompare(b, 'vi', { numeric: true }));
    this.$('grp-names').innerHTML = names.map(n => '<option value="' + this.e(n) + '">').join('');
    this.$('grp-summary').textContent = names.length ? names.length + ' nhóm: ' + names.map(n => n + ' (' + cnt[n] + ')').join(', ') + (none ? ' · ' + none + ' SV chưa có nhóm' : '') : 'Chưa chia nhóm.';
  }
  autoGroups() {
    const ins = this.groupInputs(), n = Math.max(1, Math.min(50, parseInt(this.$('grp-n').value, 10) || 1)), how = this.$('grp-how').value;
    let order = ins.map((_, i) => i);
    if (how === 'rand') for (let i = order.length - 1; i > 0; i--) { const j = Math.floor(Math.random() * (i + 1)); [order[i], order[j]] = [order[j], order[i]]; }
    const size = Math.ceil(ins.length / n);
    order.forEach((idx, k) => { ins[idx].value = 'Nhóm ' + (how === 'seq' ? Math.floor(k / size) + 1 : (k % n) + 1); });
    this.groupSummary();
  }
  pasteGroups() {
    const map = {};
    this.$('grp-paste').value.split(/\r?\n/).forEach(line => {
      const p = line.split(/\t|,|;/).map(x => x.trim());
      if (p.length >= 2 && /^\d{5,12}$/.test(p[0])) map[p[0]] = p[1];
    });
    let n = 0;
    this.groupInputs().forEach(i => { if (map[i.dataset.mssv] !== undefined) { i.value = map[i.dataset.mssv]; n++; } });
    this.groupSummary();
    this.toast('Đã điền nhóm cho ' + n + ' SV' + (Object.keys(map).length > n ? '; ' + (Object.keys(map).length - n) + ' MSSV không có trong lớp' : '') + '. Bấm "Lưu phân nhóm" để ghi.');
  }
  async saveGroups() {
    const assignments = this.groupInputs().map(i => ({ mssv: i.dataset.mssv, group: i.value.trim() }));
    try {
      const r = await this.api.cloSaveGroups(this.token, this.classId, assignments);
      this.setup.roster = r.roster; this.setup.groups = r.groupList; this.drawGroups();
      this.toast('Đã lưu ' + r.groups + ' nhóm, ' + r.members + ' SV.');
    } catch (err) { this.fail(err); }
  }

  /* ================= 4. Nhập điểm ================= */
  drawEntryPicker() {
    const $ = this.$, s = this.setup;
    if (!s) return;
    const cur = $('ent-col').value;
    $('ent-col').innerHTML = s.columns.length ? s.columns.map(c => '<option value="' + this.e(c.columnId) + '">' + this.e(c.name + ' (' + this.f(c.weight, 0) + '%)' +
      (c.cloMode === 'DIRECT' ? ' — chấm theo CLO' : '')) + '</option>').join('') : '<option value="">(lớp chưa có cột điểm — tạo ở tab 2)</option>';
    if (cur && s.columns.some(c => c.columnId === cur)) $('ent-col').value = cur;
    $('ent-bygroup').disabled = !s.groups.length;
    if (!s.groups.length) $('ent-bygroup').checked = false;
    this.loadEntry(true);
  }
  async loadEntry(skipConfirm) {
    const id = this.$('ent-col').value;
    if (!id) { this.$('ent-table').innerHTML = ''; this.$('ent-head').innerHTML = ''; return; }
    if (!skipConfirm && !this.confirmLeave()) return;
    this.dirty.clear();
    try { this.entry = await this.api.cloScores(this.token, this.classId, id); this.drawEntry(); }
    catch (err) { this.fail(err); }
  }
  entryParts() { const c = this.entry.column; return c.cloMode === 'DIRECT' ? c.shares.map(s => ({ cloId: s.cloId, max: s.share, code: (this.setup.clos.find(x => x.cloId === s.cloId) || {}).code || '?' })) : []; }
  drawEntry() {
    if (!this.entry) return;
    const $ = this.$, parts = this.entryParts(), byGroup = $('ent-bygroup').checked, col = this.entry.column;
    $('ent-info').textContent = col.cloMode === 'DIRECT' ? 'Chấm theo phần CLO: ' + parts.map(p => p.code + ' tối đa ' + this.f(p.max, 2).replace(/,00$/, '')).join(' · ') + ' → điểm cột = tổng phần.'
      : (col.cloMode === 'MAP' ? 'Điểm cột góp vào ' + col.shares.map(s => ((this.setup.clos.find(x => x.cloId === s.cloId) || {}).code) + ' ' + s.share + '%').join(', ') : 'Cột không tính CLO.');
    $('ent-head').innerHTML = '<tr><th class="px-2 py-2">#</th><th class="px-2 py-2">MSSV</th><th class="px-2 py-2">Họ tên</th><th class="px-2 py-2">Nhóm</th>' +
      (parts.length ? parts.map(p => '<th class="px-1 py-2 text-center">' + this.e(p.code) + '<br><span class="normal-case">/' + this.f(p.max, 2).replace(/,00$/, '') + '</span></th>').join('') + '<th class="px-2 py-2 text-center">Điểm cột</th>'
        : '<th class="px-2 py-2 text-center">Điểm</th>') + '</tr>';
    const rows = this.entry.rows.slice();
    if (byGroup) rows.sort((a, b) => (a.group || '~').localeCompare(b.group || '~', 'vi', { numeric: true }) || a.mssv.localeCompare(b.mssv));
    let html = '', lastG = null, i = 0;
    const cols = 4 + (parts.length ? parts.length + 1 : 1);
    rows.forEach(r => {
      if (byGroup && r.group !== lastG) {
        lastG = r.group;
        const gk = this.e(r.group || '');
        html += '<tr class="bg-slate-100"><td colspan="4" class="px-2 py-1.5 font-semibold">' + (r.group ? this.e(r.group) : 'Chưa có nhóm') + '</td>' +
          (r.group ? (parts.length ? parts.map(p => '<td class="px-1 py-1 text-center"><input data-gpart="' + this.e(p.cloId) + '" data-group="' + gk + '" class="grid-in rounded border border-slate-400 px-1 py-0.5" placeholder="nhóm"></td>').join('') + '<td class="px-2 py-1"><button data-gapply="' + gk + '" class="rounded bg-slate-700 px-2 py-0.5 text-xs text-white">Áp cho nhóm</button></td>'
            : '<td class="px-2 py-1 text-center whitespace-nowrap"><input data-gscore data-group="' + gk + '" class="grid-in rounded border border-slate-400 px-1 py-0.5" placeholder="nhóm"> <button data-gapply="' + gk + '" class="rounded bg-slate-700 px-2 py-0.5 text-xs text-white">Áp</button></td>')
            : '<td colspan="' + (cols - 4) + '"></td>') + '</tr>';
      }
      i++;
      const inp = (attr, v, max) => '<input ' + attr + ' data-mssv="' + this.e(r.mssv) + '" data-max="' + max + '" data-orig="' + this.e(v == null ? '' : v) + '" value="' + this.e(v == null ? '' : String(v).replace('.', ',')) + '" class="grid-in rounded border border-slate-300 px-1 py-1" inputmode="decimal">';
      html += '<tr class="border-t border-slate-100" data-row="' + this.e(r.mssv) + '"><td class="px-2 py-1 text-xs text-slate-400">' + i + '</td><td class="px-2 py-1 font-mono">' + this.e(r.mssv) + '</td><td class="px-2 py-1">' + this.e(r.fullName) +
        '</td><td class="px-2 py-1 text-xs">' + this.e(r.group) + '</td>' +
        (parts.length ? parts.map(p => '<td class="px-1 py-1 text-center">' + inp('data-part="' + this.e(p.cloId) + '"', r.parts[p.cloId], p.max) + '</td>').join('') +
          '<td class="px-2 py-1 text-center font-semibold" data-total>' + this.f(r.score) + '</td>'
          : '<td class="px-2 py-1 text-center">' + inp('data-score', r.score, 10) + '</td>') + '</tr>';
    });
    $('ent-table').innerHTML = html || '<tr><td colspan="' + cols + '" class="px-2 py-4 text-center text-slate-500">Lớp chưa có sinh viên.</td></tr>';
    this.dirty.clear(); this.entryState();
  }
  cellInputs() { return Array.from(this.$('ent-table').querySelectorAll('input[data-mssv]')); }
  entryInput(el) {
    if (!el.dataset.mssv) return;
    const v = this.num(el.value), max = +el.dataset.max;
    const bad = Number.isNaN(v) || (v !== null && (v < 0 || v > max + 1e-9));
    el.classList.toggle('bad', bad);
    const orig = el.dataset.orig === '' ? null : +el.dataset.orig;
    const changed = !(v === orig || (v !== null && orig !== null && Math.abs(v - orig) < 1e-9));
    el.classList.toggle('chg', changed && !bad);
    const key = el.dataset.mssv;
    const rowChanged = Array.from(this.$('ent-table').querySelectorAll('input[data-mssv="' + CSS.escape(key) + '"]')).some(x => x.classList.contains('chg') || x.classList.contains('bad'));
    if (rowChanged) this.dirty.add(key); else this.dirty.delete(key);
    if (el.dataset.part !== undefined) {
      const tr = el.closest('tr'); const ps = Array.from(tr.querySelectorAll('input[data-part]')).map(x => this.num(x.value));
      const any = ps.some(x => x !== null && !Number.isNaN(x));
      tr.querySelector('[data-total]').textContent = any ? this.f(ps.reduce((s, x) => s + (x && !Number.isNaN(x) ? x : 0), 0)) : '';
    }
    this.entryState();
  }
  entryState() {
    const bad = this.$('ent-table').querySelectorAll('input.bad').length;
    const b = this.$('ent-save');
    b.disabled = !this.dirty.size || bad > 0;
    b.textContent = bad ? bad + ' ô sai' : (this.dirty.size ? 'Lưu ' + this.dirty.size + ' SV' : 'Lưu điểm');
  }
  entryKey(ev) {
    const el = ev.target; if (!el.dataset || el.dataset.mssv === undefined) return;
    if (ev.key !== 'Enter' && ev.key !== 'ArrowDown' && ev.key !== 'ArrowUp') return;
    ev.preventDefault();
    const same = this.cellInputs().filter(x => (x.dataset.part || 's') === (el.dataset.part || 's'));
    const i = same.indexOf(el) + (ev.key === 'ArrowUp' ? -1 : 1);
    if (same[i]) { same[i].focus(); same[i].select(); }
  }
  entryPaste(ev) {
    const el = ev.target; if (!el.dataset || el.dataset.mssv === undefined) return;
    const text = (ev.clipboardData || window.clipboardData).getData('text');
    const lines = text.replace(/\r/g, '').split('\n').filter((l, k, a) => !(k === a.length - 1 && l === ''));
    if (lines.length < 2 && !/\t/.test(text)) return;   // dán một ô: để trình duyệt tự xử lý
    ev.preventDefault();
    const rowsIn = this.cellInputs().filter(x => (x.dataset.part || 's') === (el.dataset.part || 's'));
    const start = rowsIn.indexOf(el);
    lines.forEach((line, k) => {
      const target = rowsIn[start + k]; if (!target) return;
      const cells = line.split('\t');
      const tr = target.closest('tr'); const all = Array.from(tr.querySelectorAll('input[data-mssv]'));
      const from = all.indexOf(target);
      cells.forEach((c, j) => { const t = all[from + j]; if (t) { t.value = c.trim(); this.entryInput(t); } });
    });
    this.toast('Đã dán ' + lines.length + ' dòng. Kiểm tra ô vàng rồi bấm Lưu.');
  }
  groupApply(group) {
    const tb = this.$('ent-table');
    const gs = tb.querySelector('input[data-gscore][data-group="' + CSS.escape(group) + '"]');
    const gparts = Array.from(tb.querySelectorAll('input[data-gpart][data-group="' + CSS.escape(group) + '"]'));
    const members = this.entry.rows.filter(r => r.group === group).map(r => r.mssv);
    members.forEach(m => {
      const tr = tb.querySelector('tr[data-row="' + CSS.escape(m) + '"]'); if (!tr) return;
      if (gs) { const t = tr.querySelector('input[data-score]'); if (gs.value.trim() !== '') { t.value = gs.value.trim(); this.entryInput(t); } }
      gparts.forEach(g => { const t = tr.querySelector('input[data-part="' + CSS.escape(g.dataset.gpart) + '"]'); if (t && g.value.trim() !== '') { t.value = g.value.trim(); this.entryInput(t); } });
    });
    this.toast('Đã chép điểm nhóm cho ' + members.length + ' SV. Có thể sửa riêng từng em trước khi lưu.');
  }
  async saveEntry() {
    const tb = this.$('ent-table'), parts = this.entryParts();
    const rows = Array.from(this.dirty).map(m => {
      const tr = tb.querySelector('tr[data-row="' + CSS.escape(m) + '"]');
      if (parts.length) { const p = {}; parts.forEach(x => { p[x.cloId] = tr.querySelector('input[data-part="' + CSS.escape(x.cloId) + '"]').value.trim(); }); return { mssv: m, parts: p }; }
      return { mssv: m, score: tr.querySelector('input[data-score]').value.trim() };
    });
    try {
      const r = await this.api.cloSaveScores(this.token, this.classId, this.entry.column.columnId, rows);
      this.toast('Đã lưu điểm ' + r.saved + ' SV.');
      this.dirty.clear(); await this.loadEntry(true);
    } catch (err) { this.fail(err); }
  }

  /* ================= 5. Bảng điểm & xuất ================= */
  async loadReport() {
    const $ = this.$;
    $('rep-count').textContent = 'Đang tải…';
    try {
      this.report = await this.api.cloReport(this.token, this.classId ? { classId: this.classId } : { courseId: this.courseId });
      this.drawReport();
    } catch (err) { $('rep-count').textContent = ''; this.fail(err); }
  }
  drawReport() {
    const $ = this.$, d = this.report, pass = GradeBook.passScore(d), multi = d.classes.length > 1;
    const st = d.cloStats;
    $('rep-clo').innerHTML = '<div class="flex flex-wrap items-baseline justify-between gap-2"><h2 class="font-semibold">Mức đạt CLO — ' + this.e(d.course.code) + (multi ? ' (cả ' + d.classes.length + ' lớp)' : ' · ' + this.e(d.classes[0].classCode)) + '</h2>' +
      '<span class="text-xs text-slate-500">SV đạt khi ≥ ' + this.f(pass, 1) + ' · Chỉ tiêu ≥ ' + this.f(d.settings.targetPct, 0) + '% SV đạt</span></div>' +
      (d.clos.length ? '<div class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">' + d.clos.map((c, i) => {
        const s = st[i], pct = s.passRate;
        const color = s.met === null ? 'border-slate-200 bg-slate-50' : (s.met ? 'border-emerald-200 bg-emerald-50' : 'border-red-200 bg-red-50');
        return '<div class="rounded-xl border p-3 ' + color + '" title="' + this.e(c.description) + '"><div class="flex justify-between text-sm"><b>' + this.e(c.code) + '</b><span class="text-xs text-slate-500">trọng số ' + this.f(s.coverage, 0) + '%</span></div>' +
          '<div class="mt-1 text-2xl font-bold tabular-nums">' + (pct == null ? '—' : this.f(pct, 1) + '%') + '</div>' +
          '<div class="h-1.5 w-full rounded bg-slate-200"><div class="h-1.5 rounded ' + (s.met ? 'bg-emerald-600' : 'bg-red-500') + '" style="width:' + Math.min(100, pct || 0) + '%"></div></div>' +
          '<div class="mt-1 text-xs text-slate-600">' + s.passed + '/' + s.assessed + ' SV đạt · TB ' + this.f(s.average, 2) + ' · ' + (s.met === null ? 'chưa có điểm' : (s.met ? 'ĐẠT' : 'CHƯA ĐẠT')) + '</div>' +
          (s.coverage === 0 ? '<div class="text-xs font-semibold text-red-700">Chưa có bài nào đánh giá CLO này</div>' : '') + '</div>';
      }).join('') + '</div>' : '<p class="mt-2 text-sm text-amber-700">Môn chưa khai báo CLO (tab 1).</p>');

    const { cols, rows } = GradeBook.flatRows(d);
    $('rep-head').innerHTML = '<tr><th class="px-2 py-2">MSSV</th><th class="px-2 py-2">Họ tên</th>' + (multi ? '<th class="px-2 py-2">Lớp</th>' : '') + '<th class="px-2 py-2">Nhóm</th>' +
      cols.map(c => '<th class="px-2 py-2 text-center">' + this.e(c.name) + '<br><span class="normal-case">' + this.f(c.weight, 0) + '%</span></th>').join('') +
      '<th class="px-2 py-2 text-center">Điểm HP</th><th class="px-2 py-2 text-center">Chữ</th><th class="px-2 py-2 text-center">Hệ 4</th>' +
      d.clos.map(c => '<th class="px-2 py-2 text-center bg-emerald-50">' + this.e(c.code) + '</th>').join('') + '</tr>';
    $('rep-table').innerHTML = rows.length ? rows.map(r => '<tr class="border-t border-slate-100' + (r.banned ? ' bg-amber-50' : '') + '"><td class="px-2 py-1 font-mono">' + this.e(r.mssv) + '</td><td class="px-2 py-1">' + this.e(r.fullName) +
      (r.banned ? ' <span class="text-xs text-red-700" title="Theo chuyên cần">cấm thi</span>' : '') + '</td>' + (multi ? '<td class="px-2 py-1 text-xs">' + this.e(r.classCode) + '</td>' : '') +
      '<td class="px-2 py-1 text-xs">' + this.e(r.group) + '</td>' +
      r.colScores.map(s => '<td class="px-2 py-1 text-center tabular-nums">' + this.f(s) + '</td>').join('') +
      '<td class="px-2 py-1 text-center font-semibold tabular-nums">' + this.f(r.rounded, 1) + '</td><td class="px-2 py-1 text-center">' + this.e(r.letter) + '</td><td class="px-2 py-1 text-center">' + this.f(r.gpa4, 1) + '</td>' +
      d.clos.map(c => { const v = r.clo[c.cloId]; return '<td class="px-2 py-1 text-center tabular-nums ' + (v == null ? 'text-slate-300' : (v + 1e-9 >= pass ? 'text-emerald-700' : 'font-semibold text-red-700')) + '">' + (v == null ? '—' : this.f(v, 1)) + '</td>'; }).join('') +
      '</tr>').join('') : '<tr><td colspan="20" class="px-2 py-4 text-center text-slate-500">Chưa có sinh viên.</td></tr>';
    const done = rows.filter(r => r.rounded !== null);
    $('rep-count').textContent = rows.length + ' SV · ' + done.length + ' có điểm HP · TB ' + this.f(done.length ? done.reduce((s, r) => s + r.rounded, 0) / done.length : null);
  }
  fileBase() {
    const d = this.report;
    return (d.course.code + '_' + (d.classes.length > 1 ? 'ca-mon' : d.classes[0].classCode)).replace(/[^\w.\-]+/g, '_');
  }
  exportGrades() {
    if (!this.report) return;
    XlsxWriter.download(XlsxWriter.build(GradeBook.gradeSheets(this.report, this.header())), 'bang-diem_' + this.fileBase() + '.xlsx');
  }
  exportClo() {
    if (!this.report) return;
    if (!this.report.clos.length) { this.toast('Môn chưa có CLO — khai báo ở tab 1 trước.', 'error'); return; }
    XlsxWriter.download(XlsxWriter.build(GradeBook.cloSheets(this.report, this.header())), 'bao-cao-CLO_' + this.fileBase() + '.xlsx');
  }
  printA4() {
    if (!this.report) return;
    const f = this.$('hdr-form');
    const area = this.$('print-area');
    area.innerHTML = GradeBook.printHtml(this.report, this.header(), { groups: f.pGroups.checked, clo: f.pClo.checked });
    const wide = this.report.classes.some(c => c.columns.length + (f.pClo.checked ? this.report.clos.length : 0) + (f.pGroups.checked ? 1 : 0) > 7);
    let st = document.getElementById('print-page');
    if (!st) { st = document.createElement('style'); st.id = 'print-page'; document.head.appendChild(st); }
    st.textContent = '@media print { @page { size: A4 ' + (wide ? 'landscape' : 'portrait') + '; } }';
    setTimeout(() => window.print(), 50);
  }
  header() {
    const f = this.$('hdr-form'), o = {};
    ['org1', 'org2', 'unit', 'place', 'sign1', 'sign2', 'sign3'].forEach(k => { o[k] = f[k].value.trim(); });
    return o;
  }
  loadHeader() {
    let h = {}; try { h = JSON.parse(localStorage.getItem('diemclo_header') || '{}'); } catch (e) { h = {}; }
    const v = Object.assign({}, GradeBook.DEFAULT_HEADER, h), f = this.$('hdr-form');
    ['org1', 'org2', 'unit', 'place', 'sign1', 'sign2', 'sign3'].forEach(k => { f[k].value = v[k]; });
  }
  saveHeader() { try { localStorage.setItem('diemclo_header', JSON.stringify(this.header())); } catch (e) { /* chế độ riêng tư */ } }
}
