// 本部：個人情報の出力・表示の記録（だれが・いつ・何を・何件）。警告（短い時間に多すぎて止めたもの）は赤
import { useState } from 'react';
import { useFetch } from '@/lib/api';

interface Row { at: string; who: string; code: string; store: string; kind: string; kindText: string; target: string; detail: string; rows: number; ip: string }
interface Sum { who: string; code: string; export: number; exportRows: number; view: number; phone: number; alert: number }
interface Resp { from: string; to: string; alerts7: number; rows: Row[]; summary: Sum[] }

const KINDS: [string, string][] = [['', 'すべて'], ['export', '出力'], ['view', '一覧・検索'], ['phone', '電話番号の表示'], ['alert', '警告'], ['backup', 'バックアップ']];

export default function AccessLogViewer() {
  const [q, setQ] = useState({ kind: '', from: '', to: '' });
  const qs = new URLSearchParams(Object.entries(q).filter(([, v]) => v) as [string, string][]).toString();
  const { data, error } = useFetch<Resp>(`/api/admin/hq/access-log${qs ? `?${qs}` : ''}`);
  return (
    <section className="rounded border bg-white p-4 text-sm" aria-label="個人情報の出力・表示の記録" id="accessLog">
      <p className="text-xs text-slate-600">個人情報を含む一覧・検索を開いた記録、電話番号を全部表示した記録、Excel に出力した記録です。短い時間に多すぎる出力・表示は自動で止め、<b className="text-red-700">警告</b>として残します。</p>
      {data && data.alerts7 > 0 && <p className="mt-2 rounded bg-red-100 px-3 py-1.5 font-bold text-red-800" role="alert">⚠ 直近 7 日に警告が {data.alerts7} 件あります。下の「警告」で確かめてください。</p>}
      <div className="mt-2 flex flex-wrap items-center gap-2">
        <select value={q.kind} onChange={(e) => setQ({ ...q, kind: e.target.value })} aria-label="記録の種類" className="rounded border px-2 py-1">{KINDS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}</select>
        <input type="date" value={q.from || data?.from || ''} onChange={(e) => setQ({ ...q, from: e.target.value })} aria-label="いつから" className="rounded border px-2 py-1" />〜
        <input type="date" value={q.to || data?.to || ''} onChange={(e) => setQ({ ...q, to: e.target.value })} aria-label="いつまで" className="rounded border px-2 py-1" />
      </div>
      {error && <p className="mt-2 text-red-700">{error.message}</p>}
      {data && (
        <>
          <h3 className="mt-3 font-bold">アカウントごとの件数</h3>
          <div className="overflow-x-auto"><table className="mt-1 text-xs" aria-label="アカウントごとの件数">
            <thead><tr className="text-left text-slate-500"><th className="pr-4">アカウント</th><th className="pr-4 text-right">出力</th><th className="pr-4 text-right">出力した行</th><th className="pr-4 text-right">一覧・検索</th><th className="pr-4 text-right">電話番号の表示</th><th className="pr-4 text-right">警告</th></tr></thead>
            <tbody>{data.summary.map((s) => <tr key={s.code} className="border-t"><td className="pr-4">{s.who}</td><td className="pr-4 text-right tabular-nums">{s.export}</td><td className="pr-4 text-right tabular-nums">{s.exportRows}</td><td className="pr-4 text-right tabular-nums">{s.view}</td><td className="pr-4 text-right tabular-nums">{s.phone}</td><td className={`pr-4 text-right tabular-nums ${s.alert ? 'font-bold text-red-700' : ''}`}>{s.alert}</td></tr>)}</tbody>
          </table></div>
          <h3 className="mt-3 font-bold">記録（新しい順・最大 1000 件）</h3>
          <div className="max-h-96 overflow-auto"><table className="mt-1 w-full text-xs" aria-label="出力・表示の記録">
            <thead className="sticky top-0 bg-white"><tr className="text-left text-slate-500"><th className="pr-3">日時</th><th className="pr-3">アカウント</th><th className="pr-3">店舗</th><th className="pr-3">種類</th><th className="pr-3">画面・ファイル</th><th className="pr-3 text-right">行</th><th className="pr-3">条件など</th></tr></thead>
            <tbody>{data.rows.map((r, i) => (
              <tr key={i} className={`border-t align-top ${r.kind === 'alert' ? 'bg-red-50 font-bold text-red-800' : ''}`}>
                <td className="whitespace-nowrap pr-3 tabular-nums">{r.at.slice(5, 16).replace('-', '/')}</td><td className="whitespace-nowrap pr-3">{r.who}</td><td className="whitespace-nowrap pr-3">{r.store}</td>
                <td className="whitespace-nowrap pr-3">{r.kindText}</td><td className="pr-3">{r.target}</td><td className="pr-3 text-right tabular-nums">{r.rows || ''}</td><td className="break-all pr-3 text-slate-500">{r.detail}</td>
              </tr>
            ))}</tbody>
          </table></div>
          {data.rows.length === 0 && <p className="mt-2 text-xs text-slate-500">この期間の記録はありません</p>}
        </>
      )}
    </section>
  );
}
