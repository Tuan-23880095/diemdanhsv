/* js/models/GradeBook.js — Dựng nội dung xuất của trang Điểm & CLO (pages/diem-clo.html):
 * trang tính Excel (bảng điểm thành phần, báo cáo CLO) và bản in A4 có chữ ký.
 * Thuần logic, không đụng DOM/API → kiểm thử được bằng Node (tools/test_gradebook.js).
 * Dữ liệu vào: phản hồi cloReport (api/lib/clo.php, docs/04-API-PHP.md mục 44).
 */

const GradeBook = {

  /** Thông tin đơn vị cho đầu trang — sửa được ở trang, lưu localStorage. */
  DEFAULT_HEADER: {
    org1: 'ĐẠI HỌC QUỐC GIA TP. HỒ CHÍ MINH',
    org2: 'TRƯỜNG ĐẠI HỌC KHOA HỌC TỰ NHIÊN',
    unit: 'KHOA ĐỊA CHẤT',
    place: 'TP. Hồ Chí Minh',
    sign1: 'GIẢNG VIÊN',
    sign2: 'TRƯỞNG BỘ MÔN',
    sign3: ''
  },

  fmt(v, d) { return v === null || v === undefined || v === '' ? '' : Number(v).toFixed(d == null ? 2 : d).replace('.', ','); },
  semLabel(c) { return [c.semester ? 'HK ' + c.semester : '', c.academicYear ? 'NH ' + c.academicYear : ''].filter(Boolean).join(' – '); },
  passScore(data) { return (data.settings.passPct || 50) / 10; },

  /** Danh sách cột điểm chung khi xem nhiều lớp (hợp theo tên, giữ thứ tự xuất hiện). */
  unionColumns(classes) {
    const seen = {}, out = [];
    classes.forEach(c => c.columns.forEach(col => { if (!seen[col.name]) { seen[col.name] = 1; out.push({ name: col.name, weight: col.weight }); } }));
    return out;
  },

  /** Dòng phẳng cho bảng web và CSV: mỗi SV một dòng, điểm xếp theo cột hợp. */
  flatRows(data) {
    const cols = this.unionColumns(data.classes);
    const rows = [];
    data.classes.forEach(c => {
      const idx = cols.map(u => c.columns.findIndex(x => x.name === u.name));
      c.rows.forEach(r => rows.push(Object.assign({}, r, { colScores: idx.map(i => i === -1 ? null : r.scores[i]) })));
    });
    return { cols, rows };
  },

  /* ---------------- Excel: bảng điểm thành phần ---------------- */
  gradeSheets(data, hdr) {
    hdr = Object.assign({}, this.DEFAULT_HEADER, hdr || {});
    return data.classes.map(c => {
      const nCol = 6 + c.columns.length + 4;            // STT MSSV Họ Tên Nhóm | cột | Điểm HP, Chữ, Hệ 4, Ghi chú
      const last = XlsxWriter.colName(nCol - 1);
      const half = XlsxWriter.colName(Math.floor(nCol / 2) - 1), half2 = XlsxWriter.colName(Math.floor(nCol / 2));
      const rows = [
        [{ v: hdr.org1, s: 'center' }, ...Array(Math.floor(nCol / 2) - 1).fill(undefined), { v: 'CỘNG HÒA XÃ HỘI CHỦ NGHĨA VIỆT NAM', s: 'center' }],
        [{ v: hdr.org2, s: 'center' }, ...Array(Math.floor(nCol / 2) - 1).fill(undefined), { v: 'Độc lập - Tự do - Hạnh phúc', s: 'center' }],
        [{ v: hdr.unit, s: 'center' }],
        [],
        [{ v: 'BẢNG ĐIỂM HỌC PHẦN', s: 'title' }],
        [{ v: 'Môn: ' + data.course.code + ' – ' + data.course.name + (data.course.credits ? ' (' + this.fmt(data.course.credits, 0) + ' TC)' : '') + '    Lớp: ' + c.classCode + (this.semLabel(c) ? '    ' + this.semLabel(c) : ''), s: 'italic' }],
        [{ v: 'Giảng viên: ' + (data.lecturers || []).join(', '), s: 'italic' }],
        []
      ];
      const head = ['STT', 'MSSV', 'Họ', 'Tên', 'Nhóm', 'Lớp'].concat(c.columns.map(x => x.name + ' (' + this.fmt(x.weight, 0) + '%)'), ['Điểm HP', 'Điểm chữ', 'Hệ 4', 'Ghi chú']);
      rows.push(head.map(h => ({ v: h, s: 'head' })));
      const sorted = c.rows.slice().sort((a, b) => this._nameKey(a.fullName).localeCompare(this._nameKey(b.fullName), 'vi') || a.mssv.localeCompare(b.mssv));
      sorted.forEach((r, i) => {
        const [ho, ten] = this.splitName(r.fullName);
        rows.push([{ v: i + 1, s: 'int' }, { v: r.mssv, s: 'cellC' }, { v: ho, s: 'cell' }, { v: ten, s: 'cell' }, { v: r.group, s: 'cellC' }, { v: c.classCode, s: 'cellC' }]
          .concat(r.scores.map(s => ({ v: s, s: 'num' })),
            [{ v: r.rounded, s: 'numB' }, { v: r.letter, s: 'cellC' }, { v: r.gpa4, s: 'num' }, { v: r.banned ? 'Cấm thi (chuyên cần)' : '', s: 'cell' }]));
      });
      const n = sorted.length, done = sorted.filter(r => r.rounded !== null);
      rows.push([]);
      const sumRow = rows.length + 1;
      rows.push([{ v: 'Sĩ số: ' + n + '   ·   Có điểm HP: ' + done.length + '   ·   Đạt (≥ 5,0): ' + done.filter(r => r.rounded >= 5).length +
        '   ·   Điểm HP trung bình: ' + this.fmt(done.length ? done.reduce((s, r) => s + r.rounded, 0) / done.length : null), s: 'italic' }]);
      rows.push([]);
      const signRow = [], titleRow = [];
      const signs = [hdr.sign1, hdr.sign2, hdr.sign3].filter(Boolean);
      const step = Math.floor(nCol / signs.length);
      signs.forEach((s, i) => { titleRow[i * step] = { v: s, s: 'center' }; signRow[i * step] = { v: '(Ký, ghi rõ họ tên)', s: 'italic' }; });
      const placeRow = rows.length + 1;
      rows.push([{ v: hdr.place + ', ngày ..... tháng ..... năm .........', s: 'italic' }]);
      rows.push(titleRow, signRow);
      const signMerges = [];
      signs.forEach((s, i) => [placeRow + 1, placeRow + 2].forEach(r => signMerges.push(XlsxWriter.colName(i * step) + r + ':' + XlsxWriter.colName(Math.min(nCol - 1, i * step + step - 1)) + r)));
      return {
        name: c.classCode, landscape: nCol > 12, freeze: 'C10',
        cols: [5, 11, 20, 9, 8, 9].concat(c.columns.map(() => 10), [8, 7, 6, 18]),
        merges: ['A1:' + half + '1', half2 + '1:' + last + '1', 'A2:' + half + '2', half2 + '2:' + last + '2', 'A3:' + half + '3',
          'A5:' + last + '5', 'A6:' + last + '6', 'A7:' + last + '7', 'A' + sumRow + ':' + last + sumRow, 'A' + placeRow + ':' + last + placeRow].concat(signMerges),
        rows
      };
    });
  },

  /** "Nguyễn Văn An" → ["Nguyễn Văn", "An"]. */
  splitName(full) { const p = String(full || '').trim().split(/\s+/); return p.length < 2 ? ['', p[0] || ''] : [p.slice(0, -1).join(' '), p[p.length - 1]]; },
  _nameKey(full) { const [ho, ten] = this.splitName(full); return ten + ' ' + ho; },

  /* ---------------- Excel: báo cáo CLO ---------------- */
  cloSheets(data, hdr) {
    hdr = Object.assign({}, this.DEFAULT_HEADER, hdr || {});
    const clos = data.clos, s = data.settings, pass = this.passScore(data);
    const info = 'Môn: ' + data.course.code + ' – ' + data.course.name + '   ·   Lớp: ' + data.classes.map(c => c.classCode).join(', ') +
      '   ·   SV đạt CLO khi điểm CLO ≥ ' + this.fmt(pass, 1) + ' (' + this.fmt(s.passPct, 0) + '%)   ·   Chỉ tiêu: ≥ ' + this.fmt(s.targetPct, 0) + '% SV đạt';
    const sheets = [];

    // 1. Tổng hợp
    const sum = [[{ v: hdr.org2 + ' – ' + hdr.unit, s: 'bold' }], [], [{ v: 'BÁO CÁO MỨC ĐẠT CHUẨN ĐẦU RA HỌC PHẦN (CLO)', s: 'title' }], [{ v: info, s: 'italic' }], []];
    const h1 = ['CLO', 'Mô tả', 'PLO', 'Trọng số đánh giá (%)', 'SV được đánh giá', 'SV đạt', 'Tỉ lệ đạt (%)', 'Điểm CLO TB', 'Kết luận'];
    if (data.classes.length > 1) data.classes.forEach(c => h1.push('Tỉ lệ đạt ' + c.classCode));
    sum.push(h1.map(v => ({ v, s: 'head' })));
    clos.forEach((c, i) => {
      const st = data.cloStats[i];
      const row = [{ v: c.code, s: 'cellC' }, { v: c.description, s: 'cell' }, { v: c.ploCode, s: 'cellC' }, { v: st.coverage, s: 'num' },
        { v: st.assessed, s: 'int' }, { v: st.passed, s: 'int' }, { v: st.passRate, s: 'numB' }, { v: st.average, s: 'num' },
        { v: st.met === null ? 'Chưa đánh giá' : (st.met ? 'Đạt' : 'Chưa đạt'), s: st.met === null ? 'cellC' : (st.met ? 'good' : 'bad') }];
      if (data.classes.length > 1) data.classes.forEach(cl => row.push({ v: cl.cloStats[i].passRate, s: 'num' }));
      sum.push(row);
    });
    sum.push([], [{ s: 'note', v: 'Trọng số đánh giá = phần trăm điểm học phần dùng để đo CLO (theo cấu trúc điểm của lớp; nhiều lớp lấy mức thấp nhất).' }]);
    sheets.push({ name: 'Tổng hợp CLO', landscape: true, cols: [8, 46, 10, 12, 11, 9, 10, 10, 13].concat(data.classes.length > 1 ? data.classes.map(() => 12) : []),
      merges: ['A3:I3', 'A4:I4'], rows: sum });

    // 2. Điểm CLO từng SV
    const sv = [[{ v: 'ĐIỂM CLO TỪNG SINH VIÊN (thang 10)', s: 'title' }], [{ v: info, s: 'italic' }], []];
    sv.push(['STT', 'Lớp', 'MSSV', 'Họ và tên', 'Nhóm'].concat(clos.map(c => c.code), ['Số CLO đạt', 'Điểm HP']).map(v => ({ v, s: 'head' })));
    let k = 0;
    data.classes.forEach(cl => cl.rows.forEach(r => {
      k++;
      const vals = clos.map(c => r.clo[c.cloId]);
      sv.push([{ v: k, s: 'int' }, { v: cl.classCode, s: 'cellC' }, { v: r.mssv, s: 'cellC' }, { v: r.fullName, s: 'cell' }, { v: r.group, s: 'cellC' }]
        .concat(vals.map(v => ({ v, s: v === null || v === undefined ? 'cellC' : (v + 1e-9 >= pass ? 'num' : 'bad') })),
          [{ v: vals.filter(v => v !== null && v !== undefined && v + 1e-9 >= pass).length + '/' + vals.filter(v => v !== null && v !== undefined).length, s: 'cellC' }, { v: r.rounded, s: 'numB' }]));
    }));
    sheets.push({ name: 'Điểm CLO theo SV', freeze: 'E5', cols: [5, 9, 11, 26, 8].concat(clos.map(() => 8), [10, 8]),
      merges: ['A1:' + XlsxWriter.colName(6 + clos.length) + '1', 'A2:' + XlsxWriter.colName(6 + clos.length) + '2'], rows: sv });

    // 3. Cấu trúc đánh giá (ma trận cột điểm × CLO) — minh chứng kiểm định
    const ma = [[{ v: 'MA TRẬN ĐÁNH GIÁ – CLO', s: 'title' }], [{ v: 'MAP: tỉ lệ % điểm cột dùng cho CLO · DIRECT: điểm tối đa của phần chấm riêng cho CLO (thang 10)', s: 'italic' }], []];
    ma.push(['Lớp', 'Bài đánh giá', 'Trọng số (%)', 'Cách tính'].concat(clos.map(c => c.code)).map(v => ({ v, s: 'head' })));
    data.classes.forEach(cl => cl.columns.forEach(col => {
      const sh = {}; (col.shares || []).forEach(x => { sh[x.cloId] = x.share; });
      ma.push([{ v: cl.classCode, s: 'cellC' }, { v: col.name, s: 'cell' }, { v: col.weight, s: 'num' },
        { v: { NONE: 'Không tính', MAP: 'Gán tỉ lệ', DIRECT: 'Chấm theo CLO' }[col.cloMode] || col.cloMode, s: 'cellC' }]
        .concat(clos.map(c => ({ v: sh[c.cloId] == null ? '' : (col.cloMode === 'MAP' ? sh[c.cloId] + '%' : sh[c.cloId] + 'đ'), s: 'cellC' }))));
    }));
    sheets.push({ name: 'Ma trận đánh giá', cols: [10, 26, 11, 14].concat(clos.map(() => 9)), merges: ['A1:' + XlsxWriter.colName(3 + clos.length) + '1', 'A2:' + XlsxWriter.colName(3 + clos.length) + '2'], rows: ma });
    return sheets;
  },

  /* ---------------- Bản in A4 ---------------- */
  printHtml(data, hdr, opt) {
    hdr = Object.assign({}, this.DEFAULT_HEADER, hdr || {});
    opt = opt || {};
    const e = s => String(s == null ? '' : s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    const signs = [hdr.sign1, hdr.sign2, hdr.sign3].filter(Boolean);
    const pass = this.passScore(data);
    return data.classes.map(c => {
      const sorted = c.rows.slice().sort((a, b) => this._nameKey(a.fullName).localeCompare(this._nameKey(b.fullName), 'vi') || a.mssv.localeCompare(b.mssv));
      let h = '<section class="a4">' +
        '<table class="qh"><tr><td>' + e(hdr.org1) + '<br><b>' + e(hdr.org2) + '</b><br><b>' + e(hdr.unit) + '</b><div class="rule"></div></td>' +
        '<td><b>CỘNG HÒA XÃ HỘI CHỦ NGHĨA VIỆT NAM</b><br><b>Độc lập - Tự do - Hạnh phúc</b><div class="rule"></div>' +
        '<i>' + e(hdr.place) + ', ngày ..... tháng ..... năm .........</i></td></tr></table>' +
        '<h1>BẢNG ĐIỂM HỌC PHẦN</h1>' +
        '<p class="meta">Môn học: <b>' + e(data.course.code + ' – ' + data.course.name) + '</b>' + (data.course.credits ? ' (' + e(this.fmt(data.course.credits, 0)) + ' tín chỉ)' : '') +
        '<br>Lớp: <b>' + e(c.classCode) + '</b>' + (this.semLabel(c) ? ' &nbsp;·&nbsp; ' + e(this.semLabel(c)) : '') +
        ' &nbsp;·&nbsp; Giảng viên: ' + e((data.lecturers || []).join(', ')) + '</p>' +
        '<table class="bd"><thead><tr><th>STT</th><th>MSSV</th><th>Họ và tên</th>' +
        (opt.groups ? '<th>Nhóm</th>' : '') +
        c.columns.map(x => '<th>' + e(x.name) + '<br><small>' + e(this.fmt(x.weight, 0)) + '%</small></th>').join('') +
        '<th>Điểm HP</th><th>Chữ</th>' + (opt.clo ? data.clos.map(x => '<th>' + e(x.code) + '</th>').join('') : '') + '<th>Ghi chú</th></tr></thead><tbody>';
      sorted.forEach((r, i) => {
        h += '<tr><td class="c">' + (i + 1) + '</td><td class="c">' + e(r.mssv) + '</td><td>' + e(r.fullName) + '</td>' +
          (opt.groups ? '<td class="c">' + e(r.group) + '</td>' : '') +
          r.scores.map(s => '<td class="c">' + e(this.fmt(s)) + '</td>').join('') +
          '<td class="c"><b>' + e(this.fmt(r.rounded, 1)) + '</b></td><td class="c">' + e(r.letter) + '</td>' +
          (opt.clo ? data.clos.map(x => { const v = r.clo[x.cloId]; return '<td class="c' + (v != null && v + 1e-9 < pass ? ' kd' : '') + '">' + e(this.fmt(v, 1)) + '</td>'; }).join('') : '') +
          '<td>' + (r.banned ? 'Cấm thi' : '') + '</td></tr>';
      });
      const done = sorted.filter(r => r.rounded !== null);
      h += '</tbody></table><p class="sum">Sĩ số: ' + sorted.length + ' &nbsp;·&nbsp; Có điểm: ' + done.length + ' &nbsp;·&nbsp; Đạt (≥ 5,0): ' + done.filter(r => r.rounded >= 5).length + '</p>';
      if (opt.clo && data.clos.length) {
        h += '<table class="bd clo"><thead><tr><th>CLO</th><th>Mô tả</th><th>Đạt / đánh giá</th><th>Tỉ lệ đạt</th><th>Kết luận (chỉ tiêu ' + e(this.fmt(data.settings.targetPct, 0)) + '%)</th></tr></thead><tbody>' +
          data.clos.map((x, i) => { const st = c.cloStats[i]; return '<tr><td class="c">' + e(x.code) + '</td><td>' + e(x.description) + '</td><td class="c">' + st.passed + '/' + st.assessed +
            '</td><td class="c">' + e(st.passRate == null ? '' : this.fmt(st.passRate, 1) + '%') + '</td><td class="c">' + (st.met === null ? '—' : (st.met ? 'Đạt' : '<b>Chưa đạt</b>')) + '</td></tr>'; }).join('') +
          '</tbody></table>';
      }
      h += '<table class="sign"><tr>' + signs.map(s => '<td><b>' + e(s) + '</b><br><i>(Ký, ghi rõ họ tên)</i></td>').join('') + '</tr></table></section>';
      return h;
    }).join('');
  }
};

if (typeof module !== 'undefined') module.exports = GradeBook;
