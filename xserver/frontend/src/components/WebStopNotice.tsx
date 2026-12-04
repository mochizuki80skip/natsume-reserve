// WEB 予約を止めているときに患者様に出すページ：停止のお知らせと、店舗の電話番号（タップで電話）・受付時間
import { telHref, untilText, type StoreHours, type WebStopInfo } from '@/lib/webStop';
import PublicFooter from './PublicFooter';

export interface NoticeStore { code: string; name: string; phone: string; area?: string; hours?: StoreHours | null }

function Hours({ h }: { h: StoreHours }) {
  return (
    <dl className="mt-1 grid grid-cols-[auto_1fr] gap-x-3 text-xs text-slate-600 tabular-nums" aria-label="受付時間">
      {h.rows.map((r) => <div key={r.days} className="contents"><dt className="font-bold">{r.days}</dt><dd>{r.text}</dd></div>)}
      {h.closed && <><dt className="font-bold">休診日</dt><dd>{h.closed}</dd></>}
    </dl>
  );
}

function StoreCard({ s, big }: { s: NoticeStore; big?: boolean }) {
  return (
    <article className={`rounded-xl border p-3 ${big ? 'border-2 border-teal-700 bg-teal-50/40' : 'bg-white'}`} aria-label={`店舗 ${s.name}`}>
      <h3 className="text-base font-bold">{s.name}</h3>
      {s.hours && <Hours h={s.hours} />}
      <a href={telHref(s.phone)} className={`mt-2 block rounded-lg bg-teal-700 text-center font-bold text-white no-underline ${big ? 'px-3 py-3 text-lg' : 'px-3 py-2 text-base'}`} aria-label={`${s.name}に電話をかける（${s.phone}）`}>
        📞 {s.phone}
        {big && <span className="block text-[11px] font-normal opacity-90">タップで電話をかける</span>}
      </a>
    </article>
  );
}

export default function WebStopNotice({ info, store, stores }: { info: WebStopInfo; store?: NoticeStore; stores?: NoticeStore[] }) {
  const areas = stores ? [...new Set(stores.map((s) => s.area ?? ''))] : [];
  return (
    <main className="pub mx-auto min-h-screen max-w-md bg-white px-4 pb-10 pt-6" aria-label="WEB予約の停止のお知らせ">
      <div className="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-full bg-amber-100 text-3xl font-black text-amber-700" aria-hidden>!</div>
      <h1 className="text-center text-xl font-bold leading-relaxed">現在、WEB予約を<br />停止しております</h1>
      <p className="mt-3 rounded-xl bg-slate-50 px-4 py-3 text-[15px] leading-relaxed">
        <b className="text-red-700">{info.headline}</b><br />{info.message}
      </p>
      {info.until && <p className="mt-2 text-center text-sm font-bold text-teal-800">再開の予定：{untilText(info.until)}</p>}
      {store && (
        <div className="mt-4">
          <StoreCard s={store} big />
          <p className="mt-3 text-center text-sm"><a href="/stores" className="text-blue-700 underline">ほかの店舗の電話番号を見る</a></p>
        </div>
      )}
      {stores && (
        <div className="mt-2">
          {areas.map((a) => (
            <section key={a || 'none'} aria-label={a || '店舗'}>
              {a && <h2 className="mb-1.5 mt-4 text-xs font-bold text-slate-500">{a}</h2>}
              <div className="space-y-2">{stores.filter((s) => (s.area ?? '') === a).map((s) => <StoreCard key={s.code} s={s} />)}</div>
            </section>
          ))}
        </div>
      )}
      <p className="mt-5 text-center text-xs leading-relaxed text-slate-500">
        すでにご予約済みの方は、ご予約の日時にお越しください。<br />変更・キャンセルもお電話でお願いいたします。<br />
        <a href="/my" className="text-blue-700 underline">ご予約の確認はこちら</a>
      </p>
      <PublicFooter />
    </main>
  );
}
