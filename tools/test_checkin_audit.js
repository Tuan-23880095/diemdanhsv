// tools/test_checkin_audit.js — kiểm thử js/models/CheckinAudit.js (xếp loại tab "Đối chiếu giờ").
//   node tools/test_checkin_audit.js [đường-dẫn-json]   (json mặc định do tools/smoke_checkin_audit.php xuất)
const A = require('../js/models/CheckinAudit.js');
const os = require('os'), fs = require('fs'), path = require('path');
const file = process.argv[2] || path.join(os.tmpdir(), 'audit-sample.json');
const data = JSON.parse(fs.readFileSync(file, 'utf8'));
let pass = 0, fail = 0;
const check = (n, ok, d) => { if (ok) { pass++; console.log('  PASS  ' + n); } else { fail++; console.log('  FAIL  ' + n, d === undefined ? '' : JSON.stringify(d)); } };
const get = (rows, ss, m) => rows.find(r => r.sessionId === ss && r.mssv === m);

let rows = A.classify(data, { basis: 'schedule', lateMin: 15, earlyMin: 30 });
let r1 = get(rows, 'AUD_SS1', '99500001'), r2 = get(rows, 'AUD_SS1', '99500002'), r3 = get(rows, 'AUD_SS1', '99500003');
check('lịch 07:30: SV1 07:28 → đúng giờ, lệch -2', r1.verdict === 'ONTIME' && r1.deltaMin === -2, r1);
check('lịch 07:30 +15: SV2 07:52 → trễ 23 phút', r2.verdict === 'LATE' && r2.deltaMin === 23 && r2.verdictLabel === 'Trễ 23 phút', r2);
check('SV3 không bản ghi → vắng', r3.verdict === 'ABSENT' && r3.suspect === '', r3);
check('SV1 nghi vấn cao vì chung thiết bị', r1.suspect === 'high' && r1.flags.some(f => /Cùng thiết bị với 99500002/.test(f.text)), r1.flags);
check('SV2 có cờ ngoài phạm vi 850 m + gửi lại từ thiết bị khác', /850 m/.test(r2.flags.map(f => f.text).join()) && r2.flags.some(f => f.text === 'Gửi lại từ thiết bị khác'), r2.flags);
check('SV2 không còn trong lớp được gắn cờ', r2.flags.some(f => /danh sách lớp/.test(f.text)));
const r4 = get(rows, 'AUD_SS9', '99500004');
check('N13 13:05 vs 13:00 → đúng giờ, cờ "Không gửi vị trí" mức cần xem', r4.verdict === 'ONTIME' && r4.suspect === 'mid', r4);

rows = A.classify(data, { basis: 'schedule', lateMin: 0, earlyMin: 30 });
check('ngưỡng 0 phút → N13 13:05 thành trễ 5 phút; hệ thống ghi Có mặt → khác hệ thống', get(rows, 'AUD_SS9', '99500004').verdict === 'LATE' && get(rows, 'AUD_SS9', '99500004').mismatch);

rows = A.classify(data, { basis: 'key', lateMin: 15, earlyMin: 30 });
r1 = get(rows, 'AUD_SS1', '99500001'); r2 = get(rows, 'AUD_SS1', '99500002');
check('mốc mở mã 07:25 → SV1 lệch +3, đúng giờ (trễ sau 07:40)', r1.deltaMin === 3 && r1.verdict === 'ONTIME', r1);
check('mốc mở mã: SV2 07:52 > 07:40 → trễ', r2.verdict === 'LATE', r2);
check('buổi không có mã + basis key → chưa có giờ chuẩn', get(rows, 'AUD_SS9', '99500004').verdict === 'NOREF');

// Trường hợp tự dựng
const s = { sessionId: 'X', date: '2026-12-01', startTime: '07:30', endTime: '09:00', keys: [] };
const base = { sessionId: 'X', mssv: '1', fullName: 'A', enrolled: true, status: 'PRESENT', device: 'd', sharedWith: [], note: '' };
const c = (o, opt) => A.classifyRow(Object.assign({}, base, o), s, Object.assign({ basis: 'schedule', lateMin: 15, earlyMin: 30 }, opt));
check('sau giờ kết thúc → Sau giờ học', c({ checkInTime: '2026-12-01T09:10:00' }).verdict === 'AFTER');
check('quá sớm 50 phút → cờ quá sớm', c({ checkInTime: '2026-12-01T06:40:00' }).flags.some(f => /Quá sớm 50/.test(f.text)));
check('khác ngày học → cờ', c({ checkInTime: '2026-12-02T07:31:00' }).flags.some(f => /khác ngày học/.test(f.text)));
check('điểm danh tay (không có giờ) → MANUAL', c({ checkInTime: '' }).verdict === 'MANUAL');
check('EXCUSED → vắng có phép', c({ status: 'EXCUSED', checkInTime: '' }).verdict === 'EXCUSED');
check('không có mã thiết bị → cờ', c({ checkInTime: '2026-12-01T07:31:00', device: '' }).flags.some(f => /mã thiết bị/.test(f.text)));
check('đúng 15 phút vẫn đúng giờ; 15 phút 1 giây là trễ', c({ checkInTime: '2026-12-01T07:45:00' }).verdict === 'ONTIME' && c({ checkInTime: '2026-12-01T07:45:01' }).verdict === 'LATE');

rows = A.classify(data, { basis: 'schedule', lateMin: 15, earlyMin: 30 });
const sum = A.summary(rows);
check('tổng hợp: 6 lượt (SV2 đã rút → không tính buổi 2), 2 đúng giờ, 1 trễ, 3 vắng', sum.total === 6 && sum.ONTIME === 2 && sum.LATE === 1 && sum.ABSENT === 3, sum);
const st = A.byStudent(rows);
check('theo SV: nghi vấn cao xếp đầu', st[0].high === 1, st[0]);
const csv = A.toCsv(rows, 'detail');
check('CSV có BOM, tiêu đề tiếng Việt, 7 dòng', csv.charCodeAt(0) === 0xFEFF && csv.includes('Giờ điểm danh') && csv.split('\r\n').length === 7);
check('CSV theo SV', A.toCsv(st, 'student').includes('Tổng phút trễ'));
console.log('\nKết quả: ' + pass + ' PASS, ' + fail + ' FAIL');
process.exit(fail ? 1 : 0);
