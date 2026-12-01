/* js/models/ScoreImport.js — Đọc điểm từ CSV/Excel-dán hoặc từ Kiểm tra online để điền vào lưới
 * Nhập điểm (pages/diem-clo.html). Thuần logic → kiểm thử bằng Node (tools/test_score_import.js).
 * Không ghi gì: chỉ trả danh sách {mssv, score} hoặc {mssv, parts}; GV soát lưới rồi bấm Lưu. */

const ScoreImport = {

  /** Bỏ dấu, chữ thường, gọn khoảng trắng — để so tên cột. */
  norm(s) {
    return String(s == null ? '' : s).normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/g, 'd').replace(/Đ/g, 'd')
      .toLowerCase().replace(/\s+/g, ' ').trim();
  },

  /** CSV → mảng dòng. Tự nhận dấu phân cách (, ; tab), bỏ BOM, hỗ trợ "ngoặc kép". */
  parseCsv(text) {
    text = String(text || '').replace(/^﻿/, '').replace(/\r\n?/g, '\n');
    const first = text.split('\n').find(l => l.trim() !== '') || '';
    const cnt = d => first.split(d).length - 1;
    const delim = ['\t', ';', ','].sort((a, b) => cnt(b) - cnt(a))[0];
    const rows = []; let row = [], cell = '', q = false;
    for (let i = 0; i < text.length; i++) {
      const ch = text[i];
      if (q) {
        if (ch === '"') { if (text[i + 1] === '"') { cell += '"'; i++; } else q = false; }
        else cell += ch;
      } else if (ch === '"' && cell === '') q = true;
      else if (ch === delim) { row.push(cell); cell = ''; }
      else if (ch === '\n') { row.push(cell); rows.push(row); row = []; cell = ''; }
      else cell += ch;
    }
    if (cell !== '' || row.length) { row.push(cell); rows.push(row); }
    return rows.map(r => r.map(c => c.trim())).filter(r => r.some(c => c !== ''));
  },

  cleanMssv(v) { return String(v == null ? '' : v).replace(/^'/, '').replace(/\.0+$/, '').replace(/\s+/g, ''); },
  isMssv(v) { return /^\d{6,12}$/.test(this.cleanMssv(v)); },
  /** "8,5" | "8.5" | "" → số / null / NaN. */
  num(v) { const s = String(v == null ? '' : v).trim().replace(',', '.'); return s === '' ? null : (isFinite(+s) ? +s : NaN); },

  /**
   * Phân tích bảng: tìm dòng tiêu đề, cột MSSV, các cột số.
   * @return {{header:string[], data:string[][], mssvCol:number, numCols:number[]}}
   */
  analyze(rows) {
    let h = rows.findIndex(r => r.some(c => /^(mssv|ma ?so ?sv|ma ?sinh ?vien|ma ?sv|student ?id)$/.test(this.norm(c))));
    if (h === -1) h = rows.findIndex(r => r.some(c => this.isMssv(c))) - 1;   // không có tiêu đề rõ → dòng ngay trước dữ liệu
    const header = h >= 0 ? rows[h] : [];
    const data = rows.slice(h + 1).filter(r => r.some(c => this.isMssv(c)));
    const width = Math.max(header.length, ...data.map(r => r.length), 0);
    let mssvCol = header.findIndex(c => /^(mssv|ma ?so ?sv|ma ?sinh ?vien|ma ?sv|student ?id)$/.test(this.norm(c)));
    if (mssvCol === -1) {
      let best = -1, bestN = 0;
      for (let c = 0; c < width; c++) { const n = data.filter(r => this.isMssv(r[c])).length; if (n > bestN) { best = c; bestN = n; } }
      mssvCol = best;
    }
    const numCols = [];
    for (let c = 0; c < width; c++) {
      if (c === mssvCol) continue;
      const vals = data.map(r => r[c]).filter(v => v !== undefined && v !== '');
      if (vals.length && vals.filter(v => { const n = this.num(v); return n !== null && !Number.isNaN(n) && n >= 0 && n <= 100; }).length >= vals.length * 0.6) numCols.push(c);
    }
    return { header: Array.from({ length: width }, (_, i) => header[i] || ('Cột ' + (i + 1))), data, mssvCol, numCols };
  },

  /** Đoán cột điểm cho cột điểm tên `name`. */
  guessScoreCol(a, name) {
    const n = this.norm(name);
    const by = re => a.numCols.find(c => re.test(this.norm(a.header[c])));
    const all = a.header.map((_, i) => i).filter(i => i !== a.mssvCol);
    return all.find(c => this.norm(a.header[c]) === n) ??
      a.numCols.find(c => n && this.norm(a.header[c]).includes(n)) ??
      by(/thang 10|diem 10|score10|he 10/) ?? by(/^(diem|score|tong|tong diem|total)/) ??
      (a.numCols.length ? a.numCols[a.numCols.length - 1] : -1);
  },

  /** Đoán cột cho từng phần CLO (tiêu đề chứa mã CLO, vd "CLO1", "Điểm CLO1"). */
  guessPartCols(a, parts) {
    const out = {};
    parts.forEach(p => {
      const code = this.norm(p.code).replace(/\s/g, '');
      const re = new RegExp('(^|[^a-z0-9])' + code.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/(\d+)$/, ' ?$1') + '($|[^0-9])');
      const c = a.header.map((_, i) => i).filter(i => i !== a.mssvCol).find(i => re.test(this.norm(a.header[i])));
      out[p.cloId] = c === undefined ? -1 : c;
    });
    return out;
  },

  /**
   * Dựng danh sách điền lưới từ bảng đã phân tích.
   * map = {mssvCol, scoreCol} (cột thường) hoặc {mssvCol, partCols:{cloId: col}} (cột chấm theo CLO).
   * scale: nhân hệ số (vd thang 100 → 10 dùng 0.1). Trả {rows, dupes}.
   */
  fromTable(a, map, scale) {
    const k = scale || 1, seen = {}, dupes = [];
    const rows = [];
    a.data.forEach(r => {
      const mssv = this.cleanMssv(r[map.mssvCol]);
      if (!this.isMssv(mssv)) return;
      if (seen[mssv]) dupes.push(mssv);
      seen[mssv] = 1;
      const val = c => { if (c == null || c < 0) return undefined; const v = this.num(r[c]); return v === null ? null : (Number.isNaN(v) ? r[c] : Math.round(v * k * 100) / 100); };
      if (map.partCols) { const p = {}; Object.keys(map.partCols).forEach(id => { p[id] = val(map.partCols[id]); }); rows.push({ mssv, parts: p }); }
      else rows.push({ mssv, score: val(map.scoreCol) });
    });
    return { rows, dupes };
  },

  /**
   * Từ kết quả Kiểm tra online (cloKtScores). Cột thường/gán tỉ lệ: điểm thang 10.
   * Cột chấm theo CLO: phần CLO = (điểm SV đạt ở các câu thuộc CLO / điểm tối đa các câu đó) × điểm tối đa của phần.
   * parts = [{cloId, code, max}]; trả {rows, missing:[mã CLO của cột mà đề không có câu nào]}.
   */
  fromKt(kt, parts) {
    const byClo = {};
    kt.clos.forEach(c => { if (c.cloId) byClo[c.cloId] = c; });
    const missing = parts.filter(p => !byClo[p.cloId]).map(p => p.code);
    const rows = kt.rows.map(r => {
      if (!parts.length) return { mssv: r.mssv, score: r.score10 };
      const p = {};
      parts.forEach(x => {
        const c = byClo[x.cloId];
        p[x.cloId] = !c || !c.maxPoints ? undefined : Math.round((r.clo[c.code] || 0) / c.maxPoints * x.max * 100) / 100;
      });
      return { mssv: r.mssv, parts: p };
    });
    return { rows, missing };
  }
};

if (typeof module !== 'undefined') module.exports = ScoreImport;
