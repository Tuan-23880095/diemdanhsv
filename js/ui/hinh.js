/*! hinh.js — vẽ hình cho đề thi online từ mô tả dạng chữ / code / gói nhị phân.
 *  ThS. Đinh Quốc Tuấn · 2026 · không phụ thuộc thư viện (TikZ, JSXGraph tải khi cần).
 *
 *  Cách nhúng hình trong nội dung câu hỏi (chuỗi chữ, JSON, CSV đều được):
 *    [[hinh hh]] ...mô tả HH... [[/hinh]]      ngôn ngữ hình học gọn (mặc định)
 *    [[hinh svg]] <svg ...>...</svg> [[/hinh]]  SVG có sẵn (matplotlib, d2, TikZ→dvisvgm, StarVector…)
 *    [[hinh jsx]] {...JSON JSXGraph...} [[/hinh]] hình tương tác
 *    [[hinh tikz]] \begin{tikzpicture}...\end{tikzpicture} [[/hinh]]  dịch trên trình duyệt bằng TikZJax
 *    [[hinh anh]] data:image/webp;base64,... [[/hinh]]  ảnh raster (ComfyUI, ảnh chụp)
 *    [[hinh z]] <base64url> [[/hinh]]  gói nhị phân: deflate-raw của "loai\nnoi-dung" — gọn, an toàn khi nằm trong CSV
 *  Hoặc trong HTML:  <script type="text/hinh" data-loai="hh"> ... <\/script>
 *
 *  API:  Hinh.chen(el, chuoi)  → ghi chữ + hình vào el (trả Promise)
 *        Hinh.quet(root)        → thay mọi <script type="text/hinh">
 *        Hinh.ve(loai, noiDung) → Promise<HTMLElement>
 *        Hinh.goi(loai, noiDung)→ Promise<string token [[hinh z]]…>
 */
(function (G) {
  'use strict';
  var NS = 'http://www.w3.org/2000/svg';
  var MAU = { den: '#1f2937', do: '#c0392b', xanh: '#1d6fb8', luc: '#2e7d32', cam: '#d97706', tim: '#7b3fa0', xam: '#8a94a0' };
  var TOKEN = /\[\[hinh(?:\s+([a-z]+))?\s*\]\]([\s\S]*?)\[\[\/hinh\]\]/g;

  /* ---------- tiện ích ---------- */
  function tao(tag, at, cha) {
    var e = document.createElementNS(NS, tag);
    for (var k in at) if (at[k] !== undefined && at[k] !== null) e.setAttribute(k, at[k]);
    if (cha) cha.appendChild(e);
    return e;
  }
  function loiHinh(msg) {
    var d = document.createElement('div');
    d.className = 'hinh-loi';
    d.style.cssText = 'border:1px dashed #c0392b;color:#c0392b;padding:6px 8px;font:13px system-ui;border-radius:6px;display:inline-block';
    d.textContent = '⚠ Không vẽ được hình: ' + msg;
    return d;
  }
  function b64urlToBytes(s) {
    s = s.replace(/\s+/g, '').replace(/-/g, '+').replace(/_/g, '/');
    while (s.length % 4) s += '=';
    var bin = atob(s), out = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out;
  }
  function bytesToB64url(u8) {
    var s = '';
    for (var i = 0; i < u8.length; i += 0x8000) s += String.fromCharCode.apply(null, u8.subarray(i, i + 0x8000));
    return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }
  function quaStream(u8, ds) {
    return new Response(new Blob([u8]).stream().pipeThrough(ds)).arrayBuffer().then(function (b) { return new Uint8Array(b); });
  }

  /* ---------- gói nhị phân ---------- */
  function moGoi(b64) {
    return quaStream(b64urlToBytes(b64), new DecompressionStream('deflate-raw')).then(function (u8) {
      var t = new TextDecoder().decode(u8), i = t.indexOf('\n');
      return { loai: t.slice(0, i).trim(), noiDung: t.slice(i + 1) };
    });
  }
  function goi(loai, noiDung) {
    var u8 = new TextEncoder().encode(loai + '\n' + noiDung);
    return quaStream(u8, new CompressionStream('deflate-raw')).then(function (z) {
      return '[[hinh z]]' + bytesToB64url(z) + '[[/hinh]]';
    });
  }

  /* ---------- biểu thức hàm số an toàn ---------- */
  function bieuThuc(expr) {
    var e = String(expr).replace(/\s+/g, '').replace(/,/g, '.');
    if (!/^[0-9x+\-*/^().a-z]*$/i.test(e)) throw new Error('biểu thức có ký tự lạ: ' + expr);
    var ok = { sin: 1, cos: 1, tan: 1, sqrt: 1, abs: 1, log: 1, ln: 1, exp: 1, pi: 1, e: 1, x: 1 };
    (e.match(/[a-z]+/gi) || []).forEach(function (w) { if (!ok[w.toLowerCase()]) throw new Error('hàm không hỗ trợ: ' + w); });
    e = e.replace(/(^|[(+\-*/^])-/g, '$1(-1)*')
      .replace(/(\d)([a-z(])/gi, '$1*$2').replace(/\)(x|\(|\d)/gi, ')*$1').replace(/x\(/gi, 'x*(')
      .replace(/\bln\b/g, 'log').replace(/\bpi\b/g, 'PI').replace(/\be\b/g, 'E')
      .replace(/\b(sin|cos|tan|sqrt|abs|log|exp|PI|E)\b/g, 'Math.$1').replace(/\^/g, '**');
    /* eslint-disable no-new-func */
    return new Function('x', '"use strict";return (' + e + ');');
  }

  /* ---------- ngôn ngữ HH ----------
   * Mỗi lệnh một dòng (hoặc cách bằng ;). Dòng bắt đầu # là ghi chú.
   * A=(0,0)        định nghĩa điểm 2D;  S=(2,1,3) điểm 3D (tự chiếu xiên); _P=(1,2) điểm phụ (không ghi tên)
   * diem A B C     chấm + tên điểm      | ten A B C   chỉ ghi tên
   * doan A B [dut] đoạn thẳng            | duong A B C ... đường gấp khúc
   * dagiac A B C [to]                    | vecto A B
   * tron O 2  hoặc  tron O A             | vuong A B C  ký hiệu góc vuông tại B
   * goc A B C "α"  cung góc tại B        | canh A B "4 cm"  ghi độ dài cạnh
   * chu 1 2 "văn bản"                    | truc [luoi]  hệ trục toạ độ (+ lưới)
   * ham y=x^2-2x-3 [-2 4] [do]           | khung xmin xmax ymin ymax
   * cot "T2"=3 "T3"=5 "T4"=4 ["Tiêu đề"]  biểu đồ cột
   * rong 320       bề rộng hình (px)
   * Kiểu viết thêm cuối lệnh: dut, day, to, do, xanh, luc, cam, tim, xam
   */
  function tachLenh(src) {
    var out = [];
    String(src).split(/\n|;/).forEach(function (ln) {
      ln = ln.trim();
      if (!ln || ln[0] === '#') return;
      var tk = [], re = /"([^"]*)"|'([^']*)'|(\S+)/g, m;
      while ((m = re.exec(ln))) tk.push(m[1] !== undefined ? { s: m[1] } : m[2] !== undefined ? { s: m[2] } : m[3]);
      out.push(tk);
    });
    return out;
  }
  function veHH(src) {
    var P = {}, cmds = tachLenh(src), ve = [], rong = 340, khung = null, coTruc = false, coLuoi = false, cot = null;
    var co3D = false;
    var KIEU = { dut: 1, day: 1, to: 1, do: 1, xanh: 1, luc: 1, cam: 1, tim: 1, xam: 1, den: 1, manh: 1 };
    function kieu(tk) { var k = {}; tk.forEach(function (t) { if (typeof t === 'string' && KIEU[t]) k[t] = 1; }); return k; }
    function chu(tk) { for (var i = 0; i < tk.length; i++) if (typeof tk[i] === 'object') return tk[i].s; return null; }
    function ten(tk) { return tk.filter(function (t) { return typeof t === 'string' && !KIEU[t] && /^_?[A-Za-z][A-Za-z0-9_']*$/.test(t); }); }

    cmds.forEach(function (tk) {
      var dau = typeof tk[0] === 'string' ? tk[0] : '';
      var md = dau.match(/^(_?[A-Za-z][A-Za-z0-9_']*)=\((.+)\)$/) || (tk.join && tk.map(function (t) { return typeof t === 'string' ? t : '"' + t.s + '"'; }).join('').match(/^(_?[A-Za-z][A-Za-z0-9_']*)=\((.+)\)$/));
      if (md) {
        var c = md[2].split(/[,;]/).map(Number);
        if (c.some(isNaN)) throw new Error('toạ độ sai: ' + md[0]);
        if (c.length === 3) co3D = true;
        P[md[1]] = c;
        return;
      }
      var lenh = dau.toLowerCase(), du = tk.slice(1);
      if (lenh === 'rong') rong = Math.max(160, Math.min(720, +du[0] || 340));
      else if (lenh === 'khung') khung = du.slice(0, 4).map(Number);
      else if (lenh === 'truc') { coTruc = true; if (du.indexOf('luoi') >= 0) coLuoi = true; }
      else if (lenh === 'luoi') coLuoi = true;
      else if (lenh === 'cot') {
        var ds = [], td = null;
        du.forEach(function (t, i) {
          if (typeof t === 'object' && typeof du[i + 1] === 'string' && du[i + 1][0] === '=') ds.push([t.s, +du[i + 1].slice(1)]);
          else if (typeof t === 'string' && /^[^=]+=-?[\d.]+$/.test(t)) { var p = t.split('='); ds.push([p[0], +p[1]]); }
          else if (typeof t === 'object') td = t.s;
        });
        if (!ds.length) throw new Error('lệnh cot cần dữ liệu dạng "Tên"=số');
        cot = { ds: ds, td: td, k: kieu(du) };
      }
      else ve.push({ lenh: lenh, du: du, ten: ten(du), chu: chu(du), k: kieu(du) });
    });

    if (cot) return veCot(cot, rong);

    /* chiếu 3D → 2D (phép chiếu xiên kiểu sách giáo khoa) */
    function q(n) {
      var c = P[n];
      if (!c) throw new Error('chưa định nghĩa điểm ' + n);
      if (c.length === 3) return [c[0] + 0.45 * c[1] * Math.cos(Math.PI / 4), c[2] + 0.45 * c[1] * Math.sin(Math.PI / 4)];
      return c;
    }

    /* khung nhìn */
    var xs = [], ys = [];
    Object.keys(P).forEach(function (n) { var p = q(n); xs.push(p[0]); ys.push(p[1]); });
    ve.forEach(function (v) {
      if (v.lenh === 'tron' && v.ten[0]) {
        var o = q(v.ten[0]), r = v.ten[1] ? Math.hypot(q(v.ten[1])[0] - o[0], q(v.ten[1])[1] - o[1]) : +v.du[1];
        xs.push(o[0] - r, o[0] + r); ys.push(o[1] - r, o[1] + r);
      }
      if (v.lenh === 'chu') { xs.push(+v.du[0]); ys.push(+v.du[1]); }
    });
    var fns = ve.filter(function (v) { return v.lenh === 'ham'; });
    if (khung) { xs = [khung[0], khung[1]]; ys = [khung[2], khung[3]]; }
    else if (fns.length) {
      var a0 = Infinity, b0 = -Infinity;
      fns.forEach(function (v) { var ab = khoangHam(v); a0 = Math.min(a0, ab[0]); b0 = Math.max(b0, ab[1]); });
      xs.push(a0, b0);
      fns.forEach(function (v) {
        var f = bieuThuc(v.bt), ab = khoangHam(v);
        for (var i = 0; i <= 60; i++) { var x = ab[0] + (ab[1] - ab[0]) * i / 60, y = f(x); if (isFinite(y) && Math.abs(y) < 1e3) ys.push(y); }
      });
    }
    if (coTruc) { xs.push(0); ys.push(0); }
    if (!xs.length) throw new Error('hình trống — chưa có điểm hay hàm số nào');
    var xmin = Math.min.apply(null, xs), xmax = Math.max.apply(null, xs), ymin = Math.min.apply(null, ys), ymax = Math.max.apply(null, ys);
    var pad = Math.max(xmax - xmin, ymax - ymin, 1) * (khung ? 0 : 0.12);
    if (!khung && coTruc) pad = Math.max(pad, 0.6);
    xmin -= pad; xmax += pad; ymin -= pad; ymax += pad;
    var s = rong / (xmax - xmin), cao = Math.min(rong * 1.4, Math.max(120, (ymax - ymin) * s));
    if ((ymax - ymin) * s > cao) s = cao / (ymax - ymin);
    var W = (xmax - xmin) * s, H = (ymax - ymin) * s;
    function X(x) { return ((x - xmin) * s).toFixed(2); }
    function Y(y) { return ((ymax - y) * s).toFixed(2); }

    var svg = tao('svg', { xmlns: NS, viewBox: '0 0 ' + W.toFixed(1) + ' ' + H.toFixed(1), width: W.toFixed(0), height: H.toFixed(0), 'class': 'hinh-svg', role: 'img', 'font-family': 'Times New Roman, serif', 'font-size': 15 });
    var gL = tao('g', {}, svg), gT = tao('g', {}, svg), gH = tao('g', {}, svg), gN = tao('g', {}, svg);
    function mau(k) { for (var c in MAU) if (k[c]) return MAU[c]; return MAU.den; }
    function net(k) { return { stroke: mau(k), 'stroke-width': k.day ? 2.4 : k.manh ? 0.9 : 1.5, 'stroke-dasharray': k.dut ? '6 4' : null, fill: 'none', 'stroke-linejoin': 'round', 'stroke-linecap': 'round' }; }

    /* trục & lưới */
    if (coLuoi) {
      for (var gx = Math.ceil(xmin); gx <= xmax; gx++) tao('line', { x1: X(gx), y1: 0, x2: X(gx), y2: H, stroke: '#e3e7ec', 'stroke-width': 1 }, gL);
      for (var gy = Math.ceil(ymin); gy <= ymax; gy++) tao('line', { x1: 0, y1: Y(gy), x2: W, y2: Y(gy), stroke: '#e3e7ec', 'stroke-width': 1 }, gL);
    }
    if (coTruc) {
      var mt = tao('defs', {}, svg), mk = tao('marker', { id: 'mui' + (++veHH.n), markerWidth: 8, markerHeight: 8, refX: 7, refY: 4, orient: 'auto' }, mt);
      tao('path', { d: 'M0,0 L8,4 L0,8 z', fill: '#333' }, mk);
      var mid = 'url(#mui' + veHH.n + ')';
      tao('line', { x1: 0, y1: Y(0), x2: W - 2, y2: Y(0), stroke: '#333', 'stroke-width': 1.1, 'marker-end': mid }, gL);
      tao('line', { x1: X(0), y1: H, x2: X(0), y2: 2, stroke: '#333', 'stroke-width': 1.1, 'marker-end': mid }, gL);
      var buoc = (xmax - xmin) > 24 ? 5 : (xmax - xmin) > 12 ? 2 : 1;
      for (var tx = Math.ceil(xmin / buoc) * buoc; tx < xmax - 0.3; tx += buoc) if (tx) {
        tao('line', { x1: X(tx), y1: +Y(0) - 3, x2: X(tx), y2: +Y(0) + 3, stroke: '#333' }, gL);
        tao('text', { x: X(tx), y: +Y(0) + 15, 'text-anchor': 'middle', 'font-size': 11 }, gL).textContent = tx;
      }
      for (var ty = Math.ceil(ymin / buoc) * buoc; ty < ymax - 0.3; ty += buoc) if (ty) {
        tao('line', { x1: +X(0) - 3, y1: Y(ty), x2: +X(0) + 3, y2: Y(ty), stroke: '#333' }, gL);
        tao('text', { x: +X(0) - 6, y: +Y(ty) + 4, 'text-anchor': 'end', 'font-size': 11 }, gL).textContent = ty;
      }
      tao('text', { x: W - 4, y: +Y(0) - 7, 'text-anchor': 'end', 'font-style': 'italic' }, gL).textContent = 'x';
      tao('text', { x: +X(0) + 7, y: 13, 'font-style': 'italic' }, gL).textContent = 'y';
      tao('text', { x: +X(0) - 5, y: +Y(0) + 15, 'text-anchor': 'end', 'font-size': 12, 'font-style': 'italic' }, gL).textContent = 'O';
    }

    /* tâm hình — để đặt tên điểm ra phía ngoài */
    var cx = 0, cy = 0, nP = 0;
    Object.keys(P).forEach(function (n) { var p = q(n); cx += p[0]; cy += p[1]; nP++; });
    if (nP) { cx /= nP; cy /= nP; }
    var daGhiTen = {};
    function ghiTen(n, nhan, mauChu) {
      if (daGhiTen[n] && !nhan) return;
      if (n[0] === '_' && !nhan) return;   /* điểm phụ: tên bắt đầu bằng _ thì không ghi tên */
      daGhiTen[n] = 1;
      var p = q(n), dx = p[0] - cx, dy = p[1] - cy, d = Math.hypot(dx, dy);
      if (nP < 2 || d * s < 4) { dx = 0.8; dy = -0.6; d = 1; }   /* điểm ở đúng tâm: đặt tên lệch xuống phải */
      var lx = +X(p[0]) + 13 * dx / d, ly = +Y(p[1]) - 13 * dy / d + 5;
      var t = tao('text', { x: lx.toFixed(1), y: ly.toFixed(1), 'text-anchor': 'middle', 'font-style': 'italic', fill: mauChu || MAU.den, 'paint-order': 'stroke', stroke: '#fff', 'stroke-width': 3 }, gN);
      chuChiSo(t, nhan || n);
    }
    function chuChiSo(t, s) { /* A_1 → A với chỉ số dưới; A' giữ nguyên */
      var m = String(s).match(/^(.*?)_(\w+)$/);
      if (!m) { t.textContent = s; return; }
      t.appendChild(document.createTextNode(m[1]));
      var sub = tao('tspan', { 'baseline-shift': 'sub', 'font-size': '70%' }, t); sub.textContent = m[2];
    }
    function khoangHam(v) {
      if (v.bt !== undefined) return v.ab;
      var bt = v.du.filter(function (t) { return typeof t === 'string'; }).join(' ');
      var m = bt.match(/^y?\s*=?\s*(\S+)(?:\s+\[?\s*(-?[\d.]+)\s+(-?[\d.]+)\s*\]?)?/);
      if (!m) throw new Error('lệnh ham viết dạng: ham y=x^2-1 -2 2');
      v.bt = m[1].replace(/^y=/, '');
      v.ab = m[2] !== undefined ? [+m[2], +m[3]] : (khung ? [khung[0], khung[1]] : [-5, 5]);
      return v.ab;
    }

    ve.forEach(function (v) {
      var L = v.lenh, N = v.ten, k = v.k, a;
      if (L === 'doan' || L === 'duong' || L === 'vecto') {
        for (var i = 0; i + 1 < N.length; i++) {
          var p1 = q(N[i]), p2 = q(N[i + 1]);
          a = net(k);
          if (L === 'vecto') {
            var md2 = tao('defs', {}, svg), mk2 = tao('marker', { id: 'vt' + (++veHH.n), markerWidth: 10, markerHeight: 8, refX: 9, refY: 4, orient: 'auto' }, md2);
            tao('path', { d: 'M0,0 L10,4 L0,8 z', fill: mau(k) }, mk2);
            a['marker-end'] = 'url(#vt' + veHH.n + ')';
          }
          tao('line', Object.assign(a, { x1: X(p1[0]), y1: Y(p1[1]), x2: X(p2[0]), y2: Y(p2[1]) }), gH);
          if (L === 'doan') { ghiTen(N[i]); ghiTen(N[i + 1]); }
        }
        if (L !== 'doan') N.forEach(function (n) { ghiTen(n); });
      } else if (L === 'dagiac') {
        a = net(k);
        a.d = N.map(function (n, i) { var p = q(n); return (i ? 'L' : 'M') + X(p[0]) + ',' + Y(p[1]); }).join(' ') + ' Z';
        if (k.to) { a.fill = mau(k); a['fill-opacity'] = 0.13; }
        tao('path', a, gH);
        N.forEach(function (n) { ghiTen(n); });
      } else if (L === 'tron') {
        var o = q(N[0]), r = N[1] ? Math.hypot(q(N[1])[0] - o[0], q(N[1])[1] - o[1]) : +v.du[1];
        if (!(r > 0)) throw new Error('bán kính đường tròn phải > 0');
        a = net(k); a.cx = X(o[0]); a.cy = Y(o[1]); a.r = (r * s).toFixed(2);
        if (k.to) { a.fill = mau(k); a['fill-opacity'] = 0.1; }
        tao('circle', a, gH);
        if (N[0][0] !== '_') tao('circle', { cx: X(o[0]), cy: Y(o[1]), r: 2.4, fill: MAU.den }, gN);
        ghiTen(N[0]);
      } else if (L === 'diem' || L === 'ten') {
        N.forEach(function (n) {
          var p = q(n);
          if (L === 'diem') tao('circle', { cx: X(p[0]), cy: Y(p[1]), r: 2.8, fill: mau(k) }, gN);
          ghiTen(n, v.chu && N.length === 1 ? v.chu : null, k.do ? MAU.do : null);
        });
      } else if (L === 'vuong' || L === 'goc') {
        var A = q(N[0]), B = q(N[1]), C = q(N[2]);
        var u = [+X(A[0]) - X(B[0]), +Y(A[1]) - Y(B[1])], w = [+X(C[0]) - X(B[0]), +Y(C[1]) - Y(B[1])];
        var lu = Math.hypot(u[0], u[1]), lw = Math.hypot(w[0], w[1]);
        u = [u[0] / lu, u[1] / lu]; w = [w[0] / lw, w[1] / lw];
        var bx = +X(B[0]), by = +Y(B[1]);
        if (L === 'vuong') {
          var d0 = 11;
          tao('path', Object.assign(net(k), { 'stroke-width': 1.1, d: 'M' + (bx + d0 * u[0]) + ',' + (by + d0 * u[1]) + ' L' + (bx + d0 * (u[0] + w[0])) + ',' + (by + d0 * (u[1] + w[1])) + ' L' + (bx + d0 * w[0]) + ',' + (by + d0 * w[1]) }), gH);
        } else {
          var R = 20, a1 = Math.atan2(u[1], u[0]), a2 = Math.atan2(w[1], w[0]), da = a2 - a1;
          while (da > Math.PI) da -= 2 * Math.PI; while (da < -Math.PI) da += 2 * Math.PI;
          tao('path', Object.assign(net(k), { 'stroke-width': 1.1, d: 'M' + (bx + R * Math.cos(a1)) + ',' + (by + R * Math.sin(a1)) + ' A' + R + ',' + R + ' 0 0 ' + (da > 0 ? 1 : 0) + ' ' + (bx + R * Math.cos(a2)) + ',' + (by + R * Math.sin(a2)) }), gH);
          if (v.chu) {
            var am = a1 + da / 2;
            var tg = tao('text', { x: (bx + 33 * Math.cos(am)).toFixed(1), y: (by + 33 * Math.sin(am) + 5).toFixed(1), 'text-anchor': 'middle', 'font-size': 13, fill: mau(k) }, gN);
            tg.textContent = v.chu;
          }
        }
      } else if (L === 'canh') {
        var e1 = q(N[0]), e2 = q(N[1]);
        var mx = (+X(e1[0]) + +X(e2[0])) / 2, my = (+Y(e1[1]) + +Y(e2[1])) / 2;
        var nx = -(+Y(e2[1]) - Y(e1[1])), ny = +X(e2[0]) - X(e1[0]), ln = Math.hypot(nx, ny) || 1;
        nx /= ln; ny /= ln;
        var ccx = +X(cx), ccy = +Y(cy);
        if ((mx - ccx) * nx + (my - ccy) * ny < 0) { nx = -nx; ny = -ny; }
        var neo = nx > 0.45 ? 'start' : nx < -0.45 ? 'end' : 'middle', kc = neo === 'middle' ? 14 : 8;
        var tc = tao('text', { x: (mx + kc * nx).toFixed(1), y: (my + kc * ny + 5).toFixed(1), 'text-anchor': neo, 'font-size': 13, fill: mau(k), 'paint-order': 'stroke', stroke: '#fff', 'stroke-width': 3 }, gN);
        tc.textContent = v.chu || '';
      } else if (L === 'chu') {
        var tt = tao('text', { x: X(+v.du[0]), y: Y(+v.du[1]), 'text-anchor': 'middle', 'font-size': 13, fill: mau(k) }, gN);
        tt.textContent = v.chu || '';
      } else if (L === 'ham') {
        var ab = khoangHam(v), f = bieuThuc(v.bt), d = '', len = false;
        for (var j = 0; j <= 400; j++) {
          var x = ab[0] + (ab[1] - ab[0]) * j / 400, y = f(x);
          if (!isFinite(y) || y < ymin - 5 || y > ymax + 5) { len = false; continue; }
          d += (len ? 'L' : 'M') + X(x) + ',' + Y(y); len = true;
        }
        a = net(k); a.d = d; if (!k.do && !k.xanh && !k.luc && !k.cam && !k.tim) a.stroke = MAU.xanh;
        a['stroke-width'] = k.day ? 2.6 : 2;
        tao('path', a, gH);
      } else {
        throw new Error('không hiểu lệnh "' + L + '"');
      }
    });
    return svg;
  }
  veHH.n = 0;

  function veCot(cot, rong) {
    var ds = cot.ds, W = rong, H = Math.round(rong * 0.62), tr = 34, ph = 10, tren = cot.td ? 28 : 12, duoi = 26;
    var max = Math.max.apply(null, ds.map(function (d) { return d[1]; })), buoc = Math.pow(10, Math.floor(Math.log10(max || 1)));
    if (max / buoc < 3) buoc /= 2;
    var top = Math.ceil(max / buoc) * buoc || 1;
    var svg = tao('svg', { xmlns: NS, viewBox: '0 0 ' + W + ' ' + H, width: W, height: H, 'class': 'hinh-svg', role: 'img', 'font-family': 'system-ui, sans-serif', 'font-size': 12 });
    var ch = H - tren - duoi, cw = W - tr - ph;
    if (cot.td) { var t = tao('text', { x: W / 2, y: 17, 'text-anchor': 'middle', 'font-weight': 600, 'font-size': 13 }, svg); t.textContent = cot.td; }
    for (var v = 0; v <= top + 1e-9; v += buoc) {
      var y = tren + ch - ch * v / top;
      tao('line', { x1: tr, y1: y, x2: W - ph, y2: y, stroke: '#e3e7ec' }, svg);
      tao('text', { x: tr - 5, y: y + 4, 'text-anchor': 'end', fill: '#555' }, svg).textContent = +v.toFixed(6);
    }
    var bw = cw / ds.length, mau = MAU.xanh;
    for (var c in MAU) if (cot.k[c]) mau = MAU[c];
    ds.forEach(function (d, i) {
      var h = ch * d[1] / top, x = tr + i * bw + bw * 0.18;
      tao('rect', { x: x.toFixed(1), y: (tren + ch - h).toFixed(1), width: (bw * 0.64).toFixed(1), height: h.toFixed(1), fill: mau, rx: 2 }, svg);
      tao('text', { x: (x + bw * 0.32).toFixed(1), y: (tren + ch - h - 4).toFixed(1), 'text-anchor': 'middle', 'font-weight': 600 }, svg).textContent = d[1];
      tao('text', { x: (x + bw * 0.32).toFixed(1), y: H - 8, 'text-anchor': 'middle' }, svg).textContent = d[0];
    });
    tao('line', { x1: tr, y1: tren + ch, x2: W - ph, y2: tren + ch, stroke: '#333' }, svg);
    return svg;
  }

  /* ---------- SVG có sẵn: làm sạch ---------- */
  function veSVG(src) {
    var doc = new DOMParser().parseFromString(String(src).trim(), 'image/svg+xml');
    var root = doc.documentElement;
    if (!root || root.nodeName.toLowerCase() !== 'svg' || doc.getElementsByTagName('parsererror').length) throw new Error('SVG không hợp lệ');
    (function sach(el) {
      Array.prototype.slice.call(el.children).forEach(function (c) {
        var n = c.nodeName.toLowerCase();
        if (n === 'script' || n === 'foreignobject' || n === 'iframe') { c.remove(); return; }
        sach(c);
      });
      Array.prototype.slice.call(el.attributes).forEach(function (at) {
        var n = at.name.toLowerCase(), v = at.value.trim().toLowerCase();
        if (n.indexOf('on') === 0) el.removeAttribute(at.name);
        else if ((n === 'href' || n === 'xlink:href') && !(v[0] === '#' || v.indexOf('data:image/') === 0)) el.removeAttribute(at.name);
        else if (n === 'style' && /url\(\s*['"]?(?!#)|expression|javascript:/.test(v)) el.removeAttribute(at.name);
      });
    })(root);
    var svg = document.importNode(root, true);
    svg.classList.add('hinh-svg');
    if (!svg.getAttribute('viewBox') && svg.getAttribute('width')) svg.setAttribute('viewBox', '0 0 ' + parseFloat(svg.getAttribute('width')) + ' ' + parseFloat(svg.getAttribute('height')));
    return svg;
  }

  /* ---------- ảnh raster ---------- */
  function veAnh(src) {
    src = String(src).trim();
    if (!/^data:image\/(png|webp|jpeg|gif|svg\+xml);base64,[A-Za-z0-9+/=\s]+$/.test(src)) throw new Error('ảnh phải là data:image/...;base64');
    var img = document.createElement('img');
    img.src = src.replace(/\s+/g, ''); img.alt = 'Hình minh hoạ'; img.className = 'hinh-anh';
    img.style.maxWidth = '100%';
    return img;
  }

  /* ---------- thư viện ngoài, tải khi cần ---------- */
  var daTai = {};
  function taiJS(url) {
    if (daTai[url]) return daTai[url];
    return (daTai[url] = new Promise(function (ok, loi) {
      var s = document.createElement('script'); s.src = url; s.onload = ok; s.onerror = function () { loi(new Error('không tải được ' + url)); };
      document.head.appendChild(s);
    }));
  }
  var CDN = {
    jsx: 'https://cdn.jsdelivr.net/npm/jsxgraph@1.11.1/distrib/jsxgraphcore.js',
    jsxcss: 'https://cdn.jsdelivr.net/npm/jsxgraph@1.11.1/distrib/jsxgraph.css',
    tikz: 'https://tikzjax.com/v1/tikzjax.js', tikzcss: 'https://tikzjax.com/v1/fonts.css'
  };
  function taiCSS(url) { if (daTai[url]) return; daTai[url] = 1; var l = document.createElement('link'); l.rel = 'stylesheet'; l.href = url; document.head.appendChild(l); }

  /* JSON JSXGraph: {"bbox":[-5,5,5,-5],"axis":true,"rong":340,"cao":300,
   *  "el":[["point",[1,2],{"name":"A"}], ["line",["A","B"]], ["functiongraph",["x^2-1"]] ]}
   *  Tham số kiểu chuỗi trùng tên phần tử đã tạo sẽ được thay bằng phần tử đó; chuỗi hàm số → hàm. */
  var jsxDem = 0;
  function veJSX(src) {
    var cfg = typeof src === 'string' ? JSON.parse(src) : src;
    var box = document.createElement('div');
    box.id = 'jxg-hinh-' + (++jsxDem);
    box.className = 'jxgbox hinh-jsx';
    box.style.cssText = 'width:' + (cfg.rong || 340) + 'px;height:' + (cfg.cao || 300) + 'px;max-width:100%';
    taiCSS(CDN.jsxcss);
    box._sauKhiGan = function () {
      return taiJS(CDN.jsx).then(function () {
        var b = G.JXG.JSXGraph.initBoard(box.id, { boundingbox: cfg.bbox || [-5, 5, 5, -5], axis: cfg.axis !== false, showCopyright: false, showNavigation: false, keepaspectratio: !!cfg.dong_ty_le });
        var ten = {};
        (cfg.el || []).forEach(function (e) {
          var loai = e[0], cha = (e[1] || []).map(function giai(p) {
            if (Array.isArray(p) && p.some(function (t) { return typeof t === 'string'; })) return p.map(giai);
            if (typeof p === 'string' && ten[p]) return ten[p];
            if (typeof p === 'string' && /x/.test(p) && (loai === 'functiongraph' || loai === 'curve')) return bieuThuc(p);
            return p;
          });
          var at = e[2] || {};
          var o = b.create(loai, cha, at);
          if (at.name) ten[at.name] = o;
          if (at.id) ten[at.id] = o;
        });
        box._board = b;
      });
    };
    return box;
  }

  function veTikz(src) {
    var box = document.createElement('div');
    box.className = 'hinh-tikz';
    var sc = document.createElement('script');
    sc.type = 'text/tikz';
    sc.textContent = /\\begin\{tikzpicture\}/.test(src) ? src : '\\begin{tikzpicture}\n' + src + '\n\\end{tikzpicture}';
    box.appendChild(sc);
    box._sauKhiGan = function () { taiCSS(CDN.tikzcss); return taiJS(CDN.tikz); };
    return box;
  }

  /* ---------- điều phối ---------- */
  function ve(loai, noiDung) {
    loai = (loai || 'hh').toLowerCase();
    return Promise.resolve().then(function () {
      if (loai === 'z') return moGoi(noiDung).then(function (g) { return ve(g.loai, g.noiDung); });
      var el;
      if (loai === 'hh') el = veHH(noiDung);
      else if (loai === 'svg') el = veSVG(noiDung);
      else if (loai === 'anh') el = veAnh(noiDung);
      else if (loai === 'jsx') el = veJSX(noiDung);
      else if (loai === 'tikz') el = veTikz(noiDung);
      else throw new Error('loại hình "' + loai + '" chưa hỗ trợ');
      var fig = document.createElement('figure');
      fig.className = 'hinh hinh-' + loai;
      fig.style.cssText = 'margin:8px 0;text-align:center';
      fig.appendChild(el);
      if (el._sauKhiGan) fig._sauKhiGan = el._sauKhiGan;
      return fig;
    }).catch(function (e) { return loiHinh(e.message || String(e)); });
  }
  function ganXong(el) { if (el._sauKhiGan) return el._sauKhiGan().catch(function (e) { el.replaceWith(loiHinh(e.message)); }); }

  function tachChuoi(chuoi) {
    var phan = [], cuoi = 0, m;
    TOKEN.lastIndex = 0;
    while ((m = TOKEN.exec(chuoi))) {
      if (m.index > cuoi) phan.push({ chu: chuoi.slice(cuoi, m.index) });
      phan.push({ loai: m[1] || 'hh', noiDung: m[2] });
      cuoi = TOKEN.lastIndex;
    }
    if (cuoi < chuoi.length) phan.push({ chu: chuoi.slice(cuoi) });
    return phan;
  }

  /* chen(el, chuoi, {html:true}) — phần chữ coi là HTML đã tin cậy nếu opts.html, ngược lại là văn bản thuần */
  function chen(el, chuoi, opts) {
    opts = opts || {};
    el.textContent = '';
    var cho = tachChuoi(String(chuoi)).map(function (p) {
      if (p.chu !== undefined) {
        var sp = document.createElement('span');
        if (opts.html) sp.innerHTML = p.chu; else sp.textContent = p.chu;
        el.appendChild(sp);
        return null;
      }
      var giu = document.createElement('span');
      el.appendChild(giu);
      return ve(p.loai, p.noiDung).then(function (f) { giu.replaceWith(f); return ganXong(f); });
    }).filter(Boolean);
    return Promise.all(cho);
  }

  function quet(root) {
    root = root || document;
    var ds = Array.prototype.slice.call(root.querySelectorAll('script[type="text/hinh"]'));
    return Promise.all(ds.map(function (sc) {
      return ve(sc.getAttribute('data-loai') || 'hh', sc.textContent).then(function (f) { sc.replaceWith(f); return ganXong(f); });
    }));
  }

  /* ---------- chế độ tự động: trang cũ không cần sửa code hiển thị ----------
   * <script src="assets/hinh.js" data-tu-dong data-jsx="../vendor/jsxgraph/jsxgraphcore.js"></script>
   * Theo dõi DOM; nút chữ nào chứa trọn [[hinh …]]…[[/hinh]] thì thay bằng chữ + hình.
   * Bỏ qua textarea, input, pre, code, script, style, vùng soạn [contenteditable] và .khong-hinh
   * (ô soạn đề của giáo viên vẫn giữ nguyên token). */
  var BO_QUA = 'textarea,script,style,pre,code,noscript,[contenteditable=""],[contenteditable=true],.khong-hinh,.hinh';
  function thayNut(t) {
    var cha = t.parentNode;
    if (!cha || cha.nodeType !== 1 || (cha.closest && cha.closest(BO_QUA))) return;
    var s = t.data;
    if (s.indexOf('[[hinh') < 0 || s.indexOf('[[/hinh]]') < 0) return;
    var sp = document.createElement('span');
    sp.className = 'hinh-doan';
    sp.style.whiteSpace = 'pre-line';
    t.replaceWith(sp);
    chen(sp, s).then(function () {
      var MJ = G.MathJax;
      if (MJ && MJ.typesetPromise && /\$|\\\(/.test(sp.textContent)) MJ.typesetPromise([sp]).catch(function () {});
      else if (G.renderMathInElement && /\$/.test(sp.textContent)) try { G.renderMathInElement(sp); } catch (e) {}
    });
  }
  function quetNut(n) {
    if (!n) return;
    if (n.nodeType === 3) { thayNut(n); return; }
    if (n.nodeType !== 1 && n.nodeType !== 9 && n.nodeType !== 11) return;
    if ((n.textContent || '').indexOf('[[hinh') < 0) return;
    var w = document.createTreeWalker(n, 4), ds = [], t;
    while ((t = w.nextNode())) if (t.data.indexOf('[[hinh') >= 0) ds.push(t);
    ds.forEach(thayNut);
  }
  var dangTuDong = false;
  function tuDong(root) {
    if (dangTuDong) return; dangTuDong = true;
    root = root || document.body;
    quetNut(root);
    new MutationObserver(function (ms) {
      ms.forEach(function (m) {
        if (m.type === 'characterData') quetNut(m.target);
        else for (var i = 0; i < m.addedNodes.length; i++) quetNut(m.addedNodes[i]);
      });
    }).observe(root, { childList: true, subtree: true, characterData: true });
  }

  G.Hinh = { cdn: CDN, tuDong: tuDong, ve: ve, chen: chen, quet: quet, goi: goi, moGoi: moGoi, tach: tachChuoi, phienBan: '1.0' };
  if (typeof document !== 'undefined') {
    var toi = document.currentScript;
    if (toi && toi.src) {
      if (toi.getAttribute('data-jsx')) {
        CDN.jsx = new URL(toi.getAttribute('data-jsx'), toi.src).href;
        CDN.jsxcss = CDN.jsx.replace(/jsxgraphcore\.js(\?.*)?$/, 'jsxgraph.css');
      }
    }
    var batDau = function () { quet(); if (toi && toi.hasAttribute('data-tu-dong')) tuDong(); };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', batDau);
    else batDau();
  }
})(typeof window !== 'undefined' ? window : this);
