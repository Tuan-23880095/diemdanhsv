/* js/ui/XlsxWriter.js — Ghi file Excel .xlsx ngay trên trình duyệt, không cần thư viện ngoài.
 *
 * Đủ cho bảng điểm: nhiều trang tính, chữ đậm/nền tiêu đề/khung viền, số thập phân,
 * gộp ô, độ rộng cột, cố định dòng tiêu đề. Nén kiểu "store" (không nén) — file lớn hơn
 * một chút nhưng Excel/LibreOffice/Google Sheets đều mở được.
 *
 *   const blob = XlsxWriter.build([{ name: 'Bảng điểm', cols: [6, 12, 28], freeze: 'A4',
 *     merges: ['A1:C1'], rows: [[{ v: 'TIÊU ĐỀ', s: 'title' }], [], ['STT', 'MSSV', 'Họ tên'], [1, '2616001', 'An']] }]);
 *   XlsxWriter.download(blob, 'bang-diem.xlsx');
 *
 * Ô: giá trị thô (chuỗi/số/null) hoặc { v, s } với s ∈ STYLE (tên kiểu).
 */

const XlsxWriter = (() => {
  // Thứ tự = chỉ số cellXfs trong styles.xml
  const STYLE = { normal: 0, head: 1, cell: 2, num: 3, title: 4, center: 5, italic: 6, cellC: 7, bold: 8, numB: 9, good: 10, bad: 11, int: 12, note: 13 };

  const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]))
    // ký tự điều khiển không hợp lệ trong XML
    .replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F]/g, '');

  const colName = n => { let s = ''; n++; while (n > 0) { const m = (n - 1) % 26; s = String.fromCharCode(65 + m) + s; n = Math.floor((n - 1) / 26); } return s; };

  function sheetXml(sh) {
    const rows = sh.rows || [];
    let x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' +
      '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>';
    if (sh.freeze) {
      const m = /^([A-Z]+)(\d+)$/.exec(sh.freeze);
      const ySplit = +m[2] - 1;
      let xSplit = 0; for (const ch of m[1]) xSplit = xSplit * 26 + (ch.charCodeAt(0) - 64); xSplit--;
      x += '<sheetViews><sheetView workbookViewId="0"><pane' + (xSplit ? ' xSplit="' + xSplit + '"' : '') + (ySplit ? ' ySplit="' + ySplit + '"' : '') +
        ' topLeftCell="' + sh.freeze + '" activePane="bottomRight" state="frozen"/></sheetView></sheetViews>';
    }
    if (sh.cols && sh.cols.length) {
      x += '<cols>' + sh.cols.map((w, i) => '<col min="' + (i + 1) + '" max="' + (i + 1) + '" width="' + (w || 10) + '" customWidth="1"/>').join('') + '</cols>';
    }
    x += '<sheetData>';
    rows.forEach((row, r) => {
      x += '<row r="' + (r + 1) + '"' + (row && row.height ? ' ht="' + row.height + '" customHeight="1"' : '') + '>';
      (row || []).forEach((cell, c) => {
        if (cell === undefined) return;
        const o = (cell !== null && typeof cell === 'object') ? cell : { v: cell };
        const ref = colName(c) + (r + 1);
        const s = STYLE[o.s] != null ? STYLE[o.s] : (typeof o.v === 'number' ? STYLE.num : 0);
        const sa = s ? ' s="' + s + '"' : '';
        if (o.v === null || o.v === undefined || o.v === '') { x += '<c r="' + ref + '"' + sa + '/>'; return; }
        if (typeof o.v === 'number' && isFinite(o.v)) x += '<c r="' + ref + '"' + sa + '><v>' + o.v + '</v></c>';
        else x += '<c r="' + ref + '"' + sa + ' t="inlineStr"><is><t xml:space="preserve">' + esc(o.v) + '</t></is></c>';
      });
      x += '</row>';
    });
    x += '</sheetData>';
    if (sh.merges && sh.merges.length) x += '<mergeCells count="' + sh.merges.length + '">' + sh.merges.map(m => '<mergeCell ref="' + m + '"/>').join('') + '</mergeCells>';
    x += '<pageMargins left="0.5" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/>';
    x += '<pageSetup paperSize="9" orientation="' + (sh.landscape ? 'landscape' : 'portrait') + '" fitToWidth="1" fitToHeight="0"/>';
    return x + '</worksheet>';
  }

  const STYLES_XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' +
    '<numFmts count="1"><numFmt numFmtId="164" formatCode="0.0#"/></numFmts>' +
    '<fonts count="5"><font><sz val="11"/><name val="Times New Roman"/></font><font><b/><sz val="11"/><name val="Times New Roman"/></font>' +
    '<font><b/><sz val="14"/><name val="Times New Roman"/></font><font><i/><sz val="11"/><name val="Times New Roman"/></font>' +
    '<font><b/><sz val="11"/><color rgb="FF0F6B55"/><name val="Times New Roman"/></font></fonts>' +
    '<fills count="5"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>' +
    '<fill><patternFill patternType="solid"><fgColor rgb="FFDCE6F1"/></patternFill></fill>' +
    '<fill><patternFill patternType="solid"><fgColor rgb="FFE2EFDA"/></patternFill></fill>' +
    '<fill><patternFill patternType="solid"><fgColor rgb="FFFCE4D6"/></patternFill></fill></fills>' +
    '<borders count="2"><border/><border><left style="thin"/><right style="thin"/><top style="thin"/><bottom style="thin"/></border></borders>' +
    '<cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="14">' +
    '<xf/>' +                                                                                                     // 0 normal
    '<xf fontId="1" fillId="2" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>' + // 1 head
    '<xf borderId="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>' +   // 2 cell
    '<xf numFmtId="164" borderId="1" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' + // 3 num
    '<xf fontId="2" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' + // 4 title
    '<xf fontId="1" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>' + // 5 center (đậm)
    '<xf fontId="3" applyFont="1" applyAlignment="1"><alignment horizontal="center"/></xf>' +                   // 6 italic
    '<xf borderId="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' + // 7 cellC
    '<xf fontId="1" applyFont="1"/>' +                                                                           // 8 bold
    '<xf numFmtId="164" fontId="1" borderId="1" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' + // 9 numB
    '<xf fontId="4" fillId="3" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' + // 10 good
    '<xf fontId="1" fillId="4" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' + // 11 bad
    '<xf numFmtId="1" borderId="1" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' + // 12 int
    '<xf fontId="3" applyFont="1"/>' +                                                                           // 13 note (nghiêng, trái)
    '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';

  function files(sheets) {
    const names = [];
    const safe = sheets.map((s, i) => {
      let n = String(s.name || ('Sheet' + (i + 1))).replace(/[\\/?*[\]:]/g, ' ').slice(0, 31).trim() || 'Sheet' + (i + 1);
      while (names.indexOf(n) !== -1) n = n.slice(0, 28) + ' ' + (i + 1);
      names.push(n); return n;
    });
    const f = {};
    f['[Content_Types].xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' +
      '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>' +
      '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' +
      '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' +
      sheets.map((s, i) => '<Override PartName="/xl/worksheets/sheet' + (i + 1) + '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>').join('') + '</Types>';
    f['_rels/.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
    f['xl/workbook.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' +
      safe.map((n, i) => '<sheet name="' + esc(n) + '" sheetId="' + (i + 1) + '" r:id="rId' + (i + 1) + '"/>').join('') + '</sheets></workbook>';
    f['xl/_rels/workbook.xml.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' +
      sheets.map((s, i) => '<Relationship Id="rId' + (i + 1) + '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' + (i + 1) + '.xml"/>').join('') +
      '<Relationship Id="rId' + (sheets.length + 1) + '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
    f['xl/styles.xml'] = STYLES_XML;
    sheets.forEach((s, i) => { f['xl/worksheets/sheet' + (i + 1) + '.xml'] = sheetXml(s); });
    return f;
  }

  /* ---- ZIP (store) ---- */
  const CRC = (() => { const t = new Uint32Array(256); for (let n = 0; n < 256; n++) { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; t[n] = c >>> 0; } return t; })();
  const crc32 = b => { let c = 0xFFFFFFFF; for (let i = 0; i < b.length; i++) c = CRC[(c ^ b[i]) & 0xFF] ^ (c >>> 8); return (c ^ 0xFFFFFFFF) >>> 0; };

  function zip(fileMap) {
    const enc = new TextEncoder();
    const parts = [], central = [];
    let offset = 0;
    const u16 = (a, v) => a.push(v & 0xFF, (v >>> 8) & 0xFF);
    const u32 = (a, v) => a.push(v & 0xFF, (v >>> 8) & 0xFF, (v >>> 16) & 0xFF, (v >>> 24) & 0xFF);
    Object.keys(fileMap).forEach(name => {
      const data = enc.encode(fileMap[name]), nb = enc.encode(name), crc = crc32(data);
      const h = []; u32(h, 0x04034b50); u16(h, 20); u16(h, 0x0800); u16(h, 0); u16(h, 0); u16(h, 0x21);
      u32(h, crc); u32(h, data.length); u32(h, data.length); u16(h, nb.length); u16(h, 0);
      parts.push(new Uint8Array(h), nb, data);
      const c = []; u32(c, 0x02014b50); u16(c, 20); u16(c, 20); u16(c, 0x0800); u16(c, 0); u16(c, 0); u16(c, 0x21);
      u32(c, crc); u32(c, data.length); u32(c, data.length); u16(c, nb.length); u16(c, 0); u16(c, 0); u16(c, 0); u16(c, 0); u32(c, 0); u32(c, offset);
      central.push(new Uint8Array(c), nb);
      offset += h.length + nb.length + data.length;
    });
    const csize = central.reduce((s, p) => s + p.length, 0);
    const e = []; u32(e, 0x06054b50); u16(e, 0); u16(e, 0); u16(e, Object.keys(fileMap).length); u16(e, Object.keys(fileMap).length);
    u32(e, csize); u32(e, offset); u16(e, 0);
    return parts.concat(central, [new Uint8Array(e)]);
  }

  return {
    STYLE, colName,
    /** Trả mảng byte (Uint8Array[]) — dùng cho kiểm thử Node. */
    parts: sheets => zip(files(sheets)),
    build: sheets => new Blob(zip(files(sheets)), { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }),
    download(blob, filename) {
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url; a.download = filename;
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 1500);
    }
  };
})();

if (typeof module !== 'undefined') module.exports = XlsxWriter;
