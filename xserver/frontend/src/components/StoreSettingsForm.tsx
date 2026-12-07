import { useState } from 'react';
import HoursEditor from './HoursEditor';
import WebConcurrentEditor, { type CapAll, type CapRaw } from './WebConcurrentEditor';
import Fold from './Fold';

interface StoreForm { code: string; name: string; phone: string; beds: number; defaultActiveBeds: number; maxTherapists: number; maxReception: number; publishDaysAhead: number; maxNewConcurrent: number | null; maxRevisitConcurrent?: number | null; maxActiveBookings?: number | null; newAdjust?: number; revisitAdjust?: number; totalAdjust?: number; bedAdjust?: number; bookDaysAhead?: number | null; notifyPhone: string; hoursOverride: string }
interface Props { store: StoreForm; globalHours: string; slotMinutes: number; canChangePassword: boolean; smsEnabled: boolean; onRefresh: () => void; capToday?: CapRaw; capAll?: CapAll }

function UrlRow({ label, path }: { label: string; path: string }) {
  const url = typeof window !== 'undefined' ? `${window.location.origin}${path}` : path;
  return (
    <div className="mb-1 flex flex-wrap items-center gap-2">
      <span className="w-44 text-slate-600">{label}</span>
      <code className="rounded bg-slate-100 px-2 py-0.5 text-xs">{url}</code>
      <button type="button" onClick={() => navigator.clipboard.writeText(url)} className="rounded border px-2 py-0.5 text-xs">コピー</button>
    </div>
  );
}

export default function StoreSettingsForm({ capToday, capAll, store, globalHours, slotMinutes, canChangePassword, smsEnabled, onRefresh }: Props) {
  const [f, setF] = useState(store);
  const [hoursErr, setHoursErr] = useState('');
  const [hoursKey, setHoursKey] = useState(0);
  const [pw, setPw] = useState({ current: '', next: '' });
  const [msg, setMsg] = useState('');

  async function save(e: React.FormEvent) {
    e.preventDefault();
    setMsg('');
    if (hoursErr) { setMsg(`営業時間：${hoursErr}`); return; }
    let hoursOverride: unknown = null;
    if (f.hoursOverride.trim()) {
      try { hoursOverride = JSON.parse(f.hoursOverride); } catch { setMsg('営業時間の個別設定が JSON として正しくありません'); return; }
    }
    const r = await fetch('/api/admin/store', { method: 'PUT', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ ...f, hoursOverride }) });
    const j = await r.json();
    setMsg(r.ok ? '保存しました' : j.error ?? '保存に失敗しました');
    if (r.ok) onRefresh();
  }
  async function changePw(e: React.FormEvent) {
    e.preventDefault();
    const r = await fetch('/api/admin/store', { method: 'PATCH', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(pw) });
    const j = await r.json();
    setMsg(r.ok ? 'パスワードを変更しました' : j.error ?? '変更に失敗しました');
    if (r.ok) setPw({ current: '', next: '' });
  }

  const num = (k: keyof StoreForm) => (e: React.ChangeEvent<HTMLInputElement>) => setF({ ...f, [k]: Number(e.target.value) });
  const str = (k: keyof StoreForm) => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => setF({ ...f, [k]: e.target.value });

  return (
    <div className="space-y-6">
      {msg && <p className="rounded bg-brand-light px-3 py-2 text-sm">{msg}</p>}
      <Fold id="settings.url" title="この店舗のURL">
      <div className="rounded border bg-white p-4 text-sm">
        <h2 className="mb-2 font-bold">この店舗のURL</h2>
        <UrlRow label="管理画面（スタッフ用）" path={`/admin/login/${store.code}`} />
        <UrlRow label="患者様用（WEB予約）" path={`/s/${store.code}`} />
      </div>
      </Fold>
      <Fold id="settings.store" title="店舗の設定">
      <form onSubmit={save} className="space-y-3 rounded border bg-white p-4">
        <h2 className="font-bold">店舗の設定（WEB 予約・枠数・営業時間）</h2>
        <label className="block text-sm">店舗名<input value={f.name} onChange={str('name')} required className="mt-1 w-full rounded border px-2 py-1" /></label>
        <label className="block text-sm">電話番号（顧客サイトの電話マークに表示）<input value={f.phone} onChange={str('phone')} required className="mt-1 w-full rounded border px-2 py-1" /></label>
        <table className="w-full text-sm">
          <tbody>
            {([
              ['beds', 'ベッド数', '予約表の列数', 1, 20],
              ['defaultActiveBeds', 'WEB解放ベッド数（施術者の登録なし）', '施術者をスタッフに登録していない店舗で、顧客へ見せる枠数（WEB で予約を受けるベッドの数）。施術者を登録している店舗は、下の「WEB解放ベッドの足し引き」を使います', 0, 20],
              ['publishDaysAhead', '公開する日数', '今日から何日先まで顧客が予約できるか', 0, 365],
              ['maxTherapists', '施術者の最大人数', 'スタッフ登録・シフト表の上限', 1, 20],
              ['maxReception', '受付の最大人数', 'スタッフ登録・シフト表の上限', 0, 20],
            ] as const).map(([k, label, help, min, max]) => (
              <tr key={k} className="border-t">
                <td className="w-40 whitespace-nowrap py-1.5 pr-3 font-medium">{label}</td>
                <td className="w-24 py-1.5 pr-3"><input type="number" min={min} max={max} value={f[k]} onChange={num(k)} className="w-20 rounded border px-2 py-1 text-right" /></td>
                <td className="py-1.5 text-xs text-slate-500">{help}</td>
              </tr>
            ))}
            <tr className="border-t">
              <td className="w-40 whitespace-nowrap py-1.5 pr-3 font-medium">WEB解放ベッドの足し引き</td>
              <td className="w-24 whitespace-nowrap py-1.5 pr-3"><input type="number" min={-20} max={20} value={f.bedAdjust ?? 0} aria-label="WEB解放ベッドの足し引き"
                onChange={(e) => setF({ ...f, bedAdjust: e.target.value === '' ? 0 : Number(e.target.value) })} className="w-16 rounded border px-2 py-1 text-right" /><span className="ml-1 text-xs">台</span></td>
              <td className="py-1.5 text-xs text-slate-500">顧客へ見せる枠数（WEB解放ベッド数）は、その時間のシフトで〇の施術者の人数が基準です。ここで足し引きできます（例：施術者 3 人が〇で「+1」→ 4 ベッド。「-1」→ 2 ベッド）。〇が 0 人の時間は 0、ベッド数より多くはなりません</td>
            </tr>
            {([
              ['maxActiveBookings', '1 人が持てる WEB 予約', '件まで', '同じ患者様（電話番号と氏名が同じ）が WEB で持てる、まだ来ていない予約の件数（この店舗だけ）。空欄＝制限なし', 1, 50],
              ['bookDaysAhead', 'WEB で予約できる日数', '日先まで', '現在通院中の方が今日から何日先まで WEB で予約できるか。それより先は、予約ページで見られますが電話マーク（お電話で受付）になります。はじめての方（初診・新自）と 1ヶ月以上ぶりの方は、公開する日数まで WEB で予約できます。空欄＝公開する日数まで', 0, 365],
            ] as const).map(([k, label, unit, help, min, max]) => (
              <tr key={k} className="border-t">
                <td className="w-40 whitespace-nowrap py-1.5 pr-3 font-medium">{label}</td>
                <td className="w-24 whitespace-nowrap py-1.5 pr-3"><input type="number" min={min} max={max} value={f[k] ?? ''} placeholder="制限なし" aria-label={label}
                  onChange={(e) => setF({ ...f, [k]: e.target.value === '' ? null : Number(e.target.value) })} className="w-16 rounded border px-2 py-1 text-right" /><span className="ml-1 text-xs">{unit}</span></td>
                <td className="py-1.5 text-xs text-slate-500">{help}</td>
              </tr>
            ))}
          </tbody>
        </table>
        <p className="text-xs text-slate-500">WEB で同じ時間に受ける新規・再来は、その時間のシフトに入っているスタッフで決まります（1 人が 1 人の患者様を受ける）：新規は「初回を担当する」人数まで、再来は「再来を担当する」人数まで、新規と再来を合わせて「初回か再来を担当する」人数まで（スタッフ・シフトのチェック）。下の「WEB で同時に受ける人数」で、その人数より多く・少なくできます。顧客に見える空き枠数は、その日のシフトで〇の施術者の人数（＋「WEB解放ベッドの足し引き」）です。予約表にはベッド数ぶんの列があり、管理側は施術者数に関係なく入力できます。</p>
        {capToday && capAll && <WebConcurrentEditor value={{ newAdjust: f.newAdjust ?? 0, revisitAdjust: f.revisitAdjust ?? 0, totalAdjust: f.totalAdjust ?? 0 }} onChange={(v) => setF({ ...f, ...v })} capToday={capToday} capAll={capAll} />}
        {smsEnabled && <label className="block text-sm">WEB予約が入ったとき店舗へSMS通知する番号（任意）<input value={f.notifyPhone} onChange={str('notifyPhone')} className="mt-1 w-full rounded border px-2 py-1" placeholder="09012345678" /></label>}
        <div className="rounded border p-3">
          <h3 className="mb-2 font-bold">この店舗の営業時間</h3>
          <HoursEditor key={hoursKey} value={f.hoursOverride} globalHours={globalHours} slotMinutes={slotMinutes} onChange={(json, error) => { setF((x) => ({ ...x, hoursOverride: json })); setHoursErr(error ?? ''); }} />
          <details className="mt-3 text-xs text-slate-500">
            <summary>詳しい設定（JSON・上級者向け）</summary>
            <textarea value={f.hoursOverride} onChange={(e) => { setF({ ...f, hoursOverride: e.target.value }); setHoursErr(''); }} onBlur={() => setHoursKey((k) => k + 1)} rows={8} className="mt-1 w-full rounded border px-2 py-1 font-mono text-xs" placeholder={globalHours} />
            <div className="mt-1">全店共通の営業時間（参考）</div>
            <pre className="mt-1 whitespace-pre-wrap rounded bg-slate-50 p-2">{globalHours}</pre>
          </details>
        </div>
        <button type="submit" className="rounded bg-brand px-4 py-2 font-bold text-white">保存</button>
      </form>
      </Fold>
      {canChangePassword && (
        <Fold id="settings.password" title="パスワード変更">
        <form onSubmit={changePw} className="space-y-3 rounded border bg-white p-4">
          <h2 className="font-bold">パスワード変更（ログイン中のアカウント）</h2>
          <label className="block text-sm">現在のパスワード<input type="password" value={pw.current} onChange={(e) => setPw({ ...pw, current: e.target.value })} required className="mt-1 w-full rounded border px-2 py-1" /></label>
          <label className="block text-sm">新しいパスワード（12文字以上・英字と数字など2種類以上）<input type="password" minLength={12} value={pw.next} onChange={(e) => setPw({ ...pw, next: e.target.value })} required className="mt-1 w-full rounded border px-2 py-1" /></label>
          <button type="submit" className="rounded border px-4 py-2">変更</button>
        </form>
        </Fold>
      )}
    </div>
  );
}
