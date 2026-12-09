/* js/views/UserAdminView.js — Tab "Giảng viên" của trang quản trị: chỉ đụng DOM, không gọi API.
 * Mật khẩu chỉ nằm trong ô nhập và hộp kết quả; không ghi vào storage, không console.log. */

class UserAdminView {

  constructor() {
    const $ = id => document.getElementById(id);
    this.el = {
      table: $('user-table'), count: $('user-count'), newBtn: $('user-new-btn'),
      form: $('user-form'), formTitle: $('user-form-title'), cancelBtn: $('user-cancel-btn'),
      act: $('user-act-form'), actTitle: $('user-act-title'), actNote: $('user-act-note'),
      actSubmit: $('user-act-submit'), actCancel: $('user-act-cancel'),
      result: $('user-result'), resUser: $('user-result-username'), resPw: $('user-result-password'),
      resCopy: $('user-result-copy'), resClose: $('user-result-close')
    };
    this.users = [];
    if (this.el.resClose) this.el.resClose.addEventListener('click', () => this.hideResult());
    if (this.el.resCopy) this.el.resCopy.addEventListener('click', () => this._copyResult());
    if (this.el.cancelBtn) this.el.cancelBtn.addEventListener('click', () => this.hideForm());
    if (this.el.actCancel) this.el.actCancel.addEventListener('click', () => this.hideAct());
    if (this.el.newBtn) this.el.newBtn.addEventListener('click', () => this.showForm(null));
  }

  get ready() { return !!this.el.table; }

  _esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])); }
  _data(form) { const o = {}; new FormData(form).forEach((v, k) => { o[k] = typeof v === 'string' ? v : ''; }); return o; }
  _clearSecrets(form) { ['newPassword', 'confirmPassword'].forEach(n => { if (form.elements[n]) form.elements[n].value = ''; }); }

  /* ---- Sự kiện (controller gắn) ---- */
  onSubmit(h) { this.el.form.addEventListener('submit', ev => { ev.preventDefault(); h(this._data(this.el.form)); }); }
  onActSubmit(h) { this.el.act.addEventListener('submit', ev => { ev.preventDefault(); h(this._data(this.el.act)); }); }
  onRowAction(h) {
    this.el.table.addEventListener('click', ev => {
      const b = ev.target.closest('[data-u-act]');
      if (b) h(b.dataset.uAct, b.dataset.id);
    });
  }

  /* ---- Bảng ---- */
  render(rows) {
    this.users = rows || [];
    const active = this.users.filter(u => u.Status === 'ACTIVE').length;
    this.el.count.textContent = '(' + active + ' đang hoạt động / ' + this.users.length + ')';
    if (!this.users.length) { this.el.table.innerHTML = '<tr><td colspan="5" class="px-2 py-3 text-slate-500">Chưa có tài khoản.</td></tr>'; return; }
    const btn = (act, id, label, cls) => '<button type="button" data-u-act="' + act + '" data-id="' + this._esc(id) + '" class="' + cls + ' hover:underline">' + label + '</button>';
    this.el.table.innerHTML = this.users.map(u => {
      const on = u.Status === 'ACTIVE';
      const role = u.Role === 'ADMIN'
        ? '<span class="rounded bg-blue-50 px-2 py-0.5 text-xs text-blue-800">Quản trị</span>'
        : '<span class="rounded bg-slate-100 px-2 py-0.5 text-xs text-slate-700">Giảng viên</span>';
      const st = on
        ? '<span class="rounded bg-emerald-50 px-2 py-0.5 text-xs text-emerald-800">Hoạt động</span>'
        : '<span class="rounded bg-slate-100 px-2 py-0.5 text-xs text-slate-600">Đã khoá</span>';
      const acts = [btn('edit', u.UserID, 'Sửa', 'text-blue-700')];
      if (!u.IsSelf) {
        acts.push(btn('reset', u.UserID, 'Đặt lại MK', 'text-amber-700'));
        acts.push(on ? btn('lock', u.UserID, 'Khoá', 'text-red-700') : btn('unlock', u.UserID, 'Mở khoá', 'text-emerald-700'));
      }
      return '<tr class="border-t border-slate-100' + (on ? '' : ' opacity-60') + '">' +
        '<td class="px-2 py-2 font-medium">' + this._esc(u.FullName) + (u.IsSelf ? ' <span class="text-xs text-slate-500">(thầy/cô)</span>' : '') +
          (u.Email ? '<br><span class="text-xs text-slate-500">' + this._esc(u.Email) + '</span>' : '') + '</td>' +
        '<td class="px-2 py-2 font-mono text-xs">' + this._esc(u.Username) + '</td>' +
        '<td class="px-2 py-2">' + role + '</td><td class="px-2 py-2">' + st + '</td>' +
        '<td class="px-2 py-2 text-right whitespace-nowrap space-x-2">' + acts.join('') + '</td></tr>';
    }).join('');
  }

  find(id) { return this.users.find(u => u.UserID === id); }

  /* ---- Form thêm / sửa ---- */
  showForm(u) {
    const f = this.el.form;
    this.hideAct();
    f.reset();
    this.el.formTitle.textContent = u ? 'Sửa tài khoản ' + u.Username : 'Giảng viên mới';
    f.elements.userId.value = u ? u.UserID : '';
    f.elements.username.value = u ? u.Username : '';
    f.elements.username.readOnly = !!u;
    f.elements.username.classList.toggle('bg-slate-100', !!u);
    f.elements.fullName.value = u ? u.FullName : '';
    f.elements.email.value = u && u.Email ? u.Email : '';
    f.elements.role.value = u ? u.Role : 'LECTURER';
    f.elements.role.disabled = !!(u && u.IsSelf);   // không tự đổi vai trò của mình (server cũng chặn)
    f.querySelectorAll('[data-create-only]').forEach(n => { n.hidden = !!u; });
    f.hidden = false;
    (u ? f.elements.fullName : f.elements.username).focus();
  }
  hideForm() { this._clearSecrets(this.el.form); this.el.form.hidden = true; }

  /* ---- Hộp đặt lại mật khẩu / khoá / mở khoá ---- */
  showAct(kind, u) {
    const f = this.el.act;
    this.hideForm();
    f.reset();
    f.elements.userId.value = u.UserID;
    f.elements.kind.value = kind;
    f.elements.status.value = kind === 'lock' ? 'INACTIVE' : 'ACTIVE';
    const who = u.FullName + ' (' + u.Username + ')';
    const cfg = {
      reset:  ['Đặt lại mật khẩu', 'Đặt mật khẩu mới cho ' + who + '. Người này bị đăng xuất ngay trên mọi máy.', 'bg-amber-600 hover:bg-amber-700', 'Đặt lại'],
      lock:   ['Khoá tài khoản', 'Khoá ' + who + ': không đăng nhập được nữa, bị đăng xuất ngay. Lớp, điểm danh, điểm vẫn giữ nguyên.', 'bg-red-700 hover:bg-red-800', 'Khoá'],
      unlock: ['Mở khoá tài khoản', 'Cho ' + who + ' đăng nhập lại bằng mật khẩu cũ (quên thì đặt lại mật khẩu).', 'bg-emerald-700 hover:bg-emerald-800', 'Mở khoá']
    }[kind];
    this.el.actTitle.textContent = cfg[0];
    this.el.actNote.textContent = cfg[1];
    this.el.actSubmit.className = 'rounded-lg px-4 py-2 font-semibold text-white ' + cfg[2];
    this.el.actSubmit.textContent = cfg[3];
    f.querySelectorAll('[data-reset-only]').forEach(n => { n.hidden = kind !== 'reset'; });
    f.hidden = false;
    (kind === 'reset' ? f.elements.newPassword : f.elements.confirmPassword).focus();
  }
  hideAct() { this._clearSecrets(this.el.act); this.el.act.hidden = true; }

  /* ---- Hộp kết quả: mật khẩu hiện một lần ---- */
  showResult(username, password) {
    this.el.resUser.textContent = username;
    this.el.resPw.textContent = password;
    this.el.result.hidden = false;
    this.el.result.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }
  hideResult() { this.el.resUser.textContent = ''; this.el.resPw.textContent = ''; this.el.result.hidden = true; }
  _copyResult() {
    const t = 'Tên đăng nhập: ' + this.el.resUser.textContent + '\nMật khẩu: ' + this.el.resPw.textContent +
      '\nĐăng nhập tại: ' + location.origin + '/pages/lecturer.html';
    const done = () => { this.el.resCopy.textContent = 'Đã chép ✓'; setTimeout(() => { this.el.resCopy.textContent = 'Chép cả hai'; }, 2000); };
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(t).then(done, () => {});
  }

  /** Đăng xuất: xoá sạch mọi thứ nhạy cảm còn trên màn hình. */
  reset() { this.hideForm(); this.hideAct(); this.hideResult(); this.users = []; if (this.el.table) this.el.table.innerHTML = ''; }
}
