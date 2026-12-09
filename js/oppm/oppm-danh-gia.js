/* js/oppm/oppm-danh-gia.js — Người học, OPPM giai đoạn 3 (docs/04 mục 48):
 *   - peer(box, d, reload): đánh giá chéo KN1–KN5 (Kém/Khá/Tốt) cả nhóm kể cả mình, lời khen (Keep), lời khuyên (Change),
 *     tự nhìn lại cuối kỳ (4 câu) và tự xếp mức 1–4. Chỉ khi giảng viên mở.
 *   - result(box): kết quả sau khi giảng viên đẩy điểm — điểm cuối, thành phần, mức KC/KN/TD, lời khen/khuyên ẩn danh.
 * Dùng window.OppmSV (api, ctx, msg, fail) của oppm-sv.js. */
(() => {
  const esc = OppmSheet.esc;
  const el = (tag, cls, html) => { const e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; };
  const inp = 'rounded-lg border border-slate-300 px-2 py-1.5 text-sm focus:border-blue-600 focus:outline-none';
  const btn = 'rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800';
  const fmt = v => v == null ? '—' : Number(v).toLocaleString('vi-VN', { maximumFractionDigits: 2 });
  const sv = () => window.OppmSV;
  const LV4 = { 1: 'Mới bắt đầu', 2: 'Đang phát triển', 3: 'Đạt', 4: 'Thành thạo' };

  async function peer(box, d, reload) {
    box.innerHTML = '';
    let f;
    try { f = await sv().api.get('oppmPeerForm', sv().ctx({ projectId: d.projectId })); } catch (e) { sv().fail(e); return; }
    const done = Object.keys(f.mine).length > 0;
    box.appendChild(el('div', 'rounded-lg border border-blue-100 bg-blue-50 p-3 text-sm',
      'Chấm <b>mọi thành viên, kể cả bạn</b>, theo kỹ năng làm việc nhóm (Kém / Khá / Tốt). Mỗi người một <b>lời khen</b> (điều nên giữ) và một <b>lời khuyên</b> (điều nên đổi). ' +
      'Kết quả dùng để tính <b>hệ số đóng góp f</b> (0,8–1,1) nhân vào điểm phiếu nhóm, và là một nguồn của điểm kỹ năng K. Bạn cùng nhóm chỉ thấy lời khen/khuyên, <b>không thấy ai viết</b>, sau khi giảng viên công bố điểm.' +
      (f.open ? '' : '<br><b class="text-red-700">Giảng viên chưa mở (hoặc đã đóng) đánh giá chéo.</b>') + (done ? '<br><span class="text-emerald-700">Bạn đã nộp — sửa và nộp lại được khi còn mở.</span>' : '')));
    const form = el('form', 'space-y-3');
    f.members.forEach(m => {
      const mine = f.mine[m.learnerId] || {};
      const self = m.learnerId === f.viewerId;
      const c = el('div', 'rounded-2xl border border-slate-200 bg-white p-4 text-sm shadow-sm');
      let h = '<p class="font-bold">' + esc(m.name) + (m.role === 'LEADER' ? ' <span class="text-xs font-normal text-slate-500">(trưởng nhóm)</span>' : '') + (self ? ' <span class="text-xs font-normal text-blue-700">— tự đánh giá</span>' : '') + '</p>' +
        '<div class="mt-2 overflow-x-auto"><table class="min-w-full"><tbody>';
      Object.entries(f.criteria).forEach(([k, name]) => {
        if (k === 'KN5' && m.role !== 'LEADER') return;
        const cur = (mine.kn || {})[k];
        h += '<tr class="border-b"><td class="py-1 pr-3">' + esc(k + ' ' + name) + '</td>' + [1, 2, 3].map(v =>
          '<td class="px-2 py-1 whitespace-nowrap"><label class="inline-flex items-center gap-1"><input type="radio" name="' + esc(m.learnerId + '_' + k) + '" value="' + v + '"' + (cur === v ? ' checked' : '') + (f.open ? '' : ' disabled') + '> ' + f.levels[v] + '</label></td>').join('') + '</tr>';
      });
      h += '</tbody></table></div>' +
        '<label class="mt-2 block">Lời khen — điều ' + (self ? 'tôi' : 'bạn') + ' nên giữ <textarea data-k="keep" data-l="' + esc(m.learnerId) + '" rows="2" class="' + inp + ' w-full"' + (f.open ? '' : ' disabled') + '>' + esc(mine.keep || '') + '</textarea></label>' +
        '<label class="mt-2 block">Lời khuyên — điều ' + (self ? 'tôi' : 'bạn') + ' nên thay đổi <textarea data-k="change" data-l="' + esc(m.learnerId) + '" rows="2" class="' + inp + ' w-full"' + (f.open ? '' : ' disabled') + '>' + esc(mine.change || '') + '</textarea></label>';
      c.innerHTML = h; form.appendChild(c);
    });
    const rf = el('div', 'space-y-2 rounded-2xl border border-slate-200 bg-white p-4 text-sm shadow-sm');
    const ans = (f.reflection && f.reflection.answers) || {};
    rf.innerHTML = '<p class="font-bold">Tự nhìn lại cả dự án</p><p class="text-xs text-slate-500">Mỗi câu ít nhất 10 chữ, viết cụ thể việc gì, lúc nào.</p>' +
      Object.entries(f.questions).map(([k, q]) => '<label class="block">' + esc(q) + '<textarea data-r="' + k + '" rows="2" class="' + inp + ' w-full"' + (f.open ? '' : ' disabled') + '>' + esc(ans[k] || '') + '</textarea></label>').join('') +
      '<label>Tôi tự xếp mức cho cả quá trình <select data-r="selfLevel" class="' + inp + '"' + (f.open ? '' : ' disabled') + '><option value="">—</option>' +
      [1, 2, 3, 4].map(v => '<option value="' + v + '"' + (f.reflection && f.reflection.selfLevel === v ? ' selected' : '') + '>' + v + ' — ' + LV4[v] + '</option>').join('') + '</select></label>';
    form.appendChild(rf);
    if (f.open) {
      const b = el('button', btn, done ? 'Nộp lại đánh giá' : 'Nộp đánh giá chéo & tự nhìn lại'); form.appendChild(b);
      form.onsubmit = async e => {
        e.preventDefault();
        const reviews = f.members.map(m => {
          const kn = {};
          Object.keys(f.criteria).forEach(k => { const x = form.querySelector('input[name="' + CSS.escape(m.learnerId + '_' + k) + '"]:checked'); if (x) kn[k] = Number(x.value); });
          const t = k => form.querySelector('textarea[data-k="' + k + '"][data-l="' + CSS.escape(m.learnerId) + '"]').value;
          return { revieweeId: m.learnerId, kn, keep: t('keep'), change: t('change') };
        });
        const reflection = {};
        Object.keys(f.questions).forEach(k => { reflection[k] = form.querySelector('[data-r="' + k + '"]').value; });
        try {
          await sv().api.post('oppmPeerSubmit', sv().ctx({ projectId: d.projectId, reviews, reflection, selfLevel: Number(form.querySelector('[data-r="selfLevel"]').value || 0) }));
          sv().msg('Đã nộp đánh giá chéo và tự nhìn lại.', 'ok'); window.scrollTo(0, 0); peer(box, d, reload);
        } catch (err) { sv().fail(err); window.scrollTo(0, 0); }
      };
    }
    box.appendChild(form);
  }

  /* Khảo sát cuối kỳ: SUS 10 câu + mức hữu ích 6 phần + 3 câu mở. Hiện trên tab Kết quả khi giảng viên mở. */
  async function survey(box) {
    let q;
    try { q = await sv().api.get('oppmSurvey', sv().ctx()); } catch (e) { return; }
    if (!q.open && !q.mine) return;
    const mine = q.mine || { sus: {}, use: {}, open: {} };
    const c = el('details', 'rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm shadow-sm');
    c.open = q.open && !q.mine;
    const scale = (part, k, text) => '<tr class="border-b border-amber-100"><td class="py-1 pr-3">' + esc(text) + '</td>' + Object.keys(q.likert).map(v =>
      '<td class="px-1 py-1 text-center"><input type="radio" aria-label="' + esc(q.likert[v]) + '" name="' + part + '_' + k + '" value="' + v + '"' + (Number(mine[part][k]) === Number(v) ? ' checked' : '') + (q.open ? '' : ' disabled') + '></td>').join('') + '</tr>';
    const head = '<tr class="text-xs text-slate-600"><th></th>' + Object.values(q.likert).map(l => '<th class="px-1 font-normal">' + esc(l) + '</th>').join('') + '</tr>';
    c.innerHTML = '<summary class="cursor-pointer font-bold">Khảo sát cuối kỳ về công cụ ' + (q.mine ? '<span class="font-normal text-emerald-700">— đã nộp, cảm ơn bạn</span>' : '<span class="font-normal text-amber-800">— khoảng 5 phút</span>') + '</summary>' +
      '<p class="mt-2 text-slate-700">Ý kiến của bạn giúp cải tiến công cụ. Không ảnh hưởng điểm. Kết quả chỉ được xem ở dạng tổng hợp, không kèm tên.</p>' +
      '<form class="mt-2 space-y-3"><p class="font-semibold">A. Mức dễ dùng</p><div class="overflow-x-auto"><table class="min-w-full">' + head + Object.entries(q.sus).map(([k, t]) => scale('sus', k, t)).join('') + '</table></div>' +
      '<p class="font-semibold">B. Mức hữu ích</p><div class="overflow-x-auto"><table class="min-w-full">' + head + Object.entries(q.use).map(([k, t]) => scale('use', k, t)).join('') + '</table></div>' +
      '<p class="font-semibold">C. Ý kiến</p>' + Object.entries(q.open_q).map(([k, t]) => '<label class="block">' + esc(t) + '<textarea data-o="' + k + '" rows="2" class="' + inp + ' w-full"' + (q.open ? '' : ' disabled') + '>' + esc(mine.open[k] || '') + '</textarea></label>').join('') +
      (q.open ? '<button class="' + btn + '">' + (q.mine ? 'Nộp lại khảo sát' : 'Nộp khảo sát') + '</button>' : '') + '</form>';
    const f = c.querySelector('form');
    f.onsubmit = async e => {
      e.preventDefault();
      const pick = (part, items) => Object.fromEntries(Object.keys(items).map(k => { const x = f.querySelector('input[name="' + part + '_' + k + '"]:checked'); return [k, x ? Number(x.value) : 0]; }));
      const open = Object.fromEntries(Object.keys(q.open_q).map(k => [k, f.querySelector('[data-o="' + k + '"]').value]));
      try { await sv().api.post('oppmSurveySubmit', sv().ctx({ sus: pick('sus', q.sus), use: pick('use', q.use), open })); sv().msg('Đã nộp khảo sát. Cảm ơn bạn!', 'ok'); window.scrollTo(0, 0); result(box); }
      catch (err) { sv().fail(err); window.scrollTo(0, 0); }
    };
    box.appendChild(c);
  }

  async function result(box) {
    box.innerHTML = '';
    await survey(box);
    let r;
    try { r = await sv().api.get('oppmMyResult', sv().ctx()); } catch (e) { sv().fail(e); return; }
    if (!r.published) { box.appendChild(el('p', 'rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600', 'Giảng viên chưa công bố điểm tổng hợp. Điểm từng bài tập, từng kỳ phiếu xem ở tab Bài tập và Dự án nhóm.')); return; }
    const w = r.weights;
    const top = el('div', 'rounded-2xl border border-slate-200 bg-white p-4 shadow-sm');
    const row = (k, label, val, wt, note) => '<tr class="border-b"><td class="px-2 py-1 font-semibold">' + k + '</td><td class="px-2 py-1">' + label + '</td><td class="px-2 py-1 text-right font-mono">' + fmt(val) + '</td><td class="px-2 py-1 text-right">' + (wt != null ? wt + '%' : '') + '</td><td class="px-2 py-1 text-xs text-slate-500">' + (note || '') + '</td></tr>';
    const miss = r.missing || [];
    top.innerHTML = '<p class="text-sm text-slate-600">Công bố lúc ' + esc(r.publishedAt) + '</p><p class="text-3xl font-bold text-blue-800">' + fmt(r.final) + ' <span class="text-base font-normal text-slate-500">/ 10</span></p>' +
      '<p class="mt-1 text-xs text-slate-500">Điểm cuối = ' + esc(r.formula) + '</p>' +
      '<div class="mt-3 overflow-x-auto"><table class="min-w-full text-sm"><thead><tr class="bg-slate-100 text-left"><th class="px-2 py-1"></th><th class="px-2 py-1">Thành phần</th><th class="px-2 py-1 text-right">Điểm</th><th class="px-2 py-1 text-right">Tỉ trọng</th><th class="px-2 py-1"></th></tr></thead><tbody>' +
      row('G', 'Phiếu OPPM nhóm (trung bình các kỳ GV duyệt)', r.G, w.group, Object.entries(r.periods || {}).map(([p, v]) => 'kỳ ' + p + ': ' + fmt(v)).join(' · ') + (miss.includes('group') ? ' — chưa có kỳ nào được duyệt' : '')) +
      row('f', 'Hệ số đóng góp (đánh giá chéo)', r.f, null, 'G × f, tối đa 10') +
      row('I', 'Phiếu cá nhân cuối kỳ', r.I, w.individual, miss.includes('individual') ? 'chưa có — tính 0' : '') +
      row('C', 'Kỹ năng cơ bản KC1–KC4', r.C, w.basic, miss.includes('basic') ? 'chưa có — tính 0' : '') +
      row('K', 'Kỹ năng làm việc nhóm & tự học', r.K, w.skill, '') +
      row('T', 'Thái độ', r.T, w.attitude, '') +
      (r.pre != null ? row('', 'Phiếu cá nhân đầu kỳ (chỉ đo tiến bộ, không tính điểm)', r.pre, null, r.I != null ? 'tiến bộ ' + fmt(r.I - r.pre) : '') : '') + '</tbody></table></div>';
    box.appendChild(top);
    const lv = (obj, labels, isScore) => Object.entries(obj || {}).map(([k, x]) => {
      const v = x && typeof x === 'object' ? x.final : x;
      return '<div class="rounded-lg border border-slate-200 p-2"><p class="text-xs text-slate-500">' + esc(k) + '</p><p class="font-semibold">' + esc(labels[k] || '') + '</p><p>' +
        (v == null ? '—' : isScore ? fmt(v) + ' điểm' : 'mức ' + fmt(v) + (LV4[v] ? ' — ' + LV4[v] : '')) + '</p></div>';
    }).join('');
    const g = el('div', 'space-y-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm');
    g.innerHTML = '<h3 class="font-bold">Chi tiết theo kỹ năng</h3>' +
      '<p class="text-sm font-semibold">Kỹ năng cơ bản (điểm bài tập)</p><div class="grid grid-cols-2 gap-2 text-sm md:grid-cols-4">' + lv(r.kc, r.labels.kc, true) + '</div>' +
      '<p class="text-sm font-semibold">Làm việc nhóm & tự học</p><div class="grid grid-cols-2 gap-2 text-sm md:grid-cols-3">' + lv(r.kn, r.labels.kn) + '</div>' +
      '<p class="text-sm font-semibold">Thái độ</p><div class="grid grid-cols-2 gap-2 text-sm md:grid-cols-3">' + lv(r.td, r.labels.td) + '</div>';
    box.appendChild(g);
    const fb = el('div', 'space-y-2 rounded-2xl border border-slate-200 bg-white p-4 text-sm shadow-sm');
    fb.innerHTML = '<h3 class="font-bold">Bạn cùng nhóm nói gì về bạn</h3><p class="text-xs text-slate-500">Không ghi tên người viết, thứ tự đã xáo.</p>' +
      (r.feedback.length ? r.feedback.map(x => '<div class="rounded-lg bg-slate-50 p-2"><p><b class="text-emerald-700">Nên giữ:</b> ' + esc(x.keep) + '</p><p><b class="text-amber-700">Nên đổi:</b> ' + esc(x.change) + '</p></div>').join('') : '<p class="text-slate-500">Chưa có.</p>');
    box.appendChild(fb);
  }

  window.OppmDanhGia = { peer, result };
})();
