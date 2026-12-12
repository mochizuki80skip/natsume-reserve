
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { revealPhone } from './PhoneReveal';
import { useNavigate, useParams } from 'react-router-dom';
import DatePicker from './DatePicker';
import type { DayData } from '@/lib/types';
import { WEEKDAY_JA, addDays, formatDateJa, minToHm, nowJst, weekdayOf } from '@/lib/time';
import { isPatientText } from '@/lib/availability';
import { isAm } from '@/lib/hours';
import { planPaste } from '@/lib/paste';
import { categorizeCell, cellState, isContinuationText, type CellState } from '@/lib/attendance';
import type { DupGroup } from '@/lib/duplicates';
import { formatJpPhone } from '@/lib/format';
import NextDateInput from './NextDateInput';
import BlockPanel, { blockBedsText, kindStopShort, kindStopText } from './BlockPanel';
import ChangeDialog, { type ChangeFrom } from './ChangeDialog';
import CellLogPanel from './CellLogPanel';
import { CANCEL_KIND_CLASS, CANCEL_KIND_JA, changeTargetText } from '@/lib/cancelKind';
import { applyKindTag, kindTagOf, type KindTag, KIND_TAGS } from '@/lib/kindTag';
import { menuColor, menuShort, toggleMenu } from '@/lib/menus';
import { dropHonorific } from '@/lib/nameText';
import PhoneBookingDialog, { type PhoneKind } from './PhoneBookingDialog';
import FindDialog from './FindDialog';
import { cellColor, KIND_COLORS, KIND_COLOR_NAMES, MENU_CELL_COLORS, staffColorMap } from '@/lib/cellColor';

interface Props { data: DayData; storeName: string; published: boolean; today: string; onRefresh: () => void; onEdited?: () => void }

const key = (time: number, bed: number) => `${time}:${bed}`;
const KIND_JA: Record<string, string> = { NEW: '初診', ACCIDENT: '初診（交通事故）', REVISIT: '再来', RETURN: '通院中' };

type CellChange = { k: string; before: string; after: string };
// toDate：動かした先の日（ダイアログで別の日に変えたとき。同じ日なら表示中の日）。cont：2 枠目（上記初診対応など）の文字
type MoveStep = { move: { fromTime: number; fromBed: number; toDate: string; toTime: number; toBed: number; twoSlots: boolean; name: string; cont: string; logId: string | null } };

export default function DayGrid({ data, published, today, onRefresh, onEdited }: Props) {
  const navigate = useNavigate();
  // 前日・翌日は URL の日付から数える（読み込み中に続けて押しても、押した回数だけ進む）
  const { date: urlDate } = useParams();
  const baseDate = urlDate && /^\d{4}-\d{2}-\d{2}$/.test(urlDate) ? urlDate : data.date;
  // 続けて押したとき、画面が追いつく前の押しでも抜けないよう、押した瞬間のアドレス（URL）の日付から数える
  const stepDay = (n: number) => {
    const m = /\/admin\/day\/(\d{4}-\d{2}-\d{2})/.exec(window.location.pathname);
    navigate(`/admin/day/${addDays(m ? m[1] : baseDate, n)}`);
  };
  const [cells, setCells] = useState<Map<string, string>>(() => new Map(data.cells.map((c) => [key(c.time, c.bed), c.text])));
  const [visited, setVisited] = useState<Set<string>>(() => new Set(data.cells.filter((c) => c.visited).map((c) => key(c.time, c.bed))));
  // 予約ごとのメニュー（矯正・2回目 など）と、メニューを付ける対象として選んでいるセル
  const [menus, setMenus] = useState<Map<string, string[]>>(() => new Map(data.cells.filter((c) => c.menus?.length).map((c) => [key(c.time, c.bed), c.menus!])));
  const [sel, setSel] = useState<{ time: number; bed: number } | null>(null);
  const menuOptions = data.menuOptions ?? [];
  // 帯は 2 段：1 段目＝新患・再来・新自とメニュー、2 段目＝物販
  const goodsOptions = data.goodsOptions ?? [];
  const menuOnly = menuOptions.filter((m) => !goodsOptions.includes(m));
  // 予約ごとの担当者と、初回の担当が同姓同名で決められなかったセル（「担当を確認」）
  const [staffMap, setStaffMap] = useState<Map<string, string>>(() => new Map(data.cells.filter((c) => c.staff).map((c) => [key(c.time, c.bed), c.staff!])));
  const [staffCheck, setStaffCheck] = useState<Set<string>>(() => new Set(data.cells.filter((c) => c.staffCheck).map((c) => key(c.time, c.bed))));
  const staffOptions = data.staffOptions ?? [];
  // 担当の色（2・3・6・12回目のセルに使う）
  const staffColors = useMemo(() => staffColorMap(data.colorStaff), [data.colorStaff]);
  // 電話で取った予約の電話番号（セルごと）
  const phoneInfo = useMemo(() => new Map(data.cells.filter((c) => c.phone).map((c) => [key(c.time, c.bed), c.phone!])), [data.cells]);
  // WEB予約の方が来院の時間に来ないときの連絡用（電話番号を全部出す。出したことはサーバーに記録される）
  const [callDlg, setCallDlg] = useState<{ name: string; no: string; time: number; phone: string } | null>(null);
  const [phoneDlg, setPhoneDlg] = useState<{ time: number; bed: number; phoneOnly?: { name: string; phone: string } } | null>(null);
  const [findOpen, setFindOpen] = useState(false);
  const webInfo = useMemo(() => new Map(data.cells.filter((c) => c.web).map((c) => [key(c.time, c.bed), c.web!])), [data.cells]);
  // 同じお名前（フルネーム）の予約が入っているほかのセル（サーバーが調べた場所。画面のお名前は「カルテNo 姓」なので画面では比べない）。保存した直後の分で上書き
  const [sameSaved, setSameSaved] = useState<Map<string, string[]>>(() => new Map());
  useEffect(() => { setSameSaved(new Map()); }, [data.cells]);
  const sameMap = useMemo(() => { const m = new Map(data.cells.map((c) => [key(c.time, c.bed), c.same ?? []] as [string, string[]])); for (const [k, v] of sameSaved) m.set(k, v); return m; }, [data.cells, sameSaved]);
  const [day, setDay] = useState(data.day);
  // キャンセル名簿で入れた次回予約日（画面上の集計にすぐ反映する）
  const [nextDates, setNextDates] = useState<Map<string, string>>(() => new Map());
  const cancelStat = useMemo(() => {
    // 同じ日の中の予約変更（時間・ベッドの変更）は名簿には出さないが、予約変更の人数には入れる
    const same = data.sameDayChanges ?? 0;
    const changed = data.cancels.filter((c) => (nextDates.get(c.id) ?? c.nextDate ?? '') !== '').length + same;
    return { all: data.cancels.length + same, changed, none: data.cancels.length + same - changed, same };
  }, [data.cancels, data.sameDayChanges, nextDates]);
  const [saveState, setSaveState] = useState<'idle' | 'saving' | 'saved' | 'error'>('idle');
  const [menu, setMenu] = useState<string | null>(null);
  const [pasteInfo, setPasteInfo] = useState('');
  const dirty = useRef(new Map<string, string>());
  // サーバーが最後に知らせてきたセルの内容（保存時に送り、WEB予約の上書きを防ぐ）と、この画面で最後に触った時刻
  const serverText = useRef(new Map<string, string>(data.cells.map((c) => [key(c.time, c.bed), c.text])));
  const touchedAt = useRef(new Map<string, number>());
  const [conflictMsg, setConflictMsg] = useState('');
  /** サーバー側ですでに変わったセル（移動・キャンセル・取り消しなど）を画面に出す。保存時の「ほかの端末で先に入力」と間違えないよう、最後に知っている内容も合わせる */
  const setCellsServer = (f: (n: Map<string, string>) => void) => setCells((m) => { const n = new Map(m); f(n); for (const [k, v] of n) if (m.get(k) !== v) serverText.current.set(k, v); return n; });
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const inputs = useRef(new Map<string, HTMLInputElement>());
  // 入力中に保存されたセルの、画面に出す文字（「カルテNo 姓」）。セルを離れたときにそろえる
  const pendingLabel = useRef(new Map<string, { text: string; sent: string }>());
  const applyPending = (k: string) => {
    const pl = pendingLabel.current.get(k);
    if (!pl) return;
    pendingLabel.current.delete(k);
    setCells((m) => {
      if (m.get(k) !== pl.sent || dirty.current.has(k)) return m;
      const n = new Map(m); n.set(k, pl.text); serverText.current.set(k, pl.text);
      for (const h of history.current) if (!('move' in h)) for (const y of h) if (y.k === k && y.after === pl.sent) y.after = pl.text;
      return n;
    });
  };
  // 元に戻す：変更のまとまり（セルごとの「前」と「後」）を新しい順に積む。画面を開いている間だけ
  // セルをマウスで動かしたもの（move）も積む。戻すときはサーバーで元の場所へ動かし直す
  const history = useRef<(CellChange[] | MoveStep)[]>([]);
  const lastCopied = useRef('');
  const [historyLen, setHistoryLen] = useState(0);
  const focusSnap = useRef<{ k: string; val: string } | null>(null);
  // 複数セルの選択（Shift＋クリック／Shift＋矢印）。家族・親子などをまとめてコピー・貼り付け
  const anchor = useRef<{ r: number; c: number } | null>(null);
  const [range, setRange] = useState<{ r0: number; c0: number; r1: number; c1: number } | null>(null);
  const extending = useRef(false);
  // Ctrl＋クリックで足した、離れたセル（ブロック・担当をまとめて付ける）
  const [picks, setPicks] = useState<Set<string>>(new Set());
  const [blkLabel, setBlkLabel] = useState('');
  const [blkMsg, setBlkMsg] = useState('');
  // 日付の操作の帯（前日・日付・翌日・本日）は上のメニュー（--admin-head-h）のすぐ下に固定。その高さぶん、メニューの帯をすぐ下に固定する
  const navRef = useRef<HTMLDivElement>(null);
  const [navH, setNavH] = useState(0);
  useEffect(() => {
    const el = navRef.current;
    if (!el) return;
    const apply = () => setNavH(el.offsetHeight);
    apply();
    const ro = new ResizeObserver(apply);
    ro.observe(el);
    return () => ro.disconnect();
  }, []);
  // 診察券番号 → 氏名（店舗設定で取り込んだ患者一覧から）。数字だけを入れると候補を出し、Enter で氏名に置き換える
  const numCache = useRef(new Map<string, string | null>());
  // 診察券番号から氏名に置き換えたセル → その番号（保存のときに一緒に送り、セルにカルテNo として残す）
  const cardFor = useRef(new Map<string, { no: string; text: string }>());
  const numTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const [numHint, setNumHint] = useState<{ k: string; no: string; name: string | null } | null>(null);

  // 現在時刻（日本時間）。当日は毎分更新して「未チェック」「未来院」の表示を切り替える
  const [nowMin, setNowMin] = useState<number | null>(() => (data.date < today ? Infinity : data.date === today ? nowJst().minutes : null));
  useEffect(() => {
    if (data.date !== today) return;
    const id = setInterval(() => setNowMin(nowJst().minutes), 60 * 1000);
    return () => clearInterval(id);
  }, [data.date, today]);

  const cols = data.beds;
  const rows = data.times;
  const cap = data.capacity;
  const am = (t: number) => isAm(data.sessions, t);
  const capacityAt = (t: number) => (am(t) ? cap.am : cap.pm);
  const customerSet = useMemo(() => new Set(data.customerTimes), [data.customerTimes]);

  // ---------- 保存 ----------
  const flush = useCallback(async () => {
    if (dirty.current.size === 0) return;
    if (timer.current) { clearTimeout(timer.current); timer.current = null; }
    const all = Array.from(dirty.current.entries()).map(([k, text]) => {
      const [time, bed] = k.split(':').map(Number);
      const cf = cardFor.current.get(k);
      if (cf) cardFor.current.delete(k);
      return { time, bed, text, prev: serverText.current.get(k) ?? '', ...(cf && cf.text === text ? { cardNo: cf.no } : {}) };
    });
    dirty.current.clear();
    setSaveState('saving');
    // 保存できなかったら、入力を捨てずに待たせて少しあとにもう一度送る（そのあと同じセルを打ち直していれば新しい方を送る）
    const requeue = (list: typeof all) => {
      for (const c of list) { const k = key(c.time, c.bed); if (!dirty.current.has(k)) { dirty.current.set(k, c.text); if (c.cardNo) cardFor.current.set(k, { no: c.cardNo, text: c.text }); } touchedAt.current.set(k, Date.now()); }
      if (timer.current) clearTimeout(timer.current);
      timer.current = setTimeout(() => { void flushRef.current(); }, 5000);
    };
    // 一度に送れるのは 500 セルまで（Excel から 1 日分を貼り付けたときなど）。400 ずつに分けて送る
    for (let i = 0; i < all.length; i += 400) {
    const batch = all.slice(i, i + 400);
    try {
      const r = await fetch('/api/admin/cells', { method: 'PUT', keepalive: batch.length < 100, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ date: data.date, cells: batch }) });
      setSaveState(r.ok ? 'saved' : 'error');
      if (!r.ok) { if (r.status !== 400 && r.status !== 403) requeue(all.slice(i)); return; }
      const j = await r.json().catch(() => ({})) as { conflicts?: { time: number; bed: number; text: string }[]; restored?: { time: number; bed: number; menus: string[]; staff: string; visited: boolean; web: boolean }[] };
      // 消したセルを「元に戻す」で入れ直したときは、メニュー・担当・来院チェック（WEB 予約）もサーバーで戻っている
      if (j.restored?.length) {
        const back = j.restored;
        setMenus((m) => { const n = new Map(m); for (const x of back) { if (x.menus.length) n.set(key(x.time, x.bed), x.menus); else n.delete(key(x.time, x.bed)); } return n; });
        setStaffMap((m) => { const n = new Map(m); for (const x of back) { if (x.staff) n.set(key(x.time, x.bed), x.staff); else n.delete(key(x.time, x.bed)); } return n; });
        setVisited((v) => { const n = new Set(v); for (const x of back) { if (x.visited) n.add(key(x.time, x.bed)); else n.delete(key(x.time, x.bed)); } return n; });
        for (const x of back) touchedAt.current.delete(key(x.time, x.bed));
        onRefresh();
      }
      const conflicts = j.conflicts ?? [];
      const lost = new Set(conflicts.map((c) => key(c.time, c.bed)));
      for (const c of batch) if (!lost.has(key(c.time, c.bed))) serverText.current.set(key(c.time, c.bed), c.text);
      // 保存したセルは、画面の文字を「カルテNo 姓」にそろえる（打っている途中・そのあと書き換えたセルはそのまま）。同じお名前のセルも受け取る
      const saved = (j as { saved?: { time: number; bed: number; text: string; same: string[] }[] }).saved ?? [];
      if (saved.length) {
        const sent = new Map(batch.map((c) => [key(c.time, c.bed), c.text]));
        setCells((m) => {
          let n: Map<string, string> | null = null;
          for (const x of saved) {
            const k = key(x.time, x.bed);
            // 入力中のセル（カーソルがある・日本語の変換中）は置き換えない（打っている途中で文字が変わると入力が崩れるため）。セルを離れて保存したあとにそろう
            if (lost.has(k) || dirty.current.has(k) || m.get(k) !== sent.get(k) || x.text === m.get(k)) continue;
            if (inputs.current.get(k) === document.activeElement) { pendingLabel.current.set(k, { text: x.text, sent: sent.get(k) ?? '' }); continue; }
            n ??= new Map(m); n.set(k, x.text); serverText.current.set(k, x.text);
            // 「元に戻す」の記録も、画面の文字（「カルテNo 姓」）にそろえる（そろえないと「内容が変わっていた」と出て戻せない）
            for (const h of history.current) if (!('move' in h)) for (const y of h) if (y.k === k && y.after === sent.get(k)) y.after = x.text;
          }
          return n ?? m;
        });
        setSameSaved((m) => { const n = new Map(m); for (const x of saved) n.set(key(x.time, x.bed), x.same); return n; });
      }
      if (conflicts.length) {
        // 先に WEB予約が入っていたセル：入力は保存せず、WEB予約を表示し直す
        setCells((m) => { const n = new Map(m); for (const c of conflicts) n.set(key(c.time, c.bed), c.text); return n; });
        for (const c of conflicts) { serverText.current.set(key(c.time, c.bed), c.text); touchedAt.current.delete(key(c.time, c.bed)); }
        setConflictMsg(`ほかの端末（WEB予約・別のパソコン）で先に入力されていたため、次のセルの入力は保存されませんでした：${conflicts.map((c) => `${minToHm(c.time)} ベッド${c.bed}（${c.text}）`).join('、')}。空いている別のセルに入れ直してください。`);
        onRefresh();
      }
    } catch { setSaveState('error'); requeue(all.slice(i)); return; }
    }
  }, [data.date, onRefresh]);
  const flushRef = useRef(flush);
  flushRef.current = flush;
  const schedule = useCallback(() => { if (timer.current) clearTimeout(timer.current); timer.current = setTimeout(flush, 200); }, [flush]);
  useEffect(() => {
    const onLeave = () => { void flush(); };
    window.addEventListener('pagehide', onLeave);
    window.addEventListener('beforeunload', onLeave);
    const onVis = () => { if (document.visibilityState === 'hidden') onLeave(); };
    document.addEventListener('visibilitychange', onVis);
    return () => { window.removeEventListener('pagehide', onLeave); window.removeEventListener('beforeunload', onLeave); document.removeEventListener('visibilitychange', onVis); void flush(); };
  }, [flush]);

  function setCell(time: number, bed: number, text: string) {
    setCells((m) => { const n = new Map(m); n.set(key(time, bed), text); return n; });
    if (!text.trim()) setMenus((m) => { if (!m.has(key(time, bed))) return m; const n = new Map(m); n.delete(key(time, bed)); return n; });
    dirty.current.set(key(time, bed), text);
    touchedAt.current.set(key(time, bed), Date.now());
    schedule();
  }

  // ---------- 診察券番号 → 氏名 ----------
  // 全角の数字（０〜９）も半角にそろえてから見る（日本語入力のままでも使えるように）
  const halfDigits = (v: string) => v.replace(/[０-９]/g, (d) => String.fromCharCode(d.charCodeAt(0) - 0xfee0)).replace(/\u3000/g, ' ').trim();
  const isCardNo = (v: string) => /^\d{1,10}$/.test(halfDigits(v));
  async function lookupNo(no: string): Promise<string | null> {
    const key0 = String(Number(no));
    if (numCache.current.has(key0)) return numCache.current.get(key0)!;
    try {
      const j = await (await fetch(`/api/admin/patients/lookup?no=${encodeURIComponent(no)}`)).json();
      numCache.current.set(key0, j.name ?? null);
      return j.name ?? null;
    } catch { return null; }
  }
  function onCellInput(time: number, bed: number, v: string) {
    setCell(time, bed, v);
    const k = key(time, bed);
    if (numTimer.current) clearTimeout(numTimer.current);
    if (isCardNo(v)) { const no = halfDigits(v); numTimer.current = setTimeout(async () => setNumHint({ k, no, name: await lookupNo(no) }), 250); }
    else setNumHint((h) => (h?.k === k ? null : h));
  }
  async function applyCardNo(time: number, bed: number, r: number, c: number, no: string) {
    const name = await lookupNo(no);
    setNumHint(null);
    if (name) { cardFor.current.set(key(time, bed), { no, text: name }); setCellsTracked([{ time, bed, text: name }]); setPasteInfo(`診察券番号 ${no} → ${name}`); }
    else setPasteInfo(`診察券番号 ${no} は患者一覧・新患継続率にありません（番号のまま残しました。店舗設定で患者一覧を取り込み直すか、新患継続率にカルテNo を入れると出るようになります）`);
    // 画面に氏名が出てから次の行へ（先に移ると、入力前の内容の記録がずれて「元に戻す」が 1 回余分になる）
    setTimeout(() => focusCell(r + 1, c), 0);
  }

  // ---------- 元に戻す ----------
  function pushHistory(batch: { k: string; before: string; after: string }[]) {
    const b = batch.filter((x) => x.before !== x.after);
    if (!b.length) return;
    history.current.push(b);
    if (history.current.length > 50) history.current.shift();
    setHistoryLen(history.current.length);
  }
  /** まとめて書き換えて、元に戻せるように記録する */
  function setCellsTracked(changes: { time: number; bed: number; text: string }[]) {
    const batch = changes.map((c) => ({ k: key(c.time, c.bed), before: cells.get(key(c.time, c.bed)) ?? '', after: c.text }));
    for (const c of changes) setCell(c.time, c.bed, c.text);
    pushHistory(batch);
    syncSnap(changes);
  }
  // 入力中のセルをボタンなどで書き換えたときは、そのセルの「入力前の内容」も合わせる（二重に記録しない）
  function syncSnap(changes: { time: number; bed: number; text: string }[]) {
    const snap = focusSnap.current;
    if (!snap) return;
    const hit = changes.find((c) => key(c.time, c.bed) === snap.k);
    if (hit) focusSnap.current = { k: snap.k, val: hit.text };
  }
  function pushMove(m: MoveStep['move']) {
    history.current.push({ move: m });
    if (history.current.length > 50) history.current.shift();
    setHistoryLen(history.current.length);
  }
  function undo() {
    const b = history.current.pop();
    setHistoryLen(history.current.length);
    if (!b) return;
    if ('move' in b) { void revertMove(b.move); return; }
    // そのあとほかの端末・WEB予約などで内容が変わったセルは戻さない（ほかの人の入力を消さないように）
    const ok = b.filter((x) => (cells.get(x.k) ?? '') === x.after);
    const skipped = b.length - ok.length;
    for (const x of [...ok].reverse()) { const [time, bed] = x.k.split(':').map(Number); setCell(time, bed, x.before); }
    syncSnap(ok.map((x) => { const [time, bed] = x.k.split(':').map(Number); return { time, bed, text: x.before }; }));
    if (!ok.length) { setPasteInfo('そのあと内容が変わっていたため、元に戻しませんでした（ほかの端末や WEB予約で変わったセル）'); return; }
    const first = ok[0].k.split(':').map(Number);
    setPasteInfo(`元に戻しました（${ok.length} セル：${minToHm(first[0])} ベッド${first[1]} など）${skipped ? `。そのあと内容が変わっていた ${skipped} セルは戻していません` : ''}`);
  }

  // ---------- 同じ日に同じお名前の予約（重複の注意） ----------
  // 入力中のセルは、入れ終わる（ほかのセルへ移る）まで数えない。名前を入れたとき・WEB 予約などが入ったときに新しく重なったら知らせる
  const [editingKey, setEditingKey] = useState<string | null>(null);
  const dups = useMemo(() => {
    // 画面のお名前は「カルテNo 姓」なので画面の文字では比べない（同じ姓の別の方を重複と間違えないように）。サーバーが調べた「同じお名前のセル」を使う
    const out: DupGroup[] = [];
    const seen = new Set<string>();
    for (const [k, same] of sameMap) {
      if (k === editingKey || !same.length || !(cells.get(k) ?? '').trim()) continue;
      const places = [k, ...same.filter((o) => o !== editingKey && (cells.get(o) ?? '').trim())].sort();
      if (places.length < 2) continue;
      const gk = places.join(',');
      if (seen.has(gk)) continue;
      seen.add(gk);
      const w = webInfo.get(k);
      out.push({ key: gk, name: `${(cells.get(k) ?? '').replace(/\s*[（(][^）)]*[）)]\s*$/, '')}${w?.no ? `（WEB予約 ${w.no}）` : ''}`, places: places.map((p) => { const [time, bed] = p.split(':').map(Number); return { time, bed }; }).sort((a, b) => a.time - b.time || a.bed - b.bed) });
    }
    return out;
  }, [cells, editingKey, webInfo, sameMap]);
  const dupAlerted = useRef<Set<string> | null>(null);
  useEffect(() => {
    const now = new Set(dups.map((d) => d.key));
    if (dupAlerted.current === null) { dupAlerted.current = now; return; } // 開いたときにすでにある重複は帯で知らせるだけ
    const fresh = dups.filter((d) => !dupAlerted.current!.has(d.key));
    dupAlerted.current = now;
    if (fresh.length) {
      const lines = fresh.map((d) => `・${d.name}：${d.places.map((p) => `${minToHm(p.time)} ベッド${p.bed}`).join('／')}`).join('\n');
      window.alert(`⚠ 同じ日に、同じお名前の予約が 2 か所以上あります。\n${lines}\n\n重複していないか確かめて、対処してください。`);
    }
  }, [dups]);

  // ---------- 自動更新（30 秒ごと・画面に戻ったとき） ----------
  // 新しく読み込んだ内容を画面に反映する。入力中・直前（15 秒以内）に触ったセルはそのまま（保存時にサーバーが確認する）
  const firstLoad = useRef(true);
  useEffect(() => {
    if (firstLoad.current) { firstLoad.current = false; return; }
    const fresh = new Map(data.cells.map((c) => [key(c.time, c.bed), c.text]));
    const recent = (k: string) => dirty.current.has(k) || Date.now() - (touchedAt.current.get(k) ?? 0) < 15000;
    setCells((m) => {
      const n = new Map(m);
      for (const k of new Set([...m.keys(), ...fresh.keys()])) {
        if (recent(k)) continue;
        const v = fresh.get(k) ?? '';
        // 入力欄を選んだままのセルがほかで変わったときは、入力前の内容も合わせる（自分が入れたことにして「元に戻す」に積まない）
        if (focusSnap.current?.k === k && (n.get(k) ?? '') !== v) focusSnap.current = { k, val: v };
        n.set(k, v);
        serverText.current.set(k, v);
      }
      return n;
    });
    const freshMenus = new Map(data.cells.filter((c) => c.menus?.length).map((c) => [key(c.time, c.bed), c.menus!]));
    setMenus((m) => {
      const n = new Map(m);
      for (const k of new Set([...m.keys(), ...freshMenus.keys()])) {
        if (recent(k)) continue;
        const v = freshMenus.get(k);
        if (v) n.set(k, v); else n.delete(k);
      }
      return n;
    });
    const freshStaff = new Map(data.cells.filter((c) => c.staff).map((c) => [key(c.time, c.bed), c.staff!]));
    setStaffMap((m) => {
      const n = new Map(m);
      for (const k of new Set([...m.keys(), ...freshStaff.keys()])) {
        if (recent(k)) continue;
        const v = freshStaff.get(k);
        if (v) n.set(k, v); else n.delete(k);
      }
      return n;
    });
    setStaffCheck(new Set(data.cells.filter((c) => c.staffCheck).map((c) => key(c.time, c.bed))));
    const freshVisited = new Set(data.cells.filter((c) => c.visited).map((c) => key(c.time, c.bed)));
    setVisited((v) => {
      const n = new Set(freshVisited);
      for (const k of v) if (recent(k) && !freshVisited.has(k)) n.add(k);
      for (const k of freshVisited) if (recent(k) && !v.has(k)) n.delete(k);
      return n;
    });
  }, [data.cells]);
  useEffect(() => {
    const tick = () => { if (document.visibilityState === 'visible') onRefresh(); };
    const id = setInterval(tick, 30 * 1000);
    document.addEventListener('visibilitychange', tick);
    return () => { clearInterval(id); document.removeEventListener('visibilitychange', tick); };
  }, [onRefresh]);

  // ---------- キー操作・貼り付け ----------
  function focusCell(r: number, c: number) {
    if (r < 0 || r >= rows.length || c < 0 || c >= cols.length) return;
    inputs.current.get(key(rows[r], cols[c]))?.focus();
  }
  function onKeyDown(e: React.KeyboardEvent<HTMLInputElement>, r: number, c: number) {
    // Ctrl+Z：打ちかけの文字が無ければ、この画面での変更を 1 つ戻す（打ちかけはブラウザの元に戻すに任せる）
    if ((e.ctrlKey || e.metaKey) && !e.shiftKey && e.key.toLowerCase() === 'z' && e.currentTarget.value === (focusSnap.current?.val ?? e.currentTarget.value)) {
      if (history.current.length) { e.preventDefault(); undo(); }
      return;
    }
    // Shift＋矢印：選択を広げる
    const ext: Record<string, [number, number]> = { ArrowUp: [-1, 0], ArrowDown: [1, 0], ArrowLeft: [0, -1], ArrowRight: [0, 1] };
    if (e.shiftKey && e.key in ext) {
      e.preventDefault();
      const nr = Math.max(0, Math.min(rows.length - 1, r + ext[e.key][0])), nc = Math.max(0, Math.min(cols.length - 1, c + ext[e.key][1]));
      const a = anchor.current ?? { r, c };
      anchor.current = a;
      extending.current = true;
      setRange({ r0: Math.min(a.r, nr), c0: Math.min(a.c, nc), r1: Math.max(a.r, nr), c1: Math.max(a.c, nc) });
      focusCell(nr, nc);
      return;
    }
    if (e.key === 'Escape') { setRange(null); setPicks(new Set()); setNumHint(null); return; }
    // 数字だけのときの Enter：診察券番号として氏名に置き換える
    // 日本語入力で変換を確定する Enter（入力中の文字に下線がある間）は、確定だけにして次の Enter で置き換える
    if (e.key === 'Enter' && !e.nativeEvent.isComposing && e.keyCode !== 229 && isCardNo(e.currentTarget.value)) { e.preventDefault(); void applyCardNo(rows[r], cols[c], r, c, halfDigits(e.currentTarget.value)); return; }
    if (e.key === 'Enter' && (e.nativeEvent.isComposing || e.keyCode === 229)) return;
    // 複数セルを選んでいるときの Delete：まとめて消す（元に戻せる）
    if ((e.key === 'Delete' || e.key === 'Backspace') && range && rangeSize(range) > 1) {
      e.preventDefault();
      clearRange(range);
      return;
    }
    const nav: Record<string, [number, number]> = { ArrowUp: [-1, 0], ArrowDown: [1, 0], Enter: [1, 0] };
    if (e.key in nav) { e.preventDefault(); focusCell(r + nav[e.key][0], c + nav[e.key][1]); return; }
    if (e.key === 'Tab') { e.preventDefault(); focusCell(r, c + (e.shiftKey ? -1 : 1)); return; }
    const el = e.currentTarget;
    if (e.key === 'ArrowLeft' && el.selectionStart === 0 && el.selectionEnd === 0) { e.preventDefault(); focusCell(r, c - 1); }
    if (e.key === 'ArrowRight' && el.selectionStart === el.value.length) { e.preventDefault(); focusCell(r, c + 1); }
  }
  function onPaste(e: React.ClipboardEvent<HTMLInputElement>, r: number, c: number) {
    const text = e.clipboardData.getData('text/plain');
    if (!text.includes('\n') && !text.includes('\t')) return;
    e.preventDefault();
    const plan = planPaste(text, rows, r, lastCopied.current !== '' && text.replace(/\r\n?/g, '\n').trim() === lastCopied.current.trim());
    const changes: { time: number; bed: number; text: string }[] = [];
    for (const cell of plan.cells) {
      const cc = c + cell.col;
      if (cell.row < rows.length && cc < cols.length) changes.push({ time: rows[cell.row], bed: cols[cc], text: dropHonorific(cell.text) });
    }
    setCellsTracked(changes);
    const n = changes.length;
    if (n > 1) setRange({ r0: plan.timeAligned ? Math.min(...plan.cells.map((x) => x.row)) : r, c0: c, r1: Math.min(rows.length - 1, Math.max(...plan.cells.map((x) => x.row))), c1: Math.min(cols.length - 1, c + Math.max(...plan.cells.map((x) => x.col))) });
    const notes = [`${n} セルを貼り付けました`];
    if (plan.timeAligned) notes.push('時間列で行を合わせました');
    if (plan.mergedCollapsed) notes.push('結合セル（2列=1ベッド）を1列にまとめました');
    if (plan.skippedTimes.length) notes.push(`予約表に無い時刻は飛ばしました：${plan.skippedTimes.join('、')}`);
    setPasteInfo(notes.join('。') + '（間違えたときは「元に戻す」）');
  }
  // ---------- 複数セルのコピー・切り取り・消去 ----------
  const rangeSize = (g: { r0: number; c0: number; r1: number; c1: number }) => (g.r1 - g.r0 + 1) * (g.c1 - g.c0 + 1);
  const inRange = (r: number, c: number) => !!range && r >= range.r0 && r <= range.r1 && c >= range.c0 && c <= range.c1;
  function rangeText(g: { r0: number; c0: number; r1: number; c1: number }) {
    const lines: string[] = [];
    for (let r = g.r0; r <= g.r1; r++) { const row: string[] = []; for (let c = g.c0; c <= g.c1; c++) row.push(cells.get(key(rows[r], cols[c])) ?? ''); lines.push(row.join('\t')); }
    return lines.join('\n');
  }
  function clearRange(g: { r0: number; c0: number; r1: number; c1: number }) {
    const changes: { time: number; bed: number; text: string }[] = [];
    for (let r = g.r0; r <= g.r1; r++) for (let c = g.c0; c <= g.c1; c++) if ((cells.get(key(rows[r], cols[c])) ?? '') !== '') changes.push({ time: rows[r], bed: cols[c], text: '' });
    setCellsTracked(changes);
    setPasteInfo(`${changes.length} セルを消しました（間違えたときは「元に戻す」）`);
  }
  function onCopyCut(e: React.ClipboardEvent<HTMLInputElement>, cut: boolean) {
    if (!range || rangeSize(range) <= 1) return;
    e.preventDefault();
    e.clipboardData.setData('text/plain', rangeText(range));
    lastCopied.current = rangeText(range); // この予約表でコピーしたもの（貼り付けで列をまとめない）
    const n = rangeSize(range);
    if (cut) clearRange(range);
    else setPasteInfo(`${n} セルをコピーしました。貼り付けたい場所の左上のセルを押して Ctrl+V`);
  }

  // ---------- 来院チェック・キャンセル ----------
  async function toggleVisit(time: number, bed: number) {
    await flush(); // 入れたばかりの氏名を先に保存（保存前だと「セルが空です」になる）
    const k = key(time, bed);
    const next = !visited.has(k);
    setVisited((s) => { const n = new Set(s); if (next) n.add(k); else n.delete(k); return n; });
    touchedAt.current.set(k, Date.now());
    const r = await fetch('/api/admin/visit', { method: 'PUT', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ date: data.date, time, bed, visited: next }) });
    if (!r.ok) { setVisited((s) => { const n = new Set(s); if (next) n.delete(k); else n.add(k); return n; }); alert('来院チェックの保存に失敗しました'); }
  }
  // キャンセル・予約変更（1 つのダイアログ）
  const [changeDlg, setChangeDlg] = useState<ChangeFrom | null>(null);
  const [moveMsg, setMoveMsg] = useState<{ text: string; date: string; error?: boolean; undo?: boolean } | null>(null);
  async function openChange(time: number, bed: number) {
    setMenu(null);
    await flush();
    setChangeDlg({ date: data.date, time, bed, name: cells.get(key(time, bed)) ?? '', twoSlots: isContinuationText(cells.get(key(time + data.slotMinutes, bed))), group: webInfo.get(key(time, bed))?.group?.others ?? [] });
  }
  function cancelled() {
    if (!changeDlg) return;
    const { time, bed } = changeDlg;
    touchedAt.current.set(key(time, bed), Date.now()); touchedAt.current.set(key(time + data.slotMinutes, bed), Date.now());
    setCellsServer((n) => { n.set(key(time, bed), ''); const k2 = key(time + data.slotMinutes, bed); if (isContinuationText(n.get(k2))) n.set(k2, ''); });
    setMenus((m) => { const n = new Map(m); n.delete(key(time, bed)); return n; });
    setChangeDlg(null);
    onRefresh();
  }
  function moved(to: { date: string; time: number; bed: number; slots: number; logId?: string | null }) {
    if (!changeDlg) return;
    const cont = changeDlg.twoSlots ? cells.get(key(changeDlg.time + data.slotMinutes, changeDlg.bed)) ?? '' : '';
    applyMoveLocal(changeDlg, to);
    // ダイアログで変えた予約も「元に戻す」で戻せるようにする（記録しないと、元に戻すで 1 つ前の入力が戻ってしまう）
    pushMove({ fromTime: changeDlg.time, fromBed: changeDlg.bed, toDate: to.date, toTime: to.time, toBed: to.bed, twoSlots: changeDlg.twoSlots, name: changeDlg.name, cont, logId: to.logId ?? null });
    setMoveMsg({ text: `${changeDlg.name} を ${formatDateJa(to.date)} ${minToHm(to.time)}〜（ベッド${to.bed}）に変更しました`, date: to.date, undo: true });
    setChangeDlg(null);
    onRefresh();
  }
  /** 動かした予約を画面にも反映する（氏名・2 枠目・メニュー・担当。同じ日の中なら来院チェックも） */
  function applyMoveLocal({ time, bed, twoSlots }: { time: number; bed: number; twoSlots: boolean }, to: { date: string; time: number; bed: number }) {
    for (const k of [key(time, bed), key(time + data.slotMinutes, bed), key(to.time, to.bed), key(to.time + data.slotMinutes, to.bed)]) touchedAt.current.set(k, Date.now());
    setCellsServer((n) => {
      const name = n.get(key(time, bed)) ?? '';
      const cont = n.get(key(time + data.slotMinutes, bed)) ?? '';
      n.set(key(time, bed), '');
      if (twoSlots) n.set(key(time + data.slotMinutes, bed), '');
      // 同じ日の中で動かしたときは、変更先にも表示する
      if (to.date === data.date) { n.set(key(to.time, to.bed), name); if (twoSlots) n.set(key(to.time + data.slotMinutes, to.bed), cont); }
    });
    setVisited((v) => { const n = new Set(v); const was = n.delete(key(time, bed)); if (was && to.date === data.date) n.add(key(to.time, to.bed)); return n; });
    setMenus((m) => {
      const n = new Map(m);
      const list = n.get(key(time, bed));
      n.delete(key(time, bed));
      if (list && to.date === data.date) n.set(key(to.time, to.bed), list);
      return n;
    });
    setStaffMap((m) => {
      const n = new Map(m);
      const st = n.get(key(time, bed));
      n.delete(key(time, bed));
      if (st && to.date === data.date) n.set(key(to.time, to.bed), st);
      return n;
    });
  }

  // ---------- セルをマウスで動かす（同じ日の中の時間・ベッドの変更。確認なしですぐ動かす） ----------
  // 予約の入ったセルを押したまま、別のセルの上まで動かして離すと移動（同じ日の中なので名簿には残さない）。「元に戻す」で戻せる
  const drag = useRef<{ t: number; b: number; x: number; y: number; active: boolean } | null>(null);
  const [dragFrom, setDragFrom] = useState<string | null>(null);
  const [dragOver, setDragOver] = useState<string | null>(null);
  // 動かしている予約の 2 枠目（上記初診対応など）のセルか（その上に置くのは OK）
  const isOwnTwo = (from: string, k: string) => { const [ft, fb] = from.split(':').map(Number); return k === key(ft + data.slotMinutes, fb); };
  const moveErr = (msg: string) => setMoveMsg({ text: msg, date: data.date, error: true });
  async function dragMove(ft: number, fb: number, tt: number, tb: number) {
    const step = data.slotMinutes;
    const name = cells.get(key(ft, fb)) ?? '';
    const twoSlots = isContinuationText(cells.get(key(ft + step, fb)));
    const own = new Set([key(ft, fb), twoSlots ? key(ft + step, fb) : '']);
    const targets = twoSlots ? [key(tt, tb), key(tt + step, tb)] : [key(tt, tb)];
    if (twoSlots && !rows.includes(tt + step)) { moveErr('2 枠の予約のため、その時間には動かせません（2 枠目が営業時間外）'); return; }
    if (targets.some((k) => !own.has(k) && (cells.get(k) ?? '').trim())) { moveErr('置いた場所に別の予約が入っているため動かせません'); return; }
    await flush();
    const r = await fetch('/api/admin/move', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ date: data.date, time: ft, bed: fb, toDate: data.date, toTime: tt, toBed: tb }) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) {
      moveErr(r.status === 409 && String(j.error ?? '').includes('枠を超えて')
        ? 'この時間は予約サイトの枠（施術者の人数）がいっぱいのため動かせません。入れる場合は、セルの「⋯」→「キャンセル・予約変更」で「枠を超えて入れる」にチェックしてください。'
        : j.error ?? '動かせませんでした');
      onRefresh();
      return;
    }
    const contText = twoSlots ? cells.get(key(ft + step, fb)) ?? '' : '';
    applyMoveLocal({ time: ft, bed: fb, twoSlots }, j.moved);
    pushMove({ fromTime: ft, fromBed: fb, toDate: data.date, toTime: j.moved.time, toBed: j.moved.bed, twoSlots, name, cont: contText, logId: j.moved.logId ?? null });
    setMoveMsg({ text: `${name} を ${minToHm(ft)}（ベッド${fb}）→ ${minToHm(j.moved.time)}（ベッド${j.moved.bed}）に動かしました`, date: data.date, undo: true });
    onRefresh();
  }
  async function revertMove(m: MoveStep['move']) {
    await flush();
    const r = await fetch('/api/admin/move', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ date: m.toDate, time: m.toTime, bed: m.toBed, toDate: data.date, toTime: m.fromTime, toBed: m.fromBed, allowOver: true, revertLogId: m.logId ?? '', expectText: m.name }) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) { moveErr(`元に戻せませんでした：${j.error ?? ''}`); onRefresh(); return; }
    if (m.toDate === data.date) applyMoveLocal({ time: m.toTime, bed: m.toBed, twoSlots: m.twoSlots }, j.moved);
    // 戻した場所には、動かしたときの氏名（と 2 枠目）を必ず出す（画面の表がまだ新しくなっていなくても消えないように）
    const back = j.moved as { time: number; bed: number };
    for (const k of [key(back.time, back.bed), key(back.time + data.slotMinutes, back.bed)]) touchedAt.current.set(k, Date.now());
    setCellsServer((n) => { n.set(key(back.time, back.bed), m.name); if (m.twoSlots) n.set(key(back.time + data.slotMinutes, back.bed), m.cont); });
    setMoveMsg({ text: `${m.name} を元の ${minToHm(m.fromTime)}（ベッド${m.fromBed}）に戻しました`, date: data.date });
    onRefresh();
  }
  const dragMoveRef = useRef(dragMove);
  dragMoveRef.current = dragMove;
  useEffect(() => {
    const cellAt = (x: number, y: number) => (document.elementFromPoint(x, y)?.closest('td[data-cell]') as HTMLElement | null)?.dataset.cell ?? null;
    const end = () => { drag.current = null; setDragFrom(null); setDragOver(null); document.body.style.cursor = ''; };
    function onMove(e: MouseEvent) {
      const d = drag.current;
      if (!d) return;
      if (!(e.buttons & 1)) { end(); return; }
      const over = cellAt(e.clientX, e.clientY);
      if (!d.active) {
        if (Math.abs(e.clientX - d.x) + Math.abs(e.clientY - d.y) < 6 || over === key(d.t, d.b)) return;
        d.active = true;
        setDragFrom(key(d.t, d.b));
        (document.activeElement as HTMLElement | null)?.blur?.();
        document.body.style.cursor = 'grabbing';
      }
      e.preventDefault();
      window.getSelection()?.removeAllRanges();
      setDragOver(over);
    }
    function onUp(e: MouseEvent) {
      const d = drag.current;
      if (!d) return;
      const active = d.active;
      end();
      if (!active) return;
      const over = cellAt(e.clientX, e.clientY);
      if (!over || over === key(d.t, d.b)) return;
      const [t, b] = over.split(':').map(Number);
      void dragMoveRef.current(d.t, d.b, t, b);
    }
    window.addEventListener('mousemove', onMove);
    window.addEventListener('mouseup', onUp);
    return () => { window.removeEventListener('mousemove', onMove); window.removeEventListener('mouseup', onUp); };
  }, []);
  // 動かした・戻したお知らせは少しで消す（エラーは閉じるまで出したまま）
  useEffect(() => {
    if (!moveMsg || moveMsg.error || moveMsg.date !== data.date) return;
    const id = setTimeout(() => setMoveMsg(null), 8000);
    return () => clearTimeout(id);
  }, [moveMsg, data.date]);
  // メニューの付け外し（先に氏名を保存してから送る）
  async function toggleMenuAt(time: number, bed: number, label: string) {
    const k = key(time, bed);
    const before = menus.get(k) ?? [];
    const next = toggleMenu(before, label, menuOptions);
    touchedAt.current.set(k, Date.now());
    setMenus((m) => { const n = new Map(m); if (next.length) n.set(k, next); else n.delete(k); return n; });
    await flush();
    const r = await fetch('/api/admin/cell-menus', { method: 'PUT', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ date: data.date, time, bed, menus: next }) });
    if (!r.ok) {
      setMenus((m) => { const n = new Map(m); if (before.length) n.set(k, before); else n.delete(k); return n; });
      alert((await r.json().catch(() => ({}))).error ?? 'メニューを保存できませんでした');
      return;
    }
    // 2回目・3回目などを付けると、初回を担当したスタッフが担当に入る
    const j = await r.json().catch(() => ({})) as { staff?: string; staffCheck?: boolean };
    if (j.staff) setStaffMap((m) => new Map(m).set(k, j.staff!));
    setStaffCheck((s) => { const n = new Set(s); if (j.staffCheck) n.add(k); else n.delete(k); return n; });
  }
  // 担当者をまとめて付ける・外す（選んだ範囲の、氏名の入ったセル）
  function targetCells(): { time: number; bed: number }[] {
    const out: { time: number; bed: number }[] = [];
    const add = (r: number, c: number) => { const t = rows[r], b = cols[c]; const v = cells.get(key(t, b)) ?? ''; if (v.trim() && !isContinuationText(v)) out.push({ time: t, bed: b }); };
    if (picks.size) { for (const k of picks) { const [t, b] = k.split(':').map(Number); add(rows.indexOf(t), cols.indexOf(b)); } }
    else if (range && rangeSize(range) > 1) { for (let r = range.r0; r <= range.r1; r++) for (let c = range.c0; c <= range.c1; c++) add(r, c); }
    else if (sel) add(rows.indexOf(sel.time), cols.indexOf(sel.bed));
    return out;
  }
  // 選んでいる枠（Ctrl＋クリックで足した枠、または範囲、または 1 つ）
  function selectedSlots(): { time: number; bed: number }[] {
    if (picks.size) return [...picks].map((k) => { const [time, bed] = k.split(':').map(Number); return { time, bed }; });
    if (range && rangeSize(range) > 1) { const o = []; for (let r = range.r0; r <= range.r1; r++) for (let c = range.c0; c <= range.c1; c++) o.push({ time: rows[r], bed: cols[c] }); return o; }
    return sel ? [sel] : [];
  }
  const isBlocked = (t: number, b: number) => (data.blocks ?? []).some((x) => t >= x.start && t < x.end && x.beds.includes(b));
  // 選んだ枠をブロックする・外す（予約の入っている枠・もうブロックしてある枠は飛ばす）
  async function blockSelected(action: 'block' | 'unblock') {
    const list = selectedSlots().filter((c) => !(cells.get(key(c.time, c.bed)) ?? '').trim() && (action === 'block' ? !isBlocked(c.time, c.bed) : isBlocked(c.time, c.bed)));
    if (!list.length) return;
    await flush();
    const r = await fetch('/api/admin/blocks/cells', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ date: data.date, cells: list, action, label: blkLabel }) });
    const j = await r.json().catch(() => ({})) as { count?: number; error?: string };
    setBlkMsg(r.ok ? (action === 'block' ? `🔒 ${j.count ?? list.length} 枠をブロックしました` : `${j.count ?? list.length} 枠のブロックを外しました`) : j.error ?? 'できませんでした');
    setTimeout(() => setBlkMsg(''), 4000);
    if (r.ok) { setPicks(new Set()); setRange(null); setBlkLabel(''); }
    onRefresh();
  }
  // Excel のオートフィルのように、右下の ■ をドラッグして選んだ範囲を広げる
  function startFill(e: React.MouseEvent, r: number, c: number) {
    e.preventDefault(); e.stopPropagation();
    const base = range ?? { r0: r, c0: c, r1: r, c1: c };
    anchor.current = { r: base.r0, c: base.c0 };
    const move = (ev: MouseEvent) => {
      const td = (document.elementFromPoint(ev.clientX, ev.clientY) as HTMLElement | null)?.closest('td[data-cell]') as HTMLElement | null;
      if (!td) return;
      const [t, b] = (td.dataset.cell ?? '').split(':').map(Number);
      const nr = rows.indexOf(t), nc = cols.indexOf(b);
      if (nr < 0 || nc < 0) return;
      setRange({ r0: Math.min(base.r0, nr), c0: Math.min(base.c0, nc), r1: Math.max(base.r1, nr), c1: Math.max(base.c1, nc) });
    };
    const up = () => { document.removeEventListener('mousemove', move); document.removeEventListener('mouseup', up); };
    document.addEventListener('mousemove', move); document.addEventListener('mouseup', up);
  }
  async function setStaffFor(name: string) {
    const list = targetCells();
    if (!list.length) return;
    await flush();
    const before = new Map(staffMap);
    for (const c of list) touchedAt.current.set(key(c.time, c.bed), Date.now());
    setStaffMap((m) => { const n = new Map(m); for (const c of list) { if (name) n.set(key(c.time, c.bed), name); else n.delete(key(c.time, c.bed)); } return n; });
    setStaffCheck((s) => { const n = new Set(s); for (const c of list) n.delete(key(c.time, c.bed)); return n; });
    const r = await fetch('/api/admin/cell-staff', { method: 'PUT', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ date: data.date, cells: list, staff: name }) });
    if (!r.ok) { setStaffMap(before); alert((await r.json().catch(() => ({}))).error ?? '担当を保存できませんでした'); return; }
    setPasteInfo(name ? `${list.length} 件に担当「${name}」を付けました` : `${list.length} 件の担当を外しました`);
  }
  // 新患・再来・新自：氏名の後ろに（初診）（再来）（新自）を付け外しし、下のセルの「上記初診対応」「上記再来対応」も合わせる
  function setKindTag(time: number, bed: number, tag: KindTag) {
    const text = cells.get(key(time, bed)) ?? '';
    const { text: next, cont } = applyKindTag(text, tag);
    const changes = [{ time, bed, text: next }];
    const t2 = time + data.slotMinutes;
    const below = cells.get(key(t2, bed)) ?? '';
    if (rows.includes(t2)) {
      if (cont && (below.trim() === '' || isContinuationText(below))) changes.push({ time: t2, bed, text: cont });
      else if (!cont && isContinuationText(below)) changes.push({ time: t2, bed, text: '' });
    }
    setCellsTracked(changes);
    inputs.current.get(key(time, bed))?.focus();
  }
  // 電話で取った予約：氏名と（初診）などをセルに入れ、電話番号はセルとは別に保存する。電話番号だけ直すときにも使う
  async function savePhoneBooking(time: number, bed: number, v: { kind: PhoneKind; name: string; phone: string }, phoneOnly: boolean): Promise<string | null> {
    if (!phoneOnly) {
      const suffix = { NEW: '（初診）', ACCIDENT: '（新自）', THIRD: '（新三）', REVISIT: '（再来）', RETURN: '' }[v.kind];
      const cont = v.kind === 'REVISIT' ? '上記再来対応' : v.kind === 'RETURN' ? null : '上記初診対応';
      const changes = [{ time, bed, text: `${dropHonorific(v.name)}${suffix}` }];
      const t2 = time + data.slotMinutes;
      if (cont && rows.includes(t2) && !(cells.get(key(t2, bed)) ?? '').trim()) changes.push({ time: t2, bed, text: cont });
      setCellsTracked(changes);
      await flush();
    }
    const r = await fetch('/api/admin/cell-phone', { method: 'PUT', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ date: data.date, time, bed, phone: v.phone }) });
    const j = await r.json().catch(() => ({}));
    onRefresh();
    if (!r.ok) return phoneOnly ? j.error ?? '保存できませんでした' : `予約表には入れましたが、電話番号は保存できませんでした：${j.error ?? ''}（セルの「⋯」→「電話番号を入れる・直す」で入れ直してください）`;
    setPasteInfo(phoneOnly ? `${minToHm(time)} ベッド${bed} の電話番号を${v.phone ? '保存しました' : '外しました'}` : `${minToHm(time)} ベッド${bed} に電話予約「${v.name}」を入れました`);
    return null;
  }
  // 下のセルに「上記初診対応」「上記再来対応」を入れる（手入力の初診・再来用。打ち込まなくてよい）
  function fillBelow(time: number, bed: number, text: string) {
    setMenu(null);
    const t2 = time + data.slotMinutes;
    if (!rows.includes(t2)) { alert('下の時間が予約表にないため入れられません'); return; }
    if ((cells.get(key(t2, bed)) ?? '').trim()) { alert('下のセルにすでに入力があります'); return; }
    setCellsTracked([{ time: t2, bed, text }]);
  }
  // セルをクリックしたら文字を全部選ぶ（そのまま Ctrl+C でコピー、入力すると置き換え）
  const justFocused = useRef(false);
  function deleteCell(time: number, bed: number) {
    setMenu(null);
    const changes = [{ time, bed, text: '' }];
    if (isContinuationText(cells.get(key(time + data.slotMinutes, bed)))) changes.push({ time: time + data.slotMinutes, bed, text: '' });
    setCellsTracked(changes);
    setPasteInfo('削除しました（間違えたときは「元に戻す」）');
  }
  async function restore(id: string) {
    const r = await fetch('/api/admin/cancel', { method: 'DELETE', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id }) });
    if (!r.ok) { alert((await r.json()).error ?? '戻せませんでした'); return; }
    onRefresh();
    // 画面のセルにも即反映
    const c = data.cancels.find((x) => x.id === id);
    if (c) { touchedAt.current.set(key(c.time, c.bed), Date.now()); touchedAt.current.set(key(c.time + data.slotMinutes, c.bed), Date.now()); }
    if (c) setCellsServer((n) => { n.set(key(c.time, c.bed), c.name); if (c.contText) n.set(key(c.time + data.slotMinutes, c.bed), c.contText); });
  }
  async function saveMemo(id: string, memo: string) {
    await fetch('/api/admin/cancel', { method: 'PATCH', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id, memo }) });
  }

  // ---------- 日付設定 ----------
  async function updateDay(patch: Partial<typeof day>) {
    setDay({ ...day, ...patch });
    await fetch('/api/admin/days', { method: 'PUT', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ date: data.date, ...patch }) });
    onRefresh();
  }
  async function saveCapacity(which: 'capacityAm' | 'capacityPm', raw: string) {
    const v = raw.trim() === '' ? null : Math.max(0, Math.min(20, Number(raw)));
    if (v !== null && Number.isNaN(v)) return;
    await updateDay({ [which]: v } as Partial<typeof day>);
  }
  // ---------- 集計 ----------
  const counts = useMemo(() => {
    // 予約／来院の人数に加えて、内訳（初診＝（初診）（初自）（初）、再来＝（再）、自賠＝（初自）または「自賠」「事故」の手入力）を数える
    const c = { rAm: 0, rPm: 0, vAm: 0, vPm: 0, nAm: 0, nPm: 0, reAm: 0, rePm: 0, jAm: 0, jPm: 0, tAm: 0, tPm: 0 };
    for (const [k, v] of cells) {
      if (!isPatientText(v)) continue;
      const time = Number(k.split(':')[0]);
      const a = isAm(data.sessions, time);
      if (a) c.rAm++; else c.rPm++;
      if (visited.has(k)) { if (a) c.vAm++; else c.vPm++; }
      const cat = categorizeCell(v, menus.get(k) ?? []);
      if (cat.isNew) { if (a) c.nAm++; else c.nPm++; }
      if (cat.isRevisit) { if (a) c.reAm++; else c.rePm++; }
      if (cat.isJibai) { if (a) c.jAm++; else c.jPm++; }
      if (cat.isThird) { if (a) c.tAm++; else c.tPm++; }
    }
    return c;
  }, [cells, visited, data.sessions, menus]);

  // メニュー別の人数（午前・午後）
  const menuCounts = useMemo(() => {
    const out = new Map<string, { am: number; pm: number }>();
    for (const [k, list] of menus) {
      if (!isPatientText(cells.get(k))) continue;
      const a = isAm(data.sessions, Number(k.split(':')[0]));
      for (const m of list) { const c = out.get(m) ?? { am: 0, pm: 0 }; if (a) c.am++; else c.pm++; out.set(m, c); }
    }
    for (const m of menuOptions) if (!out.has(m)) out.set(m, { am: 0, pm: 0 });
    const order = (m: string) => { const i = menuOptions.indexOf(m); return i < 0 ? menuOptions.length : i; };
    return [...out.entries()].sort((a, b) => order(a[0]) - order(b[0]));
  }, [menus, cells, data.sessions, menuOptions]);

  // 「未来院」の赤は出さない（予約時刻を過ぎて未チェックの黄色だけで見る）
  const noRed = (st: CellState): CellState => (st === 'noshow' ? 'pending' : st);
  /** セルの色。2枠目は1枠目（同じベッドの1つ前の枠）の状態に合わせる */
  function stateOf(t: number, b: number): CellState {
    const k = key(t, b);
    const text = cells.get(k) ?? '';
    if (!text.trim()) return 'none';
    if (isContinuationText(text)) {
      const pt = t - data.slotMinutes;
      const ptext = cells.get(key(pt, b)) ?? '';
      if (!ptext.trim()) return 'none';
      return noRed(cellState(visited.has(key(pt, b)), pt, nowMin));
    }
    return noRed(cellState(visited.has(k), t, nowMin));
  }
  // 予約表の上は最小限に：メニュー別の人数・枠数とブロックは、ボタンで開いたときだけ出す（開いた状態はこのパソコンに覚える）。色の見かたはいつも出す
  // スマホ：公開・臨時休業・枠数・凡例などは「その日の設定」に畳む
  const [mobSet, setMobSet] = useState(false);
  // 新規・再来ブロックの提案：予約・担当・メニューが変わるたびに知らせる（提案はページの上で確かめる）
  const firstRender = useRef(true);
  useEffect(() => { if (firstRender.current) { firstRender.current = false; return; } onEdited?.(); }, [cells, staffMap, menus]); // eslint-disable-line react-hooks/exhaustive-deps
  const [panels, setPanels] = useState<{ menu: boolean; cap: boolean }>(() => {
    try { const j = JSON.parse(localStorage.getItem('natsume.dayPanels') ?? '{}'); return { menu: !!j.menu, cap: !!j.cap }; } catch { return { menu: false, cap: false }; }
  });
  const togglePanel = (k: 'menu' | 'cap') => setPanels((v) => {
    const n = { ...v, [k]: !v[k] };
    try { localStorage.setItem('natsume.dayPanels', JSON.stringify(n)); } catch { /* 覚えられなくても動く */ }
    return n;
  });
  const panelBtn = (k: 'menu' | 'cap', label: string) => (
    <button type="button" aria-expanded={panels[k]} onClick={() => togglePanel(k)}
      className={`whitespace-nowrap rounded border px-2 py-0.5 text-xs ${panels[k] ? 'border-brand bg-brand-light font-bold text-brand-dark' : 'bg-white text-slate-600 hover:border-slate-400'}`}>{panels[k] ? '▾' : '▸'} {label}</button>
  );
  const shiftLabel: Record<string, string> = { WORK: '〇', OFF: '休', AM_OFF: '前休', PM_OFF: '後休', PAID: '有給', AM_PAID: '前有', PM_PAID: '後有', HELP: 'ヘルプ', AM_HELP: '前ヘルプ', PM_HELP: '後ヘルプ' };

  return (
    <div onClick={(e) => { if (!(e.target as HTMLElement).closest('[data-menu]')) setMenu(null); }}>
      {/* 日付の帯と人数の帯をまとめて上に固定（スクロールしても見える） */}
      <div ref={navRef} className="no-print sticky top-[var(--admin-head-h,0px)] z-20 -mx-2 mb-2 border-b bg-slate-50/95 backdrop-blur max-sm:mx-0 max-sm:mb-1">
      <div className="flex flex-wrap items-center gap-2 px-2 py-1.5 max-sm:flex-nowrap max-sm:gap-1 max-sm:px-0.5 max-sm:py-1 max-sm:text-sm" aria-label="日付の切り替え">
        <button type="button" className="rounded border bg-white px-3 py-1 max-sm:px-2" onClick={() => stepDay(-1)} title="前日">‹<span className="max-sm:hidden"> 前日</span></button>
        <DatePicker value={data.date} today={today} onSelect={(d) => navigate(`/admin/day/${d}`)} className="w-full rounded border bg-white px-2 py-1 tabular-nums max-sm:px-1" />
        <span className="font-bold sm:hidden">（{WEEKDAY_JA[weekdayOf(data.date)]}）</span>
        <button type="button" className="rounded border bg-white px-3 py-1 max-sm:px-2" onClick={() => stepDay(1)} title="翌日"><span className="max-sm:hidden">翌日 </span>›</button>
        <h1 className="whitespace-nowrap text-base font-bold text-slate-800 max-sm:hidden">{formatDateJa(data.date)}</h1>
        <button type="button" className={`rounded px-4 py-1 font-bold max-sm:whitespace-nowrap max-sm:px-2 ${data.date === today ? 'border border-brand bg-brand-light text-brand-dark' : 'bg-brand text-white'}`} onClick={() => navigate(`/admin/day/${today}`)} aria-current={data.date === today ? 'date' : undefined}>本日</button>
        <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={undo} disabled={historyLen === 0} className="rounded border bg-white px-3 py-1 disabled:opacity-40 max-sm:whitespace-nowrap max-sm:px-2" title="この画面で入力・削除・貼り付けしたものを 1 つずつ戻します（Ctrl+Z）">↶<span className="max-sm:hidden"> 元に戻す</span>{historyLen ? `（${historyLen}）` : ''}</button>
        <span className="ml-auto text-xs text-slate-500 max-sm:hidden">
          {saveState === 'saving' ? '保存中…' : saveState === 'saved' ? '保存しました' : saveState === 'error' ? '保存に失敗しました' : '入力すると自動保存されます'}
          <span className="ml-2 hidden text-slate-400 2xl:inline">（30秒ごとに最新の内容に自動更新）</span>
        </span>
        <button type="button" onClick={() => setFindOpen(true)} className="rounded border bg-white px-3 py-1 max-sm:px-2" title="氏名または診察券番号で、いつ予約が入っているかを探します">🔍<span className="max-sm:hidden"> 予約を探す</span></button>
        <a href={`/admin/print/${data.date}`} target="_blank" rel="noreferrer" className="rounded bg-brand px-3 py-1 text-white max-sm:hidden">印刷／PDF</a>
      </div>
      {/* この日の人数：1 行にまとめて高さを取らない（合計を大きく、午前・午後は小さく） */}
      <div className="flex flex-wrap items-stretch gap-1 border-t border-slate-200 px-2 py-1 max-sm:gap-0.5 max-sm:px-0.5" aria-label="この日の人数">
        <Stat label="予約" am={counts.rAm} pm={counts.rPm} />
        <Stat label="来院" am={counts.vAm} pm={counts.vPm} tone="text-green-700" />
        <span className="mx-0.5 w-px self-stretch bg-slate-300 max-sm:hidden" aria-hidden />
        <Stat label="初診" am={counts.nAm} pm={counts.nPm} />
        <Stat label="再来" am={counts.reAm} pm={counts.rePm} />
        <Stat label="自賠" am={counts.jAm} pm={counts.jPm} tone="text-amber-800" />
        <Stat label="新三" am={counts.tAm} pm={counts.tPm} tone="text-amber-800" />
        <span className="mx-0.5 w-px self-stretch bg-slate-300 max-sm:hidden" aria-hidden />
        {/* キャンセルの人数（予約変更＝次回予約が入っている、予約未取得＝次回予約なし） */}
        <div className="flex items-center gap-1.5 rounded border bg-white px-2 py-0.5 text-sm max-sm:px-1 max-sm:text-[11px]" aria-label="キャンセルの人数">
          <span className="font-bold">キャンセル {cancelStat.all}人</span>
          <span className="text-xs text-slate-500 max-sm:hidden">うち</span>
          <span className="rounded bg-violet-100 px-1.5 text-xs text-violet-800 max-sm:px-1 max-sm:text-[10px]" title={cancelStat.same ? `同じ日の中の変更 ${cancelStat.same}人を含みます（名簿には出ません）` : undefined}>予約変更 {cancelStat.changed}人</span>
          <span className="rounded bg-slate-100 px-1.5 text-xs text-slate-700 max-sm:px-1 max-sm:text-[10px]">予約未取得 {cancelStat.none}人</span>
        </div>
      </div>
      </div>

      <button type="button" onClick={() => setMobSet(!mobSet)} aria-expanded={mobSet} className="no-print mb-1 w-full rounded border bg-white px-2 py-1 text-left text-xs text-brand-dark sm:hidden">
        {mobSet ? '▾' : '▸'} その日の設定（{day.closed ? <b className="text-red-700">臨時休業</b> : day.closedPart ? <b className="text-red-700">{day.closedPart === 'AM' ? '午前' : '午後'} 臨時休業</b> : published ? '公開中' : '非公開'}・枠数・凡例）
      </button>
      <div className={mobSet ? '' : 'max-sm:hidden'}>
      <div className="mb-2 flex flex-wrap items-end gap-x-6 gap-y-2">
        {menuOptions.length > 0 && panels.menu && (
          // メニュー別の人数：行は午前・午後・合計で固定（メニューが増えても高さは変わらない）
          <div className="max-w-full overflow-x-auto">
            <table className="text-sm" aria-label="メニュー別の人数">
              <thead><tr className="text-[11px] text-slate-500"><th></th>{menuCounts.map(([m]) => (
                <th key={m} className="whitespace-nowrap px-1.5 text-right font-normal" title={m}><i className="mr-0.5 inline-block min-w-[13px] rounded-sm px-[2px] text-center text-[9px] font-bold not-italic leading-[14px] text-white" style={{ background: menuColor(m, menuOptions) }}>{menuShort(m, menuOptions)}</i>{m.length > 4 ? `${m.slice(0, 4)}…` : m}</th>
              ))}</tr></thead>
              <tbody>
                {(['am', 'pm', 'all'] as const).map((w) => (
                  <tr key={w}><td className="pr-2 text-slate-500">{w === 'am' ? '午前' : w === 'pm' ? '午後' : '合計'}</td>
                    {menuCounts.map(([m, c]) => { const v = w === 'am' ? c.am : w === 'pm' ? c.pm : c.am + c.pm; return <td key={m} className={`px-1.5 text-right tabular-nums ${v ? 'font-bold' : 'text-slate-300'}`}>{v}</td>; })}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        <div className="no-print flex flex-wrap items-center gap-3 text-sm">
          <span className={`rounded px-2 py-0.5 ${published && !day.closed ? 'bg-green-100 text-green-800' : 'bg-slate-200 text-slate-600'}`}>
            顧客サイト：{day.closed ? '臨時休業' : published ? '公開中' : '非公開'}{!day.closed && day.closedPart ? `（${day.closedPart === 'AM' ? '午前' : '午後'} 臨時休業）` : ''}
          </span>
          <label className="flex items-center gap-1"><input type="checkbox" checked={day.published === true} onChange={(e) => updateDay({ published: e.target.checked ? true : null })} />公開する</label>
          <label className="flex items-center gap-1"><input type="checkbox" checked={day.published === false} onChange={(e) => updateDay({ published: e.target.checked ? false : null })} />非公開にする</label>
        </div>
        {/* 臨時休業（終日・午前・午後）。休みにしたら、予約ページ・店舗えらびに出るお知らせの一言を入れてもらう */}
        <div className="no-print flex flex-wrap items-center gap-2 text-sm" role="group" aria-label="臨時休業">
          <span className="font-bold">臨時休業</span>
          {([['none', 'なし'], ['all', '終日'], ['AM', '午前'], ['PM', '午後']] as const).map(([v, l]) => {
            const cur = day.closed ? 'all' : day.closedPart ?? 'none';
            return <button key={v} type="button" aria-pressed={cur === v} onClick={() => cur !== v && updateDay(v === 'all' ? { closed: true, closedPart: null } : { closed: false, closedPart: v === 'none' ? null : v })}
              className={`rounded border px-2 py-0.5 ${cur === v ? (v === 'none' ? 'bg-slate-600 text-white' : 'border-red-600 bg-red-600 font-bold text-white') : 'bg-white'}`}>{l}</button>;
          })}
          {(day.closed || day.closedPart) && (
            <label className="flex flex-wrap items-center gap-1">
              お知らせの一言
              <input key={data.date} defaultValue={day.closedNote ?? ''} autoFocus={!day.closedNote} maxLength={100} placeholder="例）台風のため"
                onBlur={(e) => e.target.value.trim() !== (day.closedNote ?? '') && updateDay({ closedNote: e.target.value.trim() })}
                className={`w-48 rounded border px-2 py-0.5 ${day.closedNote ? '' : 'border-amber-500 ring-2 ring-amber-300'}`} />
              {!day.closedNote && <span className="text-xs font-bold text-amber-700">← 理由を入れてください（予約ページ・店舗えらびのお知らせに出ます）</span>}
            </label>
          )}
        </div>
        <div className="no-print flex flex-wrap items-center gap-1.5">
          {menuOptions.length > 0 && panelBtn('menu', 'メニュー別の人数')}
          {panelBtn('cap', `枠数・ブロック（午前 ${cap.am}・午後 ${cap.pm}${(data.blocks ?? []).length ? `・ブロック ${(data.blocks ?? []).length}件` : ''}）`)}
        </div>
      </div>

      {panels.cap && <div className="no-print mb-3 rounded border bg-white p-3 text-sm">
        <div className="flex flex-wrap items-center gap-x-6 gap-y-2">
          <span className="font-bold">顧客に見える枠数</span>
          <label className="flex items-center gap-1">午前
            <input type="number" min={0} max={20} defaultValue={day.capacityAm ?? ''} placeholder={String(cap.autoAm)} onBlur={(e) => saveCapacity('capacityAm', e.target.value)} className="w-16 rounded border px-2 py-1 text-center" />
            <span className="text-slate-500">枠（シフトから {cap.autoAm}）</span>
          </label>
          <label className="flex items-center gap-1">午後
            <input type="number" min={0} max={20} defaultValue={day.capacityPm ?? ''} placeholder={String(cap.autoPm)} onBlur={(e) => saveCapacity('capacityPm', e.target.value)} className="w-16 rounded border px-2 py-1 text-center" />
            <span className="text-slate-500">枠（シフトから {cap.autoPm}）</span>
          </label>
          <a href={`/admin/shifts?month=${data.date.slice(0, 7)}`} className="text-brand underline">シフト表を開く</a>
        </div>
        <div className="mt-2 text-xs text-slate-600">
          {data.hasStaff ? (
            <>
              <span className="mr-3">午前：{cap.namesAm.length ? cap.namesAm.join('・') : '－'}</span>
              <span className="mr-3">午後：{cap.namesPm.length ? cap.namesPm.join('・') : '－'}</span>
              {data.shiftLabels.filter((x) => x.status !== 'WORK').length > 0 && (
                <span className="text-slate-500">（{data.shiftLabels.filter((x) => x.status !== 'WORK').map((x) => `${x.name}:${shiftLabel[x.status] ?? x.status}`).join('、')}）</span>
              )}
              {data.receptionNames.length > 0 && <span className="ml-3">受付：{data.receptionNames.join('・')}</span>}
              {(cap.firstAm != null || cap.revisitAm != null) && (
                <span className="ml-3 font-bold text-slate-700" title="WEB で同じ時間に受ける新規・再来の上限。シフトに入っている「初回を担当する」「再来を担当する」人数（店舗設定の「WEB で同時に受ける人数」で足し引きした数）。新規と再来を合わせて、初回か再来を担当できる人数まで">
                  WEB の同時上限：{cap.firstAm != null && <>新規 午前{cap.firstAm}・午後{cap.firstPm}</>}{cap.firstAm != null && cap.revisitAm != null && '／'}{cap.revisitAm != null && <>再来 午前{cap.revisitAm}・午後{cap.revisitPm}</>}{cap.eitherAm != null && <>／合わせて 午前{cap.eitherAm}・午後{cap.eitherPm}</>}
                </span>
              )}
            </>
          ) : (
            <span>施術者が登録されていないため既定値を使っています。店舗設定でスタッフを登録し、シフト表を入力すると自動計算されます。</span>
          )}
          <span className="ml-2">空欄＝シフトからの自動計算。数字を入れるとその日だけ上書きします。</span>
        </div>
        <BlockPanel key={data.date} date={data.date} times={rows} slotMinutes={data.slotMinutes} beds={cols} blocks={data.blocks ?? []} kindBlocks={data.kindBlocks ?? []} onRefresh={onRefresh} />
      </div>}

      <div className="no-print mb-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-600">
        {(Object.keys(KIND_COLORS) as (keyof typeof KIND_COLORS)[]).map((kk) => <span key={kk}><i className="mr-1 inline-block h-3 w-3 border align-[-2px]" style={{ background: KIND_COLORS[kk] }} />{KIND_COLOR_NAMES[kk]}</span>)}
        {[...staffColors.entries()].map(([n, c]) => <span key={'s' + n}><i className="mr-1 inline-block h-3 w-3 border align-[-2px]" style={{ background: c }} />{n}（2・3・6・12回目）</span>)}
        {Object.entries(MENU_CELL_COLORS).map(([m, c]) => <span key={m}><i className="mr-1 inline-block h-3 w-3 border align-[-2px]" style={{ background: c }} />{m}</span>)}
        <span><i className="mr-1 inline-block h-3 w-3 border border-l-4 border-l-green-700 align-[-2px]" />来院チェック済み（左に緑の線）</span>
        <span><span className="mr-1 rounded bg-yellow-600 px-1 text-[10px] text-white">未チェック</span>予約時刻を過ぎて未チェック</span>
        <span><span className="mr-1 rounded-sm border border-sky-600 px-[2px] text-[8px] font-bold text-sky-700">WEB</span>WEB予約</span>
        <span><span className="mr-1 rounded-sm bg-orange-600 px-[2px] text-[8px] font-bold text-white">🎁特典</span>キャンペーン（セルを選ぶと内容）</span>
        <span><span className="mr-1 rounded-full border border-brand px-1.5 text-[10px] font-bold text-brand-dark">名前</span>担当</span>
        <span><i className="mr-1 inline-block h-3 w-3 border bg-amber-50 align-[-2px]" />管理側だけの枠</span>
        <span><i className="mr-1 inline-block h-3 w-3 border bg-slate-300 align-[-2px]" />🔒 ブロック中の時間</span>
      </div>
      </div>

      {data.special && (
        <p className="mb-2 rounded border border-amber-300 bg-amber-50 px-3 py-1 text-sm text-amber-900">
          <b>特別営業{data.special.memo ? `：${data.special.memo}` : ''}</b>　{data.special.sessions.map(([a, b]) => `${a}〜${b}`).join('／')}（受付の最後の時刻まで。店舗設定の「特別な営業日」で変えられます）
        </p>
      )}
      {conflictMsg && (
        <p role="alert" className="no-print mb-2 flex items-start gap-2 rounded border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800">
          <span className="flex-1">{conflictMsg}</span>
          <button type="button" onClick={() => setConflictMsg('')} aria-label="閉じる" className="text-red-500">✕</button>
        </p>
      )}
      {dups.length > 0 && (
        <div className="no-print mb-2 rounded border border-amber-400 bg-amber-50 px-3 py-1.5 text-sm text-amber-900" role="alert" aria-label="予約の重複">
          <b>⚠ 同じお名前の予約が重なっています</b>（確かめて対処してください）：
          {dups.map((d) => <span key={d.key} className="ml-2 whitespace-nowrap">{d.name}（{d.places.map((p) => `${minToHm(p.time)} ベッド${p.bed}`).join('・')}）</span>)}
        </div>
      )}
      {pasteInfo && <p className="no-print mb-2 rounded bg-brand-light px-3 py-1 text-xs text-brand-dark">{pasteInfo}</p>}
      {rows.length === 0 ? (
        <p className="rounded border bg-white p-4 text-sm text-slate-600">この日は休診日（定休日・祝日）のため予約表はありません。営業する場合は、店舗設定の営業時間を確認してください。</p>
      ) : (
        <>
        {(() => {
          const sk = sel ? key(sel.time, sel.bed) : '';
          const sText = sel ? cells.get(sk) ?? '' : '';
          const ok = !!sel && sText.trim() !== '' && !isContinuationText(sText);
          const cur = ok ? menus.get(sk) ?? [] : [];
          const tag = ok ? kindTagOf(sText) : null;
          const multi = (!!range && rangeSize(range) > 1) || picks.size > 1;
          // 選んだ枠のブロック（空いた枠をブロック／ブロックしてある枠を外す）
          const slots = selectedSlots().filter((x) => !(cells.get(key(x.time, x.bed)) ?? '').trim());
          const canBlock = slots.filter((x) => !isBlocked(x.time, x.bed)).length;
          const canUnblock = slots.filter((x) => isBlocked(x.time, x.bed)).length;
          const blockCtl = (canBlock > 0 || canUnblock > 0 || blkMsg) && (
            <span className="inline-flex flex-wrap items-center gap-1" role="group" aria-label="選んだ枠のブロック">
              {canBlock > 0 && <>
                <input value={blkLabel} onChange={(e) => setBlkLabel(e.target.value)} maxLength={30} placeholder="理由（任意）例：打合せ" aria-label="ブロックの理由" className="w-36 rounded border px-1.5 py-0.5 text-xs" />
                <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => void blockSelected('block')} className="rounded bg-slate-700 px-2 py-0.5 text-xs font-bold text-white">🔒 {canBlock} 枠をブロック</button>
              </>}
              {canUnblock > 0 && <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => void blockSelected('unblock')} className="rounded border-2 border-slate-500 bg-white px-2 py-0.5 text-xs font-bold text-slate-700">ブロックを外す（{canUnblock} 枠）</button>}
              {blkMsg && <span className="text-xs font-bold text-slate-700" role="status">{blkMsg}</span>}
            </span>
          );
          const curStaff = ok && !multi ? staffMap.get(sk) ?? '' : '';
          // 担当は 2 行目に分けて出す
          // 段は選んでいなくても出しておく（セルを押したときに予約表が下にずれないように）
          const staffBtns = staffOptions.length > 0 && (
            <div className="flex min-h-[26px] flex-wrap items-center gap-1.5 border-t pt-1" role="group" aria-label="担当">
              <span className="mr-1 w-14 flex-none whitespace-nowrap text-xs font-bold text-slate-600">担当</span>
              {!(ok || multi) ? <span className="text-xs text-slate-400">名前の入ったセルを選ぶと付けられます</span> : <>
              {staffOptions.map((n) => (
                <button key={n} type="button" aria-pressed={curStaff === n} onMouseDown={(e) => e.preventDefault()} onClick={() => setStaffFor(n)}
                  className={`rounded-full border-2 px-2 py-0.5 text-xs font-bold ${curStaff === n ? 'border-brand bg-brand text-white' : 'border-brand/40 bg-white text-brand-dark hover:border-brand'}`}>{n}</button>
              ))}
              <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => setStaffFor('')} className="rounded-full border px-2 py-0.5 text-xs text-slate-500 hover:border-slate-400">担当を外す</button>
              </>}
            </div>
          );
          return (
            // スマホ：名前の入ったセルを押したときだけ、画面の下に出す
            <div style={{ ['--nav-h' as string]: `${navH}px` }} className={`no-print sticky top-[calc(var(--admin-head-h,0px)+var(--nav-h))] z-10 mb-1 flex flex-col gap-1 rounded border bg-white/95 px-2 py-1 text-sm shadow-sm backdrop-blur max-sm:fixed max-sm:inset-x-0 max-sm:bottom-0 max-sm:top-auto max-sm:z-30 max-sm:mb-0 max-sm:rounded-none max-sm:border-x-0 max-sm:bg-white max-sm:pb-2 max-sm:shadow-[0_-4px_12px_rgba(0,0,0,0.15)] ${ok || multi ? '' : 'max-sm:hidden'}`} role="group" aria-label="予約のメニュー">
            <div className="flex min-h-[30px] flex-wrap items-center gap-1.5">
              <span className="mr-1 w-14 flex-none whitespace-nowrap text-xs font-bold text-slate-600">メニュー</span>
              <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => { (document.activeElement as HTMLElement | null)?.blur(); setSel(null); setRange(null); }} className="order-last ml-auto rounded border px-2 py-0.5 text-xs sm:hidden">✕ 閉じる</button>
              {multi ? (
                <>
                  <span className="mr-1 text-xs text-slate-600"><b className="text-slate-800">{selectedSlots().length} 枠</b>選択中{targetCells().length > 0 && <>（名前の入った {targetCells().length} 件は、下の担当を押すとまとめて付けられます）</>}</span>
                  {blockCtl}
                </>
              ) : ok ? (
                <>
                  <span className="mr-1 max-w-[16rem] truncate text-xs text-slate-600">{minToHm(sel!.time)} ベッド{sel!.bed}　<b className="text-slate-800">{sText}</b></span>
                  {KIND_TAGS.map((kt) => (
                    <button key={kt.tag} type="button" aria-pressed={tag === kt.tag} onMouseDown={(e) => e.preventDefault()} onClick={() => setKindTag(sel!.time, sel!.bed, kt.tag)}
                      title={`氏名の後ろに${kt.suffix}を付けます（もう一度押すと外れます）。下のセルに「${kt.cont}」も入ります`}
                      className={`rounded border-2 px-2 py-0.5 text-xs font-bold ${tag === kt.tag ? 'border-transparent text-slate-900' : 'border-slate-200 bg-white text-slate-700 hover:border-slate-400'}`}
                      style={tag === kt.tag ? { background: kt.color } : undefined}>{kt.tag}</button>
                  ))}
                  <span className="mx-0.5 h-5 w-px bg-slate-300" aria-hidden="true" />
                  {menuOnly.map((m) => {
                    const on = cur.includes(m);
                    return (
                      <button key={m} type="button" aria-pressed={on} onMouseDown={(e) => e.preventDefault()} onClick={() => toggleMenuAt(sel!.time, sel!.bed, m)}
                        className={`rounded border-2 px-2 py-0.5 text-xs font-bold ${on ? 'border-transparent text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-slate-400'}`}
                        style={on ? { background: menuColor(m, menuOptions) } : undefined}>{m}</button>
                    );
                  })}
                </>
              ) : (
                <>
                  {sel && !multi && !sText.trim() && (
                    <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => setPhoneDlg({ time: sel.time, bed: sel.bed })}
                      className="rounded border-2 border-brand bg-white px-2 py-0.5 text-xs font-bold text-brand-dark hover:bg-brand-light">📞 {minToHm(sel.time)} ベッド{sel.bed} に電話予約を入れる</button>
                  )}
                  {sel && !multi && !sText.trim() && blockCtl}
                  <span className="text-xs text-slate-500">名前の入ったセルをクリックすると、ここで新患・再来・新自・新三・メニュー・物販・担当を付けられます{sel && !sText.trim() ? '。空いたセルでは電話予約（氏名・電話番号）を入れられます' : ''}</span>
                </>
              )}
            </div>
            {(() => {
              // WEB 予約のキャンペーン：会計をまちがえないよう、予約したときの内容と店舗向けメモを出す
              const c = ok && !multi ? webInfo.get(sk)?.campaign : null;
              if (!c) return null;
              return (
                <div className="rounded border border-orange-300 bg-orange-50 px-2 py-1 text-xs leading-relaxed" role="note" aria-label="この予約のキャンペーン">
                  <b className="text-orange-900">🎁 {c.route}特典：{c.name}</b>
                  {c.insurance.length > 0 && <span className="ml-2 text-slate-700">保険の自己負担の目安（{c.insurance.map((r) => `${r.label} ${r.amount.toLocaleString()}円`).join('／')}）</span>}
                  {c.description && <span className="block whitespace-pre-line text-slate-700">{c.description}</span>}
                  {c.memo && <span className="block font-bold text-orange-800">店舗向け：{c.memo}</span>}
                  <span className="block text-[10.5px] text-slate-500">予約したときの内容です（あとで本部が設定を変えても、この予約はこのままです）</span>
                </div>
              );
            })()}
            {goodsOptions.length > 0 && (
              <div className="flex min-h-[26px] flex-wrap items-center gap-1.5 border-t pt-1" role="group" aria-label="物販">
                <span className="mr-1 w-14 flex-none whitespace-nowrap text-xs font-bold text-slate-600">物販</span>
                {!ok || multi ? <span className="text-xs text-slate-400">{multi ? '物販は 1 件ずつ付けます' : '名前の入ったセルを選ぶと付けられます'}</span> : goodsOptions.map((m) => {
                  const on = cur.includes(m);
                  return (
                    <button key={m} type="button" aria-pressed={on} onMouseDown={(e) => e.preventDefault()} onClick={() => toggleMenuAt(sel!.time, sel!.bed, m)}
                      className={`rounded border-2 px-2 py-0.5 text-xs font-bold ${on ? 'border-transparent text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-slate-400'}`}
                      style={on ? { background: menuColor(m, menuOptions) } : undefined}>{m}</button>
                  );
                })}
              </div>
            )}
            {staffBtns}
            </div>
          );
        })()}
        <div className="overflow-x-auto rounded border bg-white">
          <table id="grid" className="w-full border-collapse text-sm" style={{ ['--beds' as string]: cols.length }}>
            {/* 列の幅：時間の列は固定、ベッドの列は同じ幅（入力しても広がらない） */}
            <colgroup><col className="w-[4.5rem] max-sm:w-8" />{cols.map((b) => <col key={b} />)}</colgroup>
            <thead>
              {(() => {
                const lo = Math.min(cap.am, cap.pm), hi = Math.max(cap.am, cap.pm), n = cols.length;
                const groups: { span: number; label: string; cls: string }[] = [];
                if (lo > 0) groups.push({ span: Math.min(lo, n), label: `予約サイトに表示（午前 ${cap.am} 枠／午後 ${cap.pm} 枠）`, cls: 'bg-green-50 text-green-800' });
                if (hi > lo && lo < n) groups.push({ span: Math.min(hi, n) - lo, label: cap.am > cap.pm ? '午前のみ表示' : '午後のみ表示', cls: 'bg-amber-50 text-amber-800' });
                if (hi < n) groups.push({ span: n - hi, label: '予約サイトに非表示（管理側のみ入力可）', cls: 'bg-slate-100 text-slate-500' });
                return (
                  <tr className="text-[11px] max-sm:text-[9px]">
                    <th className="border bg-slate-50" />
                    {groups.map((g, i) => <th key={i} colSpan={g.span} className={`border px-1 py-0.5 font-normal ${g.cls}`}><span className="max-sm:hidden">{g.label}</span><span className="sm:hidden">{g.label.startsWith('予約サイトに表示') ? 'WEBに表示' : g.label.startsWith('予約サイトに非表示') ? 'WEBに非表示' : g.label}</span></th>)}
                  </tr>
                );
              })()}
              <tr className="bg-slate-100">
                <th className="border px-1 py-1 max-sm:text-[9px]">時間</th>
                {/* スマホでは「ベッド」を外して番号だけ（8 ベッドまで画面の幅に収める） */}
                {cols.map((b) => <th key={b} className={`border px-1 py-1 max-sm:px-0 max-sm:text-[10px] ${b > Math.max(cap.am, cap.pm) ? 'bg-slate-100 text-slate-500' : ''}`}><span className="max-sm:hidden">ベッド</span>{b}</th>)}
              </tr>
            </thead>
            <tbody>
              {rows.map((t, r) => {
                const isPmStart = r > 0 && am(rows[r - 1]) && !am(t);
                const adminOnly = !customerSet.has(t);
                const blk = (data.blocks ?? []).filter((b) => t >= b.start && t < b.end);
                const kblks = (data.kindBlocks ?? []).filter((b) => t >= b.start && t < b.end);
                const kblk = kblks.find((b) => !b.beds || b.beds.length >= cols.length) ?? kblks[0];
                return (
                  <tr key={t} className={isPmStart ? 'border-t-4 border-t-slate-300' : ''}>
                    <td className={`whitespace-nowrap border px-1 text-center font-mono max-sm:px-0 max-sm:text-[9px] ${blk.length ? 'bg-slate-300 text-slate-800' : adminOnly ? 'bg-amber-50 text-amber-800' : 'bg-slate-50'}`}
                      title={blk.length ? `ブロック中：${blk.map((b) => `${b.label || '（内容なし）'} ${blockBedsText(b.beds, cols)}`).join('、')}` : adminOnly ? '管理側のみの枠（顧客は予約できません）' : undefined}>
                      {blk.length > 0 && <span className="no-print mr-0.5 text-[10px]">🔒</span>}{minToHm(t)}
                      {kblk && <span className="no-print ml-0.5 rounded bg-amber-400 px-0.5 font-sans text-[9px] font-bold text-white max-sm:hidden" title={kblks.map((x) => `WEB の${kindStopText(x.kinds)}を止めています（${blockBedsText(x.beds ?? cols, cols)}）${x.label ? ` ${x.label}` : ''}`).join('、')}>{kindStopShort(kblk.kinds)}</span>}
                    </td>
                    {cols.map((b, c) => {
                      const k = key(t, b);
                      const text = cells.get(k) ?? '';
                      const web = webInfo.get(k);
                      const cont = isContinuationText(text);
                      const st = stateOf(t, b);
                      const bBlock = blk.find((x) => x.beds.includes(b));
                      const kBed = kblks.find((x) => x.beds && x.beds.length < cols.length && x.beds.includes(b)); // ベッドを選んで WEB の受付を止めている
                      const hasName = text.trim() !== '' && !cont;
                      const cellMenus = hasName ? menus.get(k) ?? [] : [];
                      // セルの色：初診・再来・新自 → 回数（2・3・6回目）。2 枠目は 1 枠目に合わせる
                      const pk = key(t - data.slotMinutes, b);
                      const color = !text.trim() ? null : cont ? cellColor(cells.get(pk) ?? '', menus.get(pk) ?? [], staffMap.get(pk) ?? '', staffColors) : cellColor(text, cellMenus, staffMap.get(k) ?? '', staffColors);
                      const bg = color ? '' : bBlock && !text ? 'bg-slate-300' : b > capacityAt(t) ? 'bg-slate-50' : adminOnly ? 'bg-amber-50/40' : '';
                      const staffName = hasName ? staffMap.get(k) ?? '' : '';
                      const needCheck = hasName && !staffName && staffCheck.has(k);
                      const isSel = !!sel && sel.time === t && sel.bed === b && hasName;
                      const ranged = inRange(r, c) || picks.has(k);
                      // 右下の ■（オートフィルのように広げる）：範囲の右下、または 1 つだけ選んだセル
                      const fillHere = picks.size === 0 && (range && rangeSize(range) > 1 ? r === range.r1 && c === range.c1 : !!sel && sel.time === t && sel.bed === b);
                      return (
                        <td key={b} data-cell={k} className={`grid-cell border p-0 ${dragFrom === k ? 'opacity-40' : ''} ${dragOver === k && dragFrom && dragOver !== dragFrom ? (text.trim() && !(dragFrom && isOwnTwo(dragFrom, k)) ? 'outline-dashed outline-2 -outline-offset-2 outline-red-500' : 'outline-dashed outline-2 -outline-offset-2 outline-sky-600 !bg-sky-100') : ''} ${ranged ? 'bg-indigo-100' : bg} ${color?.dark && !ranged ? 'dark-cell' : ''} ${isSel || ranged ? 'outline outline-2 -outline-offset-2 outline-brand' : ''} ${st === 'visited' ? 'shadow-[inset_4px_0_0_#15803d]' : ''}`}
                          style={color && !ranged ? { background: color.bg } : undefined}
                          title={web ? `WEB予約（${KIND_JA[web.kind] ?? web.kind}）${web.no ? ` 予約番号:${web.no}` : ''}${web.cardNo ? ` 診察券:${web.cardNo}` : ''}${web.group?.leader ? `　お連れ様：${web.group.leader}` : web.group?.others.length ? `　お連れ様あり（${web.group.others.map((o) => o.name).join('・')}）` : ''}` : undefined}>
                          <div className={`relative flex items-center ${hasName ? 'has-check pr-4 max-sm:pr-2' : ''}`}>
                            {hasName && (
                              <button type="button" tabIndex={-1} onClick={() => toggleVisit(t, b)} aria-label={visited.has(k) ? '来院チェックを外す' : '来院チェック'}
                                className={`no-print ml-0.5 flex h-4 w-4 flex-none items-center justify-center rounded-sm border text-[11px] max-sm:absolute max-sm:left-px max-sm:top-[3px] max-sm:z-[1] max-sm:ml-0 max-sm:h-2.5 max-sm:w-2.5 max-sm:text-[7px] ${visited.has(k) ? 'border-green-700 bg-green-700 text-white' : 'border-slate-400 bg-white text-transparent hover:text-slate-300'}`}>✓</button>
                            )}
                            {web && hasName && <span className="ml-0.5 min-w-0 shrink truncate rounded-sm border border-sky-600 bg-white px-[2px] text-[8px] font-bold leading-[12px] text-sky-700 max-sm:hidden" title="WEB予約">WEB</span>}
                            {web?.group && !web.group.leader && hasName && <span className="ml-0.5 flex-none rounded-sm bg-sky-600 px-[2px] text-[8px] font-bold leading-[12px] text-white" title={`お連れ様：${web.group.others.map((o) => o.name).join('・')}`} aria-label="お連れ様あり">👥</span>}
                            {web?.campaign && hasName && <span className="ml-0.5 min-w-0 shrink truncate rounded-sm bg-orange-600 px-[2px] text-[8px] font-bold leading-[12px] text-white" title={`${web.campaign.route}特典：${web.campaign.name}（セルを選ぶと上に内容が出ます）`} aria-label={`キャンペーンの予約：${web.campaign.name}`}>🎁<span className="max-sm:hidden">特典</span></span>}
                            {cellMenus.length > 0 && (
                              <span className="ml-0.5 flex min-w-0 shrink gap-px overflow-hidden max-sm:hidden" title={`メニュー：${cellMenus.join('・')}`} aria-label={`メニュー：${cellMenus.join('・')}`}>
                                {cellMenus.map((m) => <i key={m} className="min-w-[13px] flex-none whitespace-nowrap rounded-sm px-[2px] text-center text-[9px] font-bold not-italic leading-[14px] text-white" style={{ background: menuColor(m, menuOptions) }}>{menuShort(m, menuOptions)}</i>)}
                              </span>
                            )}
                            <input
                              ref={(el) => { if (el) inputs.current.set(k, el); else inputs.current.delete(k); }}
                              value={text}
                              onChange={(e) => onCellInput(t, b, e.target.value)}
                              onKeyDown={(e) => onKeyDown(e, r, c)}
                              onPaste={(e) => onPaste(e, r, c)}
                              onCopy={(e) => onCopyCut(e, false)}
                              onCut={(e) => onCopyCut(e, true)}
                              // ブラウザの「選んだ文字のドラッグ＆ドロップ」は使わない（文字だけが動いて予約変更にならないため）
                              onDragStart={(e) => e.preventDefault()}
                              onDrop={(e) => e.preventDefault()}
                              onMouseDown={(e) => {
                                // Ctrl＋クリック：離れたセルを 1 つずつ足す（もう一度押すと外す）
                                if ((e.ctrlKey || e.metaKey) && !e.shiftKey) {
                                  e.preventDefault();
                                  setPicks((prev) => {
                                    const n = new Set(prev);
                                    if (n.size === 0) {
                                      if (range && rangeSize(range) > 1) { for (let rr = range.r0; rr <= range.r1; rr++) for (let cc = range.c0; cc <= range.c1; cc++) n.add(key(rows[rr], cols[cc])); }
                                      else if (sel) n.add(key(sel.time, sel.bed));
                                    }
                                    if (n.has(k)) n.delete(k); else n.add(k);
                                    return n;
                                  });
                                  setRange(null);
                                  if (!sel) setSel({ time: t, bed: b });
                                  return;
                                }
                                // Shift＋クリック：最初に押したセルからここまでをまとめて選ぶ
                                if (e.shiftKey && anchor.current) {
                                  e.preventDefault();
                                  const a = anchor.current;
                                  setRange({ r0: Math.min(a.r, r), c0: Math.min(a.c, c), r1: Math.max(a.r, r), c1: Math.max(a.c, c) });
                                } else if (e.button === 0 && hasName) {
                                  // 押したまま別のセルへ動かすと、予約の移動になる
                                  drag.current = { t, b, x: e.clientX, y: e.clientY, active: false };
                                }
                              }}
                              onBlur={(e) => {
                                // 予測変換で付いた「様」は外す（山田太郎様 → 山田太郎）
                                let val = e.currentTarget.value;
                                const plain = dropHonorific(val);
                                if (plain !== val) { setCell(t, b, plain); val = plain; }
                                const snap = focusSnap.current;
                                if (snap && snap.k === k && snap.val !== val) pushHistory([{ k, before: snap.val, after: val }]);
                                focusSnap.current = null;
                                setEditingKey(null);
                                void flush();
                                applyPending(k);
                              }}
                              onFocus={(e) => {
                                e.currentTarget.select(); justFocused.current = true; setSel({ time: t, bed: b });
                                focusSnap.current = { k, val: e.currentTarget.value };
                                setEditingKey(k);
                                if (extending.current) extending.current = false; else { anchor.current = { r, c }; setRange(null); if (picks.size) setPicks(new Set()); }
                              }}
                              onMouseUp={(e) => { if (justFocused.current) { e.preventDefault(); justFocused.current = false; } }}
                              placeholder={bBlock ? `🔒${bBlock.label || 'ブロック'}` : kBed ? `${kindStopShort(kBed.kinds)}${kBed.label ? ` ${kBed.label}` : ''}` : undefined}
                              className={`min-w-0 flex-1 sm:min-w-[3rem] ${bBlock ? 'placeholder:text-slate-600' : ''}`}
                            />
                            {fillHere && <span aria-label="選んだ範囲を広げる" title="ドラッグすると、選ぶ範囲を広げられます（Excel のオートフィルと同じ）" onMouseDown={(e) => startFill(e, r, c)}
                              className="no-print absolute -bottom-[4px] -right-[4px] z-[4] h-[8px] w-[8px] cursor-crosshair border border-white bg-brand max-sm:hidden" />}
                            {/* スマホ：入力欄は 1 行で切れるので、氏名は 2 行に折り返して見せる（入力中は消える）。（再）（初診）などの印はセルの色で分かるので外す */}
                            {text && <span aria-hidden className={`cell-label ${hasName ? 'with-check' : ''}`}>{hasName ? text.replace(/[（(][^（()）]*[）)]\s*$/, '') || text : text}</span>}
                            {hasName && st === 'pending' && <span className="no-print pointer-events-none min-w-0 shrink truncate rounded bg-yellow-600 max-sm:hidden px-1 text-[10px] leading-4 text-white">未チェック</span>}
                            {staffName && <span className="ml-0.5 min-w-0 shrink truncate rounded-full border border-brand max-sm:hidden bg-white px-1.5 text-[10px] font-bold leading-4 text-brand-dark" title={`担当：${staffName}`}>{staffName}</span>}
                            {needCheck && <span className="no-print ml-0.5 min-w-0 shrink truncate rounded bg-amber-500 max-sm:hidden px-1 text-[10px] font-bold leading-4 text-white" title="同じ名前の初回の患者様が複数いるため、担当を自動で付けられませんでした">担当を確認</span>}
                            {hasName && (
                              <button type="button" tabIndex={-1} onClick={(e) => { e.stopPropagation(); setMenu(menu === k ? null : k); }} aria-label="メニュー"
                                className="no-print absolute right-0 top-0 h-full w-4 text-xs text-slate-400 hover:text-slate-700 max-sm:w-2 max-sm:text-[8px]">⋯</button>
                            )}
                            {numHint?.k === k && (
                              <div className={`no-print absolute left-0 top-full z-30 whitespace-nowrap rounded border px-2 py-0.5 text-xs shadow ${numHint.name ? 'border-brand bg-white text-slate-800' : 'border-amber-400 bg-amber-50 text-amber-900'}`} role="status">
                                {numHint.name ? <>{numHint.no} → <b>{numHint.name}</b>　Enter で入れる</> : <>{numHint.no} は患者一覧にありません</>}
                              </div>
                            )}
                            {menu === k && (
                              <div data-menu className="absolute right-0 top-full z-20 min-w-[200px] rounded border bg-white py-1 text-left text-sm shadow-lg">
                                <button type="button" className="block w-full px-3 py-1.5 text-left hover:bg-brand-light" onClick={() => { setMenu(null); toggleVisit(t, b); }}>{visited.has(k) ? '来院チェックを外す' : '✓ 来院'}</button>
                                {!(cells.get(key(t + data.slotMinutes, b)) ?? '').trim() && rows.includes(t + data.slotMinutes) && (
                                  <>
                                    <button type="button" className="block w-full px-3 py-1.5 text-left hover:bg-brand-light" onClick={() => fillBelow(t, b, '上記初診対応')}>下のセルに「上記初診対応」</button>
                                    <button type="button" className="block w-full px-3 py-1.5 text-left hover:bg-brand-light" onClick={() => fillBelow(t, b, '上記再来対応')}>下のセルに「上記再来対応」</button>
                                  </>
                                )}
                                {web && <button type="button" className="block w-full px-3 py-1.5 text-left hover:bg-brand-light" onClick={async () => { setMenu(null); const p = await revealPhone(`res=${encodeURIComponent(web.id)}`); if (p) setCallDlg({ name: text, no: web.no ?? '', time: t, phone: p }); }}>📞 電話番号を見る（来院がないときの連絡）</button>}
                                {!web && <button type="button" className="block w-full px-3 py-1.5 text-left hover:bg-brand-light" onClick={async () => { setMenu(null); const cur = phoneInfo.get(k) ? await revealPhone(`date=${data.date}&time=${t}&bed=${b}`) : ''; if (cur === null) return; setPhoneDlg({ time: t, bed: b, phoneOnly: { name: text, phone: cur } }); }}>📞 電話番号を入れる・直す</button>}
                                <div className="my-1 border-t" />
                                <button type="button" className="block w-full px-3 py-1.5 text-left font-bold hover:bg-brand-light" onClick={() => openChange(t, b)}>キャンセル・予約変更…</button>
                                <div className="my-1 border-t" />
                                <button type="button" className="block w-full px-3 py-1.5 text-left text-red-700 hover:bg-red-50" onClick={() => deleteCell(t, b)}>削除（入力ミス・名簿に残さない）</button>
                              </div>
                            )}
                          </div>
                          {web && hasName && (web.no || web.group?.leader) && (
                            <div className="no-print px-1 pb-0.5 text-[7px] leading-none tabular-nums text-slate-500" title="予約番号（受付で患者様に確かめる番号）">{web.no && <span aria-label={`予約番号 ${web.no}`}>{web.no}</span>}{web.group?.leader && <span className="ml-1 font-bold text-sky-700" aria-label={`お連れ様：${web.group.leader}`}>お連れ様：{web.group.leader}</span>}</div>
                          )}
                          {!web && hasName && phoneInfo.get(k) && (
                            <div className="no-print px-1 pb-0.5 text-[7px] leading-none tabular-nums text-slate-500" title="電話予約の電話番号の下 4 桁（全部は右クリックの「電話番号を入れる・直す」で。印刷には出ません）">📞{phoneInfo.get(k)}</div>
                          )}
                        </td>
                      );
                    })}
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
        </>
      )}

      <h2 className="mt-4 flex items-center gap-2 text-base font-bold">キャンセル・変更名簿 <span className="text-xs font-normal text-slate-500">この日にキャンセル・予約変更になった予約。セルからは外れているので枠は空いています。</span></h2>
      <div className="mt-1 overflow-x-auto rounded border bg-white">
        <table className="w-full text-sm">
          <thead><tr className="bg-slate-100 text-left text-xs"><th className="px-2 py-1">時刻</th><th className="px-2 py-1">ベッド</th><th className="px-2 py-1">氏名</th><th className="px-2 py-1">区分</th><th className="px-2 py-1">種別</th><th className="px-2 py-1">登録</th><th className="px-2 py-1">次回予約</th><th className="px-2 py-1">メモ</th><th className="no-print"></th></tr></thead>
          <tbody>
            {data.cancels.map((c) => (
              <tr key={c.id} className="border-t">
                <td className="px-2 py-1 font-mono">{minToHm(c.time)}</td>
                <td className="px-2 py-1 text-center">{c.bed}</td>
                <td className="px-2 py-1">{c.name}</td>
                <td className="px-2 py-1"><span className={`rounded px-1.5 text-xs ${CANCEL_KIND_CLASS[c.kind] ?? ''}`}>{CANCEL_KIND_JA[c.kind] ?? c.kind}</span></td>
                <td className="px-2 py-1 text-xs">{c.source === 'WEB' ? 'WEB予約' : '電話・窓口'}</td>
                <td className="px-2 py-1 text-xs text-slate-500">{c.createdAt} {c.byCode}</td>
                <td className="whitespace-nowrap px-2 py-1">{c.kind === 'CHANGE'
                  ? (c.nextDate && c.nextDate !== data.date ? <button type="button" className="text-xs text-violet-800 underline" onClick={() => navigate(`/admin/day/${c.nextDate}`)}>→ {changeTargetText(c.nextDate, c.nextTime)}</button> : <span className="text-xs text-violet-800">→ {changeTargetText(c.nextDate, c.nextTime)}</span>)
                  : <NextDateInput key={c.id + (c.nextDate ?? '')} id={c.id} value={c.nextDate} onSaved={(v) => setNextDates((m) => new Map(m).set(c.id, v))} />}</td>
                <td className="px-2 py-1"><input defaultValue={c.memo ?? ''} onBlur={(e) => e.target.value !== (c.memo ?? '') && saveMemo(c.id, e.target.value)} placeholder="メモ" className="w-full rounded border px-1 text-xs" /></td>
                <td className="no-print px-2 py-1 text-right">{c.kind !== 'CHANGE' && <button type="button" onClick={() => restore(c.id)} className="text-xs text-brand underline">予約表に戻す</button>}</td>
              </tr>
            ))}
            {data.cancels.length === 0 && <tr><td colSpan={9} className="px-2 py-2 text-xs text-slate-400">キャンセル・変更はありません</td></tr>}
          </tbody>
        </table>
      </div>

      {callDlg && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/30 p-4" onClick={() => setCallDlg(null)}>
          <div role="dialog" aria-label="WEB予約の方への連絡" className="w-full max-w-xs rounded-xl bg-white p-4 shadow-xl" onClick={(e) => e.stopPropagation()}>
            <p className="text-sm font-bold">{minToHm(callDlg.time)}　{callDlg.name} 様　{callDlg.no}</p>
            <a href={`tel:${callDlg.phone.replace(/[^\d+]/g, '')}`} className="mt-3 block rounded-lg bg-brand py-3 text-center text-lg font-bold tabular-nums text-white">📞 {callDlg.phone}</a>
            <p className="mt-2 text-[11px] text-slate-500">電話番号を出したことは記録されます。メモや紙に書き写さないでください。</p>
            <button type="button" className="mt-3 w-full rounded border py-1.5 text-sm" onClick={() => setCallDlg(null)}>閉じる</button>
          </div>
        </div>
      )}
      {phoneDlg && (
        <PhoneBookingDialog date={data.date} time={phoneDlg.time} bed={phoneDlg.bed} phoneOnly={phoneDlg.phoneOnly}
          belowFree={rows.includes(phoneDlg.time + data.slotMinutes) && !(cells.get(key(phoneDlg.time + data.slotMinutes, phoneDlg.bed)) ?? '').trim()}
          onSubmit={(v) => savePhoneBooking(phoneDlg.time, phoneDlg.bed, v, !!phoneDlg.phoneOnly)} onClose={() => setPhoneDlg(null)} />
      )}
      {findOpen && <FindDialog onClose={() => setFindOpen(false)} />}
      {changeDlg && <ChangeDialog from={changeDlg} onClose={() => setChangeDlg(null)} onMoved={moved} onCancelled={cancelled} />}
      {moveMsg && (
        <div role={moveMsg.error ? 'alert' : 'status'} className={`no-print fixed bottom-4 left-1/2 z-40 flex max-w-[90vw] -translate-x-1/2 items-center gap-3 rounded-lg px-4 py-2 text-sm text-white shadow-lg ${moveMsg.error ? 'bg-red-700' : 'bg-slate-900'}`}>
          {moveMsg.text}
          {moveMsg.undo && historyLen > 0 && <button type="button" onClick={() => { setMoveMsg(null); undo(); }} className="whitespace-nowrap rounded bg-white/20 px-2 py-0.5">↶ 元に戻す</button>}
          {moveMsg.date !== data.date && <button type="button" onClick={() => { setMoveMsg(null); navigate(`/admin/day/${moveMsg.date}`); }} className="rounded bg-white/20 px-2 py-0.5 underline">変更先の日を開く</button>}
          <button type="button" onClick={() => setMoveMsg(null)} aria-label="閉じる" className="text-white/70">✕</button>
        </div>
      )}

      <CellLogPanel date={data.date} isEmpty={(time, bed) => !(cells.get(key(time, bed)) ?? '').trim()} onRestore={(time, bed, text) => { setCellsTracked([{ time, bed, text }]); setPasteInfo(`${minToHm(time)} ベッド${bed} に「${text}」を戻しました`); }} />

      <div className="mt-3">
        <label className="block text-sm text-slate-600">メモ（電話・とびこみ など）
          <textarea defaultValue={day.memo} onBlur={(e) => e.target.value !== day.memo && updateDay({ memo: e.target.value })} rows={3} className="mt-1 w-full rounded border px-2 py-1 text-sm" />
        </label>
      </div>
      <p className="no-print mt-2 text-xs text-slate-500">
        セルに氏名を入力すると自動保存されます。Excel／スプレッドシートからの貼り付けは、<b>時間の列を含めて</b>（例：B7:L36）コピーし、9:00 のベッド1 のセルで Ctrl+V。
        時刻で行を合わせ、結合セル（2列で1ベッド）は自動で1列にまとめます。矢印キー／Enter／Tab で移動。
        氏名の左の □ で来院チェック、右の「⋯」でキャンセル・予約変更や削除。Shift＋クリック（または Shift＋矢印）で複数のセルを選んで Ctrl+C／Ctrl+X／Delete、貼り付けは左上のセルで Ctrl+V。間違えたら「↶ 元に戻す」（Ctrl+Z）。初診の 2 枠目「上記初診対応」、再来の「上記再来対応」は 1 枠目と同じ色になり、人数には数えません。初診・再来は「山田 初診」「山田 再来」のように括弧なしでも数えます（「初」「再」1文字のときは「（初）」「（再）」と括弧が必要）。内訳の「自賠」は、セルに「自賠」または「事故」と入力すると数えます（例：山田 自賠）。
        黄色の時間（12:00 / 19:30 など）は管理側だけの枠で、顧客は予約できません。
      </p>
    </div>
  );
}

/** 予約表の上の人数（合計を大きく、午前・午後は小さく）。テスト用に data-am・data-pm・data-all を持つ */
function Stat({ label, am, pm, tone = '' }: { label: string; am: number; pm: number; tone?: string }) {
  return (
    <div className="flex items-center gap-1.5 rounded border bg-white px-2 py-0.5 leading-none max-sm:gap-1 max-sm:px-1" aria-label={`${label}の人数`} data-am={am} data-pm={pm} data-all={am + pm}
      title={`${label}：午前 ${am}・午後 ${pm}・合計 ${am + pm}`}>
      <span className="text-xs text-slate-500 max-sm:text-[10px]">{label}</span>
      <b className={`text-lg tabular-nums max-sm:text-sm ${tone}`}>{am + pm}</b>
      <span className="flex flex-col text-[10px] leading-[11px] tabular-nums text-slate-500 max-sm:hidden"><span>前 {am}</span><span>後 {pm}</span></span>
    </div>
  );
}
