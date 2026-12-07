// 電話番号は下 4 桁だけ出し、「表示」を押したときだけ全部出す（押したことはサーバーに記録される）
import { useState } from 'react';

export async function revealPhone(query: string): Promise<string | null> {
  const r = await fetch(`/api/admin/phone-reveal?${query}`, { headers: { Accept: 'application/json' } });
  const j = await r.json().catch(() => ({}));
  if (!r.ok) { alert(j.error ?? '表示できませんでした'); return null; }
  return j.phone as string;
}

export default function PhoneReveal({ masked, query, className = '' }: { masked: string; query: string; className?: string }) {
  const [full, setFull] = useState<string | null>(null);
  if (!masked) return null;
  if (full) return <a href={`tel:${full.replace(/[^\d+]/g, '')}`} className={`tabular-nums ${className}`}>{full}</a>;
  return (
    <span className={`whitespace-nowrap tabular-nums ${className}`}>
      {masked}
      <button type="button" onClick={async (e) => { e.stopPropagation(); const p = await revealPhone(query); if (p) setFull(p); }} className="ml-1 rounded border px-1 text-[11px] leading-4 text-slate-600 hover:bg-slate-50" title="電話番号を全部表示（表示したことは記録されます）" aria-label="電話番号を全部表示">表示</button>
    </span>
  );
}
