/* js/oppm/oppm-gv-du-an.js — Tab "Dự án nhóm" của oppm/gv.html (giai đoạn 2):
 * chia nhóm, giao dự án theo tình huống, mở kỳ báo cáo, theo dõi từng dự án (phiếu OPPM, sổ minh chứng nhiệm vụ,
 * kỳ đã nộp với kiểm tra NL1–NL6 của hệ thống, biến cố, họp, tự học). Chỉ xem — điểm chính thức ở giai đoạn 3.
 * API: docs/04 mục 47. Mọi lần mở một dự án đều ghi nhật ký quản trị (Cam kết bảo mật). */
(() => {
  const $ = id => document.getElementById(id);
  const { esc, logLine, STATE_CLS } = OppmSheet;
  const el = (tag, cls, html) => { const e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; };
  const G = () => window.OppmGV;
  const MODE = { GROUP: 'Dự án nhóm', INDIVIDUAL_PRE: 'Phiếu cá nhân đầu kỳ', INDIVIDUAL_POST: 'Phiếu cá nhân cuối kỳ', INDIVIDUAL: 'Dự án cá nhân' };
  const ST = { OPEN: 'Mở', DRAFT: 'Nháp', CLOSED: 'Đóng', HIDDEN: 'Ẩn' };
  const SHEET_ST = { DRAFT: 'Đang soạn', SUBMITTED: 'Đã nộp', SYS_GRADED: 'Hệ thống đã kiểm tra', FINAL: 'Giảng viên đã duyệt' };
  const ATT = { PRESENT: 'Có mặt', LATE: 'Trễ', ABSENT_EXCUSED: 'Vắng có phép', ABSENT: 'Vắng' };
  const MIN = { muc_tieu: 'Mục tiêu cuộc họp', noi_dung: 'Nội dung', quyet_dinh: 'Quyết định', phan_cong: 'Phân công' };
  const fmt = v => v == null ? '—' : Number(v).toLocaleString('vi-VN', { maximumFractionDigits: 2 });
  const dtl = v => v ? String(v).replace(' ', 'T').slice(0, 16) : '';
  const th = 'px-2 py-1 text-left', td = 'px-2 py-1 align-top';
  const btn2 = 'rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs font-semibold hover:border-blue-600';
  const S = { scenarios: [], assignments: [], asgId: '', d: null, dtab: 'nv' };

  async function load() {
    await Promise.all([loadTeams(), loadAsg()]);
    if (S.asgId && S.assignments.some(a => a.assignmentId === S.asgId)) await loadProjects(S.asgId);
    else { S.asgId = ''; $('da-prj-box').classList.add('hidden'); $('da-detail').classList.add('hidden'); }
  }

  /* ---- 1. Nhóm ---- */
  async function loadTeams() {
    const d = await G().api.get('oppmGvTeams', G().C());
    const box = $('da-teams');
    let h = '<table class="min-w-full text-sm"><thead><tr class="bg-slate-100"><th class="' + th + '">Nhóm</th><th class="' + th + '">Thành viên (★ trưởng nhóm)</th><th class="' + th + '">Nguồn</th></tr></thead><tbody>';
    d.teams.forEach(t => {
      h += '<tr class="border-b"><td class="' + td + ' font-semibold">' + esc(t.name) + '</td><td class="' + td + '">' +
        t.members.map(m => (m.role === 'LEADER' ? '★ ' : '') + esc(m.mssv + ' ' + m.name)).join('; ') + '</td><td class="' + td + '">' + (t.fromGroup ? 'trang điểm' : 'nhập tay') + '</td></tr>';
    });
    if (!d.teams.length) h += '<tr><td colspan="3" class="' + td + ' text-slate-500">Chưa chia nhóm.' + (d.studentGroups ? ' Lớp gốc có ' + d.studentGroups + ' nhóm ở trang điểm.' : '') + '</td></tr>';
    h += '</tbody></table>';
    if (d.unassigned.length) h += '<p class="mt-2 text-sm text-amber-800"><b>Chưa vào nhóm (' + d.unassigned.length + '):</b> ' + d.unassigned.map(s => esc(s.mssv + ' ' + s.name)).join('; ') + '</p>';
    box.innerHTML = h;
    $('da-team-text').value = d.teams.map(t => {
      const lead = t.members.find(m => m.role === 'LEADER');
      const rest = t.members.filter(m => m !== lead);
      return t.name + ': ' + (lead ? [lead].concat(rest) : rest).map(m => m.mssv).join(', ');
    }).join('\n');
  }

  async function saveTeams(fromGroups) {
    let body;
    if (fromGroups) body = { fromGroups: true };
    else {
      const teams = $('da-team-text').value.split('\n').map(l => l.trim()).filter(Boolean).map(l => {
        const i = l.indexOf(':');
        if (i < 0) return null;
        const members = l.slice(i + 1).split(/[\s,;]+/).filter(Boolean);
        return { name: l.slice(0, i).trim(), leader: members[0] || '', members };
      });
      if (teams.some(t => !t)) { G().msg('Mỗi dòng phải có dạng "Tên nhóm: MSSV, MSSV…".'); return; }
      body = { teams };
    }
    try {
      const r = await G().api.post('oppmGvSaveTeams', G().C(body));
      G().msg('Đã lưu ' + r.teams + ' nhóm' + (r.removed ? ', xoá ' + r.removed + ' nhóm trống' : '') + (r.hidden ? ', ẩn ' + r.hidden + ' nhóm đã có dự án' : '') + '.' +
        (r.unknown.length ? ' MSSV không có trong lớp: ' + r.unknown.join(', ') + '.' : ''), r.unknown.length ? '' : 'ok');
      await loadTeams();
    } catch (e) { G().fail(e); }
  }

  /* ---- 2. Giao dự án ---- */
  async function loadAsg() {
    const d = await G().api.get('oppmGvScenarios', G().C());
    S.scenarios = d.scenarios; S.assignments = d.assignments;
    const f = $('da-asg-form'), cur = f.scenarioId.value;
    f.scenarioId.innerHTML = d.scenarios.map(s => '<option value="' + esc(s.scenarioId) + '">' + esc(s.code + ' — ' + s.title) + '</option>').join('') || '<option value="">(chưa có — quản trị bấm Nạp dữ liệu mẫu)</option>';
    if (cur && d.scenarios.some(s => s.scenarioId === cur)) f.scenarioId.value = cur;
    if (!f.assignmentId.value) fillBrief(true);
    const box = $('da-asg');
    if (!d.assignments.length) { box.innerHTML = '<p class="text-sm text-slate-500">Chưa giao dự án nào.</p>'; return; }
    const t = el('table', 'min-w-full text-sm');
    t.innerHTML = '<thead><tr class="bg-slate-100"><th class="' + th + '">Dự án giao</th><th class="' + th + '">Chế độ</th><th class="' + th + '">Kỳ đang mở</th><th class="' + th + '">Trạng thái</th><th class="' + th + '">Số dự án</th><th class="' + th + '"></th></tr></thead>';
    const tb = el('tbody');
    d.assignments.forEach(a => {
      const tr = el('tr', 'border-b' + (a.assignmentId === S.asgId ? ' bg-blue-50' : ''));
      tr.innerHTML = '<td class="' + td + '"><b>' + esc(a.title) + '</b><br><span class="text-xs text-slate-500">' + esc(a.scenario) + '</span></td><td class="' + td + '">' + esc(MODE[a.mode]) + '</td>' +
        '<td class="' + td + '">' + a.period + ' / ' + a.periodCount + (a.period === 0 ? ' <span class="text-xs text-slate-500">(lập kế hoạch)</span>' : '') + '</td><td class="' + td + '">' + esc(ST[a.status]) + '</td><td class="' + td + '">' + a.projects + '</td>';
      const c = el('td', td + ' space-x-1 whitespace-nowrap');
      const b1 = el('button', btn2, 'Xem dự án'); b1.onclick = () => loadProjects(a.assignmentId).catch(G().fail);
      const b2 = el('button', btn2, 'Sửa'); b2.onclick = () => editAsg(a);
      c.append(b1, b2);
      if (a.period < a.periodCount) {
        const b3 = el('button', 'rounded-lg bg-amber-600 px-2 py-1 text-xs font-semibold text-white hover:bg-amber-700', 'Mở kỳ ' + (a.period + 1));
        b3.title = 'Người học báo cáo kỳ ' + (a.period + 1) + '; biến cố của kỳ được phát cho mọi nhóm';
        b3.onclick = () => advance(a, a.period + 1);
        c.appendChild(b3);
      }
      if (a.period > 0) { const b4 = el('button', btn2, '↶ kỳ ' + (a.period - 1)); b4.title = 'Lùi kỳ (biến cố đã phát vẫn giữ)'; b4.onclick = () => advance(a, a.period - 1); c.appendChild(b4); }
      if (a.mode === 'GROUP') {
        const b5 = el('button', a.peerOpen ? 'rounded-lg bg-emerald-600 px-2 py-1 text-xs font-semibold text-white hover:bg-emerald-700' : btn2, a.peerOpen ? 'Đóng đánh giá chéo' : 'Mở đánh giá chéo');
        b5.title = 'Người học đánh giá chéo KN1–KN5 cả nhóm và tự nhìn lại (thường mở ở kỳ cuối)';
        b5.onclick = () => peerOpen(a, !a.peerOpen); c.appendChild(b5);
      }
      tr.appendChild(c); tb.appendChild(tr);
    });
    t.appendChild(tb); box.innerHTML = ''; box.appendChild(t);
  }

  function fillBrief(setDefaults) {
    const f = $('da-asg-form'), s = S.scenarios.find(x => x.scenarioId === f.scenarioId.value);
    if (!s) { $('da-brief').innerHTML = ''; return; }
    const b = s.brief || {}, nl = b.nguon_luc || {};
    if (setDefaults) f.periodCount.value = b.so_tuan || 4;
    $('da-brief').innerHTML = '<p><b>Bối cảnh:</b> ' + esc(b.boi_canh || '') + '</p><p><b>Sản phẩm:</b> ' + esc(b.san_pham || '') + '</p>' +
      '<p><b>Nguồn lực:</b> ' + esc(nl.nhan || '') + ' ' + fmt(nl.ngan_sach) + ' ' + esc(nl.don_vi || '') + ' · ' + (b.so_tuan || '?') + ' tuần</p>' +
      '<p><b>Biến cố:</b> ' + (s.events || []).map(e => 'kỳ ' + e.period + ' — ' + esc(e.title)).join('; ') + '</p>';
  }

  function editAsg(a) {
    const f = $('da-asg-form');
    f.assignmentId.value = a.assignmentId; f.scenarioId.value = a.scenarioId; f.mode.value = a.mode; f.title.value = a.title;
    f.periodCount.value = a.periodCount; f.openAt.value = dtl(a.openAt); f.closeAt.value = dtl(a.closeAt); f.status.value = a.status;
    fillBrief(false); f.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  function resetAsg() { const f = $('da-asg-form'); f.reset(); f.assignmentId.value = ''; fillBrief(true); }

  async function saveAsg(e) {
    e.preventDefault();
    const f = $('da-asg-form');
    const body = { assignmentId: f.assignmentId.value, scenarioId: f.scenarioId.value, mode: f.mode.value, title: f.title.value, periodCount: Number(f.periodCount.value || 4),
      openAt: f.openAt.value, closeAt: f.closeAt.value, status: f.status.value };
    try {
      const r = await G().api.post('oppmGvSaveAssignment', G().C(body));
      G().msg('Đã lưu dự án giao. Người học thấy ở tab "Dự án nhóm"; kỳ 0 là lập kế hoạch, bấm "Mở kỳ 1" khi bắt đầu thực hiện.', 'ok');
      S.asgId = r.assignmentId; resetAsg(); await load();
    } catch (err) { G().fail(err); }
  }

  async function peerOpen(a, open) {
    try {
      await G().api.post('oppmGvPeerOpen', G().T({ assignmentId: a.assignmentId, open }));
      G().msg(open ? 'Đã mở đánh giá chéo: người học thấy ở tab "Đánh giá chéo" của dự án.' : 'Đã đóng đánh giá chéo.', 'ok');
      await loadAsg();
    } catch (e) { G().fail(e); }
  }

  async function advance(a, p) {
    if (!confirm('Chuyển "' + a.title + '" sang kỳ ' + p + '?' + (p > a.period ? ' Biến cố của kỳ ' + p + ' sẽ được phát cho mọi nhóm.' : ''))) return;
    try {
      const r = await G().api.post('oppmGvAdvance', G().T({ assignmentId: a.assignmentId, period: p }));
      G().msg('Đang ở kỳ ' + r.period + '. Đã phát ' + r.eventsReleased + ' biến cố mới.', 'ok');
      S.asgId = a.assignmentId; await load();
    } catch (e) { G().fail(e); }
  }

  /* ---- 3. Các dự án ---- */
  async function loadProjects(id) {
    S.asgId = id;
    const d = await G().api.get('oppmGvProjects', G().T({ assignmentId: id }));
    $('da-prj-box').classList.remove('hidden');
    $('da-prj-title').textContent = '3. Các dự án — ' + d.assignment.title + ' (kỳ ' + d.assignment.period + '/' + d.assignment.periodCount + ')';
    const P = d.assignment.periodCount;
    let h = '<table class="min-w-full text-sm"><thead><tr class="bg-slate-100"><th class="' + th + '">Nhóm / người học</th>' +
      Array.from({ length: P + 1 }, (_, i) => '<th class="' + th + '">Kỳ ' + i + '</th>').join('') +
      '<th class="' + th + '">Biến cố xử lý</th><th class="' + th + '">Họp</th><th class="' + th + '">Tự học</th><th class="' + th + '">Hoạt động</th><th class="' + th + '"></th></tr></thead><tbody>';
    d.projects.forEach(p => {
      h += '<tr class="border-b"><td class="' + td + '"><b>' + esc(p.name) + '</b> <span class="text-xs text-slate-500">(' + p.members + ' người)</span></td>';
      for (let i = 0; i <= P; i++) {
        const s = p.sheets.find(x => x.period === i);
        h += '<td class="' + td + ' text-xs">' + (!s ? '<span class="text-slate-400">—</span>' : s.status === 'DRAFT' ? '<span class="text-slate-500">nháp</span>'
          : (s.finalScore != null ? '<b class="text-emerald-700">' + fmt(s.finalScore) + '</b>' : 'HT ' + fmt(s.sysScore))) + '</td>';
      }
      h += '<td class="' + td + '">' + p.eventsDone + '/' + p.events + '</td><td class="' + td + '">' + p.meetings + '</td><td class="' + td + '">' + p.studyMinutes + ' ph</td>' +
        '<td class="' + td + ' text-xs">' + p.activities + (p.lastActivity ? '<br>' + esc(p.lastActivity) : '') + '</td>' +
        '<td class="' + td + '"><button class="' + btn2 + '" data-prj="' + esc(p.projectId) + '">Mở</button></td></tr>';
    });
    if (!d.projects.length) h += '<tr><td colspan="' + (P + 7) + '" class="' + td + ' text-slate-500">Chưa có dự án. Dự án nhóm được tạo khi người học mở lần đầu hoặc khi thầy/cô bấm "Mở kỳ".</td></tr>';
    h += '</tbody></table><p class="mt-1 text-xs text-slate-500">HT = điểm hệ thống đề xuất cho phiếu (thang 10, chỉ phần đo được); số đậm xanh = giảng viên đã duyệt.</p>';
    $('da-prj').innerHTML = h;
    $('da-prj').querySelectorAll('[data-prj]').forEach(b => { b.onclick = () => openProject(b.dataset.prj).catch(G().fail); });
    await loadAsgHighlight();
  }
  async function loadAsgHighlight() {
    document.querySelectorAll('#da-asg tbody tr').forEach((tr, i) => tr.classList.toggle('bg-blue-50', S.assignments[i] && S.assignments[i].assignmentId === S.asgId));
  }

  /* ---- 4. Chi tiết một dự án ---- */
  function sheetInfo(content, period, status) {
    const d = S.d, b = d.scenario.brief || {}, nl = b.nguon_luc || {};
    return { content, members: d.members, weeks: d.scenario.weeks, period, team: d.teamName || (d.members[0] ? d.members[0].name : ''),
      scenario: d.scenario.title, unit: nl.don_vi, unitLabel: nl.nhan, budget: nl.ngan_sach, status,
      taskStates: Object.fromEntries((d.tasks || []).map(t => [t.code, t])) };
  }

  async function openProject(id) {
    S.d = await G().api.get('oppmGvProject', G().T({ projectId: id }));
    renderDetail();
    $('da-detail').scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function renderDetail() {
    const d = S.d, box = $('da-detail');
    box.classList.remove('hidden'); box.innerHTML = '';
    const head = el('div', 'flex flex-wrap items-center gap-2');
    head.innerHTML = '<h3 class="text-lg font-bold">' + esc(d.teamName || d.members.map(m => m.name).join(', ')) + '</h3><span class="text-sm text-slate-600">' + esc(d.assignment.title) +
      ' · kỳ ' + d.assignment.period + '/' + d.assignment.periodCount + ' · ' + d.members.map(m => esc(m.mssv + ' ' + m.name) + (m.role === 'LEADER' ? ' ★' : '')).join('; ') + '</span>';
    const pr = el('button', btn2 + ' ml-auto', 'In phiếu hiện tại');
    pr.onclick = () => OppmSheet.print(sheetInfo(d.sheet.content, d.sheet.period, SHEET_ST[d.sheet.status]));
    const cl = el('button', btn2, 'Đóng'); cl.onclick = () => { box.classList.add('hidden'); S.d = null; };
    head.append(pr, cl); box.appendChild(head);
    const nav = el('nav', 'flex flex-wrap gap-2 text-sm');
    const tabs = { phieu: 'Phiếu kỳ ' + d.sheet.period, nv: 'Nhiệm vụ & minh chứng', kho: 'Kho minh chứng', ky: 'Kỳ đã nộp', bienco: 'Biến cố', hop: 'Họp nhóm', tuhoc: 'Tự học' };
    Object.entries(tabs).forEach(([k, v]) => {
      const b = el('button', 'rounded-lg border px-3 py-1.5 font-semibold ' + (k === S.dtab ? 'border-blue-700 bg-blue-700 text-white' : 'border-slate-300 bg-white hover:border-blue-600'), v);
      b.onclick = () => { S.dtab = k; renderDetail(); };
      nav.appendChild(b);
    });
    box.appendChild(nav);
    const body = el('div', 'space-y-3 text-sm');
    ({ phieu: dPhieu, nv: dTasks, kho: b => { b.innerHTML = OppmSheet.vaultHtml(S.d); }, ky: dHistory, bienco: dEvents, hop: dMeetings, tuhoc: dStudy })[S.dtab](body);
    box.appendChild(body);
  }

  function dPhieu(b) {
    const d = S.d;
    b.appendChild(el('p', 'text-slate-600', 'Trạng thái: <b>' + esc(SHEET_ST[d.sheet.status] || d.sheet.status) + '</b>' + (d.sheet.updatedAt ? ' · lưu lần cuối ' + esc(d.sheet.updatedAt) + ' bởi ' + esc(d.sheet.updatedBy || '') : ' · chưa lưu')));
    const w = el('div', 'overflow-x-auto rounded-lg border border-slate-200 bg-white p-2');
    w.innerHTML = OppmSheet.printHtml(sheetInfo(d.sheet.content, d.sheet.period, SHEET_ST[d.sheet.status]));
    b.appendChild(w);
  }

  function dTasks(b) {
    const d = S.d;
    if (!d.tasks.length) { b.appendChild(el('p', 'text-slate-500', 'Phiếu chưa có nhiệm vụ.')); return; }
    const cnt = {}; d.tasks.forEach(t => { cnt[t.state] = (cnt[t.state] || 0) + 1; });
    b.appendChild(el('p', '', Object.entries(cnt).map(([k, n]) => '<span class="mr-2 rounded px-2 py-0.5 text-xs font-semibold ' + STATE_CLS[k] + '">' + esc(d.taskStates[k] || k) + ': ' + n + '</span>').join('')));
    d.tasks.forEach(t => {
      const c = el('details', 'rounded-xl border border-slate-200 p-3');
      c.innerHTML = '<summary class="cursor-pointer"><b class="text-blue-800">' + esc(t.code) + '</b> ' + esc(t.title) + ' · A: <b>' + esc(t.ownerName || '—') + '</b> ' +
        '<span class="ml-1 rounded px-2 py-0.5 text-xs font-semibold ' + STATE_CLS[t.state] + '">' + esc(t.stateLabel) + (t.attempt ? ' · lần ' + t.attempt : '') + '</span>' + OppmSheet.resultChip(t) + ' <span class="text-xs text-slate-500">' + t.logs.length + ' dòng sổ</span></summary>' +
        '<ul class="mt-2 space-y-2">' + (t.logs.map(logLine).join('') || '<li class="text-slate-500">Chưa có dòng nào.</li>') + '</ul>';
      b.appendChild(c);
    });
  }

  function dHistory(b) {
    const list = S.d.sheets.filter(s => s.status !== 'DRAFT');
    if (!list.length) { b.appendChild(el('p', 'text-slate-500', 'Chưa nộp kỳ nào.')); return; }
    list.slice().reverse().forEach(s => {
      const c = el('div', 'space-y-2 rounded-xl border border-slate-200 p-3');
      c.innerHTML = '<p><b>Kỳ ' + s.period + '</b> · nộp ' + esc(s.submittedAt) + ' bởi ' + esc(s.submittedBy) + ' · hệ thống đề xuất <b>' + fmt(s.sysScore) + '</b>' +
        (s.finalScore != null ? ' · giảng viên duyệt <b class="text-emerald-700">' + fmt(s.finalScore) + '</b>' : '') + '</p>';
      if (s.sys && s.sys.nl) {
        const g = el('div', 'grid gap-2 md:grid-cols-2');
        s.sys.nl.forEach(n => g.appendChild(el('div', 'rounded-lg border border-slate-200 p-2', '<p class="font-semibold">' + esc(n.code + ' ' + n.name) + ' <span class="text-xs text-slate-500">mức gợi ý ' + n.level + '/4</span></p>' +
          n.checks.map(k => '<p>' + (k.ok ? '<span class="text-emerald-700">✓</span> ' : '<span class="text-red-600">✗</span> ') + esc(k.msg) + (k.detail ? ' <span class="text-slate-500">(' + esc(k.detail) + ')</span>' : '') + '</p>').join(''))));
        c.appendChild(g);
      }
      const v = el('button', btn2, 'Bản in kỳ ' + s.period); v.onclick = () => OppmSheet.print(sheetInfo(s.content, s.period, SHEET_ST[s.status]));
      c.appendChild(v); c.appendChild(gradeForm(s)); b.appendChild(c);
    });
  }

  /* Duyệt phiếu: mức 1–4 cho NL1–NL6, điểm = trung bình mức × 2,5 (sửa được, lệch > 1 phải ghi nhận xét). */
  function gradeForm(s) {
    const sysLv = {}; ((s.sys || {}).nl || []).forEach(n => { sysLv[n.code] = n.level; });
    const cur = s.gvLevels || {};
    const f = el('form', 'mt-2 space-y-2 rounded-lg border border-amber-200 bg-amber-50 p-3');
    f.innerHTML = '<p class="font-semibold">' + (s.status === 'FINAL' ? 'Đã duyệt: ' + fmt(s.finalScore) + ' — duyệt lại' : 'Giảng viên duyệt kỳ ' + s.period) + '</p>' +
      '<div class="grid gap-2 sm:grid-cols-3">' + Object.entries(S.d.nl).map(([k, name]) => '<label class="text-xs">' + esc(k + ' ' + name) +
        '<select name="' + k + '" class="mt-0.5 w-full rounded border border-slate-300 px-1 py-1 text-sm">' + [1, 2, 3, 4].map(v =>
          '<option value="' + v + '"' + ((cur[k] || sysLv[k]) === v ? ' selected' : '') + '>' + v + (sysLv[k] === v ? ' (hệ thống gợi ý)' : '') + '</option>').join('') + '</select></label>').join('') + '</div>' +
      '<div class="flex flex-wrap items-end gap-3"><label class="text-xs">Điểm (để trống = trung bình mức × 2,5) <input name="score" type="number" min="0" max="10" step="0.1" class="mt-0.5 w-24 rounded border border-slate-300 px-2 py-1 text-sm" value="' + (s.status === 'FINAL' ? s.finalScore : '') + '"></label>' +
      '<span class="text-sm">Quy đổi: <b data-sug></b></span></div>' +
      '<label class="block text-xs">Nhận xét cho nhóm (bắt buộc nếu điểm lệch mức quy đổi quá 1) <textarea name="note" rows="2" class="mt-0.5 w-full rounded border border-slate-300 px-2 py-1 text-sm">' + esc(s.finalNote || '') + '</textarea></label>' +
      '<button class="rounded-lg bg-amber-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-amber-700">Duyệt điểm kỳ ' + s.period + '</button>';
    const levels = () => Object.fromEntries(Object.keys(S.d.nl).map(k => [k, Number(f[k].value)]));
    const sug = () => { const l = Object.values(levels()); f.querySelector('[data-sug]').textContent = fmt(Math.round(l.reduce((a, b) => a + b, 0) / l.length * 2.5 * 100) / 100); };
    f.addEventListener('change', sug); sug();
    f.onsubmit = async e => {
      e.preventDefault();
      try {
        const r = await G().api.post('oppmGvGradeSheet', G().T({ sheetId: s.sheetId, levels: levels(), score: f.score.value, note: f.note.value }));
        G().msg('Đã duyệt kỳ ' + s.period + ': ' + fmt(r.finalScore) + ' điểm.', 'ok');
        await openProject(S.d.projectId); if (S.asgId) loadProjects(S.asgId).catch(() => {});
      } catch (err) { G().fail(err); }
    };
    return f;
  }

  function dEvents(b) {
    if (!S.d.events.length) { b.appendChild(el('p', 'text-slate-500', 'Chưa có biến cố nào được phát.')); return; }
    S.d.events.forEach(e => {
      const r = e.response || {};
      b.appendChild(el('div', 'rounded-xl border border-slate-200 p-3', '<p><b>Kỳ ' + e.period + ' — ' + esc((e.payload || {}).title || e.code) + '</b> <span class="text-xs text-slate-500">phát ' + esc(e.releasedAt) + '</span></p>' +
        '<p class="text-slate-700">' + esc((e.payload || {}).text || '') + '</p>' +
        (e.respondedAt ? '<p class="mt-1 rounded bg-emerald-50 p-2"><b>' + esc(e.respondedBy) + '</b> xử lý lúc ' + esc(e.respondedAt) + ': ' + esc(r.analysis || r.text || JSON.stringify(r)) + '</p>' : '<p class="mt-1 text-amber-700">Chưa xử lý.</p>')));
    });
  }

  function dMeetings(b) {
    if (!S.d.meetings.length) { b.appendChild(el('p', 'text-slate-500', 'Chưa có biên bản họp.')); return; }
    S.d.meetings.forEach(m => {
      const mi = m.minutes || {};
      const rows = Object.entries(mi).filter(([, v]) => v && (typeof v === 'string' ? v.trim() : true)).map(([k, v]) => '<p><b>' + esc(MIN[k] || k) + ':</b> ' + esc(typeof v === 'string' ? v : JSON.stringify(v)) + '</p>').join('');
      b.appendChild(el('div', 'rounded-xl border border-slate-200 p-3', '<p><b>Cuộc họp số ' + m.no + '</b> · ' + esc(m.heldAt) + (m.period != null ? ' · kỳ ' + m.period : '') + ' · ghi: ' + esc(m.recordedByName) + '</p>' + rows +
        '<p class="mt-1 text-xs">' + m.attendance.map(a => esc(a.name) + ': ' + esc(ATT[a.status] || a.status) + (a.contributions ? ' (' + a.contributions + ' ý kiến)' : '') + (a.confirmedAt ? ' ✓' : ' — chưa xác nhận')).join('; ') + '</p>'));
    });
  }

  function dStudy(b) {
    const d = S.d, W = d.scenario.weeks;
    const t = el('div', 'overflow-x-auto');
    t.innerHTML = '<table class="min-w-full text-sm"><thead><tr class="bg-slate-100"><th class="' + th + '">Thành viên</th>' + Array.from({ length: W }, (_, i) => '<th class="' + th + '">Tuần ' + (i + 1) + '</th>').join('') + '</tr></thead><tbody>' +
      d.members.map(m => '<tr class="border-b"><td class="' + td + '">' + esc(m.name) + '</td>' + Array.from({ length: W }, (_, i) => {
        const x = d.studySummary.find(s => s.learnerId === m.learnerId && s.week === i + 1);
        return '<td class="' + td + '">' + (x ? x.done + '/' + x.plan + ' ph' : '—') + '</td>';
      }).join('') + '</tr>').join('') + '</tbody></table><p class="text-xs text-slate-500">phút đã học / phút cam kết</p>';
    b.appendChild(t);
    d.study.filter(s => s.kind === 'LOG').forEach(s => {
      const who = (d.members.find(m => m.learnerId === s.learnerId) || {}).name || '';
      b.appendChild(el('div', 'rounded-lg border border-slate-200 p-2', '<p class="text-xs text-slate-500">' + esc(who) + ' · tuần ' + s.week + ' · ' + s.minutes + ' phút · ' + esc(s.at) + '</p>' +
        (s.sourceTitle ? '<p><b>Nguồn:</b> ' + (s.sourceUrl ? '<a class="text-blue-700 underline" target="_blank" rel="noopener" href="' + esc(s.sourceUrl) + '">' + esc(s.sourceTitle) + '</a>' : esc(s.sourceTitle)) + '</p>' : '') +
        (s.learned ? '<p>' + esc(s.learned) + '</p>' : '')));
    });
  }

  document.addEventListener('DOMContentLoaded', () => {
    $('da-from-groups').onclick = () => { if (confirm('Thay cách chia nhóm hiện tại bằng nhóm ở trang Nhập điểm & CLO?')) saveTeams(true); };
    $('da-save-teams').onclick = () => saveTeams(false);
    $('da-asg-form').onsubmit = saveAsg;
    $('da-asg-form').scenarioId.onchange = () => fillBrief(!$('da-asg-form').assignmentId.value);
    $('da-asg-new').onclick = resetAsg;
  });

  window.OppmGvDuAn = { load };
})();
