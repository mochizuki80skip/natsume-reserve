// 管理画面の共通枠（ヘッダー・店舗切替・メニュー）。未ログインならログイン画面へ
import { useEffect, useRef, useState, type ReactNode } from 'react';
import IdleLogout from '@/components/IdleLogout';
import ExportGuardDialog from '@/components/ExportGuardDialog';
import { ForcedPasswordChange, PasswordChangeBanner } from '@/components/PasswordChange';
import { Link, Navigate, Outlet, useLocation, useOutletContext } from 'react-router-dom';
import ClosureNotices from '@/components/ClosureNotices';
import { goLogin, useFetch } from '@/lib/api';
import type { Me } from '@/lib/types';
import WebNotifier from '@/components/WebNotifier';
import { UpdateBanner, WhatsNew } from '@/components/UpdateNotice';
import JibaiAlertDialog, { jibaiAlertText } from '@/components/JibaiAlert';
import { APP_VERSION } from '@/version';

export interface AdminContext { me: Me; refreshMe: () => void }

export function useAdmin(): AdminContext {
  return useOutletContext<AdminContext>();
}

/** ヘッダーの「▾」で開くメニュー（項目を押すか、外を押すと閉じる） */
function DropMenu({ label, plain, children }: { label: ReactNode; plain?: boolean; children: ReactNode }) {
  const ref = useRef<HTMLDetailsElement>(null);
  useEffect(() => {
    const close = (e: MouseEvent) => { if (ref.current && !ref.current.contains(e.target as Node)) ref.current.open = false; };
    document.addEventListener('mousedown', close);
    return () => document.removeEventListener('mousedown', close);
  }, []);
  return (
    <details ref={ref} className="relative">
      <summary className={`cursor-pointer list-none rounded border px-2 py-0.5 ${plain ? 'text-slate-600 hover:bg-slate-50' : 'border-brand font-bold text-brand-dark hover:bg-brand-light'}`}>{label} ▾</summary>
      <div onClick={() => { if (ref.current) ref.current.open = false; }} className="absolute right-0 z-50 mt-1 flex min-w-[12rem] flex-col rounded border bg-white py-1 shadow-lg [&>a]:px-3 [&>a]:py-1.5 [&>a:hover]:bg-brand-light">
        {children}
      </div>
    </details>
  );
}

/** 店舗の画面（本部は、開いている間だけ下の段にその店舗のメニューを出す） */
const STORE_PAGE = /^\/admin\/(day|shifts|reservations|karte(?!\/import)|churn|staff-counts|jibai|madoguchi|report|settings|story|cell|move)/;

type StoreItem = Me['stores'][number];
/** 本部専用 → エリアごと（本部の店舗一覧の並び順） */
function storeGroups(stores: StoreItem[]): [string, StoreItem[]][] {
  const g = (s: StoreItem) => (s.jibaiOnly ? '自賠請求のみ' : s.hqOnly ? '本部専用' : s.area || 'エリア未設定');
  return [...new Map(stores.map((s) => [g(s), 0])).keys()].map((k) => [k, stores.filter((s) => g(s) === k)]);
}

/** 店舗の予約表へ 1 回で飛ぶ一覧（エリアごと・今日の予約数つき）。押すとその店舗に切り替えて今日の予約表を開く */
function StoreJump({ me, label, mineOnly }: { me: Me; label: string; mineOnly?: boolean }) {
  const [open, setOpen] = useState(false);
  const { data } = useFetch<{ rows: { code: string; rAm: number; rPm: number; closed: boolean }[] }>(open ? `/api/admin/hq/overview?date=${me.today}` : null);
  const count = new Map((data?.rows ?? []).map((r) => [r.code, r]));
  const list = me.stores.filter((s) => s.active && !s.jibaiOnly && (!mineOnly || s.mine));
  const go = (code: string) => {
    const f = document.createElement('form'); f.method = 'post'; f.action = '/api/admin/switch';
    for (const [k, v] of [['store', code], ['back', `/admin/day/${me.today}`]]) { const i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = v; f.appendChild(i); }
    document.body.appendChild(f); f.submit();
  };
  return (
    <details className="relative" onToggle={(e) => setOpen((e.currentTarget as HTMLDetailsElement).open)}>
      <summary className="cursor-pointer list-none rounded border border-brand bg-brand px-2 py-0.5 font-bold text-white">{label} ▾</summary>
      <div className="absolute right-0 z-50 mt-1 w-[min(44rem,92vw)] rounded border bg-white p-2 text-[13px] shadow-lg" aria-label={`${label}の一覧`}>
        <p className="mb-1 text-[11px] text-slate-500">店舗を押すと、その店舗の今日の予約表が開きます（数字は今日の予約数）</p>
        {storeGroups(list).map(([g, ss]) => (
          <div key={g} className="mb-1.5">
            <b className="block text-[11px] text-slate-500">{g}</b>
            <div className="flex flex-wrap gap-1">
              {ss.map((s) => { const r = count.get(s.code); const n = r ? r.rAm + r.rPm : null; return (
                <button key={s.code} type="button" onClick={() => go(s.code)} className="inline-flex items-center gap-1.5 rounded border bg-slate-50 px-2 py-1 hover:bg-brand-light">
                  {s.name}<span className="text-[11px] text-slate-500">今日</span><b className="tabular-nums text-brand-dark">{r?.closed ? '休' : n ?? '…'}</b>
                </button>
              ); })}
            </div>
          </div>
        ))}
      </div>
    </details>
  );
}

export default function AdminLayout() {
  const location = useLocation();
  // 表の幅が広い画面（新患継続率・本部の集計）は横幅いっぱいに使う
  const wide = /^\/admin\/(karte|hq\/karte|madoguchi|acct|staffing|churn)/.test(location.pathname);
  const { data: me, error, loading, reload } = useFetch<Me>('/api/admin/me');
  // スマホ：上のメニューは ☰ で開く（画面を移ったら閉じる）
  const [navOpen, setNavOpen] = useState(false);
  useEffect(() => setNavOpen(false), [location.pathname, location.search]);
  // 上のメニューの高さを --admin-head-h に入れる（予約表の日付の帯などを、その下に固定するため）
  const headObs = useRef<ResizeObserver | null>(null);
  const headRef = (el: HTMLElement | null) => {
    headObs.current?.disconnect();
    if (!el) { document.documentElement.style.setProperty('--admin-head-h', '0px'); return; }
    const apply = () => document.documentElement.style.setProperty('--admin-head-h', `${el.offsetHeight}px`);
    apply();
    headObs.current = new ResizeObserver(apply);
    headObs.current.observe(el);
  };
  useEffect(() => {
    if (error && error.status === 401) goLogin();
  }, [error]);
  // 通知などのリンク（?store=店舗コード）：本部・MG は、その店舗に切り替えてから開く
  const wantStore = new URLSearchParams(location.search).get('store');
  const switching = !!(me && wantStore && (me.session.role === 'hq' || me.session.role === 'mg') && me.store?.code !== wantStore && me.stores.some((s) => s.code === wantStore));
  useEffect(() => {
    if (!switching || !wantStore) return;
    const q = new URLSearchParams(location.search); q.delete('store');
    const back = location.pathname + (q.toString() ? `?${q}` : '');
    const f = document.createElement('form'); f.method = 'post'; f.action = '/api/admin/switch';
    for (const [k, v] of [['store', wantStore], ['back', back]]) { const i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = v; f.appendChild(i); }
    document.body.appendChild(f); f.submit();
  }, [switching]); // eslint-disable-line react-hooks/exhaustive-deps
  if (switching) return <div className="p-4 text-sm text-slate-500">店舗を切り替えています…</div>;
  if (loading && !me) return <div className="p-4 text-sm text-slate-500">読み込み中…</div>;
  if (!me) return <div className="p-4 text-sm text-red-700">{error?.status === 401 ? 'ログインしてください' : error?.message ?? '読み込みに失敗しました'}</div>;
  const store = me.store;
  const today = me.today;
  // 自賠請求の提出のアラート：店舗はメニューの「自賠請求」に「!」、本部・管轄MG は「自賠集計」に未提出の店舗の数
  const ja = me.jibaiAlert;
  const jibaiBadge = me.session.role === 'store' && ja && !('stores' in ja)
    ? <span className={`ml-0.5 inline-flex h-[17px] min-w-[17px] items-center justify-center rounded-full px-1 align-[1px] text-[10.5px] font-bold text-white ${ja.overdue ? 'bg-red-600' : 'bg-amber-500'}`} title={`自賠請求がまだ提出されていません（${jibaiAlertText(ja)}）`} aria-label="自賠請求の未提出">!</span> : null;
  const hqN = ja && 'stores' in ja ? ja.stores.length : 0;
  const hqJibaiBadge = hqN > 0 ? <span className="ml-0.5 inline-flex h-[17px] min-w-[17px] items-center justify-center rounded-full bg-red-600 px-1 align-[1px] text-[10.5px] font-bold text-white" title={`自賠請求の未提出 ${hqN} 店舗`} aria-label={`自賠請求の未提出 ${hqN} 店舗`}>{hqN}</span> : null;
  // 自賠請求だけに使う店舗では、予約表などの画面は開かず自賠請求へ（本部のページはそのまま）
  if (store?.jibaiOnly && me.session.role !== 'acct' && !/^\/admin\/(jibai|hq|updates|guide)/.test(location.pathname)) return <Navigate to="/admin/jibai" replace />;
  // 経理アカウント：窓口集計・自賠集計だけ（予約表などの店舗の画面は開かない）
  const acct = me.session.role === 'acct';
  const hq = me.session.role === 'hq';
  if (acct && !/^\/admin\/(acct|madoguchi|hq\/jibai|updates|guide)/.test(location.pathname)) return <Navigate to="/admin/acct" replace />;
  const loginPath = me.session.role === 'store' ? `/admin/login/${encodeURIComponent(me.session.code)}` : '/admin/login';
  // 本部・管轄MG・経理：決まりに合わない・本部が決めたパスワードは、変えるまでほかの画面を使えない
  if (me.passwordChange && me.session.role !== 'store') return <><IdleLogout minutes={me.idleMinutes ?? 30} loginPath={loginPath} /><ForcedPasswordChange onDone={reload} /></>;
  return (
    <div className="min-h-screen">
      <IdleLogout minutes={me.idleMinutes ?? 30} loginPath={loginPath} />
      <ExportGuardDialog role={me.session.role} />
      {me.passwordChange && <PasswordChangeBanner onDone={reload} />}
      {hq && (me.accessAlerts ?? 0) > 0 && (
        <p className="no-print border-b border-red-300 bg-red-50 px-3 py-1.5 text-sm font-bold text-red-800" role="alert">
          ⚠ 個人情報の大量の出力・表示を止めた警告が、直近 7 日に {me.accessAlerts} 件あります。<a href="/admin/hq#accessLog" className="underline">本部の設定の「個人情報の出力・表示の記録」</a>で確かめてください。
        </p>
      )}
      {hq && me.backupStale && (
        <p className="no-print border-b border-red-300 bg-red-50 px-3 py-1.5 text-sm font-bold text-red-800" role="alert">
          ⚠ 2 日以上、バックアップが送れていません。<a href="/admin/hq#backup" className="underline">本部の設定の「バックアップ」</a>で確かめてください。
        </p>
      )}
      {hq && !!me.smsLimitStores?.length && (
        <p className="no-print border-b border-amber-300 bg-amber-50 px-3 py-1.5 text-sm font-bold text-amber-900" role="alert" aria-label="SMSの上限">
          ⚠ 今日、WEB予約の確認SMSが 1 日の上限（1 店舗 50 通）に達したため、送らなかった予約があります：{me.smsLimitStores.join('・')}。いたずらの予約でないか、予約表で確かめてください（予約そのものは取れています）。
        </p>
      )}
      <UpdateBanner role={me.session.role} />
      <WhatsNew role={me.session.role} />
      <JibaiAlertDialog alert={me.jibaiAlert} role={me.session.role} today={me.today} />
      {/* 上のメニュー（予約表・新患継続率など）は画面の上に固定。高さを --admin-head-h にして、予約表の日付の帯などをその下に固定する */}
      <header ref={headRef} className="no-print sticky top-0 z-40 border-b bg-white" aria-label="管理画面のメニュー">
        <div className="flex flex-wrap items-center gap-x-3 gap-y-1 whitespace-nowrap px-3 py-1.5">
          <Link to={hq ? '/admin/hq/overview' : `/admin/day/${today}`} className="font-bold text-brand-dark">{hq || acct ? 'なつめ接骨院グループ' : store ? store.name : '店舗未選択'}</Link>
          {acct && <span className="rounded bg-brand-light px-2 text-xs text-brand-dark">経理</span>}
          <button type="button" onClick={() => setNavOpen(!navOpen)} aria-expanded={navOpen} aria-label="メニュー" className="relative ml-auto rounded border px-2.5 py-0.5 text-lg leading-6 sm:hidden">{navOpen ? '✕' : '☰'}{!navOpen && ((me.accidentMissing ?? 0) > 0 || (me.karteMissing ?? 0) > 0 || (me.churnMissing ?? 0) > 0 || (me.accidentTwoMonths ?? 0) > 0) && <i className="absolute -right-1 -top-1 h-2.5 w-2.5 rounded-full bg-red-500" aria-hidden />}</button>
          {me.session.role === 'mg' && (
            <form action="/api/admin/switch" method="post" className={`flex items-center gap-1 text-sm ${navOpen ? 'max-sm:w-full' : 'max-sm:hidden'}`}>
              <input type="hidden" name="back" value={location.pathname + location.search} />
              <select name="store" defaultValue={store?.code ?? ''} className="rounded border px-2 py-1">
                {/* 本部専用 → エリアごと（本部の店舗一覧の並び順） */}
                {[...new Map(me.stores.map((s) => [s.jibaiOnly ? '自賠請求のみ' : s.hqOnly ? '本部専用' : s.area || 'エリア未設定', 0])).keys()].map((g) => (
                  <optgroup key={g} label={g}>
                    {me.stores.filter((s) => (s.jibaiOnly ? '自賠請求のみ' : s.hqOnly ? '本部専用' : s.area || 'エリア未設定') === g).map((s) => <option key={s.code} value={s.code}>{s.name}{s.active ? '' : '（停止）'}{s.mine === false ? '（見るだけ）' : ''}</option>)}
                  </optgroup>
                ))}
              </select>
              <button type="submit" className="rounded border px-2 py-1">切替</button>
            </form>
          )}
          <nav className={`ml-auto flex flex-wrap items-center gap-x-3 gap-y-1 text-[13px] ${navOpen ? 'max-sm:ml-0 max-sm:w-full max-sm:gap-x-4 max-sm:gap-y-2 max-sm:py-1 max-sm:text-sm' : 'max-sm:hidden'}`}>
            {acct ? (<>
              <Link to="/admin/acct" className="hover:underline">窓口集計（全店）</Link>
              <Link to="/admin/hq/jibai" className="hover:underline">自賠集計{hqJibaiBadge}</Link>
            </>) : store?.jibaiOnly ? (
              // 自賠請求だけに使う店舗：メニューは自賠請求だけ
              <Link to="/admin/jibai" className="hover:underline">自賠請求{jibaiBadge}</Link>
            ) : hq ? (<>
              {/* 本部：本部で使う画面を上に。店舗の画面は「🏥 店舗の予約表」から開き、開いている間は下の段にその店舗のメニュー */}
              <Link to="/admin/hq/overview" className="hover:underline">全店状況</Link>
              <Link to="/admin/hq/karte" className="hover:underline">新患・再来集計</Link>
              <Link to="/admin/hq/accidents" className="hover:underline">新自・新三{(me.accidentTwoMonths ?? 0) > 0 && <span className="ml-0.5 rounded-full bg-amber-500 px-1.5 text-[10.5px] font-bold text-white" aria-label={`2ヶ月経過の未選択 ${me.accidentTwoMonths}件`}>{me.accidentTwoMonths}</span>}</Link>
              <Link to="/admin/hq/jibai" className="hover:underline">自賠集計{hqJibaiBadge}</Link>
              <Link to="/admin/acct" className="hover:underline">窓口集計</Link>
              <Link to="/admin/marke" className="hover:underline">📈 マーケ</Link>
              <Link to="/admin/staffing" className="hover:underline">人員配置</Link>
              <Link to="/admin/hq/history" className="hover:underline">変更履歴</Link>
              <DropMenu label="本部設定">
                <Link to="/admin/hq">本部（店舗・設定）</Link>
                <Link to="/admin/hq/accounts">アカウント</Link>
                <Link to="/admin/accident-ends">事故患者 終了報告</Link>
              </DropMenu>
              <StoreJump me={me} label="🏥 店舗の予約表" />
            </>) : (<>
              <Link to={`/admin/day/${today}`} className="hover:underline">予約表</Link>
              <Link to="/admin/shifts" className="hover:underline">シフト</Link>
              <Link to="/admin/reservations" className="hover:underline">予約・来院ログ</Link>
              <Link to="/admin/karte" className="hover:underline">新患継続率{(me.karteMissing ?? 0) > 0 && <span className="ml-0.5 inline-flex h-[17px] min-w-[17px] items-center justify-center rounded-full bg-yellow-400 px-1 align-[1px] text-[10.5px] font-bold text-yellow-950" title="新患継続率（今月・先月）の未入力の行" aria-label={`新患継続率の未入力 ${me.karteMissing}件`}>{me.karteMissing}</span>}{(me.accidentMissing ?? 0) > 0 && <span className="ml-0.5 inline-flex h-[17px] min-w-[17px] items-center justify-center rounded-full bg-red-500 px-1 align-[1px] text-[10.5px] font-bold text-white" title="新自・新三の事故日・事故内容の未入力" aria-label={`新自の未入力 ${me.accidentMissing}件`}>{me.accidentMissing}</span>}{(me.accidentTwoMonths ?? 0) > 0 && <span className="ml-0.5 inline-flex h-[17px] min-w-[17px] items-center justify-center rounded-full bg-amber-500 px-1 align-[1px] text-[10.5px] font-bold text-white" title="新自・新三の 2ヶ月経過で、継続・中止・終了を選んでいない方" aria-label={`2ヶ月経過の未選択 ${me.accidentTwoMonths}件`}>{me.accidentTwoMonths}</span>}</Link>
              {me.session.role !== 'hq' && <Link to="/admin/karte/summary" className="hover:underline">新患・再来集計</Link>}
              <Link to="/admin/churn" className="hover:underline" title="離反者リスト・2週間フォロー">離反{(me.churnMissing ?? 0) > 0 && <span className="inline-flex h-[17px] min-w-[17px] items-center justify-center rounded-full bg-red-500 px-1 align-[1px] text-[10.5px] font-bold text-white" title="離反者リスト（今月・先月）の管理・理由の未入力" aria-label={`離反の未入力 ${me.churnMissing}件`}>{me.churnMissing}</span>}</Link>
              <Link to="/admin/staff-counts" className="hover:underline">担当数</Link>
              <Link to="/admin/jibai" className="hover:underline">自賠請求{jibaiBadge}</Link>
              <Link to="/admin/madoguchi" className="hover:underline">窓口集計</Link>
              <Link to="/admin/report" className="hover:underline">日報</Link>
              <Link to="/admin/settings" className="hover:underline">店舗設定</Link>
              {me.session.role === 'mg' && (
                <DropMenu label={<>MG（{me.session.area}）{hqN > 0 && <i className="ml-1 inline-block h-2 w-2 rounded-full bg-red-600 align-middle" aria-hidden />}</>}>
                  <Link to="/admin/hq/overview">全店状況</Link>
                  <Link to="/admin/hq/karte">新患・再来集計（未入力の店舗）</Link>
                  <Link to="/admin/accident-ends">事故患者 終了報告</Link>
                  <Link to="/admin/acct">窓口集計・売上（全店）</Link>
                  <Link to="/admin/hq/jibai">自賠集計{hqJibaiBadge}</Link>
                  <Link to="/admin/hq/accidents">新自・新三（全店）{(me.accidentTwoMonths ?? 0) > 0 && <span className="ml-1 rounded-full bg-amber-500 px-1.5 text-[10.5px] font-bold text-white" aria-label={`2ヶ月経過の未選択 ${me.accidentTwoMonths}件`}>{me.accidentTwoMonths}</span>}</Link>
                  <Link to="/admin/staffing">人員配置</Link>
                  <Link to="/admin/hq/history">変更履歴</Link>
                  <Link to="/admin/marke">📈 マーケ</Link>
                </DropMenu>
              )}
              {me.session.role === 'mg' && <StoreJump me={me} label="🏥 管轄の予約状況" mineOnly />}
            </>)}
            {/* 使い方：開いていた画面の記事を上に出す */}
            <Link to={location.pathname.startsWith('/admin/guide') ? location.pathname + location.search : `/admin/guide?from=${encodeURIComponent(location.pathname + location.search)}`} className="hover:underline">使い方</Link>
            <DropMenu label="その他" plain>
              {!store?.jibaiOnly && !acct && <Link to="/admin/story">ストーリー画像</Link>}
              <Link to="/admin/updates">更新のお知らせ</Link>
              {store && !store.jibaiOnly && !acct && <a href={`/s/${store.code}`} target="_blank" rel="noreferrer">顧客ページ↗</a>}
              <form action="/api/admin/logout" method="post" className="mt-1 border-t pt-1"><button className="w-full px-3 py-1.5 text-left hover:bg-brand-light">ログアウト{me.session.name ? `（${me.session.name}）` : ''}</button></form>
            </DropMenu>
          </nav>
        </div>
        {hq && store && STORE_PAGE.test(location.pathname) && (
          <div className="flex flex-wrap items-center gap-x-3 gap-y-1 border-t bg-cyan-50 px-3 py-1 text-[13px]" aria-label="店舗のメニュー">
            <form action="/api/admin/switch" method="post" className="flex items-center gap-1">
              <input type="hidden" name="back" value={location.pathname + location.search} />
              <span aria-hidden>📍</span>
              <select name="store" defaultValue={store.code} aria-label="表示する店舗" onChange={(e) => e.currentTarget.form?.submit()} className="rounded border bg-white px-2 py-0.5 font-bold">
                {storeGroups(me.stores).map(([g, list]) => <optgroup key={g} label={g}>{list.map((s) => <option key={s.code} value={s.code}>{s.name}{s.active ? '' : '（停止中）'}</option>)}</optgroup>)}
              </select>
            </form>
            {store.jibaiOnly ? <Link to="/admin/jibai" className="hover:underline">自賠請求</Link> : (<>
              <Link to={`/admin/day/${today}`} className="hover:underline">予約表</Link>
              <Link to="/admin/shifts" className="hover:underline">シフト</Link>
              <Link to="/admin/reservations" className="hover:underline">予約・来院ログ</Link>
              <Link to="/admin/karte" className="hover:underline">新患継続率</Link>
              <Link to="/admin/karte/summary" className="hover:underline">新患・再来集計</Link>
              <Link to="/admin/churn" className="hover:underline">離反</Link>
              <Link to="/admin/staff-counts" className="hover:underline">担当数</Link>
              <Link to="/admin/jibai" className="hover:underline">自賠請求</Link>
              <Link to="/admin/madoguchi" className="hover:underline">窓口集計</Link>
              <Link to="/admin/report" className="hover:underline">日報</Link>
              <Link to="/admin/settings" className="hover:underline">店舗設定</Link>
            </>)}
          </div>
        )}
      </header>
      {/* 管轄MG が管轄外の店舗を開いているとき */}
      {store?.readOnly && me.session.role === 'mg' && <p className="no-print border-b border-amber-300 bg-amber-100 px-3 py-1 text-center text-sm font-bold text-amber-900">「{store.name}」は管轄外の店舗です。予約表の入力・予約の変更（予約を取る・動かす・キャンセル・来院チェック）はできます。設定などは見るだけです</p>}
      {store && <WebNotifier key={store.id} />}
      {(me.warnings ?? []).map((w) => <p key={w} className="no-print border-b border-red-300 bg-red-100 px-3 py-1 text-center text-sm font-bold text-red-900" role="alert">{w}</p>)}
      {me.session.role === 'store' && <ClosureNotices />}
      <main className={`mx-auto ${wide ? 'max-w-none px-4 py-3' : 'max-w-6xl px-4 py-4 max-sm:px-1.5'}`}>
        <Outlet context={{ me, refreshMe: reload } satisfies AdminContext} />
        <p className="no-print mt-6 text-right text-[10px] text-slate-400">画面の版 {APP_VERSION}</p>
      </main>
    </div>
  );
}
