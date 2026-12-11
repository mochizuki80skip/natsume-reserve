// 患者様の「ご予約の確認ページ」 /r/<合言葉>。予約完了画面・SMS のリンクから開く。変更・キャンセルは電話のみ
import { Link, useParams } from 'react-router-dom';
import PublicFooter from '@/components/PublicFooter';
import { useFetch } from '@/lib/api';
import { formatDateJa, minToHm } from '@/lib/time';
import type { Kind } from '@/components/WeekGrid';
import CampaignBox, { type PublicCampaign } from '@/components/CampaignBox';

// 1 行に収まる短い書き方（スマホの幅で折り返さないように）
const KIND_SHORT: Record<Kind, string> = { NEW: 'はじめて（ケガ・痛み・不調）', ACCIDENT: 'はじめて（交通事故）', RETURN: '現在通院中', REVISIT: '1ヶ月以上ぶりのご来院' };

interface View {
  state: 'BOOKED' | 'PAST' | 'CANCELLED' | 'ENDED'; // PAST は前の版（ご来院日の翌日まで見られたころ）の答え
  store: { code: string; name: string; phone: string };
  date?: string; time?: number; kind?: Kind; name?: string; resNo?: string; daysLeft?: number;
  campaign?: PublicCampaign | null;
}

export default function ReservationView() {
  const { token = '' } = useParams();
  const valid = /^[0-9a-f]{32}$/.test(token);
  const { data, error, loading } = useFetch<View>(valid ? `/api/public-reservation/${token}` : null);
  if (valid && loading) return <main className="mx-auto max-w-lg px-3 pt-8 text-sm text-slate-500">読み込み中…</main>;
  if (!valid || error || !data) {
    return (
      <main className="mx-auto max-w-lg px-3 pt-16 text-center">
        <h1 className="text-lg font-bold">ご予約が見つかりません</h1>
        <p className="mt-2 text-sm text-slate-600">{error?.status === 429 ? error.message : 'URL をご確認ください。ご不明な点は店舗へお電話ください。'}</p>
      </main>
    );
  }
  const { store } = data;
  const tel = `tel:${store.phone.replace(/[^\d+]/g, '')}`;
  const badge = data.state === 'BOOKED' ? (data.daysLeft === 0 ? '本日' : `あと ${data.daysLeft} 日`) : null;
  const head = { BOOKED: 'ご予約中', PAST: 'ご来院日を過ぎました', CANCELLED: 'キャンセル済み', ENDED: 'このご予約は終了しました' }[data.state];

  return (
    <main className="mx-auto max-w-lg px-3 pb-8 pt-4">
      <h1 className="text-lg font-bold">ご予約の確認</h1>
      <p className="mt-1 text-xs text-slate-600">※ このページの URL は他の人に教えないでください</p>
      <p className="mt-2 rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-xs leading-relaxed text-sky-900" role="note" aria-label="セキュリティ強化のお知らせ">
        🔒 <b>セキュリティ強化のお知らせ</b>：個人情報を守るため、お名前の一部を伏せて表示しています。また、このページはご来院日の当日まで表示されます。
      </p>
      <section className="mt-3 overflow-hidden rounded-lg border bg-white">
        <div className={`flex items-center justify-between px-4 py-2.5 text-white ${data.state === 'BOOKED' ? 'bg-brand' : 'bg-slate-500'}`}>
          <b className="text-sm">{head}</b>
          {badge && <span className="rounded-full bg-white px-2.5 py-0.5 text-xs font-bold text-brand-dark">{badge}</span>}
        </div>
        {data.state === 'ENDED' ? (
          <p className="px-4 py-4 text-sm text-slate-600">ご来院日を過ぎたため、内容は表示されません（セキュリティのため、ご来院日の当日まで表示しています）。</p>
        ) : (
          <dl className="divide-y px-4 text-sm [&_dd]:whitespace-nowrap">
            <div className="flex gap-3 py-2.5"><dt className="w-14 shrink-0 text-slate-500">日時</dt><dd className={`text-[15px] font-bold ${data.state === 'CANCELLED' ? 'line-through' : ''}`}>{formatDateJa(data.date!)} {minToHm(data.time!)}〜</dd></div>
            <div className="flex gap-3 py-2.5"><dt className="w-14 shrink-0 text-slate-500">店舗</dt><dd>{store.name}</dd></div>
            <div className="flex gap-3 py-2.5"><dt className="w-14 shrink-0 text-slate-500">ご来院</dt><dd>{KIND_SHORT[data.kind!] ?? ''}</dd></div>
            <div className="flex gap-3 py-2.5"><dt className="w-14 shrink-0 text-slate-500">お名前</dt><dd>{data.name} 様<span className="ml-1 text-[11px] text-slate-500">（一部を伏せて表示）</span></dd></div>
            {data.resNo && <div className="flex gap-3 py-2.5"><dt className="w-14 shrink-0 text-slate-500">予約番号</dt><dd><b className="tabular-nums">{data.resNo}</b><span className="ml-1 text-[11px] text-slate-500">（受付でお伝えください）</span></dd></div>}
          </dl>
        )}
      </section>
      {data.state === 'BOOKED' && data.campaign && <div className="mt-3"><CampaignBox c={data.campaign} compact /></div>}
      {data.state === 'BOOKED' && (
        <ul className="mt-3 space-y-1 rounded-lg border border-brand bg-brand-light px-4 py-3 text-sm leading-relaxed text-brand-dark">
          <li><b>お支払いは現金のみ</b>となります。</li>
          <li><b>マイナンバーカード（保険証）</b>と、お持ちの方は<b>各種受給者証</b>をお持ちください。</li>
          <li>お時間に余裕をもってご来院ください。</li>
        </ul>
      )}
      <a href={tel} className="mt-3 block rounded-xl border-2 border-brand bg-brand-light px-4 py-3 text-center no-underline shadow-sm">
        <span className="block text-xs font-semibold text-brand-dark">変更・キャンセルはお電話で</span>
        <span className="mt-0.5 block text-[26px] font-bold tabular-nums tracking-wide text-brand-dark">📞 {store.phone}</span>
        <span className="block text-[11px] text-slate-600">{store.name}</span>
      </a>
      <Link to={`/s/${encodeURIComponent(store.code)}`} className="mt-3 block rounded-lg bg-brand px-4 py-3 text-center text-base font-bold text-white no-underline">次回のご予約をとる</Link>
      <Link to={`/my?store=${encodeURIComponent(store.code)}`} className="mt-2 block text-center text-sm text-brand underline">この端末のご予約をすべて見る</Link>
      <p className="mt-2 text-xs text-slate-500">このページはご来院日の当日まで見られます。</p>
      <PublicFooter />
    </main>
  );
}
