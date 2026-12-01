/* js/models/CheckinAudit.js — Xếp loại lượt điểm danh so với giờ chuẩn (tab "Đối chiếu giờ", admin.html).
 *
 * Thuần logic, không đụng DOM/API → chạy được cả trong Node để kiểm thử
 * (tools/test_checkin_audit.js). Dữ liệu vào là phản hồi của adminCheckinAudit
 * (api/lib/checkin_audit.php, docs/04-API-PHP.md mục 43).
 *
 * Mốc chuẩn (opts.basis):
 *   'schedule' — giờ bắt đầu buổi theo lịch (Buổi học: Ngày + Bắt đầu) + ngưỡng trễ opts.lateMin phút.
 *                Buổi chưa có ngày/giờ trong lịch → tự dùng mốc mở mã.
 *   'key'      — mốc giảng viên đặt khi mở mã điểm danh: giờ mở mã và "trễ sau" (LateAfter).
 */

const CheckinAudit = {

  STATUS_LABEL: { PRESENT: 'Có mặt', LATE: 'Trễ', ABSENT: 'Vắng', EXCUSED: 'Vắng có phép' },

  VERDICT_LABEL: {
    ONTIME: 'Đúng giờ', LATE: 'Trễ', AFTER: 'Sau giờ học', ABSENT: 'Vắng', EXCUSED: 'Vắng có phép',
    MANUAL: 'Điểm danh tay', NOREF: 'Chưa có giờ chuẩn'
  },

  /** 'YYYY-MM-DD' + 'HH:MM[:SS]' hoặc 'YYYY-MM-DDTHH:MM[:SS]' → số giây (giờ VN, không phụ thuộc múi giờ máy). */
  toSec(stamp) {
    const m = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{1,2}):(\d{2})(?::(\d{2}))?/.exec(String(stamp || ''));
    if (!m) return null;
    return Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +(m[6] || 0)) / 1000;
  },

  hhmm(stamp) {
    const m = /[T ](\d{1,2}:\d{2}(?::\d{2})?)/.exec(String(stamp || ''));
    return m ? m[1] : '';
  },

  /** Mã mở cho buổi chứa giờ t; không có thì mã mở sớm nhất. */
  _pickKey(keys, t) {
    if (!keys || !keys.length) return null;
    if (t != null) {
      const hit = keys.find(k => { const a = this.toSec(k.start), b = this.toSec(k.end); return a != null && b != null && t >= a && t <= b; });
      if (hit) return hit;
    }
    return keys[0];
  },

  /** Mốc chuẩn của một buổi cho một lượt điểm danh: { ref, lateCut, end, label, source } (giây). */
  reference(session, t, opts) {
    const lateMin = Math.max(0, Number(opts.lateMin) || 0);
    const end = (session.date && session.endTime) ? this.toSec(session.date + 'T' + session.endTime) : null;
    if (opts.basis !== 'key' && session.date && session.startTime) {
      const ref = this.toSec(session.date + 'T' + session.startTime);
      if (ref != null) {
        return { ref, lateCut: ref + lateMin * 60, end, source: 'schedule',
          label: session.startTime + (lateMin ? ' (+' + lateMin + "')" : '') };
      }
    }
    const k = this._pickKey(session.keys, t);
    if (k) {
      const ref = this.toSec(k.start), lateCut = this.toSec(k.lateAfter);
      if (ref != null && lateCut != null) {
        return { ref, lateCut, end, source: 'key', label: 'mở mã ' + this.hhmm(k.start) + ', trễ sau ' + this.hhmm(k.lateAfter) };
      }
    }
    return null;
  },

  /** Xếp loại một dòng. Trả bản sao dòng kèm verdict, deltaMin, flags, suspect ('', 'mid', 'high'). */
  classifyRow(row, session, opts) {
    const out = Object.assign({}, row);
    const t = this.toSec(row.checkInTime);
    const ref = this.reference(session, t, opts);
    out.refLabel = ref ? ref.label : '';
    out.deltaMin = null;
    out.flags = [];

    if (!row.status || row.status === 'ABSENT') out.verdict = 'ABSENT';
    else if (row.status === 'EXCUSED') out.verdict = 'EXCUSED';
    else if (t == null) out.verdict = 'MANUAL';
    else if (!ref) out.verdict = 'NOREF';
    else {
      out.deltaMin = Math.round((t - ref.ref) / 60);
      if (ref.end != null && t > ref.end) out.verdict = 'AFTER';
      else if (t > ref.lateCut) out.verdict = 'LATE';
      else out.verdict = 'ONTIME';
      const early = Number(opts.earlyMin) || 0;
      if (early > 0 && t < ref.ref - early * 60) {
        out.flags.push({ level: 'mid', text: 'Quá sớm ' + Math.round((ref.ref - t) / 60) + ' phút trước giờ chuẩn' });
      }
    }
    out.verdictLabel = this.VERDICT_LABEL[out.verdict];
    if (out.verdict === 'LATE' && out.deltaMin != null) out.verdictLabel = 'Trễ ' + out.deltaMin + ' phút';
    if (out.verdict === 'MANUAL') out.verdictLabel = 'Điểm danh tay (' + (this.STATUS_LABEL[row.status] || row.status) + ')';
    out.statusLabel = this.STATUS_LABEL[row.status] || '— không có —';
    // Hệ thống ghi khác với kết quả đối chiếu (vd hệ thống "Có mặt" nhưng theo lịch là trễ)
    out.mismatch = (row.status === 'PRESENT' && (out.verdict === 'LATE' || out.verdict === 'AFTER')) ||
                   (row.status === 'LATE' && out.verdict === 'ONTIME');

    // ---- Cờ nghi gian lận ----
    const f = out.flags;
    if (row.sharedWith && row.sharedWith.length) f.push({ level: 'high', text: 'Cùng thiết bị với ' + row.sharedWith.join(', ') });
    if (row.gpsFlag === 'OUT_OF_RANGE') f.push({ level: 'high', text: 'Ngoài phạm vi lớp' + (row.distanceM != null ? ' (' + Math.round(row.distanceM) + ' m)' : '') });
    if (row.gpsFlag === 'NO_GPS') f.push({ level: 'mid', text: 'Không gửi vị trí GPS' });
    if (row.gpsFlag === 'LOW_ACCURACY') f.push({ level: 'mid', text: 'GPS kém chính xác' + (row.gpsAccuracy != null ? ' (±' + Math.round(row.gpsAccuracy) + ' m)' : '') });
    const note = String(row.note || '');
    if (/thiết bị khác lần đầu/.test(note)) f.push({ level: 'high', text: 'Gửi lại từ thiết bị khác' });
    const resend = (note.match(/Gửi lại lúc/g) || []).length;
    if (resend) f.push({ level: 'mid', text: 'Gửi lại ' + resend + ' lần' });
    if (t != null && !row.device) f.push({ level: 'mid', text: 'Không có mã thiết bị' });
    if (t != null && session.date && String(row.checkInTime).slice(0, 10) !== session.date) {
      f.push({ level: 'mid', text: 'Điểm danh ngày ' + String(row.checkInTime).slice(0, 10) + ', khác ngày học' });
    }
    if (!row.enrolled) f.push({ level: 'mid', text: 'Không còn trong danh sách lớp' });

    out.suspect = f.some(x => x.level === 'high') ? 'high' : (f.length ? 'mid' : '');
    return out;
  },

  /** Xếp loại toàn bộ phản hồi API. */
  classify(data, opts) {
    const sessions = {};
    (data.sessions || []).forEach(s => { sessions[s.sessionId] = s; });
    const order = {};
    (data.sessions || []).forEach((s, i) => { order[s.sessionId] = i; });
    const rows = (data.rows || []).map(r => {
      const s = sessions[r.sessionId] || { keys: [] };
      const c = this.classifyRow(r, s, opts);
      c.sessionNo = s.sessionNo; c.sessionDate = s.date; c.classCode = s.classCode;
      return c;
    });
    rows.sort((a, b) => (order[a.sessionId] - order[b.sessionId]) ||
      String(a.checkInTime || '9').localeCompare(String(b.checkInTime || '9')) || a.mssv.localeCompare(b.mssv));
    return rows;
  },

  /** Đếm theo kết quả. */
  summary(rows) {
    const c = { total: rows.length, ONTIME: 0, LATE: 0, AFTER: 0, ABSENT: 0, EXCUSED: 0, MANUAL: 0, NOREF: 0, suspect: 0, high: 0, mismatch: 0 };
    rows.forEach(r => {
      c[r.verdict]++;
      if (r.suspect) c.suspect++;
      if (r.suspect === 'high') c.high++;
      if (r.mismatch) c.mismatch++;
    });
    return c;
  },

  /** Tổng hợp theo sinh viên (khi xem nhiều buổi). */
  byStudent(rows) {
    const map = {};
    rows.forEach(r => {
      const k = r.classCode + '|' + r.mssv;
      const s = map[k] || (map[k] = { mssv: r.mssv, fullName: r.fullName, classCode: r.classCode, sessions: 0,
        ONTIME: 0, LATE: 0, AFTER: 0, ABSENT: 0, EXCUSED: 0, MANUAL: 0, NOREF: 0, lateMin: 0, suspect: 0, high: 0, notes: [] });
      s.sessions++;
      s[r.verdict]++;
      if (r.verdict === 'LATE' && r.deltaMin > 0) s.lateMin += r.deltaMin;
      if (r.suspect) { s.suspect++; s.notes.push('B' + r.sessionNo + ': ' + r.flags.map(f => f.text).join('; ')); }
      if (r.suspect === 'high') s.high++;
    });
    return Object.values(map).sort((a, b) => (b.high - a.high) || (b.suspect - a.suspect) || a.mssv.localeCompare(b.mssv));
  },

  /** Chuỗi CSV (UTF-8 có BOM để Excel đọc đúng tiếng Việt). */
  toCsv(rows, mode) {
    const q = v => { const s = String(v == null ? '' : v); return /[",\n;]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s; };
    let head, lines;
    if (mode === 'student') {
      head = ['Lớp', 'MSSV', 'Họ tên', 'Số buổi', 'Đúng giờ', 'Trễ', 'Tổng phút trễ', 'Sau giờ học', 'Vắng', 'Có phép', 'Điểm danh tay', 'Lượt nghi vấn', 'Nghi vấn mức cao', 'Chi tiết nghi vấn'];
      lines = rows.map(s => [s.classCode, s.mssv, s.fullName, s.sessions, s.ONTIME, s.LATE, s.lateMin, s.AFTER, s.ABSENT, s.EXCUSED, s.MANUAL, s.suspect, s.high, s.notes.join(' | ')]);
    } else {
      head = ['Lớp', 'Buổi', 'Ngày học', 'MSSV', 'Họ tên', 'Giờ chuẩn', 'Giờ điểm danh', 'Lệch (phút)', 'Đánh giá', 'Hệ thống ghi', 'Mức nghi vấn', 'Nghi vấn', 'Thiết bị', 'IP', 'Khoảng cách (m)', 'Ghi chú hệ thống'];
      lines = rows.map(r => [r.classCode, r.sessionNo, r.sessionDate, r.mssv, r.fullName, r.refLabel, String(r.checkInTime || '').replace('T', ' '),
        r.deltaMin == null ? '' : r.deltaMin, r.verdictLabel, r.statusLabel, r.suspect === 'high' ? 'Cao' : (r.suspect ? 'Cần xem' : ''),
        r.flags.map(f => f.text).join('; '), [r.deviceType, r.os, r.browser].filter(Boolean).join(' / '), r.ip,
        r.distanceM == null ? '' : Math.round(r.distanceM), r.note]);
    }
    return '﻿' + [head].concat(lines).map(l => l.map(q).join(',')).join('\r\n');
  }
};

if (typeof module !== 'undefined') module.exports = CheckinAudit;
