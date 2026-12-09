/* js/oppm/oppm-gv-kiem-dinh.js — Tab "Kiểm định thang" của oppm/gv.html (OPPM giai đoạn 4, docs/04 mục 49, docs/09):
 * mở/đóng khảo sát cuối kỳ; bảng kiểm định chỉ dùng dữ liệu người học đồng ý nghiên cứu:
 * độ tin cậy (Cronbach α), đồng thuận hệ thống–giảng viên (kappa trọng số), tự đánh giá so với bạn chấm, hệ số f,
 * mô tả và tương quan các thành phần điểm, tiến bộ đầu → cuối kỳ, phân tích câu trắc nghiệm, khảo sát SUS;
 * xuất dữ liệu nghiên cứu dạng dài (ẩn danh). Mỗi lần xem/xuất ghi nhật ký quản trị. */
(() => {
  const $ = id => document.getElementById(id);
  const { esc } = OppmSheet;
  const G = () => window.OppmGV;
  const fmt = (v, d = 2) => v == null ? '—' : Number(v).toLocaleString('vi-VN', { maximumFractionDigits: d, minimumFractionDigits: 0 });
  const pct = v => v == null ? '—' : Math.round(v * 100) + '%';
  const th = 'px-2 py-1 text-left', td = 'px-2 py-1';
  const S = { d: null };

  // Ngưỡng diễn giải thông dụng — chỉ để đọc nhanh, cỡ mẫu nhỏ thì thận trọng.
  const alphaTag = a => a == null ? '' : a >= 0.8 ? 'tốt' : a >= 0.7 ? 'chấp nhận được' : a >= 0.6 ? 'yếu' : 'chưa đạt';
  const kappaTag = k => k == null ? '' : k > 0.8 ? 'gần như hoàn toàn' : k > 0.6 ? 'khá cao' : k > 0.4 ? 'trung bình' : k > 0.2 ? 'thấp' : 'rất thấp';
  const dTag = d => d == null ? '' : Math.abs(d) >= 0.8 ? 'lớn' : Math.abs(d) >= 0.5 ? 'vừa' : Math.abs(d) >= 0.2 ? 'nhỏ' : 'không đáng kể';
  const tag = (t, good) => t ? ' <span class="rounded px-1.5 py-0.5 text-xs ' + (good ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800') + '">' + esc(t) + '</span>' : '';
  const card = (title, html, note) => '<div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm"><h3 class="font-bold">' + title + '</h3>' + (note ? '<p class="text-xs text-slate-500">' + note + '</p>' : '') + '<div class="mt-2 overflow-x-auto text-sm">' + html + '</div></div>';
  const alphaLine = (name, a) => !a ? '<p>' + name + ': chưa đủ dữ liệu (cần ≥ 3 người/phiếu có đủ mọi mục).</p>'
    : '<p>' + name + ': <b>α = ' + fmt(a.alpha, 3) + '</b>' + tag(alphaTag(a.alpha), a.alpha >= 0.7) + ' <span class="text-slate-500">(n = ' + a.n + ', ' + a.k + ' mục)</span></p>';
  const bars = dist => '<div class="flex h-4 w-40 overflow-hidden rounded bg-slate-100">' + [1, 2, 3, 4].map(l => {
    const tot = [1, 2, 3, 4].reduce((s, x) => s + (dist[x] || 0), 0);
    return tot ? '<div title="mức ' + l + ': ' + (dist[l] || 0) + '" style="width:' + ((dist[l] || 0) / tot * 100) + '%" class="' + ['', 'bg-red-400', 'bg-amber-400', 'bg-sky-400', 'bg-emerald-500'][l] + '"></div>' : '';
  }).join('') + '</div>';

  async function load(gid) {
    try {
      S.d = await G().api.get('oppmGvValidity', G().C({ groupAsgId: gid || $('kd-asg').value || '' }));
      render();
    } catch (e) { G().fail(e); }
  }

  function render() {
    const d = S.d, st = d.stats, L = d.labels;
    $('kd-asg').innerHTML = d.groups.map(g => '<option value="' + esc(g.assignmentId) + '"' + (g.assignmentId === d.groupAsgId ? ' selected' : '') + '>' + esc(g.title) + '</option>').join('') || '<option value="">(chưa có dự án nhóm)</option>';
    $('kd-survey').textContent = d.surveyOpen ? 'Đóng khảo sát cuối kỳ' : 'Mở khảo sát cuối kỳ';
    $('kd-survey').className = 'rounded-lg px-3 py-1.5 text-sm font-semibold ' + (d.surveyOpen ? 'bg-emerald-600 text-white hover:bg-emerald-700' : 'border border-slate-300 bg-white hover:border-blue-600');
    $('kd-n').innerHTML = 'Dữ liệu dùng: <b>' + d.consented + '/' + d.learners + '</b> người học đã đồng ý cho dùng dữ liệu nghiên cứu (theo Thỏa thuận). Người không đồng ý không có mặt trong mọi số liệu dưới đây.';
    const box = $('kd-body');
    if (!st) { box.innerHTML = '<p class="rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600">Chưa có người học nào đồng ý cho dùng dữ liệu nghiên cứu.</p>'; return; }
    let h = '';
    // 1. Phiếu OPPM
    const A = st.sheets.agreement;
    h += card('1. Phiếu OPPM — hệ thống so với giảng viên (NL1–NL6)',
      '<p class="mb-2">' + st.sheets.n + ' phiếu đã duyệt. Tương quan điểm hệ thống – điểm GV: <b>r = ' + fmt(st.sheets.scoreR, 3) + '</b>.</p>' + alphaLine('Độ tin cậy NL1–NL6 (theo mức GV, đơn vị = phiếu)', st.sheets.alpha) +
      '<table class="mt-2 min-w-full"><thead><tr class="bg-slate-100"><th class="' + th + '">Năng lực</th><th class="' + th + '">n</th><th class="' + th + '">Khớp đúng</th><th class="' + th + '">Khớp ±1</th><th class="' + th + '">Kappa trọng số</th><th class="' + th + '">Hệ thống − GV</th><th class="' + th + '">Phân bố mức GV (1→4)</th></tr></thead><tbody>' +
      Object.keys(L.nl).concat(['ALL']).map(k => { const a = A[k]; return '<tr class="border-b' + (k === 'ALL' ? ' font-semibold' : '') + '"><td class="' + td + '">' + (k === 'ALL' ? 'Chung' : esc(k + ' ' + L.nl[k])) + '</td>' +
        (a ? '<td class="' + td + '">' + a.n + '</td><td class="' + td + '">' + pct(a.exact) + '</td><td class="' + td + '">' + pct(a.adjacent) + '</td><td class="' + td + '">' + fmt(a.qwk, 3) + tag(kappaTag(a.qwk), a.qwk > 0.6) + '</td><td class="' + td + '">' + fmt(a.meanDiff) + '</td>' : '<td colspan="5" class="' + td + ' text-slate-400">chưa có</td>') +
        '<td class="' + td + '">' + (k === 'ALL' ? '' : bars(st.sheets.dist[k] || {})) + '</td></tr>'; }).join('') + '</tbody></table>',
      '"Hệ thống − GV" dương: hệ thống chấm cao hơn GV. Kappa > 0,6 cho thấy phần tự động có thể dùng làm gợi ý tin cậy cho tiêu chí đó. ' +
      'Kappa gần 0 dù khớp ±1 cao thường do một bên gần như chỉ chấm một mức (xem cột phân bố) — khi đó cần thêm kiểm tra tự động cho tiêu chí, không phải GV chấm sai.');
    // 2. Kỹ năng nhóm & thái độ
    const sk = st.skills;
    h += card('2. Kỹ năng làm việc nhóm & tự học, thái độ', alphaLine('Độ tin cậy KN1–KN4, KN6', sk.alphaKN) + alphaLine('Độ tin cậy TD1–TD3', sk.alphaTD) +
      '<table class="mt-2 min-w-full"><thead><tr class="bg-slate-100"><th class="' + th + '">Tiêu chí</th><th class="' + th + '">Phân bố mức cuối</th><th class="' + th + '">Tự − bạn (độ lệch)</th><th class="' + th + '">r tự–bạn</th><th class="' + th + '">Hệ thống–GV: khớp ±1 / kappa</th></tr></thead><tbody>' +
      Object.keys(L.kn).concat(Object.keys(L.td)).map(k => { const sp = sk.selfPeer[k], sg = sk.sysGv[k];
        return '<tr class="border-b"><td class="' + td + '">' + esc(k + ' ' + (L.kn[k] || L.td[k])) + '</td><td class="' + td + '">' + bars(sk.dist[k] || {}) + '</td>' +
          '<td class="' + td + '">' + (sp ? fmt(sp.bias) + ' <span class="text-xs text-slate-500">(n ' + sp.n + ')</span>' : '—') + '</td><td class="' + td + '">' + (sp ? fmt(sp.r, 3) : '—') + '</td>' +
          '<td class="' + td + '">' + (sg ? pct(sg.adjacent) + ' / ' + fmt(sg.qwk, 3) + ' <span class="text-xs text-slate-500">(n ' + sg.n + ')</span>' : '—') + '</td></tr>'; }).join('') + '</tbody></table>' +
      (sk.f ? '<p class="mt-2">Hệ số đóng góp f (chưa giới hạn): trung bình ' + fmt(sk.f.mean, 3) + ', độ lệch chuẩn ' + fmt(sk.f.sd, 3) + ', từ ' + fmt(sk.f.min, 3) + ' đến ' + fmt(sk.f.max, 3) +
        '; chạm sàn ' + sk.f.atMin + ' người, chạm trần ' + sk.f.atMax + ' người (n = ' + sk.f.n + ').</p>' : ''),
      'Độ lệch "tự − bạn" dương: người học tự chấm mình cao hơn bạn chấm (thang 1–4). Nhiều người chạm trần/sàn f: cân nhắc nới giới hạn hoặc xem lại cách nhóm chấm.');
    // 3. Thành phần điểm
    const R = st.results, P = ['G', 'I', 'C', 'K', 'T', 'final'], PN = { G: 'G nhóm', I: 'I cá nhân', C: 'C cơ bản', K: 'K kỹ năng', T: 'T thái độ', final: 'Điểm cuối' };
    const pp = R.prepost;
    h += card('3. Thành phần điểm và tiến bộ',
      '<table class="min-w-full"><thead><tr class="bg-slate-100"><th class="' + th + '"></th><th class="' + th + '">n</th><th class="' + th + '">TB</th><th class="' + th + '">ĐLC</th><th class="' + th + '">Thấp nhất</th><th class="' + th + '">Cao nhất</th>' +
      P.map(b => '<th class="' + th + '">r với ' + b + '</th>').join('') + '</tr></thead><tbody>' +
      P.map(a => '<tr class="border-b"><td class="' + td + ' font-semibold">' + PN[a] + '</td><td class="' + td + '">' + R.desc[a].n + '</td><td class="' + td + '">' + fmt(R.desc[a].mean) + '</td><td class="' + td + '">' + fmt(R.desc[a].sd) + '</td><td class="' + td + '">' + fmt(R.desc[a].min) + '</td><td class="' + td + '">' + fmt(R.desc[a].max) + '</td>' +
        P.map(b => '<td class="' + td + (a === b ? ' text-slate-300' : '') + '">' + fmt(R.corr[a][b], 2) + '</td>').join('') + '</tr>').join('') + '</tbody></table>' +
      (pp ? '<p class="mt-2"><b>Tiến bộ phiếu cá nhân đầu kỳ → cuối kỳ:</b> ' + fmt(pp.meanBefore) + ' → ' + fmt(pp.meanAfter) + ' (chênh ' + fmt(pp.meanDiff) + '; d<sub>z</sub> = ' + fmt(pp.dz, 2) + tag(dTag(pp.dz) ? 'hiệu ứng ' + dTag(pp.dz) : '', Math.abs(pp.dz || 0) >= 0.5) +
        '; t = ' + fmt(pp.t, 2) + ', bậc tự do ' + (pp.n - 1) + ', n = ' + pp.n + ' cặp).</p>' : '<p class="mt-2 text-slate-500">Chưa có cặp phiếu đầu kỳ – cuối kỳ (cần tính điểm với cả hai bài giao).</p>'),
      'Số liệu lấy từ lần "Tính điểm" gần nhất ở tab Chấm & tổng hợp. Tương quan quá cao giữa hai thành phần (> 0,9) có thể là đo trùng một điều.');
    // 4. Câu trắc nghiệm
    h += card('4. Câu trắc nghiệm kỹ năng cơ bản', st.quiz.length ? st.quiz.map(q => '<p class="mt-2 font-semibold">' + esc(q.code + ' — ' + q.title) + ' <span class="font-normal text-slate-500">(n = ' + q.n + ', đúng trung bình ' + fmt(q.meanCorrect) + ' câu)</span></p>' +
      alphaLine('Độ tin cậy (KR-20)', q.alpha) +
      '<table class="min-w-full"><thead><tr class="bg-slate-100"><th class="' + th + '">Câu</th><th class="' + th + '">Độ khó p (tỉ lệ đúng)</th><th class="' + th + '">Độ phân biệt r</th><th class="' + th + '">Cần xem</th></tr></thead><tbody>' +
      q.items.map(i => '<tr class="border-b"><td class="' + td + '">' + esc(i.id) + '</td><td class="' + td + '">' + fmt(i.p) + '</td><td class="' + td + '">' + fmt(i.rpb, 3) + '</td><td class="' + td + ' text-amber-800">' + esc(i.flags.join(', ')) + '</td></tr>').join('') + '</tbody></table>').join('')
      : '<p class="text-slate-500">Chưa có bài trắc nghiệm nào được làm.</p>', 'Dùng lần nộp đầu tiên của mỗi người. p < 0,2 quá khó, p > 0,9 quá dễ; r < 0,2: câu phân biệt kém, nên xem lại đáp án hoặc cách hỏi.');
    // 5. Khảo sát
    const sv = st.survey;
    h += card('5. Khảo sát cuối kỳ', sv.n ? '<p>' + sv.n + ' phiếu. <b>Điểm SUS trung bình ' + fmt(sv.susMean, 1) + '/100</b> (độ lệch chuẩn ' + fmt(sv.susSd, 1) + ')' + tag(sv.susLabel, sv.susMean >= 71) + '</p>' + alphaLine('Độ tin cậy SUS', sv.susAlpha) +
      '<table class="mt-2 min-w-full"><thead><tr class="bg-slate-100"><th class="' + th + '">Mức hữu ích</th><th class="' + th + '">TB (1–5)</th><th class="' + th + '">Đồng ý (4–5)</th></tr></thead><tbody>' +
      Object.entries(L.use).map(([k, t]) => '<tr class="border-b"><td class="' + td + '">' + esc(t) + '</td><td class="' + td + '">' + fmt(sv.use[k].mean) + '</td><td class="' + td + '">' + pct(sv.use[k].agree) + '</td></tr>').join('') + '</tbody></table>' +
      Object.entries(L.open).map(([k, t]) => (sv.open[k] || []).length ? '<details class="mt-2"><summary class="cursor-pointer font-semibold">' + esc(t) + ' (' + sv.open[k].length + ')</summary><ul class="ml-5 list-disc">' + sv.open[k].map(x => '<li>' + esc(x) + '</li>').join('') + '</ul></details>' : '').join('')
      : '<p class="text-slate-500">Chưa có phiếu khảo sát.</p>', 'SUS (Brooke, 1996): ≥ 85 xuất sắc, ≥ 71 tốt, ≥ 51 tạm được (Bangor và cộng sự, 2009). Câu trả lời mở không kèm tên, thứ tự đã xáo.');
    box.innerHTML = h;
  }

  async function toggleSurvey() {
    try {
      const r = await G().api.post('oppmGvSurveyOpen', G().C({ open: !S.d.surveyOpen }));
      G().msg(r.surveyOpen ? 'Đã mở khảo sát: người học thấy thông báo ở trang chính và phiếu ở tab Kết quả.' : 'Đã đóng khảo sát.', 'ok');
      await load();
    } catch (e) { G().fail(e); }
  }

  async function exportLong() {
    try {
      const r = await G().api.get('oppmGvExportLong', G().C({ groupAsgId: $('kd-asg').value || '' }));
      const a = document.createElement('a');
      a.href = URL.createObjectURL(new Blob([r.csv], { type: 'text/csv;charset=utf-8' }));
      a.download = r.filename; document.body.appendChild(a); a.click(); a.remove();
      G().msg('Đã xuất ' + r.rows + ' dòng quan sát của ' + r.learners + ' người học đồng ý nghiên cứu (mã giả, không MSSV/họ tên).', 'ok');
    } catch (e) { G().fail(e); }
  }

  document.addEventListener('DOMContentLoaded', () => {
    $('kd-asg').onchange = () => load($('kd-asg').value);
    $('kd-survey').onclick = toggleSurvey;
    $('kd-export').onclick = exportLong;
    $('kd-reload').onclick = () => load();
  });

  window.OppmGvKiemDinh = { load: () => load() };
})();
