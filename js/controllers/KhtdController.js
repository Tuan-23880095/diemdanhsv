/* js/controllers/KhtdController.js — Phiếu học tập online KHTĐ: chế độ 'student' (khtd/online.html) và 'lecturer' (khtd/quanly.html). */

class KhtdController {
  constructor(api, view, mode) {
    this.api = api; this.view = view; this.mode = mode;
    this.token = null; this.ws = null; this.schema = null; this.autosave = null; this.classId = null;
    this.sub = null; this.attempt = null;
  }

  init() {
    if (this.mode === 'student') this._initStudent(); else this._initLecturer();
  }

  /* ================= SINH VIÊN ================= */
  _initStudent() {
    const saved = sessionStorage.getItem('khtd_token');
    // online.html?phieu=7 — mở thẳng phiếu số 7 sau khi vào danh sách (vd từ trang tham quan Bảo tàng).
    try { const n = Number(new URLSearchParams(location.search).get('phieu')); this._autoNo = n > 0 ? n : null; } catch (e) { this._autoNo = null; }
    // online.html?ma=ABCD — quét QR giảng viên chiếu: điền sẵn mã vào lớp, SV chỉ nhập MSSV.
    try {
      const ma = (new URLSearchParams(location.search).get('ma') || '').replace(/[^0-9A-Za-z]/g, '').toUpperCase().slice(0, 6);
      const ci = document.getElementById('code'); if (ma && ci) ci.value = ma;
      const mi = document.getElementById('mssv'); if (ma && mi && !saved) setTimeout(() => mi.focus(), 50);
    } catch (e) { /* bỏ qua */ }
    document.getElementById('login-form').addEventListener('submit', (e) => { e.preventDefault(); this.login(); });
    document.getElementById('btn-logout').addEventListener('click', () => { sessionStorage.removeItem('khtd_token'); location.reload(); });
    document.getElementById('ws-list').addEventListener('click', (e) => { const b = e.target.closest('.ws-item'); if (b) this.openWorksheet(b.dataset.ws); });
    document.getElementById('btn-back').addEventListener('click', () => this.showList());
    if (window.KHTD_ONLY_NO) document.getElementById('btn-back').classList.add('hidden');   // trang thi riêng: không có danh sách
    document.getElementById('btn-save').addEventListener('click', () => this.saveDraft(true));
    document.getElementById('btn-submit').addEventListener('click', () => this.submit());
    document.getElementById('btn-retake').addEventListener('click', () => this.retake());
    document.getElementById('ws-body').addEventListener('input', (e) => { if (!e.target.matches('[data-photo-input]')) this._scheduleAutosave(); });
    // Đếm thao tác dán/gõ (tín hiệu "nguy cơ dùng AI" cho GV, docs/04 mục 31) — chỉ đếm số ký tự, không lưu nội dung clipboard.
    document.getElementById('ws-body').addEventListener('paste', (e) => {
      if (!e.target.matches('textarea')) return;
      const t = (e.clipboardData && e.clipboardData.getData('text')) || '';
      this.view.meta.pasteChars = (this.view.meta.pasteChars | 0) + t.length; this.view.meta.pasteCount = (this.view.meta.pasteCount | 0) + 1;
    });
    document.getElementById('ws-body').addEventListener('keydown', (e) => { if (e.target.matches('textarea') && e.key.length === 1) this.view.meta.keys = (this.view.meta.keys | 0) + 1; });
    document.getElementById('ws-body').addEventListener('change', (e) => {
      if (e.target.matches('[data-photo-input]')) this.uploadPhotos(e.target);
      if (e.target.matches('[data-spec-kind]')) { this.view.setSpecKind(e.target.dataset.r, e.target.value); this._scheduleAutosave(); }
    });
    document.getElementById('ws-body').addEventListener('click', (e) => {
      if (e.target.closest('#btn-exam-start')) return this.startExam();
      const del = e.target.closest('[data-photo-del]'); if (del) return this.removePhoto(del.dataset.sec, Number(del.dataset.row), del.dataset.photoDel);
      const img = e.target.closest('img[data-photo-id]'); if (img) this.view.showPhoto(img.dataset.photoId);
    });
    if (saved) { this.token = saved; this.showList(); } else { this.view.show('login', true); }
  }

  async login() {
    const mssv = document.getElementById('mssv').value.trim();
    const code = document.getElementById('code').value.replace(/\s+/g, '').toUpperCase();
    try {
      // 6 ký tự = mã ôn tập ở nhà (chế độ xem lại + phiếu ôn tập, docs/04 mục 40); 4 ký tự = mã buổi học trên lớp.
      const d = code.length === 6 ? await this.api.khtdReviewLogin(mssv, code) : await this.api.khtdLogin(mssv, code);
      this.token = d.token; sessionStorage.setItem('khtd_token', d.token);
      if (!d.email) this.view.msg('Hồ sơ của bạn chưa có email — điểm chính thức sau khi giảng viên duyệt sẽ không gửi được qua thư; báo giảng viên cập nhật.', 'err');
      this.showList();
    } catch (err) { this.view.msg(err.message, 'err'); }
  }

  /* Trang phiếu của phân hệ nào chỉ hiện phiếu môn đó (window.KHTD_CLASS_FILTER đặt trên từng online.html).
     Không đặt bộ lọc thì hiện tất cả như cũ. */
  onlyThisCourse(list) {
    let f = null;
    try { f = window.KHTD_CLASS_FILTER ? new RegExp(window.KHTD_CLASS_FILTER, 'i') : null; } catch (e) { f = null; }
    if (!f) return list;
    return list.filter((w) => f.test(`${w.ClassCode || ''} ${w.CourseName || ''} ${w.CourseCode || ''}`));
  }

  async showList() {
    this.view.show('login', false); this.view.show('ws-panel', false); this.view.show('list', true);
    clearTimeout(this.autosave); this._stopTimer(); this._gsStop('Về danh sách phiếu');
    try {
      const d = await this.api.khtdListWorksheets(this.token);
      const list = this.onlyThisCourse(d.worksheets || []);
      this.view.setStudent(d.student);
      const only = Number(window.KHTD_ONLY_NO || 0);   // trang thi riêng (dkv/thi.html): chỉ một phiếu, vào thẳng
      if (only) {
        const w = list.find((x) => Number(x.No) === only && x.Status !== 'HIDDEN');
        clearTimeout(this._onlyPoll);
        if (w) return this.openWorksheet(w.WorksheetID);
        this.view.renderOnlyWaiting(only);
        this._onlyPoll = setTimeout(() => { if (this.token && !this.ws) this.showList(); }, 10000);   // chờ giám thị mở phiếu thi
        return;
      }
      this.view.renderWorksheetList(list, d.examForecast);
      if (this._autoNo) {
        const no = this._autoNo; this._autoNo = null;
        const w = list.find((x) => Number(x.No) === no && x.Status !== 'HIDDEN');
        if (w) this.openWorksheet(w.WorksheetID);
      }
    } catch (err) {
      sessionStorage.removeItem('khtd_token'); this.token = null;
      this.view.show('list', false); this.view.show('login', true); this.view.msg(err.message, 'err');
    }
  }

  async openWorksheet(id) {
    try {
      const d = await this.api.khtdGetWorksheet(this.token, id);
      this.view.imgToken = this.token;
      this.ws = d.worksheet; this.schema = d.worksheet.schema;
      this.sub = d.submission; this.attempt = d.attempt || null;
      this.view.show('list', false); this.view.show('ws-panel', true);
      this.view.renderWorksheet(d.worksheet, d.submission, d.attempt, { exam: d.exam || null, forecast: d.forecast || null, onTapKey: d.onTapKey || null });
      this._stopTimer();
      const clock = d.exam && d.exam.clock;
      if (clock && d.worksheet.open && (!d.submission || d.submission.Status === 'DRAFT')) this._startTimer(clock);
      this._gsUpdate(d);
      window.scrollTo(0, 0);
    } catch (err) { this.view.msg(err.message, 'err'); }
  }

  /* ---------- Luyện thi: bấm giờ (giờ máy chủ; trình duyệt chỉ đếm ngược để hiển thị) ---------- */
  async startExam() {
    const sel = document.getElementById('exam-count'); const btn = document.getElementById('btn-exam-start');
    if (!this.ws || !sel) return;
    btn.disabled = true;
    try {
      const d = await this.api.khtdStartExam(this.token, this.ws.id, Number(sel.value));
      await this.openWorksheet(this.ws.id);
      if (!d.already) this.view.msg(`Bắt đầu! ${d.clock.count} mẫu — ${Math.round(d.clock.limitSec / 60)} phút. Hết giờ bài tự nộp.`, 'ok');
    } catch (err) { this.view.msg(err.message, 'err'); btn.disabled = false; }
  }

  _startTimer(clock) {
    this._deadline = Date.now() + clock.remainingSec * 1000; this._autoSent = false;
    const tick = () => {
      const left = (this._deadline - Date.now()) / 1000;
      this.view.renderExamTimer(left, left <= 0);
      if (left <= 0 && !this._autoSent) { this._autoSent = true; this._stopTimer(); this.submit(true); }
    };
    tick(); this._timer = setInterval(tick, 1000);
  }

  _stopTimer() { clearInterval(this._timer); this._timer = null; }

  /* ---------- Giám sát chống gian lận (phiếu có schema.giam_sat, docs/04 mục 39) ---------- */
  _gsUpdate(d) {
    const doing = d.giamSat && d.worksheet.open && (!d.submission || d.submission.Status === 'DRAFT');
    if (!doing) return this._gsStop(this.gs && this.gs.on ? 'Đã nộp / phiếu đóng' : '');
    if (typeof KhtdGiamSat === 'undefined') return;
    if (this.gs && this.gs.on && this.gsWs === d.worksheet.id) return;
    this._gsStop('');
    const wsId = d.worksheet.id; this.gsWs = wsId;
    this.gs = new KhtdGiamSat((type, detail) => this.api.khtdLogEvent(this.token, wsId, type, detail),
      (pin) => this.api.khtdGsUnlock(this.token, wsId, pin).then((st) => { if (!st.locked) this.view.msg('Đã mở khoá. Làm tiếp bài — vi phạm tiếp theo bài sẽ khoá lại.', 'ok'); return st; }),
      { // giờ thi (mục 39c): hết giờ tự nộp; giảng viên thu bài thì tải lại để thấy trạng thái đã nộp
        onTimeUp: () => this.submit(true),
        onCollected: () => { this.view.msg('Giám thị đã thu bài của em.', 'ok'); this.openWorksheet(wsId); },
      });
    this.gs.start(d.giamSat, d.thi || null);
    // Tạo bản nháp ngay khi mở để sinh viên hiện trong danh sách Duyệt phiếu (kèm số vi phạm) kể cả khi chưa gõ gì.
    if (!d.submission && !d.giamSat.locked) this.saveDraft(false);
  }

  _gsStop(reason) { if (this.gs) { this.gs.stop(reason); this.gs = null; this.gsWs = null; } }

  _scheduleAutosave() {
    clearTimeout(this.autosave);
    this.autosave = setTimeout(() => this.saveDraft(false), 4000);
  }

  async saveDraft(manual) {
    if (!this.ws) return;
    try {
      const d = await this.api.khtdSaveDraft(this.token, this.ws.id, this.view.collectAnswers(this.schema));
      const el = document.getElementById('save-state'); if (el) el.textContent = 'Đã lưu nháp ' + (d.savedAt || '').slice(11, 16);
      if (manual) this.view.msg('Đã lưu nháp. Bạn có thể quay lại làm tiếp trong thời gian phiếu còn mở.', 'ok');
    } catch (err) {
      if (manual) this.view.msg(err.message, 'err');
      if (/hết giờ/i.test(err.message) && this._timer && !this._autoSent) { this._autoSent = true; this._stopTimer(); this.submit(true); }
    }
  }

  async submit(auto = false) {
    if (!this.ws) return;
    const answers = this.view.collectAnswers(this.schema);
    const att = this.attempt || {};
    const attemptNo = this.sub && this.sub.Status === 'DRAFT' ? Number(this.sub.AttemptNo || 1) : 1;
    const ok = auto === true ? true : await this.view.confirmSubmit(Object.assign({
      no: this.ws.no, attemptNo, allowed: att.allowed === undefined ? 1 : att.allowed, extra: att.extra || 0,
      remainingAfter: att.remaining == null ? (att.allowed === undefined ? 0 : null) : Math.max(0, att.remaining - 1),
    }, this.view.countBlanks(this.schema, answers)));
    if (!ok) return;
    clearTimeout(this.autosave);
    const btn = document.getElementById('btn-submit'); btn.disabled = true; btn.textContent = 'Đang nộp và chấm…';
    try {
      const d = await this.api.khtdSubmit(this.token, this.ws.id, answers);
      this._stopTimer();
      if (d.anDiem) {   // phiếu thi ẩn điểm (mục 39f)
        this.view.msg(`${auto === true ? 'Hết giờ — bài đã tự nộp' : 'Đã nộp bài'}${d.attemptNo > 1 ? ' (lần ' + d.attemptNo + ')' : ''}. Kết quả do giảng viên chấm và gửi qua email.`, 'ok');
        await this.openWorksheet(this.ws.id);
        return;
      }
      let m = `${auto === true ? 'Hết giờ — bài đã tự nộp' : 'Đã nộp thành công'}${d.attemptNo > 1 ? ' lần ' + d.attemptNo : ''}.`;
      if (d.ai) m += d.ai.exam ? ` Dự báo điểm bài thi: ${d.ai.total}/10.` : ` Điểm tạm tính (hệ thống chấm điểm, giảng viên chưa chốt điểm): ${d.ai.total}/10.`;
      if (d.attempt && d.attempt.score != null && (d.attempt.allowed !== 1 || d.attempt.used > 1)) m += ` Điểm phiếu đang tính: ${d.attempt.score}/10.`;
      if (d.ai) m += ' Xem phiếu báo điểm bên dưới — bấm “Lưu PDF / In phiếu báo điểm” hoặc chụp màn hình để lưu. Điểm chính thức gửi qua email sau khi giảng viên duyệt.';
      if (d.aiError) m += ' ' + d.aiError;
      this.view.msg(m, 'ok');
      await this.openWorksheet(this.ws.id);
    } catch (err) { this.view.msg(err.message, 'err'); }
    finally { btn.disabled = false; btn.textContent = 'Nộp phiếu'; }
  }

  /* Nén ảnh như phiếu thực địa Long Hải: canvas, cạnh dài 1200 px, JPEG 70% (~150–400 KB). Bỏ luôn EXIF/GPS. */
  _compress(file) {
    return new Promise((resolve, reject) => {
      const url = URL.createObjectURL(file); const img = new Image();
      img.onload = () => {
        const MAX = 1200; const sc = Math.min(1, MAX / Math.max(img.naturalWidth, img.naturalHeight));
        const c = document.createElement('canvas');
        c.width = Math.max(1, Math.round(img.naturalWidth * sc)); c.height = Math.max(1, Math.round(img.naturalHeight * sc));
        c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
        URL.revokeObjectURL(url); resolve(c.toDataURL('image/jpeg', 0.7));
      };
      img.onerror = () => { URL.revokeObjectURL(url); reject(new Error(`Không đọc được ảnh "${file.name}". Hãy dùng nút "Chụp ảnh" hoặc chọn ảnh JPG/PNG.`)); };
      img.src = url;
    });
  }

  /* Tải ảnh cho một mẫu (một hàng bảng mô tả), tối đa 3 ảnh, rồi lưu nháp ngay để giữ tham chiếu. */
  async uploadPhotos(input) {
    const sec = input.dataset.sec; const ri = Number(input.dataset.row);
    const files = Array.from(input.files || []); input.value = '';
    if (!files.length || !this.ws) return;
    const room = 3 - this.view._rowPhotos(sec, ri).length;
    if (room <= 0) return this.view.msg('Mỗi mẫu tối đa 3 ảnh — bỏ bớt ảnh cũ (nút ×) rồi thêm.', 'err');
    const take = files.slice(0, room); let done = 0;
    for (const f of take) {
      this.view.setPhotoStatus(sec, ri, `Đang nén và gửi ảnh ${done + 1}/${take.length}…`);
      try {
        const data = await this._compress(f);
        const d = await this.api.khtdUploadPhoto(this.token, this.ws.id, sec, ri, data);
        this.view.addPhoto(sec, ri, d.photoId); done++;
      } catch (err) { this.view.msg(err.message, 'err'); break; }
    }
    this.view.refreshPhotoCell(sec, ri, true);
    if (done) {
      await this.saveDraft(false);
      if (files.length > room) this.view.msg(`Mỗi mẫu tối đa 3 ảnh — đã lấy ${done} ảnh đầu.`, 'info');
    }
  }

  async removePhoto(sec, ri, id) {
    this.view.removePhoto(sec, ri, id);
    this.view.refreshPhotoCell(sec, ri, true);
    await this.saveDraft(false);
  }

  /* Bắt đầu lần làm mới: máy chủ chép bài lần trước sang một bản nháp mới. */
  async retake() {
    if (!this.ws) return;
    const btn = document.getElementById('btn-retake'); btn.disabled = true;
    try {
      const d = await this.api.khtdRetake(this.token, this.ws.id);
      await this.openWorksheet(this.ws.id);
      this.view.msg(this.schema && this.schema.exam
        ? `Lần luyện ${d.attemptNo}: chọn số mẫu rồi bấm “Bắt đầu tính giờ”. Ảnh mẫu lần trước được giữ — thay ảnh nếu luyện mẫu khác.`
        : `Bắt đầu lần ${d.attemptNo}. Bài lần trước đã được chép sang — sửa rồi bấm “Nộp phiếu”.`, 'ok');
    } catch (err) { this.view.msg(err.message, 'err'); }
    finally { btn.disabled = false; }
  }

  /* ================= GIẢNG VIÊN ================= */
  _initLecturer() {
    this.token = sessionStorage.getItem('dd_token');
    if (!this.token) { document.getElementById('need-login').classList.remove('hidden'); return; }
    this.view.imgToken = this.token;
    document.getElementById('lec-main').classList.remove('hidden');
    document.getElementById('class-select').addEventListener('change', (e) => { this.classId = e.target.value; if (this.classId) this.loadClass(); });
    document.getElementById('btn-seed').addEventListener('click', () => this.seed());
    document.getElementById('btn-export').addEventListener('click', () => this.exportCsv());
    document.getElementById('btn-aitest').addEventListener('click', () => this.aiTest());
    document.getElementById('btn-reload').addEventListener('click', () => this.loadClass());
    document.getElementById('btn-open-code').addEventListener('click', () => this.openCode());
    document.getElementById('btn-refresh-code').addEventListener('click', () => this.loadCode());
    const rc = document.getElementById('btn-review-create'); if (rc) rc.addEventListener('click', () => this.loadReview('create'));
    const rr = document.getElementById('btn-review-revoke'); if (rr) rr.addEventListener('click', () => this.loadReview('revoke'));
    document.getElementById('lec-ws').addEventListener('click', (e) => {
      const b = e.target.closest('[data-ws-toggle]'); if (b) return this.toggleWs(b.dataset.wsToggle, b.dataset.next);
      const k = e.target.closest('[data-exam-key-save]'); if (k) return this.saveExamKey(k);
      const p = e.target.closest('[data-practice]'); if (p) return this.loadPractice(p.dataset.practice);
      const gb = e.target.closest('[data-gs-board]'); if (gb) return this.startGsBoard(gb.dataset.gsBoard);
    });
    document.addEventListener('click', (e) => {
      const th = e.target.closest('#gs-board [data-thi-op]'); if (th) return this.thiOp(th);
      const xb = e.target.closest('#gs-board [data-xem-bai]'); if (xb) return this.openSubmission(xb.dataset.xemBai);
      const tb = e.target.closest('#gs-board [data-tai]'); if (tb && this.gsBoardWs) return this.downloadPdf(`worksheetId=${encodeURIComponent(this.gsBoardWs)}&dang=${tb.dataset.tai}`, tb);
      if (e.target.closest('#gs-board-close')) this.stopGsBoard();
      if (e.target.closest('#btn-code-big')) this.view.showCodeBig(true);
      if (e.target.closest('#code-big-close')) this.view.showCodeBig(false);
    });
    const pr = document.getElementById('lec-practice');
    if (pr) pr.addEventListener('click', (e) => { if (e.target.id === 'practice-close') pr.classList.add('hidden'); });
    document.getElementById('lec-ws').addEventListener('change', (e) => { const c = e.target.closest('[data-ws-card]'); if (c && e.target.dataset.policy) this.savePolicy(c); });
    document.getElementById('lec-subs').addEventListener('click', (e) => {
      const g = e.target.closest('[data-grant]'); if (g) return this.grantRetake(g.dataset.grant);
      const b = e.target.closest('[data-sub]'); if (b) this.openSubmission(b.dataset.sub);
    });
    document.getElementById('sub-detail').addEventListener('click', (e) => {
      if (e.target.id === 'sub-close') { clearTimeout(this._xemTimer); document.getElementById('sub-detail').classList.add('hidden'); }
      if (e.target.id === 'btn-regrade') this.regrade();
      if (e.target.id === 'btn-grant') this.grantRetake(e.target.dataset.grantId);
      const o = e.target.closest('[data-sub-open]'); if (o) this.openSubmission(o.dataset.subOpen);
      const img = e.target.closest('img[data-photo-id]'); if (img) this.view.showPhoto(img.dataset.photoId);
      const pdf = e.target.closest('[data-pdf-sub]'); if (pdf) this.downloadPdf(`submissionId=${encodeURIComponent(pdf.dataset.pdfSub)}`, pdf);
    });
    document.getElementById('lec-stats').addEventListener('click', (e) => {
      const tab = e.target.closest('[data-stats-ws]'); if (tab) { this.view.statsSel = tab.dataset.statsWs; this.view.renderStats(this.stats); return; }
      const pdf = e.target.closest('[data-pdf-ws]'); if (pdf) return this.downloadPdf(`worksheetId=${encodeURIComponent(pdf.dataset.pdfWs)}`, pdf);
      const b = e.target.closest('[data-sub]'); if (b) this.openSubmission(b.dataset.sub);
    });
    document.getElementById('sub-detail').addEventListener('submit', (e) => { if (e.target.id === 'grade-form') { e.preventDefault(); this.grade(); } });
    this.loadClasses();
  }

  async loadClasses() {
    try {
      const d = await this.api.listClasses(this.token);
      const all = Array.isArray(d) ? d : (d.classes || []);
      // Trang của từng môn (vd chd-tt/quanly.html) đặt window.KHTD_CLASS_FILTER để chỉ hiện lớp của môn đó; không lớp nào khớp thì hiện tất cả.
      const f = window.KHTD_CLASS_FILTER ? new RegExp(window.KHTD_CLASS_FILTER, 'i') : null;
      const mine = f ? all.filter((c) => f.test(`${c.ClassCode || c.classCode || ''} ${c.CourseName || c.courseName || ''} ${c.CourseCode || c.courseCode || ''}`)) : all;
      this.view.renderClassOptions(mine.length ? mine : all);
    }
    catch (err) { this.view.msg(err.message, 'err'); }
  }

  async loadClass() {
    this.view.renderPracticeBoard(null);
    const only = Number(window.KHTD_ONLY_NO || 0);   // quanly.html?thi=7: chỉ phiếu thi + bảng giám sát
    try {
      const d = await this.api.khtdLecturerList(this.token, this.classId);
      if (only) {
        d.worksheets = (d.worksheets || []).filter((w) => Number(w.No) === only);
        d.submissions = (d.submissions || []).filter((x) => Number(x.No) === only);
      }
      this.view.renderLecturer(d);
      const w = only && d.worksheets[0];
      this._onlyWs = w ? w.WorksheetID : null;
      if (only) this.view.renderPhongThiInfo(w || null, d);
      if (w && w.GiamSat && this.gsBoardWs !== w.WorksheetID) this.startGsBoard(w.WorksheetID);
      if (only && !w) this.view.msg(`Lớp chưa có phiếu ${only} — bấm “Tạo / bổ sung phiếu”.`, 'err');
    }
    catch (err) { this.view.msg(err.message, 'err'); }
    if (only) { this.loadCode(); return; }
    this.loadCode();
    this.loadReview();
    this.loadStats();
  }

  /* ---------- Mã ôn tập ở nhà (docs/04 mục 40); trang quanly.html nào có #review-box (dkv, khtd, chd-tt) ---------- */
  async loadReview(op) {
    if (!this.classId || !document.getElementById('review-box')) return;
    if (op === 'revoke' && !confirm('Thu hồi mã ôn tập? Sinh viên đang ôn sẽ không đăng nhập lại được bằng mã này.')) return;
    try {
      const days = Number((document.getElementById('review-days') || {}).value || 30);
      const d = await this.api.khtdReviewCode(this.token, this.classId, op || 'get', days);
      this.view.renderReviewCode(d.review);
      if (op === 'create') this.view.msg('Đã tạo mã ôn tập mới — công bố cho sinh viên; mã cũ (nếu có) hết hiệu lực.', 'ok');
    } catch (err) { this.view.msg('Mã ôn tập: ' + err.message, 'err'); }
  }

  async loadStats() {
    if (!this.classId) return;
    try { this.stats = await this.api.khtdStats(this.token, this.classId); this.view.renderStats(this.stats); }
    catch (err) { this.view.msg('Thống kê: ' + err.message, 'err'); }
  }

  /* Tải PDF từ khtd/xuat-pdf.php (token qua header X-Token, không nằm trong URL). */
  async downloadPdf(query, btn) {
    const old = btn ? btn.textContent : '';
    if (btn) { btn.disabled = true; btn.textContent = /dang=(zip|csv)/.test(query) ? 'Đang tạo tệp…' : 'Đang tạo PDF…'; }
    try {
      const r = await fetch('xuat-pdf.php?' + query, { headers: { 'X-Token': this.token } });
      if (!r.ok) throw new Error((await r.text()) || ('Lỗi ' + r.status));
      const blob = await r.blob();
      const m = /filename="([^"]+)"/.exec(r.headers.get('Content-Disposition') || '');
      const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = m ? m[1] : 'phieu-diem.pdf';
      document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 30000);
      this.view.msg('Đã tạo ' + a.download, 'ok');
    } catch (err) { this.view.msg('Không tạo được tệp: ' + err.message, 'err'); }
    finally { if (btn) { btn.disabled = false; btn.textContent = old; } }
  }

  /* Mã vào lớp = mã điểm danh đang mở của lớp (một mã cho cả điểm danh và làm phiếu). */
  async loadCode() {
    clearTimeout(this._codeTimer);
    if (!this.classId) return this.view.renderCode(null);
    try {
      const d = await this.api.khtdActiveCode(this.token, this.classId);
      this.view.renderCode(d);
      if (d.key) this._codeTimer = setTimeout(() => this.loadCode(), 60000);   // tự cập nhật khi mã hết hạn
    } catch (err) { this.view.msg(err.message, 'err'); }
  }

  /* ---------- Bảng giám sát trực tiếp (thi thực hành có giám sát, api khtdGsBoard) ---------- */
  async startGsBoard(wsId) {
    this.stopGsBoard(true);
    this.gsBoardWs = wsId;
    clearInterval(this._cdTimer); this._cdTimer = setInterval(() => this.view.tickCountdowns(), 1000);
    const tick = async () => {
      if (this.gsBoardWs !== wsId) return;
      clearTimeout(this._gsBoardTimer);
      try { this.view.renderGsBoard(await this.api.khtdGsBoard(this.token, wsId)); this.view.tickCountdowns(); }
      catch (err) { this.view.renderGsBoard({ error: err.message }); }
      if (this.gsBoardWs === wsId) this._gsBoardTimer = setTimeout(tick, 10000);
    };
    tick();
  }

  stopGsBoard(keep) {
    clearTimeout(this._gsBoardTimer); clearInterval(this._cdTimer); this.gsBoardWs = null;
    if (!keep) this.view.renderGsBoard(null);
  }

  /* Điều khiển giờ thi từ bảng giám sát (api khtdThi, mục 39c). Bài vừa thu được chấm lần lượt bằng khtdRegrade. */
  async thiOp(btn) {
    const wsId = this.gsBoardWs; if (!wsId) return;
    const op = btn.dataset.thiOp; const mssv = btn.dataset.mssv || ''; const phut = Number(btn.dataset.phut || 0);
    const msg = (t, err) => {   // giữ thông báo qua các lần bảng tự làm mới
      this.view._gsMsg = { t, cls: 'mt-1 text-sm ' + (err ? 'text-red-700' : 'text-green-800') };
      const el = document.getElementById('gs-thi-msg'); if (el) { el.textContent = t; el.className = this.view._gsMsg.cls; }
    };
    const ask = {
      start: () => { const p = Number(document.getElementById('thi-phut').value); const c = Number(document.getElementById('thi-cho').value);
        return confirm(`Bắt đầu thi: chờ ${c} phút rồi tính ${p} phút làm bài?\nPhiếu sẽ được mở cho sinh viên.`) ? { phut: p, cho: c } : null; },
      extend: () => confirm(`Cộng ${phut} phút cho cả lớp?`) ? { phut } : null,
      extend_sv: () => confirm(`Cộng ${phut} phút riêng cho ${mssv}?`) ? { phut, mssv } : null,
      collect_all: () => confirm('Thu bài chung: kết thúc giờ thi và nộp toàn bộ bài đang làm (kể cả bài đang khoá)?') ? {} : null,
      collect_sv: () => confirm(`Thu bài của ${mssv} ngay bây giờ? Sinh viên không sửa được nữa.`) ? { mssv } : null,
      unlock_sv: () => ({ mssv }),
      doi_may: () => confirm(`Cho ${mssv} đổi máy? Máy đang gắn sẽ không làm tiếp được; máy kế tiếp ${mssv} đăng nhập sẽ được làm bài (bài đã lưu giữ nguyên).`) ? { mssv } : null,
      reset: () => confirm('Đặt lại giờ thi về "chưa bắt đầu" (phiên thi mới)?\nBài đã nộp giữ nguyên; sinh viên chưa nộp quay lại màn chờ. Sau đó bấm "▶ Bắt đầu thi" cho lượt mới.') ? {} : null,
      reopen_sv: () => { const p = prompt(`Mở lại bài của ${mssv}: bài về trạng thái đang làm (điểm hệ thống cũ được sao lưu rồi xoá). Cho làm thêm bao nhiêu phút?`, '10'); const n = Number(p); return p !== null && n > 0 ? { mssv, phut: n } : null; },
      xoa_sv: () => confirm(`XOÁ toàn bộ bài của ${mssv} ở phiếu này để làm lại từ đầu?\nBản sao lưu đầy đủ được ghi vào nhật ký hệ thống; số vi phạm và gắn máy cũng được xoá.`) ? { mssv } : null,
    }[op];
    if (op === 'cham_all' || op === 'email_all') return this.hauKy(op, btn, msg);
    const p = ask ? ask() : null; if (!p) return;
    btn.disabled = true;
    try {
      const r = await this.api.khtdThi(this.token, wsId, op, p);
      msg({ start: 'Đã bắt đầu giờ thi.', extend: `Đã cộng ${phut} phút cho cả lớp.`, extend_sv: `Đã cộng ${phut} phút cho ${mssv}.`,
        collect_all: `Đã thu ${r.collected.length} bài.`, collect_sv: r.note || `Đã thu bài của ${mssv} — bài khoá hẳn.`, unlock_sv: `Đã mở khoá cho ${mssv}.`, doi_may: `${mssv} đổi máy được — cho sinh viên đăng nhập trên máy mới.`, reopen_sv: `Đã mở lại bài của ${mssv} — nhắc sinh viên tải lại trang (F5) để làm tiếp.`, xoa_sv: `Đã xoá bài của ${mssv} — sinh viên tải lại trang (F5) để làm lại từ đầu.`, reset: 'Đã đặt lại giờ thi.' }[op]);
      this.startGsBoard(wsId);
      if (r.collected && r.collected.length) this.gradeCollected(r.collected, msg);
    } catch (err) { msg(err.message, true); btn.disabled = false; }
  }

  /* Sau giờ thi (mục 39f): chấm các bài đã nộp chưa chấm, hoặc gửi email kết quả các bài đã chốt điểm. */
  async hauKy(op, btn, msg) {
    const d = await this.api.khtdGsBoard(this.token, this.gsBoardWs);
    if (op === 'cham_all') {
      const ids = d.rows.filter((r) => r.status === 'SUBMITTED' && r.cham === 'chua').map((r) => r.subId);
      if (!ids.length || !confirm(`Chấm ${ids.length} bài theo rubric? Mỗi bài 10–30 giây — giữ trang mở. Sinh viên không thấy điểm cho tới khi thầy/cô duyệt và gửi email.`)) return;
      btn.disabled = true; return this.gradeCollected(ids, msg);
    }
    const rows = d.rows.filter((r) => r.status === 'SUBMITTED' && r.cham === 'chot' && !r.email);
    if (!rows.length || !confirm(`Gửi email kết quả (kèm phiếu đánh giá điểm PDF) cho ${rows.length} sinh viên đã chốt điểm?`)) return;
    btn.disabled = true;
    let ok = 0; const fail = [];
    for (let i = 0; i < rows.length; i++) {
      msg(`Đang gửi email ${i + 1}/${rows.length} (${rows[i].mssv})… giữ trang mở`);
      try { await this.api.khtdGuiEmailBai(this.token, rows[i].subId); ok++; } catch (e) { fail.push(rows[i].mssv + ': ' + e.message); }
    }
    msg(`Đã gửi ${ok}/${rows.length} email.` + (fail.length ? ' Chưa gửi được: ' + fail.join('; ') : ''), fail.length > 0);
    this.startGsBoard(this.gsBoardWs);
  }

  /* Chấm lần lượt các bài vừa thu (mỗi bài 10–30 giây); lỗi một bài không dừng cả lượt. */
  async gradeCollected(ids, msg) {
    let ok = 0; const fail = [];
    for (let i = 0; i < ids.length; i++) {
      msg(`Đang chấm bài vừa thu ${i + 1}/${ids.length}… (giữ trang này mở)`);
      try { await this.api.khtdRegrade(this.token, ids[i]); ok++; } catch (e) { fail.push(e.message); }
    }
    msg(`Đã chấm ${ok}/${ids.length} bài vừa thu.` + (fail.length ? ` ${fail.length} bài chưa chấm được — mở bài, bấm “Chấm lại”.` : ''), fail.length > 0);
    if (this.classId) this.loadClass();
  }

  async openCode() {
    const only = Number(window.KHTD_ONLY_NO || 0);
    if (only) {   // phòng thi: buổi thi theo ngày giờ hệ thống, không chọn buổi
      if (!this._onlyWs) return this.view.msg(`Lớp chưa có phiếu thi — bấm “Tạo phiếu thi” trước.`, 'err');
      try {
        const p = await this.api.khtdMoPhongThi(this.token, this._onlyWs);
        const info = await this.api.openAttendance(this.token, p.sessionId, { windowMinutes: p.windowMinutes, presentMinutes: p.windowMinutes });
        this.view.msg(`Đã mở phòng thi — mã vào phòng: ${info.code}. Chiếu QR cho sinh viên quét.`, 'ok');
        this.loadCode();
      } catch (err) { this.view.msg(err.message, 'err'); }
      return;
    }
    const sid = document.getElementById('code-session').value;
    if (!sid) return this.view.msg('Chọn buổi học để mở mã.', 'err');
    try {
      const info = await this.api.openAttendance(this.token, sid, {});
      this.view.msg('Đã mở mã vào lớp (đồng thời là mã điểm danh): ' + info.code, 'ok');
      this.loadCode();
    } catch (err) { this.view.msg(err.message, 'err'); }
  }

  async seed() {
    if (!this.classId) return this.view.msg('Chọn lớp trước.', 'err');
    try {
      const only = Number(window.KHTD_ONLY_NO || 0);
      const d = await this.api.khtdSeedWorksheets(this.token, this.classId, window.KHTD_BO || '', only || 0);
      if (only) {   // trang phòng thi: chỉ phiếu thi
        const c = d.created.length, u = (d.updated || []).length;
        this.view.msg(c ? `Đã tạo phiếu thi (phiếu ${only}, ở trạng thái ẩn — sinh viên chưa thấy cho tới khi bấm “Bắt đầu thi”).` : u ? `Đã cập nhật cấu hình phiếu thi ${only}.` : `Lớp đã có phiếu thi ${only}, cấu hình đã mới nhất.`, 'ok');
        return this.loadClass();
      }
      const up = d.updated || [];   // bộ Đ&KV: phiếu chưa có bài làm được cập nhật nội dung mới
      const parts = [];
      if (d.created.length) parts.push(`Đã tạo ${d.created.length} phiếu mặc định (phiếu số ${d.created.map((x) => x.no).join(', ')}).`);
      if (up.length) parts.push(`Đã cập nhật nội dung ${up.length} phiếu chưa có bài làm (phiếu số ${up.map((x) => x.no).join(', ')}).`);
      this.view.msg(parts.length ? parts.join(' ') : 'Lớp đã đủ các phiếu mặc định.', 'ok'); this.loadClass();
    }
    catch (err) { this.view.msg(err.message, 'err'); }
  }

  /* Đáp án bộ mẫu của phiếu luyện thi (mỗi dòng "số hiệu = tên"). */
  async saveExamKey(btn) {
    const card = btn.closest('[data-ws-card]'); const ta = card && card.querySelector('[data-exam-key]');
    if (!ta) return;
    try {
      const d = await this.api.khtdSetExamKey(this.token, btn.dataset.examKeySave, ta.value);
      let m = d.count ? `Đã lưu đáp án ${d.count} mẫu.` : 'Đã xoá đáp án bộ mẫu (chấm theo tên sinh viên ghi).';
      if (d.unknown && d.unknown.length) m += ' Không có trong danh mục mẫu (sẽ so đúng chữ): ' + d.unknown.join('; ');
      this.view.msg(m, d.unknown && d.unknown.length ? 'err' : 'ok');
    } catch (err) { this.view.msg(err.message, 'err'); }
  }

  async loadPractice(wsId) {
    try { this.view.renderPracticeBoard(await this.api.khtdPracticeBoard(this.token, wsId)); document.getElementById('lec-practice').scrollIntoView({ behavior: 'smooth' }); }
    catch (err) { this.view.msg(err.message, 'err'); }
  }

  async toggleWs(id, next) {
    try { await this.api.khtdSetWorksheetStatus(this.token, id, next, null); this.loadClass(); }
    catch (err) { this.view.msg(err.message, 'err'); }
  }

  /* Lưu "số lần nộp" + "điểm tính" của một phiếu (hai ô chọn trong thẻ phiếu). */
  async savePolicy(card) {
    const id = card.dataset.wsCard;
    const max = card.querySelector('[data-policy="max"]').value;
    const score = card.querySelector('[data-policy="score"]').value;
    try {
      const d = await this.api.khtdSetWorksheetPolicy(this.token, id, max, score);
      this.view.msg(`Đã lưu: ${Number(d.maxAttempts) === 0 ? 'không giới hạn số lần' : d.maxAttempts + ' lần nộp'}, điểm tính ${d.scorePolicy === 'LAST' ? 'lần cuối' : 'cao nhất'}.`, 'ok');
      this.loadClass();
    } catch (err) { this.view.msg(err.message, 'err'); this.loadClass(); }
  }

  /* Cấp thêm 1 lượt làm lại cho sinh viên của bài nộp (vd bấm nhầm nộp). */
  async grantRetake(submissionId) {
    if (!confirm('Cấp thêm 1 lượt làm lại cho sinh viên này? Bài lần trước được giữ; sinh viên vào phiếu, bấm "Làm lại" để sửa và nộp lần mới.')) return;
    try {
      const d = await this.api.khtdGrantRetake(this.token, submissionId);
      let m = `Đã cấp thêm 1 lượt cho ${d.fullName} (${d.mssv}) — phiếu ${d.no}: đã nộp ${d.used}/${d.allowed}, còn ${d.remaining} lượt.`;
      if (!d.worksheetOpen) m += ' Lưu ý: phiếu đang ĐÓNG — bấm "Mở" để sinh viên làm được.';
      this.view.msg(m, d.worksheetOpen ? 'ok' : 'err');
      this.loadClass();
      if (!document.getElementById('sub-detail').classList.contains('hidden')) this.openSubmission(document.getElementById('sub-detail').dataset.sub);
    } catch (err) { this.view.msg(err.message, 'err'); }
  }

  async openSubmission(id, live) {
    clearTimeout(this._xemTimer);
    try {
      const row = await this.api.khtdLecturerSubmission(this.token, id);
      const box = document.getElementById('sub-detail');
      if (live && (box.classList.contains('hidden') || box.dataset.sub !== id)) return;   // GV đã đóng / mở bài khác
      this.view.renderSubmission(row, !!live);
      if (!live) box.scrollIntoView({ behavior: 'smooth' });
      // Bài đang làm (nháp): xem trực tiếp, tự tải lại 10 giây/lần tới khi SV nộp hoặc GV đóng khung.
      if (row.Status === 'DRAFT') this._xemTimer = setTimeout(() => this.openSubmission(id, true), 10000);
    }
    catch (err) { if (!live) this.view.msg(err.message, 'err'); else this._xemTimer = setTimeout(() => this.openSubmission(id, true), 15000); }
  }

  async grade() {
    const id = document.getElementById('sub-detail').dataset.sub;
    const score = parseFloat(document.getElementById('grade-score').value);
    const note = document.getElementById('grade-note').value;
    const mail = document.getElementById('grade-mail').checked;
    try {
      const d = await this.api.khtdLecturerGrade(this.token, id, score, note, mail);
      let m = `Đã duyệt ${d.finalScore}/10`;
      if (d.emailSent) m += ` và gửi email cho sinh viên${d.pdfName ? ' kèm ' + d.pdfName : ''}.`;
      else if (mail) m += '. Chưa gửi được email (kiểm tra cấu hình SMTP hoặc email sinh viên).';
      else m += '.';
      if (d.pdfError) m += ' Không tạo được PDF: ' + d.pdfError;
      this.view.msg(m, d.pdfError || (mail && !d.emailSent) ? 'err' : 'ok');
      document.getElementById('sub-detail').classList.add('hidden'); this.loadClass();
    } catch (err) { this.view.msg(err.message, 'err'); }
  }

  async aiTest() {
    const box = document.getElementById('ai-test');
    const btn = document.getElementById('btn-aitest');
    btn.disabled = true; btn.textContent = 'Đang kiểm tra…';
    box.classList.remove('hidden'); box.textContent = 'Đang hỏi Google…';
    try {
      const d = await this.api.khtdAiTest(this.token, true);
      box.textContent = JSON.stringify(d, null, 2);
      this.view.msg(d.ket_luan || 'Đã kiểm tra.', d.goi_thu && d.goi_thu.ok ? 'ok' : 'err');
    } catch (err) { box.textContent = 'Lỗi: ' + err.message; this.view.msg(err.message, 'err'); }
    finally { btn.disabled = false; btn.textContent = 'Kiểm tra hệ thống chấm điểm'; }
  }

  async regrade() {
    const id = document.getElementById('sub-detail').dataset.sub;
    const btn = document.getElementById('btn-regrade'); btn.disabled = true; btn.textContent = 'Đang chấm…';
    try { await this.api.khtdRegrade(this.token, id); this.view.msg('Hệ thống đã chấm lại.', 'ok'); await this.openSubmission(id); this.loadClass(); }
    catch (err) { this.view.msg(err.message, 'err'); }
    finally { btn.disabled = false; btn.textContent = 'Chấm lại bằng hệ thống'; }
  }

  async exportCsv() {
    if (!this.classId) return this.view.msg('Chọn lớp trước.', 'err');
    try {
      const d = await this.api.khtdExportCsv(this.token, this.classId);
      const cols = []; d.rows.forEach((r) => Object.keys(r).forEach((k) => { if (!cols.includes(k)) cols.push(k); }));
      if (!cols.length) cols.push('MSSV', 'HoTen');
      const csv = [cols.join(',')].concat(d.rows.map((r) => cols.map((c) => '"' + String(r[c] == null ? '' : r[c]).replace(/"/g, '""') + '"').join(','))).join('\r\n');
      const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8' })); a.download = `khtd_phieu_${this.classId}.csv`; a.click();
    } catch (err) { this.view.msg(err.message, 'err'); }
  }
}
