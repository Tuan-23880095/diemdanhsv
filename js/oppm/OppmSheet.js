/* js/oppm/OppmSheet.js — Phiếu OPPM: khung sửa (mục tiêu, nhiệm vụ, người A/B, lịch tuần, chi phí, trạng thái theo kỳ,
 * tóm tắt & dự báo) và bản in một trang A4 ngang. Dùng chung cho người học (oppm/index.html) và giảng viên (oppm/gv.html).
 * Khuôn dữ liệu: docs/04 mục 47. Giao diện phiếu do dự án tự thiết kế (không chép mẫu đồ hoạ của sách OPPM). */

const OppmSheet = (() => {
  const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const el = (tag, cls, html) => { const e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; };
  const inp = 'rounded-lg border border-slate-300 px-2 py-1 text-sm focus:border-blue-600 focus:outline-none disabled:bg-slate-50';
  const STATUS = {
    NOT_STARTED: { label: 'Chưa đến hạn', bg: '#e2e8f0', fg: '#334155' },
    ON_TRACK: { label: 'Đúng tiến độ', bg: '#86efac', fg: '#14532d' },
    AT_RISK: { label: 'Chậm nhẹ / thiếu', bg: '#fde047', fg: '#713f12' },
    LATE: { label: 'Trễ, cần xử lý', bg: '#f87171', fg: '#7f1d1d' },
    DONE: { label: 'Xong', bg: '#16a34a', fg: '#ffffff' }
  };
  const OBJ_TYPE = { DE_TAI: 'Đề tài', KY_NANG: 'Kỹ năng' };
  const short = name => { const p = String(name || '').trim().split(/\s+/); return p[p.length - 1] || '?'; };
  const fmtN = v => v == null || v === '' ? '' : Number(v).toLocaleString('vi-VN', { maximumFractionDigits: 2 });
  const words = s => { s = String(s || '').trim(); return s ? s.split(/\s+/).length : 0; };

  /**
   * Khung sửa phiếu. opts = {content, members:[{learnerId,name,mssv,role}], weeks, period, readonly, unitLabel, unit, onChange}.
   * Trả {get(), refresh()} — get() trả nội dung theo khuôn API.
   */
  function editor(root, opts) {
    const st = JSON.parse(JSON.stringify(opts.content || {}));
    st.project = st.project || { title: '' }; st.objectives = st.objectives || []; st.tasks = st.tasks || [];
    st.summary = st.summary || ''; st.forecast = st.forecast || '';
    const ro = !!opts.readonly, P = opts.period || 0, W = opts.weeks || 4, M = opts.members || [];
    let seq = 0;
    // Mã việc giữ nguyên khi xoá việc khác (nhật ký trạng thái các kỳ gắn theo mã); việc mới lấy số kế tiếp.
    const nextCode = () => 'T' + (st.tasks.reduce((m, t) => Math.max(m, parseInt(String(t.code || '').slice(1), 10) || 0), 0) + 1);
    st.tasks.forEach(t => { if (!/^T\d{1,2}$/.test(t.code || '')) t.code = nextCode(); });
    const newObjId = () => { let id; do { id = 'n' + (++seq); } while (st.objectives.some(o => o.id === id)); return id; };
    const changed = () => { opts.onChange && opts.onChange(); };

    function render() {
      root.innerHTML = '';
      // Tên dự án
      const top = el('div', 'grid gap-2 sm:grid-cols-[1fr_auto] items-end');
      const t = el('div'); t.appendChild(el('label', 'block text-sm font-semibold', 'Tên dự án'));
      const ti = el('input', inp + ' mt-1 w-full'); ti.value = st.project.title || ''; ti.disabled = ro; ti.oninput = () => { st.project.title = ti.value; changed(); };
      t.appendChild(ti); top.appendChild(t);
      top.appendChild(el('p', 'text-xs text-slate-500', P === 0 ? 'Kỳ 0 — lập phiếu' : 'Kỳ ' + P + ' — báo cáo sau tuần ' + P));
      root.appendChild(top);

      // Mục tiêu
      const ob = el('section', 'space-y-2');
      ob.appendChild(el('h4', 'font-bold', 'Mục tiêu <span class="text-xs font-normal text-slate-500">(2–5 mục tiêu, có con số đo được; tách mục tiêu đề tài và mục tiêu kỹ năng)</span>'));
      st.objectives.forEach((o, i) => {
        const row = el('div', 'flex flex-wrap items-start gap-2');
        row.appendChild(el('span', 'mt-1.5 w-8 shrink-0 text-sm font-bold text-blue-800', 'O' + (i + 1)));
        const tx = el('textarea', inp + ' min-w-[14rem] flex-1'); tx.rows = 2; tx.value = o.text || ''; tx.disabled = ro;
        tx.oninput = () => { o.text = tx.value; changed(); };
        const ty = el('select', inp); Object.entries(OBJ_TYPE).forEach(([k, v]) => ty.appendChild(new Option(v, k))); ty.value = o.type || 'DE_TAI'; ty.disabled = ro;
        ty.onchange = () => { o.type = ty.value; changed(); };
        row.appendChild(tx); row.appendChild(ty);
        if (!ro) {
          const x = el('button', 'rounded border border-slate-300 px-2 py-1 text-slate-500 hover:border-red-500 hover:text-red-600', '×'); x.type = 'button'; x.title = 'Xoá mục tiêu';
          x.onclick = () => { st.objectives.splice(i, 1); st.tasks.forEach(tk => { tk.objectives = (tk.objectives || []).filter(id => id !== o.id); }); changed(); render(); };
          row.appendChild(x);
        }
        ob.appendChild(row);
      });
      if (!ro && st.objectives.length < 8) {
        const add = el('button', 'rounded-lg border border-slate-300 bg-white px-3 py-1 text-sm hover:border-blue-600', '+ Thêm mục tiêu'); add.type = 'button';
        add.onclick = () => { st.objectives.push({ id: newObjId(), text: '', type: st.objectives.some(o => o.type === 'DE_TAI') ? 'KY_NANG' : 'DE_TAI' }); changed(); render(); };
        ob.appendChild(add);
      }
      root.appendChild(ob);

      // Nhiệm vụ
      const ts = el('section', 'space-y-2');
      ts.appendChild(el('h4', 'font-bold', 'Nhiệm vụ <span class="text-xs font-normal text-slate-500">(mỗi việc đúng 1 người chịu trách nhiệm A, 1–3 người thực hiện B; nối với mục tiêu nó phục vụ)</span>'));
      const wrap = el('div', 'overflow-x-auto rounded-lg border border-slate-200');
      const tb = el('table', 'min-w-full text-sm');
      const hd = ['Mã', 'Nhiệm vụ', 'Phục vụ mục tiêu', 'A — chịu trách nhiệm', 'B — thực hiện', 'Tuần', (opts.unitLabel || 'Dự kiến') + (opts.unit ? ' (' + opts.unit + ')' : '')];
      if (P >= 1) hd.push('Trạng thái kỳ ' + P, 'Thực tế', 'Ghi chú');
      if (!ro) hd.push('');
      tb.innerHTML = '<thead><tr class="bg-slate-100 text-left">' + hd.map(h => '<th class="px-2 py-1 font-semibold">' + esc(h) + '</th>').join('') + '</tr></thead>';
      const body = el('tbody');
      st.tasks.forEach((tk, i) => {
        const tr = el('tr', 'border-t border-slate-200 align-top');
        const td = () => { const c = el('td', 'px-2 py-1.5'); tr.appendChild(c); return c; };
        td().appendChild(el('span', 'font-bold text-blue-800', tk.code));
        const tt = el('textarea', inp + ' min-w-[12rem]'); tt.rows = 2; tt.value = tk.title || ''; tt.disabled = ro; tt.oninput = () => { tk.title = tt.value; changed(); }; td().appendChild(tt);
        const oc = td();
        st.objectives.forEach((o, oi) => {
          const lb = el('label', 'mr-2 inline-flex items-center gap-1 whitespace-nowrap');
          const cb = el('input'); cb.type = 'checkbox'; cb.checked = (tk.objectives || []).includes(o.id); cb.disabled = ro;
          cb.onchange = () => { tk.objectives = (tk.objectives || []).filter(x => x !== o.id); if (cb.checked) tk.objectives.push(o.id); changed(); };
          lb.appendChild(cb); lb.appendChild(document.createTextNode('O' + (oi + 1))); oc.appendChild(lb);
        });
        if (!st.objectives.length) oc.appendChild(el('span', 'text-xs text-slate-400', 'Thêm mục tiêu trước'));
        const a = el('select', inp); a.appendChild(new Option('—', '')); M.forEach(m => a.appendChild(new Option(m.name, m.learnerId))); a.value = tk.owner || ''; a.disabled = ro;
        a.onchange = () => { tk.owner = a.value; tk.helpers = (tk.helpers || []).filter(h => h !== a.value); changed(); render(); };
        td().appendChild(a);
        const bc = td();
        M.filter(m => m.learnerId !== tk.owner).forEach(m => {
          const lb = el('label', 'mr-2 inline-flex items-center gap-1 whitespace-nowrap');
          const cb = el('input'); cb.type = 'checkbox'; cb.checked = (tk.helpers || []).includes(m.learnerId); cb.disabled = ro;
          cb.onchange = () => { tk.helpers = (tk.helpers || []).filter(x => x !== m.learnerId); if (cb.checked) tk.helpers.push(m.learnerId); changed(); };
          lb.appendChild(cb); lb.appendChild(document.createTextNode(short(m.name))); bc.appendChild(lb);
        });
        const wk = td(); wk.className = 'px-2 py-1.5 whitespace-nowrap';
        const sel = v => { const s = el('select', inp); for (let w = 1; w <= W; w++) s.appendChild(new Option('T' + w, w)); s.value = v || 1; s.disabled = ro; return s; };
        const s1 = sel(tk.start), s2 = sel(tk.end);
        s1.onchange = () => { tk.start = +s1.value; if (tk.end < tk.start) { tk.end = tk.start; s2.value = tk.end; } changed(); };
        s2.onchange = () => { tk.end = +s2.value; changed(); };
        wk.appendChild(s1); wk.appendChild(document.createTextNode(' → ')); wk.appendChild(s2);
        const pc = el('input', inp + ' w-24'); pc.type = 'number'; pc.min = 0; pc.step = 'any'; pc.value = tk.planCost ?? ''; pc.disabled = ro;
        pc.oninput = () => { tk.planCost = pc.value === '' ? null : +pc.value; changed(); }; td().appendChild(pc);
        if (P >= 1) {
          const ss = el('select', inp); Object.entries(STATUS).forEach(([k, v]) => ss.appendChild(new Option(v.label, k))); ss.value = tk.status || 'NOT_STARTED'; ss.disabled = ro;
          const paint = () => { ss.style.background = STATUS[ss.value].bg; ss.style.color = STATUS[ss.value].fg; };
          ss.onchange = () => { tk.status = ss.value; paint(); changed(); }; paint(); td().appendChild(ss);
          const ac = el('input', inp + ' w-24'); ac.type = 'number'; ac.min = 0; ac.step = 'any'; ac.value = tk.actualCost ?? ''; ac.disabled = ro;
          ac.oninput = () => { tk.actualCost = ac.value === '' ? null : +ac.value; changed(); }; td().appendChild(ac);
          const nt = el('input', inp + ' min-w-[10rem]'); nt.value = tk.note || ''; nt.disabled = ro; nt.placeholder = 'Bắt buộc khi vàng/đỏ';
          nt.oninput = () => { tk.note = nt.value; changed(); }; td().appendChild(nt);
        }
        if (!ro) {
          const x = el('button', 'rounded border border-slate-300 px-2 py-1 text-slate-500 hover:border-red-500 hover:text-red-600', '×'); x.type = 'button'; x.title = 'Xoá nhiệm vụ';
          x.onclick = () => { st.tasks.splice(i, 1); changed(); render(); }; td().appendChild(x);
        }
        body.appendChild(tr);
      });
      if (!st.tasks.length) body.innerHTML = '<tr><td class="px-2 py-3 text-slate-500" colspan="' + hd.length + '">Chưa có nhiệm vụ.</td></tr>';
      tb.appendChild(body); wrap.appendChild(tb); ts.appendChild(wrap);
      if (!ro && st.tasks.length < 30) {
        const add = el('button', 'rounded-lg border border-slate-300 bg-white px-3 py-1 text-sm hover:border-blue-600', '+ Thêm nhiệm vụ'); add.type = 'button';
        add.onclick = () => { const last = st.tasks[st.tasks.length - 1]; st.tasks.push({ code: nextCode(), title: '', objectives: [], owner: '', helpers: [], start: last ? last.end : 1, end: last ? last.end : 1, planCost: null, status: 'NOT_STARTED' }); changed(); render(); };
        ts.appendChild(add);
      }
      const plan = st.tasks.reduce((s, t) => s + (+t.planCost || 0), 0), act = st.tasks.reduce((s, t) => s + (+t.actualCost || 0), 0);
      ts.appendChild(el('p', 'text-sm text-slate-700', 'Tổng dự kiến: <b>' + fmtN(plan) + '</b>' + (opts.budget ? ' / ' + fmtN(opts.budget) : '') + ' ' + esc(opts.unit || '') +
        (P >= 1 ? ' · Thực tế: <b>' + fmtN(act) + '</b> ' + esc(opts.unit || '') : '')));
      root.appendChild(ts);

      // Tóm tắt, dự báo
      const sf = el('section', 'grid gap-3 md:grid-cols-2');
      [['summary', P === 0 ? 'Tóm tắt kế hoạch' : 'Tóm tắt kỳ ' + P + ': đã làm được gì, vì sao chậm'], ['forecast', P === 0 ? 'Rủi ro dự kiến và cách xử lý' : 'Dự báo kỳ tới, rủi ro, việc cần hỗ trợ']].forEach(([k, label]) => {
        const box = el('div'); box.appendChild(el('label', 'block text-sm font-semibold', esc(label)));
        const ta = el('textarea', inp + ' mt-1 w-full'); ta.rows = 4; ta.value = st[k] || ''; ta.disabled = ro;
        const cnt = el('p', 'text-xs text-slate-500', words(ta.value) + ' chữ');
        ta.oninput = () => { st[k] = ta.value; cnt.textContent = words(ta.value) + ' chữ'; changed(); };
        box.appendChild(ta); box.appendChild(cnt); sf.appendChild(box);
      });
      root.appendChild(sf);
    }
    render();
    return {
      get: () => ({ project: { title: st.project.title || '' }, objectives: st.objectives.map(o => ({ id: o.id, text: o.text || '', type: o.type || 'DE_TAI' })),
        tasks: st.tasks.map(t => Object.assign({ code: t.code, title: t.title || '', objectives: t.objectives || [], owner: t.owner || '', helpers: t.helpers || [],
          start: +t.start || 1, end: +t.end || +t.start || 1, planCost: t.planCost ?? null }, P >= 1 ? { status: t.status || 'NOT_STARTED', actualCost: t.actualCost ?? null, note: t.note || '' } : {})),
        summary: st.summary || '', forecast: st.forecast || '' }),
      refresh: render
    };
  }

  /** HTML bản in một trang (A4 ngang). info = {content, members, weeks, period, team, scenario, unit, unitLabel, budget, status}. */
  function printHtml(info) {
    const c = info.content || {}, M = info.members || [], W = info.weeks || 4, P = info.period || 0;
    const objs = c.objectives || [], tasks = c.tasks || [];
    const leader = (M.find(m => m.role === 'LEADER') || M[0] || {}).name || '';
    const cell = 'border:1px solid #94a3b8;padding:2px 4px;';
    let h = '<div class="oppm-page" style="font-family:\'Times New Roman\',serif;font-size:10.5pt;color:#0f172a">';
    h += '<table style="width:100%;border-collapse:collapse;margin-bottom:4px"><tr>' +
      '<td style="' + cell + 'width:46%"><div style="font-size:8pt;color:#475569">DỰ ÁN</div><b style="font-size:13pt">' + esc(c.project && c.project.title || info.scenario || '') + '</b></td>' +
      '<td style="' + cell + '"><div style="font-size:8pt;color:#475569">NHÓM · TRƯỞNG NHÓM</div>' + esc(info.team || '') + ' · ' + esc(leader) + '</td>' +
      '<td style="' + cell + '"><div style="font-size:8pt;color:#475569">KỲ BÁO CÁO</div>' + (P === 0 ? 'Kỳ 0 — kế hoạch' : 'Kỳ ' + P + ' / ' + W) + (info.status ? ' · ' + esc(info.status) : '') + '</td>' +
      '<td style="' + cell + '"><div style="font-size:8pt;color:#475569">NGÀY IN</div>' + new Date().toLocaleDateString('vi-VN') + '</td></tr></table>';
    // Bảng chính
    h += '<table style="width:100%;border-collapse:collapse"><thead><tr style="background:#f1f5f9">';
    objs.forEach((o, i) => { h += '<th style="' + cell + 'width:22px;font-size:8pt" title="' + esc(o.text) + '">O' + (i + 1) + '</th>'; });
    h += '<th style="' + cell + 'width:26px">Mã</th><th style="' + cell + 'text-align:left">Nhiệm vụ</th>';
    for (let w = 1; w <= W; w++) h += '<th style="' + cell + 'width:34px;font-size:8.5pt;' + (w === P ? 'border-right:3px solid #dc2626;' : '') + '">T' + w + '</th>';
    M.forEach(m => { h += '<th style="' + cell + 'width:34px;font-size:8pt" title="' + esc(m.name) + '">' + esc(short(m.name)) + '</th>'; });
    if (info.taskStates) h += '<th style="' + cell + 'width:62px;font-size:8pt">Kiểm tra</th>';
    h += '<th style="' + cell + 'width:54px;font-size:8.5pt">' + esc(info.unitLabel ? 'Dự kiến' : 'Chi phí') + '</th>' + (P >= 1 ? '<th style="' + cell + 'width:54px;font-size:8.5pt">Thực tế</th>' : '') + '</tr></thead><tbody>';
    tasks.forEach(t => {
      const s = STATUS[t.status || 'NOT_STARTED'];
      h += '<tr>';
      objs.forEach(o => { h += '<td style="' + cell + 'text-align:center">' + ((t.objectives || []).includes(o.id) ? '●' : '') + '</td>'; });
      h += '<td style="' + cell + 'text-align:center;font-weight:bold">' + esc(t.code) + '</td><td style="' + cell + '">' + esc(t.title) + (t.note ? '<div style="font-size:8pt;color:#7f1d1d">' + esc(t.note) + '</div>' : '') + '</td>';
      for (let w = 1; w <= W; w++) {
        const inPlan = w >= t.start && w <= t.end;
        let bg = inPlan ? '#cbd5e1' : '#fff';
        if (inPlan && P >= 1 && w <= P) bg = s.bg;
        h += '<td style="' + cell + 'background:' + bg + ';' + (w === P ? 'border-right:3px solid #dc2626;' : '') + '"></td>';
      }
      M.forEach(m => { const r = t.owner === m.learnerId ? 'A' : ((t.helpers || []).includes(m.learnerId) ? 'B' : ''); h += '<td style="' + cell + 'text-align:center;font-weight:' + (r === 'A' ? 'bold' : 'normal') + '">' + r + '</td>'; });
      if (info.taskStates) {
        const ts = info.taskStates[t.code];
        const lab = !ts ? '' : ts.state === 'DA_DUYET' ? '✓ duyệt L' + ts.approvedAttempt : ts.state === 'CAN_SUA' ? 'sửa sau L' + ts.attempt : ts.state === 'CHO_DUYET' ? 'chờ KT L' + ts.attempt : (ts.state === 'CHO_NHAN' ? 'chờ nhận' : (ts.state === 'DANG_LAM' ? 'đang làm' : ''));
        h += '<td style="' + cell + 'font-size:8pt;text-align:center">' + esc(lab) + '</td>';
      }
      h += '<td style="' + cell + 'text-align:right">' + fmtN(t.planCost) + '</td>' + (P >= 1 ? '<td style="' + cell + 'text-align:right">' + fmtN(t.actualCost) + '</td>' : '') + '</tr>';
    });
    h += '</tbody></table>';
    // Chân phiếu
    const plan = tasks.reduce((s, t) => s + (+t.planCost || 0), 0), act = tasks.reduce((s, t) => s + (+t.actualCost || 0), 0);
    const mx = Math.max(plan, act, info.budget || 0, 1);
    const bar = (v, color) => '<div style="height:10px;background:' + color + ';width:' + Math.round(v / mx * 100) + '%"></div>';
    h += '<table style="width:100%;border-collapse:collapse;margin-top:4px"><tr style="vertical-align:top">' +
      '<td style="' + cell + 'width:38%"><b>Mục tiêu</b>' + objs.map((o, i) => '<div><b>O' + (i + 1) + '</b> [' + OBJ_TYPE[o.type] + '] ' + esc(o.text) + '</div>').join('') + '</td>' +
      '<td style="' + cell + 'width:22%"><b>' + esc(info.unitLabel || 'Chi phí') + '</b> (' + esc(info.unit || '') + ')' +
        (info.budget ? '<div>Ngân sách: ' + fmtN(info.budget) + '</div>' + bar(info.budget, '#94a3b8') : '') +
        '<div>Dự kiến: ' + fmtN(plan) + '</div>' + bar(plan, '#60a5fa') + (P >= 1 ? '<div>Thực tế: ' + fmtN(act) + '</div>' + bar(act, act > (info.budget || Infinity) ? '#dc2626' : '#16a34a') : '') + '</td>' +
      '<td style="' + cell + '"><b>Tóm tắt</b><div style="white-space:pre-wrap">' + esc(c.summary || '') + '</div><b>Dự báo</b><div style="white-space:pre-wrap">' + esc(c.forecast || '') + '</div></td></tr></table>';
    h += '<div style="margin-top:3px;font-size:8pt;color:#475569">Lưới tuần: ô xám = kế hoạch; ô màu đến kỳ báo cáo = trạng thái (' +
      Object.values(STATUS).map(s => '<span style="display:inline-block;width:10px;height:8px;background:' + s.bg + ';border:1px solid #94a3b8"></span> ' + esc(s.label)).join(' · ') +
      '); vạch đỏ = kỳ báo cáo. A = chịu trách nhiệm, B = thực hiện. ● = nhiệm vụ phục vụ mục tiêu.' + (info.taskStates ? ' Kiểm tra: L = lần nộp kết quả (chi tiết ở sổ minh chứng từng nhiệm vụ).' : '') + '</div></div>';
    return h;
  }

  /** Mở cửa sổ in A4 ngang. */
  function print(info) {
    const w = window.open('', '_blank');
    if (!w) { alert('Trình duyệt chặn cửa sổ in. Cho phép cửa sổ bật lên rồi thử lại.'); return; }
    w.document.write('<!DOCTYPE html><html lang="vi"><head><meta charset="utf-8"><title>Phiếu OPPM</title><style>@page{size:A4 landscape;margin:8mm}body{margin:0}' +
      '*{-webkit-print-color-adjust:exact;print-color-adjust:exact}</style></head><body>' + printHtml(info) + '<script>window.onload=function(){window.print()}<\/script></body></html>');
    w.document.close();
  }

  /* Sổ minh chứng nhiệm vụ — dùng chung trang người học và trang giảng viên */
  const KIND_LABEL = { ASSIGNED: 'Giao việc', RECEIVED: 'Nhận việc', WORK: 'Tôi đã làm', SUBMITTED: 'Nộp kết quả', REVIEWED: 'Kiểm tra' };
  const STATE_CLS = { CHUA_GIAO: 'bg-slate-100 text-slate-700', CHO_NHAN: 'bg-sky-100 text-sky-800', DANG_LAM: 'bg-blue-100 text-blue-800',
    CHO_DUYET: 'bg-amber-100 text-amber-800', CAN_SUA: 'bg-red-100 text-red-800', DA_DUYET: 'bg-emerald-100 text-emerald-800' };
  const evLinks = ev => (ev || []).map((e, i) => '<a class="text-blue-700 underline" target="_blank" rel="noopener" href="' + esc(e.url) + '">' + esc(e.label || 'minh chứng ' + (i + 1)) + '</a>').join(', ');

  function logLine(l) {
    const head = '<b>' + esc(KIND_LABEL[l.kind]) + (l.attempt ? ' lần ' + l.attempt : '') + '</b> · ' + esc(l.actor || 'hệ thống') + ' · ' + esc(l.at) + (l.period != null ? ' · kỳ ' + l.period : '');
    const bits = [];
    if (l.kind === 'ASSIGNED') bits.push((l.source === 'SHEET' ? 'Từ phiếu OPPM' : 'Bổ sung') + ' — người A: <b>' + esc(l.owner) + '</b>');
    if (l.meeting) bits.push('tại <b>cuộc họp số ' + l.meeting.no + '</b> (' + esc(l.meeting.heldAt.slice(0, 16)) + ')');
    if (l.dueAt) bits.push((l.decision === 'REVISE' ? 'hạn sửa ' : 'hạn ') + esc(l.dueAt.slice(0, 16)));
    if (l.percent != null) bits.push((l.kind === 'REVIEWED' ? 'đạt ' : 'tự đánh giá ') + l.percent + '%');
    if (l.decision) bits.push(l.decision === 'APPROVED' ? '<span class="font-semibold text-emerald-700">DUYỆT</span>' : '<span class="font-semibold text-red-700">TRẢ LẠI — CẦN SỬA</span>');
    return '<li class="border-l-2 border-slate-300 pl-3"><p class="text-xs text-slate-500">' + head + '</p>' + (bits.length ? '<p>' + bits.join(' · ') + '</p>' : '') +
      (l.body ? '<p class="whitespace-pre-wrap">' + esc(l.body) + '</p>' : '') + (l.fixRequest ? '<p class="text-red-800"><b>Yêu cầu sửa:</b> ' + esc(l.fixRequest) + '</p>' : '') +
      (l.evidence && l.evidence.length ? '<p><b>Minh chứng:</b> ' + evLinks(l.evidence) + '</p>' : '') + '</li>';
  }

  /* Kết quả của một nhiệm vụ: lần nộp đã được duyệt, nếu chưa duyệt thì lần nộp gần nhất. */
  function taskResult(t) {
    const subs = (t.logs || []).filter(l => l.kind === 'SUBMITTED');
    if (!subs.length) return null;
    const ok = t.approvedAttempt ? subs.find(l => l.attempt === t.approvedAttempt) : null;
    return { log: ok || subs[subs.length - 1], approved: !!ok };
  }
  /* Link kết quả đặt ngay cạnh tên nhiệm vụ (dòng summary). */
  function resultChip(t) {
    const r = taskResult(t);
    if (!r || !(r.log.evidence || []).length) return '';
    return ' <span class="ml-1 text-xs" onclick="event.stopPropagation()">📎 <b>' + (r.approved ? 'Kết quả đã duyệt' : 'Kết quả nộp lần ' + r.log.attempt + ' (chờ duyệt)') + ':</b> ' + evLinks(r.log.evidence) + '</span>';
  }
  /* Kho minh chứng của một dự án: kết quả từng nhiệm vụ, mọi đường dẫn đã ghi trong sổ, nguồn tự học. */
  function vaultHtml(d) {
    const td = 'border border-slate-200 px-2 py-1 align-top';
    const tasks = d.tasks || [];
    let h = '<p class="rounded-lg border border-blue-100 bg-blue-50 p-3 text-sm">File minh chứng <b>không lưu trên diemdanhsv.com</b>: mỗi bạn để file ở Google Drive, Docs, ảnh… của mình rồi dán đường dẫn vào sổ nhiệm vụ. ' +
      'Trang này gom mọi đường dẫn đó để mở nhanh. Nhớ chia sẻ file ở chế độ "Bất kỳ ai có đường liên kết" hoặc chia sẻ cho nhóm và giảng viên, nếu không người khác bấm vào sẽ báo không có quyền.</p>';
    h += '<h3 class="mt-3 font-bold">Kết quả từng nhiệm vụ</h3>';
    if (!tasks.length) h += '<p class="text-slate-500">Phiếu chưa có nhiệm vụ.</p>';
    else h += '<div class="overflow-x-auto"><table class="w-full border-collapse text-sm"><tr class="bg-slate-50"><th class="' + td + '">Mã</th><th class="' + td + '">Nhiệm vụ</th><th class="' + td + '">Người A</th><th class="' + td + '">Trạng thái</th><th class="' + td + '">Kết quả</th><th class="' + td + '">Mọi minh chứng trong sổ</th></tr>' +
      tasks.map(t => {
        const r = taskResult(t), all = (t.logs || []).filter(l => (l.evidence || []).length);
        return '<tr><td class="' + td + ' font-bold text-blue-800">' + esc(t.code) + '</td><td class="' + td + '">' + esc(t.title) + '</td><td class="' + td + '">' + esc(t.ownerName || '—') + '</td>' +
          '<td class="' + td + '"><span class="rounded px-2 py-0.5 text-xs font-semibold ' + (STATE_CLS[t.state] || '') + '">' + esc(t.stateLabel || t.state) + '</span></td>' +
          '<td class="' + td + '">' + (r && (r.log.evidence || []).length ? (r.approved ? '<b class="text-emerald-700">Đã duyệt</b> lần ' : 'Lần ') + r.log.attempt + ': ' + evLinks(r.log.evidence) : '<span class="text-slate-400">chưa nộp</span>') + '</td>' +
          '<td class="' + td + ' text-xs">' + (all.map(l => esc(KIND_LABEL[l.kind] || l.kind) + (l.attempt ? ' ' + l.attempt : '') + ' · ' + esc(l.actor || '') + ': ' + evLinks(l.evidence)).join('<br>') || '<span class="text-slate-400">—</span>') + '</td></tr>';
      }).join('') + '</table></div>';
    const src = (d.study || []).filter(s => s.sourceUrl), nm = Object.fromEntries((d.members || []).map(m => [m.learnerId, m.name]));
    h += '<h3 class="mt-4 font-bold">Nguồn tài liệu tự học</h3>' + (src.length ? '<ul class="list-disc space-y-1 pl-5">' + src.map(s => '<li>' + (s.week ? 'Tuần ' + s.week + ' · ' : '') + (nm[s.learnerId] ? esc(nm[s.learnerId]) + ' · ' : '') +
      '<a class="text-blue-700 underline" target="_blank" rel="noopener" href="' + esc(s.sourceUrl) + '">' + esc(s.sourceTitle || s.sourceUrl) + '</a></li>').join('') + '</ul>' : '<p class="text-slate-500">Chưa ghi nguồn nào có đường dẫn.</p>');
    return h;
  }

  /* Tab "Tài liệu & file": nơi lưu từng loại file. role: 'sv' | 'gv' */
  const GUIDE_PDF = '/oppm/huong-dan-oppm.pdf';
  function filesHtml(role) {
    const card = (t, b) => '<div class="rounded-2xl border border-slate-200 bg-white p-4 text-sm shadow-sm"><h3 class="mb-1 font-bold">' + t + '</h3>' + b + '</div>';
    const a = (href, txt, nw) => '<a class="font-semibold text-blue-700 underline" href="' + href + '"' + (nw ? ' target="_blank" rel="noopener"' : '') + '>' + txt + '</a>';
    let h = card('📘 Tài liệu hướng dẫn sử dụng', '<p>' + a(GUIDE_PDF, 'Mở hướng dẫn sử dụng phân hệ OPPM (PDF)', true) + ' — có hình minh hoạ từng màn hình, dành cho sinh viên, giảng viên và quản trị.</p>' +
      '<p class="mt-1 text-slate-600">' + (role === 'sv' ? 'Sinh viên đọc Phần A.' : 'Giảng viên đọc Phần B; quản trị đọc Phần C; Phụ lục có thuật ngữ và cách tính điểm.') + '</p>');
    h += card('📎 Minh chứng nhiệm vụ', '<p>Nằm ở Google Drive / Docs của người nộp; hệ thống chỉ lưu <b>đường dẫn</b>. Xem: ' +
      (role === 'sv' ? 'mở dự án → tab <b>Kho minh chứng</b> (gom tất cả), hoặc tab <b>Nhiệm vụ &amp; minh chứng</b> — link 📎 nằm ngay cạnh tên từng việc.' : 'tab <b>Dự án nhóm</b> → mở một nhóm → <b>Kho minh chứng</b>, hoặc <b>Nhiệm vụ &amp; minh chứng</b> — link 📎 nằm ngay cạnh tên từng việc.') + '</p>');
    h += card('🖨 Phiếu OPPM bản in / PDF', '<p>Nút <b>In / lưu PDF (A4 ngang)</b> mở hộp thoại in của trình duyệt. Chọn "Lưu dưới dạng PDF": file lưu vào thư mục <b>Tải xuống (Downloads)</b> trên máy đang dùng, hoặc nơi bạn chọn trong hộp thoại. Phiếu gốc của từng kỳ luôn còn trên hệ thống ở tab <b>Các kỳ đã nộp</b>.</p>');
    if (role === 'sv') {
      h += card('📊 Kết quả, nhật ký, dữ liệu của tôi', '<p>Điểm ở tab <b>Kết quả</b> (sau khi giảng viên công bố); lịch sử thao tác ở tab <b>Nhật ký của tôi</b>; đồng ý / rút đồng ý dữ liệu nghiên cứu ở tab <b>Thỏa thuận &amp; quyền của tôi</b>. Các mục này lưu trên máy chủ diemdanhsv.com, không cần tải về.</p>');
    } else {
      h += card('📤 File xuất dữ liệu (CSV)', '<ul class="list-disc space-y-1 pl-5">' +
        '<li>Tab <b>Chấm &amp; tổng hợp</b> → <b>Xuất CSV ẩn danh</b>: file <code>oppm-an-danh-&lt;mã đợt&gt;.csv</code>.</li>' +
        '<li>Tab <b>Kiểm định thang</b> → <b>Xuất dữ liệu nghiên cứu (dạng dài)</b>: file <code>oppm-nghien-cuu-dang-dai-&lt;mã đợt&gt;.csv</code>.</li></ul>' +
        '<p class="mt-1">Cả hai lưu vào thư mục <b>Tải xuống (Downloads)</b> của trình duyệt trên máy đang dùng; hệ thống không giữ bản sao file, nhưng ghi nhật ký mỗi lần xuất. Chỉ có người học đã đồng ý dùng dữ liệu nghiên cứu.</p>');
      h += card('🗄 Sao lưu, lưu trữ cuối học kỳ', '<p>' + a('/pages/luu-tru.html', 'Trang Lưu trữ cuối học kỳ') + ': tạo gói ZIP của cả lớp (điểm danh, điểm, phiếu học tập, điểm kỹ năng và bài nộp OPPM trong thư mục <code>oppm/</code>). Gói ZIP tải về thư mục <b>Tải xuống</b>; nên chép ngay lên Google Drive của Khoa. ' +
        'Máy chủ chỉ lưu tên gói và mã kiểm tra SHA-256 để đối chiếu, cùng một bản cứu dữ liệu chữ trong 30 ngày sau khi xoá dữ liệu lớp (chỉ khôi phục được bằng tay trên máy chủ).</p>');
      h += card('🔐 Quản trị', '<p>' + a('/pages/admin.html', 'Trang quản trị') + ': tài khoản giảng viên, lớp học (một hoặc nhiều giảng viên cùng dạy), nạp dữ liệu mẫu. Xem Phần C của tài liệu hướng dẫn.</p>');
    }
    return '<div class="grid gap-3 md:grid-cols-2">' + h + '</div>';
  }

  return { editor, printHtml, print, STATUS, esc, short, logLine, KIND_LABEL, STATE_CLS, taskResult, resultChip, vaultHtml, filesHtml, evLinks };
})();
