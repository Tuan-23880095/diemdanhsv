// tools/test_score_import.js — kiểm thử js/models/ScoreImport.js (nhập điểm từ CSV / Kiểm tra online).
//   node tools/test_score_import.js   (dùng thêm mẫu do tools/smoke_clo.php xuất: clo-kt-sample.json, nếu có)
const S = require('../js/models/ScoreImport.js');
const fs = require('fs'), os = require('os'), path = require('path');
let pass = 0, fail = 0;
const check = (n, ok, d) => { if (ok) { pass++; console.log('  PASS  ' + n); } else { fail++; console.log('  FAIL  ' + n, d === undefined ? '' : JSON.stringify(d)); } };

// 1. CSV Excel tiếng Việt: BOM, dấu ;, có dòng tiêu đề phụ, MSSV có dấu nháy, điểm dấu phẩy
const csv1 = '﻿BẢNG ĐIỂM GIỮA KỲ;;;\nSTT;MSSV;Họ và tên;Giữa kỳ;Ghi chú\n1;\'26160001;Nguyễn Văn An;8,5;\n2;26160002;"Trần, Thị Bình";7;vắng\n3;26160003;Lê Châu;;\n';
const a1 = S.analyze(S.parseCsv(csv1));
check('nhận dấu ; và bỏ BOM, tìm đúng tiêu đề', a1.header[1] === 'MSSV' && a1.data.length === 3, a1.header);
check('cột MSSV = 1, cột số gồm STT và Giữa kỳ', a1.mssvCol === 1 && a1.numCols.join() === '0,3', a1.numCols);
check('đoán cột điểm theo tên cột "Giữa kỳ"', S.guessScoreCol(a1, 'Giữa kỳ') === 3);
const r1 = S.fromTable(a1, { mssvCol: 1, scoreCol: 3 });
check('MSSV bỏ dấu nháy; 8,5 → 8.5; ô trống → null', r1.rows[0].mssv === '26160001' && r1.rows[0].score === 8.5 && r1.rows[2].score === null, r1.rows);
check('ô có dấu phẩy trong ngoặc kép không làm lệch cột', r1.rows[1].score === 7);

// 2. Dán từ Excel (tab), không tiêu đề, thang 100
const a2 = S.analyze(S.parseCsv('26160001\t85\n26160002\t70\n26160001\t90\n'));
const r2 = S.fromTable(a2, { mssvCol: a2.mssvCol, scoreCol: S.guessScoreCol(a2, 'x') }, 0.1);
check('không tiêu đề: tự tìm cột MSSV và cột điểm', a2.mssvCol === 0 && r2.rows[0].score === 8.5, a2);
check('báo MSSV trùng', r2.dupes.join() === '26160001');

// 3. Cột chấm theo CLO: tiêu đề "CLO1", "Điểm CLO2"
const a3 = S.analyze(S.parseCsv('MSSV,Họ tên,CLO1,Điểm CLO2,CLO10\n26160001,An,3.5,5,1\n26160002,Bình,abc,4.5,\n'));
const pc = S.guessPartCols(a3, [{ cloId: 'X1', code: 'CLO1' }, { cloId: 'X2', code: 'CLO2' }, { cloId: 'X3', code: 'CLO3' }]);
check('ghép cột theo mã CLO (CLO1 ≠ CLO10), CLO thiếu → -1', pc.X1 === 2 && pc.X2 === 3 && pc.X3 === -1, pc);
const r3 = S.fromTable(a3, { mssvCol: 0, partCols: pc });
check('giá trị chữ giữ nguyên để lưới báo đỏ; cột không ghép → bỏ qua', r3.rows[1].parts.X1 === 'abc' && r3.rows[0].parts.X3 === undefined && r3.rows[0].parts.X2 === 5, r3.rows);

// 4. Kiểm tra online
const kt = fs.existsSync(path.join(os.tmpdir(), 'clo-kt-sample.json')) ? JSON.parse(fs.readFileSync(path.join(os.tmpdir(), 'clo-kt-sample.json'), 'utf8')) : {
  clos: [{ code: 'CLO1', cloId: 'C1', maxPoints: 4 }, { code: 'CLO2', cloId: 'C2', maxPoints: 6 }],
  rows: [{ mssv: '99600001', score10: 7, clo: { CLO1: 4, CLO2: 3 } }, { mssv: '99600002', score10: 4.5, clo: { CLO1: 1.5, CLO2: 3 } }] };
const c1 = kt.clos.find(c => c.code === 'CLO1').cloId, c2 = kt.clos.find(c => c.code === 'CLO2').cloId;
const k1 = S.fromKt(kt, []);
check('kiemtra → cột thường: lấy điểm thang 10', k1.rows.find(r => r.mssv === '99600001').score === 7);
const k2 = S.fromKt(kt, [{ cloId: c1, code: 'CLO1', max: 4 }, { cloId: c2, code: 'CLO2', max: 6 }, { cloId: 'ZZ', code: 'CLO9', max: 0 }]);
const sv1 = k2.rows.find(r => r.mssv === '99600001').parts, sv2 = k2.rows.find(r => r.mssv === '99600002').parts;
check('kiemtra → chấm theo CLO: SV1 CLO1 4/4×4 = 4, CLO2 3/6×6 = 3', sv1[c1] === 4 && sv1[c2] === 3, sv1);
check('SV2 CLO1 1,5/4×4 = 1,5; tổng phần = 4,5 = điểm thang 10', sv2[c1] === 1.5 && sv2[c1] + sv2[c2] === 4.5, sv2);
check('CLO của cột không có trong đề → báo thiếu', k2.missing.join() === 'CLO9');
const k3 = S.fromKt(kt, [{ cloId: c1, code: 'CLO1', max: 5 }, { cloId: c2, code: 'CLO2', max: 5 }]);
check('tỉ lệ phần khác tỉ lệ đề: quy đổi theo % đạt (SV1 CLO2 3/6 → 2,5/5)', k3.rows.find(r => r.mssv === '99600001').parts[c2] === 2.5);
console.log('\nKết quả: ' + pass + ' PASS, ' + fail + ' FAIL');
process.exit(fail ? 1 : 0);
