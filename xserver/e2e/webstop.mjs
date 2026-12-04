// Xserver（PHP）版：WEB予約の停止（本部が全店・店舗を選んで止める。再開の日時で自動で再開）
// 止めている間：患者様の予約ページ・店舗えらびに停止のお知らせと電話番号（tel:）・受付時間、WEB からの予約は受けない、ご予約の確認と店舗の予約表は使える
// 例：BASE_URL=http://127.0.0.1:3003 HQ_PASSWORD=... CHROMIUM_PATH=... node e2e/webstop.mjs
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
async function login(code, pass, user) {
  const p = await (await br.newContext({ viewport: { width: 1300, height: 1000 } })).newPage(); p.on('pageerror', (e) => errs.push(e.message)); p.on('dialog', (d) => d.accept());
  if (user) { await p.goto(`${B}/admin/login`); await p.fill('input[autocomplete="username"]', user); } else await p.goto(`${B}/admin/login/${code}`);
  await p.fill('input[type=password]', pass); await p.click('button[type=submit]'); await p.waitForURL((u) => !u.pathname.includes('/login')); await p.waitForLoadState('networkidle');
  return p;
}
const api = (p, m, u, b) => p.evaluate(async ([m, u, b]) => { const r = await fetch(u, { method: m, headers: { 'Content-Type': 'application/json' }, body: b ? JSON.stringify(b) : undefined }); return [r.status, await r.json().catch(() => null)]; }, [m, u, b]);
sql('DELETE FROM rate_limit');
sql('UPDATE global_setting SET storesPageOpen = 0, webStopOn = 0');
const hq = await login('', process.env.HQ_PASSWORD ?? 'hq-pass', 'HQ');
const st = await login('S001', 'password');
const pub = await (await br.newContext({ viewport: { width: 390, height: 844 } })).newPage(); pub.on('pageerror', (e) => errs.push(e.message));
const put = (b) => api(hq, 'PUT', '/api/admin/hq/web-stop', b);
const future = (() => { const d = new Date(Date.now() + 9 * 3600e3 + 3 * 86400e3); return `${d.toISOString().slice(0, 10)} 09:00`; })();

// ---------- 設定の確かめ ----------
ok('店舗のアカウントでは変えられない', (await api(st, 'PUT', '/api/admin/hq/web-stop', { on: true, all: true }))[0] === 403);
ok('店舗を選ぶときは 1 店舗以上', (await put({ on: true, all: false, stores: [] }))[0] === 400);
ok('再開の日時は今より先', (await put({ on: true, all: true, until: '2020-01-01 09:00' }))[0] === 400);
ok('再開の日時の形', (await put({ on: true, all: true, until: '2026-13-01 09:00' }))[0] === 400);

// ---------- A：全店を止める ----------
ok('全店を止める', (await put({ on: true, all: true, stores: [], reason: 'システムメンテナンス', message: '', until: future }))[0] === 200);
await pub.goto(`${B}/privacy`);
const ps = (await api(pub, 'GET', '/api/public/S001/store'))[1];
ok('予約ページの情報に停止のお知らせと受付時間', ps?.webStop?.headline === '現在、システムメンテナンスのためWEB予約を停止中です。' && ps.webStop.hours?.rows?.length > 0 && ps.webStop.until === future, JSON.stringify(ps?.webStop));
const wk = (await api(pub, 'GET', `/api/public/S001/week?start=${future.slice(0, 10)}&kind=NEW`))[1];
const slot = wk?.days?.flatMap((d) => d.slots.map((s) => [d.date, s.time]))[0] ?? [future.slice(0, 10), 600];
ok('WEB からの予約は受けない', (await api(pub, 'POST', '/api/public/S001/reserve', { kind: 'NEW', date: slot[0], time: slot[1], name: '見本 停止', phone: '09031310001' }))[0] === 403);
ok('まとめての予約も受けない', (await api(pub, 'POST', '/api/public/S001/reserve-group', { people: [{ kind: 'NEW', name: '見本 一', date: slot[0], time: slot[1] }, { kind: 'NEW', name: '見本 二', date: slot[0], time: slot[1] }], phone: '09031310002' }))[0] === 403);
await pub.goto(`${B}/s/S001?c=zzzz`); await pub.waitForSelector('main[aria-label="WEB予約の停止のお知らせ"]');
const page1 = await pub.locator('main').innerText();
ok('予約ページ：停止のお知らせ', page1.includes('現在、システムメンテナンスのためWEB予約を停止中です。') && page1.includes('大変ご迷惑をおかけしますが、ご予約は店舗へ直接お電話をお願いいたします。'), page1.slice(0, 200));
ok('予約ページ：電話番号のボタン（tel:）と受付時間', (await pub.getByRole('link', { name: /に電話をかける/ }).first().getAttribute('href'))?.startsWith('tel:') && (await pub.getByLabel('受付時間').count()) === 1);
ok('予約ページ：再開の予定', page1.includes('再開の予定'));
await pub.goto(`${B}/stores`); await pub.waitForSelector('main[aria-label="WEB予約の停止のお知らせ"]');
ok('店舗えらび（公開前でも）：全店の電話番号', (await pub.getByRole('link', { name: /に電話をかける/ }).count()) >= 2);
await pub.screenshot({ path: new URL('./', import.meta.url).pathname + 'out-webstop.png', fullPage: true });
await pub.goto(`${B}/my`); await pub.waitForLoadState('networkidle');
ok('ご予約の確認は開ける', !(await pub.locator('main').innerText()).includes('停止中'));
ok('店舗の予約表はいつもどおり', (await api(st, 'GET', `/api/admin/day?date=${future.slice(0, 10)}`))[0] === 200);

// ---------- A：店舗を選んで止める ----------
sql('UPDATE global_setting SET storesPageOpen = 1');
ok('店舗を選んで止める', (await put({ on: true, all: false, stores: ['S001'], reason: '', message: '見本：お電話でお願いします。', until: null }))[0] === 200);
ok('止めていない店舗はいつもどおり', (await api(pub, 'GET', '/api/public/S002/store'))[1]?.webStop === null);
ok('止めた店舗：理由なしの見出し・決めた文', (await api(pub, 'GET', '/api/public/S001/store'))[1]?.webStop?.headline === '現在、WEB予約を停止中です。');
await pub.goto(`${B}/stores`); await pub.waitForSelector('text=ご予約の店舗をお選びください');
ok('店舗えらび：止めた店舗だけ「お電話で予約」', (await pub.getByRole('link', { name: /WEB予約停止中/ }).count()) === 1 && (await pub.getByRole('note', { name: 'WEB予約の停止のお知らせ' }).count()) === 1);

// ---------- 自動で再開 ----------
sql("UPDATE global_setting SET webStopScope = 'all', webStopUntil = DATE_SUB(NOW(), INTERVAL 1 MINUTE)");
ok('再開の日時を過ぎたら自動で再開（過ぎた日時は消す）', (await api(pub, 'GET', '/api/public/S001/store'))[1]?.webStop === null && sql('SELECT webStopOn, IFNULL(webStopUntil, "-") FROM global_setting').replace(/\s+/g, ' ') === '0 -');

// ---------- 本部の画面 ----------
await hq.goto(`${B}/admin/hq`); await hq.waitForSelector('section[aria-label="WEB予約の停止"]');
const sec = hq.locator('section[aria-label="WEB予約の停止"]');
ok('本部の画面：今の状態', (await sec.getByLabel('WEB予約の状態').innerText()).includes('受け付けています'));
await sec.getByLabel('停止の理由').fill('点検');
ok('本部の画面：患者様に出る文の見本', (await sec.getByLabel('患者様に出る文').innerText()).includes('現在、点検のためWEB予約を停止中です。'));
await sec.getByRole('button', { name: 'WEB予約を止める' }).click(); await hq.waitForTimeout(800);
ok('本部の画面から止められる', sql('SELECT webStopOn, webStopReason FROM global_setting').replace(/\s+/g, ' ') === '1 点検');
const dl = hq.waitForEvent('download');
await sec.getByRole('button', { name: '案内ページと設定ファイルを保存（zip）' }).click();
// ※ この確認用のブラウザ（ヘッドレス）は日本語のファイル名を「download」にするため、中身（zip の印・入っているファイル名）で確かめる
const zbuf = (await import('node:fs')).readFileSync(await (await dl).path());
const ztxt = zbuf.toString('latin1');
ok('全体を止めるときの zip を保存できる（案内ページ・.htaccess・手順）', zbuf[0] === 0x50 && zbuf[1] === 0x4b && ztxt.includes('maintenance.html') && ztxt.includes('.htaccess'));
await sec.getByRole('button', { name: '今すぐ再開する' }).click(); await hq.waitForTimeout(800);
ok('今すぐ再開できる', sql('SELECT webStopOn FROM global_setting') === '0');
const g = (await api(hq, 'GET', '/api/admin/hq/web-stop'))[1];
ok('全体を止めるための材料（店舗の電話番号・受付時間・.htaccess）', g.stores.length >= 2 && g.stores[0].phone && g.stores[0].hours && g.htaccess.includes('RewriteEngine On'));
ok('画面のエラーなし', errs.length === 0, errs.join(' / '));
sql("UPDATE global_setting SET webStopOn = 0, webStopReason = '', webStopMessage = '', webStopUntil = NULL, webStopScope = 'all', webStopStores = ''");
await br.close();
console.log(process.exitCode ? 'WEBSTOP FAILED' : 'WEBSTOP OK');
