// パスワードの変更（本部が決めたパスワード・決まりに合わないパスワードのとき）。
// 本部・管轄MG・経理：変えるまでほかの画面は使えない。店舗：お知らせの帯から開く（共用のパソコンのため、使えなくはしない）
import { useState } from 'react';

export const PASSWORD_RULE = '12 文字以上で、英字（大文字・小文字）・数字・記号のうち 2 種類以上を混ぜてください。ID（店舗コード）や「password」などの推測されやすい文字は使えません。';

export function PasswordChangeForm({ onDone }: { onDone: () => void }) {
  const [pw, setPw] = useState({ current: '', next: '', again: '' });
  const [msg, setMsg] = useState('');
  async function submit(e: React.FormEvent) {
    e.preventDefault();
    if (pw.next !== pw.again) { setMsg('新しいパスワードが 2 回とも同じになるように入れてください'); return; }
    const r = await fetch('/api/admin/store', { method: 'PATCH', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ current: pw.current, next: pw.next }) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) { setMsg(j.error ?? '変更できませんでした'); return; }
    onDone();
  }
  return (
    <form onSubmit={submit} className="space-y-3" aria-label="パスワードの変更">
      <p className="text-xs text-slate-600">{PASSWORD_RULE}</p>
      <label className="block text-sm">今のパスワード<input type="password" autoComplete="current-password" value={pw.current} onChange={(e) => setPw({ ...pw, current: e.target.value })} required className="mt-1 w-full rounded border px-2 py-1" /></label>
      <label className="block text-sm">新しいパスワード<input type="password" autoComplete="new-password" minLength={12} value={pw.next} onChange={(e) => setPw({ ...pw, next: e.target.value })} required className="mt-1 w-full rounded border px-2 py-1" /></label>
      <label className="block text-sm">新しいパスワード（もう一度）<input type="password" autoComplete="new-password" minLength={12} value={pw.again} onChange={(e) => setPw({ ...pw, again: e.target.value })} required className="mt-1 w-full rounded border px-2 py-1" /></label>
      {msg && <p className="text-sm text-red-700" role="alert">{msg}</p>}
      <button type="submit" className="rounded bg-brand px-4 py-2 font-bold text-white">変更する</button>
    </form>
  );
}

/** 本部・管轄MG・経理：変えるまでこの画面だけ */
export function ForcedPasswordChange({ onDone }: { onDone: () => void }) {
  return (
    <main className="mx-auto max-w-md px-4 pt-12">
      <h1 className="text-xl font-bold">🔒 パスワードを変更してください</h1>
      <p className="mt-2 text-sm text-slate-700">セキュリティ強化のため、パスワードの決まりを強くしました。今のパスワードが決まりに合わないか、本部が決めた（初期の）パスワードです。変更すると、いつもの画面が使えます。</p>
      <div className="mt-4 rounded border bg-white p-4"><PasswordChangeForm onDone={onDone} /></div>
      <form action="/api/admin/logout" method="post" className="mt-3 text-right"><button className="text-sm underline">ログアウト</button></form>
    </main>
  );
}

/** 店舗：お知らせの帯と、開いて変える欄 */
export function PasswordChangeBanner({ onDone }: { onDone: () => void }) {
  const [open, setOpen] = useState(false);
  return (
    <div className="no-print border-b border-amber-300 bg-amber-50 px-3 py-1.5 text-sm text-amber-900" role="note" aria-label="パスワードの変更のお願い">
      🔒 セキュリティ強化のため、<b>パスワードの変更</b>をお願いします（今のパスワードが短い・簡単なため）。変えたら、店舗の皆さんに新しいパスワードを伝えてください。
      <button type="button" onClick={() => setOpen(!open)} className="ml-2 rounded border border-amber-500 bg-white px-2 font-bold">{open ? '閉じる' : '変更する'}</button>
      {open && <div className="mt-2 max-w-md rounded border bg-white p-3"><PasswordChangeForm onDone={() => { setOpen(false); onDone(); }} /></div>}
    </div>
  );
}
