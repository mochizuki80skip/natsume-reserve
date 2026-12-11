// Xserver（PHP）版：窓口集計（月間窓口表・物販内訳・返戻）と、経理・管轄MG のアカウント（サンプル店舗 S001・S002、見本の名前）
// 例：BASE_URL=http://127.0.0.1:3003 HQ_PASSWORD=... CHROMIUM_PATH=... node e2e/madoguchi.mjs
import { createRequire } from 'node:module';
const { chromium } = createRequire(new URL('../frontend/package.json', import.meta.url))('playwright');
import { exportFetch, openExport } from './exporthelper.mjs';
import { skipWhatsNew } from './seen.mjs';
import { withRealNames } from './realname.mjs';
const B = process.env.BASE_URL ?? 'http://127.0.0.1:3003', O = new URL('./', import.meta.url).pathname + 'out-';
const br = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
skipWhatsNew(br);
const errs = [];
const ok = (l, c, x = '') => { console.log(`${c ? 'PASS' : 'FAIL'} ${l} ${x}`); if (!c) process.exitCode = 1; };
const api0 = (pg, m, u, b) => pg.evaluate(async ([m, u, b]) => { const r = await fetch(u, { method: m, headers: { 'Content-Type': 'application/json' }, body: b ? JSON.stringify(b) : undefined }); return [r.status, await r.json().catch(() => null)]; }, [m, u, b]);
// 画面のお名前は「カルテNo 姓」なので、確認ではデータベースのフルネームに置き換える（予約表・新患継続率など）
const api = async (...a) => withRealNames(a.find((x) => typeof x === 'string' && x.startsWith('/api')), await api0(...a));
async function login(code, pass, user) {
  const p = await br.newPage({ viewport: { width: 1366, height: 900 } });
  p.on('pageerror', (e) => errs.push(e.message)); p.on('dialog', (d) => d.accept());
  if (user) { await p.goto(`${B}/admin/login`); await p.fill('input[autocomplete="username"]', user); } else await p.goto(`${B}/admin/login/${code}`);
  await p.fill('input[type=password]', pass); await p.click('button[type=submit]'); await p.waitForURL(/admin\/(day|acct|hq)/); await p.waitForTimeout(500);
  return p;
}
const M = '2026-10', D = '2026-10-02'; // 10/2（金）

// ---- 本部：物販の商品・エリア・経理と管轄MG のアカウント
const hq = await login('', process.env.HQ_PASSWORD ?? 'hqpass123', 'HQ');
await hq.goto(`${B}/admin/hq`);
const goods = hq.getByRole('region', { name: '物販の商品' });
await goods.getByLabel('新しい商品名').fill('見本ゼロ'); await goods.getByLabel('新しい商品の販売価格').fill('200'); await goods.getByLabel('新しい商品の原価').fill('16');
await goods.getByRole('button', { name: '商品を追加' }).click(); await hq.waitForSelector('text=「見本ゼロ」を追加しました');
await api(hq, 'PUT', '/api/admin/hq/goods', { name: '見本テープ', price: 330, cost: 64 });
ok('商品 2 つ', (await api(hq, 'GET', '/api/admin/hq/goods'))[1].rows.length === 2);
await api(hq, 'PUT', '/api/admin/hq/areas', { areas: [{ name: '見本エリア', stores: ['S002'] }] });
ok('経理アカウント', (await api(hq, 'POST', '/api/admin/hq/accounts', { code: 'keiri1', name: '見本 経理', password: 'Keiri-pass-2026', role: 'acct' }))[0] === 200);
ok('管轄MG はエリアが必要', (await api(hq, 'POST', '/api/admin/hq/accounts', { code: 'mg1', name: '見本 MG', password: 'Mgpass-2026a', role: 'mg' }))[0] === 400);
ok('管轄MG アカウント', (await api(hq, 'POST', '/api/admin/hq/accounts', { code: 'mg1', name: '見本 MG', password: 'Mgpass-2026a', role: 'mg', area: '見本エリア' }))[0] === 200);
await hq.goto(`${B}/admin/hq/accounts`); await hq.waitForSelector('text=mg1');
ok('アカウントの一覧に種類', (await hq.textContent('main')).includes('経理') && (await hq.textContent('main')).includes('管轄MG'));

// ---- 店舗：月間窓口表（全角でも半角・照合が合わないと赤）
const sp = await login('S001', 'password');
await sp.goto(`${B}/admin/madoguchi?month=${M}`); await sp.waitForSelector('table[aria-label="月間窓口表"]');
const cell = (l) => sp.getByLabel(`10/2 ${l}`, { exact: true });
await cell('一部負担金').fill('４３９８０'); await cell('一部負担金').press('Tab');
await cell('自費').fill('65620'); await cell('自費').press('Tab');
await cell('鍼').fill('2000'); await cell('鍼').press('Tab');
await cell('不明金').fill('-500'); await cell('不明金').press('Tab');
await cell('金額を一致させてください 報告メール合計').fill('111100'); await cell('金額を一致させてください 報告メール合計').press('Tab');
await cell('金額を一致させてください 通帳入金額').fill('111000'); await cell('金額を一致させてください 通帳入金額').press('Tab');
await cell('保険請求金額').fill('130692'); await cell('保険請求金額').press('Tab');
await cell('自賠責請求金額').fill('31380'); await cell('自賠責請求金額').press('Enter');
await sp.waitForTimeout(1500);
let m = (await api(sp, 'GET', `/api/admin/madoguchi?month=${M}`))[1];
const d2 = m.days.find((d) => d.date === D);
ok('自動の計算（一部負担金合計・自費＋鍼・合計・照合の合計）', d2.vals.copay === 43980 && d2.calc.copayTotal === 43980 && d2.calc.selfAcu === 67620 && d2.calc.total === 111600 && d2.calc.match === 111100, JSON.stringify(d2.calc));
ok('通帳入金が合わない日', d2.calc.mismatch === true && m.mismatchDays === 1);
ok('売上＝合計＋保険請求＋自賠責', m.sales === 111600 + 130692 + 31380, String(m.sales));
const row2 = sp.locator('table[aria-label="月間窓口表"] tbody tr').nth(1); // 10/2（1 行目は 10/1）
ok('合わないと 3 列とも赤', (await row2.locator('td.bg-red-500').count()) === 3);
await sp.screenshot({ path: O + 'madoguchi-ng.png' });
await cell('金額を一致させてください 通帳入金額').fill('111100'); await cell('金額を一致させてください 通帳入金額').press('Enter'); await sp.waitForTimeout(1000);
m = (await api(sp, 'GET', `/api/admin/madoguchi?month=${M}`))[1];
ok('直すと合う', m.mismatchDays === 0 && (await row2.locator('td.bg-red-500').count()) === 0);
// 不明金の詳細：日付と金額は自動、詳細だけ入れる
const un = sp.getByRole('region', { name: '不明金の詳細' });
ok('不明金の日が一覧に出る', (await un.textContent()).includes('10/2') && (await un.textContent()).includes('-500円'));
await un.getByLabel('10/2 不明金の詳細').fill('会計ミス（見本）'); await un.getByLabel('10/2 不明金の詳細').press('Tab'); await sp.waitForTimeout(800);
ok('不明金の詳細を保存', (await api(sp, 'GET', `/api/admin/madoguchi?month=${M}`))[1].days.find((d) => d.date === D).vals.unknownNote === '会計ミス（見本）');
ok('木曜は休診日（グレー）', m.days.find((d) => d.date === '2026-10-01').closed === true);
await sp.screenshot({ path: O + 'madoguchi.png' });
// 物販内訳
await sp.getByRole('tab', { name: '物販内訳' }).click();
await sp.getByLabel('10/2 見本ゼロ', { exact: true }).fill('10'); await sp.getByLabel('10/2 見本ゼロ', { exact: true }).press('Tab');
await sp.getByLabel('10/2 見本テープ', { exact: true }).fill('3'); await sp.getByLabel('10/2 見本テープ', { exact: true }).press('Tab');
await sp.getByLabel('見本ゼロ 月初の在庫').fill('300'); await sp.getByLabel('見本ゼロ 月初の在庫').press('Enter');
await sp.waitForTimeout(1200);
m = (await api(sp, 'GET', `/api/admin/madoguchi?month=${M}`))[1];
ok('物販：販売合計・在庫', m.sum.goodsSales === 10 * 200 + 3 * 330 && Object.values(m.stockStart)[0] === 300, JSON.stringify([m.sum.goodsSales, m.stockStart]));
ok('月末の在庫', (await sp.locator('tfoot tr', { hasText: '月末の在庫' }).textContent()).includes('290'));
// 返戻
await sp.getByRole('tab', { name: '返戻' }).click();
await sp.getByRole('button', { name: '＋ 行を追加' }).first().click(); await sp.waitForTimeout(800);
const ht = sp.getByRole('table', { name: '返戻', exact: true });
await ht.getByLabel('患者様名').fill('見本 太郎'); await ht.getByLabel('患者様名').press('Tab');
await ht.getByLabel('請求額', { exact: true }).fill('11148'); await ht.getByLabel('請求額', { exact: true }).press('Enter');
await sp.waitForTimeout(1000);
m = (await api(sp, 'GET', `/api/admin/madoguchi?month=${M}`))[1];
ok('返戻の行', m.henrei.length === 1 && m.henrei[0].patient === '見本 太郎' && m.henrei[0].amount === 11148 && !m.henrei[0].special);
ok('店舗は経理確認できない', (await api(sp, 'PUT', '/api/admin/acct/madoguchi/check', { store: 'S001', month: M, checked: true }))[0] === 403);
ok('店舗は一覧を見られない', (await api(sp, 'GET', `/api/admin/acct/madoguchi?month=${M}`))[0] === 403);
const xr = await exportFetch(sp, `/api/admin/madoguchi/export?month=${M}`, 'password');
ok('店舗の Excel（パスワード付き）', xr.status === 200 && openExport(xr.body, xr.filePassword).text.includes('窓口'));

// ---- 本部：売上目標
ok('売上目標（本部）', (await api(hq, 'PUT', '/api/admin/acct/madoguchi/target', { store: 'S001', month: M, target: 3710000 }))[0] === 200);

// ---- 経理：一覧・確認・見るだけ・ほかの画面は出ない
const ac = await login('', 'Keiri-pass-2026', 'keiri1');
ok('経理はログインすると窓口集計', /\/admin\/acct/.test(ac.url()), ac.url());
await ac.goto(`${B}/admin/acct?month=${M}`); // 月が変わっても 10 月を見る
await ac.waitForSelector('table[aria-label="窓口集計の一覧"]');
const row1 = ac.locator('tbody tr', { hasText: 'サンプル本店' });
ok('一覧に売上・目標・達成率', (await row1.textContent()).includes('273,672') && (await row1.textContent()).includes('3,710,000') && (await row1.textContent()).includes('7%'), await row1.textContent());
await row1.getByRole('button', { name: '確認済みにする' }).click(); await ac.waitForSelector('text=経理確認済みにしました');
ok('経理確認', (await row1.textContent()).includes('済'));
ok('経理は売上目標を入れられない', (await api(ac, 'PUT', '/api/admin/acct/madoguchi/target', { store: 'S001', month: M, target: 1 }))[0] === 403);
await ac.screenshot({ path: O + 'acct.png' });
await row1.getByRole('link', { name: '開く' }).click(); await ac.waitForSelector('table[aria-label="月間窓口表"]');
ok('開くと見るだけ（入力欄なし）', (await ac.locator('table[aria-label="月間窓口表"] input').count()) === 0 && (await ac.textContent('main')).includes('見るだけ'));
ok('経理は入力できない（API）', (await api(ac, 'PUT', '/api/admin/madoguchi/day', { date: D, patch: { copay: 1 } }))[0] === 403);
ok('経理は予約表を開けない（API）', (await api(ac, 'GET', `/api/admin/day?date=${D}`))[0] === 403);
await ac.goto(`${B}/admin/day/${D}`); await ac.waitForURL(/\/admin\/acct/);
ok('経理が予約表を開くと窓口集計へ', true);
ok('経理は自賠集計を見られる', (await api(ac, 'GET', `/api/admin/hq/jibai?ym=${M}`))[0] === 200);
ok('経理は本部の設定を開けない', (await api(ac, 'GET', '/api/admin/hq/goods'))[0] === 403);
const nav = await ac.getByRole('navigation').textContent();
ok('経理のメニュー', nav.includes('窓口集計（全店）') && nav.includes('自賠集計') && !nav.includes('予約表'), nav);

// 店舗が直すと「確認後に変更あり」
await sp.getByRole('tab', { name: '月間窓口表' }).click();
await cell('第三者').fill('1000'); await cell('第三者').press('Enter'); await sp.waitForTimeout(1000);
await ac.goto(`${B}/admin/acct?month=${M}`); await ac.waitForSelector('table[aria-label="窓口集計の一覧"]');
ok('確認後に変更あり', (await ac.locator('tbody tr', { hasText: 'サンプル本店' }).textContent()).includes('確認後に変更あり'));

// ---- 管轄MG：エリアの店舗だけ・店舗と同じことができる
const mg = await login('', 'Mgpass-2026a', 'mg1');
const me = (await api(mg, 'GET', '/api/admin/me'))[1];
ok('管轄MG：最初はエリアの店舗・切り替えは全店（管轄外は見るだけの印）', me.store?.code === 'S002' && !me.store.readOnly && me.stores.length === 2 && me.stores.find((s) => s.code === 'S001').mine === false, JSON.stringify([me.store, me.stores]));
ok('管轄MG：予約表を直せる', (await api(mg, 'PUT', '/api/admin/cells', { date: D, cells: [{ time: 540, bed: 1, text: '見本 MG入力' }] }))[0] === 200);
const swTo = (code) => mg.evaluate(async (code) => { const f = new FormData(); f.set('store', code); f.set('back', '/admin'); const r = await fetch('/api/admin/switch', { method: 'POST', body: f, redirect: 'manual' }); return r.status; }, code);
ok('管轄外の店舗にも切り替えられる', [0, 302, 303].includes(await swTo('S001')));
const me2 = (await api(mg, 'GET', '/api/admin/me'))[1];
ok('管轄外も予約表の入力（予約を取る）はできる', me2.store.code === 'S001' && me2.store.readOnly === true && (await api(mg, 'GET', `/api/admin/day?date=${D}`))[0] === 200 && (await api(mg, 'PUT', '/api/admin/cells', { date: D, cells: [{ time: 540, bed: 2, text: '見本 管轄外の予約' }] }))[0] === 200);
{ const c = (await api(mg, 'GET', `/api/admin/day?date=${D}`))[1].data.cells.find((x) => x.text === '見本 管轄外の予約');
  ok('管轄外も来院チェック・予約の移動・キャンセルはできる', (await api(mg, 'PUT', '/api/admin/visit', { date: D, time: 540, bed: c.bed, visited: true }))[0] === 200
    && (await api(mg, 'POST', '/api/admin/move', { date: D, time: 540, bed: c.bed, toDate: D, toTime: 600, toBed: 3, allowOver: true }))[0] === 200
    && (await api(mg, 'POST', '/api/admin/cancel', { date: D, time: 600, bed: 3, kind: 'ADVANCE' }))[0] === 200); }
ok('管轄外の設定（休診・営業時間など）は直せない', (await api(mg, 'PUT', '/api/admin/days', { from: D, to: D, closed: 'ALL' }))[0] === 403);
await mg.goto(`${B}/admin/day/${D}`); await mg.waitForSelector('#grid');
ok('管轄外の店舗では「予約表の入力はできる」と出る', await mg.getByText(/管轄外の店舗です。予約表の入力・予約の変更/).isVisible());
ok('管轄外の窓口集計も見るだけ', (await api(mg, 'GET', `/api/admin/madoguchi?month=${M}`))[1].canEdit === false && (await api(mg, 'PUT', '/api/admin/madoguchi/day', { date: D, patch: { copay: 1 } }))[0] === 403);
await swTo('S002');
ok('全店状況・自賠集計を見られる', (await api(mg, 'GET', `/api/admin/hq/overview?date=${D}`))[0] === 200 && (await api(mg, 'GET', `/api/admin/hq/jibai?ym=${M}`))[0] === 200);
ok('売上目標：管轄の店舗は入れられる・管轄外は入れられない', (await api(mg, 'PUT', '/api/admin/acct/madoguchi/target', { store: 'S002', month: M, target: 3000000 }))[0] === 200 && (await api(mg, 'PUT', '/api/admin/acct/madoguchi/target', { store: 'S001', month: M, target: 1 }))[0] === 403);
ok('管轄MG：本部の画面は開けない', (await api(mg, 'GET', '/api/admin/hq/goods'))[0] === 403);
const mgList = (await api(mg, 'GET', `/api/admin/acct/madoguchi?month=${M}`))[1];
ok('管轄MG：窓口集計・売上は全店（経理確認はできない・目標は管轄の店舗だけ）', mgList.rows.length === 2 && !mgList.canCheck && mgList.rows.find((r) => r.code === 'S002').canTarget && !mgList.rows.find((r) => r.code === 'S001').canTarget && mgList.rows.find((r) => r.code === 'S002').target === 3000000);
await mg.goto(`${B}/admin/acct?month=${M}`); await mg.waitForSelector('table[aria-label="窓口集計の一覧"]');
const listRows = () => mg.locator('table[aria-label="窓口集計の一覧"] tbody tr').allTextContents();
let lr = await listRows();
ok('管轄MG：はじめは管轄店舗だけ', lr.length === 1 && lr[0].includes('サンプル駅前院') && (await mg.getByRole('region', { name: '売上サマリー' }).textContent()).includes('売上サマリー（管轄店舗'), lr.join(' | '));
await mg.getByRole('group', { name: '表示の単位' }).getByRole('button', { name: 'エリア別' }).click();
await mg.waitForSelector('text=売上サマリー（エリア別）'); await mg.waitForTimeout(300);
lr = await listRows();
ok('エリア別：エリアの小計と店舗', lr.some((t) => t.startsWith('見本エリア（1 店舗）')) && lr.some((t) => t.startsWith('エリア未設定（1 店舗）')) && lr.length === 4, lr.map((t) => t.slice(0, 14)).join(' | '));
await mg.getByRole('group', { name: '表示の単位' }).getByRole('button', { name: '全体' }).click();
await mg.waitForSelector('text=売上サマリー（全体）'); await mg.waitForTimeout(300);
lr = await listRows();
const sum = await mg.getByRole('region', { name: '売上サマリー' }).textContent();
ok('全体：2 店舗と売上サマリー（売上・目標・達成率・前月比）', lr.length === 2 && sum.includes('売上目標') && sum.includes('達成率') && sum.includes('前月比'), `${lr.length} ${sum.slice(0, 120)}`);
await mg.screenshot({ path: O + 'acct-summary.png', fullPage: true });
ok('管轄MG：管轄外の店舗の窓口表も見られる（見るだけ）', (await api(mg, 'GET', `/api/admin/madoguchi?month=${M}&store=S001`))[1].canEdit === false);
const kh = (await api(mg, 'GET', `/api/admin/hq/karte?from=${M}-01&to=${M}-31`))[1];
ok('管轄MG：新患・再来集計は全店', kh.stores.length === 2 && kh.areas.length === 1);
// 管轄MG：店舗設定のスタッフ（初回・再来の担当・異動）も直せる
const st = (await api(mg, 'POST', '/api/admin/staff-members', { name: '見本 異動', role: 'THERAPIST' }))[1].member;
const up = await api(mg, 'PUT', '/api/admin/staff-members', { id: st.id, canFirst: true, canRevisit: true });
const mv = await api(mg, 'PUT', '/api/admin/staff-members', { id: st.id, endDate: '2026-11-30', joinType: 'TRANSFER' });
ok('管轄MG：スタッフの追加・初回／再来の担当・異動', st && up[0] === 200 && mv[0] === 200, JSON.stringify([up, mv]).slice(0, 200));
const nav2 = await mg.getByRole('navigation').textContent();
ok('管轄MG のメニュー', nav2.includes('予約表') && nav2.includes('MG（見本エリア）') && !nav2.includes('本部メニュー'), nav2);
// ---- 人員配置（本部・管轄MG）
ok('管轄MG：「人員基準の設定」がないと入れられない', (await api(mg, 'PUT', '/api/admin/staffing/std', { store: 'S002', therapists: 2, reception: 0 }))[0] === 403);
{ const id = (await api(hq, 'GET', '/api/admin/hq/accounts'))[1].accounts.find((a) => a.code === 'mg1').id; await api(hq, 'PUT', '/api/admin/hq/accounts', { id, canStaffing: true }); }
ok('管轄MG：「人員基準の設定」を付けると入れられる', (await api(mg, 'PUT', '/api/admin/staffing/std', { store: 'S002', therapists: 2, reception: 0 }))[0] === 200);
ok('管轄MG：付けると管轄外の店舗も入れられる', (await api(mg, 'PUT', '/api/admin/staffing/std', { store: 'S001', therapists: 2 }))[0] === 200);
await api(hq, 'PUT', '/api/admin/staffing/std', { store: 'S001', therapists: null });
const sf = (await api(mg, 'GET', '/api/admin/staffing?month=2026-11'))[1];
const s2 = sf.rows.find((r) => r.code === 'S002');
ok('人員配置：全店・在籍と基準（権限があれば全店直せる）', sf.rows.length === 2 && s2.canEdit && sf.rows.find((r) => r.code === 'S001').canEdit && s2.therapist.std === 2 && s2.therapist.min === 1 && s2.reception.std === 0, JSON.stringify(s2));
ok('この月の入れ替わり（11/30 に終了）', s2.changes.some((c) => c.name === '見本 異動' && !c.in && c.date === '2026-11-30'));
ok('店舗アカウントは見られない', (await api(sp, 'GET', '/api/admin/staffing'))[0] === 403);
ok('本部は全店', (await api(hq, 'GET', '/api/admin/staffing?month=2026-11'))[1].rows.length === 2);
await mg.goto(`${B}/admin/staffing?month=2026-11`); await mg.waitForSelector('table[aria-label="人員配置"]');
ok('画面：足りない店舗は赤', (await mg.locator('table[aria-label="人員配置"] td.bg-red-500').count()) === 1 && (await mg.textContent('main')).includes('-1 人'));
await mg.screenshot({ path: O + 'staffing.png' });
// 本部でアカウントを止めると、すぐ使えなくなる
const accs = (await api(hq, 'GET', '/api/admin/hq/accounts'))[1].accounts;
await api(hq, 'PUT', '/api/admin/hq/accounts', { id: accs.find((a) => a.code === 'mg1').id, active: false });
ok('止めた管轄MG は使えない', (await api(mg, 'GET', '/api/admin/me'))[0] === 401);
// ---- アカウントの種類をあとから変える
const accs2 = (await api(hq, 'GET', '/api/admin/hq/accounts'))[1].accounts;
const keiri = accs2.find((a) => a.code === 'keiri1');
ok('管理者（HQ）の種類は変えられない', (await api(hq, 'PUT', '/api/admin/hq/accounts', { id: accs2.find((a) => a.code === 'HQ').id, role: 'acct' }))[0] === 400);
ok('管轄MG に変えるにはエリアが必要', (await api(hq, 'PUT', '/api/admin/hq/accounts', { id: keiri.id, role: 'mg' }))[0] === 400);
await hq.goto(`${B}/admin/hq/accounts`); await hq.waitForSelector('text=keiri1');
await hq.getByLabel('見本 経理 のアカウントの種類').selectOption('mg'); await hq.waitForSelector('text=管轄エリアを確かめてください');
const k2 = (await api(hq, 'GET', '/api/admin/hq/accounts'))[1].accounts.find((a) => a.code === 'keiri1');
ok('画面で 経理 → 管轄MG に変える（エリアも入る）', k2.role === 'mg' && k2.area === '見本エリア', JSON.stringify(k2));
ok('変えた人はログインし直し', (await api(ac, 'GET', '/api/admin/me'))[0] === 401);
const ac2 = await login('', 'Keiri-pass-2026', 'keiri1');
ok('ログインし直すと管轄MG', (await api(ac2, 'GET', '/api/admin/me'))[1].session.role === 'mg');
await api(hq, 'PUT', '/api/admin/hq/accounts', { id: keiri.id, role: 'hq' });
ok('本部に変えるとエリアは外れる', (await api(hq, 'GET', '/api/admin/hq/accounts'))[1].accounts.find((a) => a.code === 'keiri1').area === '');
ok('ページのエラーなし', errs.length === 0, errs.join(' / '));
await br.close();
