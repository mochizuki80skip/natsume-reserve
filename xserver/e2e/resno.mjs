// Xserver（PHP）版：予約番号（W-1234）と、予約表の WEB予約は姓だけ・電話番号は出さない・来院がないときの連絡（サンプル店舗 S001・見本の名前）
// 例：BASE_URL=http://127.0.0.1:3003 CHROMIUM_PATH=... node e2e/resno.mjs
import { createRequire } from 'node:module';
import { execSync } from 'node:child_process';
const { chromium } = createRequire(new URL('../frontend/package.json', import.meta.url))('playwright');
import { skipWhatsNew } from './seen.mjs';
const B = process.env.BASE_URL ?? 'http://127.0.0.1:3003';
const DB = process.env.DB_NAME ?? 'booking';
const sql = (q) => execSync(`mysql -uroot --default-character-set=utf8mb4 -N ${DB}`, { input: q }).toString().trim();
const br = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
skipWhatsNew(br);
const ok = (l, c, x = '') => { console.log(`${c ? 'PASS' : 'FAIL'} ${l} ${x}`); if (!c) process.exitCode = 1; };
const errs = [];
const api = (p, m, u, b) => p.evaluate(async ([m, u, b]) => { const r = await fetch(u, { method: m, headers: { 'Content-Type': 'application/json' }, body: b ? JSON.stringify(b) : undefined }); return [r.status, await r.json().catch(() => null)]; }, [m, u, b]);
sql('DELETE FROM rate_limit');

// WEB 予約：3 日以上先の月・火・水・金
const WD = (() => { const d = new Date(Date.now() + 9 * 3600e3); d.setUTCDate(d.getUTCDate() + 3); for (;;) { if ([1, 2, 3, 5].includes(d.getUTCDay())) return d.toISOString().slice(0, 10); d.setUTCDate(d.getUTCDate() + 1); } })();
const pub = await (await br.newContext({ viewport: { width: 390, height: 844 } })).newPage(); pub.on('pageerror', (e) => errs.push(e.message));
await pub.goto(`${B}/privacy`);
const wk = (await api(pub, 'GET', `/api/public/S001/week?start=${WD}&kind=NEW`))[1];
const slot = wk.days.flatMap((d) => d.slots.filter((s) => s.status === 'open').map((s) => [d.date, s.time]))[0];
const phone = '090' + String(Date.now()).slice(-8);
const r = await api(pub, 'POST', '/api/public/S001/reserve', { kind: 'NEW', date: slot[0], time: slot[1], name: '見本 番号', phone });
ok('WEB 予約で予約番号（W-4 桁）', r[0] === 200 && /^W-\d{4,5}$/.test(r[1].resNo), JSON.stringify(r[1]).slice(0, 120));
const no = r[1].resNo;
ok('DB には予約番号の数字', sql(`SELECT resNo FROM reservation WHERE id='${r[1].id}'`) === no.slice(2));
const v = (await api(pub, 'GET', `/api/public-reservation/${r[1].token}`))[1];
ok('確認ページの情報に予約番号', v?.resNo === no, JSON.stringify(v).slice(0, 160));
await pub.goto(`${B}/r/${r[1].token}`); await pub.waitForSelector('text=予約番号');
ok('確認ページに予約番号が出る', (await pub.locator('main').innerText()).includes(no));

// 店舗の予約表
const st = await (await br.newContext({ viewport: { width: 1366, height: 1000 } })).newPage(); st.on('pageerror', (e) => errs.push(e.message)); st.on('dialog', (d) => d.accept());
await st.goto(`${B}/admin/login/S001`); await st.fill('input[type=password]', 'password'); await st.click('button[type=submit]'); await st.waitForURL(/admin\/day/);
const day = (await api(st, 'GET', `/api/admin/day?date=${slot[0]}`))[1].data;
const cell = day.cells.find((c) => c.web?.id === r[1].id && !c.text.includes('対応'));
ok('予約表のデータ：姓だけ・予約番号・電話番号なし', cell?.text === '見本（初診）' && cell.web.no === no && !('phone' in cell.web), JSON.stringify(cell));
await st.goto(`${B}/admin/day/${slot[0]}`); await st.waitForSelector('#grid'); await st.waitForTimeout(600);
const td = st.locator(`td[data-cell="${cell.time}:${cell.bed}"]`);
ok('予約表のセル：姓と予約番号（フルネームは出ない）', (await td.locator('input').inputValue()) === '見本（初診）' && (await td.getByLabel(`予約番号 ${no}`).count()) === 1 && !(await st.locator('#grid').innerText()).includes('見本 番号'));
// 姓だけの文字のまま保存されても、DB のフルネームは消えない（ほかのセルと一緒に送られたとき・画面の「元に戻す」など）
await api(st, 'PUT', '/api/admin/cells', { date: slot[0], cells: [{ time: cell.time, bed: cell.bed, text: '見本（初診）', prev: '見本（初診）' }] });
ok('姓だけの文字で上書きしない', sql(`SELECT text FROM cell WHERE reservationId='${r[1].id}' AND text LIKE '見本%'`) === '見本 番号（初診）');
// 来院がないときの連絡：右クリック → 電話番号を見る（記録が残る）
const before = Number(sql("SELECT COUNT(*) FROM access_log WHERE kind='phone'"));
await td.hover(); await td.getByLabel('メニュー', { exact: true }).click();
await st.getByRole('button', { name: /電話番号を見る（来院がないときの連絡）/ }).click();
const dlg = st.getByRole('dialog', { name: 'WEB予約の方への連絡' });
await dlg.waitFor();
const dt = await dlg.innerText();
ok('連絡の画面：姓・予約番号・電話番号（tel:）', dt.includes('見本（初診）') && dt.includes(no) && !dt.includes('見本 番号') && (await dlg.getByRole('link').getAttribute('href')) === `tel:${phone}`, dt);
ok('電話番号を出したことが記録される', Number(sql("SELECT COUNT(*) FROM access_log WHERE kind='phone'")) === before + 1);
await st.screenshot({ path: new URL('./', import.meta.url).pathname + 'out-resno-call.png' });
await dlg.getByRole('button', { name: '閉じる' }).click();
// キャンセル名簿も姓だけ
await api(st, 'POST', '/api/admin/cancel', { date: slot[0], time: cell.time, bed: cell.bed, kind: 'ADVANCE' });
const d2 = (await api(st, 'GET', `/api/admin/day?date=${slot[0]}`))[1].data;
const cx = d2.cancels.find((c) => c.time === cell.time && c.bed === cell.bed);
ok('キャンセル名簿の WEB予約は姓だけ', cx && cx.name === '見本（初診）', JSON.stringify(cx));
ok('画面のエラーなし', errs.length === 0, errs.join(' / '));
await br.close();
console.log(process.exitCode ? 'RESNO FAILED' : 'RESNO OK');
