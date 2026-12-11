// 毎日のバックアップの鍵（ブラウザの中で作る。開ける鍵はサーバーへ送らない）と、オフラインで使える「開ける道具」（1 枚の HTML）
// 形：RSA-OAEP（SHA-1）3072 ビット。サーバー（PHP の openssl）で AES-256-GCM の鍵を包む形と合わせている

const pem = (label: string, der: ArrayBuffer) => {
  const b64 = btoa(String.fromCharCode(...new Uint8Array(der)));
  return `-----BEGIN ${label}-----\n${b64.replace(/(.{64})/g, '$1\n').replace(/\n$/, '')}\n-----END ${label}-----\n`;
};

/** 鍵を作る：{ publicPem（サーバーに置く閉める鍵）, privatePem（本部が保管する開ける鍵） } */
export async function makeBackupKeys(): Promise<{ publicPem: string; privatePem: string }> {
  const k = await crypto.subtle.generateKey({ name: 'RSA-OAEP', modulusLength: 3072, publicExponent: new Uint8Array([1, 0, 1]), hash: 'SHA-1' }, true, ['encrypt', 'decrypt']);
  return {
    publicPem: pem('PUBLIC KEY', await crypto.subtle.exportKey('spki', k.publicKey)),
    privatePem: pem('PRIVATE KEY', await crypto.subtle.exportKey('pkcs8', k.privateKey)),
  };
}

/** 文字やバイトをファイルとして保存する */
export function saveFile(name: string, data: BlobPart, type = 'application/octet-stream') {
  const url = URL.createObjectURL(new Blob([data], { type }));
  const a = document.createElement('a');
  a.href = url; a.download = name; document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 5000);
}

/** バックアップを開く（ブラウザの中で。開ける道具と同じ手順）。中身の SQL（文字）を返す */
export async function openBackup(file: ArrayBuffer, privatePem: string): Promise<string> {
  const u8 = new Uint8Array(file);
  const nl1 = u8.indexOf(10), nl2 = u8.indexOf(10, nl1 + 1);
  if (new TextDecoder().decode(u8.slice(0, nl1)) !== 'NTSBK1') throw new Error('バックアップのファイルではありません');
  const h = JSON.parse(new TextDecoder().decode(u8.slice(nl1 + 1, nl2)));
  const b = (s: string) => Uint8Array.from(atob(s), (c) => c.charCodeAt(0));
  const der = b(privatePem.replace(/-----[^-]+-----/g, '').replace(/\s+/g, ''));
  const pk = await crypto.subtle.importKey('pkcs8', der, { name: 'RSA-OAEP', hash: 'SHA-1' }, false, ['decrypt']);
  const raw = await crypto.subtle.decrypt({ name: 'RSA-OAEP' }, pk, b(h.ek));
  const ak = await crypto.subtle.importKey('raw', raw, { name: 'AES-GCM' }, false, ['decrypt']);
  const ct = new Uint8Array(u8.length - nl2 - 1 + 16);
  ct.set(u8.slice(nl2 + 1)); ct.set(b(h.tag), u8.length - nl2 - 1);
  const gz = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: b(h.iv) }, ak, ct);
  const stream = new Blob([gz]).stream().pipeThrough(new DecompressionStream('gzip'));
  return await new Response(stream).text();
}

/** オフラインで使える「開ける道具」（1 枚の HTML。ネットにつながなくても、このファイルをブラウザで開けば使える） */
export function openToolHtml(): string {
  const js = `${openBackup.toString().replace(/^async function \w+/, 'async function openBackup')}
document.getElementById('go').onclick = async () => {
  const out = document.getElementById('out');
  try {
    const kf = document.getElementById('key').files[0], bf = document.getElementById('bk').files[0];
    if (!kf || !bf) { out.textContent = '開ける鍵とバックアップの両方を選んでください'; return; }
    out.textContent = '開いています…';
    const sql = await openBackup(await bf.arrayBuffer(), await kf.text());
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([sql], { type: 'text/plain' }));
    a.download = bf.name.replace(/\\.ntsbk$/, '') + '.sql'; a.click();
    out.textContent = '開けました。「' + a.download + '」を保存しました（' + Math.round(sql.length / 1024) + ' KB）。この SQL を phpMyAdmin の「インポート」で読み込むと、この日の状態に戻ります。';
  } catch (e) { out.textContent = '開けませんでした：' + (e && e.message ? e.message : e) + '（鍵が違うか、ファイルが壊れています）'; }
};`;
  return `<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WEB予約 バックアップを開く道具</title>
<style>body{font-family:"Hiragino Sans","Noto Sans JP",Meiryo,sans-serif;max-width:640px;margin:24px auto;padding:0 16px;color:#1f2937;line-height:1.8}h1{font-size:20px}label{display:block;margin:14px 0 4px;font-weight:700}button{margin-top:16px;padding:10px 18px;font-size:16px;font-weight:700;background:#0f766e;color:#fff;border:0;border-radius:8px}#out{margin-top:16px;padding:12px;background:#f5f7fa;border-radius:8px;white-space:pre-wrap}</style></head>
<body><h1>WEB予約 バックアップを開く道具</h1>
<p>このファイルは、ネットにつながなくても使えます（Chrome または Edge で開いてください）。開いた中身は、この端末の外には送りません。</p>
<label for="key">① 開ける鍵（natsume-backup-key.pem）</label><input id="key" type="file" accept=".pem,.txt">
<label for="bk">② バックアップ（メールに付いている .ntsbk）</label><input id="bk" type="file" accept=".ntsbk">
<button id="go" type="button">開く</button>
<div id="out">鍵とバックアップを選んで「開く」を押してください。</div>
<script>${js}</script></body></html>`;
}
