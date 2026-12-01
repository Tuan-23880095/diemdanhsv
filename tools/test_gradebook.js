// tools/test_gradebook.js — kiểm thử js/models/GradeBook.js + js/ui/XlsxWriter.js (xuất điểm/CLO).
//   node tools/test_gradebook.js [json]  (json mặc định do tools/smoke_clo.php xuất ra thư mục tạm)
global.XlsxWriter = require('../js/ui/XlsxWriter.js');
const G = require('../js/models/GradeBook.js');
const fs = require('fs'), os = require('os'), path = require('path');
const data = JSON.parse(fs.readFileSync(process.argv[2] || path.join(os.tmpdir(), 'clo-report-sample.json'), 'utf8'));
let pass = 0, fail = 0;
const check = (n, ok, d) => { if (ok) { pass++; console.log('  PASS  ' + n); } else { fail++; console.log('  FAIL  ' + n, d === undefined ? '' : JSON.stringify(d)); } };

check('tách họ / tên', JSON.stringify(G.splitName('Nguyễn Văn An')) === '["Nguyễn Văn","An"]' && G.splitName('An')[1] === 'An');
check('định dạng số kiểu Việt', G.fmt(8.35) === '8,35' && G.fmt(null) === '' && G.fmt(7, 1) === '7,0');
const flat = G.flatRows(data);
check('hợp cột theo tên giữa các lớp', flat.cols.map(c => c.name).join('|') === 'Giữa kỳ|Cuối kỳ|Bài nhóm', flat.cols);
check('mỗi SV một dòng phẳng', flat.rows.length === data.classes.reduce((s, c) => s + c.rows.length, 0));
const gs = G.gradeSheets(data, { unit: 'KHOA ĐỊA CHẤT' });
check('một trang tính bảng điểm cho mỗi lớp', gs.length === data.classes.length && gs[0].name === data.classes[0].classCode);
const head = gs[0].rows.find(r => r[0] && r[0].v === 'STT');
check('tiêu đề cột có trọng số và Điểm HP/chữ/hệ 4', head && head.map(c => c.v).join('|').includes('Giữa kỳ (30%)') && head.map(c => c.v).includes('Điểm chữ'));
check('đầu trang có Quốc hiệu + đơn vị', gs[0].rows[0].some(c => c && c.v === 'CỘNG HÒA XÃ HỘI CHỦ NGHĨA VIỆT NAM') && gs[0].rows[2][0].v === 'KHOA ĐỊA CHẤT');
const cs = G.cloSheets(data);
check('báo cáo CLO 3 trang: tổng hợp, theo SV, ma trận', cs.map(s => s.name).join('|') === 'Tổng hợp CLO|Điểm CLO theo SV|Ma trận đánh giá');
const sumRow = cs[0].rows.find(r => r[0] && r[0].v === 'CLO1');
check('tổng hợp CLO1 có tỉ lệ đạt và kết luận', sumRow && sumRow[6].v === data.cloStats[0].passRate && /Đạt/.test(sumRow[8].v), sumRow);
const ma = cs[2].rows.filter(r => r[1] && r[1].v === 'Cuối kỳ');
check('ma trận ghi phần DIRECT bằng "đ", MAP bằng "%"', ma.length && /đ$/.test(ma[0][4].v) && cs[2].rows.some(r => r[1] && r[1].v === 'Giữa kỳ' && /%$/.test(r[4].v)), ma[0]);
const html = G.printHtml(data, {}, { clo: true, groups: true });
check('bản in: mỗi lớp một trang A4, có chữ ký và bảng CLO', (html.match(/class="a4"/g) || []).length === data.classes.length && html.includes('GIẢNG VIÊN') && html.includes('Kết luận (chỉ tiêu'));
check('bản in thoát ký tự HTML', !G.printHtml({ ...data, course: { ...data.course, name: '<script>' } }, {}, {}).includes('<script>'));
const bytes = Buffer.concat(XlsxWriter.parts(cs).map(p => Buffer.from(p)));
check('file xlsx là ZIP hợp lệ (chữ ký PK)', bytes[0] === 0x50 && bytes[1] === 0x4B && bytes.length > 2000);
fs.writeFileSync(path.join(os.tmpdir(), 'clo-test.xlsx'), bytes);
console.log('\nKết quả: ' + pass + ' PASS, ' + fail + ' FAIL');
process.exit(fail ? 1 : 0);
