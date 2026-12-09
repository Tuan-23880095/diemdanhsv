// Kiểm thử thư viện tính toán Trắc địa: node tools/td/test-tracdia-calc.js
const assert = require('assert');
const T = require('../../td/js/tracdia-calc.js');
const near = (a, b, e = 1e-6, m = '') => assert.ok(Math.abs(a - b) <= e, `${m} ${a} ≠ ${b}`);
let n = 0; const t = (name, fn) => { fn(); n++; console.log('✓', name); };

t('dms đọc nhiều kiểu', () => {
  near(T.dms('125 30 15'), 125 + 30 / 60 + 15 / 3600);
  near(T.dms("125°30'15\""), 125.50416666);
  near(T.dms('125-30-15'), 125.50416666);
  near(T.dms('12.5'), 12.5);
  assert.ok(isNaN(T.dms('10 75 00')));
});
t('toDms', () => { assert.strictEqual(T.toDms(125.50416666667), "125°30'15\""); assert.strictEqual(T.toDms(0.0002777778), "0°00'01\""); });
t('2C và hướng TB thông thường', () => {
  const r = T.huongTB('45 10 20', '225 10 10');
  near(r.c2Giay, 10, 1e-6); assert.strictEqual(T.toDms(r.tb), "45°10'15\"");
});
t('2C khi số đọc vắt qua 0°/360°', () => {
  const r = T.huongTB('359 59 50', '180 00 10');   // P+180 = 360°00'10" ≡ 0°00'10"
  near(r.c2Giay, -20, 1e-6); assert.strictEqual(T.toDms(r.tb), "0°00'00\"");
  const r2 = T.huongTB('0 00 10', '179 59 50');
  near(r2.c2Giay, 20, 1e-6); assert.strictEqual(T.toDms(r2.tb), "0°00'00\"");
});
t('góc bằng chuẩn hoá [0,360)', () => { near(T.gocBang('350 00 00', '10 00 00'), 20); near(T.gocBang('10', '350'), 340); });
t('góc đứng thiên đỉnh, MO', () => {
  const r = T.gocDung('85 00 10', '275 00 10');   // T+P = 360°00'20" → MO = +10"
  near(r.moGiay, 10, 1e-6); near(r.z, 85); near(r.v, 5);
});
t('khoảng cách lượng cự', () => {
  const r = T.luongCu(1600, 1450, 1300, 0);
  near(r.n, 0.3); near(r.S, 30); near(r.lechChiGiua, 0);
  near(T.luongCu(1600, 1450, 1300, '10 00 00').S, 30 * Math.cos(Math.PI / 18) ** 2);
});
t('chênh cao lượng giác', () => near(T.chenhCaoLuongGiac(30, '45', 1.5, 1.5), 30, 1e-9));
t('sai số khép cho phép', () => { near(T.fhChoPhep(0.25), 25); near(T.fhChoPhep(4, { theoTram: true }), 20); });
t('bình sai tuyến khép kín', () => {
  const r = T.binhSaiTuyen([1234, -567, -660], [100, 100, 200], 10, null, 25);
  assert.strictEqual(r.fh, 7); assert.strictEqual(r.sumV, -7); assert.deepStrictEqual(r.v, [-2, -2, -3]);
  near(r.H[3], 10, 1e-9); assert.strictEqual(r.dat, true);
});
t('bình sai tuyến phù hợp', () => {
  const r = T.binhSaiTuyen([500, 510], null, 10, 11.000);
  assert.strictEqual(r.fh, 10); near(r.H[2], 11, 1e-9);
});
t('trung bình', () => { const r = T.trungBinh([1, 2, 4]); near(r.tb, 7 / 3); near(r.lechMax, 3); });
console.log(`\n${n} kiểm thử đạt.`);
