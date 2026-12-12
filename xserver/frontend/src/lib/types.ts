// サーバー（PHP API）が返すデータの型

export interface ResolvedSession { start: number; lastStart: number; lastAdmin: number }

export interface GridCell { time: number; bed: number; text: string; /** 同じお名前（フルネーム）の予約が入っているほかのセル（time:bed） */ same?: string[]; visited: boolean; menus?: string[]; staff?: string; staffCheck?: boolean; /** 電話で取った予約の電話番号 */ phone?: string | null; web?: { id: string; no?: string; /** 同じお名前（フルネーム）の予約が入っているほかのセル（time:bed） */ same?: string[]; kind: string; cardNo: string | null; campaign?: WebCampaign | null; group?: WebGroup | null } | null }
/** ご家族（お連れ様）と一緒の WEB 予約。leader：お連れ様のときの 1人目の氏名（1人目なら null）。others：同じグループのほかの方 */
export interface WebGroup { leader: string | null; others: { id: string; name: string; date: string; time: number; leader: boolean }[] }
/** WEB 予約したときのキャンペーン（予約したときの内容。店舗向けメモつき） */
export interface WebCampaign { route: string; name: string; description: string; insurance: { label: string; amount: number }[]; memo: string }
export interface CancelRow { id: string; time: number; bed: number; name: string; contText: string | null; kind: string; source: string; byCode: string; memo: string | null; nextDate: string | null; nextTime?: number | null; createdAt: string }
export interface SlotBlock { id: string; start: number; end: number; beds: number[]; label: string }
/** 新規・再来を止める時間帯（WEB の初診・再来だけ止める） */
export interface KindBlock { id: string; start: number; end: number; label: string; kinds?: string; auto?: boolean; beds?: number[] } // kinds：N＝新規・R＝再来・E＝既存（現在通院中）の組み合わせ。start 0・end 1440＝1日まるごと。beds＝止めるベッド（全ベッドのときは全部入る）
export interface DayCapacity { am: number; pm: number; autoAm: number; autoPm: number; namesAm: string[]; namesPm: string[]; firstAm?: number | null; firstPm?: number | null; revisitAm?: number | null; revisitPm?: number | null; eitherAm?: number | null; eitherPm?: number | null }

export interface DayData {
  date: string;
  day: { published: boolean | null; closed: boolean; closedPart?: 'AM' | 'PM' | null; closedNote?: string; memo: string; capacityAm: number | null; capacityPm: number | null };
  sessions: ResolvedSession[];
  times: number[];
  customerTimes: number[];
  slotMinutes: number;
  beds: number[];
  capacity: DayCapacity;
  hasStaff: boolean;
  receptionNames: string[];
  shiftLabels: { name: string; role: string; status: string }[];
  cells: GridCell[];
  /** 担当に選べる施術者（その日の出勤者が先） */
  staffOptions?: string[];
  /** 予約表の色を持つ施術者（初回・再来を担当する人。color が空なら自動） */
  colorStaff?: { name: string; color: string }[];
  cancels: CancelRow[];
  /** 同じ日の中の予約変更の人数（名簿には出さない） */
  sameDayChanges?: number;
  blocks: SlotBlock[];
  kindBlocks?: KindBlock[];
  /** 予約表で選べるメニュー（本部の「選択肢の設定」で変更） */
  menuOptions?: string[];
  /** 物販（menuOptions のうち、予約表の帯で別の段に出すもの） */
  goodsOptions?: string[];
  /** 特別な営業日（プレオープン・イベントなど）ならその時間とメモ */
  special?: { date: string; sessions: [string, string][]; memo: string } | null;
}

export interface DayResponse { data: DayData; storeName: string; storeCode: string; published: boolean; today: string }

export interface Me {
  warnings?: string[];
  session: { code: string; role: 'store' | 'hq' | 'mg' | 'acct'; name?: string; canManage?: boolean; area?: string };
  store: { id: string; code: string; name: string; active: boolean; jibaiOnly?: boolean; readOnly?: boolean } | null;
  stores: { code: string; name: string; active: boolean; area?: string; hqOnly?: boolean; jibaiOnly?: boolean; mine?: boolean }[];
  today: string;
  smsEnabled: boolean;
  /** 新自（交通事故）の事故日・事故内容の未入力の数 */
  accidentMissing?: number;
  /** 新自・新三の 2ヶ月経過で継続・中止・終了を選んでいない数 */
  accidentTwoMonths?: number;
  /** 新患継続率（今月・先月）の未入力の行 */
  karteMissing?: number;
  /** 離反者リスト（今月・先月）の管理・理由の未入力 */
  churnMissing?: number;
  /** 自賠請求の提出のアラート（店舗：自分の店舗の分／本部・管轄MG：未提出の店舗） */
  jibaiAlert?: JibaiAlert | null;
  /** パスワードの変更のお願い（本部・管轄MG・経理は変えるまで使えない。店舗は帯で案内） */
  passwordChange?: boolean;
  /** 操作がないときにログアウトするまでの分 */
  idleMinutes?: number;
  /** 個人情報の大量の出力・表示で止めた警告（本部だけ・直近 7 日） */
  accessAlerts?: number;
  backupStale?: boolean;
  smsLimitStores?: string[];
}

/** 自賠請求の提出のアラート（その月の最終営業日から提出するまで。締め切り：翌月 5 日） */
export type JibaiAlertOne = { ym: string; deadline: string; daysLeft: number; overdue: boolean };
export type JibaiAlert = JibaiAlertOne | { stores: (JibaiAlertOne & { code: string; name: string })[] };
