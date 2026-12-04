// 本部：WEB 予約の一時停止
// A：WEB 予約だけ止める（全店・店舗を選んで。再開の日時を過ぎたら自動で再開。店舗の予約表はいつもどおり使える）
// B：システム全体を止めるときの案内ページ（maintenance.html）と .htaccess を作って保存する（サーバーのファイルを入れ替える）
import { useEffect, useState } from 'react';
import { useFetch } from '@/lib/api';
import { makeZip } from '@/lib/zip';
import { headlineOf, maintenanceHtml, stopHtaccess, untilText, type StopStore } from '@/lib/webStop';

interface State { on: boolean; all: boolean; stores: string[]; reason: string; message: string; until: string | null }
interface Resp { state: State; defaultMessage: string; stores: StopStore[]; htaccess: string; now: string }

const toInput = (v: string | null) => (v ? v.replace(' ', 'T') : '');

function download(name: string, data: Uint8Array<ArrayBuffer> | string, type: string) {
  const url = URL.createObjectURL(new Blob([data], { type }));
  const a = document.createElement('a');
  a.href = url; a.download = name; a.click();
  setTimeout(() => URL.revokeObjectURL(url), 2000);
}

function guideText(until: string | null): string {
  return [
    'WEB予約システムを全体で止めるときの手順',
    '',
    '■ 止める',
    '1. サーバーパネルの「ファイルマネージャ」で、予約システムのフォルダ（yoyaku.hachimaru-80skip.com）を開く',
    '2. 今の .htaccess をダウンロードして保存しておく（念のため）',
    '3. 「1_止める」の maintenance.html をアップロードする',
    '4. 「1_止める」の .htaccess をアップロードして上書きする',
    '5. 予約ページ・店舗の管理画面を開いて、案内ページが出ることを確かめる',
    '   ※ 止めている間は、店舗の管理画面・予約表も使えません',
    '',
    '■ 再開する',
    until
      ? `・${until.slice(0, 16)}（日本時間）を過ぎると、自動で元どおりに動きます。そのあと、お手すきのときに下の「元に戻す」をしてください。`
      : '・下の「元に戻す」をすると再開します。',
    '・元に戻す：「2_元に戻す」の .htaccess をアップロードして上書きする（maintenance.html は残っていても問題ありません）',
    '',
    '※ ファイル名が「.htaccess」で始まるファイルは、パソコンでは見えないことがあります。見えないときは、パソコンの「隠しファイルを表示」を有効にしてください。',
  ].join('\n');
}

export default function WebStopEditor() {
  const { data, reload } = useFetch<Resp>('/api/admin/hq/web-stop');
  const [f, setF] = useState<State | null>(null);
  const [msg, setMsg] = useState('');
  useEffect(() => { if (data) setF({ ...data.state, until: data.state.until }); }, [data]);
  if (!data || !f) return <p className="text-sm text-slate-500">読み込み中…</p>;
  const set = (p: Partial<State>) => setF({ ...f, ...p });
  const areas = [...new Set(data.stores.map((s) => s.area))];
  const message = f.message.trim() || data.defaultMessage;

  async function save(on: boolean) {
    const r = await fetch('/api/admin/hq/web-stop', { method: 'PUT', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ on, all: f!.all, stores: f!.stores, reason: f!.reason, message: f!.message, until: f!.until }) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) { setMsg(j.error ?? '保存できませんでした'); return; }
    setMsg(on ? '保存しました。患者様のページに停止のお知らせが出ています。' : 'WEB予約を再開しました。');
    reload();
  }

  function saveZip() {
    const enc = new TextEncoder();
    const html = maintenanceHtml(data!.stores, { reason: f!.reason, message, until: f!.until });
    const zip = makeZip([
      { name: '1_止める/maintenance.html', data: enc.encode(html) },
      { name: '1_止める/.htaccess', data: enc.encode(stopHtaccess(data!.htaccess, f!.until)) },
      ...(data!.htaccess.trim() ? [{ name: '2_元に戻す/.htaccess', data: enc.encode(data!.htaccess) }] : []),
      { name: '手順.txt', data: enc.encode(guideText(f!.until)) },
    ]);
    download('WEB予約システム_全体停止.zip', zip, 'application/zip');
  }

  function preview() {
    const html = maintenanceHtml(data!.stores, { reason: f!.reason, message, until: f!.until });
    const url = URL.createObjectURL(new Blob([html], { type: 'text/html' }));
    window.open(url, '_blank', 'noopener');
  }

  const st = data.state;
  return (
    <section className="rounded border bg-white p-4 text-sm" aria-label="WEB予約の停止">
      <p className={`rounded px-3 py-2 font-bold ${st.on ? 'bg-red-100 text-red-800' : 'bg-emerald-50 text-emerald-800'}`} role="status" aria-label="WEB予約の状態">
        {st.on
          ? <>⛔ WEB予約を停止中（{st.all ? '全店' : `${st.stores.length} 店舗`}）{st.until && <>・{untilText(st.until)} に自動で再開</>}</>
          : <>✅ WEB予約を受け付けています</>}
      </p>
      {msg && <p className="mt-2 rounded bg-brand-light px-3 py-1">{msg}</p>}

      <h3 className="mt-4 font-bold">A. WEB予約だけ止める</h3>
      <p className="text-xs text-slate-600">患者様の予約ページ・URL／QR・店舗えらびページに、停止のお知らせと店舗の電話番号（タップで電話）・受付時間が出ます。「ご予約の確認」はそのまま見られます。店舗の管理画面・予約表はいつもどおり使えます。</p>
      <div className="mt-2 space-y-3">
        <fieldset>
          <legend className="text-xs font-bold">止める範囲</legend>
          <label className="mr-4"><input type="radio" checked={f.all} onChange={() => set({ all: true })} /> 全店</label>
          <label><input type="radio" checked={!f.all} onChange={() => set({ all: false })} /> 店舗を選ぶ</label>
          {!f.all && (
            <div className="mt-1 space-y-1 rounded border p-2" aria-label="止める店舗">
              {areas.map((a) => (
                <div key={a || 'none'}>
                  {a && <p className="text-xs font-bold text-slate-500">{a}</p>}
                  <div className="flex flex-wrap gap-x-4">
                    {data.stores.filter((s) => s.area === a).map((s) => (
                      <label key={s.code}><input type="checkbox" checked={f.stores.includes(s.code)} onChange={(e) => set({ stores: e.target.checked ? [...f.stores, s.code] : f.stores.filter((c) => c !== s.code) })} /> {s.name}</label>
                    ))}
                  </div>
                </div>
              ))}
            </div>
          )}
        </fieldset>
        <label className="block"><span className="text-xs font-bold">理由（「現在、〇〇のため」の〇〇）</span>
          <input value={f.reason} onChange={(e) => set({ reason: e.target.value })} maxLength={40} placeholder="例：システムメンテナンス" aria-label="停止の理由" className="mt-0.5 w-full rounded border px-2 py-1" /></label>
        <label className="block"><span className="text-xs font-bold">お知らせの文（空のときは下の文）</span>
          <textarea value={f.message} onChange={(e) => set({ message: e.target.value })} maxLength={300} rows={2} placeholder={data.defaultMessage} aria-label="お知らせの文" className="mt-0.5 w-full rounded border px-2 py-1" /></label>
        <label className="block"><span className="text-xs font-bold">再開の日時（この日時を過ぎたら自動で再開。空＝手で再開するまで）</span>
          <input type="datetime-local" value={toInput(f.until)} onChange={(e) => set({ until: e.target.value ? e.target.value.replace('T', ' ') : null })} aria-label="再開の日時" className="mt-0.5 block rounded border px-2 py-1" /></label>
        <div className="rounded bg-slate-50 px-3 py-2 text-xs" aria-label="患者様に出る文">
          <b className="text-red-700">{headlineOf(f.reason)}</b><br />{message}{f.until && <><br /><b className="text-teal-800">再開の予定：{untilText(f.until)}</b></>}
        </div>
        <div className="flex flex-wrap gap-2">
          <button type="button" onClick={() => save(true)} className="rounded bg-red-700 px-3 py-1 font-bold text-white">{st.on ? '内容を保存（止めたまま）' : 'WEB予約を止める'}</button>
          {st.on && <button type="button" onClick={() => save(false)} className="rounded bg-emerald-700 px-3 py-1 font-bold text-white">今すぐ再開する</button>}
        </div>
      </div>

      <h3 className="mt-6 font-bold">B. システム全体を止めるとき（サーバーのファイルを入れ替える）</h3>
      <p className="text-xs text-slate-600">
        セキュリティの心配などで予約システムそのものを止めるときに使います。上の理由・お知らせの文・再開の日時で、全店の電話番号と受付時間を載せた案内ページ（maintenance.html）と、
        サーバーに置く設定ファイル（.htaccess）を作ります。店舗の予約ページから来た方には、その店舗の電話番号を大きく出します。
        <b>止めている間は、店舗の管理画面・予約表も使えません。</b>再開の日時を決めると、その日時を過ぎたら自動で元どおりに動きます。
      </p>
      <div className="mt-2 flex flex-wrap gap-2">
        <button type="button" onClick={preview} className="rounded border px-3 py-1 font-bold">案内ページを見る</button>
        <button type="button" onClick={saveZip} className="rounded bg-slate-800 px-3 py-1 font-bold text-white">案内ページと設定ファイルを保存（zip）</button>
      </div>
      {!data.htaccess.trim() && <p className="mt-1 text-xs text-amber-700">今の .htaccess を読めなかったため、「元に戻す」用のファイルは入りません。止める前に、サーバーの .htaccess を必ず保存してください。</p>}
    </section>
  );
}
