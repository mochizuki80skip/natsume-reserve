// Xserver（PHP）版：予約表の窓口入力のお名前も「カルテNo 姓」で出す（フルネームは出さない。データベースにはフルネーム）（サンプル店舗 S001・見本の名前）
// 入力した直後に「カルテNo 姓」になる・カルテNo を入れても予約表にフルネームを出さない・書き足し・元に戻す・同じお名前のお知らせ・全角のカルテNo
// 例：BASE_URL=http://127.0.0.1:3003 CHROMIUM_PATH=... node e2e/gridname.mjs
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
const errs = [], dialogs = [];
const p = await br.newPage({ viewport: { width: 1366, height: 1000 } });
p.on('pageerror', (e) => errs.push(e.message)); p.on('dialog', (d) => { dialogs.push(d.message()); d.accept(); });
await p.goto(`${B}/admin/login/S001`); await p.fill('input[type=password]', 'password'); await p.click('button[type=submit]'); await p.waitForURL(/admin\/day/);
const api = (m, u, b) => p.evaluate(async ([m, u, b]) => { const r = await fetch(u, { method: m, headers: { 'Content-Type': 'application/json' }, body: b ? JSON.stringify(b) : undefined }); return [r.status, await r.json().catch(() => null)]; }, [m, u, b]);
const D = (() => { const d = new Date(Date.now() + 9 * 3600e3 + 10 * 86400e3); while (![1, 2, 3, 5].includes(d.getUTCDay())) d.setUTCDate(d.getUTCDate() + 1); return d.toISOString().slice(0, 10); })();
const sid = sql("SELECT id FROM store WHERE code='S001'");
const dbText = (t, b) => sql(`SELECT text FROM cell WHERE storeId='${sid}' AND date='${D}' AND time=${t} AND bed=${b}`);
await api('POST', '/api/admin/patients', { rows: [{ no: '001600', name: '見本 花子', kana: 'ミホン ハナコ' }] });
await p.goto(`${B}/admin/day/${D}`); await p.waitForSelector('td[data-cell="540:1"] input'); await p.waitForTimeout(600);
const input = (k) => p.locator(`td[data-cell="${k}"] input`);
const type = async (k, v) => { await input(k).click(); await p.keyboard.type(v); await p.keyboard.press('Enter'); await p.waitForTimeout(900); };

// 1) フルネームを打つ → 保存すると「姓」の表示に。データベースはフルネーム
await type('540:1', '見本 太郎（初診）');
ok('窓口でフルネームを入れても、保存すると予約表は姓だけ', (await input('540:1').inputValue()) === '見本（初診）', await input('540:1').inputValue());
ok('データベースにはフルネーム（数え方は今までどおり）', dbText(540, 1) === '見本 太郎（初診）');
// 2) カルテNo を打つ → 「1600 見本」（フルネームは出さない）。データベースは患者一覧のフルネーム・カルテNo
await input('600:2').click(); await p.keyboard.type('１６００'); await p.waitForTimeout(700); await p.keyboard.press('Enter'); await p.waitForTimeout(1200);
const v2 = await input('600:2').inputValue();
ok('カルテNo（全角でも）を入れると「カルテNo 姓」（フルネームは出ない）', v2 === '1600 見本' && !(await p.locator('#grid').innerText()).includes('見本 花子'), v2);
ok('データベースは患者一覧のフルネームとカルテNo', dbText(600, 2) === '見本 花子' && sql(`SELECT cardNo FROM cell WHERE storeId='${sid}' AND date='${D}' AND time=600 AND bed=2`) === '1600', dbText(600, 2));
// 3) 画面の文字に書き足す → フルネームのまま書き足される
await input('600:2').click(); await p.keyboard.press('End'); await p.keyboard.type('様6'); await p.keyboard.press('Enter'); await p.waitForTimeout(1200);
ok('書き足すとフルネームのまま（同じ人）', dbText(600, 2) === '見本 花子様6' && (await input('600:2').inputValue()) === '1600 見本様6', `${dbText(600, 2)} / ${await input('600:2').inputValue()}`);
// 4) 元に戻す（書き足す前へ）
await p.getByRole('button', { name: /^↶ 元に戻す（/ }).click(); await p.waitForTimeout(1500);
ok('元に戻すと書き足す前に（フルネームは消えない）', dbText(600, 2) === '見本 花子' && (await input('600:2').inputValue()) === '1600 見本', `${dbText(600, 2)} / ${await input('600:2').inputValue()}`);
// 5) 同じお名前を別の時間に入れる → お知らせ（姓が同じでも別の方は知らせない）
await type('660:3', '見本 次郎');
ok('同じ姓の別の方は知らせない', dialogs.length === 0, dialogs.join(' / '));
await type('720:1', '見本 太郎');
ok('同じお名前（フルネーム）は知らせる', dialogs.length === 1 && dialogs[0].includes('9:00 ベッド1') && dialogs[0].includes('12:00 ベッド1') && !dialogs[0].includes('太郎'), dialogs.join(' / '));
// 6) 開き直しても、予約表にフルネームは出ない
await p.reload(); await p.waitForSelector('td[data-cell="540:1"] input'); await p.waitForTimeout(800);
const all = await p.locator('#grid input').evaluateAll((els) => els.map((e) => e.value).join(' '));
ok('開き直しても予約表にフルネームは出ない', !/見本 (太郎|花子|次郎)/.test(all) && all.includes('1600 見本'), all.match(/\S*見本\S*/g)?.join(' '));
ok('印刷の画面にもフルネームは出ない', !/見本 (太郎|花子|次郎)/.test(JSON.stringify((await api('GET', `/api/admin/day?date=${D}`))[1].data.cells)));
// 7) ゆっくり打っても（途中で保存されても）、入力中のセルの文字は変わらない（日本語入力の変換中に文字が変わると入力が崩れるため）
await input('960:2').click();
for (const ch of 'もちづきたろう') { await p.keyboard.type(ch); await p.waitForTimeout(350); }
ok('入力中は打った文字のまま（途中で保存されても置き換えない）', (await input('960:2').inputValue()) === 'もちづきたろう', await input('960:2').inputValue());
await p.keyboard.press('Enter'); await p.waitForTimeout(1200);
ok('セルを離れると「姓」に（ひらがなは名字らしい前の部分を出し、うしろ 3 文字だけ伏せる）', (await input('960:2').inputValue()) === 'もちづき●●●' && dbText(960, 2) === 'もちづきたろう', `${await input('960:2').inputValue()} / ${dbText(960, 2)}`);
// 8) 患者一覧の確かめ（カルテNo → お名前）も「カルテNo 姓」
ok('カルテNo の確かめも「カルテNo 姓」', (await api('GET', '/api/admin/patients/lookup?no=1600'))[1].name === '1600 見本');
ok('画面のエラーなし', errs.length === 0, errs.join(' / '));
await br.close();
console.log(process.exitCode ? 'GRIDNAME FAILED' : 'GRIDNAME OK');
