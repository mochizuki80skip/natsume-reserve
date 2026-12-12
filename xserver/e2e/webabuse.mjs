// Xserver（PHP）版：WEB 予約のいたずら対策（依頼者の決定 2026-12-12）
// ・同じ電話番号から 1 日に取れる WEB 予約は 5 件まで（全店舗・予約した日で数える・ご家族一緒の予約は 1 件）
// ・お客様への確認 SMS は 1 店舗 1 日 50 通まで（超えたら送らず、本部の画面に知らせる。予約は取れる）
// 例：BASE_URL=http://127.0.0.1:3003 HQ_PASSWORD=... node e2e/webabuse.mjs
import { execSync } from 'node:child_process';
const B = process.env.BASE_URL ?? 'http://127.0.0.1:3003';
const DB = process.env.DB_NAME ?? 'booking';
const HQPW = process.env.HQ_PASSWORD ?? 'hq-pass';
const sql = (q) => execSync(`mysql -uroot --default-character-set=utf8mb4 -N ${DB}`, { input: q }).toString().trim();
const client = () => { let cookie = ''; return async (m, u, b) => { const r = await fetch(B + u, { method: m, headers: { 'Content-Type': 'application/json', cookie }, body: b ? JSON.stringify(b) : undefined }); const sc = r.headers.get('set-cookie'); if (sc) cookie = sc.split(';')[0]; return [r.status, await r.json().catch(() => null)]; }; };
const ok = (l, c, x = '') => { console.log(`${c ? 'PASS' : 'FAIL'} ${l} ${x}`); if (!c) process.exitCode = 1; };
const pub = client();
sql('DELETE FROM rate_limit');
const WD = (() => { const d = new Date(Date.now() + 9 * 3600e3); d.setUTCDate(d.getUTCDate() + 3); for (;;) { if ([1, 2, 3, 5].includes(d.getUTCDay())) return d.toISOString().slice(0, 10); d.setUTCDate(d.getUTCDate() + 1); } })();
const slots = async (code) => (await pub('GET', `/api/public/${code}/week?start=${WD}&kind=NEW`))[1].days.flatMap((d) => d.slots.filter((s) => s.status === 'open').map((s) => [d.date, s.time]));
const s1 = await slots('S001'), s2 = await slots('S002');
const phone = '090' + String(Date.now()).slice(-8);
const e164 = '+81' + phone.slice(1); // データベースには +81 の形で入る
const names = ['見本 一郎', '見本 二郎', '見本 三郎', '見本 四郎', '見本 五郎', '見本 六郎'];
const book = (code, [date, time], name, ph = phone) => pub('POST', `/api/public/${code}/reserve`, { kind: 'NEW', date, time, name, phone: ph });

// 1) 同じ電話番号：S001 で 3 件・S002 で 2 件（5 件目まで取れる）
const res = [];
for (let i = 0; i < 5; i++) res.push(await book(i < 3 ? 'S001' : 'S002', (i < 3 ? s1 : s2)[i * 3], names[i]));
ok('同じ電話番号でも 5 件までは取れる（店舗をまたいでも）', res.every((r) => r[0] === 200), JSON.stringify(res.map((r) => r[0])));
const r6 = await book('S001', s1[20], names[5]);
ok('6 件目は断る（全店舗で数える）', r6[0] === 429 && r6[1]?.error?.includes('1 日 5 件まで') && r6[1].error.includes('お電話'), JSON.stringify(r6));
ok('断った予約は入らない', sql(`SELECT COUNT(*) FROM reservation WHERE phone='${e164}'`) === '5');
const g = await pub('POST', '/api/public/S002/reserve-group', { phone, people: [{ kind: 'NEW', date: s2[25][0], time: s2[25][1], name: '見本 父' }, { kind: 'NEW', date: s2[25][0], time: s2[25][1], name: '見本 子' }] });
ok('ご家族一緒の予約も上限なら断る', g[0] === 429, JSON.stringify(g).slice(0, 160));
const other = await book('S001', s1[20], '試験 花子', '080' + String(Date.now()).slice(-8));
ok('別の電話番号は取れる', other[0] === 200, JSON.stringify(other).slice(0, 120));
// 前の日に取った予約は数えない（予約した日で数える）
sql(`UPDATE reservation SET createdAt = DATE_SUB(createdAt, INTERVAL 1 DAY) WHERE phone='${e164}'`);
const r7 = await book('S001', s1[24], names[5]);
ok('次の日になればまた取れる（予約した日で数える）', r7[0] === 200, JSON.stringify(r7).slice(0, 120));

// 2) SMS：1 店舗 1 日 50 通まで
const sid = sql("SELECT id FROM store WHERE code='S001'");
const now = sql('SELECT DATE_FORMAT(CONVERT_TZ(UTC_TIMESTAMP(), "+00:00", "+09:00"), "%Y-%m-%d %H:%i:%s")') || sql('SELECT NOW()');
const vals = Array.from({ length: 50 }, (_, i) => `('smsx${i}', '${sid}', '2000-01-01', 540, 1, 'NEW', '見本 送信${i}', '0900000${String(i).padStart(4, '0')}', 'CANCELLED', 'SENT', '${now}')`).join(',');
sql(`INSERT INTO reservation (id, storeId, date, time, bed, kind, name, phone, status, smsStatus, createdAt) VALUES ${vals}`);
const hq = client();
await hq('POST', '/api/admin/login', { code: 'HQ', password: HQPW });
ok('上限の前は本部に知らせない', ((await hq('GET', '/api/admin/me'))[1].smsLimitStores ?? []).length === 0);
const r8 = await book('S001', s1[28], '試験 次郎', '070' + String(Date.now()).slice(-8));
ok('SMS が上限なら送らない（予約は取れる）', r8[0] === 200 && r8[1].smsStatus === 'LIMIT', JSON.stringify(r8).slice(0, 160));
const me = (await hq('GET', '/api/admin/me'))[1];
ok('本部の画面に上限の店舗が出る', JSON.stringify(me.smsLimitStores) === JSON.stringify([sql(`SELECT name FROM store WHERE id='${sid}'`)]), JSON.stringify(me.smsLimitStores));
const st = client();
await st('POST', '/api/admin/login', { code: 'S001', password: 'password' });
ok('店舗には出さない（本部だけ）', ((await st('GET', '/api/admin/me'))[1].smsLimitStores ?? []).length === 0);
sql('DELETE FROM rate_limit');
const r9 = await book('S002', s2[30], '試験 三郎', '070' + String(Date.now() + 7).slice(-8));
ok('ほかの店舗は上限に関係なく送る', r9[0] === 200 && r9[1].smsStatus !== 'LIMIT', JSON.stringify(r9).slice(0, 160));
console.log(process.exitCode ? 'WEBABUSE FAILED' : 'WEBABUSE OK');
