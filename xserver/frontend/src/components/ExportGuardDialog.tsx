// 個人情報の出力（Excel に保存）の前に、パスワードを入れ直してもらう。
// 保存したファイルにはパスワードがかかっていて、開くときのパスワードはこの画面に 1 回だけ出す。出力は本部の「出力・表示の記録」に残る
import { useEffect, useState } from 'react';

/** 個人情報を含む出力（サーバーの ExportGuard::PATHS と同じ） */
export const EXPORT_PATHS = [
  '/api/admin/reservations/export', '/api/admin/hq/history/export', '/api/admin/karte/export', '/api/admin/hq/accidents/export',
  '/api/admin/accident-ends/export', '/api/admin/churn/export', '/api/admin/madoguchi/export', '/api/admin/acct/madoguchi/export',
];

export default function ExportGuardDialog({ role }: { role: string }) {
  const [href, setHref] = useState<string | null>(null);
  const [pw, setPw] = useState('');
  const [full, setFull] = useState(false);
  const [err, setErr] = useState('');
  const [busy, setBusy] = useState(false);
  const [filePw, setFilePw] = useState('');
  const [copied, setCopied] = useState(false);

  // 画面のどこの「Excel に保存」を押しても、ここで受ける
  useEffect(() => {
    const on = (e: MouseEvent) => {
      const a = (e.target as HTMLElement | null)?.closest?.('a[href]') as HTMLAnchorElement | null;
      if (!a) return;
      const u = new URL(a.getAttribute('href') ?? '', window.location.origin);
      if (u.origin !== window.location.origin || !EXPORT_PATHS.includes(u.pathname) || u.searchParams.has('ticket')) return;
      e.preventDefault();
      setHref(u.pathname + u.search); setPw(''); setFull(false); setErr(''); setFilePw(''); setCopied(false);
    };
    document.addEventListener('click', on, true);
    return () => document.removeEventListener('click', on, true);
  }, []);
  if (!href) return null;
  const path = href.split('?')[0];
  const canFull = role === 'hq' && path === '/api/admin/reservations/export';

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true); setErr('');
    const r = await fetch('/api/admin/export-ticket', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ password: pw, path, fullPhone: canFull && full }) });
    const j = await r.json().catch(() => ({}));
    setBusy(false);
    if (!r.ok) { setErr(j.error ?? '確認できませんでした'); return; }
    setPw('');
    setFilePw(j.filePassword);
    const a = document.createElement('a');
    a.href = `${href}${href!.includes('?') ? '&' : '?'}ticket=${j.ticket}`;
    document.body.appendChild(a); a.click(); a.remove();
  }
  const close = () => { setHref(null); setFilePw(''); };

  return (
    <div className="no-print fixed inset-0 z-[70] flex items-center justify-center bg-black/40 p-3" role="dialog" aria-label="個人情報の出力の確認">
      <div className="w-full max-w-md rounded-lg bg-white p-4 text-sm shadow-xl">
        {!filePw ? (
          <form onSubmit={submit} className="space-y-3">
            <h2 className="text-base font-bold">🔒 個人情報の出力の確認</h2>
            <p className="text-xs text-slate-600">個人情報を含むファイルを保存します。安全のため、<b>ログインのパスワード</b>をもう一度入れてください。保存したファイルにはパスワードがかかり、出力したことは記録されます。</p>
            <label className="block font-bold">パスワード<input type="password" autoComplete="current-password" value={pw} onChange={(e) => setPw(e.target.value)} autoFocus required aria-label="ログインのパスワード" className="mt-1 block w-full rounded border px-2 py-1.5 font-normal" /></label>
            {canFull && <label className="block text-xs"><input type="checkbox" checked={full} onChange={(e) => setFull(e.target.checked)} /> 電話番号を全部出す（本部だけ。ふだんは下 4 桁）</label>}
            {err && <p className="text-red-700" role="alert">{err}</p>}
            <div className="flex justify-end gap-2">
              <button type="button" onClick={close} className="rounded border px-3 py-1">やめる</button>
              <button type="submit" disabled={busy} className="rounded bg-brand px-3 py-1 font-bold text-white disabled:opacity-50">{busy ? '確認中…' : '確認して保存'}</button>
            </div>
          </form>
        ) : (
          <div className="space-y-3">
            <h2 className="text-base font-bold">✅ 保存しました</h2>
            <p>ファイルを Excel で開くときに、次の<b>パスワード</b>を入れてください。</p>
            <p className="rounded border-2 border-brand bg-brand-light px-3 py-2 text-center font-mono text-xl font-bold tracking-wider text-brand-dark" aria-label="ファイルのパスワード">{filePw}</p>
            <button type="button" onClick={() => { navigator.clipboard?.writeText(filePw).then(() => setCopied(true)).catch(() => undefined); }} className="w-full rounded border px-3 py-1">{copied ? 'コピーしました' : 'パスワードをコピー'}</button>
            <ul className="list-disc pl-5 text-xs text-slate-600">
              <li>このパスワードは<b>この画面にだけ</b>出ます。閉じると二度と表示できません（必要ならもう一度保存してください）。</li>
              <li>ファイルとパスワードを<b>同じメール・チャットで送らない</b>でください。</li>
              <li>使い終わったファイルは消してください。</li>
            </ul>
            <div className="text-right"><button type="button" onClick={close} className="rounded bg-brand px-4 py-1 font-bold text-white">閉じる</button></div>
          </div>
        )}
      </div>
    </div>
  );
}
