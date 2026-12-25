/* js/oppm/oppm-gv.js — Trang giảng viên oppm/gv.html: Cam kết bảo mật, lớp OPPM, mã lớp, giao bài KC1–KC4,
 * danh sách lớp (thỏa thuận, điểm kỹ năng), duyệt bài có căn cứ, nhật ký người học. API: docs/04 mục 46.
 * Dùng chung token giảng viên với các trang quản trị khác (sessionStorage dd_token). */
(() => {
  const api = new APIService(CONFIG.API_URL);
  const $ = id => document.getElementById(id);
  const { esc, el, md, fmt, KIND } = OppmForm;
  const S = { token: sessionStorage.getItem('dd_token') || '', role: sessionStorage.getItem('dd_role') || '', classes: [], cohortId: '', skills: {}, names: {}, tab: 'giao' };

  const msg = (t, kind) => {
    const m = $('msg');
    if (!t) { m.classList.add('hidden'); return; }
    m.className = 'mb-4 rounded-lg border p-3 text-sm ' + (kind === 'ok' ? 'border-emerald-300 bg-emerald-50 text-emerald-900' : 'border-red-300 bg-red-50 text-red-900');
    m.textContent = t; m.classList.remove('hidden');
  };
  const show = id => ['v-login', 'v-commit', 'v-main'].forEach(v => $(v).classList.toggle('hidden', v !== id));
  const T = extra => Object.assign({ token: S.token }, extra || {});
  const C = extra => T(Object.assign({ cohortId: S.cohortId }, extra || {}));
  const fail = e => { if (/hết hạn|đăng nhập lại/i.test(e.message)) logout(); msg(e.message); };
  const dtLocal = v => v ? String(v).replace(' ', 'T').slice(0, 16) : '';

  function logout() {
    ['dd_token', 'dd_name', 'dd_role'].forEach(k => sessionStorage.removeItem(k));
    S.token = ''; $('who').textContent = ''; $('btn-logout').classList.add('hidden'); show('v-login');
  }

  async function start() {
    if (!S.token) { show('v-login'); return; }
    try {
      const me = await api.get('oppmGvMe', T());
      S.role = me.role; $('who').textContent = me.name + (me.role === 'ADMIN' ? ' · quản trị' : '');
      $('btn-logout').classList.remove('hidden');
      $('btn-seed').classList.toggle('hidden', me.role !== 'ADMIN');
      if (!me.committed) {
        if (!me.commitment) { $('c-title').textContent = 'Cam kết bảo mật'; $('c-body').textContent = ''; $('f-commit').classList.add('hidden'); $('c-seed').classList.toggle('hidden', me.role !== 'ADMIN'); }
        else {
          $('c-title').textContent = me.commitment.title; $('c-ver').textContent = 'Phiên bản ' + me.commitment.version;
          $('c-body').innerHTML = md(me.commitment.body); $('c-name').placeholder = me.name; S.commitId = me.commitment.agreementId;
          $('f-commit').classList.remove('hidden'); $('c-seed').classList.add('hidden');
        }
        show('v-commit'); return;
      }
      await loadClasses();
      show('v-main');
    } catch (e) { fail(e); }
  }

  async function loadClasses(keepCohort) {
    const d = await api.get('oppmGvClasses', T());
    S.classes = d.classes;
    const sc = $('sel-class'); const prev = sc.value;
    sc.innerHTML = '';
    if (!d.classes.length) sc.appendChild(new Option('(chưa có lớp nào thầy/cô phụ trách)', ''));
    d.classes.forEach(c => sc.appendChild(new Option(c.courseCode + ' · ' + c.classCode + ' — ' + c.courseName + (c.semester ? ' (HK' + c.semester + ' ' + (c.year || '') + ')' : ''), c.classId)));
    if (prev && d.classes.some(c => c.classId === prev)) sc.value = prev;
    fillCohorts(keepCohort);
  }

  function fillCohorts(keep) {
    const cls = S.classes.find(c => c.classId === $('sel-class').value);
    const so = $('sel-cohort'); so.innerHTML = '';
    const list = cls ? cls.cohorts : [];
    if (!list.length) so.appendChild(new Option('(chưa có — tạo mới bên cạnh)', ''));
    list.forEach(c => so.appendChild(new Option(c.label, c.cohortId)));
    if (keep && list.some(c => c.cohortId === keep)) so.value = keep;
    S.cohortId = so.value;
    $('cohort-panel').classList.toggle('hidden', !S.cohortId);
    if (S.cohortId) setTab(S.tab);
  }

  async function setTab(t) {
    S.tab = t; msg('');
    document.querySelectorAll('.tab').forEach(b => {
      const on = b.dataset.tab === t;
      b.className = 'tab rounded-lg border px-3 py-1.5 font-semibold ' + (on ? 'border-blue-700 bg-blue-700 text-white' : 'border-slate-300 bg-white hover:border-blue-600');
    });
    ['giao', 'ds', 'duyet', 'da', 'kq', 'kd', 'tl'].forEach(x => $('tab-' + x).classList.toggle('hidden', x !== t));
    try {
      if (t === 'tl') $('tab-tl').innerHTML = OppmSheet.filesHtml('gv');
      if (t === 'giao') await loadGiao();
      if (t === 'ds') await loadRoster();
      if (t === 'duyet') await loadSubs();
      if (t === 'da') await window.OppmGvDuAn.load();
      if (t === 'kq') await window.OppmGvCham.load();
      if (t === 'kd') await window.OppmGvKiemDinh.load();
    } catch (e) { fail(e); }
  }

  function showCode(code, exp) {
    $('code-show').textContent = code || '—';
    $('code-exp').textContent = code ? 'Hiệu lực đến ' + exp : 'Chưa có mã — người học chưa vào được.';
  }

  async function loadGiao() {
    const cls = S.classes.find(c => c.classId === $('sel-class').value);
    const co = cls && cls.cohorts.find(c => c.cohortId === S.cohortId);
    showCode(co && co.joinCode, co && co.joinCodeExpiresAt);
    const d = await api.get('oppmGvBank', C());
    S.skills = d.skills;
    const t = el('table', 'min-w-full text-sm');
    t.innerHTML = '<thead><tr class="bg-slate-100 text-left"><th class="px-2 py-1">Giao</th><th class="px-2 py-1">Bài</th><th class="px-2 py-1">Loại</th>' +
      '<th class="px-2 py-1">Mở lúc</th><th class="px-2 py-1">Hạn</th><th class="px-2 py-1">Số lượt (0 = không giới hạn)</th><th class="px-2 py-1">Lấy điểm</th><th class="px-2 py-1">Trạng thái</th></tr></thead>';
    const tb = el('tbody');
    d.exercises.forEach(x => {
      S.names[x.exerciseId] = x.code + ' ' + x.title;
      const tr = el('tr', 'border-t border-slate-200'); tr.dataset.id = x.exerciseId;
      tr.innerHTML = '<td class="px-2 py-1"><input type="checkbox" data-k="assigned" ' + (x.assigned ? 'checked' : '') + '></td>' +
        '<td class="px-2 py-1"><span class="font-semibold">' + esc(x.code) + '</span> ' + esc(x.title) + '</td>' +
        '<td class="px-2 py-1">' + esc(KIND[x.kind]) + '</td>' +
        '<td class="px-2 py-1"><input type="datetime-local" data-k="openAt" value="' + esc(dtLocal(x.openAt)) + '" class="rounded border border-slate-300 px-1"></td>' +
        '<td class="px-2 py-1"><input type="datetime-local" data-k="closeAt" value="' + esc(dtLocal(x.closeAt)) + '" class="rounded border border-slate-300 px-1"></td>' +
        '<td class="px-2 py-1"><input type="number" min="0" max="20" data-k="maxAttempts" value="' + x.maxAttempts + '" class="w-16 rounded border border-slate-300 px-1"></td>' +
        '<td class="px-2 py-1"><select data-k="scorePolicy" class="rounded border border-slate-300 px-1"><option value="BEST">Cao nhất</option><option value="LAST"' + (x.scorePolicy === 'LAST' ? ' selected' : '') + '>Lần cuối</option></select></td>' +
        '<td class="px-2 py-1"><select data-k="status" class="rounded border border-slate-300 px-1"><option value="OPEN">Mở</option><option value="CLOSED"' + (x.status === 'CLOSED' ? ' selected' : '') + '>Đóng</option></select></td>';
      tb.appendChild(tr);
    });
    t.appendChild(tb); $('bank').innerHTML = ''; $('bank').appendChild(t);
  }

  async function saveAssign() {
    const items = [...$('bank').querySelectorAll('tbody tr')].map(tr => {
      const g = k => tr.querySelector('[data-k="' + k + '"]');
      return { exerciseId: tr.dataset.id, assigned: g('assigned').checked, openAt: g('openAt').value, closeAt: g('closeAt').value,
               maxAttempts: Number(g('maxAttempts').value || 0), scorePolicy: g('scorePolicy').value, status: g('status').value };
    });
    try { const r = await api.post('oppmGvAssign', C({ items })); msg('Đã lưu ' + r.updated + ' bài.', 'ok'); } catch (e) { fail(e); }
  }

  async function loadRoster() {
    const d = await api.get('oppmGvRoster', C());
    const sk = Object.keys(d.skills);
    const t = el('table', 'min-w-full bg-white text-sm');
    t.innerHTML = '<thead><tr class="bg-slate-100 text-left"><th class="px-2 py-1">MSSV</th><th class="px-2 py-1">Họ tên</th><th class="px-2 py-1">Đã vào</th>' +
      '<th class="px-2 py-1">Thỏa thuận</th><th class="px-2 py-1">Nghiên cứu</th>' + sk.map(k => '<th class="px-2 py-1" title="' + esc(d.skills[k]) + '">' + k + '</th>').join('') +
      '<th class="px-2 py-1">C</th><th class="px-2 py-1">Chờ duyệt</th><th class="px-2 py-1">Hoạt động</th><th class="px-2 py-1">Lần cuối</th><th></th></tr></thead>';
    const tb = el('tbody');
    const yes = b => b ? '<span class="text-emerald-700">✓</span>' : '<span class="text-slate-400">—</span>';
    d.roster.forEach(r => {
      const tr = el('tr', 'border-t border-slate-200');
      const bs = r.basic || { skills: {}, c: null };
      tr.innerHTML = '<td class="px-2 py-1 font-mono">' + esc(r.mssv) + '</td><td class="px-2 py-1">' + esc(r.name) + '</td><td class="px-2 py-1">' + yes(r.joined) +
        '</td><td class="px-2 py-1">' + yes(r.accepted) + '</td><td class="px-2 py-1">' + yes(r.researchOptIn) + '</td>' +
        sk.map(k => '<td class="px-2 py-1">' + fmt(bs.skills[k]) + '</td>').join('') + '<td class="px-2 py-1 font-semibold">' + fmt(bs.c) + '</td>' +
        '<td class="px-2 py-1">' + (r.pending || '') + '</td><td class="px-2 py-1">' + r.activities + '</td><td class="whitespace-nowrap px-2 py-1 text-slate-600">' + esc(r.lastActivity || '') + '</td>';
      const td = el('td', 'px-2 py-1');
      if (r.joined) { const b = el('button', 'rounded border border-slate-300 px-2 text-xs hover:border-blue-600', 'Nhật ký'); b.onclick = () => showAct(r.mssv); td.appendChild(b); }
      tr.appendChild(td); tb.appendChild(tr);
    });
    t.appendChild(tb); $('roster').innerHTML = ''; $('roster').appendChild(t);
    $('act-box').classList.add('hidden');
  }

  async function showAct(mssv) {
    try {
      const d = await api.get('oppmGvActivity', C({ mssv }));
      $('act-title').textContent = 'Nhật ký — ' + d.name + ' (' + mssv + ')';
      $('act').innerHTML = ''; $('act').appendChild(OppmForm.activity(d.activity, S.names));
      $('act-box').classList.remove('hidden'); $('act-box').scrollIntoView({ behavior: 'smooth' });
    } catch (e) { fail(e); }
  }

  async function loadSubs() {
    const d = await api.get('oppmGvSubmissions', C({ status: $('sub-filter').value }));
    if ($('sub-filter').value === 'PENDING') $('n-pending').textContent = d.submissions.length ? '(' + d.submissions.length + ')' : '';
    const t = el('table', 'min-w-full bg-white text-sm');
    t.innerHTML = '<thead><tr class="bg-slate-100 text-left"><th class="px-2 py-1">Nộp lúc</th><th class="px-2 py-1">MSSV</th><th class="px-2 py-1">Họ tên</th><th class="px-2 py-1">Bài</th>' +
      '<th class="px-2 py-1">Lần</th><th class="px-2 py-1">Hệ thống đề xuất</th><th class="px-2 py-1">Điểm chính thức</th><th></th></tr></thead>';
    const tb = el('tbody');
    d.submissions.forEach(s => {
      const tr = el('tr', 'border-t border-slate-200');
      tr.innerHTML = '<td class="whitespace-nowrap px-2 py-1 text-slate-600">' + esc(s.submittedAt) + '</td><td class="px-2 py-1 font-mono">' + esc(s.mssv) + '</td><td class="px-2 py-1">' + esc(s.name) +
        '</td><td class="px-2 py-1">' + esc(s.code + ' ' + s.title) + '</td><td class="px-2 py-1">' + s.attemptNo + '</td><td class="px-2 py-1">' + fmt(s.sysScore) + '</td><td class="px-2 py-1 font-semibold">' + fmt(s.finalScore) + '</td>';
      const td = el('td', 'px-2 py-1'); const b = el('button', 'rounded border border-blue-600 px-2 text-xs font-semibold text-blue-700 hover:bg-blue-50', s.status === 'FINAL' ? 'Xem / sửa' : 'Chấm');
      b.onclick = () => openSub(s.submissionId); td.appendChild(b); tr.appendChild(td); tb.appendChild(tr);
    });
    if (!d.submissions.length) tb.innerHTML = '<tr><td class="px-2 py-3 text-slate-500" colspan="8">Không có bài nào.</td></tr>';
    t.appendChild(tb); $('subs').innerHTML = ''; $('subs').appendChild(t); $('sub-detail').classList.add('hidden');
  }

  async function openSub(id) {
    try {
      const d = await api.get('oppmGvSubmission', T({ submissionId: id }));
      const box = $('sub-detail'); box.innerHTML = '';
      const ex = d.exercise, sub = d.submission;
      box.appendChild(el('h3', 'text-lg font-bold', esc(ex.code + ' ' + ex.title)));
      box.appendChild(el('p', 'text-sm text-slate-600', esc(d.learner.name + ' · ' + d.learner.mssv + ' · lần ' + sub.attemptNo + ' · nộp ' + sub.submittedAt)));
      const ev = el('div', 'rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm');
      ev.innerHTML = '<b>Căn cứ quá trình làm bài:</b> ' + (d.evidence.map(e => esc(({ viewed: 'mở', edited: 'lưu nháp', submitted: 'nộp', read: 'đọc' })[e.Verb] || e.Verb) + ' ' + e.n +
        ' lần (' + esc(e.first_at) + ' → ' + esc(e.last_at) + ', ' + e.days + ' ngày)').join('; ') || '—') + '.';
      box.appendChild(ev);
      box.appendChild(OppmForm.result(sub));
      const form = el('div', 'space-y-3'); box.appendChild(form);
      const key = ex.kind === 'QUIZ' ? Object.fromEntries((ex.schema.questions || []).map(q => [q.id, { answer: q.answer, explain: q.explain }])) : null;
      OppmForm.render(form, ex, sub.answers, { readonly: true, key });
      if (ex.schema.rubric) box.appendChild(el('div', 'rounded-lg border border-blue-100 bg-blue-50 p-3 text-sm', '<b>Gợi ý chấm:</b><ul class="ml-5 list-disc">' + ex.schema.rubric.map(r => '<li>' + esc(r) + '</li>').join('') + '</ul>'));
      const g = el('form', 'flex flex-wrap items-end gap-2 border-t border-slate-200 pt-3 text-sm');
      g.innerHTML = '<div><label class="block font-semibold">Điểm chính thức (0–10)</label><input name="s" required class="mt-1 w-24 rounded-lg border border-slate-300 px-2 py-1.5" value="' + esc(sub.finalScore ?? sub.sysScore ?? '') + '"></div>' +
        '<div class="min-w-[18rem] flex-1"><label class="block font-semibold">Nhận xét gửi người học</label><textarea name="n" rows="2" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5">' + esc(sub.finalNote || '') + '</textarea></div>' +
        '<button class="rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white hover:bg-blue-800">Duyệt điểm</button>';
      g.onsubmit = async e => {
        e.preventDefault();
        try { await api.post('oppmGvGrade', T({ submissionId: id, finalScore: g.s.value, note: g.n.value })); msg('Đã duyệt điểm.', 'ok'); await loadSubs(); } catch (err) { fail(err); }
      };
      box.appendChild(g);
      box.classList.remove('hidden'); box.scrollIntoView({ behavior: 'smooth' });
    } catch (e) { fail(e); }
  }

  async function seed() {
    try { const r = await api.post('oppmSeed', T()); msg('Đã nạp: ' + r.agreementsAdded + ' văn bản mới, ' + r.exercisesAdded + ' bài mới, ' + r.exercisesUpdated + ' bài cập nhật.', 'ok'); await start(); }
    catch (e) { fail(e); }
  }

  $('f-login').onsubmit = async e => {
    e.preventDefault();
    try {
      const r = await api.post('login', { username: $('u').value.trim(), password: $('p').value });
      S.token = r.token; sessionStorage.setItem('dd_token', r.token); sessionStorage.setItem('dd_name', r.fullName); sessionStorage.setItem('dd_role', r.role);
      $('p').value = ''; await start();
    } catch (err) { msg(err.message); }
  };
  $('f-commit').onsubmit = async e => {
    e.preventDefault();
    try { await api.post('oppmGvAccept', T({ agreementId: S.commitId, signerName: $('c-name').value.trim() })); msg('Đã ký Cam kết bảo mật.', 'ok'); await start(); }
    catch (err) { fail(err); }
  };
  $('f-cohort').onsubmit = async e => {
    e.preventDefault();
    if (!$('sel-class').value) return msg('Chọn lớp học phần trước.');
    try { const r = await api.post('oppmGvSaveCohort', T({ classId: $('sel-class').value, label: $('new-label').value.trim() })); $('new-label').value = ''; await loadClasses(r.cohortId); msg('Đã tạo lớp OPPM. Tạo mã lớp và giao bài bên dưới.', 'ok'); }
    catch (err) { fail(err); }
  };
  const code = async op => {
    if (op === 'revoke' && !confirm('Thu hồi mã? Người học chưa vào sẽ không vào được nữa (người đã vào vẫn dùng bình thường đến hết phiên).')) return;
    try { const r = await api.post('oppmGvJoinCode', C({ op, days: Number($('code-days').value || 120) })); showCode(r.joinCode, r.joinCodeExpiresAt); await loadClasses(S.cohortId); }
    catch (e) { fail(e); }
  };
  $('btn-code').onclick = () => code('create');
  $('btn-revoke').onclick = () => code('revoke');
  $('btn-assign').onclick = saveAssign;
  $('sel-class').onchange = () => fillCohorts();
  $('sel-cohort').onchange = () => { S.cohortId = $('sel-cohort').value; $('cohort-panel').classList.toggle('hidden', !S.cohortId); if (S.cohortId) setTab(S.tab); };
  $('sub-filter').onchange = () => loadSubs().catch(fail);
  document.querySelectorAll('.tab').forEach(b => { b.onclick = () => setTab(b.dataset.tab); });
  $('btn-seed').onclick = seed; $('btn-seed0').onclick = seed;
  $('btn-logout').onclick = logout;

  window.OppmGV = { api, T, C, msg, fail, cohort: () => S.cohortId };
  start();
})();
