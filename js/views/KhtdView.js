/* js/views/KhtdView.js — Giao diện phiếu học tập online (SV) và trang duyệt (GV). Chỉ đụng DOM. */

class KhtdView {
  constructor() {
    this.$ = (id) => document.getElementById(id);
    this.photos = {};          // bài đang làm: {sectionId: {rowIdx: [PhotoID]}}
    this.imgToken = '';        // token gửi kèm khi tải ảnh (header X-Token)
    this._blob = {};           // PhotoID → Promise<objectURL>
    this.meta = {};            // đếm thao tác của SV: {pasteChars, pasteCount, keys} (docs/04 mục 31)
    this.statsSel = null;      // phiếu đang xem ở khung thống kê (GV)
  }

  /* ---------- Ảnh mẫu vật (docs/04 mục 30) ---------- */
  _rowPhotos(sec, ri) { return ((this.photos[sec] || {})[ri]) || []; }

  _thumbsHtml(sec, ri, editable, list) {
    const ids = list || this._rowPhotos(sec, ri);
    return ids.map((id) => `<span class="relative inline-block"><img data-photo-id="${this._esc(id)}" alt="Ảnh mẫu" class="h-14 w-14 max-w-none cursor-zoom-in rounded border border-slate-300 bg-slate-100 object-cover"/>` +
      (editable ? `<button type="button" data-photo-del="${this._esc(id)}" data-sec="${this._esc(sec)}" data-row="${ri}" title="Bỏ ảnh này" class="absolute -right-1 -top-1 h-5 w-5 rounded-full bg-red-600 text-xs leading-5 text-white">×</button>` : '') + '</span>').join('');
  }

  /* Ô ảnh của một mẫu — giống ô chụp ảnh của phiếu thực địa Long Hải: viền đứt, mở thẳng camera. */
  _photoCell(sec, ri, editable, tag = 'td') {
    const n = this._rowPhotos(sec, ri).length;
    const add = editable && n < 3 ? `<div class="mt-1 flex flex-col gap-1">
        <label class="cursor-pointer rounded border border-dashed border-green-500 bg-green-50 px-1 py-1 text-center text-xs font-semibold text-green-800 hover:bg-green-100">📸 Chụp ảnh<input type="file" accept="image/*" capture="environment" class="hidden" data-photo-input data-sec="${this._esc(sec)}" data-row="${ri}"/></label>
        <label class="cursor-pointer rounded border border-dashed border-slate-400 px-1 py-1 text-center text-xs text-slate-700 hover:bg-slate-50">🖼 Chọn ảnh<input type="file" accept="image/*" multiple class="hidden" data-photo-input data-sec="${this._esc(sec)}" data-row="${ri}"/></label></div>` : '';
    const cls = tag === 'div' ? 'rounded border border-dashed border-green-300 bg-green-50/40 p-1' : 'border p-1 align-top';
    return `<${tag} class="${cls}" style="min-width:7.5rem" data-photo-cell="${this._esc(sec)}:${ri}"><div class="flex flex-wrap gap-1">${this._thumbsHtml(sec, ri, editable)}</div>${add}<p class="hidden text-xs text-blue-700" data-photo-status></p></${tag}>`;
  }

  refreshPhotoCell(sec, ri, editable = true) {
    const td = document.querySelector(`[data-photo-cell="${CSS.escape(sec + ':' + ri)}"]`); if (!td) return;
    td.outerHTML = this._photoCell(sec, ri, editable, td.tagName === 'DIV' ? 'div' : 'td');
    this.hydratePhotos(this.$('ws-body'));
  }

  setPhotoStatus(sec, ri, text) {
    const el = document.querySelector(`[data-photo-cell="${CSS.escape(sec + ':' + ri)}"] [data-photo-status]`); if (!el) return;
    el.textContent = text || ''; el.classList.toggle('hidden', !text);
  }

  addPhoto(sec, ri, id) {
    this.photos[sec] = this.photos[sec] || {};
    this.photos[sec][ri] = (this.photos[sec][ri] || []).concat([id]).slice(0, 3);
  }

  removePhoto(sec, ri, id) {
    if (!this.photos[sec] || !this.photos[sec][ri]) return;
    this.photos[sec][ri] = this.photos[sec][ri].filter((x) => x !== id);
  }

  /* Ảnh nằm sau khtd/anh.php có kiểm token → tải bằng fetch + header X-Token (token không lộ trong URL). */
  hydratePhotos(root) {
    if (!root) return;
    root.querySelectorAll('img[data-photo-id]').forEach((img) => {
      if (img.dataset.loaded) return; img.dataset.loaded = '1';
      const id = img.dataset.photoId;
      if (!this._blob[id]) {
        this._blob[id] = fetch('anh.php?id=' + encodeURIComponent(id), { headers: { 'X-Token': this.imgToken } })
          .then((r) => { if (!r.ok) throw new Error(String(r.status)); return r.blob(); })
          .then((b) => URL.createObjectURL(b));
        this._blob[id].catch(() => { delete this._blob[id]; });
      }
      this._blob[id].then((u) => { img.src = u; }).catch(() => { img.alt = 'Lỗi tải ảnh'; img.classList.add('border-red-400'); });
    });
  }

  showPhoto(id) {
    if (!this._blob[id]) return;
    this._blob[id].then((u) => {
      const wrap = document.createElement('div');
      wrap.className = 'fixed inset-0 z-50 flex cursor-zoom-out items-center justify-center bg-slate-900/80 p-4';
      wrap.innerHTML = `<img src="${u}" alt="Ảnh mẫu" class="max-h-full max-w-full rounded shadow-xl"/>`;
      const close = () => { document.removeEventListener('keydown', onKey); wrap.remove(); };
      const onKey = (e) => { if (e.key === 'Escape') close(); };
      wrap.addEventListener('click', close); document.addEventListener('keydown', onKey);
      document.body.appendChild(wrap);
    }).catch(() => {});
  }

  _esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  }

  _doiChieu(ai) {
    if (!ai || !Array.isArray(ai.doi_chieu) || !ai.doi_chieu.length) return '';
    const mau = { 'đúng': 'bg-green-50', 'đúng một phần': 'bg-amber-50', 'thiếu': 'bg-amber-50', 'sai': 'bg-red-50', 'trống': 'bg-slate-100' };
    return `<details class="mt-3" open><summary class="cursor-pointer font-semibold">Đối chiếu với đáp án (${ai.doi_chieu.length} mục)</summary>
      <div class="mt-2 overflow-x-auto"><table class="w-full border text-xs"><thead class="bg-slate-100"><tr>
      <th class="border px-1 py-1 text-left">Mục</th><th class="border px-1 py-1 text-left">Bài làm</th><th class="border px-1 py-1 text-left">Đáp án</th><th class="border px-1 py-1">Kết quả</th></tr></thead><tbody>` +
      ai.doi_chieu.map((d) => `<tr class="${mau[d.ket_qua] || ''}"><td class="border px-1 py-1">${this._esc(d.muc)}</td><td class="border px-1 py-1">${this._esc(d.bai_lam)}</td><td class="border px-1 py-1">${this._esc(d.dap_an)}</td><td class="border px-1 py-1 text-center font-semibold">${this._esc(d.ket_qua)}</td></tr>`).join('') +
      '</tbody></table></div></details>';
  }

  show(id, on = true) { const el = this.$(id); if (el) el.classList.toggle('hidden', !on); }

  msg(text, kind = 'info') {
    const el = this.$('msg'); if (!el) return;
    el.className = 'mt-3 rounded-lg border px-3 py-2 text-sm ' + ({ info: 'border-blue-200 bg-blue-50 text-blue-800', ok: 'border-green-200 bg-green-50 text-green-800', err: 'border-red-200 bg-red-50 text-red-800' }[kind]);
    el.textContent = text; el.classList.remove('hidden');
    if (kind !== 'err') setTimeout(() => el.classList.add('hidden'), 6000);
  }

  /* ---------- Sinh viên ---------- */
  setStudent(st) {
    this.student = st || null;
    const el = this.$('who'); if (el) el.textContent = st ? `${st.fullName} · ${st.mssv}${st.email ? ' · ' + st.email : ''}${st.review ? ' · ôn tập ở nhà' : ''}` : '';
    this.show('review-banner', !!(st && st.review));
  }

  /* Nhãn ngắn về số lần làm: "" khi phiếu chỉ cho nộp một lần và chưa được cấp thêm lượt. */
  _attemptBadge(att) {
    if (!att || (att.allowed === 1 && !att.extra)) return '';
    const of = att.allowed == null ? `${att.used} lần (không giới hạn)` : `${att.used}/${att.allowed} lần`;
    return `Đã nộp ${of} · tính điểm ${att.policy === 'LAST' ? 'lần cuối' : 'cao nhất'}`;
  }

  /* quanly.html?thi=7 — thẻ thông tin phòng thi (học phần, hình thức, thời lượng, thang điểm, CLO, trạng thái phiếu). */
  renderPhongThiInfo(w, d) {
    const box = this.$('phong-thi-info'); if (!box) return;
    const sel = this.$('class-select'); const lop = sel && sel.selectedOptions[0] ? sel.selectedOptions[0].textContent.replace(/\s+–\s*$/, '') : '';
    const gs = w && w.GiamSat;
    const tt = !w ? '<span class="font-semibold text-red-700">Chưa tạo phiếu thi — bấm “Tạo phiếu thi”.</span>'
      : w.Status === 'OPEN' ? '<span class="font-semibold text-green-700">Đang mở</span>' : w.Status === 'HIDDEN' ? '<span class="font-semibold text-slate-600">Đã tạo, đang ẩn (chờ bắt đầu thi)</span>' : '<span class="font-semibold text-slate-600">Đã đóng</span>';
    const nop = w ? (d.submissions || []).filter((x) => x.Status !== 'DRAFT').length : 0;
    box.innerHTML = `<div class="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
      <p><span class="text-slate-500">Học phần:</span> <b>Đá và khoáng vật (LEC10001)</b></p><p><span class="text-slate-500">Lớp:</span> <b>${this._esc(lop)}</b></p>
      <p><span class="text-slate-500">Hình thức:</span> thi thực hành cá nhân — nhận dạng, mô tả 10 mẫu (5 khoáng vật, 5 đá, xếp trộn lẫn)</p>
      <p><span class="text-slate-500">Thời gian:</span> 5 phút chuẩn bị + 60 phút làm bài · nộp 1 lần</p>
      <p><span class="text-slate-500">Thang điểm:</span> 10 điểm, mỗi mẫu 1,0 · chấm chi tiết đến 0,1 điểm theo rubric A1–A8, B1–B8</p>
      <p><span class="text-slate-500">Chuẩn đầu ra:</span> CLO1 nhận dạng 2,5 · CLO2 mô tả 6,5 · CLO3 nguồn gốc – ứng dụng 1,0</p>
      <p><span class="text-slate-500">Giám sát:</span> ${gs ? `khoá khi đủ ${this._esc(gs.max)} vi phạm hoặc mất kết nối quá ${Math.round((gs.netLockSec || 180) / 60)} phút · một sinh viên một máy` : '—'}</p>
      <p><span class="text-slate-500">Phiếu thi:</span> ${w ? 'Phiếu ' + this._esc(w.No) + ' · ' : ''}${tt}${w ? ' · đã nộp ' + nop + ' bài' : ''}</p></div>`;
  }

  /* Trang thi riêng: phiếu thi chưa mở → màn chờ (tự hỏi lại mỗi 10 giây). */
  renderOnlyWaiting(no) {
    const box = this.$('ws-list'); if (!box) return;
    this.show('list', true);
    box.innerHTML = `<div class="rounded-2xl border-2 border-blue-200 bg-blue-50 p-6 text-center text-blue-900"><div class="text-4xl">⏳</div>
      <p class="mt-2 text-lg font-semibold">Phiếu thi chưa mở</p><p class="mt-1 text-sm">Giữ nguyên trang này — khi giám thị mở phiếu ${this._esc(no)}, bài thi tự hiện ra.</p></div>`;
  }

  renderWorksheetList(list, forecast) {
    const box = this.$('ws-list'); if (!box) return;
    if (!list.length) { box.innerHTML = '<p class="text-slate-500">Môn này chưa có phiếu nào được mở cho bạn.</p>'; return; }
    box.innerHTML = (this.forecastCardHtml ? this.forecastCardHtml(forecast) : '') + list.map((w) => {
      const st = w.SubStatus || 'Chưa làm';
      const att = w.attempt || null;
      const draftNo = att && att.currentNo > 1 && st === 'DRAFT' ? ` lần ${att.currentNo}` : '';
      const label = { DRAFT: `Đang làm${draftNo} (nháp)`, SUBMITTED: 'Đã nộp – chờ chấm', AI_GRADED: 'Đã nộp – có điểm tạm', FINAL: 'Đã có điểm chính thức' }[st] || st;
      const score = w.FinalScore != null ? `<b>${this._esc(w.FinalScore)}</b>/10` : (w.AiScore != null ? `tạm ${this._esc(w.AiScore)}/10` : '');
      const open = w.Status === 'OPEN' && !w.ReviewOnly;
      const badge = this._attemptBadge(att);
      const retake = att && att.canRetake ? `<br/><span class="text-xs font-semibold text-blue-700">${w.IsExam ? 'Luyện tiếp được' : 'Có thể làm lại'}</span>` : '';
      const examTag = (w.IsExam ? '<br/><span class="inline-block rounded bg-amber-100 px-1.5 text-xs font-semibold text-amber-900">Luyện thi · không tính điểm tổng</span>' : '')
        + (w.IsOnTap ? '<br/><span class="inline-block rounded bg-emerald-100 px-1.5 text-xs font-semibold text-emerald-900">Ôn tập · không tính điểm · làm không giới hạn</span>' : '');
      return `<button data-ws="${this._esc(w.WorksheetID)}" class="ws-item flex w-full items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 text-left shadow-sm hover:border-blue-400">
        <span><span class="text-xs text-slate-500">${this._esc(w.ClassCode)} · Phiếu ${this._esc(w.No)}</span><br/><span class="font-semibold">${this._esc(w.Title)}</span>${examTag}${badge ? `<br/><span class="text-xs text-slate-500">${this._esc(badge)}</span>` : ''}</span>
        <span class="shrink-0 text-right text-sm"><span class="${open ? 'text-green-700' : w.ReviewOnly ? 'text-emerald-700' : 'text-slate-400'}">${open ? 'Đang mở' : w.ReviewOnly ? 'Xem lại' : 'Đã đóng'}</span><br/>${this._esc(label)} ${score}${retake}</span></button>`;
    }).join('');
  }

  renderWorksheet(ws, sub, att, extra) {
    this.$('ws-title').textContent = `Phiếu học tập số ${ws.no}: ${ws.title}`;
    const locked = sub && sub.Status !== 'DRAFT';
    const a = (sub && sub.answers) || {};
    this.photos = JSON.parse(JSON.stringify(a._photos || {}));
    this.meta = Object.assign({ pasteChars: 0, pasteCount: 0, keys: 0 }, a._meta || {});
    this.extra = extra || {};
    this.curWs = ws;
    const ex = this.extra.exam;
    if (ws.schema.exam && ex) {   // phiếu luyện thi: giới thiệu → chọn số mẫu, bấm giờ → thẻ từng mẫu
      const s = this._specSection(ws.schema);
      const clock = ex.clock;
      const editable = !locked && ws.open && !!clock;
      let body = this.examIntroHtml(ws, ex);
      if (!locked && ws.open && !clock) body += this.examStartHtml(ex);
      else if (s) {
        const n = clock ? clock.count : Math.max(1, Number((a._exam || {}).count) || 1);
        body = (editable ? '<div id="exam-timer"></div>' : '') + body + `<h3 class="mt-4 font-bold">${this._esc(s.title)}</h3><p class="text-xs text-slate-600">Mỗi mẫu chụp 1–3 ảnh rõ nét (toàn mẫu + cận cảnh mặt vỡ, cát khai, kiến trúc). Ô nào không biết cứ để trống — đoán bừa không được điểm.</p>` + this.specimenCardsHtml(s, a, n, editable);
      }
      this.$('ws-body').innerHTML = body;
      this.hydratePhotos(this.$('ws-body'));
      this.show('btn-save', editable); this.show('btn-submit', editable);
      this.show('btn-retake', !!(att && att.canRetake));
      const rb = this.$('btn-retake'); if (rb) rb.textContent = 'Luyện lần mới';
      this.renderAttempts(sub, att);
      this.renderResult(sub, att);
      if (!ws.open && !locked) this.msg('Phiếu này đã đóng — chỉ xem, không nộp được.', 'err');
      return;
    }
    const parts = ws.schema.sections.map((s) => {
      if (s.type === 'table') {
        const editable = !locked && ws.open;
        const rows = s.rows.map((r, ri) => `<tr><th class="border px-2 py-1 text-left bg-slate-50 whitespace-nowrap">${this._esc(r)}</th>` +
          (s.photos ? this._photoCell(s.id, ri, editable) : '') +
          s.columns.map((c, ci) => `<td class="border p-0"><textarea data-sec="${s.id}" data-r="${ri}" data-c="${ci}" rows="2" ${locked ? 'disabled' : ''} class="w-full resize-y border-0 p-1 text-sm focus:ring-1 focus:ring-blue-300">${this._esc(((a[s.id] || [])[ri] || [])[ci] || '')}</textarea></td>`).join('') + '</tr>').join('');
        const hint = s.photos ? `<p class="text-xs text-slate-600">${this._esc(s.photo_hint || 'Mỗi mẫu chụp 1–3 ảnh rõ nét (toàn mẫu và cận cảnh mặt vỡ, cát khai, kiến trúc); ảnh được nén tự động trước khi gửi.')}</p>` : '';
        return `<section class="mt-5"><h3 class="font-bold">${this._esc(s.title)}</h3>${hint}<div class="table-wrap mt-2 overflow-x-auto"><table class="w-full border text-sm"><thead><tr><th class="border px-2 py-1 bg-slate-100"></th>${s.photos ? `<th class="border px-2 py-1 bg-green-50 text-left">${this._esc(s.photo_label || 'Ảnh mẫu')}</th>` : ''}${s.columns.map((c) => `<th class="border px-2 py-1 bg-slate-100 text-left">${this._esc(c)}</th>`).join('')}</tr></thead><tbody>${rows}</tbody></table></div></section>`;
      }
      if (s.type === 'info') {   // mục chỉ đọc (vd lộ trình nộp bài chuyên đề CHĐ) — không có ô nhập
        return `<section class="mt-3 rounded-xl border border-blue-200 bg-blue-50 p-3 text-sm text-blue-900"><h3 class="font-bold">${this._esc(s.title)}</h3><ul class="mt-1 list-disc space-y-1 pl-5">${(s.lines || []).map((x) => `<li>${this._esc(x)}</li>`).join('')}</ul></section>`;
      }
      if (s.type === 'questions') {
        return `<section class="mt-5"><h3 class="font-bold">${this._esc(s.title)}</h3>` + s.items.map((q, i) => `<div class="mt-3"><label class="block text-sm"><b>Câu ${i + 1}.</b> ${this._esc(q.text)}</label><textarea data-q="${q.id}" rows="3" ${locked ? 'disabled' : ''} class="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm">${this._esc(a[q.id] || '')}</textarea></div>`).join('') + '</section>';
      }
      if (s.type === 'text') {
        return `<section class="mt-5"><h3 class="font-bold">${this._esc(s.title)}</h3><p class="text-sm">${this._esc(s.prompt)}</p><textarea data-q="${s.id}" rows="3" ${locked ? 'disabled' : ''} class="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm">${this._esc(a[s.id] || '')}</textarea></section>`;
      }
      if (s.type === 'choice') {   // mục đánh dấu (phiếu tham quan Bảo tàng): mỗi dòng chọn 1 ô, hoặc nhiều ô nếu item.multi
        const v = a[s.id] || [];
        return `<section class="mt-5"><h3 class="font-bold">${this._esc(s.title)}</h3>${s.hint ? `<p class="text-xs text-slate-600">${this._esc(s.hint)}</p>` : ''}<div class="mt-2 space-y-2">` + s.items.map((it, i) => {
          const cur = v[i]; const multi = !!it.multi;
          const on = (k) => multi ? (Array.isArray(cur) && cur.indexOf(k) >= 0) : String(cur) === String(k);
          return `<div class="rounded-lg border border-slate-200 p-2"><p class="text-sm font-semibold">${this._esc(it.text)}${multi ? ' <span class="font-normal text-xs text-slate-500">(chọn được nhiều ô)</span>' : ''}</p><div class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-sm">` +
            (it.options || []).map((o, k) => `<label class="inline-flex items-center gap-1 rounded px-1 hover:bg-slate-50"><input type="${multi ? 'checkbox' : 'radio'}" name="ch-${s.id}-${i}" data-choice="${s.id}" data-i="${i}" value="${k}" ${on(k) ? 'checked' : ''} ${locked ? 'disabled' : ''} class="h-4 w-4"/> ${this._esc(o)}</label>`).join('') + '</div></div>';
        }).join('') + '</div></section>';
      }
      if (s.type === 'self') {
        const v = a[s.id] || [];
        return `<section class="mt-5"><h3 class="font-bold">${this._esc(s.title)}</h3><table class="mt-2 w-full text-sm"><tbody>` + s.items.map((it, i) => `<tr class="border-b"><td class="py-1 pr-2">${this._esc(it)}</td>` +
          [0, 1, 2].map((k) => `<td class="whitespace-nowrap px-2"><label><input type="radio" name="self-${s.id}-${i}" data-self="${s.id}" data-i="${i}" value="${k}" ${String(v[i]) === String(k) ? 'checked' : ''} ${locked ? 'disabled' : ''}/> ${['Chưa', 'Tạm được', 'Tự tin'][k]}</label></td>`).join('') + '</tr>').join('') + '</tbody></table></section>';
      }
      return '';
    });
    this.$('ws-body').innerHTML = parts.join('');
    this.hydratePhotos(this.$('ws-body'));
    this.show('btn-save', !locked && ws.open); this.show('btn-submit', !locked && ws.open);
    this.show('btn-retake', !!(att && att.canRetake));
    const rb = this.$('btn-retake');
    if (rb && att) rb.textContent = att.remaining == null ? 'Làm lại (lần mới)' : `Làm lại (còn ${att.remaining} lượt)`;
    this.renderAttempts(sub, att);
    this.renderResult(sub, att);
    this.renderOnTapKey(this.extra.onTapKey);
    if (!ws.open) this.$('ws-body').querySelectorAll('textarea, input, select').forEach((el) => { el.disabled = true; });   // chỉ xem: khoá ô nhập
    if (ws.reviewOnly) this.msg('Chế độ ôn tập ở nhà: phiếu làm trên lớp chỉ xem lại — không sửa, không nộp; điểm giữ nguyên.', 'info');
    else if (!ws.open && !locked) this.msg('Phiếu này đã đóng — chỉ xem, không nộp được.', 'err');
  }

  /* Đáp án tham khảo của phiếu ôn tập (sau khi nộp, docs/04 mục 40). */
  renderOnTapKey(key) {
    const old = document.getElementById('ontap-key'); if (old) old.remove();
    if (!key || !key.length) return;
    const box = document.createElement('section'); box.id = 'ontap-key';
    box.className = 'mt-5 rounded-xl border border-emerald-300 bg-emerald-50 p-3 text-sm';
    box.innerHTML = `<h3 class="font-bold text-emerald-900">Đáp án tham khảo</h3><p class="text-xs text-emerald-800">So với bài em vừa làm; muốn luyện lại thì bấm “Làm lại”.</p>` +
      key.map((k, i) => `<div class="mt-2"><p><b>Câu ${i + 1}.</b> ${this._esc(k.text)}</p><p class="mt-0.5 border-l-4 border-emerald-500 pl-2 text-emerald-950">${this._esc(k.answer)}</p></div>`).join('');
    this.$('ws-body').appendChild(box);
  }

  /* Khung mã ôn tập ở nhà trên trang GV. */
  renderReviewCode(r) {
    const box = this.$('review-box'); if (!box) return;
    box.classList.remove('hidden');
    this.$('review-code').textContent = r && r.active ? r.code : '------';
    this.$('review-until').textContent = r ? (r.active ? `dùng được tới hết ngày ${String(r.expiresAt).slice(8, 10)}/${String(r.expiresAt).slice(5, 7)}/${String(r.expiresAt).slice(0, 4)}` : `mã ${r.code} đã hết hạn`) : 'Lớp chưa có mã ôn tập — bấm “Tạo mã mới”.';
  }

  /* Khung "các lần làm": quy định số lần + cách tính điểm + bảng lịch sử. Ẩn khi phiếu chỉ cho nộp 1 lần và chưa nộp lần 2. */
  renderAttempts(sub, att) {
    const box = this.$('ws-attempts'); if (!box) return;
    const multi = att && (att.allowed !== 1 || att.extra > 0 || (att.attempts || []).length > 1);
    if (!multi) { box.classList.add('hidden'); box.innerHTML = ''; return; }
    const rule = att.allowed == null ? 'không giới hạn số lần làm' : `được nộp tối đa <b>${this._esc(att.allowed)} lần</b>${att.extra ? ` (giảng viên cấp thêm ${this._esc(att.extra)})` : ''}`;
    const how = att.policy === 'LAST' ? 'điểm <b>lần nộp cuối cùng</b>' : 'điểm <b>cao nhất</b> trong các lần nộp';
    let h = this.extra && this.extra.exam
      ? '<p>Luyện <b>không giới hạn số lần</b>; mỗi lần chọn số mẫu và bấm giờ lại. Dự báo được tính theo lần <b>cao nhất</b> — chỉ để tự đánh giá, không vào điểm tổng.</p>'
      : `<p>Phiếu này ${rule}; điểm phiếu là ${how}.</p>`;
    if (sub && sub.Status === 'DRAFT' && Number(sub.AttemptNo) > 1 && !(this.extra && this.extra.exam)) {
      h += `<p class="mt-1 font-semibold text-blue-900">Bạn đang làm lần ${this._esc(sub.AttemptNo)} — bài lần trước đã được chép sang, chỉ cần sửa chỗ chưa đúng rồi nộp.${att.policy === 'LAST' ? ' Lưu ý: lần nộp này sẽ thay điểm cũ, kể cả khi thấp hơn.' : ' Nếu lần này thấp hơn, điểm cao nhất vẫn được giữ.'}</p>`;
    }
    const done = (att.attempts || []).filter((a) => a.status !== 'DRAFT');
    if (done.length) {
      h += '<table class="mt-2 w-full text-xs"><thead><tr class="text-left text-slate-500"><th class="py-1 pr-2">Lần</th><th class="py-1 pr-2">Nộp lúc</th><th class="py-1 pr-2">Điểm</th><th class="py-1"></th></tr></thead><tbody>' +
        done.map((a) => `<tr class="border-t border-blue-100${a.counted ? ' font-semibold' : ''}"><td class="py-1 pr-2">${this._esc(a.no)}</td><td class="py-1 pr-2">${this._esc(String(a.submittedAt || '').slice(0, 16))}</td>
          <td class="py-1 pr-2">${a.score == null ? 'chờ chấm' : this._esc(a.score) + '/10' + (a.final ? ' (GV duyệt)' : ' (tạm)')}</td><td class="py-1">${a.counted ? '★ tính điểm' : ''}</td></tr>`).join('') + '</tbody></table>';
    }
    box.innerHTML = h; box.classList.remove('hidden');
  }

  /* Hộp xác nhận nộp bài (thay confirm() để giảm bấm nhầm): nút mặc định là "Quay lại làm tiếp". */
  confirmSubmit(info) {
    return new Promise((resolve) => {
      const wrap = document.createElement('div');
      wrap.className = 'fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4';
      wrap.setAttribute('role', 'dialog'); wrap.setAttribute('aria-modal', 'true');
      const blanks = [];
      if (info.emptyQ) blanks.push(`${info.emptyQ} câu trả lời`);
      if (info.emptyCells) blanks.push(`${info.emptyCells} ô trong bảng`);
      if (info.emptySelf) blanks.push(`${info.emptySelf} mục tự đánh giá`);
      if (info.emptyChoice) blanks.push(`${info.emptyChoice} dòng chưa đánh dấu`);
      if (info.noPhoto) blanks.push(`${info.noPhoto} hàng chưa có ảnh`);
      let after;
      if (info.allowed === 1 && !info.extra) after = '<b>Phiếu này chỉ nộp một lần</b> — sau khi nộp không sửa được nữa.';
      else if (info.remainingAfter === 0) after = '<b>Đây là lần nộp cuối cùng</b> — sau khi nộp không làm lại được nữa.';
      else if (info.remainingAfter == null) after = 'Sau khi nộp bạn vẫn có thể bấm “Làm lại” khi phiếu còn mở.';
      else after = `Sau khi nộp bạn còn <b>${this._esc(info.remainingAfter)} lượt</b> làm lại.`;
      wrap.innerHTML = `<div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl">
        <h3 class="text-lg font-bold">Nộp phiếu ${this._esc(info.no)}${info.attemptNo > 1 ? ` – lần ${this._esc(info.attemptNo)}` : ''}?</h3>
        ${blanks.length ? `<p class="mt-2 rounded-lg bg-amber-50 p-2 text-sm text-amber-900">Còn để trống: ${this._esc(blanks.join(', '))}.</p>` : '<p class="mt-2 text-sm text-green-700">Bạn đã điền đủ các ô.</p>'}
        <p class="mt-2 text-sm">${after}</p>
        <div class="mt-4 flex flex-wrap justify-end gap-2">
          <button type="button" data-k="0" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold hover:bg-slate-50">Quay lại làm tiếp</button>
          <button type="button" data-k="1" class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800">Nộp bài</button>
        </div></div>`;
      const done = (v) => { document.removeEventListener('keydown', onKey); wrap.remove(); resolve(v); };
      const onKey = (e) => { if (e.key === 'Escape') done(false); };
      wrap.addEventListener('click', (e) => { const b = e.target.closest('[data-k]'); if (b) done(b.dataset.k === '1'); else if (e.target === wrap) done(false); });
      document.addEventListener('keydown', onKey);
      document.body.appendChild(wrap);
      wrap.querySelector('[data-k="0"]').focus();
    });
  }

  /* Đếm ô còn trống để báo trong hộp xác nhận nộp. */
  /* Nhãn các ô đã đánh dấu của một dòng mục 'choice' (giá trị: chỉ số, hoặc mảng chỉ số nếu multi). */
  choiceText(it, v) {
    const opts = (it && it.options) || [];
    const ks = Array.isArray(v) ? v : (v == null ? [] : [v]);
    const t = ks.map((k) => opts[k]).filter((x) => x != null);
    return t.length ? t.join(', ') : '—';
  }

  countBlanks(schema, answers) {
    let emptyQ = 0, emptyCells = 0, emptySelf = 0, noPhoto = 0, emptyChoice = 0;
    const ph = answers._photos || {};
    schema.sections.forEach((s) => {
      if (s.layout === 'specimens') {   // luyện thi: đếm mẫu chưa ghi tên / chưa có ảnh trong số mẫu của lần này
        const fx = this._fidx(s);
        (answers[s.id] || []).forEach((r, ri) => { if (!document.querySelector(`[data-spec="${ri}"]`)) return; if (!r[fx.ten]) emptyCells++; if (!((ph[s.id] || {})[ri] || []).length) noPhoto++; });
        return;
      }
      if (s.type === 'table' && s.photos) s.rows.forEach((_, ri) => { if (!((ph[s.id] || {})[ri] || []).length) noPhoto++; });
      if (s.type === 'table') (answers[s.id] || []).forEach((r) => r.forEach((c) => { if (!c) emptyCells++; }));
      else if (s.type === 'questions') s.items.forEach((q) => { if (!answers[q.id]) emptyQ++; });
      else if (s.type === 'text') { if (!answers[s.id]) emptyQ++; }
      else if (s.type === 'self') (answers[s.id] || []).forEach((v) => { if (v == null) emptySelf++; });
      else if (s.type === 'choice') (answers[s.id] || []).forEach((v) => { if (v == null || (Array.isArray(v) && !v.length)) emptyChoice++; });
    });
    return { emptyQ, emptyCells, emptySelf, noPhoto, emptyChoice };
  }

  renderResult(sub, att) {
    const box = this.$('ws-result'); if (!box) return;
    if (!sub || sub.Status === 'DRAFT') { box.classList.add('hidden'); return; }
    if (sub.anDiem) {   // phiếu thi ẩn điểm (mục 39f): chỉ xác nhận đã nộp, kết quả gửi qua email
      const n = att && att.allowed ? ` (lần ${this._esc(att.currentNo || sub.AttemptNo)}/${this._esc(att.allowed)})` : '';
      const lai = att && att.canRetake ? `<p class="mt-2 text-sm font-semibold text-blue-800">Còn giờ làm bài: bấm “Làm lại” ở cuối trang nếu cần sửa và nộp lại${att.remaining != null ? ` (còn ${this._esc(att.remaining)} lần nộp)` : ''}. Điểm tính theo lần nộp cuối.</p>` : '<p class="mt-2 text-sm text-slate-600">Bài đã khoá — không nộp thêm được.</p>';
      box.innerHTML = `<div class="text-center"><div class="text-4xl">✅</div><p class="mt-1 text-lg font-bold text-green-800">Đã nộp bài${n}</p>
        <p class="text-sm text-slate-700">Nộp lúc ${this._esc(String(sub.SubmittedAt || '').slice(11, 16))}. Điểm không hiển thị trên trang — giảng viên chấm và gửi kết quả qua email trường.</p>${lai}</div>`;
      box.classList.remove('hidden');
      return;
    }
    // Mọi nội dung gửi sinh viên chỉ gọi là "hệ thống chấm điểm" — không ghi AI / Gemini / trí tuệ nhân tạo.
    const nhan = 'hệ thống chấm điểm, giảng viên chưa chốt điểm';
    const ai = sub.ai ? this._locAi(sub.ai) : null;
    const multi = att && (att.allowed !== 1 || att.extra > 0 || (att.attempts || []).length > 1);
    let h = '';
    if (ai && ai.exam) {   // phiếu luyện thi
      h = this.examResultHtml(ai);
      if (sub.FinalScore != null) h += `<p class="mt-2 text-sm">Giảng viên xác nhận: <b>${this._esc(sub.FinalScore)}/10</b>${sub.FinalNote ? ' — ' + this._esc(sub.FinalNote) : ''}</p>`;
    } else {
      if (sub.FinalScore != null) h += `<p class="mt-1 text-lg">Điểm chính thức${multi ? ' lần này' : ''} (giảng viên đã duyệt): <b>${this._esc(sub.FinalScore)}/10</b></p>${sub.FinalNote ? `<p class="text-sm">Nhận xét của giảng viên: ${this._esc(sub.FinalNote)}</p>` : ''}`;
      else if (ai) h += `<p class="mt-1 text-lg">Điểm tạm tính${multi ? ' lần này' : ''} (${nhan}): <b>${this._esc(ai.total)}/10</b></p>`;
      else h += '<p class="mt-1 text-sm text-slate-600">Hệ thống chấm điểm chưa có kết quả — đang chờ giảng viên chấm.</p>';
      if (multi && att.score != null) h += `<p class="text-sm">Điểm phiếu đang được tính: <b>${this._esc(att.score)}/10</b> (lần ${this._esc(att.countedNo)}, ${att.policy === 'LAST' ? 'lần cuối' : 'cao nhất'}).</p>`;
      if (ai) h += `<p class="mt-2 text-sm font-semibold">Chi tiết theo tiêu chí:</p><ul class="mt-1 list-disc pl-5 text-sm">${ai.criteria.map((c) => `<li><b>${this._esc(c.name)}</b>: ${this._esc(c.score)}/${this._esc(c.max)}${c.comment ? ' — ' + this._esc(c.comment) : ''}</li>`).join('')}</ul>${ai.feedback ? `<p class="mt-2 text-sm italic">Nhận xét chung: ${this._esc(ai.feedback)}</p>` : ''}`;
      if (ai) h += this.fixesHtml(ai.sua_bai);
      if (this.extra && this.extra.forecast) h += `<div class="no-print">${this.forecastHtml(this.extra.forecast)}</div>`;
      if (ai && sub.FinalScore != null) h += this._doiChieu(ai);
    }
    let tail = '';
    if (att && att.canRetake) tail = ai && ai.exam
      ? '<p class="no-print mt-3 text-sm font-semibold text-blue-800">Bấm “Luyện lần mới” ở cuối trang để luyện tiếp (chọn lại số mẫu, đồng hồ chạy lại).</p>'
      : `<p class="no-print mt-3 text-sm font-semibold text-blue-800">Muốn cải thiện điểm? Bấm “Làm lại” ở cuối trang${att.remaining != null ? ` (còn ${this._esc(att.remaining)} lượt)` : ''}.</p>`;
    else if (att && att.allowed === 1 && !att.extra) tail = '<p class="no-print mt-3 text-xs text-slate-500">Bấm nhầm “Nộp phiếu”? Báo giảng viên để được cấp thêm một lượt làm lại.</p>';
    box.innerHTML = this._baoDiemHtml(sub, ai, h) + tail;
    box.classList.remove('hidden');
  }

  /* Phiếu báo điểm: khung có logo Trường, thông tin sinh viên và lần nộp — SV lưu PDF (In → Lưu thành PDF) hoặc chụp màn hình. */
  _baoDiemHtml(sub, ai, inner) {
    this._ensurePrintCss();
    const ws = this.curWs || {}; const mon = (ws.schema && ws.schema.mon) || {};
    const h1 = document.querySelector('header h1');
    const hp = mon.ten ? `${mon.ten}${mon.ma ? ' (' + mon.ma + ')' : ''}` : (h1 ? h1.textContent.replace(/^Phiếu[^—–-]*[—–-]\s*/, '') : '');
    const st = this.student || {};
    const chot = sub.FinalScore != null;
    const tieuDe = chot ? 'PHIẾU BÁO ĐIỂM CHÍNH THỨC' : (ai && ai.exam ? 'PHIẾU BÁO KẾT QUẢ LUYỆN THI' : 'PHIẾU BÁO ĐIỂM TẠM TÍNH');
    const row = (k, v) => v ? `<div><span class="text-slate-500">${k}:</span> <b>${this._esc(v)}</b></div>` : '';
    const ghiChu = chot
      ? 'Điểm đã được giảng viên duyệt và chốt.'
      : (ai ? 'Điểm do hệ thống chấm điểm chấm theo rubric của phiếu; giảng viên chưa chốt điểm. Điểm chính thức được gửi qua email sau khi giảng viên duyệt bài.'
            : 'Bài đã được ghi nhận; điểm sẽ có sau khi giảng viên chấm và gửi qua email.');
    return `<div id="bao-diem" class="rounded-lg bg-white p-4 text-slate-900 shadow-sm ring-1 ring-green-200">
      <div class="flex items-center gap-3 border-b border-slate-200 pb-3">
        <img src="https://firebasestorage.googleapis.com/v0/b/link-anh-web.firebasestorage.app/o/Logo-chinh-hcmus.png?alt=media&amp;token=9cf3a1de-75f1-493b-8711-fd22c7b98738" alt="Trường ĐH Khoa học Tự nhiên, ĐHQG-HCM" class="h-12 w-auto max-w-[120px] object-contain"/>
        <div class="min-w-0 text-xs leading-snug"><div class="font-semibold">TRƯỜNG ĐẠI HỌC KHOA HỌC TỰ NHIÊN, ĐHQG-HCM</div><div>Khoa Địa chất</div></div>
      </div>
      <h3 class="mt-3 text-center text-base font-bold tracking-wide text-green-800">${tieuDe}</h3>
      <div class="mt-3 grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
        ${row('Sinh viên', st.fullName)}${row('MSSV', st.mssv)}
        ${row('Học phần', hp)}${row('Phiếu', ws.no != null ? `Số ${ws.no}${ws.title ? ' – ' + ws.title : ''}` : '')}
        ${row('Lần nộp', sub.AttemptNo != null ? String(sub.AttemptNo) : '')}${row('Thời điểm nộp', sub.SubmittedAt || '')}
        ${row('Mã bài nộp', sub.SubmissionID || '')}
      </div>
      <div class="mt-3 border-t border-slate-200 pt-2">${inner}</div>
      <p class="mt-3 border-t border-slate-200 pt-2 text-xs text-slate-600">${ghiChu} Phiếu xuất từ diemdanhsv.com lúc ${this._esc(new Date().toLocaleString('vi-VN'))}.</p>
    </div>
    <div class="no-print mt-3 flex flex-wrap items-center gap-2">
      <button type="button" onclick="window.print()" class="rounded-lg bg-green-700 px-4 py-2 text-sm font-semibold text-white hover:bg-green-800">Lưu PDF / In phiếu báo điểm</button>
      <span class="text-xs text-slate-600">Hoặc chụp màn hình phiếu này để lưu lại. Trên điện thoại: bấm nút, chọn “Lưu dưới dạng PDF”.</span>
    </div>`;
  }

  /* Khi in chỉ in phiếu báo điểm (ẩn phần còn lại của trang). */
  _ensurePrintCss() {
    if (document.getElementById('bao-diem-print')) return;
    const css = document.createElement('style'); css.id = 'bao-diem-print';
    css.textContent = '@media print{@page{size:A4;margin:14mm}body *{visibility:hidden!important}#bao-diem,#bao-diem *{visibility:visible!important}' +
      '#bao-diem{position:absolute;left:0;top:0;width:100%;box-shadow:none!important;--tw-ring-shadow:0 0 #0000!important}.no-print{display:none!important}' +
      'details{display:block}details>*{display:block}}';
    document.head.appendChild(css);
  }

  /** Bản sao kết quả chấm đã bỏ các câu nhắc tới AI/chatbot — áp dụng cho mọi nội dung hiển thị cho sinh viên. */
  _locAi(ai) {
    const re = /(^|[^\p{L}])(AI|A\.I\.|[Cc]hatbot|[Cc]hat ?GPT|Gemini|LLM|[Tt]rí tuệ nhân tạo|[Tt]rợ lý ảo|[Mm]ô hình ngôn ngữ)(?![\p{L}])/u;   // phân biệt hoa thường: không bắt chữ “ai” tiếng Việt
    const loc = (t) => { const x = String(t == null ? '' : t); if (!re.test(x)) return x; return x.split(/(?<=[.!?;])\s+/u).filter((p) => !re.test(p)).join(' ').trim(); };
    const out = { ...ai };
    out.criteria = (ai.criteria || []).map((c) => ({ ...c, comment: loc(c.comment) }));
    if (Array.isArray(ai.sua_bai)) out.sua_bai = ai.sua_bai.map((f) => ({ ...f, muc: loc(f.muc), van_de: loc(f.van_de), cach_sua: loc(f.cach_sua) }));
    if (ai.feedback) out.feedback = loc(ai.feedback);
    return out;
  }

  collectAnswers(schema) {
    const out = {};
    schema.sections.forEach((s) => {
      if (s.type === 'table' && s.layout === 'specimens') {
        out[s.id] = this.collectSpecimens(s);
      } else if (s.type === 'table') {
        out[s.id] = s.rows.map((_, ri) => s.columns.map((_, ci) => { const el = document.querySelector(`textarea[data-sec="${s.id}"][data-r="${ri}"][data-c="${ci}"]`); return el ? el.value.trim() : ''; }));
      } else if (s.type === 'questions') {
        s.items.forEach((q) => { const el = document.querySelector(`textarea[data-q="${q.id}"]`); out[q.id] = el ? el.value.trim() : ''; });
      } else if (s.type === 'text') {
        const el = document.querySelector(`textarea[data-q="${s.id}"]`); out[s.id] = el ? el.value.trim() : '';
      } else if (s.type === 'self') {
        out[s.id] = s.items.map((_, i) => { const el = document.querySelector(`input[data-self="${s.id}"][data-i="${i}"]:checked`); return el ? Number(el.value) : null; });
      } else if (s.type === 'choice') {
        out[s.id] = s.items.map((it, i) => {
          const els = Array.from(document.querySelectorAll(`input[data-choice="${s.id}"][data-i="${i}"]:checked`)).map((el) => Number(el.value));
          return it.multi ? els : (els.length ? els[0] : null);
        });
      }
    });
    const ph = {};
    Object.keys(this.photos || {}).forEach((sec) => Object.keys(this.photos[sec] || {}).forEach((ri) => {
      if ((this.photos[sec][ri] || []).length) { ph[sec] = ph[sec] || {}; ph[sec][ri] = this.photos[sec][ri]; }
    }));
    if (Object.keys(ph).length) out._photos = ph;
    if (this.meta && (this.meta.pasteCount || this.meta.keys)) out._meta = { pasteChars: this.meta.pasteChars | 0, pasteCount: this.meta.pasteCount | 0, keys: this.meta.keys | 0 };
    return out;
  }

  /* ---------- Giảng viên ---------- */
  renderClassOptions(classes) {
    const sel = this.$('class-select'); if (!sel) return;
    sel.innerHTML = '<option value="">— Chọn lớp —</option>' + classes.map((c) => `<option value="${this._esc(c.ClassID || c.classId)}">${this._esc(c.ClassCode || c.classCode)} – ${this._esc(c.CourseName || c.courseName || '')}</option>`).join('');
  }

  /* Khung mã vào lớp (khtd/quanly.html): mã điểm danh đang mở + chọn buổi để mở mã mới. */
  renderCode(d) {
    const box = this.$('code-box'); if (!box) return;
    const sel = this.$('code-session');
    if (!d) { box.classList.add('hidden'); return; }
    box.classList.remove('hidden');
    const k = d.key;
    this.$('code-text').textContent = k ? k.Code : '----';
    const vn = (t) => { const x = String(t || ''); return x.substring(11, 16) + ' ngày ' + x.substring(8, 10) + '/' + x.substring(5, 7) + '/' + x.substring(0, 4); };
    this.$('code-until').textContent = window.KHTD_ONLY_NO
      ? (k ? `Phòng thi mở lúc ${vn(k.StartTime)} · mã nhận đăng nhập đến ${String(k.EndTime).substring(11, 16)} (sinh viên đã vào phòng làm bài bình thường sau giờ này)`
           : 'Phòng thi chưa mở. Bấm “Mở mã vào phòng thi” — buổi thi được ghi theo ngày, giờ hệ thống.')
      : k ? `Buổi ${this._esc(k.SessionNo)} · đóng lúc ${String(k.EndTime).substring(11, 16)} · tính trễ sau ${String(k.LateAfter).substring(11, 16)}`
        : 'Lớp chưa có mã đang mở. Chọn buổi học rồi bấm “Mở mã vào lớp”.';
    this.$('code-text').classList.toggle('text-slate-400', !k);
    this.renderCodeQr(k ? k.Code : '');
    const opts = (d.sessions || []).map((s) => `<option value="${this._esc(s.SessionID)}">Buổi ${this._esc(s.SessionNo)}${s.Date ? ' – ' + this._esc(s.Date) : ''}${s.Content ? ' – ' + this._esc(String(s.Content).substring(0, 40)) : ''}</option>`).join('');
    if (sel) sel.innerHTML = '<option value="">— Chọn buổi —</option>' + opts;
  }

  /* QR trỏ tới trang làm phiếu, điền sẵn mã: online.html?ma=MÃ (cần qrcode-generator, trang dkv/quanly.html nạp sẵn). */
  joinUrl(code) {
    const base = location.origin + location.pathname.replace(/[^/]*$/, '') + (window.KHTD_JOIN_PAGE || 'online.html');   // quanly.html?thi=7 → thi.html
    return code ? base + '?ma=' + encodeURIComponent(code) : base;
  }

  qrSvg(text, cell) {
    if (!text || typeof window.qrcode !== 'function') return '';
    try { const q = window.qrcode(0, 'M'); q.addData(text); q.make(); return q.createSvgTag({ cellSize: cell || 6, margin: 2, scalable: true }); }
    catch (e) { return ''; }
  }

  renderCodeQr(code) {
    this.codeNow = code;
    const box = this.$('code-qr'); if (!box) return;
    const svg = this.qrSvg(code ? this.joinUrl(code) : '', 5);
    box.innerHTML = svg ? `<div class="mx-auto w-44 rounded-xl border bg-white p-2">${svg}</div><p class="mt-1 break-all text-xs text-blue-700">${this._esc(this.joinUrl(code))}</p>` : '';
    const big = this.$('btn-code-big'); if (big) big.classList.toggle('hidden', !svg);
    if (this.$('code-big')) this.showCodeBig(!this.$('code-big').classList.contains('hidden'));
  }

  /* Chiếu toàn màn hình: QR + mã lớn (không hiện PIN). */
  showCodeBig(on) {
    let o = this.$('code-big');
    if (!on) { if (o) o.classList.add('hidden'); return; }
    if (!o) {
      o = document.createElement('div'); o.id = 'code-big';
      o.className = 'fixed inset-0 z-50 flex flex-col items-center justify-center gap-4 bg-blue-950 p-6 text-white';
      document.body.appendChild(o);
    }
    const code = this.codeNow || '';
    o.innerHTML = `<button id="code-big-close" class="absolute right-4 top-4 rounded-lg bg-white/15 px-3 py-1.5 text-sm hover:bg-white/25">✕ Đóng (Esc)</button>
      <p class="text-xl font-semibold uppercase tracking-wide text-blue-200">Quét QR để vào bài — rồi nhập MSSV</p>
      <div class="rounded-3xl bg-white p-4" style="width:min(62vh,82vw)">${this.qrSvg(this.joinUrl(code), 10)}</div>
      <p class="font-mono font-black tracking-[0.3em]" style="font-size:min(14vh,18vw);line-height:1">${this._esc(code || '----')}</p>
      <p class="text-lg text-blue-200">${this._esc(this.joinUrl('').replace(/^https?:\/\//, ''))} · mã vào lớp ${this._esc(code)}</p>`;
    o.classList.remove('hidden');
    if (!this._escBound) { this._escBound = true; document.addEventListener('keydown', (e) => { if (e.key === 'Escape') this.showCodeBig(false); }); }
  }

  /* Khối điều khiển giờ thi trên bảng giám sát (phiếu có giam_sat.thoi_gian_phut). Đếm ngược bằng [data-cd]. */
  thiPanelHtml(d) {
    const t = d.thi; if (!t) return '';
    const keep = (id, v) => { const el = document.getElementById(id); return el && el.value ? el.value : v; };   // không xoá số GV đang gõ khi bảng tự làm mới
    this._thiSkew = Number(t.now || 0) * 1000 - Date.now();
    const hm = (x) => { const z = new Date(x * 1000); return String(z.getHours()).padStart(2, '0') + ':' + String(z.getMinutes()).padStart(2, '0'); };
    const btn = (op, label, cls, extra) => `<button data-thi-op="${op}" ${extra || ''} class="rounded-lg px-3 py-1.5 text-sm font-semibold ${cls}">${label}</button>`;
    const plus = btn('extend', '+5 phút cả lớp', 'border border-blue-700 text-blue-800 hover:bg-blue-50', 'data-phut="5"') + btn('extend', '+10 phút', 'border border-blue-700 text-blue-800 hover:bg-blue-50', 'data-phut="10"');
    const nDraft = (d.rows || []).filter((r) => r.status === 'DOING').length;
    const chuaCham = (d.rows || []).filter((r) => r.status === 'SUBMITTED' && r.cham === 'chua').length;
    const choGui = (d.rows || []).filter((r) => r.status === 'SUBMITTED' && r.cham === 'chot' && !r.email).length;
    const hauKy = (chuaCham ? btn('cham_all', `🧮 Chấm ${chuaCham} bài chưa chấm`, 'border border-violet-700 text-violet-800 hover:bg-violet-50', 'title="Hệ thống chấm theo rubric để giảng viên xem và duyệt (sinh viên không thấy điểm)"') : '')
      + (choGui ? btn('email_all', `📧 Gửi email kết quả (${choGui} bài đã duyệt)`, 'bg-emerald-700 text-white hover:bg-emerald-800', 'title="Gửi kết quả cho các bài đã chốt điểm mà chưa gửi email"') : '');
    const collect = btn('collect_all', `📥 Thu bài chung${nDraft ? ' (' + nDraft + ' bài đang làm)' : ''}`, 'bg-slate-800 text-white hover:bg-slate-900');
    let body;
    if (t.phase === 'chua') {
      body = `<span class="font-semibold">Chưa bắt đầu.</span>
        <label class="text-sm">Làm bài <input id="thi-phut" type="number" min="1" max="300" value="${this._esc(keep('thi-phut', t.phut))}" class="w-16 rounded border px-1 py-0.5"> phút</label>
        <label class="text-sm">Chờ <input id="thi-cho" type="number" min="0" max="30" value="${this._esc(keep('thi-cho', t.cho))}" class="w-14 rounded border px-1 py-0.5"> phút</label>
        ${btn('start', '▶ Bắt đầu thi', 'bg-green-700 text-white hover:bg-green-800')}`;
    } else if (t.phase === 'cho') {
      body = `<span class="font-semibold text-blue-800">Đang chờ — còn <b class="font-mono text-lg" data-cd="${t.startAt}"></b> tới giờ làm bài</span> <span class="text-sm text-slate-600">(làm ${this._esc(t.phut + t.them)} phút, kết thúc ${hm(t.endAt)})</span> ${plus} ${btn('reset', 'Đặt lại', 'border border-slate-400 text-slate-700 hover:bg-slate-50')}`;
    } else if (t.phase === 'lam') {
      body = `<span class="font-semibold text-green-800">Đang làm bài — còn <b class="font-mono text-lg" data-cd="${t.endAt}"></b></span> <span class="text-sm text-slate-600">(kết thúc ${hm(t.endAt)}${t.them ? ', đã cộng ' + this._esc(t.them) + ' phút' : ''})</span> ${plus} ${collect}`;
    } else {
      body = `<span class="font-semibold text-red-800">${t.thu ? 'Đã thu bài chung' : 'Đã hết giờ'} lúc ${hm(t.endAt)}.</span> ${nDraft ? collect : '<span class="text-sm text-slate-600">Không còn bài đang làm.</span>'} ${plus}
        ${btn('reset', '🔄 Phiên thi mới', 'border border-slate-500 text-slate-800 hover:bg-white', 'title="Đưa giờ thi về chưa bắt đầu để tổ chức lượt thi khác (bài đã nộp giữ nguyên)"')}`;
    }
    if (hauKy) body += `<span class="basis-full"></span><span class="text-sm font-semibold text-slate-700">Sau giờ thi:</span> ${hauKy} <span class="text-xs text-slate-500">Duyệt từng bài: 👁 Xem bài → nhập điểm chính thức → Duyệt (tích “Gửi email + PDF” để gửi ngay).</span>`;
    return `<div class="mt-2 flex flex-wrap items-center gap-2 rounded-xl border border-blue-200 bg-blue-50 p-2">⏱ ${body}</div>`;
  }

  /* Đếm ngược các ô [data-cd] (mốc unix máy chủ) trên bảng giám sát. */
  tickCountdowns() {
    document.querySelectorAll('#gs-board [data-cd]').forEach((el) => {
      const left = Math.max(0, Math.ceil(Number(el.dataset.cd) - (Date.now() + (this._thiSkew || 0)) / 1000));
      el.textContent = Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0');
    });
  }

  /* Bảng giám sát trực tiếp (gọi lại mỗi 10 giây). d = null → ẩn. */
  renderGsBoard(d) {
    let box = this.$('gs-board');
    if (!d) { if (box) box.remove(); return; }
    if (!box) {
      box = document.createElement('div'); box.id = 'gs-board';
      box.className = 'mt-4 rounded-2xl border-2 border-red-200 bg-white p-4 shadow-sm';
      const anchor = this.$('lec-ws'); anchor.parentNode.insertBefore(box, anchor.nextSibling);
    }
    if (d.error) { box.innerHTML = `<p class="text-sm text-red-700">Không tải được bảng giám sát: ${this._esc(d.error)}</p><button id="gs-board-close" class="mt-2 rounded border px-2 py-1 text-sm">Đóng</button>`; return; }
    const s = d.summary || {};
    const mmss = (x) => x == null ? '—' : (x >= 3600 ? '>1 giờ' : Math.floor(x / 60) + ':' + String(x % 60).padStart(2, '0'));
    const order = { DOING: 0, NOT_IN: 1, SUBMITTED: 2 };
    const rows = (d.rows || []).slice().sort((a, b) => (b.locked - a.locked) || (order[a.status] - order[b.status]) || (b.violations - a.violations) || String(a.mssv).localeCompare(String(b.mssv)));
    const tr = rows.map((r) => {
      const doing = r.status === 'DOING';
      const net = !doing ? '<span class="text-slate-400">—</span>'
        : r.ago == null ? '<span class="text-slate-500">chưa có nhịp</span>'
        : r.ago <= 35 ? `<span class="text-green-700">🟢 ${mmss(r.ago)}</span>`
        : `<span class="font-semibold ${d.netLockSec && r.ago > d.netLockSec ? 'text-red-700' : 'text-amber-700'}">🔴 mất ${mmss(r.ago)}</span>`;
      const f1 = (x) => String(x).replace('.', ',');
      const chamTxt = r.cham === 'chot' ? `chốt ${f1(r.diem)}${r.email ? ' · ✉ đã gửi' : ' · chưa gửi'}` : r.cham === 'tam' ? `tạm ${f1(r.diem)} · chờ duyệt` : r.cham === 'chua' ? 'chưa chấm' : '';
      const st = r.status === 'SUBMITTED' ? `<span class="text-slate-600">✓ đã nộp${r.lan > 1 ? ' (lần ' + this._esc(r.lan) + ')' : ''}</span>${chamTxt ? `<div class="text-xs ${r.cham === 'chot' ? 'text-emerald-700' : 'text-violet-700'}">${this._esc(chamTxt)}</div>` : ''}` : r.status === 'NOT_IN' ? '<span class="text-slate-400">chưa vào</span>'
        : r.locked ? `<span class="font-bold text-red-700">🔒 khoá${r.netLocked ? ' (mất kết nối)' : ''}</span>` : '<span class="text-blue-700">đang làm</span>';
      const bg = doing && r.locked ? 'bg-red-50' : doing && r.violations ? 'bg-amber-50' : '';
      const m = this._esc(r.mssv);
      const xem = r.subId ? `<button data-xem-bai="${this._esc(r.subId)}" class="rounded border border-violet-400 px-2 py-0.5 text-xs font-semibold text-violet-800 hover:bg-violet-50" title="Xem bài sinh viên đang làm (tự cập nhật 10 giây)">👁 Xem bài</button>` : '';
      const xoa = r.subId ? `<button data-thi-op="xoa_sv" data-mssv="${m}" class="rounded border border-red-300 px-2 py-0.5 text-xs text-red-700 hover:bg-red-50" title="Xoá bài (có sao lưu) để sinh viên làm lại từ đầu">🗑 Xoá bài</button>` : '';
      const moLai = r.status === 'SUBMITTED' ? `<button data-thi-op="reopen_sv" data-phut="10" data-mssv="${m}" class="rounded border border-amber-500 px-2 py-0.5 text-xs font-semibold text-amber-800 hover:bg-amber-50" title="Đưa bài đã nộp / bị thu nhầm về đang làm, cho làm thêm 10 phút">↩ Mở lại bài</button>` : '';
      const act = !doing ? (xem || moLai || xoa ? `<div class="flex flex-wrap gap-1">${xem}${moLai}${xoa}</div>` : '') : `<div class="flex flex-wrap gap-1">${xem}${xoa}${r.locked ? `<button data-thi-op="unlock_sv" data-mssv="${m}" class="rounded bg-red-700 px-2 py-0.5 text-xs font-semibold text-white hover:bg-red-800">🔓 Mở khoá</button>` : ''}`
        + `<button data-thi-op="collect_sv" data-mssv="${m}" class="rounded border border-slate-400 px-2 py-0.5 text-xs hover:bg-slate-50" title="Nộp bài đang làm của sinh viên này (kể cả khi bị khoá)">Thu bài</button>`
        + (r.may || r.mayKhac ? `<button data-thi-op="doi_may" data-mssv="${m}" class="rounded border ${r.mayKhac ? 'border-red-500 bg-red-50 font-semibold text-red-800' : 'border-slate-300 text-slate-700'} px-2 py-0.5 text-xs hover:bg-slate-50" title="Bỏ gắn máy hiện tại — máy kế tiếp sinh viên đăng nhập sẽ được làm bài">💻 Đổi máy</button>` : '')
        + (d.thi && d.thi.startAt ? `<button data-thi-op="extend_sv" data-phut="5" data-mssv="${m}" class="rounded border border-blue-300 px-2 py-0.5 text-xs text-blue-800 hover:bg-blue-50" title="Cộng 5 phút riêng cho sinh viên này">+5′</button>` : '') + '</div>';
      const rt = (r.thi && doing && r.thi.them ? ` <span class="text-xs text-blue-700">(+${this._esc(r.thi.them)}′)</span>` : '')
        + (r.may ? `<div class="text-xs text-slate-500">💻 ${this._esc(r.may)}</div>` : '')
        + (r.mayKhac ? `<div class="text-xs font-semibold text-red-700">⚠ Máy khác cố vào cùng MSSV lúc ${this._esc(r.mayKhac)} — đã chặn</div>` : '');
      return `<tr class="${bg}"><td class="px-2 py-1 font-mono">${this._esc(r.mssv)}</td><td class="px-2 py-1">${this._esc(r.name)}</td><td class="px-2 py-1">${st}</td>
        <td class="px-2 py-1 text-center ${r.violations ? 'font-semibold text-red-700' : ''}">${this._esc(r.violations)}/${this._esc(r.limit)}${r.unlocks ? ` <span class="text-xs text-slate-500">(mở ${this._esc(r.unlocks)})</span>` : ''}</td>
        <td class="px-2 py-1">${net}</td><td class="px-2 py-1 text-xs text-slate-600">${this._esc(r.lastViolation || '')}${rt}</td><td class="px-2 py-1">${act}</td></tr>`;
    }).join('');
    box.innerHTML = `<div class="flex flex-wrap items-center gap-2"><h3 class="font-bold text-red-800">📺 Giám sát trực tiếp — ${this._esc(d.title)}</h3>
      <span class="text-xs text-slate-500">cập nhật ${this._esc(d.now)} · tự làm mới 10 giây</span>
      <span class="ml-auto flex flex-wrap items-center gap-1 text-xs"><span class="font-semibold text-slate-600">Tải bài làm:</span>
        <button data-tai="zip" class="rounded border border-slate-400 px-2 py-1 hover:bg-slate-50" title="Mỗi sinh viên một tệp PDF (MSSV_HoTen.pdf) + danh sách — lưu minh chứng bài thi">⬇ ZIP từng bài</button>
        <button data-tai="pdf" class="rounded border border-slate-400 px-2 py-1 hover:bg-slate-50" title="Một tệp PDF: trang tổng hợp + bài của từng sinh viên">⬇ PDF gộp</button>
        <button data-tai="csv" class="rounded border border-slate-400 px-2 py-1 hover:bg-slate-50" title="Bảng Excel (CSV): mỗi sinh viên một dòng, mỗi ô bài làm một cột">⬇ Excel bài làm</button></span>
      <span class="text-sm">PIN mở khoá: <b class="font-mono text-lg tracking-widest">${this._esc(d.pin)}</b></span>
      <button id="gs-board-close" class="rounded border px-2 py-1 text-sm hover:bg-slate-50">Đóng</button></div>
      <div class="mt-2 flex flex-wrap gap-2 text-sm">
        <span class="rounded bg-slate-100 px-2 py-0.5">Sĩ số ${this._esc(s.total)}</span><span class="rounded bg-blue-50 px-2 py-0.5 text-blue-800">Đang làm ${this._esc(s.doing)}</span>
        <span class="rounded bg-red-50 px-2 py-0.5 text-red-800">Đang khoá ${this._esc(s.locked)}</span><span class="rounded bg-amber-50 px-2 py-0.5 text-amber-800">Chập chờn mạng ${this._esc(s.netWarn)}</span>
        <span class="rounded bg-slate-50 px-2 py-0.5">Đã nộp ${this._esc(s.submitted)}</span><span class="rounded bg-slate-50 px-2 py-0.5 text-slate-500">Chưa vào ${this._esc(s.notIn)}</span></div>
      ${this.thiPanelHtml(d)}
      <p class="mt-1 text-xs text-slate-500">Khoá khi đủ ${this._esc(d.max)} vi phạm (rời trang, chuyển tab, chia đôi màn hình, sao chép / dán)${d.netLockSec ? ` hoặc mất kết nối quá ${Math.round(d.netLockSec / 60)} phút` : ''}. Mở khoá: bấm “🔓 Mở khoá” ở dòng của SV, hoặc nhập PIN trên máy SV.</p>
      <p id="gs-thi-msg" class="${this._esc((this._gsMsg && this._gsMsg.cls) || 'mt-1 text-sm')}">${this._esc((this._gsMsg && this._gsMsg.t) || '')}</p>
      <div class="mt-2 max-h-[60vh] overflow-auto"><table class="w-full text-sm"><thead class="sticky top-0 bg-slate-100"><tr><th class="px-2 py-1 text-left">MSSV</th><th class="px-2 py-1 text-left">Họ tên</th><th class="px-2 py-1 text-left">Trạng thái</th><th class="px-2 py-1">Vi phạm</th><th class="px-2 py-1 text-left" title="Thời gian kể từ nhịp kết nối cuối">Kết nối</th><th class="px-2 py-1 text-left">Vi phạm gần nhất</th><th class="px-2 py-1 text-left">Xử lý</th></tr></thead><tbody>${tr}</tbody></table></div>`;
  }

  renderLecturer(data) {
    const ws = this.$('lec-ws'); const tb = this.$('lec-subs');
    const maxOpts = (cur) => {
      const vals = [1, 2, 3, 4, 5, 10, 0];
      if (!vals.includes(cur)) vals.splice(vals.length - 1, 0, cur);
      return vals.map((v) => `<option value="${v}" ${v === cur ? 'selected' : ''}>${v === 0 ? 'Không giới hạn' : v === 1 ? '1 lần (như cũ)' : v + ' lần'}</option>`).join('');
    };
    ws.innerHTML = data.worksheets.length ? data.worksheets.map((w) => {
      const max = Number(w.MaxAttempts == null ? 1 : w.MaxAttempts);
      return `<div class="rounded-lg border bg-white px-3 py-2 text-sm" data-ws-card="${this._esc(w.WorksheetID)}">
      <div class="flex items-center justify-between gap-2"><span>Phiếu ${this._esc(w.No)} – ${this._esc(w.Title)}</span>
      <span class="shrink-0"><span class="mr-2 ${w.Status === 'OPEN' ? 'text-green-700' : 'text-slate-500'}">${this._esc(w.Status)}</span>
      <button data-ws-toggle="${this._esc(w.WorksheetID)}" data-next="${w.Status === 'OPEN' ? 'CLOSED' : 'OPEN'}" class="rounded border px-2 py-0.5 hover:bg-slate-50">${w.Status === 'OPEN' ? 'Đóng' : 'Mở'}</button></span></div>
      <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-slate-600">
        <label>Số lần nộp <select data-policy="max" class="rounded border px-1 py-0.5">${maxOpts(max)}</select></label>
        <label>Điểm tính <select data-policy="score" class="rounded border px-1 py-0.5" ${max === 1 ? 'title="Chỉ có tác dụng khi sinh viên nộp từ 2 lần (cho làm nhiều lần hoặc được cấp thêm lượt)"' : ''}>
          <option value="BEST" ${w.ScorePolicy !== 'LAST' ? 'selected' : ''}>cao nhất các lần</option><option value="LAST" ${w.ScorePolicy === 'LAST' ? 'selected' : ''}>lần nộp cuối</option></select></label>
      </div>${w.GiamSat ? `<p class="mt-1 text-xs"><span class="font-semibold text-red-800">👁 Có giám sát</span> · khoá bài khi đủ ${this._esc(w.GiamSat.max)} vi phạm · <span title="Nhập trên máy sinh viên để mở khoá; mỗi lần mở cho thêm 1 lượt">mã PIN mở khoá: <b class="font-mono text-base tracking-widest">${this._esc(w.GiamSat.pin)}</b></span>${w.GiamSat.netLockSec ? ` · khoá khi mất kết nối quá ${Math.round(w.GiamSat.netLockSec / 60)} phút` : ''} · <button type="button" data-gs-board="${this._esc(w.WorksheetID)}" class="rounded border border-red-300 px-2 py-0.5 font-semibold text-red-800 hover:bg-red-50">📺 Giám sát trực tiếp</button></p>` : ''}${w.IsExam ? '<p class="mt-1 text-xs font-semibold text-amber-800">Luyện thi — không tính điểm tổng (xuất CSV thành cột dự báo / điểm cộng đề xuất / thái độ).</p>' + this.examKeyHtml(w) : ''}</div>`;
    }).join('')
      : '<p class="text-sm text-slate-500">Lớp chưa có phiếu — bấm "Tạo / bổ sung phiếu mặc định".</p>';
    const subs = data.submissions;
    tb.innerHTML = subs.length ? subs.map((s) => {
      const multi = s.AttemptsAllowed !== 1 || Number(s.Extra) > 0 || Number(s.AttemptsUsed) > 1;
      const lan = `${this._esc(s.AttemptNo)}/${s.AttemptsAllowed == null ? '∞' : this._esc(s.AttemptsAllowed)}${multi && s.IsCounted ? ' <span title="Lần được tính điểm" class="text-amber-600">★</span>' : ''}`;
      const grant = s.IsLatest && s.Status !== 'DRAFT' && s.AttemptsAllowed != null
        ? `<button data-grant="${this._esc(s.SubmissionID)}" class="ml-1 rounded border border-blue-600 px-2 py-0.5 text-xs text-blue-700 hover:bg-blue-50" title="Cấp thêm 1 lượt làm lại cho sinh viên này (vd bấm nhầm nộp)">Cho làm lại</button>` : '';
      return `<tr class="border-b hover:bg-slate-50${s.IsLatest ? '' : ' text-slate-500'}">
      <td class="px-2 py-1">${this._esc(s.No)}</td><td class="px-2 py-1 whitespace-nowrap">${lan}</td><td class="px-2 py-1">${this._esc(s.MSSV)}</td><td class="px-2 py-1">${this._esc(s.FullName)}</td>
      <td class="px-2 py-1 text-xs">${this._esc(s.Status)}${s.Violations ? ` <span class="ml-1 whitespace-nowrap rounded bg-red-100 px-1.5 font-semibold text-red-700" title="Số lần vi phạm giám sát của SV trên phiếu này (mọi lần làm) — xem nhật ký trong “Xem / chấm”">⚠ ${this._esc(s.Violations)} vi phạm</span>` : ''}</td><td class="px-2 py-1 text-right">${s.AiScore != null ? this._esc(s.AiScore) : (s.AiError ? `<span class="cursor-help text-xs text-red-600" title="${this._esc(s.AiError)}">lỗi chấm</span>` : '')}</td>
      <td class="px-2 py-1 text-right font-semibold">${s.FinalScore == null ? '' : this._esc(s.FinalScore)}</td><td class="px-2 py-1 text-xs">${s.EmailSentAt ? '✓' : ''}</td>
      <td class="px-2 py-1 whitespace-nowrap"><button data-sub="${this._esc(s.SubmissionID)}" class="rounded border px-2 py-0.5 text-xs hover:bg-slate-100">Xem / chấm</button>${grant}</td></tr>`;
    }).join('')
      : '<tr><td colspan="9" class="px-2 py-3 text-center text-slate-500">Chưa có bài nộp.</td></tr>';
  }

  renderSubmission(row, live) {
    const box = this.$('sub-detail'); box.classList.remove('hidden');
    const keepY = live ? window.scrollY : null;   // tự cập nhật: giữ nguyên chỗ đang xem
    const noteEl = this.$('grade-note'); const keepNote = live && noteEl ? noteEl.value : null;
    const a = row.answers || {}; const ai = row.ai;
    const body = row.schema.sections.map((s) => {
      if (s.layout === 'specimens') return this.specimensReviewHtml(s, a);
      if (s.type === 'table') {
        const ph = (a._photos || {})[s.id] || {};
        return `<h4 class="mt-3 font-semibold">${this._esc(s.title)}</h4><div class="overflow-x-auto"><table class="w-full border text-xs"><thead><tr><th class="border px-1"></th>${s.photos ? '<th class="border px-1 text-left">Ảnh</th>' : ''}${s.columns.map((c) => `<th class="border px-1 text-left">${this._esc(c)}</th>`).join('')}</tr></thead><tbody>${s.rows.map((r, ri) => `<tr><th class="border px-1 text-left bg-slate-50">${this._esc(r)}</th>${s.photos ? `<td class="border p-1 align-top" style="min-width:4.25rem"><div class="flex flex-wrap gap-1">${this._thumbsHtml(s.id, ri, false, ph[ri] || [])}</div>${(ph[ri] || []).length ? '' : '<span class="text-slate-400">—</span>'}</td>` : ''}${s.columns.map((_, ci) => `<td class="border px-1">${this._esc(((a[s.id] || [])[ri] || [])[ci] || '')}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
      }
      if (s.type === 'questions') return `<h4 class="mt-3 font-semibold">${this._esc(s.title)}</h4>` + s.items.map((q, i) => `<p class="mt-1 text-sm"><b>Câu ${i + 1}.</b> ${this._esc(q.text)}<br/><span class="whitespace-pre-wrap text-blue-900">${this._esc(a[q.id] || '(trống)')}</span></p>`).join('');
      if (s.type === 'text') return `<h4 class="mt-3 font-semibold">${this._esc(s.title)}</h4><p class="whitespace-pre-wrap text-sm text-blue-900">${this._esc(a[s.id] || '(trống)')}</p>`;
      if (s.type === 'self') return `<h4 class="mt-3 font-semibold">${this._esc(s.title)}</h4><p class="text-sm">${s.items.map((it, i) => `${this._esc(it)}: <b>${['Chưa', 'Tạm được', 'Tự tin'][(a[s.id] || [])[i]] || '—'}</b>`).join(' · ')}</p>`;
      if (s.type === 'choice') return `<h4 class="mt-3 font-semibold">${this._esc(s.title)}</h4><ul class="list-disc pl-5 text-sm">${s.items.map((it, i) => `<li>${this._esc(it.text)}: <b>${this._esc(this.choiceText(it, (a[s.id] || [])[i]))}</b></li>`).join('')}</ul>`;
      return '';
    }).join('');
    const aiErrH = (!ai && row.aiError) ? `<div class="mt-3 rounded-lg border border-red-200 bg-red-50 p-3 text-sm"><b>Hệ thống chấm điểm chưa chấm được:</b> ${this._esc(row.aiError)} — bấm “Chấm lại bằng hệ thống” sau khi khắc phục, hoặc chấm tay bên dưới.</div>` : '';
    const aiH = ai ? `<div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm"><b>Hệ thống chấm điểm đề xuất: ${this._esc(ai.total)}/10</b><ul class="mt-1 list-disc pl-5">${ai.criteria.map((c) => `<li>${this._esc(c.name)}: ${this._esc(c.score)}/${this._esc(c.max)}${c.muc ? ` <span class="font-mono text-xs text-slate-600">[${Object.keys(c.muc).map((k) => k + ' ' + String(c.muc[k]).replace('.', ',')).join(' · ')}]</span>` : ''} — ${this._esc(c.comment)}</li>`).join('')}</ul><p class="mt-1 italic">${this._esc(ai.feedback)}</p>${this.cloHtml(row.clo)}${(ai.flags || []).length ? `<p class="mt-1 text-red-700">Cờ: ${this._esc(ai.flags.join('; '))}</p>` : ''}${ai.exam && ai.exam.note ? `<p class="mt-1 text-xs text-slate-600">${this._esc(ai.exam.note)}</p>` : ''}${this.fixesHtml(ai.sua_bai, 'Cần sửa (sinh viên đã thấy trên phiếu báo điểm)')}${(ai.phan_bien || []).length ? `<div class="mt-2 rounded border border-purple-200 bg-purple-50 p-2 text-xs"><b>Phản biện đáp án / rubric (chỉ GV xem):</b><ul class="list-disc pl-5">${ai.phan_bien.map((x) => `<li>${this._esc(x)}</li>`).join('')}</ul></div>` : ''}${this._doiChieu(ai)}</div>` : '<p class="mt-3 text-sm text-slate-500">Chưa có điểm của hệ thống chấm điểm (chưa cấu hình hoặc lỗi kết nối).</p>';
    const att = row.attempt || null;
    const multi = att && (att.allowed !== 1 || att.extra > 0 || (att.attempts || []).length > 1);
    const nav = multi ? `<div class="mt-2 flex flex-wrap items-center gap-1 text-xs"><span class="text-slate-500">Các lần (${att.allowed == null ? 'không giới hạn' : 'tối đa ' + this._esc(att.allowed)}, tính ${att.policy === 'LAST' ? 'lần cuối' : 'cao nhất'}):</span>` +
      att.attempts.map((a) => `<button type="button" data-sub-open="${this._esc(a.submissionId)}" class="rounded border px-2 py-0.5 ${Number(a.no) === Number(row.AttemptNo) ? 'border-blue-600 bg-blue-50 font-semibold' : 'hover:bg-slate-50'}">Lần ${this._esc(a.no)}${a.status === 'DRAFT' ? ' (nháp)' : a.score != null ? ': ' + this._esc(a.score) : ''}${a.counted ? ' ★' : ''}</button>`).join('') + '</div>' : '';
    const canGrant = att && att.allowed != null && att.currentNo === Number(row.AttemptNo) && row.Status !== 'DRAFT';
    box.innerHTML = `<div class="flex items-start justify-between"><h3 class="text-lg font-bold">Phiếu ${this._esc(row.No)}${multi ? ' · lần ' + this._esc(row.AttemptNo) : ''} · ${this._esc(row.FullName)} (${this._esc(row.MSSV)})</h3><button id="sub-close" class="text-slate-500 hover:text-slate-900">✕</button></div>
      <p class="text-xs text-slate-500">Nộp: ${this._esc(row.SubmittedAt || '')} · Email: ${this._esc(row.Email || '(chưa có)')} · Trạng thái: ${this._esc(row.Status)}${canGrant ? ` · <button type="button" id="btn-grant" data-grant-id="${this._esc(row.SubmissionID)}" class="text-blue-700 underline">Cho làm lại (+1 lượt)</button>` : ''}${row.Status !== 'DRAFT' ? ` · <button type="button" data-pdf-sub="${this._esc(row.SubmissionID)}" class="text-blue-700 underline">Tải phiếu điểm PDF</button>` : ''}</p>${nav}${this.giamSatHtml(row.giamSat)}${body}${aiH}${aiErrH}
      <form id="grade-form" class="mt-4 grid gap-2 rounded-lg border p-3 sm:grid-cols-[120px_1fr_auto]">
        <label class="text-sm">Điểm chính thức<input id="grade-score" type="number" min="0" max="10" step="${row.schema && row.schema.diem_buoc ? this._esc(row.schema.diem_buoc) : '0.25'}" value="${row.FinalScore != null ? this._esc(row.FinalScore) : (ai ? this._esc(ai.total) : '')}" class="mt-1 w-full rounded border px-2 py-1" required/></label>
        <label class="text-sm">Nhận xét của GV (kèm vào email)<textarea id="grade-note" rows="2" class="mt-1 w-full rounded border px-2 py-1">${this._esc(row.FinalNote || '')}</textarea></label>
        <div class="flex flex-col justify-end gap-1 text-sm"><label title="Thư kèm phiếu đánh giá điểm PDF"><input id="grade-mail" type="checkbox" checked ${row.Email ? '' : 'disabled'}/> Gửi email + PDF</label><button class="rounded bg-blue-700 px-3 py-1.5 text-white hover:bg-blue-800">Duyệt điểm</button><button type="button" id="btn-regrade" class="rounded border px-3 py-1 text-xs hover:bg-slate-50">Chấm lại bằng hệ thống</button></div>
      </form>`;
    box.dataset.sub = row.SubmissionID;
    box.dataset.status = row.Status;
    if (row.Status === 'DRAFT') {   // bài đang làm: giảng viên xem trực tiếp (controller tự tải lại 10 giây/lần)
      const t = new Date();
      const live = document.createElement('div');
      live.className = 'mt-2 rounded-lg border-2 border-red-300 bg-red-50 p-2 text-sm text-red-900';
      live.innerHTML = `<b>🔴 Đang làm bài — xem trực tiếp.</b> Tự cập nhật mỗi 10 giây (lần cuối ${String(t.getHours()).padStart(2, '0')}:${String(t.getMinutes()).padStart(2, '0')}:${String(t.getSeconds()).padStart(2, '0')}). Bài của sinh viên tự lưu khoảng 4 giây sau mỗi lần gõ; máy chủ ghi lần lưu cuối lúc <b>${this._esc(String(row.UpdatedAt || '').slice(11, 19) || '—')}</b>. Đóng khung này để dừng theo dõi.`;
      const h = box.firstElementChild; if (h && h.nextSibling) box.insertBefore(live, h.nextSibling); else box.prepend(live);
    }
    this.hydratePhotos(box);
    if (keepNote !== null) { const n = this.$('grade-note'); if (n) n.value = keepNote; }
    if (keepY !== null) window.scrollTo(0, keepY);
  }

  /* ---------- Nhật ký giám sát chống gian lận (GV, docs/04 mục 39) ---------- */
  /* Điểm theo CLO của bài (phiếu có 'clo', vd thi thực hành Đ&KV phiếu 7). */
  cloHtml(clo) {
    if (!Array.isArray(clo) || !clo.length) return '';
    const f = (x) => String(Math.round(x * 100) / 100).replace('.', ',');
    return `<div class="mt-2 rounded border border-violet-200 bg-violet-50 p-2 text-xs"><b>Điểm theo CLO</b> (theo điểm chính thức nếu đã chốt; nhập sang trang Điểm &amp; CLO bằng nút “Lấy từ Kiểm tra / phiếu online”)
      <table class="mt-1 w-full"><tbody>${clo.map((c) => `<tr><td class="pr-2 font-semibold">${this._esc(c.code)}</td><td class="pr-2">${this._esc(c.mo_ta)}</td><td class="text-right font-mono">${f(c.diem)}/${f(c.toi_da)}</td><td class="pl-2 text-right">${c.toi_da ? Math.round(c.diem / c.toi_da * 100) : 0}%</td></tr>`).join('')}</tbody></table></div>`;
  }

  giamSatHtml(gs) {
    if (!gs) return '';
    const NAME = { start: 'Mở phiếu', stop: 'Rời phiếu', back: 'Quay lại trang', photo: 'Chụp / chọn ảnh mẫu (không tính)', offline: 'Mất mạng', online: 'Có mạng lại',
      unlock: '🔓 Mở khoá bằng PIN', pin_fail: 'Nhập sai PIN',
      hidden: 'Rời trang', blur: 'Mất tiêu điểm', split: 'Chia đôi / thu nhỏ màn hình', copy: 'Sao chép', cut: 'Cắt', paste: 'Dán', devtools: 'Công cụ nhà phát triển', printscreen: 'PrintScreen' };
    const ev = gs.events || []; const n = ev.filter((x) => x.counted).length;
    const cls = gs.locked || n >= gs.max ? 'border-red-300 bg-red-50' : n ? 'border-amber-300 bg-amber-50' : 'border-green-200 bg-green-50';
    const rows = ev.map((x) => `<tr class="${x.counted ? 'font-semibold text-red-700' : x.type === 'unlock' ? 'font-semibold text-green-700' : 'text-slate-600'}"><td class="pr-2 whitespace-nowrap">${this._esc(String(x.at).slice(11, 19))}</td><td class="pr-2 whitespace-nowrap">${this._esc(NAME[x.type] || x.type)}</td><td class="pr-2">${x.attemptNo > 1 ? 'lần ' + this._esc(x.attemptNo) : ''}</td><td>${this._esc(x.detail)}</td></tr>`).join('');
    return `<details class="mt-2 rounded-lg border p-2 text-sm ${cls}" ${n ? 'open' : ''}><summary class="cursor-pointer font-semibold">👁 Giám sát: ${n} vi phạm · ${gs.locked ? '🔒 đang khoá' : 'không khoá'}${gs.unlocks ? ` · đã mở khoá ${this._esc(gs.unlocks)} lần` : ''} · ${ev.length} sự kiện <span class="font-normal text-slate-600">(PIN mở khoá: <b class="font-mono">${this._esc(gs.pin || '')}</b>)</span></summary>
      ${ev.length ? `<div class="mt-1 max-h-56 overflow-y-auto"><table class="text-xs">${rows}</table></div>` : '<p class="mt-1 text-xs text-slate-600">Chưa ghi sự kiện nào (sinh viên chưa mở phiếu từ khi bật giám sát).</p>'}
      <p class="mt-1 text-xs text-slate-500">Tín hiệu từ trình duyệt — không phát hiện được điện thoại thứ hai hay trao đổi bài; dùng kèm giám sát trực tiếp.</p></details>`;
  }

  /* ---------- Thống kê theo buổi (GV, docs/04 mục 31) ---------- */
  renderStats(data) {
    const box = this.$('lec-stats'); if (!box) return;
    const list = (data && data.worksheets) || [];
    const t = this.$('stats-time'); if (t) t.textContent = data && data.generatedAt ? `cập nhật ${String(data.generatedAt).slice(11, 16)}` : '';
    if (!list.length) { box.innerHTML = '<p class="text-sm text-slate-500">Lớp chưa có phiếu.</p>'; return; }
    if (!list.some((w) => w.worksheetId === this.statsSel)) {
      const withSub = list.filter((w) => w.submissions.total > 0);
      this.statsSel = (withSub.length ? withSub[withSub.length - 1] : list[0]).worksheetId;
    }
    const w = list.find((x) => x.worksheetId === this.statsSel);
    const e = (v) => this._esc(v);
    const num = (v) => (v == null ? '—' : String(v).replace('.', ','));
    const who = (arr) => (arr || []).map((x) => `<button type="button" data-sub="${e(x.submissionId)}" class="underline decoration-dotted hover:text-blue-700">${e(x.name)}</button> (${e(x.mssv)})`).join(', ');
    const tabs = list.map((x) => `<button type="button" data-stats-ws="${e(x.worksheetId)}" class="rounded-full border px-3 py-1 text-xs ${x.worksheetId === w.worksheetId ? 'border-blue-700 bg-blue-700 text-white' : 'hover:bg-slate-50'}">Phiếu ${e(x.no)}${x.submissions.total ? ` · ${x.studentsSubmitted}/${x.enrolled}` : ''}</button>`).join('');
    const sb = w.submissions; const sc = w.scores;
    const tile = (label, val, sub, cls) => `<div class="rounded-xl border p-2 ${cls}"><div class="text-xs text-slate-600">${label}</div><div class="text-xl font-bold">${val}</div>${sub ? `<div class="text-xs text-slate-500">${sub}</div>` : ''}</div>`;
    const high = w.aiRisk.filter((r) => r.level === 'Cao').length;
    const tiles = [
      tile('Sinh viên đã làm bài', `${w.studentsSubmitted}/${w.enrolled}`, `${w.studentsDraftOnly} đang nháp · ${w.studentsNotStarted} chưa mở`, 'bg-green-50 border-green-200'),
      tile('Tổng bài nộp', sb.total, sb.total !== w.studentsSubmitted ? 'tính cả các lần làm lại' : '', 'bg-blue-50 border-blue-200'),
      tile('GV đã chấm', sb.final, '', 'bg-green-50 border-green-200'),
      tile('Chưa duyệt – mới có điểm hệ thống', sb.aiOnly, '', 'bg-amber-50 border-amber-200'),
      tile('Chưa có điểm nào', sb.ungraded, sb.aiError ? `${sb.aiError} bài hệ thống chưa chấm được` : '', sb.ungraded ? 'bg-red-50 border-red-200' : 'bg-slate-50'),
      tile('Nguy cơ dùng AI', w.aiRisk.length, w.aiRisk.length ? `${high} cao · ${w.aiRisk.length - high} trung bình` : 'không có bài đáng ngờ', w.aiRisk.length ? 'bg-pink-50 border-pink-200' : 'bg-slate-50'),
    ].join('');
    const maxB = Math.max(1, ...Object.values(sc.buckets));
    const bars = Object.entries(sc.buckets).map(([k, v]) => `<div class="flex items-center gap-2 text-xs"><span class="w-14 shrink-0 text-right text-slate-600">${e(k)}</span><span class="h-3 rounded bg-blue-500" style="width:${Math.round(v / maxB * 140)}px"></span><span>${v}</span></div>`).join('');
    const scoreH = sc.count
      ? `<div class="grid gap-3 sm:grid-cols-[1fr_auto]"><div class="space-y-1 text-sm">
          <p>Điểm trung bình <b>${num(sc.avg)}</b> · trung vị <b>${num(sc.median)}</b> <span class="text-xs text-slate-500">(${sc.count} SV có điểm, theo lần được tính)</span></p>
          <p>🏆 Cao nhất <b class="text-green-700">${num(sc.max.score)}</b>: ${who(sc.max.students)}</p>
          <p>⬇ Thấp nhất <b class="text-red-700">${num(sc.min.score)}</b>: ${who(sc.min.students)}</p></div>
          <div class="space-y-1">${bars}</div></div>`
      : '<p class="text-sm text-slate-500">Chưa có bài nào có điểm.</p>';
    const special = w.special.length
      ? `<ul class="mt-1 space-y-1 text-sm">${w.special.map((x) => `<li><button type="button" data-sub="${e(x.submissionId)}" class="font-semibold underline decoration-dotted hover:text-blue-700">${e(x.name)}</button> <span class="text-xs text-slate-500">${e(x.mssv)}${x.score != null ? ' · ' + num(x.score) + 'đ' : ''}</span> — ${x.tags.map((g) => `<span class="mr-1 inline-block rounded bg-amber-100 px-1.5 text-xs text-amber-900">${e(g)}</span>`).join('')}</li>`).join('')}</ul>`
      : '<p class="text-sm text-slate-500">Không có.</p>';
    const risk = w.aiRisk.length
      ? `<ul class="mt-1 space-y-1 text-sm">${w.aiRisk.map((x) => `<li><span class="mr-1 inline-block rounded px-1.5 text-xs font-bold ${x.level === 'Cao' ? 'bg-red-600 text-white' : 'bg-amber-200 text-amber-900'}">${e(x.level)} ${e(x.riskScore)}</span><button type="button" data-sub="${e(x.submissionId)}" class="font-semibold underline decoration-dotted hover:text-blue-700">${e(x.name)}</button> <span class="text-xs text-slate-500">${e(x.mssv)}</span><br/><span class="text-xs text-slate-600">${e(x.reasons.join(' · '))}</span></li>`).join('')}</ul>`
      : '<p class="text-sm text-slate-500">Không có bài nào ở mức trung bình trở lên.</p>';
    const missing = w.notStarted.length ? `<details class="mt-2 text-sm"><summary class="cursor-pointer text-slate-600">${w.notStarted.length} sinh viên chưa nộp</summary><p class="mt-1">${w.notStarted.map((x) => `${e(x.name)} (${e(x.mssv)})`).join(', ')}</p></details>` : '';
    box.innerHTML = `<div class="flex flex-wrap gap-1">${tabs}</div>
      <div class="mt-3 flex flex-wrap items-baseline justify-between gap-2"><h3 class="font-semibold">Phiếu ${e(w.no)} – ${e(w.title)}</h3>
        <button type="button" data-pdf-ws="${e(w.worksheetId)}" class="rounded bg-slate-800 px-3 py-1.5 text-sm text-white hover:bg-slate-900" ${w.submissions.total ? '' : 'disabled title="Chưa có bài nộp"'}>⬇ Xuất PDF tất cả bài</button></div>
      <div class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">${tiles}</div>
      <div class="mt-3">${scoreH}</div>
      <div class="mt-3 grid gap-4 lg:grid-cols-2">
        <div><h4 class="text-sm font-bold">Bài đặc biệt</h4>${special}</div>
        <div><h4 class="text-sm font-bold">Nguy cơ dùng trí tuệ nhân tạo</h4>${risk}
          <p class="mt-1 text-xs text-slate-500">Ước lượng tự động (tỉ lệ nội dung dán, tốc độ viết, văn phong chatbot, ước lượng của hệ thống chấm điểm). Chỉ để giảng viên xem lại bài — không phải kết luận.</p></div>
      </div>${missing}`;
  }
}
