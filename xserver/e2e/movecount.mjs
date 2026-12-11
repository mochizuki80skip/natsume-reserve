// Xserver（PHP）版：同じ時間のままベッドだけを動かした移動（店舗の都合で枠を空けるなど）は予約変更に数えない。時間・日を変えたら数える（サンプル店舗 S001）
// 例：BASE_URL=http://127.0.0.1:3003 node e2e/movecount.mjs
import { execSync } from 'node:child_process';
const B = process.env.BASE_URL ?? 'http://127.0.0.1:3003';
const DB = process.env.DB_NAME ?? 'booking';
const sql = (q) => execSync(`mysql -uroot --default-character-set=utf8mb4 -N ${DB}`, { input: q }).toString().trim();
let cookie = '';
const req = async (m, u, b) => { const r = await fetch(B + u, { method: m, headers: { 'Content-Type': 'application/json', cookie }, body: b ? JSON.stringify(b) : undefined }); const sc = r.headers.get('set-cookie'); if (sc) cookie = sc.split(';')[0]; return [r.status, await r.json().catch(() => null)]; };
const ok = (l, c, x = '') => { console.log(`${c ? 'PASS' : 'FAIL'} ${l} ${x}`); if (!c) process.exitCode = 1; };
await req('POST', '/api/admin/login', { code: 'S001', password: 'password' });
const D = (() => { const d = new Date(Date.now() + 9 * 3600e3 + 9 * 86400e3); while (![1, 2, 3, 5].includes(d.getUTCDay())) d.setUTCDate(d.getUTCDate() + 1); return d.toISOString().slice(0, 10); })();
const sid = sql("SELECT id FROM store WHERE code='S001'");
const changes = () => Number(sql(`SELECT COUNT(*) FROM cancel_log WHERE storeId='${sid}' AND date='${D}' AND kind='CHANGE'`));
const day = async () => (await req('GET', `/api/admin/day?date=${D}`))[1].data;
await req('PUT', '/api/admin/cells', { date: D, cells: [{ time: 600, bed: 1, text: '見本 移動（再来）' }] });
// 1) 同じ時間・別のベッド（解放ベッドの外へ）
const m1 = await req('POST', '/api/admin/move', { date: D, time: 600, bed: 1, toDate: D, toTime: 600, toBed: 7, allowOver: true });
ok('ベッドだけ動かせる', m1[0] === 200, JSON.stringify(m1[1]));
ok('ベッドだけの移動は予約変更に数えない', changes() === 0 && ((await day()).sameDayChanges ?? 0) === 0);
ok('予約表の変更の履歴には残る', Number(sql(`SELECT COUNT(*) FROM cell_log WHERE storeId='${sid}' AND date='${D}' AND kind='MOVE'`)) === 1);
// 2) 時間を変えると数える
const m2 = await req('POST', '/api/admin/move', { date: D, time: 600, bed: 7, toDate: D, toTime: 660, toBed: 7, allowOver: true });
ok('時間を変えた移動は予約変更に数える', m2[0] === 200 && changes() === 1 && (await day()).sameDayChanges === 1, JSON.stringify(m2[1]));
console.log(process.exitCode ? 'MOVECOUNT FAILED' : 'MOVECOUNT OK');
