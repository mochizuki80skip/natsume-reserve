// Xserver（PHP）版：患者一覧はフルネームを残さない。「カルテNo＋名字」、同じ名字が 2 人以上なら名前の頭文字も（依頼者の決定 2026-12-12）
// 取り込み・今入っている一覧の作り直し（アップデートのとき）・カルテNo で予約表に入れたときを確かめる（サンプル店舗 S001）
// 例：BASE_URL=http://127.0.0.1:3003 node e2e/patientlist.mjs
import { execSync } from 'node:child_process';
const B = process.env.BASE_URL ?? 'http://127.0.0.1:3003';
const DB = process.env.DB_NAME ?? 'booking';
const sql = (q) => execSync(`mysql -uroot --default-character-set=utf8mb4 -N ${DB}`, { input: q }).toString().trim();
let cookie = '';
const req = async (m, u, b) => { const r = await fetch(B + u, { method: m, headers: { 'Content-Type': 'application/json', cookie }, body: b ? JSON.stringify(b) : undefined }); const sc = r.headers.get('set-cookie'); if (sc) cookie = sc.split(';')[0]; return [r.status, await r.json().catch(() => null)]; };
const ok = (l, c, x = '') => { console.log(`${c ? 'PASS' : 'FAIL'} ${l} ${x}`); if (!c) process.exitCode = 1; };
await req('POST', '/api/admin/login', { code: 'S001', password: 'password' });
const sid = sql("SELECT id FROM store WHERE code='S001'");
const list = () => sql(`SELECT GROUP_CONCAT(CONCAT(cardNo, ':', name, '/', kana) ORDER BY cardNo SEPARATOR ' | ') FROM patient_card WHERE storeId='${sid}'`);

// 1) 取り込み：フルネームは残らない
const r = await req('POST', '/api/admin/patients', { rows: [
  { no: '001', name: '見本 花子', kana: 'ミホン ハナコ' },
  { no: '002', name: '見本 次郎', kana: 'みほん じろう' },
  { no: '003', name: '試験 太郎', kana: 'シケン タロウ' },
  { no: '004', name: '例題花子', kana: 'レイダイハナコ' },
] });
ok('取り込める', r[0] === 200, JSON.stringify(r[1]));
const l1 = list();
ok('取り込むと「名字」だけ（同じ名字が 2 人なら名前の頭文字も）', l1 === '1:見本 花/ミホン ハ | 2:見本 次/ミホン ジ | 3:試験/シケン | 4:例題/レイダイ', l1);
ok('フルネームはデータベースに残らない', !/花子|次郎|太郎|ハナコ|ジロウ|タロウ/.test(l1));
ok('カルテNo の確かめは「カルテNo 姓」', (await req('GET', '/api/admin/patients/lookup?no=1'))[1].name === '1 見本', JSON.stringify((await req('GET', '/api/admin/patients/lookup?no=1'))[1]));

// 2) カルテNo を入れると、予約表には「カルテNo 姓」。データベースも名字（＋頭文字）だけ
const D = (() => { const d = new Date(Date.now() + 9 * 3600e3 + 9 * 86400e3); while (![1, 2, 3, 5].includes(d.getUTCDay())) d.setUTCDate(d.getUTCDate() + 1); return d.toISOString().slice(0, 10); })();
await req('PUT', '/api/admin/cells', { date: D, cells: [{ time: 600, bed: 1, text: '2 見本', cardNo: '2' }] });
const day = (await req('GET', `/api/admin/day?date=${D}`))[1].data;
const c = day.cells.find((x) => x.time === 600 && x.bed === 1);
ok('カルテNo を入れると「カルテNo 姓」', c?.text === '2 見本', c?.text);
ok('データベースのセルも名字＋頭文字だけ', sql(`SELECT text FROM cell WHERE storeId='${sid}' AND date='${D}' AND time=600 AND bed=1`) === '見本 次', sql(`SELECT text FROM cell WHERE storeId='${sid}' AND date='${D}' AND time=600 AND bed=1`));
// 名前だけで入れた別の方に、名字が同じというだけで患者一覧のカルテNo は付けない
await req('PUT', '/api/admin/cells', { date: D, cells: [{ time: 630, bed: 1, text: '試験 一郎（初診）' }] });
const c2 = (await req('GET', `/api/admin/day?date=${D}`))[1].data.cells.find((x) => x.time === 630 && x.bed === 1);
ok('名字が同じだけの別の方にカルテNo は付けない', c2?.text === '試験（初診）', c2?.text);

// 3) アップデート：前から入っているフルネームの一覧も、名字（＋頭文字）だけに作り直す
sql(`DELETE FROM patient_card WHERE storeId='${sid}'; INSERT INTO patient_card (storeId, cardNo, name, kana) VALUES ('${sid}', '101', '見本 一郎', 'ミホン イチロウ'), ('${sid}', '102', '見本 二郎', 'ミホン ジロウ'), ('${sid}', '103', '例題 三子', 'レイダイ ミツコ'); UPDATE app_meta SET v = 84 WHERE k = 'schema'`);
await req('GET', '/api/admin/me'); // DB につなぐとアップデートの手順が動く
ok('アップデートの手順が最後まで動く', sql("SELECT v FROM app_meta WHERE k='schema'") === '85');
const l2 = list();
ok('前から入っているフルネームも名字（＋頭文字）だけになる', l2 === '101:見本 一/ミホン イ | 102:見本 二/ミホン ジ | 103:例題/レイダイ', l2);
console.log(process.exitCode ? 'PATIENTLIST FAILED' : 'PATIENTLIST OK');
