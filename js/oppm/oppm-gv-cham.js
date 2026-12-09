/* js/oppm/oppm-gv-cham.js — Tab "Chấm & tổng hợp" của oppm/gv.html (OPPM giai đoạn 3, docs/04 mục 48):
 *   1. Bảng kỹ năng nhóm & thái độ (KN1–KN6, TD1–TD3): mức gợi ý = trung bình cắt các nguồn (tự đánh giá, bạn cùng nhóm,
 *      hệ thống đọc nhật ký); GV chốt mức, xem căn cứ, sửa hệ số đóng góp f khi cần.
 *   2. Tổng hợp: chọn dự án nhóm (G, f, K, T) và phiếu cá nhân cuối/đầu kỳ (I, Pre) → tính điểm cuối theo công thức,
 *      đẩy vào cột điểm của lớp gốc, xuất CSV ẩn danh cho nghiên cứu.
 * Mọi thao tác ghi nhật ký quản trị (Cam kết bảo mật). */
(() => {
  const $ = id => document.getElementById(id);
  const { esc } = OppmSheet;
  const el = (tag, cls, html) => { const e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; };
  const G = () => window.OppmGV;
  const fmt = v => v == null ? '—' : Number(v).toLocaleString('vi-VN', { maximumFractionDigits: 2 });
  const th = 'px-2 py-1 text-left', td = 'px-2 py-1 align-top';
  const btn = 'rounded-lg bg-blue-700 px-3 py-1.5 text-sm font-semibold text-white hover:bg-blue-800';
  const btn2 = 'rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm font-semibold hover:border-blue-600';
  const PART = { group: 'G nhóm', individual: 'I cá nhân', basic: 'C cơ bản', skill: 'K', attitude: 'T' };
  const S = { data: null, skills: null, asgId: '' };

  async function load() {
    S.data = await G().api.get('oppmGvResults', G().C());
    const groups = S.data.assignments.filter(a => a.mode === 'GROUP');
    const opt = (list, empty) => (empty ? '<option value="">' + empty + '</option>' : '') + list.map(a => '<option value="' + esc(a.assignmentId) + '">' + esc(a.title) + '</option>').join('');
    const src = S.data.source || {};
    $('kq-asg').innerHTML = opt(groups) || '<option value="">(chưa giao dự án nhóm)</option>';
    $('kq-group').innerHTML = $('kq-asg').innerHTML;
    $('kq-post').innerHTML = opt(S.data.assignments.filter(a => ['INDIVIDUAL_POST', 'INDIVIDUAL'].includes(a.mode)), '— không dùng (I = 0) —');
    $('kq-pre').innerHTML = opt(S.data.assignments.filter(a => a.mode === 'INDIVIDUAL_PRE'), '— không dùng —');
    if (S.asgId && groups.some(a => a.assignmentId === S.asgId)) $('kq-asg').value = S.asgId;
    if (src.group) $('kq-group').value = src.group;
    if (src.post) $('kq-post').value = src.post;
    if (src.pre) $('kq-pre').value = src.pre;
    $('kq-cols').innerHTML = S.data.columns.map(c => '<option value="' + esc(c.name) + '">').join('');
    renderResults();
    if ($('kq-asg').value) await loadSkills();
  }

  /* ---- 1. Kỹ năng nhóm & thái độ ---- */
  async function loadSkills() {
    S.asgId = $('kq-asg').value;
    if (!S.asgId) { $('kq-skills').innerHTML = ''; return; }
    S.skills = await G().api.get('oppmGvSkills', G().T({ assignmentId: S.asgId }));
    renderSkills();
  }

  function srcText(c) {
    const s = c.sources, bits = [];
    if (s.self != null) bits.push('tự ' + fmt(s.self));
    if (s.peers && s.peers.length) bits.push('bạn ' + s.peers.map(fmt).join(', '));
    if (s.sys != null) bits.push('hệ thống ' + fmt(s.sys));
    return bits.join(' · ') || 'chưa có nguồn';
  }

  function renderSkills() {
    const d = S.skills, box = $('kq-skills');
    const codes = Object.keys(d.kn).concat(Object.keys(d.td));
    box.innerHTML = '<p class="text-sm ' + (d.assignment.peerOpen ? 'text-emerald-700' : 'text-slate-600') + '">Đánh giá chéo: <b>' + (d.assignment.peerOpen ? 'đang mở' : 'đang đóng') + '</b> (mở/đóng ở tab Dự án nhóm). ' +
      'Ô trống = dùng mức gợi ý (số mờ). Rê chuột lên ô để xem nguồn; bấm tên để xem căn cứ và tự nhìn lại.</p>';
    const t = el('table', 'min-w-full text-sm');
    t.innerHTML = '<thead><tr class="bg-slate-100"><th class="' + th + '">Người học</th>' + codes.map(k => '<th class="' + th + '" title="' + esc((d.kn[k] || d.td[k])) + '">' + k + '</th>').join('') +
      '<th class="' + th + '">K</th><th class="' + th + '">T</th><th class="' + th + '" title="Hệ số đóng góp theo đánh giá chéo (WebPA), giới hạn ' + d.weights.peer_min + '–' + d.weights.peer_max + '">f</th><th class="' + th + '">f sửa tay</th><th class="' + th + '">Đánh giá chéo</th></tr></thead>';
    const tb = el('tbody');
    let team = null;
    d.rows.forEach(r => {
      if (r.team !== team) { team = r.team; tb.appendChild(el('tr', 'bg-blue-50', '<td colspan="' + (codes.length + 6) + '" class="px-2 py-1 font-semibold text-blue-900">' + esc(team || 'Cá nhân') + '</td>')); }
      const tr = el('tr', 'border-b');
      tr.innerHTML = '<td class="' + td + '"><button type="button" class="text-left font-semibold text-blue-800 underline" data-detail="' + esc(r.learnerId) + '">' + esc(r.name) + '</button>' +
        (r.role === 'LEADER' ? ' ★' : '') + '<br><span class="text-xs text-slate-500">' + esc(r.mssv) + '</span>' +
        (r.accepted ? '' : '<br><span class="text-xs font-semibold text-red-700" title="Không được tính điểm tổng hợp; thầy/cô tự cho điểm ở sổ điểm">chưa vào lớp OPPM</span>') + '</td>' +
        codes.map(k => {
          const c = r.criteria[k];
          if (!c) return '<td class="' + td + ' text-slate-300">—</td>';
          return '<td class="' + td + '" title="' + esc(srcText(c) + (c.evidence ? ' — ' + c.evidence : '')) + '"><select data-l="' + esc(r.learnerId) + '" data-k="' + k + '" class="rounded border ' + (c.gv ? 'border-blue-500 font-semibold' : 'border-slate-300 text-slate-400') + ' px-1 py-0.5">' +
            '<option value="">' + (c.suggested != null ? fmt(c.suggested) : '—') + '</option>' + [1, 2, 3, 4].map(v => '<option value="' + v + '"' + (c.gv === v ? ' selected' : '') + '>' + v + '</option>').join('') + '</select></td>';
        }).join('') +
        '<td class="' + td + ' font-mono">' + fmt(r.k) + '</td><td class="' + td + ' font-mono">' + fmt(r.t) + '</td>' +
        '<td class="' + td + ' font-mono" title="chưa giới hạn: ' + fmt(r.fRaw) + '; ' + r.fSubmitters + '/' + r.fMembers + ' người đã nộp">' + fmt(r.f) + '</td>' +
        '<td class="' + td + '"><input data-f="' + esc(r.learnerId) + '" type="number" min="0.5" max="1.5" step="0.01" class="w-20 rounded border border-slate-300 px-1 py-0.5" value="' + (r.fOverride != null ? r.fOverride : '') + '"></td>' +
        '<td class="' + td + '">' + (r.peerSubmitted ? '<span class="text-emerald-700">✓ đã nộp</span>' : '<span class="text-red-600">chưa</span>') + '</td>';
      tb.appendChild(tr);
    });
    t.appendChild(tb);
    const w = el('div', 'overflow-x-auto'); w.appendChild(t); box.appendChild(w);
    box.querySelectorAll('[data-detail]').forEach(b => { b.onclick = () => detail(b.dataset.detail); });
    box.appendChild(el('div', '', '<button type="button" id="kq-save-skills" class="' + btn + ' mt-2">Lưu mức đã chốt và f sửa tay</button>'));
    $('kq-save-skills').onclick = saveSkills;
    box.appendChild(el('div', 'hidden mt-3 space-y-2 rounded-xl border border-slate-200 p-3 text-sm', null)).id = 'kq-detail';
  }

  function detail(lid) {
    const d = S.skills, r = d.rows.find(x => x.learnerId === lid), box = $('kq-detail');
    box.classList.remove('hidden');
    let h = '<div class="flex items-center gap-2"><h4 class="font-bold">' + esc(r.name) + ' — căn cứ</h4><button type="button" class="' + btn2 + ' ml-auto" data-close>Đóng</button></div>' +
      '<table class="min-w-full"><thead><tr class="bg-slate-100"><th class="' + th + '">Tiêu chí</th><th class="' + th + '">Nguồn</th><th class="' + th + '">Gợi ý</th><th class="' + th + '">GV</th><th class="' + th + '">Căn cứ từ nhật ký</th></tr></thead><tbody>';
    Object.entries(r.criteria).forEach(([k, c]) => {
      h += '<tr class="border-b"><td class="' + td + '"><b>' + k + '</b> ' + esc(c.name) + '</td><td class="' + td + '">' + esc(srcText(c)) + '</td><td class="' + td + '">' + fmt(c.suggested) + '</td><td class="' + td + '">' + (c.gv || '—') +
        (c.note ? '<br><span class="text-xs text-slate-500">' + esc(c.note) + '</span>' : '') + '</td><td class="' + td + ' text-xs">' + esc(c.evidence || '') + '</td></tr>';
    });
    h += '</tbody></table>';
    if (r.reflection) h += '<p class="mt-2 font-semibold">Tự nhìn lại (tự xếp mức ' + (r.selfLevel || '—') + '/4)</p>' + Object.entries(d.questions).map(([k, q]) => '<p><b>' + esc(q) + ':</b> ' + esc(r.reflection[k] || '') + '</p>').join('');
    else h += '<p class="mt-2 text-red-600">Chưa nộp tự nhìn lại.</p>';
    box.innerHTML = h;
    box.querySelector('[data-close]').onclick = () => box.classList.add('hidden');
    box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  async function saveSkills() {
    const items = [...document.querySelectorAll('#kq-skills select[data-k]')].filter(s => s.value).map(s => ({ learnerId: s.dataset.l, code: s.dataset.k, level: Number(s.value) }));
    const factors = [...document.querySelectorAll('#kq-skills input[data-f]')].map(i => ({ learnerId: i.dataset.f, f: i.value === '' ? null : Number(i.value) }));
    try {
      const r = await G().api.post('oppmGvSaveSkills', G().T({ assignmentId: S.asgId, items, factors }));
      G().msg('Đã lưu ' + r.written + ' mức mới. Bấm "Tính điểm" để cập nhật điểm cuối.', 'ok');
      await loadSkills();
    } catch (e) { G().fail(e); }
  }

  /* ---- 2. Tổng hợp ---- */
  function renderResults() {
    const d = S.data, box = $('kq-results');
    if (!d.rows.length) { box.innerHTML = '<p class="text-sm text-slate-500">Chưa tính điểm.</p>'; $('kq-pub-box').classList.add('hidden'); return; }
    $('kq-pub-box').classList.remove('hidden');
    const pub = d.rows.find(r => r.publishedAt);
    const w = (d.source && d.source.weights) || d.weights;
    let h = '<p class="text-xs text-slate-500">Tính lúc ' + esc(d.rows[0].computedAt) + (pub ? ' · <span class="text-emerald-700">đã đẩy vào sổ điểm lúc ' + esc(pub.publishedAt) + '</span>' : ' · chưa đẩy vào sổ điểm') +
      ' · Điểm cuối = ' + w.group / 100 + '×min(10; G×f) + ' + w.individual / 100 + '×I + ' + w.basic / 100 + '×C + ' + w.skill / 100 + '×K + ' + w.attitude / 100 + '×T</p>' +
      '<table class="min-w-full text-sm"><thead><tr class="bg-slate-100"><th class="' + th + '">MSSV</th><th class="' + th + '">Họ tên</th><th class="' + th + '">G</th><th class="' + th + '">f</th><th class="' + th + '">I</th><th class="' + th + '">Pre</th>' +
      '<th class="' + th + '">C</th><th class="' + th + '">K</th><th class="' + th + '">T</th><th class="' + th + '">Điểm cuối</th><th class="' + th + '">Cần xem</th></tr></thead><tbody>';
    d.rows.forEach(r => {
      const det = r.detail || {}, warn = [];
      (det.missing || []).forEach(m => warn.push('thiếu ' + PART[m]));
      if ((det.G || {}).pending) warn.push(det.G.pending + ' kỳ chờ duyệt');
      if ((det.notFinal || []).length) warn.push((det.notFinal.length) + ' tiêu chí chưa chốt');
      const f = r.fOverride != null ? r.fOverride : r.f;
      h += '<tr class="border-b"><td class="' + td + '">' + esc(r.mssv) + '</td><td class="' + td + '">' + esc(r.name) + '</td><td class="' + td + '">' + fmt(r.G) + '</td>' +
        '<td class="' + td + '">' + fmt(f) + (r.fOverride != null ? ' <span class="text-xs text-amber-700" title="f tính được ' + fmt(r.f) + '">sửa</span>' : '') + '</td><td class="' + td + '">' + fmt(r.I) + '</td><td class="' + td + ' text-slate-500">' + fmt(r.pre) + '</td>' +
        '<td class="' + td + '">' + fmt(r.C) + '</td><td class="' + td + '">' + fmt(r.K) + '</td><td class="' + td + '">' + fmt(r.T) + '</td><td class="' + td + ' font-bold text-blue-800">' + fmt(r.final) + '</td>' +
        '<td class="' + td + ' text-xs text-amber-800">' + esc(warn.join('; ')) + '</td></tr>';
    });
    box.innerHTML = '<div class="overflow-x-auto">' + h + '</tbody></table></div>';
  }

  async function compute() {
    try {
      const r = await G().api.post('oppmGvComputeResults', G().C({ groupAsgId: $('kq-group').value, postAsgId: $('kq-post').value, preAsgId: $('kq-pre').value }));
      S.data.rows = r.rows; S.data.source = r.source; renderResults();
      G().msg('Đã tính điểm cho ' + r.computed + ' người học. Kiểm tra cột "Cần xem" trước khi đẩy vào sổ điểm.' +
        (r.notJoined.length ? ' Không tính ' + r.notJoined.length + ' người chưa vào lớp OPPM hoặc chưa chấp thuận Thỏa thuận (thầy/cô tự cho điểm ở sổ điểm): ' + r.notJoined.join('; ') + '.' : ''), r.notJoined.length ? '' : 'ok');
    } catch (e) { G().fail(e); }
  }

  async function publish() {
    const name = $('kq-col').value.trim(), weight = Number($('kq-weight').value || 0);
    if (!confirm('Ghi điểm cuối vào cột "' + name + '" (' + weight + '%) của lớp gốc? Người học sẽ thấy kết quả và lời khen/khuyên của bạn cùng nhóm.')) return;
    try {
      const r = await G().api.post('oppmGvPublish', G().C({ columnName: name, weight }));
      G().msg('Đã ghi ' + r.written + ' điểm vào cột "' + name + '"' + (r.created ? ' (cột mới)' : '') + '. Gắn CLO cho cột ở trang Nhập điểm & CLO nếu cần.', 'ok');
      await load();
    } catch (e) { G().fail(e); }
  }

  async function exportCsv() {
    try {
      const r = await G().api.get('oppmGvExport', G().C());
      const a = document.createElement('a');
      a.href = URL.createObjectURL(new Blob([r.csv], { type: 'text/csv;charset=utf-8' }));
      a.download = r.filename; document.body.appendChild(a); a.click(); a.remove();
      G().msg('Đã xuất ' + r.rows + ' dòng ẩn danh (bỏ ' + r.skippedNoConsent + ' người chưa đồng ý dùng dữ liệu cho nghiên cứu).', 'ok');
    } catch (e) { G().fail(e); }
  }

  document.addEventListener('DOMContentLoaded', () => {
    $('kq-asg').onchange = () => loadSkills().catch(G().fail);
    $('kq-compute').onclick = compute;
    $('kq-publish').onclick = publish;
    $('kq-export').onclick = exportCsv;
  });

  window.OppmGvCham = { load };
})();
