// 確認テスト用：個人情報の出力（パスワードの入れ直し → パスワード付き Excel）を取り出し、パスワードで開いて中の文字を読む
import crypto from 'node:crypto';
import zlib from 'node:zlib';

/** 画面と同じ手順で出力する：パスワードを確かめて許可を受け取り、その許可で Excel を取り出す */
export async function exportFetch(page, url, password, fullPhone = false) {
  return page.evaluate(async ([url, password, fullPhone]) => {
    const path = url.split('?')[0];
    const t = await fetch('/api/admin/export-ticket', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ password, path, fullPhone }) });
    const tj = await t.json().catch(() => ({}));
    if (!t.ok) return { ticketStatus: t.status, error: tj.error };
    const r = await fetch(`${url}${url.includes('?') ? '&' : '?'}ticket=${tj.ticket}`);
    const buf = new Uint8Array(await r.arrayBuffer());
    let bin = ''; for (const b of buf) bin += String.fromCharCode(b);
    return { ticketStatus: 200, status: r.status, type: r.headers.get('content-type') ?? '', body: btoa(bin), filePassword: tj.filePassword, ticket: tj.ticket };
  }, [url, password, fullPhone]);
}

// ---------- OLE 複合ファイルを読む（最小限） ----------
function readCfb(buf) {
  const u32 = (o) => buf.readUInt32LE(o);
  if (buf.readUInt32BE(0) !== 0xd0cf11e0) throw new Error('OLE ではない');
  const ss = 1 << buf.readUInt16LE(30), mss = 1 << buf.readUInt16LE(32);
  const sec = (n) => 512 + n * ss;
  const nFat = u32(44), dirStart = u32(48), cutoff = u32(56), miniFatStart = u32(60);
  const fatSecs = []; for (let i = 0; i < Math.min(nFat, 109); i++) fatSecs.push(u32(76 + i * 4));
  const fat = []; for (const s of fatSecs) for (let i = 0; i < ss / 4; i++) fat.push(buf.readUInt32LE(sec(s) + i * 4));
  const chain = (start, tbl) => { const out = []; let n = start; while (n < 0xfffffffa && out.length < 1e6) { out.push(n); n = tbl[n]; } return out; };
  const readChain = (start) => Buffer.concat(chain(start, fat).map((n) => buf.subarray(sec(n), sec(n) + ss)));
  const dir = readChain(dirStart);
  const entries = [];
  for (let o = 0; o + 128 <= dir.length; o += 128) {
    const nl = dir.readUInt16LE(o + 64);
    entries.push({ name: dir.subarray(o, o + Math.max(0, nl - 2)).toString('utf16le'), type: dir[o + 66], start: dir.readUInt32LE(o + 116), size: dir.readUInt32LE(o + 120) });
  }
  const root = entries[0];
  const mini = root.start < 0xfffffffa ? readChain(root.start) : Buffer.alloc(0);
  const miniFatBuf = miniFatStart < 0xfffffffa ? readChain(miniFatStart) : Buffer.alloc(0);
  const miniFat = []; for (let i = 0; i + 4 <= miniFatBuf.length; i += 4) miniFat.push(miniFatBuf.readUInt32LE(i));
  const stream = (name) => {
    const e = entries.find((x) => x.name === name && x.type === 2);
    if (!e) throw new Error(`${name} がない`);
    if (e.size < cutoff) return Buffer.concat(chain(e.start, miniFat).map((n) => mini.subarray(n * mss, n * mss + mss))).subarray(0, e.size);
    return readChain(e.start).subarray(0, e.size);
  };
  return { stream, names: entries.map((e) => e.name) };
}

// ---------- パスワードで開く（ECMA-376 Agile） ----------
function decryptAgile(file, password) {
  const cfb = readCfb(file);
  const info = cfb.stream('EncryptionInfo').subarray(8).toString('utf8');
  const attr = (tag, a) => Buffer.from(new RegExp(`<${tag}[^>]*\\s${a}="([^"]+)"`).exec(info)[1], 'base64');
  const keySalt = attr('keyData', 'saltValue'), pwSalt = attr('p:encryptedKey', 'saltValue'), encKey = attr('p:encryptedKey', 'encryptedKeyValue');
  const spin = Number(/spinCount="(\d+)"/.exec(info)[1]);
  const sha = (...b) => crypto.createHash('sha512').update(Buffer.concat(b)).digest();
  let h = sha(pwSalt, Buffer.from(password, 'utf16le'));
  for (let i = 0; i < spin; i++) { const n = Buffer.alloc(4); n.writeUInt32LE(i); h = sha(n, h); }
  const dec = (data, key, iv) => { const d = crypto.createDecipheriv('aes-256-cbc', key, iv); d.setAutoPadding(false); return Buffer.concat([d.update(data), d.final()]); };
  const k3 = sha(h, Buffer.from([0x14, 0x6e, 0x0b, 0xe7, 0xab, 0xac, 0xd0, 0xd6])).subarray(0, 32);
  const secret = dec(encKey, k3, pwSalt).subarray(0, 32);
  const pkg = cfb.stream('EncryptedPackage');
  const size = Number(pkg.readBigUInt64LE(0));
  const parts = [];
  for (let off = 8, i = 0; off < pkg.length; off += 4096, i++) {
    const n = Buffer.alloc(4); n.writeUInt32LE(i);
    parts.push(dec(pkg.subarray(off, Math.min(off + 4096, pkg.length)), secret, sha(keySalt, n).subarray(0, 16)));
  }
  const out = Buffer.concat(parts).subarray(0, size);
  if (out.readUInt32LE(0) !== 0x04034b50) throw new Error('パスワードが違うか、壊れています');
  return { xlsx: out, names: cfb.names };
}

// ---------- xlsx の中の文字（シートと共有文字列）を読む ----------
function unzipText(zip) {
  let eocd = zip.lastIndexOf(Buffer.from([0x50, 0x4b, 0x05, 0x06]));
  const n = zip.readUInt16LE(eocd + 10); let p = zip.readUInt32LE(eocd + 16);
  let text = '';
  for (let i = 0; i < n; i++) {
    const method = zip.readUInt16LE(p + 10), csize = zip.readUInt32LE(p + 20), nl = zip.readUInt16LE(p + 28), el = zip.readUInt16LE(p + 30), cl = zip.readUInt16LE(p + 32), off = zip.readUInt32LE(p + 42);
    const name = zip.subarray(p + 46, p + 46 + nl).toString();
    const lnl = zip.readUInt16LE(off + 26), lel = zip.readUInt16LE(off + 28);
    const data = zip.subarray(off + 30 + lnl + lel, off + 30 + lnl + lel + csize);
    if (/^xl\/(worksheets\/|sharedStrings)/.test(name)) text += (method === 8 ? zlib.inflateRawSync(data) : data).toString('utf8');
    p += 46 + nl + el + cl;
  }
  return text.replace(/<[^>]+>/g, ' ').replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"');
}

/** パスワード付き Excel（base64）を開いて、中の文字を返す。パスワードが違えば例外 */
export function openExport(base64, password) {
  const { xlsx, names } = decryptAgile(Buffer.from(base64, 'base64'), password);
  return { text: unzipText(xlsx), names };
}
