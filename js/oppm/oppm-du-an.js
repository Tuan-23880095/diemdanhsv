/* js/oppm/oppm-du-an.js — Người học: dự án nhóm (giai đoạn 2) trong oppm/index.html — phiếu OPPM theo kỳ (cả nhóm cùng sửa,
 * tự lưu), bản in một trang, biến cố, biên bản họp, tự học, các kỳ đã nộp. API: docs/04 mục 47. */
(() => {
  const $ = id => document.getElementById(id);
  const esc = OppmSheet.esc;
  const el = (tag, cls, html) => { const e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; };
  const inp = 'rounded-lg border border-slate-300 px-2 py-1.5 text-sm focus:border-blue-600 focus:outline-none';
  const btn = 'rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800';
  const btn2 = 'rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm font-semibold hover:border-blue-600';
  const MODE = { GROUP: 'Dự án nhóm', INDIVIDUAL_PRE: 'Phiếu cá nhân đầu kỳ', INDIVIDUAL_POST: 'Phiếu cá nhân cuối kỳ', INDIVIDUAL: 'Dự án cá nhân' };
  const SHEET_ST = { DRAFT: 'Đang soạn', SUBMITTED: 'Đã nộp', SYS_GRADED: 'Đã nộp — hệ thống đã kiểm tra', FINAL: 'Giảng viên đã duyệt' };
  const ACTIONS = { phan_lai_viec: 'Phân lại việc', doi_lich: 'Đổi lịch', dieu_chinh_chi_phi: 'Điều chỉnh chi phí/nguồn lực', them_viec: 'Thêm việc', bao_giang_vien: 'Báo giảng viên', khac: 'Khác' };
  const ATT = { PRESENT: 'Có mặt', LATE: 'Trễ', ABSENT_EXCUSED: 'Vắng có phép', ABSENT: 'Vắng' };
  const fmt = v => v == null ? '—' : Number(v).toLocaleString('vi-VN', { maximumFractionDigits: 2 });
  const S = { d: null, ed: null, dirty: false, timer: null, tab: 'phieu', me: null };
  const sv = () => window.OppmSV;
  const call = (m, a, extra) => sv().api[m](a, sv().ctx(Object.assign({ projectId: S.d && S.d.projectId }, extra || {})));

  async function list() {
    const box = $('da-list'); box.innerHTML = '';
    const d = await sv().api.get('oppmProjects', sv().ctx());
    if (!d.projects.length) { box.appendChild(el('p', 'rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600', 'Giảng viên chưa giao dự án nào.')); return; }
    d.projects.forEach(p => {
      const card = el('div', 'rounded-2xl border border-slate-200 bg-white p-4 shadow-sm');
      card.innerHTML = '<div class="flex flex-wrap items-center gap-2"><span class="rounded bg-blue-50 px-2 py-0.5 text-xs text-blue-800">' + esc(MODE[p.mode] || p.mode) + '</span>' +
        (p.team ? '<span class="rounded bg-slate-100 px-2 py-0.5 text-xs font-semibold">' + esc(p.team) + '</span>' : '') +
        '<span class="font-bold">' + esc(p.title) + '</span></div>' +
        '<p class="mt-1 text-sm text-slate-600">' + esc(p.scenario) + ' · ' + (p.period === 0 ? 'Kỳ 0 — lập phiếu' : 'Kỳ ' + p.period + '/' + p.periodCount) +
        (p.sheetStatus ? ' · ' + esc(SHEET_ST[p.sheetStatus] || p.sheetStatus) : '') + (p.eventsOpen ? ' · <span class="font-semibold text-red-700">' + p.eventsOpen + ' biến cố chưa xử lý</span>' : '') +
        (p.open ? '' : ' · <span class="text-red-600">đang đóng</span>') + '</p>';
      if (p.needTeam) card.appendChild(el('p', 'mt-2 text-sm text-amber-800', 'Bạn chưa được xếp nhóm. Báo giảng viên.'));
      else { const b = el('button', btn + ' mt-2', 'Mở dự án'); b.onclick = () => open(p.projectId); card.appendChild(b); }
      box.appendChild(card);
    });
  }

  async function open(projectId, keepTab) {
    try {
      S.d = await sv().api.get('oppmProject', sv().ctx({ projectId }));
      const d = S.d;
      $('prj-meta').textContent = (MODE[d.assignment.mode] || '') + ' · ' + (d.assignment.period === 0 ? 'Kỳ 0 — lập phiếu' : 'Kỳ ' + d.assignment.period + '/' + d.assignment.periodCount) +
        (d.assignment.closeAt ? ' · hạn ' + d.assignment.closeAt.slice(0, 16) : '');
      $('prj-title').textContent = d.assignment.title;
      $('prj-members').innerHTML = '<b>Thành viên:</b> ' + d.members.map(m => esc(m.name) + (m.role === 'LEADER' ? ' (trưởng nhóm)' : '')).join(', ');
      const b = d.scenario.brief || {};
      $('prj-brief').innerHTML = '<p><b>Bối cảnh:</b> ' + esc(b.boi_canh) + '</p><p><b>Sản phẩm:</b> ' + esc(b.san_pham) + '</p>' +
        (b.nguon_luc ? '<p><b>' + esc(b.nguon_luc.nhan) + ':</b> ' + fmt(b.nguon_luc.ngan_sach) + ' ' + esc(b.nguon_luc.don_vi) + '</p>' : '') +
        (b.goi_y_nhiem_vu ? '<p><b>Gợi ý nhiệm vụ:</b> ' + b.goi_y_nhiem_vu.map(esc).join('; ') + '</p>' : '');
      const open = d.events.filter(e => !e.respondedAt).length;
      $('n-ev').textContent = open ? '(' + open + ')' : '';
      document.querySelector('[data-ptab="hop"]').classList.toggle('hidden', d.assignment.mode !== 'GROUP');
      document.querySelector('[data-ptab="danhgia"]').classList.toggle('hidden', d.assignment.mode !== 'GROUP');
      $('n-peer').textContent = d.assignment.peerOpen ? '(đang mở)' : '';
      if (keepTab && S.tab === 'danhgia' && d.assignment.mode !== 'GROUP') S.tab = 'phieu';
      sv().show('v-prj');
      ptab(keepTab ? S.tab : 'phieu');
    } catch (e) { sv().fail(e); }
  }

  function ptab(t) {
    S.tab = t;
    document.querySelectorAll('.ptab').forEach(b => {
      const on = b.dataset.ptab === t;
      b.className = 'ptab rounded-lg border px-3 py-1.5 font-semibold ' + (on ? 'border-blue-700 bg-blue-700 text-white' : 'border-slate-300 bg-white hover:border-blue-600') + (b.classList.contains('hidden') ? ' hidden' : '');
    });
    ['phieu', 'nv', 'bienco', 'hop', 'tuhoc', 'ky', 'danhgia', 'kho'].forEach(x => $('ptab-' + x).classList.toggle('hidden', x !== t));
    if (t === 'kho') { $('ptab-kho').innerHTML = OppmSheet.vaultHtml(S.d); return; }
    if (t === 'danhgia') { window.OppmDanhGia.peer($('ptab-danhgia'), S.d, () => open(S.d.projectId, true)); return; }
    ({ phieu: renderSheet, nv: renderTasks, bienco: renderEvents, hop: renderMeetings, tuhoc: renderStudy, ky: renderHistory })[t]();
  }

  const nl = (b) => b.nguon_luc || {};
  function sheetInfo(content, period, status) {
    const d = S.d, b = d.scenario.brief || {};
    return { content, members: d.members, weeks: d.scenario.weeks, period, team: d.teamName || (d.members[0] ? d.members[0].name : ''),
      scenario: d.scenario.title, unit: nl(b).don_vi, unitLabel: nl(b).nhan, budget: nl(b).ngan_sach, status,
      taskStates: Object.fromEntries((d.tasks || []).map(t => [t.code, t])) };
  }

  function renderSheet() {
    clearInterval(S.timer);
    const d = S.d, sh = d.sheet, b = d.scenario.brief || {};
    const canEdit = d.assignment.open && sh.status === 'DRAFT';
    $('sheet-state').innerHTML = '<b>Kỳ ' + sh.period + '</b> · ' + esc(SHEET_ST[sh.status] || sh.status) +
      (sh.updatedAt ? ' · lưu gần nhất ' + esc(sh.updatedAt) + (sh.updatedBy ? ' bởi ' + esc(sh.updatedBy) : '') : ' · chưa lưu lần nào') +
      (canEdit ? (d.members.length > 1 ? '<br><span class="text-slate-600">Cả nhóm cùng sửa một phiếu. Phiếu tự lưu sau 30 giây; nếu bạn khác vừa lưu, hệ thống báo để bạn tải lại — không ghi đè lên nhau.</span>' : '') :
        (sh.status !== 'DRAFT' ? '<br><span class="text-slate-600">Đã nộp kỳ này. Chờ giảng viên mở kỳ tiếp theo.</span>' : '<br><span class="text-red-600">Dự án đang đóng.</span>'));
    S.ed = OppmSheet.editor($('sheet-ed'), { content: sh.content, members: d.members, weeks: d.scenario.weeks, period: sh.period, readonly: !canEdit,
      unit: nl(b).don_vi, unitLabel: nl(b).nhan, budget: nl(b).ngan_sach, onChange: () => { S.dirty = true; $('sheet-saved').textContent = 'Có thay đổi chưa lưu…'; } });
    S.dirty = false; $('sheet-saved').textContent = '';
    ['sheet-save', 'sheet-submit'].forEach(id => $(id).classList.toggle('hidden', !canEdit));
    $('sheet-preview').classList.add('hidden');
    if (canEdit) S.timer = setInterval(() => { if (S.dirty) saveSheet(true); }, 30000);
  }

  async function saveSheet(auto) {
    if (!S.ed) return false;
    try {
      const r = await call('post', 'oppmSaveSheet', { content: S.ed.get(), baseHash: S.d.sheet.hash });
      S.d.sheet.hash = r.hash; S.d.sheet.content = r.content; S.d.sheet.saved = true; S.d.sheet.updatedAt = r.updatedAt; S.dirty = false;
      $('sheet-saved').textContent = (auto ? 'Tự lưu' : 'Đã lưu') + ' lúc ' + new Date().toLocaleTimeString('vi-VN');
      return true;
    } catch (e) {
      if (/vừa được/.test(e.message)) {
        clearInterval(S.timer);
        $('sheet-saved').innerHTML = '<span class="text-red-700">' + esc(e.message) + '</span>';
        const rl = el('button', btn2 + ' ml-2', 'Tải lại phiếu'); rl.onclick = () => open(S.d.projectId, true); $('sheet-saved').appendChild(rl);
      } else if (!auto) sv().fail(e); else $('sheet-saved').textContent = 'Chưa tự lưu được: ' + e.message;
      return false;
    }
  }

  async function submitSheet() {
    if (S.dirty && !(await saveSheet(false))) return;
    if (!confirm('Nộp phiếu kỳ ' + S.d.sheet.period + '? Sau khi nộp, cả nhóm không sửa được phiếu kỳ này nữa.')) return;
    try {
      const r = await call('post', 'oppmSubmitSheet', { baseHash: S.d.sheet.hash });
      sv().msg('Đã nộp phiếu kỳ ' + r.period + '. Hệ thống đề xuất ' + fmt(r.sys.score) + ' điểm — xem chi tiết ở "Các kỳ đã nộp"; giảng viên sẽ duyệt.', 'ok');
      await open(S.d.projectId); ptab('ky');
    } catch (e) { sv().fail(e); }
  }

  function preview() {
    const p = $('sheet-preview');
    p.innerHTML = OppmSheet.printHtml(sheetInfo(S.ed ? S.ed.get() : S.d.sheet.content, S.d.sheet.period, SHEET_ST[S.d.sheet.status]));
    const pr = el('button', btn2 + ' mt-2', 'In / lưu PDF (A4 ngang)'); pr.onclick = () => OppmSheet.print(sheetInfo(S.ed ? S.ed.get() : S.d.sheet.content, S.d.sheet.period, SHEET_ST[S.d.sheet.status]));
    p.appendChild(pr); p.classList.remove('hidden'); p.scrollIntoView({ behavior: 'smooth' });
  }

  /* ---- Nhiệm vụ & minh chứng: sổ từng việc ---- */
  const { logLine, STATE_CLS } = OppmSheet;

  function taskForm(t, kind) {
    const d = S.d, meetOpt = '<option value="">— không —</option>' + d.meetings.slice().reverse().map(m => '<option value="' + esc(m.meetingId) + '">Cuộc họp số ' + m.no + ' (' + esc(m.heldAt.slice(0, 16)) + ')</option>').join('');
    const f = el('form', 'mt-2 space-y-2 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm');
    const T = { ASSIGN: 'Bổ sung thông tin giao việc', RECEIVE: 'Xác nhận đã nhận việc', WORK: 'Ghi "tôi đã làm gì"', SUBMIT: 'Nộp kết quả lần ' + (t.attempt + 1), REVIEW: 'Kiểm tra kết quả lần ' + t.attempt };
    let h = '<p class="font-semibold">' + T[kind] + '</p>';
    if (kind === 'ASSIGN' || kind === 'RECEIVE') h += '<label class="block">Biên bản họp liên quan <select name="meetingId" class="' + inp + '">' + meetOpt + '</select></label>';
    if (kind === 'ASSIGN') h += '<label class="block">Hạn hoàn thành <input type="datetime-local" name="dueAt" class="' + inp + '"></label>';
    const ph = { ASSIGN: 'Yêu cầu, tiêu chí đạt', RECEIVE: 'Nhận việc thế nào (qua biên bản số mấy, nhắn nhóm…), đồng ý hạn chưa', WORK: 'Hôm nay tôi đã làm gì, còn vướng gì',
      SUBMIT: 'Kết quả nộp gồm những gì, đáp ứng tiêu chí ra sao', REVIEW: 'Đạt gì, chưa đạt gì (cụ thể)' }[kind];
    h += '<textarea name="body" rows="3" class="' + inp + ' w-full" placeholder="' + esc(ph) + '"></textarea>';
    if (kind === 'WORK' || kind === 'SUBMIT') h += '<label class="block">Minh chứng — mỗi dòng một đường dẫn (Drive, Docs, ảnh…)' + (kind === 'SUBMIT' ? ' <b>(bắt buộc)</b>' : '') +
      '<textarea name="evidence" rows="2" class="' + inp + ' w-full" placeholder="https://drive.google.com/…"></textarea></label>';
    if (kind === 'SUBMIT') h += '<label>Tự đánh giá mức hoàn thành <input type="number" name="percent" min="0" max="100" value="100" class="' + inp + ' w-20">%</label>';
    if (kind === 'REVIEW') h += '<div class="flex flex-wrap gap-4"><label class="inline-flex items-center gap-1"><input type="radio" name="decision" value="APPROVED"> <b class="text-emerald-700">Duyệt</b></label>' +
      '<label class="inline-flex items-center gap-1"><input type="radio" name="decision" value="REVISE"> <b class="text-red-700">Trả lại — cần sửa</b></label>' +
      '<label>Mức đạt <input type="number" name="percent" min="0" max="100" class="' + inp + ' w-20">%</label></div>' +
      '<label class="block">Yêu cầu sửa (khi trả lại) <textarea name="fixRequest" rows="2" class="' + inp + ' w-full"></textarea></label>' +
      '<label class="block">Hạn sửa <input type="datetime-local" name="dueAt" class="' + inp + '"></label>';
    h += '<button class="' + btn + '">' + T[kind] + '</button>';
    f.innerHTML = h;
    f.onsubmit = async e => {
      e.preventDefault();
      const v = n => f[n] ? (f[n].value ?? '') : undefined;
      const dec = f.querySelector('input[name=decision]:checked');
      try {
        await call('post', 'oppmTaskAction', { taskCode: t.code, kind, body: v('body'), meetingId: v('meetingId'), dueAt: v('dueAt'), percent: v('percent'), fixRequest: v('fixRequest'),
          decision: dec ? dec.value : '', evidence: f.evidence ? f.evidence.value.split(/\s+/).filter(Boolean).map(url => ({ url })) : [] });
        sv().msg('Đã ghi vào sổ nhiệm vụ ' + t.code + '.', 'ok'); await open(S.d.projectId, true);
      } catch (err) { sv().fail(err); }
    };
    return f;
  }

  function renderTasks() {
    const box = $('ptab-nv'); box.innerHTML = '';
    const d = S.d, me = d.viewerId;
    box.appendChild(el('p', 'rounded-lg border border-blue-100 bg-blue-50 p-3 text-sm', 'Mỗi nhiệm vụ có <b>sổ minh chứng</b>: giao khi nào, ở cuộc họp số mấy, ai nhận, ai đã làm gì, nộp lần thứ mấy, ai kiểm tra, đạt bao nhiêu, cần sửa gì, duyệt chưa. ' +
      'Sổ chỉ ghi thêm, không sửa, không xoá; là căn cứ chấm kỹ năng làm việc nhóm. Việc chỉ được báo <b>Xong</b> trên phiếu khi đã được thành viên khác duyệt.'));
    if (!d.tasks.length) { box.appendChild(el('p', 'rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600', 'Lưu phiếu OPPM có nhiệm vụ trước.')); return; }
    const helpersOf = code => ((d.sheet.content.tasks || []).find(x => x.code === code) || {}).helpers || [];
    d.tasks.forEach(t => {
      const c = el('details', 'rounded-2xl border border-slate-200 bg-white p-4 text-sm shadow-sm');
      const mine = t.owner === me, helper = helpersOf(t.code).includes(me);
      c.open = mine && ['CHO_NHAN', 'DANG_LAM', 'CAN_SUA'].includes(t.state) || (t.state === 'CHO_DUYET' && t.pendingBy !== me && d.assignment.mode === 'GROUP');
      c.innerHTML = '<summary class="cursor-pointer"><span class="font-bold text-blue-800">' + esc(t.code) + '</span> ' + esc(t.title) + ' · A: <b>' + esc(t.ownerName || '—') + '</b> ' +
        '<span class="ml-1 rounded px-2 py-0.5 text-xs font-semibold ' + STATE_CLS[t.state] + '">' + esc(t.stateLabel) + (t.attempt ? ' · lần ' + t.attempt : '') + (t.approvedAttempt ? ' (duyệt ở lần ' + t.approvedAttempt + ')' : '') + '</span>' + OppmSheet.resultChip(t) +
        (mine ? ' <span class="text-xs text-blue-700">— việc của bạn</span>' : (helper ? ' <span class="text-xs text-slate-500">— bạn là B</span>' : '')) + '</summary>';
      const ul = el('ul', 'mt-3 space-y-2'); ul.innerHTML = t.logs.map(logLine).join('') || '<li class="text-slate-500">Chưa có dòng nào.</li>';
      c.appendChild(ul);
      if (d.assignment.open) {
        if (t.state === 'CHO_NHAN') { c.appendChild(taskForm(t, 'ASSIGN')); if (mine) c.appendChild(taskForm(t, 'RECEIVE')); }
        if (mine && ['DANG_LAM', 'CAN_SUA'].includes(t.state)) c.appendChild(taskForm(t, 'SUBMIT'));
        if ((mine || helper) && t.state !== 'CHO_NHAN') c.appendChild(taskForm(t, 'WORK'));
        if (t.state === 'CHO_DUYET' && t.pendingBy !== me && d.assignment.mode === 'GROUP') c.appendChild(taskForm(t, 'REVIEW'));
      }
      box.appendChild(c);
    });
  }

  function renderEvents() {
    const box = $('ptab-bienco'); box.innerHTML = '';
    if (!S.d.events.length) { box.appendChild(el('p', 'rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600', 'Chưa có biến cố. Biến cố xuất hiện khi giảng viên mở kỳ báo cáo.')); return; }
    S.d.events.forEach(ev => {
      const p = ev.payload || {};
      const c = el('div', 'space-y-2 rounded-2xl border p-4 shadow-sm ' + (ev.respondedAt ? 'border-slate-200 bg-white' : 'border-red-300 bg-red-50'));
      c.innerHTML = '<p class="text-xs text-slate-500">Kỳ ' + ev.period + ' · ' + esc(ev.releasedAt) + '</p><h3 class="font-bold">' + esc(p.title) + '</h3><p class="text-sm">' + esc(p.text) + '</p>' +
        (p.goi_y ? '<p class="text-sm text-slate-600"><b>Gợi ý:</b> ' + esc(p.goi_y) + '</p>' : '');
      if (ev.respondedAt) {
        c.appendChild(el('div', 'rounded-lg bg-slate-50 p-2 text-sm', '<b>Nhóm đã xử lý</b> (' + esc(ev.respondedBy) + ', ' + esc(ev.respondedAt) + '): ' + esc(ev.response.text) +
          (ev.response.actions && ev.response.actions.length ? '<br><span class="text-slate-600">' + ev.response.actions.map(a => esc(ACTIONS[a] || a)).join(' · ') + '</span>' : '')));
      } else if (S.d.assignment.open) {
        const f = el('form', 'space-y-2 text-sm');
        f.innerHTML = '<div class="flex flex-wrap gap-3">' + Object.entries(ACTIONS).map(([k, v]) => '<label class="inline-flex items-center gap-1"><input type="checkbox" value="' + k + '"> ' + esc(v) + '</label>').join('') + '</div>' +
          '<textarea rows="3" class="' + inp + ' w-full" placeholder="Nhóm xử lý thế nào? Đã cập nhật gì trên phiếu?"></textarea><button class="' + btn + '">Gửi cách xử lý</button>';
        f.onsubmit = async e => {
          e.preventDefault();
          try {
            await call('post', 'oppmRespondEvent', { eventId: ev.eventId, response: f.querySelector('textarea').value, actions: [...f.querySelectorAll('input:checked')].map(x => x.value) });
            sv().msg('Đã ghi cách xử lý biến cố. Nhớ cập nhật phiếu OPPM tương ứng.', 'ok'); await open(S.d.projectId, true);
          } catch (err) { sv().fail(err); }
        };
        c.appendChild(f);
      }
      box.appendChild(c);
    });
  }

  function renderMeetings() {
    const box = $('ptab-hop'); box.innerHTML = '';
    const d = S.d;
    const form = el('form', 'space-y-2 rounded-2xl border border-slate-200 bg-white p-4 text-sm shadow-sm');
    form.innerHTML = '<h3 class="font-bold" id="mt-title">Ghi biên bản họp mới</h3><input type="hidden" name="id">' +
      '<div class="flex flex-wrap gap-3"><label>Thời điểm họp <input type="datetime-local" name="at" class="' + inp + '" required></label>' +
      '<label>Hình thức <select name="mode" class="' + inp + '"><option value="OFFLINE">Trực tiếp</option><option value="ONLINE">Trực tuyến</option></select></label></div>' +
      [['muc_tieu', 'Mục tiêu buổi họp'], ['noi_dung', 'Nội dung, ý kiến chính'], ['quyet_dinh', 'Quyết định'], ['phan_cong', 'Phân công (việc — người — hạn)']]
        .map(([k, l]) => '<label class="block font-semibold">' + l + '<textarea name="' + k + '" rows="2" class="' + inp + ' mt-1 w-full font-normal"></textarea></label>').join('') +
      '<table class="min-w-full text-sm"><thead><tr class="bg-slate-100 text-left"><th class="px-2 py-1">Thành viên</th><th class="px-2 py-1">Điểm danh</th><th class="px-2 py-1">Số ý kiến</th></tr></thead><tbody>' +
      d.members.map(m => '<tr class="border-t border-slate-200"><td class="px-2 py-1">' + esc(m.name) + '</td><td class="px-2 py-1"><select data-l="' + esc(m.learnerId) + '" class="' + inp + '">' +
        Object.entries(ATT).map(([k, v]) => '<option value="' + k + '">' + v + '</option>').join('') + '</select></td><td class="px-2 py-1"><input type="number" min="0" max="50" value="0" data-c="' + esc(m.learnerId) + '" class="' + inp + ' w-20"></td></tr>').join('') +
      '</tbody></table><p class="text-xs text-slate-500">Người ghi biên bản sửa được trong 48 giờ; sửa xong các bạn phải xác nhận lại.</p><button class="' + btn + '">Lưu biên bản</button>';
    const now = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16);
    form.at.value = now;
    form.onsubmit = async e => {
      e.preventDefault();
      try {
        await call('post', 'oppmSaveMeeting', { meetingId: form.id.value, heldAt: form.at.value, mode: form.mode.value,
          minutes: { muc_tieu: form.muc_tieu.value, noi_dung: form.noi_dung.value, quyet_dinh: form.quyet_dinh.value, phan_cong: form.phan_cong.value },
          attendance: d.members.map(m => ({ learnerId: m.learnerId, status: form.querySelector('[data-l="' + m.learnerId + '"]').value, contributions: +form.querySelector('[data-c="' + m.learnerId + '"]').value || 0 })) });
        sv().msg('Đã lưu biên bản. Các bạn vào xác nhận biên bản đúng.', 'ok'); await open(d.projectId, true);
      } catch (err) { sv().fail(err); }
    };
    if (d.assignment.open) box.appendChild(form);
    d.meetings.forEach(m => {
      const c = el('div', 'space-y-1 rounded-2xl border border-slate-200 bg-white p-4 text-sm shadow-sm');
      const mi = m.minutes || {};
      c.innerHTML = '<p class="text-sm font-bold">Cuộc họp số ' + m.no + '</p><p class="text-xs text-slate-500">' + esc(m.heldAt) + ' · ' + (m.mode === 'ONLINE' ? 'trực tuyến' : 'trực tiếp') + ' · kỳ ' + m.period + ' · ghi: ' + esc(m.recordedByName) + '</p>' +
        (mi.muc_tieu ? '<p><b>Mục tiêu:</b> ' + esc(mi.muc_tieu) + '</p>' : '') + '<p><b>Nội dung:</b> ' + esc(mi.noi_dung) + '</p><p><b>Quyết định:</b> ' + esc(mi.quyet_dinh) + '</p>' +
        (mi.phan_cong ? '<p><b>Phân công:</b> ' + esc(mi.phan_cong) + '</p>' : '') +
        '<p class="text-slate-600">' + m.attendance.map(a => esc(a.name) + ': ' + esc(ATT[a.status]) + (a.contributions ? ' (' + a.contributions + ' ý)' : '') + (a.confirmedAt ? ' ✓' : '')).join(' · ') + '</p>';
      const mine = m.attendance.find(a => a.learnerId === S.d.viewerId);
      if (mine && !mine.confirmedAt) {
        const b = el('button', btn2, 'Xác nhận biên bản đúng');
        b.onclick = async () => { try { await call('post', 'oppmConfirmMeeting', { meetingId: m.meetingId }); await open(d.projectId, true); } catch (e) { sv().fail(e); } };
        c.appendChild(b);
      }
      if (mine && m.recordedBy === mine.learnerId && d.assignment.open) {
        const b = el('button', btn2 + ' ml-2', 'Sửa');
        b.onclick = () => {
          form.id.value = m.meetingId; form.at.value = m.heldAt.replace(' ', 'T').slice(0, 16); form.mode.value = m.mode;
          ['muc_tieu', 'noi_dung', 'quyet_dinh', 'phan_cong'].forEach(k => { form[k].value = mi[k] || ''; });
          m.attendance.forEach(a => { const s = form.querySelector('[data-l="' + a.learnerId + '"]'); if (s) s.value = a.status; const n = form.querySelector('[data-c="' + a.learnerId + '"]'); if (n) n.value = a.contributions; });
          form.querySelector('#mt-title').textContent = 'Sửa biên bản ' + m.heldAt; form.scrollIntoView({ behavior: 'smooth' });
        };
        c.appendChild(b);
      }
      box.appendChild(c);
    });
  }

  function renderStudy() {
    const box = $('ptab-tuhoc'); box.innerHTML = '';
    const d = S.d, W = d.scenario.weeks, wk = Math.max(1, Math.min(W, d.assignment.period || 1));
    const weekSel = name => '<select name="' + name + '" class="' + inp + '">' + Array.from({ length: W }, (_, i) => '<option value="' + (i + 1) + '"' + (i + 1 === wk ? ' selected' : '') + '>Tuần ' + (i + 1) + '</option>').join('') + '</select>';
    if (d.assignment.open) {
      const pf = el('form', 'space-y-2 rounded-2xl border border-slate-200 bg-white p-4 text-sm shadow-sm');
      pf.innerHTML = '<h3 class="font-bold">Kế hoạch tự học tuần</h3><div class="flex flex-wrap items-end gap-2">' + weekSel('w') +
        '<label>Số phút cam kết <input name="m" type="number" min="5" max="3000" value="120" class="' + inp + ' w-24"></label>' +
        '<label class="min-w-[16rem] flex-1">Mục tiêu học tuần này <input name="g" class="' + inp + ' w-full"></label><button class="' + btn + '">Lưu kế hoạch</button></div>';
      pf.onsubmit = async e => { e.preventDefault(); try { await call('post', 'oppmSaveStudy', { kind: 'PLAN', week: pf.w.value, minutes: pf.m.value, goal: pf.g.value }); sv().msg('Đã lưu kế hoạch tự học.', 'ok'); await open(d.projectId, true); } catch (err) { sv().fail(err); } };
      box.appendChild(pf);
      const lf = el('form', 'space-y-2 rounded-2xl border border-slate-200 bg-white p-4 text-sm shadow-sm');
      const sel3 = k => '<label class="inline-flex items-center gap-1">' + k.toUpperCase().replace('A1', 'A uy tín').replace('A2', 'A chính xác') + ' <select name="cr_' + k + '" class="' + inp + '"><option value="">—</option><option>1</option><option>2</option><option>3</option></select></label>';
      lf.innerHTML = '<h3 class="font-bold">Ghi một lần tự học</h3><div class="flex flex-wrap items-end gap-2">' + weekSel('w') +
        '<label>Số phút <input name="m" type="number" min="5" max="3000" value="45" class="' + inp + ' w-24"></label>' +
        '<label>Dùng cho việc <select name="t" class="' + inp + '"><option value="">—</option>' + (d.sheet.content.tasks || []).map(t => '<option value="' + esc(t.code) + '">' + esc(t.code + ' ' + t.title) + '</option>').join('') + '</select></label></div>' +
        '<label class="block">Tài liệu đã đọc <input name="st" class="' + inp + ' w-full"></label><label class="block">Đường dẫn <input name="su" type="url" class="' + inp + ' w-full" placeholder="https://"></label>' +
        '<div class="flex flex-wrap gap-3"><span class="font-semibold">Chấm nguồn C.R.A.A.P (1–3):</span>' + ['c', 'r', 'a1', 'a2', 'p'].map(sel3).join('') + '</div>' +
        '<label class="block">Điều học được, áp dụng vào việc gì <textarea name="le" rows="3" class="' + inp + ' w-full"></textarea></label><button class="' + btn + '">Ghi tự học</button>';
      lf.onsubmit = async e => {
        e.preventDefault();
        const cr = {}; ['c', 'r', 'a1', 'a2', 'p'].forEach(k => { if (lf['cr_' + k].value) cr[k] = +lf['cr_' + k].value; });
        try { await call('post', 'oppmSaveStudy', { kind: 'LOG', week: lf.w.value, minutes: lf.m.value, sourceTitle: lf.st.value, sourceUrl: lf.su.value, craap: cr, learned: lf.le.value, taskCode: lf.t.value });
          sv().msg('Đã ghi tự học.', 'ok'); await open(d.projectId, true); } catch (err) { sv().fail(err); }
      };
      box.appendChild(lf);
    }
    const sum = d.studySummary;
    const t = el('div', 'overflow-x-auto rounded-2xl border border-slate-200 bg-white p-3');
    t.innerHTML = '<h3 class="mb-2 font-bold">Tự học của nhóm (phút: đã học / cam kết)</h3><table class="min-w-full text-sm"><thead><tr class="bg-slate-100 text-left"><th class="px-2 py-1">Thành viên</th>' +
      Array.from({ length: W }, (_, i) => '<th class="px-2 py-1">Tuần ' + (i + 1) + '</th>').join('') + '</tr></thead><tbody>' +
      d.members.map(m => '<tr class="border-t border-slate-200"><td class="px-2 py-1">' + esc(m.name) + '</td>' + Array.from({ length: W }, (_, i) => {
        const x = sum.find(s => s.learnerId === m.learnerId && s.week === i + 1);
        return '<td class="px-2 py-1">' + (x ? x.done + ' / ' + (x.plan || '—') : '') + '</td>';
      }).join('') + '</tr>').join('') + '</tbody></table>';
    box.appendChild(t);
    if (d.study.length) {
      const l = el('div', 'space-y-2');
      l.appendChild(el('h3', 'font-bold', 'Nhật ký tự học của tôi'));
      d.study.slice().reverse().forEach(s => l.appendChild(el('div', 'rounded-xl border border-slate-200 bg-white p-3 text-sm',
        '<p class="text-xs text-slate-500">Tuần ' + s.week + ' · ' + esc(s.at) + ' · ' + (s.kind === 'PLAN' ? 'kế hoạch' : 'tự học') + ' ' + s.minutes + ' phút</p>' +
        (s.kind === 'PLAN' ? '<p>' + esc(s.goal) + '</p>' : '<p><b>' + esc(s.sourceTitle) + '</b>' + (s.sourceUrl ? ' — <a class="text-blue-700 underline" target="_blank" rel="noopener" href="' + esc(s.sourceUrl) + '">liên kết</a>' : '') + '</p><p>' + esc(s.learned) + '</p>' +
          (s.craap ? '<p class="text-xs text-slate-500">C.R.A.A.P: ' + Object.entries(s.craap).map(([k, v]) => k.toUpperCase() + '=' + v).join(' ') + '</p>' : '')))));
      box.appendChild(l);
    }
  }

  function renderHistory() {
    const box = $('ptab-ky'); box.innerHTML = '';
    const list = S.d.sheets.filter(s => s.status !== 'DRAFT');
    if (!list.length) { box.appendChild(el('p', 'rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600', 'Chưa nộp kỳ nào.')); return; }
    list.slice().reverse().forEach(s => {
      const c = el('div', 'space-y-2 rounded-2xl border border-slate-200 bg-white p-4 text-sm shadow-sm');
      c.innerHTML = '<div class="flex flex-wrap items-center gap-2"><b>Kỳ ' + s.period + '</b><span class="text-slate-600">nộp ' + esc(s.submittedAt) + ' bởi ' + esc(s.submittedBy) + '</span>' +
        (s.finalScore != null ? '<span class="rounded bg-emerald-100 px-2 py-0.5 font-semibold text-emerald-800">Giảng viên duyệt: ' + fmt(s.finalScore) + '</span>'
          : '<span class="rounded bg-amber-100 px-2 py-0.5 font-semibold text-amber-800">Hệ thống đề xuất: ' + fmt(s.sysScore) + ' — chờ giảng viên duyệt</span>') + '</div>' +
        (s.finalNote ? '<p class="rounded bg-slate-50 p-2"><b>Nhận xét:</b> ' + esc(s.finalNote) + '</p>' : '') +
        (s.gvLevels ? '<p class="text-sm"><b>Mức giảng viên duyệt:</b> ' + Object.entries(s.gvLevels).sort().map(([k, v]) => esc(k) + ' = ' + v + '/4').join(' · ') + '</p>' : '');
      if (s.sys && s.sys.nl) {
        const g = el('div', 'grid gap-2 md:grid-cols-2');
        s.sys.nl.forEach(n => g.appendChild(el('div', 'rounded-lg border border-slate-200 p-2', '<p class="font-semibold">' + esc(n.code + ' ' + n.name) + ' <span class="text-xs text-slate-500">mức gợi ý ' + n.level + '/4</span></p>' +
          n.checks.map(k => '<p>' + (k.ok ? '<span class="text-emerald-700">✓</span> ' : '<span class="text-red-600">✗</span> ') + esc(k.msg) + (k.detail ? ' <span class="text-slate-500">(' + esc(k.detail) + ')</span>' : '') + '</p>').join(''))));
        c.appendChild(g);
        c.appendChild(el('p', 'text-xs text-slate-500', esc(s.sys.note || '')));
      }
      const v = el('button', btn2, 'Xem bản in kỳ ' + s.period);
      v.onclick = () => OppmSheet.print(sheetInfo(s.content, s.period, SHEET_ST[s.status]));
      c.appendChild(v); box.appendChild(c);
    });
  }

  async function back() { if (S.dirty) await saveSheet(true); clearInterval(S.timer); S.d = null; S.ed = null; sv().home('da'); }

  document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.ptab').forEach(b => { b.onclick = () => ptab(b.dataset.ptab); });
    $('prj-back').onclick = back;
    $('sheet-save').onclick = () => saveSheet(false);
    $('sheet-submit').onclick = submitSheet;
    $('sheet-print').onclick = preview;
    window.addEventListener('beforeunload', e => { if (S.dirty) { e.preventDefault(); e.returnValue = ''; } });
  });

  window.OppmDuAn = { list, open };
})();
