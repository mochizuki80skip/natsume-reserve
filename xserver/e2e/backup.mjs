// Xserver（PHP）版：毎日のバックアップ（鍵をかけてメールへ）。鍵を作る → 送る → 開ける道具で開く → 別のデータベースに戻せる（サンプルのデータ）
// 例：BASE_URL=http://127.0.0.1:3003 HQ_PASSWORD=... CHROMIUM_PATH=... node e2e/backup.mjs
import { createRequire } from 'node:module';
import { execSync } from 'node:child_process';
import fs from 'node:fs';
import crypto from 'node:crypto';
import zlib from 'node:zlib';
const { chromium } = createRequire(new URL('../frontend/package.json', import.meta.url))('playwright');
import { skipWhatsNew } from './seen.mjs';
const B = process.env.BASE_URL ?? 'http://127.0.0.1:3003';
const DB = process.env.DB_NAME ?? 'booking';
const MAIL = process.env.MAIL_LOG ?? '/tmp/natsume-mail.log';
const HQPW = process.env.HQ_PASSWORD ?? 'hq-pass';
const sql = (q, db = DB) => execSync(`mysql -uroot --default-character-set=utf8mb4 -N ${db}`, { input: q }).toString().trim();
const br = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
skipWhatsNew(br);
const ok = (l, c, x = '') => { console.log(`${c ? 'PASS' : 'FAIL'} ${l} ${x}`); if (!c) process.exitCode = 1; };
const errs = [];
const ctx = await br.newContext({ viewport: { width: 1300, height: 1000 }, acceptDownloads: true });
const p = await ctx.newPage(); p.on('pageerror', (e) => errs.push(e.message)); p.on('dialog', (d) => d.accept());
const api = (m, u, b) => p.evaluate(async ([m, u, b]) => { const r = await fetch(u, { method: m, headers: { 'Content-Type': 'application/json' }, body: b ? JSON.stringify(b) : undefined }); return [r.status, await r.json().catch(() => null)]; }, [m, u, b]);
sql('DELETE FROM rate_limit');
await p.goto(`${B}/admin/login`); await p.fill('input[autocomplete="username"]', 'HQ'); await p.fill('input[type=password]', HQPW); await p.click('button[type=submit]'); await p.waitForURL((u) => !u.pathname.includes('/login'));
const lastMail = () => fs.readFileSync(MAIL, 'utf8').trim().split('\n').map((l) => JSON.parse(l)).pop();

// ---------- 守り ----------
ok('パスワードなしでは送り先を変えられない', (await api('PUT', '/api/admin/hq/backup', { email: 'mihon-backup@example.com' }))[0] === 400);
ok('鍵の形でないものは受けない', (await api('PUT', '/api/admin/hq/backup', { password: HQPW, publicKey: 'abc' }))[0] === 400);
const st = await (await br.newContext()).newPage();
await st.goto(`${B}/admin/login/S001`); await st.fill('input[type=password]', 'password'); await st.click('button[type=submit]'); await st.waitForURL(/admin\/day/);
ok('店舗のアカウントでは見られない', (await st.evaluate(async () => (await fetch('/api/admin/hq/backup')).status)) === 403);

// ---------- 画面で：送り先・鍵を作る（開ける鍵と開ける道具を保存）→ 今すぐ送る ----------
await p.goto(`${B}/admin/hq#backup`);
const sec = p.getByRole('region', { name: 'バックアップ' });
const fold = p.locator('[data-fold="backup"]');
await fold.locator(':scope > button').waitFor();
if ((await fold.getAttribute('data-closed')) !== null) await fold.locator(':scope > button').click();
await sec.getByLabel('バックアップの送り先').waitFor();
await sec.getByLabel('ログインのパスワード（バックアップ）').fill(HQPW);
await sec.getByLabel('バックアップの送り先').fill('mihon-backup@example.com');
await sec.getByRole('button', { name: '保存', exact: true }).click(); await p.waitForSelector('text=送り先を保存しました');
const dls = [];
p.on('download', (d) => dls.push(d));
await sec.getByRole('button', { name: '鍵を作る' }).click();
await p.waitForSelector('text=鍵を作りました', { timeout: 30000 });
await p.waitForTimeout(1000);
const keyDl = dls.find((d) => d.suggestedFilename().endsWith('.pem')), toolDl = dls.find((d) => d.suggestedFilename().endsWith('.html'));
ok('開ける鍵と開ける道具を保存', !!keyDl && !!toolDl, dls.map((d) => d.suggestedFilename()).join(','));
const keyPath = await keyDl.path(), toolPath = await toolDl.path();
ok('サーバーには閉める鍵だけ（開ける鍵は置かない）', sql("SELECT backupPubKey FROM global_setting").includes('PUBLIC KEY') && !sql('SELECT backupPubKey FROM global_setting').includes('PRIVATE'));
await sec.getByRole('button', { name: '今すぐ送る' }).click(); await p.waitForSelector('text=送りました', { timeout: 60000 });
const m = lastMail();
ok('メールにバックアップが付いて送られる', m.to[0] === 'mihon-backup@example.com' && /\.ntsbk$/.test(m.file) && m.size > 1000, JSON.stringify({ ...m, body: undefined }));
const file = fs.readFileSync(MAIL + '.att');
ok('中身は鍵がかかっている（氏名などの文字が読めない）', file.subarray(0, 7).toString() === 'NTSBK1\n' && !file.toString('latin1').includes('reservation') && !file.toString('utf8').includes('見本'));
ok('画面に最後のバックアップ', (await sec.getByRole('table', { name: 'バックアップの状態' }).innerText()).includes('✓'));

// ---------- 開ける鍵で開く（Node でも確かめる） ----------
const nl1 = file.indexOf(10), nl2 = file.indexOf(10, nl1 + 1);
const h = JSON.parse(file.subarray(nl1 + 1, nl2).toString());
const aes = crypto.privateDecrypt({ key: fs.readFileSync(keyPath, 'utf8'), padding: crypto.constants.RSA_PKCS1_OAEP_PADDING, oaepHash: 'sha1' }, Buffer.from(h.ek, 'base64'));
const dec = crypto.createDecipheriv('aes-256-gcm', aes, Buffer.from(h.iv, 'base64')); dec.setAuthTag(Buffer.from(h.tag, 'base64'));
const sqlText = zlib.gunzipSync(Buffer.concat([dec.update(file.subarray(nl2 + 1)), dec.final()])).toString('utf8');
ok('開ける鍵で開ける（データベース全体の SQL）', sqlText.includes('CREATE TABLE `reservation`') && sqlText.includes('CREATE TABLE `global_setting`') && sqlText.includes('INSERT INTO `store`'));

// ---------- 開ける道具（オフラインの HTML）で開く ----------
const tp = await ctx.newPage(); tp.on('pageerror', (e) => errs.push(e.message));
const bkPath = '/tmp/natsume-test-backup.ntsbk'; fs.copyFileSync(MAIL + '.att', bkPath);
const toolHtml = '/tmp/natsume-backup-open.html'; fs.copyFileSync(toolPath, toolHtml); // 保存したファイルは拡張子がないので .html にして開く
await tp.goto('file://' + toolHtml);
await tp.setInputFiles('#key', keyPath); await tp.setInputFiles('#bk', bkPath);
const [sqlDl] = await Promise.all([tp.waitForEvent('download'), tp.click('#go')]);
const toolSql = fs.readFileSync(await sqlDl.path(), 'utf8');
ok('開ける道具で開ける（ネットなし・同じ中身）', toolSql === sqlText && (await tp.locator('#out').innerText()).includes('開けました'));

// ---------- 別のデータベースに戻せる ----------
sql('DROP DATABASE IF EXISTS booking_restore; CREATE DATABASE booking_restore CHARACTER SET utf8mb4', '');
execSync('mysql -uroot --default-character-set=utf8mb4 booking_restore', { input: toolSql });
ok('戻すと同じデータになる（予約・店舗・アカウントの数）', ['reservation', 'store', 'admin_account', 'cell'].every((t) => sql(`SELECT COUNT(*) FROM \`${t}\``) === sql(`SELECT COUNT(*) FROM \`${t}\``, 'booking_restore')));
sql('DROP DATABASE booking_restore', '');

// ---------- 送り先を変えると、前の送り先に知らせる ----------
ok('送り先を変える', (await api('PUT', '/api/admin/hq/backup', { password: HQPW, email: 'mihon-backup2@example.com' }))[0] === 200);
const n = lastMail();
ok('前の送り先に「変わりました」', n.to[0] === 'mihon-backup@example.com' && n.subject.includes('設定が変わりました'), JSON.stringify(n));
ok('記録に残る', Number(sql("SELECT COUNT(*) FROM access_log WHERE kind='backup'")) >= 2);

// ---------- 毎日の自動（cron）：今日は済んでいれば送らない・届いていないと警告 ----------
sql("UPDATE global_setting SET backupLastAt = DATE_SUB(NOW(), INTERVAL 3 DAY)");
const me = (await api('GET', '/api/admin/me'))[1];
ok('2 日以上送れていなければ本部に警告', me.backupStale === true);
const c1 = JSON.parse(execSync('php app/cron/backup.php', { env: { ...process.env, MAIL_LOG: MAIL } }).toString());
ok('毎日の自動で送る', c1.ok === true, JSON.stringify(c1));
const c2 = JSON.parse(execSync('php app/cron/backup.php', { env: { ...process.env, MAIL_LOG: MAIL } }).toString());
ok('同じ日の 2 回目は送らない', c2.skipped === true, JSON.stringify(c2));
ok('今すぐ保存はパスワードが必要', (await api('POST', '/api/admin/hq/backup/download', {}))[0] === 400);
ok('画面のエラーなし', errs.length === 0, errs.join(' / '));
sql("UPDATE global_setting SET backupEmail = '', backupPubKey = NULL, backupKeyAt = NULL, backupLastAt = NULL, backupLastOk = 0, backupLastInfo = ''");
await br.close();
console.log(process.exitCode ? 'BACKUP FAILED' : 'BACKUP OK');
