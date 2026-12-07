// Xserver（PHP）版：すぐできるセキュリティ対策
// 出力（パスワードの入れ直し・パスワード付き Excel・出したアカウントと日時・電話番号は下 4 桁・記録・大量の出力で止めて本部に知らせる）、
// 画面の電話番号は下 4 桁（「表示」で全部・記録）、一覧を見た記録、パスワードの決まりと変更のお願い、操作がないときのログアウト、
// 患者様の確認ページ（お名前の一部を伏せる・当日まで）、CSP、設定ファイルの権限のチェック
// 例：BASE_URL=http://127.0.0.1:3003 HQ_PASSWORD=... CHROMIUM_PATH=... node e2e/piiguard.mjs
import { createRequire } from 'node:module';
import { execSync } from 'node:child_process';
import crypto from 'node:crypto';
import { exportFetch, openExport } from './exporthelper.mjs';
const { chromium } = createRequire(new URL('../frontend/package.json', import.meta.url))('playwright');
import { skipWhatsNew } from './seen.mjs';
const B = process.env.BASE_URL ?? 'http://127.0.0.1:3003';
const DB = process.env.DB_NAME ?? 'booking';
const HQP = process.env.HQ_PASSWORD ?? 'hq-pass';
const sql = (q) => execSync(`mysql -uroot --default-character-set=utf8mb4 -N ${DB}`, { input: q }).toString().trim();
const br = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
skipWhatsNew(br);
const ok = (l, c, x = '') => { console.log(`${c ? 'PASS' : 'FAIL'} ${l} ${x}`); if (!c) process.exitCode = 1; };
const errs = [];
async function login(code, pass, user, wait = true) {
  const p = await (await br.newContext({ viewport: { width: 1300, height: 950 } })).newPage(); p.on('pageerror', (e) => errs.push(e.message)); p.on('dialog', (d) => d.accept());
  if (user) { await p.goto(`${B}/admin/login`); await p.fill('input[autocomplete="username"]', user); } else await p.goto(`${B}/admin/login/${code}`);
  await p.fill('input[type=password]', pass); await p.click('button[type=submit]');
  if (wait) { await p.waitForURL((u) => !u.pathname.includes('/login')); await p.waitForLoadState('networkidle'); }
  return p;
}
const api = (p, m, u, b, h = {}) => p.evaluate(async ([m, u, b, h]) => { const r = await fetch(u, { method: m, headers: { 'Content-Type': 'application/json', ...h }, body: b ? JSON.stringify(b) : undefined }); return [r.status, await r.json().catch(() => null)]; }, [m, u, b, h]);
sql('DELETE FROM rate_limit; DELETE FROM access_log');

const st = await login('S001', 'password');
const hq = await login('', HQP, 'HQ');
const today = (await api(hq, 'GET', '/api/admin/me'))[1].today;
const sid = sql("SELECT id FROM store WHERE code='S001'");
// 見本の WEB 予約（電話番号つき）と、電話で取った予約（電話番号のメモつき）
sql(`DELETE FROM reservation WHERE id LIKE 'pv%'; DELETE FROM cell WHERE id LIKE 'pvc%';
INSERT INTO reservation (id, storeId, date, time, bed, kind, name, phone, status, viewToken, createdAt) VALUES ('pvr1', '${sid}', '${today}', 600, 1, 'NEW', '見本 太郎', '+819012345678', 'BOOKED', '${'a'.repeat(32)}', NOW());
INSERT INTO cell (id, storeId, date, time, bed, text, reservationId) VALUES ('pvc1', '${sid}', '${today}', 600, 1, '見本 太郎（初）', 'pvr1');
INSERT INTO cell (id, storeId, date, time, bed, text, phone) VALUES ('pvc2', '${sid}', '${today}', 660, 2, '試験 花子', '+819087654321');`);

// ---------- 画面の電話番号は下 4 桁・「表示」で全部（記録） ----------
const day = (await api(st, 'GET', `/api/admin/day?date=${today}`))[1].data.cells;
ok('予約表のデータ：電話番号は下 4 桁だけ', day.find((c) => c.time === 600)?.web?.phone === '…5678' && day.find((c) => c.time === 660)?.phone === '…4321', JSON.stringify(day.filter((c) => c.time >= 600).map((c) => [c.web?.phone, c.phone])));
const list = (await api(st, 'GET', `/api/admin/reservations?tab=web&from=${today}&to=${today}`))[1].rows;
ok('WEB予約一覧：下 4 桁だけで、全部の番号は送らない', list[0]?.phoneText === '…5678' && !('phone' in list[0]), JSON.stringify(list[0]));
ok('「表示」で全部（WEB予約）', (await api(st, 'GET', '/api/admin/phone-reveal?res=pvr1'))[1]?.phone === '090-1234-5678');
ok('「表示」で全部（電話予約のメモ）', (await api(st, 'GET', `/api/admin/phone-reveal?date=${today}&time=660&bed=2`))[1]?.phone === '090-8765-4321');
ok('ほかの店舗の予約は表示できない', (await api(await login('S002', 'password'), 'GET', '/api/admin/phone-reveal?res=pvr1'))[0] === 404);
await st.goto(`${B}/admin/reservations?tab=web&from=${today}&to=${today}`); await st.waitForSelector('table');
await st.getByRole('button', { name: '電話番号を全部表示' }).first().click();
await st.waitForSelector('a[href="tel:09012345678"]');
ok('画面：「表示」を押すと全部の番号（電話をかけられる）', (await st.locator('a[href="tel:09012345678"]').count()) === 1);

// ---------- 出力：パスワードの入れ直し・パスワード付き Excel ----------
const url = `/api/admin/reservations/export?tab=web&from=${today}&to=${today}&format=xlsx`;
ok('許可なしでは出せない', (await st.evaluate(async (u) => (await fetch(u)).status, url)) === 403);
ok('パスワードが違うと許可しない', (await api(st, 'POST', '/api/admin/export-ticket', { password: 'chigau', path: '/api/admin/reservations/export' }))[0] === 400);
ok('出力のアドレス以外は許可しない', (await api(st, 'POST', '/api/admin/export-ticket', { password: 'password', path: '/api/admin/day' }))[0] === 400);
const x = await exportFetch(st, url, 'password', true);
ok('出力したファイルは暗号化されている（Excel のパスワード付きの形）', x.status === 200 && Buffer.from(x.body, 'base64').readUInt32BE(0) === 0xd0cf11e0 && /^[A-Za-z0-9]{4}-[A-Za-z0-9]{4}-[A-Za-z0-9]{4}$/.test(x.filePassword), x.filePassword);
let threw = false; try { openExport(x.body, 'machigai-pass'); } catch { threw = true; }
ok('違うパスワードでは開けない', threw);
const t = openExport(x.body, x.filePassword).text;
ok('画面に出たパスワードで開ける・出したアカウントと日時・社外秘', t.includes('見本 太郎') && t.includes('出力：店舗：S001') && t.includes(today) && t.includes('社外秘'), t.slice(0, 160));
ok('電話番号は下 4 桁（店舗は全部を選べない）', t.includes('…5678') && !t.includes('090-1234-5678'));
ok('同じ許可は 2 回使えない', (await st.evaluate(async (u) => (await fetch(u)).status, `${url}&ticket=${x.ticket}`)) === 403);
const hx = await exportFetch(hq.context().pages()[0] ?? hq, url.replace('/api/admin/reservations', '/api/admin/reservations'), HQP, true);
void hx;
await hq.context().addCookies([{ name: 'bk_store', value: 'S001', url: B }]);
const hf = await exportFetch(hq, url, HQP, true);
ok('本部は電話番号を全部出せる', openExport(hf.body, hf.filePassword).text.includes('090-1234-5678'));

// ---------- 記録 ----------
const lg = (await api(hq, 'GET', '/api/admin/hq/access-log'))[1];
ok('記録：出力（だれが・何を・何件）', lg.rows.some((r) => r.kind === 'export' && r.code === 'S001' && r.target === 'WEB予約一覧' && r.rows === 1), JSON.stringify(lg.rows.filter((r) => r.kind === 'export')));
ok('記録：電話番号の表示', lg.rows.filter((r) => r.kind === 'phone' && r.code === 'S001').length >= 2);
ok('記録：一覧を見た', lg.rows.some((r) => r.kind === 'view' && r.target === '予約・来院ログ'));
ok('記録：本部の記録も残る（電話番号を全部）', lg.rows.some((r) => r.kind === 'export' && r.code === 'HQ' && r.detail.includes('電話番号を全部')));
ok('記録は本部だけ見られる', (await api(st, 'GET', '/api/admin/hq/access-log'))[0] === 403);

// ---------- 大量の出力は止めて本部に知らせる ----------
let stopped = 0;
for (let i = 0; i < 12; i++) { const y = await exportFetch(st, url, 'password'); if (y.status === 429) stopped++; }
ok('短い時間に多くの出力をすると止める', stopped >= 2, String(stopped));
ok('警告が記録に残り、本部の画面に出る', (await api(hq, 'GET', '/api/admin/me'))[1].accessAlerts >= 1 && sql("SELECT COUNT(*) FROM access_log WHERE kind='alert'") >= '1');
await hq.goto(`${B}/admin/hq/overview`); await hq.waitForLoadState('networkidle');
ok('本部の画面に警告の帯', (await hq.getByRole('alert').filter({ hasText: '個人情報の大量の出力・表示を止めた警告' }).count()) === 1);
sql('DELETE FROM rate_limit');

// ---------- 画面：出力の確認ダイアログ ----------
await st.goto(`${B}/admin/reservations?tab=web&from=${today}&to=${today}`); await st.waitForSelector('table');
await st.getByRole('link', { name: 'Excel で保存' }).click();
const dlg = st.getByRole('dialog', { name: '個人情報の出力の確認' });
await dlg.getByLabel('ログインのパスワード').fill('password');
const down = st.waitForEvent('download');
await dlg.getByRole('button', { name: '確認して保存' }).click();
const file = await down;
const shown = await dlg.getByLabel('ファイルのパスワード').innerText();
const fb = (await import('node:fs')).readFileSync(await file.path());
ok('画面：パスワードを入れると保存され、開くパスワードが出る', openExport(fb.toString('base64'), shown.trim()).text.includes('見本 太郎'), shown);
await dlg.getByRole('button', { name: '閉じる' }).click();

// ---------- パスワードの決まり・変更のお願い ----------
ok('短いパスワードは作れない', (await api(hq, 'POST', '/api/admin/hq/accounts', { code: 'mgpv1', name: '見本 MG', password: 'abc12345', role: 'mg', area: '' }))[0] === 400);
ok('1 種類だけのパスワードは作れない', (await api(hq, 'POST', '/api/admin/hq/accounts', { code: 'mgpv1', name: '見本 MG', password: 'abcdefghijklmn', role: 'hq', canManage: false }))[0] === 400);
ok('ID を含むパスワードは作れない', (await api(hq, 'POST', '/api/admin/hq/accounts', { code: 'mgpv1', name: '見本 MG', password: 'Mgpv1-2026-abc', role: 'hq', canManage: false }))[0] === 400);
sql('DROP TRIGGER IF EXISTS e2e_mc_ins; DROP TRIGGER IF EXISTS e2e_mc_upd');
ok('決まりに合うパスワードで作れる', (await api(hq, 'POST', '/api/admin/hq/accounts', { code: 'hqpv1', name: '見本 本部', password: 'Mihon-Honbu-2026', role: 'hq', canManage: false }))[0] === 200);
ok('本部が決めたパスワードは「変更のお願い」', sql("SELECT mustChange FROM admin_account WHERE code='hqpv1'") === '1');
const hn = await login('', 'Mihon-Honbu-2026', 'hqpv1');
await hn.waitForSelector('text=パスワードを変更してください');
ok('本部の人は、変えるまでほかの画面を使えない', (await hn.getByRole('form', { name: 'パスワードの変更' }).count()) === 1 && (await hn.getByRole('link', { name: '本部設定' }).count()) === 0);
const pf = hn.getByRole('form', { name: 'パスワードの変更' });
await pf.getByLabel('今のパスワード').fill('Mihon-Honbu-2026'); await pf.getByLabel('新しいパスワード', { exact: true }).fill('short1'); await pf.getByLabel('新しいパスワード（もう一度）').fill('short1');
await pf.getByRole('button', { name: '変更する' }).click(); await hn.waitForTimeout(500);
ok('決まりに合わない新しいパスワードは断る', (await pf.innerText()).includes('12 文字以上'));
await pf.getByLabel('新しいパスワード', { exact: true }).fill('Atarashii-Pass-77'); await pf.getByLabel('新しいパスワード（もう一度）').fill('Atarashii-Pass-77');
await pf.getByRole('button', { name: '変更する' }).click(); await hn.waitForTimeout(1200);
ok('変えるといつもの画面に戻る', sql("SELECT mustChange FROM admin_account WHERE code='hqpv1'") === '0' && (await hn.getByRole('form', { name: 'パスワードの変更' }).count()) === 0);
const sw = await login('S002', 'password');
ok('店舗は見本のパスワード（password）だと帯で変更のお願い（画面は使える）', (await sw.getByRole('note', { name: 'パスワードの変更のお願い' }).count()) === 1 && (await sw.locator('table').count()) > 0);
sql("UPDATE admin_account SET mustChange = 0; CREATE TRIGGER e2e_mc_ins BEFORE INSERT ON admin_account FOR EACH ROW SET NEW.mustChange = 0; CREATE TRIGGER e2e_mc_upd BEFORE UPDATE ON admin_account FOR EACH ROW SET NEW.mustChange = 0");

// ---------- 操作がないときのログアウト ----------
ok('ログアウトまでの時間（本部 30 分・店舗 2 時間）', (await api(hq, 'GET', '/api/admin/me'))[1].idleMinutes === 30 && (await api(st, 'GET', '/api/admin/me'))[1].idleMinutes === 120);
// サーバー：最後の操作から時間がたったログインは使えない（テスト用の設定の合言葉で、31 分前に操作したログインを作る）
const secret = execSync(`php -r '$c = require "${new URL('../app/config.php', import.meta.url).pathname}"; echo $c["SESSION_SECRET"];'`).toString().trim();
const acc = sql("SELECT CONCAT(id, ' ', sessVer) FROM admin_account WHERE code='HQ'").split(' ');
const now = Math.floor(Date.now() / 1000);
const b64 = (b) => Buffer.from(b).toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
const tok = (la) => { const p = b64(JSON.stringify({ accountId: acc[0], role: 'hq', storeId: null, code: 'HQ', iat: now - 3600, sv: Number(acc[1]), la, exp: now + 3600 })); return `${p}.${b64(crypto.createHmac('sha256', secret).update(p).digest())}`; };
const me = (la, idle) => fetch(`${B}/api/admin/me`, { headers: { Cookie: `bk_session=${tok(la)}`, ...(idle !== undefined ? { 'X-Idle': String(idle) } : {}) } });
ok('サーバー：29 分前の操作なら使える', (await me(now - 29 * 60)).status === 200);
const idleRes = await me(now - 31 * 60);
ok('サーバー：31 分操作がないとログアウト', idleRes.status === 401 && (await idleRes.json()).error === 'idle');
// 画面：時計を進めると、1 分前にお知らせ → ログアウトしてログイン画面へ
const ctx = await br.newContext({ viewport: { width: 1200, height: 900 } });
const ip = await ctx.newPage(); ip.on('pageerror', (e) => errs.push(e.message));
await ip.clock.install();
await ip.goto(`${B}/admin/login`); await ip.fill('input[autocomplete="username"]', 'HQ'); await ip.fill('input[type=password]', HQP); await ip.click('button[type=submit]'); await ip.waitForURL((u) => !u.pathname.includes('/login')); await ip.waitForLoadState('networkidle');
await ip.clock.fastForward('29:10'); await ip.waitForTimeout(300);
ok('画面：まもなくログアウトのお知らせ', (await ip.getByRole('alert').filter({ hasText: 'まもなくログアウト' }).count()) === 1);
await ip.clock.fastForward('01:10');
await ip.waitForURL(/\/admin\/login\?idle=1/, { timeout: 15000 });
ok('画面：ログイン画面に戻り、理由が出る', (await ip.locator('main').innerText()).includes('操作がない時間が続いたため'));

// ---------- 患者様の確認ページ ----------
const v = await (await fetch(`${B}/api/public-reservation/${'a'.repeat(32)}`)).json();
ok('確認ページ：お名前は一部を伏せる', v.name === '見本 太●', v.name);
const pub = await (await br.newContext({ viewport: { width: 390, height: 800 } })).newPage(); pub.on('pageerror', (e) => errs.push(e.message));
await pub.goto(`${B}/r/${'a'.repeat(32)}`); await pub.waitForSelector('text=ご予約の確認');
ok('確認ページ：セキュリティ強化のお知らせ', (await pub.getByRole('note', { name: 'セキュリティ強化のお知らせ' }).innerText()).includes('ご来院日の当日まで'));
sql(`UPDATE reservation SET date = DATE_SUB('${today}', INTERVAL 1 DAY) WHERE id = 'pvr1'`);
ok('確認ページ：ご来院日の翌日からは見られない', (await (await fetch(`${B}/api/public-reservation/${'a'.repeat(32)}`)).json()).state === 'ENDED');

// ---------- CSP・設定ファイルの権限 ----------
const csp = (await fetch(`${B}/admin/login`)).headers.get('content-security-policy') ?? '';
ok('CSP：読み込むプログラムを自分のサイトに限る', csp.includes("script-src 'self'") && csp.includes("default-src 'self'") && csp.includes("object-src 'none'"), csp);
const cfg = new URL('../app/config.php', import.meta.url).pathname;
execSync(`chmod 644 ${cfg}`);
ok('設定チェック：設定ファイルの権限が緩いと知らせる', ((await api(hq, 'GET', '/api/admin/hq/setup-check'))[1].server ?? []).some((i) => i.key === 'configPerm'));
execSync(`chmod 600 ${cfg}`);
ok('設定チェック：600 なら出ない', ((await api(hq, 'GET', '/api/admin/hq/setup-check'))[1].server ?? []).length === 0);
execSync(`chmod 644 ${cfg}`);

ok('画面のエラーなし', errs.length === 0, errs.join(' / '));
sql("DELETE FROM reservation WHERE id LIKE 'pv%'; DELETE FROM cell WHERE id LIKE 'pvc%'");
await br.close();
console.log(process.exitCode ? 'PIIGUARD FAILED' : 'PIIGUARD OK');
