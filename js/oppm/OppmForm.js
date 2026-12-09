/* js/oppm/OppmForm.js — Dựng đề bài tập OPPM (trắc nghiệm, khuôn nhập có bảng), kết quả chấm, văn bản thỏa thuận.
 * Dùng chung cho oppm/index.html (người học) và oppm/gv.html (giảng viên xem bài).
 * Thiết kế: docs/08 mục 7 · API: docs/04 mục 46. */

const OppmForm = (() => {
  const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const el = (tag, cls, html) => { const e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; };
  const KIND = { QUIZ: 'Trắc nghiệm', PRACTICE: 'Thực hành', PRODUCT: 'Sản phẩm' };
  const words = s => { s = String(s || '').trim(); return s ? s.split(/\s+/).length : 0; };
  const inputCls = 'w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm focus:border-blue-600 focus:outline-none disabled:bg-slate-50 disabled:text-slate-700';

  /** Markdown tối giản cho văn bản thỏa thuận: ## tiêu đề, danh sách -, 1., **đậm**. */
  function md(text) {
    const inline = s => esc(s).replace(/\*\*(.+?)\*\*/g, '<b>$1</b>');
    const out = []; let list = null;
    const close = () => { if (list) { out.push(list === 'ul' ? '</ul>' : '</ol>'); list = null; } };
    String(text || '').split('\n').forEach(line => {
      let m;
      if ((m = line.match(/^##\s+(.*)/))) { close(); out.push('<h3 class="mt-4 mb-1 font-bold text-slate-900">' + inline(m[1]) + '</h3>'); }
      else if ((m = line.match(/^\s*-\s+(.*)/))) { if (list !== 'ul') { close(); out.push('<ul class="ml-5 list-disc space-y-1">'); list = 'ul'; } out.push('<li>' + inline(m[1]) + '</li>'); }
      else if ((m = line.match(/^\s*\d+\.\s+(.*)/))) { if (list !== 'ol') { close(); out.push('<ol class="ml-5 list-decimal space-y-1">'); list = 'ol'; } out.push('<li>' + inline(m[1]) + '</li>'); }
      else if (line.trim() === '') { close(); }
      else { close(); out.push('<p class="my-2">' + inline(line) + '</p>'); }
    });
    close();
    return out.join('');
  }

  function cellInput(col, value, ro) {
    let i;
    if (col.type === 'readonly') { i = el('div', 'text-sm text-slate-700 min-w-[10rem]'); i.textContent = value || ''; return i; }
    if (col.type === 'select') {
      i = el('select', inputCls + ' min-w-[5rem]');
      i.appendChild(new Option('—', ''));
      (col.options || []).forEach(o => i.appendChild(new Option(o, o)));
    } else if (col.type === 'textarea') {
      i = el('textarea', inputCls + ' min-w-[14rem]'); i.rows = 3;
    } else {
      i = el('input', inputCls + ' min-w-[6rem]');
      i.type = { date: 'date', time: 'time', number: 'number', url: 'url' }[col.type] || 'text';
      if (col.type === 'number') i.inputMode = 'decimal';
    }
    i.value = value || ''; i.disabled = !!ro; i.dataset.col = col.id;
    return i;
  }

  /** Bảng nhập: trả {node, get()}. */
  function table(f, rows, ro, onChange) {
    const wrap = el('div', 'space-y-2');
    const scroller = el('div', 'overflow-x-auto rounded-lg border border-slate-200');
    const t = el('table', 'min-w-full text-sm');
    const head = el('tr', 'bg-slate-100 text-left');
    f.columns.forEach(c => head.appendChild(el('th', 'px-2 py-1.5 font-semibold text-slate-700', esc(c.label))));
    if (!ro && !f.fixedRows) head.appendChild(el('th', 'px-2'));
    const thead = el('thead'); thead.appendChild(head); t.appendChild(thead);
    const tb = el('tbody'); t.appendChild(tb);
    const addRow = data => {
      const tr = el('tr', 'border-t border-slate-200 align-top');
      f.columns.forEach(c => { const td = el('td', 'px-2 py-1.5'); td.appendChild(cellInput(c, (data || {})[c.id], ro)); tr.appendChild(td); });
      if (!ro && !f.fixedRows) {
        const td = el('td', 'px-2 py-1.5'); const b = el('button', 'rounded border border-slate-300 px-2 text-slate-500 hover:border-red-500 hover:text-red-600', '×');
        b.type = 'button'; b.title = 'Xoá dòng'; b.onclick = () => { if (tb.children.length > (f.minRows || 1)) { tr.remove(); onChange && onChange(); } };
        td.appendChild(b); tr.appendChild(td);
      }
      tb.appendChild(tr);
    };
    const base = (rows && rows.length) ? rows : (f.defaultRows || []);
    const n = Math.max(base.length, f.fixedRows ? (f.defaultRows || []).length : (f.minRows || 1));
    for (let i = 0; i < n; i++) addRow(Object.assign({}, (f.defaultRows || [])[i] || {}, base[i] || {}));
    scroller.appendChild(t); wrap.appendChild(scroller);
    if (!ro && !f.fixedRows) {
      const add = el('button', 'rounded-lg border border-slate-300 bg-white px-3 py-1 text-sm hover:border-blue-600', '+ Thêm dòng');
      add.type = 'button'; add.onclick = () => { if (tb.children.length < (f.maxRows || 50)) { addRow({}); onChange && onChange(); } };
      wrap.appendChild(add);
      wrap.appendChild(el('p', 'text-xs text-slate-500', 'Cần ít nhất ' + (f.minRows || 1) + ' dòng' + (f.maxRows ? ', tối đa ' + f.maxRows : '') + '.'));
    }
    return { node: wrap, get: () => [...tb.children].map(tr => { const o = {}; tr.querySelectorAll('[data-col]').forEach(x => { o[x.dataset.col] = x.value; }); return o; }) };
  }

  /**
   * Dựng đề. ex = {kind, schema}; answers = bài làm; opts = {readonly, onChange, key (đáp án trắc nghiệm sau khi nộp)}.
   * Trả {getAnswers()}.
   */
  function render(container, ex, answers, opts) {
    opts = opts || {}; answers = answers || {};
    const ro = !!opts.readonly, s = ex.schema || {};
    container.innerHTML = '';
    if (s.intro) container.appendChild(el('p', 'rounded-lg border border-blue-100 bg-blue-50 p-3 text-sm text-slate-800', esc(s.intro)));
    const getters = {};
    if (ex.kind === 'QUIZ') {
      (s.questions || []).forEach((q, qi) => {
        const box = el('fieldset', 'rounded-xl border border-slate-200 bg-white p-3');
        box.appendChild(el('legend', 'px-1 text-sm font-semibold', 'Câu ' + (qi + 1) + '. ' + esc(q.text)));
        const key = opts.key && opts.key[q.id];
        (q.options || []).forEach((o, oi) => {
          const lab = el('label', 'mt-1 flex cursor-pointer items-start gap-2 rounded-lg px-2 py-1 text-sm hover:bg-slate-50');
          const r = el('input'); r.type = 'radio'; r.name = 'q_' + q.id; r.value = oi; r.disabled = ro; r.className = 'mt-1';
          if (String(answers[q.id]) === String(oi)) r.checked = true;
          r.onchange = () => opts.onChange && opts.onChange();
          lab.appendChild(r); lab.appendChild(el('span', '', esc(o)));
          if (key) {
            if (oi === key.answer) lab.classList.add('bg-emerald-50', 'font-semibold');
            else if (String(answers[q.id]) === String(oi)) lab.classList.add('bg-red-50', 'line-through');
          }
          box.appendChild(lab);
        });
        if (key && key.explain) box.appendChild(el('p', 'mt-2 rounded bg-slate-50 p-2 text-xs text-slate-700', '<b>Giải thích:</b> ' + esc(key.explain)));
        container.appendChild(box);
        getters[q.id] = () => { const c = box.querySelector('input:checked'); return c ? Number(c.value) : null; };
      });
    } else {
      (s.fields || []).forEach(f => {
        const box = el('div', 'space-y-1');
        box.appendChild(el('label', 'block text-sm font-semibold text-slate-800', esc(f.label)));
        if (f.type === 'table') {
          const t = table(f, answers[f.id], ro, opts.onChange);
          box.appendChild(t.node); getters[f.id] = t.get;
        } else {
          let i;
          if (f.type === 'textarea') { i = el('textarea', inputCls); i.rows = f.rows || 4; }
          else { i = el('input', inputCls); i.type = { date: 'date', number: 'number', url: 'url' }[f.type] || 'text'; }
          i.value = answers[f.id] || ''; i.disabled = ro;
          const cnt = el('p', 'text-xs text-slate-500');
          const upd = () => { cnt.textContent = words(i.value) + ' chữ'; };
          i.oninput = () => { upd(); opts.onChange && opts.onChange(); }; upd();
          box.appendChild(i); if (f.type === 'textarea') box.appendChild(cnt);
          getters[f.id] = () => i.value;
        }
        container.appendChild(box);
      });
      if (s.checks && s.checks.length && !ro) {
        const c = el('details', 'rounded-lg border border-slate-200 bg-white p-3 text-sm');
        c.appendChild(el('summary', 'cursor-pointer font-semibold', 'Hệ thống sẽ kiểm tra những gì khi bạn nộp'));
        const ul = el('ul', 'mt-2 ml-5 list-disc space-y-1 text-slate-700');
        s.checks.forEach(k => ul.appendChild(el('li', '', esc(k.msg) + ' <span class="text-slate-400">(' + k.points + ' điểm)</span>')));
        c.appendChild(ul); container.appendChild(c);
      }
    }
    return { getAnswers: () => { const o = {}; Object.keys(getters).forEach(k => { const v = getters[k](); if (v !== null && v !== undefined) o[k] = v; }); return o; } };
  }

  const fmt = v => v == null ? '—' : Number(v).toLocaleString('vi-VN', { maximumFractionDigits: 2 });

  /** Kết quả một lần nộp: điểm, trạng thái, từng tiêu chí của hệ thống, nhận xét GV. */
  function result(sub) {
    const box = el('div', 'space-y-2 rounded-xl border border-slate-200 bg-white p-3 text-sm');
    const st = sub.status === 'FINAL'
      ? '<span class="rounded bg-emerald-100 px-2 py-0.5 font-semibold text-emerald-800">Điểm chính thức: ' + fmt(sub.finalScore) + '</span>'
      : '<span class="rounded bg-amber-100 px-2 py-0.5 font-semibold text-amber-800">Hệ thống đề xuất: ' + fmt(sub.sysScore) + ' — chờ giảng viên duyệt</span>';
    box.appendChild(el('div', 'flex flex-wrap items-center gap-2', '<b>Lần ' + sub.attemptNo + '</b> · nộp ' + esc(sub.submittedAt || '') + ' ' + st));
    const sys = sub.sys || {};
    if (sys.kind === 'QUIZ') box.appendChild(el('p', '', 'Đúng ' + sys.correct + '/' + sys.total + ' câu.'));
    if (sys.checks) {
      const ul = el('ul', 'space-y-1');
      sys.checks.forEach(c => ul.appendChild(el('li', 'flex gap-2', (c.ok ? '<span class="text-emerald-700">✓</span>' : '<span class="text-red-600">✗</span>') +
        '<span>' + esc(c.msg) + (c.detail ? ' <span class="text-slate-500">(' + esc(c.detail) + ')</span>' : '') + '</span>')));
      box.appendChild(ul);
      if (sys.note) box.appendChild(el('p', 'text-xs text-slate-500', esc(sys.note)));
    }
    if (sub.finalNote) box.appendChild(el('p', 'rounded bg-slate-50 p-2', '<b>Nhận xét của giảng viên:</b> ' + esc(sub.finalNote)));
    return box;
  }

  const VERB = { logged_in: 'Đăng nhập', accepted: 'Chấp thuận thỏa thuận', opted_in: 'Đồng ý dữ liệu nghiên cứu', withdrew: 'Rút đồng ý nghiên cứu',
    viewed: 'Mở', read: 'Đọc', edited: 'Lưu nháp', submitted: 'Nộp bài', graded: 'Được giảng viên duyệt' };
  const OBJ = { page: 'trang', exercise: 'bài tập', agreement: 'thỏa thuận', guide: 'hướng dẫn', activity: 'nhật ký' };

  /** Bảng nhật ký hoạt động; names = {exerciseId: 'KC1-B01 …'} để hiện tên bài. */
  function activity(rows, names) {
    names = names || {};
    const t = el('table', 'min-w-full text-sm');
    t.innerHTML = '<thead><tr class="bg-slate-100 text-left"><th class="px-2 py-1">Thời điểm</th><th class="px-2 py-1">Hoạt động</th><th class="px-2 py-1">Đối tượng</th><th class="px-2 py-1">Chi tiết</th></tr></thead>';
    const tb = el('tbody');
    rows.forEach(r => {
      const d = r.data || {}; const det = [];
      if (d.attempt) det.push('lần ' + d.attempt);
      if (d.words != null) det.push(d.words + ' chữ');
      if (d.sysScore != null) det.push('hệ thống ' + fmt(d.sysScore));
      if (d.finalScore != null) det.push('điểm ' + fmt(d.finalScore));
      if (r.durationSec != null) det.push(Math.round(r.durationSec / 60 * 10) / 10 + ' phút');
      if (d.version) det.push('bản ' + d.version);
      const obj = (OBJ[r.objectType] || r.objectType) + (r.objectId && names[r.objectId] ? ': ' + names[r.objectId] : '');
      const tr = el('tr', 'border-t border-slate-200');
      tr.innerHTML = '<td class="whitespace-nowrap px-2 py-1 text-slate-600">' + esc(r.at) + '</td><td class="px-2 py-1">' + esc(VERB[r.verb] || r.verb) +
        '</td><td class="px-2 py-1">' + esc(obj) + '</td><td class="px-2 py-1 text-slate-600">' + esc(det.join(' · ')) + '</td>';
      tb.appendChild(tr);
    });
    t.appendChild(tb);
    const w = el('div', 'overflow-x-auto rounded-lg border border-slate-200 bg-white'); w.appendChild(t);
    return w;
  }

  return { esc, el, md, render, result, activity, fmt, KIND };
})();
