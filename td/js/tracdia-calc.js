/**
 * td/js/tracdia-calc.js — Thư viện tính toán Thực tập Trắc địa (dùng trên td/tinh-toan.html và kiểm thử Node).
 * Góc nhập theo độ-phút-giây dạng chuỗi "125 30 15", "125°30'15\"" hoặc "125-30-15"; mọi hàm trả số (độ thập phân, m, mm).
 * Không phụ thuộc thư viện ngoài. Kiểm thử: node tools/td/test-tracdia-calc.js
 */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory();
  else root.TracDia = factory();
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  /** Chuỗi độ-phút-giây → độ thập phân. Chấp nhận số thập phân thuần ("125.5"). Trả NaN nếu không đọc được. */
  function dms(s) {
    if (typeof s === 'number') return s;
    s = String(s == null ? '' : s).trim().replace(/,/g, '.');
    if (!s) return NaN;
    var neg = /^-/.test(s);
    var parts = s.replace(/^[-+]/, '').split(/[^0-9.]+/).filter(Boolean).map(Number);
    if (!parts.length || parts.some(isNaN)) return NaN;
    if (parts.length === 1) return neg ? -parts[0] : parts[0];
    var d = parts[0], m = parts[1] || 0, sec = parts[2] || 0;
    if (m >= 60 || sec >= 60) return NaN;
    var v = d + m / 60 + sec / 3600;
    return neg ? -v : v;
  }

  /** Độ thập phân → chuỗi "D°MM'SS\"" (làm tròn giây theo dp chữ số). */
  function toDms(deg, dp) {
    if (!isFinite(deg)) return '';
    dp = dp == null ? 0 : dp;
    var neg = deg < 0; deg = Math.abs(deg);
    var f = Math.pow(10, dp);
    var totalSec = Math.round(deg * 3600 * f) / f;
    var d = Math.floor(totalSec / 3600);
    var m = Math.floor((totalSec - d * 3600) / 60);
    var s = totalSec - d * 3600 - m * 60;
    var ss = s.toFixed(dp); if (dp === 0 && s < 10) ss = '0' + ss; else if (dp > 0 && s < 10) ss = '0' + ss;
    return (neg ? '-' : '') + d + '°' + (m < 10 ? '0' : '') + m + "'" + ss + '"';
  }

  /** Đưa góc về [0, 360). */
  function norm360(a) { a = a % 360; if (a < 0) a += 360; return (360 - a) < 1e-9 ? 0 : a; }
  /** Đưa hiệu góc về (-180, 180]. */
  function norm180(a) { a = norm360(a); return a > 180 ? a - 360 : a; }

  /**
   * Đo góc bằng một lần đo đủ (thuận kính T, đảo kính P) tới một hướng.
   * 2C = T − (P ± 180°), lấy về (−180°, 180°]; hướng TB = T − C = T − 2C/2 (đúng cả khi số đọc vắt qua 0°/360°).
   */
  function huongTB(T, P) {
    var t = dms(T), p = dms(P);
    if (!isFinite(t) || !isFinite(p)) return null;
    var c2 = norm180(t - (p + 180));
    return { c2: c2, c2Giay: c2 * 3600, tb: norm360(t - c2 / 2) };
  }

  /** Góc bằng β từ hướng A (trái) sang hướng B (phải): β = hướng B − hướng A, trong [0, 360). */
  function gocBang(huongA, huongB) { return norm360(dms(huongB) - dms(huongA)); }

  /**
   * Góc đứng với máy bàn độ đứng ghi thiên đỉnh (Z = 0° ở thiên đỉnh, phổ biến ở máy điện tử).
   * MO (sai số chỉ tiêu) = (T + P − 360°)/2;  góc thiên đỉnh đúng Z = (T − P + 360°)/2;  góc đứng V = 90° − Z.
   */
  function gocDung(T, P) {
    var t = dms(T), p = dms(P);
    if (!isFinite(t) || !isFinite(p)) return null;
    var mo = norm180(t + p - 360) / 2;
    var z = (t - p + 360) / 2;
    return { mo: mo, moGiay: mo * 3600, z: z, v: 90 - z };
  }

  /**
   * Đo khoảng cách bằng chỉ lượng cự: n = (chỉ trên − chỉ dưới) [mm → m], S = K·n·cos²V (K = 100);
   * kiểm tra chỉ giữa ≈ (trên + dưới)/2. Số đọc mia nhập bằng mm.
   */
  function luongCu(tren, giua, duoi, V, K) {
    K = K || 100;
    var a = +tren, b = +giua, c = +duoi, v = dms(V == null || V === '' ? 0 : V);
    if (![a, b, c, v].every(isFinite)) return null;
    var n = Math.abs(a - c) / 1000;
    var vr = v * Math.PI / 180;
    var S = K * n * Math.cos(vr) * Math.cos(vr);
    return { n: n, S: S, lechChiGiua: b - (a + c) / 2 };
  }

  /** Chênh cao lượng giác: h = S·tanV + i − l (S ngang, i chiều cao máy, l chỉ giữa; đơn vị m). */
  function chenhCaoLuongGiac(S, V, i, l) {
    var v = dms(V) * Math.PI / 180;
    return +S * Math.tan(v) + (+i) - (+l);
  }

  /** Sai số tương đối giữa hai lần đo khoảng cách: 1/T với T = S_tb / |ΔS|. */
  function saiSoTuongDoi(S1, S2) {
    var d = Math.abs(S1 - S2), tb = (S1 + S2) / 2;
    return { delta: d, T: d > 0 ? tb / d : Infinity };
  }

  /** Chênh cao một trạm đo cao hình học từ giữa: h = a(sau) − b(trước), mm. */
  function chenhCaoTram(sau, truoc) { return (+sau) - (+truoc); }

  /** Sai số khép cho phép tuyến thủy chuẩn: fcp = k·√L (L km) hoặc k·√n (n trạm). Mặc định k = 50 mm, theo L. */
  function fhChoPhep(L, opt) {
    opt = opt || {};
    if (opt.theoTram) return (opt.k || 10) * Math.sqrt(+L);
    return (opt.k || 50) * Math.sqrt(+L);
  }

  /**
   * Bình sai tuyến thủy chuẩn khép kín (hoặc phù hợp nếu cho Hcuoi): phân phối −fh theo tỷ lệ chiều dài (hoặc số trạm).
   * @param {number[]} h  chênh cao đo từng đoạn (mm)
   * @param {number[]} w  trọng số phân phối (chiều dài đoạn m, hoặc số trạm); bỏ trống = chia đều
   * @param {number} H0  độ cao điểm đầu (m)
   * @param {number} [Hcuoi] độ cao điểm cuối đã biết (m) — bỏ trống = tuyến khép kín
   * @param {number} [fcp] sai số khép cho phép (mm) để đánh giá
   */
  function binhSaiTuyen(h, w, H0, Hcuoi, fcp) {
    h = h.map(Number);
    w = (w && w.length === h.length) ? w.map(Number) : h.map(function () { return 1; });
    var sumH = h.reduce(function (s, x) { return s + x; }, 0);
    var ly = (Hcuoi == null || Hcuoi === '') ? 0 : (Hcuoi - H0) * 1000;
    var fh = sumH - ly;
    var sumW = w.reduce(function (s, x) { return s + x; }, 0);
    // Số hiệu chỉnh làm tròn mm, phần dư dồn vào đoạn dài nhất để Σv = −fh đúng tuyệt đối.
    var v = w.map(function (x) { return Math.round(-fh * x / sumW); });
    var du = Math.round(-fh) - v.reduce(function (s, x) { return s + x; }, 0);
    if (du !== 0) { var iMax = w.indexOf(Math.max.apply(null, w)); v[iMax] += du; }
    var H = [Number(H0)], hc = [];
    h.forEach(function (x, i) { hc.push(x + v[i]); H.push(H[i] + (x + v[i]) / 1000); });
    return { fh: fh, sumV: v.reduce(function (s, x) { return s + x; }, 0), v: v, hc: hc, H: H,
             dat: fcp == null ? null : Math.abs(fh) <= fcp };
  }

  /** Trung bình cộng và độ lệch lớn nhất giữa các lần đo. */
  function trungBinh(arr) {
    var a = arr.map(Number).filter(isFinite);
    if (!a.length) return null;
    var tb = a.reduce(function (s, x) { return s + x; }, 0) / a.length;
    return { tb: tb, lechMax: Math.max.apply(null, a) - Math.min.apply(null, a) };
  }

  return { dms: dms, toDms: toDms, norm360: norm360, norm180: norm180, huongTB: huongTB, gocBang: gocBang,
           gocDung: gocDung, luongCu: luongCu, chenhCaoLuongGiac: chenhCaoLuongGiac, saiSoTuongDoi: saiSoTuongDoi,
           chenhCaoTram: chenhCaoTram, fhChoPhep: fhChoPhep, binhSaiTuyen: binhSaiTuyen, trungBinh: trungBinh };
});
