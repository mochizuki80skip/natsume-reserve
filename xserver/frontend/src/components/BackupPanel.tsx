// 本部：毎日のバックアップ（データを消された・壊された・入れなくなったときに戻すため）
// 鍵をかけて、サーバーの外のメール（本部専用）へ毎日送る。開ける鍵はこの画面で作り、本部が USB と紙で保管する（サーバーには置かない）
import { useEffect, useState } from 'react';
import { makeBackupKeys, openToolHtml, saveFile } from '@/lib/backupTool';

interface Status { email: string; hasKey: boolean; keyAt: string | null; lastAt: string | null; lastOk: boolean; lastInfo: string; stale: boolean }

async function call(method: string, url: string, body?: unknown) {
  const r = await fetch(url, { method, headers: { 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
  const j = await r.json().catch(() => ({}));
  if (!r.ok) throw new Error(j.error ?? '保存できませんでした');
  return j;
}

export default function BackupPanel() {
  const [s, setS] = useState<Status | null>(null);
  const [email, setEmail] = useState('');
  const [pw, setPw] = useState('');
  const [msg, setMsg] = useState('');
  const [busy, setBusy] = useState(false);
  const load = async () => { const j = await call('GET', '/api/admin/hq/backup'); setS(j); setEmail(j.email); };
  useEffect(() => { load().catch((e) => setMsg(e.message)); }, []);
  const run = async (label: string, fn: () => Promise<void>) => {
    setBusy(true); setMsg('');
    try { await fn(); } catch (e) { setMsg(`${label}：${(e as Error).message}`); } finally { setBusy(false); }
  };
  if (!s) return <p className="text-sm text-slate-500">{msg || '読み込み中…'}</p>;
  const needPw = () => { if (!pw) throw new Error('ログインのパスワードを入れてください'); };

  return (
    <section aria-label="バックアップ" id="backup" className="space-y-3 rounded border bg-white p-4 text-sm">
      <h2 className="text-base font-bold">💾 バックアップ（毎日・鍵付きでメールへ）</h2>
      <p className="text-slate-600">毎日、データベース全体に<b>鍵をかけて</b>、下のメールアドレスへ送ります。送ったメールはサーバー側からは消せないため、データを消された・壊されたときも、その日の状態に戻せます。</p>
      {s.stale && (s.email || s.hasKey) && <p role="alert" className="rounded border border-red-300 bg-red-50 px-3 py-2 font-bold text-red-800">⚠ 2 日以上、送れたバックアップがありません。{s.lastInfo && `（${s.lastInfo}）`}</p>}
      <table className="w-full max-w-xl" aria-label="バックアップの状態"><tbody>
        <tr className="border-b"><th className="w-40 py-1 text-left font-normal text-slate-500">最後のバックアップ</th><td>{s.lastAt ? `${s.lastAt.slice(0, 16)}　${s.lastOk ? '✓ ' : '✕ '}${s.lastInfo}` : 'まだありません'}</td></tr>
        <tr className="border-b"><th className="py-1 text-left font-normal text-slate-500">送り先</th><td>{s.email || '未設定'}</td></tr>
        <tr className="border-b"><th className="py-1 text-left font-normal text-slate-500">鍵</th><td>{s.hasKey ? `登録済み（${(s.keyAt ?? '').slice(0, 10)} 作成）` : '未作成'}</td></tr>
      </tbody></table>

      <div className="max-w-xl space-y-2 rounded border p-3">
        <label className="block">ログインのパスワード（送り先・鍵を変える・保存するときに必要）
          <input type="password" autoComplete="current-password" value={pw} onChange={(e) => setPw(e.target.value)} className="mt-1 block w-64 rounded border px-2 py-1" aria-label="ログインのパスワード（バックアップ）" />
        </label>
        <label className="block">送り先のメールアドレス（本部専用の Gmail をおすすめします）
          <span className="mt-1 flex gap-2">
            <input type="email" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="backup-xxxx@gmail.com" className="w-72 rounded border px-2 py-1" aria-label="バックアップの送り先" />
            <button type="button" disabled={busy} className="rounded border px-3 py-1 font-bold" onClick={() => run('送り先', async () => { needPw(); setS(await call('PUT', '/api/admin/hq/backup', { password: pw, email })); setMsg('送り先を保存しました'); })}>保存</button>
          </span>
        </label>
        <div>
          <button type="button" disabled={busy} className="rounded border px-3 py-1 font-bold" onClick={() => run('鍵', async () => {
            needPw();
            if (s.hasKey && !confirm('鍵を作り直すと、これから送るバックアップは新しい鍵でしか開けません（前のバックアップは前の鍵で開きます）。作り直しますか？')) return;
            const k = await makeBackupKeys();
            setS(await call('PUT', '/api/admin/hq/backup', { password: pw, publicKey: k.publicPem }));
            saveFile('natsume-backup-key.pem', k.privatePem, 'application/x-pem-file');
            saveFile('natsume-backup-open.html', openToolHtml(), 'text/html');
            setMsg('鍵を作りました。「natsume-backup-key.pem」（開ける鍵）と「natsume-backup-open.html」（開ける道具）を保存しました。USB 2 本に入れ、紙にも印刷して、別々の場所に保管してください。この画面からはもう取り出せません。');
          })}>{s.hasKey ? '鍵を作り直す' : '鍵を作る'}</button>
          <button type="button" disabled={busy || !s.hasKey || !s.email} className="ml-2 rounded bg-brand px-3 py-1 font-bold text-white disabled:opacity-40" onClick={() => run('今すぐ送る', async () => {
            const j = await call('POST', '/api/admin/hq/backup/run'); setS(j.status); setMsg(j.result.ok ? `送りました（${j.result.size}）。メールが届いたか確かめてください。` : `送れませんでした：${j.result.error}`);
          })}>今すぐ送る</button>
          <button type="button" disabled={busy || !s.hasKey} className="ml-2 rounded border px-3 py-1" onClick={() => run('今すぐ保存', async () => {
            needPw();
            const r = await fetch('/api/admin/hq/backup/download', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ password: pw }) });
            if (!r.ok) throw new Error((await r.json().catch(() => ({}))).error ?? '保存できませんでした');
            const name = /filename="([^"]+)"/.exec(r.headers.get('content-disposition') ?? '')?.[1] ?? 'natsume-backup.ntsbk';
            saveFile(name, await r.arrayBuffer()); setMsg(`「${name}」を保存しました（鍵がかかっています）。`);
          })}>今すぐ保存（この端末へ）</button>
        </div>
      </div>
      {msg && <p role="status" className="rounded bg-slate-50 px-3 py-2">{msg}</p>}
      <details className="max-w-xl rounded border p-3">
        <summary className="cursor-pointer font-bold">戻し方（データを消された・壊されたとき）</summary>
        <ol className="mt-2 list-decimal space-y-1 pl-5">
          <li>メールから、戻したい日のバックアップ（.ntsbk）を保存する。</li>
          <li>保管している「開ける道具」（natsume-backup-open.html）を Chrome で開き、「開ける鍵」とバックアップを選んで「開く」を押す（ネットにつながなくても使えます）。</li>
          <li>出てきた .sql を、Xサーバー（または新しいサーバー）の phpMyAdmin の「インポート」で読み込む。</li>
          <li>プログラムは更新ファイル（zip）か GitHub から入れ直す。</li>
        </ol>
        <p className="mt-2 text-slate-600">年に 1 回は、試しのデータベースに戻す練習をおすすめします。開ける鍵をなくすと、バックアップは開けません（そのときは鍵を作り直し、これからの分を守ります）。</p>
      </details>
    </section>
  );
}
