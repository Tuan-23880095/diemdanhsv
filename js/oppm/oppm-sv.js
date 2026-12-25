/* js/oppm/oppm-sv.js — Trang người học oppm/index.html: vào lớp (MSSV + mã lớp), Thỏa thuận tham gia,
 * bài tập kỹ năng cơ bản KC1–KC4 (tự lưu nháp, nộp, xem kết quả), nhật ký của tôi. API: docs/04 mục 46. */
(() => {
  const api = new APIService(CONFIG.API_URL);
  const $ = id => document.getElementById(id);
  const { esc, el, md, fmt, KIND } = OppmForm;
  const S = { token: sessionStorage.getItem('oppm_token') || '', cohortId: sessionStorage.getItem('oppm_cohort') || '', me: null, list: [], names: {} };
  let cur = null;   // bài đang mở: {ex, form, dirty, timer, openedAt}

  const msg = (t, kind) => {
    const m = $('msg');
    if (!t) { m.classList.add('hidden'); return; }
    m.className = 'mb-4 rounded-lg border p-3 text-sm ' + (kind === 'ok' ? 'border-emerald-300 bg-emerald-50 text-emerald-900' : 'border-red-300 bg-red-50 text-red-900');
    m.textContent = t; m.classList.remove('hidden');
    window.scrollTo({ top: 0, behavior: 'smooth' });
  };
  const show = id => ['v-login', 'v-agree', 'v-home', 'v-ex', 'v-prj'].forEach(v => $(v) && $(v).classList.toggle('hidden', v !== id));
  const ctx = extra => Object.assign({ token: S.token, cohortId: S.cohortId }, extra || {});
  const expired = e => /hết hạn|đăng nhập lại/i.test(e.message);
  const fail = e => { if (expired(e)) { logout(); msg(e.message); } else msg(e.message); };

  function logout() {
    sessionStorage.removeItem('oppm_token'); sessionStorage.removeItem('oppm_cohort');
    S.token = ''; S.cohortId = ''; $('who').textContent = ''; $('btn-logout').classList.add('hidden'); show('v-login');
  }

  async function start() {
    if (!S.token || !S.cohortId) { show('v-login'); return; }
    try {
      S.me = await api.get('oppmMe', ctx());
      $('who').textContent = S.me.learner.name + ' · ' + S.me.learner.mssv + ' · ' + S.me.cohort.label;
      $('btn-logout').classList.remove('hidden');
      if (!S.me.accepted) return showAgreement();
      await home(null, true);
    } catch (e) { fail(e); }
  }

  function showAgreement() {
    const a = S.me.agreement;
    if (!a) { msg('Chưa có Thỏa thuận tham gia hiệu lực. Báo giảng viên.'); return; }
    $('agree-title').textContent = a.title;
    $('agree-ver').textContent = 'Phiên bản ' + a.version + ' · hiệu lực từ ' + a.effectiveAt;
    $('agree-body').innerHTML = md(a.body);
    $('agree-name').placeholder = S.me.learner.name;
    show('v-agree');
    api.post('oppmLog', ctx({ verb: 'viewed', objectType: 'agreement', objectId: a.agreementId })).catch(() => {});
  }

  async function home(tab, keepMsg) {
    if (!keepMsg) msg('');
    const d = await api.get('oppmExercises', ctx());
    api.get('oppmSurvey', ctx()).then(q => {
      const bn = $('ks-banner');
      if (!bn) return;
      bn.classList.toggle('hidden', !(q.open && !q.mine));
      bn.innerHTML = 'Giảng viên đã mở <b>khảo sát cuối kỳ</b> về công cụ (khoảng 5 phút, không ảnh hưởng điểm). <button type="button" class="ml-1 font-semibold text-blue-800 underline">Làm khảo sát</button>';
      bn.querySelector('button').onclick = () => setTab('kq');
    }).catch(() => {});
    S.list = d.exercises; S.names = {};
    d.exercises.forEach(x => { S.names[x.exerciseId] = x.code + ' ' + x.title; });
    const b = $('basic'); b.innerHTML = '';
    const card = (label, v, strong) => el('div', 'rounded-xl border border-slate-200 bg-white p-3 text-center' + (strong ? ' ring-2 ring-blue-600' : ''),
      '<div class="text-xs text-slate-500">' + esc(label) + '</div><div class="text-xl font-bold">' + fmt(v) + '</div>');
    Object.entries(d.skills).forEach(([k, n]) => b.appendChild(card(k + ' · ' + n, d.basic.skills[k])));
    const cc = card('Kỹ năng cơ bản (C)', d.basic.c, true); cc.classList.add('col-span-2', 'sm:col-span-1'); b.appendChild(cc);
    const box = $('skills'); box.innerHTML = '';
    Object.entries(d.skills).forEach(([k, n]) => {
      const items = d.exercises.filter(x => x.skill === k);
      if (!items.length) return;
      const sec = el('div', 'rounded-2xl border border-slate-200 bg-white p-4 shadow-sm');
      sec.appendChild(el('h3', 'mb-2 font-bold', esc(k + ' — ' + n)));
      items.forEach(x => {
        const s = x.summary;
        let st = s.hasDraft ? 'Đang làm (có nháp)' : 'Chưa làm';
        if (s.score != null) st = 'Điểm: <b>' + fmt(s.score) + '</b>';
        else if (s.pending) st = '<span class="text-amber-700">Chờ giảng viên duyệt</span>';
        const row = el('div', 'border-t border-slate-100 py-3 text-sm');
        row.innerHTML = '<div class="flex flex-wrap items-center gap-2"><span class="rounded bg-slate-100 px-2 py-0.5 text-xs font-semibold">' + esc(x.code) + '</span>' +
          '<span class="rounded bg-blue-50 px-2 py-0.5 text-xs text-blue-800">' + esc(KIND[x.kind]) + '</span>' +
          '<span class="font-medium">' + esc(x.title) + '</span></div>';
        const line = el('div', 'mt-1.5 flex flex-wrap items-center justify-between gap-2');
        line.appendChild(el('span', 'text-slate-600', st + ' · ' + s.submitted + '/' + (s.maxAttempts || '∞') + ' lượt' + (x.closeAt ? ' · hạn ' + esc(x.closeAt.slice(0, 16)) : '') +
          (x.open ? '' : ' · <span class="text-red-600">đang đóng</span>')));
        row.appendChild(line);
        const btn = el('button', 'rounded-lg border border-blue-600 px-3 py-1 font-semibold text-blue-700 hover:bg-blue-50',
          s.submitted && !s.canStartNew && !s.hasDraft ? 'Xem' : (s.hasDraft ? 'Làm tiếp' : (s.submitted ? 'Xem / làm lại' : 'Làm bài')));
        btn.onclick = () => openEx(x.exerciseId);
        line.appendChild(btn); sec.appendChild(row);
      });
      box.appendChild(sec);
    });
    if (!d.exercises.length) box.appendChild(el('p', 'rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600', 'Giảng viên chưa giao bài tập nào.'));
    show('v-home'); setTab(tab || 'bt');
  }

  async function setTab(t) {
    document.querySelectorAll('.tab').forEach(b => {
      const on = b.dataset.tab === t;
      b.className = 'tab rounded-lg border px-3 py-1.5 font-semibold ' + (on ? 'border-blue-700 bg-blue-700 text-white' : 'border-slate-300 bg-white hover:border-blue-600');
    });
    ['bt', 'da', 'kq', 'nk', 'tt', 'tl'].forEach(x => $('tab-' + x) && $('tab-' + x).classList.toggle('hidden', x !== t));
    try {
      if (t === 'da' && window.OppmDuAn) await window.OppmDuAn.list();
      if (t === 'tl') $('tab-tl').innerHTML = OppmSheet.filesHtml('sv');
      if (t === 'kq' && window.OppmDanhGia) await window.OppmDanhGia.result($('tab-kq'));
      if (t === 'nk') {
        const d = await api.get('oppmMyActivity', ctx());
        $('nk').innerHTML = ''; $('nk').appendChild(OppmForm.activity(d.activity, S.names));
      } else if (t === 'tt') {
        S.me = await api.get('oppmMe', ctx());
        $('tt-body').innerHTML = '<h3 class="font-bold">' + esc(S.me.agreement.title) + '</h3><p class="text-xs text-slate-500">Phiên bản ' + esc(S.me.agreement.version) +
          ' · bạn chấp thuận lúc ' + esc(S.me.acceptedAt) + '</p>' + md(S.me.agreement.body);
        $('tt-research').checked = !!S.me.researchOptIn;
      }
    } catch (e) { fail(e); }
  }

  async function openEx(id) {
    try {
      const d = await api.get('oppmExercise', ctx({ exerciseId: id }));
      const ex = d.exercise, s = d.summary;
      const canWork = d.open && (d.draft || s.canStartNew);
      cur = { ex, dirty: false, timer: null, openedAt: Date.now(), canWork };
      $('ex-meta').textContent = ex.skill + ' · ' + ex.code + ' · ' + KIND[ex.kind];
      $('ex-title').textContent = ex.title;
      $('ex-state').innerHTML = (d.open ? '' : '<span class="text-red-600">Bài đang đóng.</span> ') +
        'Đã nộp ' + s.submitted + '/' + (s.maxAttempts || '∞') + ' lượt' + (d.closeAt ? ' · hạn ' + esc(d.closeAt) : '') +
        (s.score != null ? ' · điểm tính: <b>' + fmt(s.score) + '</b>' : '');
      const last = d.history[0];
      // Lượt mới điền sẵn bài đã nộp gần nhất để sửa tiếp.
      const answers = d.draft ? d.draft.answers : (last ? last.answers : {});
      cur.form = OppmForm.render($('ex-form'), ex, answers, {
        readonly: !canWork, key: !canWork ? d.key : null,
        onChange: () => { cur.dirty = true; $('ex-saved').textContent = 'Có thay đổi chưa lưu…'; }
      });
      $('ex-actions').classList.toggle('hidden', !canWork);
      $('ex-saved').textContent = d.draft ? 'Đang tiếp tục bản nháp lần ' + d.draft.attemptNo + '.' : '';
      const h = $('ex-history'); h.innerHTML = '';
      if (d.history.length) h.appendChild(el('h3', 'font-bold', 'Các lần đã nộp'));
      d.history.forEach(sub => h.appendChild(OppmForm.result(sub)));
      show('v-ex'); msg('');
      cur.timer = setInterval(() => { if (cur && cur.dirty) save(true); }, 20000);
    } catch (e) { fail(e); }
  }

  async function save(auto) {
    if (!cur || !cur.canWork) return;
    try {
      const r = await api.post('oppmSaveDraft', ctx({ exerciseId: cur.ex.exerciseId, answers: cur.form.getAnswers() }));
      cur.dirty = false;
      $('ex-saved').textContent = (auto ? 'Tự lưu' : 'Đã lưu') + ' nháp lần ' + r.attemptNo + ' lúc ' + new Date().toLocaleTimeString('vi-VN');
    } catch (e) { if (!auto) fail(e); else $('ex-saved').textContent = 'Chưa tự lưu được: ' + e.message; }
  }

  async function submit() {
    if (!cur) return;
    if (!confirm('Nộp bài? Mỗi lần nộp tính một lượt.')) return;
    const exId = cur.ex.exerciseId;
    $('ex-submit').disabled = true;
    try {
      const r = await api.post('oppmSubmit', ctx({ exerciseId: exId, answers: cur.form.getAnswers() }));
      const sub = r.submission;
      leaveEx();
      await openEx(exId);
      msg(sub.status === 'FINAL' ? 'Đã nộp. Điểm: ' + fmt(sub.finalScore) + '.' : 'Đã nộp. Hệ thống đề xuất ' + fmt(sub.sysScore) + ' điểm — chờ giảng viên duyệt.', 'ok');
    } catch (e) { fail(e); } finally { $('ex-submit').disabled = false; }
  }

  function leaveEx() {
    if (!cur) return;
    clearInterval(cur.timer);
    const sec = Math.round((Date.now() - cur.openedAt) / 1000);
    if (sec >= 5) api.post('oppmLog', ctx({ verb: 'read', objectType: 'exercise', objectId: cur.ex.exerciseId, durationSec: sec })).catch(() => {});
    cur = null;
  }

  $('f-login').onsubmit = async e => {
    e.preventDefault();
    try {
      const r = await api.post('oppmLogin', { mssv: $('mssv').value.trim(), code: $('code').value.trim().toUpperCase() });
      S.token = r.token; S.cohortId = r.cohortId;
      sessionStorage.setItem('oppm_token', r.token); sessionStorage.setItem('oppm_cohort', r.cohortId);
      await start();
    } catch (err) { msg(err.message); }
  };
  $('f-agree').onsubmit = async e => {
    e.preventDefault();
    try {
      await api.post('oppmAccept', ctx({ agreementId: S.me.agreement.agreementId, signerName: $('agree-name').value.trim(), researchOptIn: $('agree-research').checked }));
      msg('Cảm ơn bạn đã chấp thuận. Chúc bạn học tốt!', 'ok');
      await start();
    } catch (err) { fail(err); }
  };
  $('tt-research').onchange = async e => {
    try {
      const r = await api.post('oppmResearch', ctx({ optIn: e.target.checked }));
      msg(r.researchOptIn ? 'Đã ghi nhận đồng ý dùng dữ liệu ẩn danh cho nghiên cứu.' : 'Đã rút đồng ý. Dữ liệu của bạn sẽ không đưa vào nghiên cứu.', 'ok');
    } catch (err) { fail(err); e.target.checked = !e.target.checked; }
  };
  document.querySelectorAll('.tab').forEach(b => { b.onclick = () => setTab(b.dataset.tab); });
  $('ex-back').onclick = async () => { if (cur && cur.dirty) await save(true); leaveEx(); home().catch(fail); };
  $('ex-save').onclick = () => save(false);
  $('ex-submit').onclick = submit;
  $('btn-logout').onclick = logout;
  window.addEventListener('beforeunload', e => { if (cur && cur.dirty) { e.preventDefault(); e.returnValue = ''; } });

  // Cho js/oppm/oppm-du-an.js (dự án nhóm, giai đoạn 2) dùng chung phiên, thông báo, chuyển màn hình.
  window.OppmSV = { api, ctx, msg, fail, show, home: tab => home(tab), names: () => S.names };
  start();
})();
