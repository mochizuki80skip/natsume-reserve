// Xserver（PHP）版：初回カルテ集計の確認（サンプル店舗 S001 と本部 HQ を使う）
// 例：BASE_URL=http://127.0.0.1:3003 HQ_PASSWORD=... node e2e/karte.mjs
import { withRealNames } from './realname.mjs';
const B = process.env.BASE_URL ?? 'http://127.0.0.1:3003';
let cookie = '';
const req0 = async (m, u, b) => {
  const r = await fetch(B + u, { method: m, headers: { 'Content-Type': 'application/json', cookie }, body: b ? JSON.stringify(b) : undefined, redirect: 'manual' });
  const sc = r.headers.get('set-cookie'); if (sc) cookie = sc.split(';')[0];
  return [r.status, await r.json().catch(() => null)];
};
// 新患継続率の行のお名前は「カルテNo 姓」なので、確認ではデータベースのフルネームに置き換える
const req = async (m, u, b) => withRealNames(u, await req0(m, u, b));
const ok = (label, cond, extra = '') => { console.log(`${cond ? 'PASS' : 'FAIL'} ${label} ${extra}`); if (!cond) process.exitCode = 1; };

await req('POST', '/api/admin/login', { code: 'S001', password: 'password' });
const date = '2026-11-16', ym = '2026-11';
const put = (time, bed, text) => req('PUT', '/api/admin/cells', { date, cells: [{ time, bed, text }] });
await put(540, 1, '山田 太郎（初診）'); await put(555, 1, '上記初診対応'); await put(600, 2, '鈴木 花子（初自）'); await put(660, 3, '佐藤 一（再）'); await put(720, 1, '田中 二');
let k = await req('GET', `/api/admin/karte?month=${ym}`);
ok('来院チェック前は入らない', k[0] === 200 && k[1].rows.length === 0);
for (const [t, b] of [[540, 1], [600, 2], [660, 3], [720, 1]]) await req('PUT', '/api/admin/visit', { date, time: t, bed: b, visited: true });
k = await req('GET', `/api/admin/karte?month=${ym}`);
const rows = k[1].rows;
ok('来院チェックした初診・初自・再だけ自動で入る', rows.length === 3, rows.map((r) => r.name).join(','));
ok('区分と氏名（印と空白を外す）', rows[0].kind === 'NEW' && rows[0].name === '山田太郎' && rows[1].kind === 'ACCIDENT' && rows[2].kind === 'REVISIT');
ok('初自は症状カテゴリーに自賠', rows[1].symptomCat === '自賠');
ok('選択肢がそろっている', k[1].options.trigger.length === 20 && !k[1].options.trigger.includes('キャンペーン') && k[1].options.trigger.includes('業者紹介') && k[1].options.otherBiz.length === 33 && k[1].options.symptom.length === 17 && k[1].options.revisitAction.join() === 'LINE,DM');
const visits = [{ d: '2026-11-18', s: '山本', t: '矯正' }, ...Array(4).fill({ d: '', s: '', t: '' })];
const p = await req('PATCH', '/api/admin/karte', { id: rows[0].id, patch: { name: '山田 太郎（漢字）', age: '45', sex: '♂', trig: '紹介他事業', trigDetail: 'East-one三島', visits } });
ok('入力を保存（氏名の空白は取る）', p[0] === 200 && p[1].row.name === '山田太郎（漢字）' && p[1].row.age === 45 && p[1].row.visits[0].d === '2026-11-18');
ok('予約表の「姓 名」から名字の文字数を覚える', rows[0].surnameLen === 2, String(rows[0].surnameLen));
ok('年齢がおかしいと保存しない', (await req('PATCH', '/api/admin/karte', { id: rows[0].id, patch: { age: 'abc' } }))[0] === 400);
ok('施術内容は矯正／マッサだけ', (await req('PATCH', '/api/admin/karte', { id: rows[0].id, patch: { treatment: 'マッサージ' } }))[0] === 400);
await req('PUT', '/api/admin/visit', { date, time: 540, bed: 1, visited: false });
await req('PUT', '/api/admin/visit', { date, time: 660, bed: 3, visited: false });
k = await req('GET', `/api/admin/karte?month=${ym}`);
ok('チェックを外すと手を加えていない行は消え、直した行は残る', k[1].rows.map((r) => r.kind).join() === 'NEW,ACCIDENT', k[1].rows.map((r) => r.name).join());
const add = await req('POST', '/api/admin/karte', { date: '2026-11-20' });
{ const a = await req('PATCH', '/api/admin/karte', { id: add[1].row.id, patch: { name: '林一郎' } }); const b = await req('PATCH', '/api/admin/karte', { id: add[1].row.id, patch: { name: '林 一郎' } });
  ok('手で入れた氏名：空白なしなら名字は分からない、「姓 名」なら覚える', a[1].row.surnameLen === null && b[1].row.name === '林一郎' && b[1].row.surnameLen === 1, JSON.stringify([a[1].row.surnameLen, b[1].row.surnameLen])); }
ok('行を手で追加・削除', add[0] === 200 && (await req('DELETE', '/api/admin/karte', { id: add[1].row.id }))[0] === 200);
await put(615, 2, '上記初診対応');
ok('自動の行は、予約表も消す指定がないと削除できない', (await req('DELETE', '/api/admin/karte', { id: k[1].rows[1].id }))[0] === 400);
{ const del = await req('DELETE', '/api/admin/karte', { id: k[1].rows[1].id, uncheck: true });
  ok('自動の行を削除（予約表の予約も消す）', del[0] === 200 && del[1].removedCell === true); }
{ const d = await req('GET', `/api/admin/day?date=${date}`); const cells = d[1].data?.cells ?? d[1].cells ?? [];
  const c = cells.find((x) => x.time === 600 && x.bed === 2); const c2 = cells.find((x) => x.time === 615 && x.bed === 2);
  const k2 = await req('GET', `/api/admin/karte?month=${ym}`);
  ok('予約表の予約（2 枠目も）が消え、行は作り直されない', !c && !c2 && k2[1].rows.map((r) => r.kind).join() === 'NEW', JSON.stringify([c, c2, k2[1].rows.map((r) => r.kind)]));
  const log = await req('GET', `/api/admin/cell-log?date=${date}`);
  ok('消した予約は「元に戻す」の履歴に残る', JSON.stringify(log[1]).includes('鈴木 花子（初自）')); }
const tk = await req('POST', '/api/admin/export-ticket', { password: 'password', path: '/api/admin/karte/export' });
const x = await fetch(`${B}/api/admin/karte/export?month=${ym}&ticket=${tk[1].ticket}`, { headers: { cookie } });
ok('Excel で保存できる（パスワードの入れ直しのあと）', x.status === 200 && (x.headers.get('content-type') ?? '').includes('spreadsheetml'));
ok('同じ許可では 2 回出せない', (await fetch(`${B}/api/admin/karte/export?month=${ym}&ticket=${tk[1].ticket}`, { headers: { cookie } })).status === 403);

cookie = '';
await req('POST', '/api/admin/login', { code: 'HQ', password: process.env.HQ_PASSWORD ?? 'hqpass123' });
const h = await req('GET', `/api/admin/hq/karte?from=${ym}-01&to=${ym}-30`);
ok('本部の集計に出る（氏名は返さない）', h[0] === 200 && h[1].rows.length === 1 && !('name' in h[1].rows[0]) && h[1].rows.find((r) => r.kind === 'NEW')?.reached[0] === true);
ok('店舗アカウントは自店舗の集計だけ見られる', await (async () => { const c = cookie; cookie = ''; await req('POST', '/api/admin/login', { code: 'S001', password: 'password' }); const [st, j] = await req('GET', `/api/admin/hq/karte?from=${ym}-01&to=${ym}-30`); const put = (await req('PUT', '/api/admin/hq/karte/options', { category: 'trigger', labels: ['x'] }))[0]; cookie = c; return st === 200 && j.stores.length === 1 && j.stores[0].code === 'S001' && j.rows.every((r) => r.store === 'S001') && j.areas.length === 0 && put === 403; })());
ok('エリアを保存', (await req('PUT', '/api/admin/hq/areas', { areas: [{ name: 'テストエリア', stores: ['S001', 'NOPE'] }] }))[0] === 200);
const o = await req('GET', '/api/admin/hq/karte/options');
ok('エリアは実在する店舗だけ', o[1].areas.length === 1 && o[1].areas[0].stores.join() === 'S001');
ok('選択肢を変更', (await req('PUT', '/api/admin/hq/karte/options', { category: 'revisitAction', labels: ['LINE', 'DM', 'ハガキ', ''] }))[1].options.revisitAction.join() === 'LINE,DM,ハガキ');
await req('PUT', '/api/admin/hq/karte/options', { category: 'revisitAction', labels: ['LINE', 'DM'] });
await req('PUT', '/api/admin/hq/areas', { areas: [] });
console.log(process.exitCode ? 'KARTE FAILED' : 'KARTE OK');
