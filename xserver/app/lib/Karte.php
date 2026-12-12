<?php
// 初回カルテ集計：予約表の来院チェック済み「（初診）（初）（初自）（再）」から行を自動で作り、店舗が残りを入力する
declare(strict_types=1);

final class Karte
{
    public const KINDS = ['NEW', 'ACCIDENT', 'THIRD', 'REVISIT']; // 新患（初診・初）／初自・新自／新三（新・第三者行為）／再
    /** 事故日・事故内容を入れて、来院を通知する区分（新自・新三） */
    public const INJURY_KINDS = ['ACCIDENT', 'THIRD'];
    public const TREATMENTS = ['矯正', 'マッサ'];
    public const VISITS = 5; // 2〜6回目

    /** 選択肢の種類と初期値（本部の画面で変更できる） */
    public const OPTION_DEFAULTS = [
        'trigger' => ['紹介家族', '紹介友人', '紹介職場', '紹介その他', '自院HP', '交通事故HP', 'ママこケアHP', 'Google', 'Yahoo!', 'エキテン', '口コミ', 'のぼり旗', '店前', 'SNS', 'チラシ', 'イベント', 'その他', 'ギフトカード', '紹介他事業', '業者紹介'],
        'otherBiz' => ['やまがた', 'みさき三島', 'みさき沼津', 'あおい', 'かなめ', 'あかり', "ONE'SBODY フレスポ", 'East-one裾野', 'East-one三島', 'East-one長泉', 'リカバリー三島', 'リカバリー裾野', 'なつめ富士原田', 'なつめ淀川町', 'みらい', 'みつき', 'なつめ沼田町', 'なつめ瀬名', 'なつめ竜南', 'あやめ', 'なつめ長田', 'ミツカル', 'アローズ', 'ゆかり', 'なつめ篠ケ瀬', 'なつめ浜松葵西', 'なつめ浜北美薗', 'なつめ大岡', 'なつめ岡宮', 'なつめ富士錦町', 'なつめ東原', 'なつめ島田', "ONE'SBODY 静岡安倍川"],
        'symptom' => ['腰', '肩', '首', '上肢', '前腕', '手', '背中', '股関節', '臀部', '大腿', '膝', '下腿', '足首', '足底', '頭', '自賠', '事故第三者'],
        'revisitAction' => ['LINE', 'DM'],
        // 予約表で予約ごとに選ぶメニューと物販（本部が追加・並べ替え・削除できる）。予約表では 2 段に分けて出す
        'menu' => ['矯正', '2回目', '3回目', '6回目', '12回目', 'ワンコイン', '自費', 'ワクスキ', '第三者', '自賠'],
        'goods' => ['パイオ', 'テープ', 'プロテイン', 'ODAIJINI', 'サポーター', '湿布', '回答書'],
    ];
    /** 内訳が必要なきっかけ（値＝内訳の選択肢の種類。null は記入のみ） */
    public const DETAIL_FOR = ['紹介他事業' => 'otherBiz', '業者紹介' => 'partner'];

    /** 本部が「内訳を必須」にしたきっかけも含めた、内訳が必要なきっかけ（値 'generic'＝「きっかけごとの内訳」から選ぶ） */
    public static function detailFor(): array
    {
        static $cache = null;
        if ($cache !== null) return $cache;
        $opt = self::options();
        $out = self::DETAIL_FOR;
        foreach ($opt['detailRequired'] ?? [] as $t) if (!isset($out[$t]) && in_array($t, $opt['trigger'] ?? [], true) && !empty($opt[self::DETAIL_PREFIX . $t])) $out[$t] = 'generic';
        return $cache = $out;
    }

    public const EDITABLE = ['date', 'karteNo', 'kind', 'trig', 'trigDetail', 'name', 'nameOk', 'age', 'sex', 'symptomCat', 'symptom', 'staff', 'treatment', 'visits', 'stopped', 'transferred', 'survey', 'accidentDate', 'accidentNote'];

    /** @return array<string, string[]> */
    public static function options(): array
    {
        $out = [];
        foreach (Db::all('SELECT category, label FROM karte_option ORDER BY category, sortOrder ASC, id ASC') as $r) $out[$r['category']][] = $r['label'];
        foreach (self::OPTION_DEFAULTS as $cat => $def) {
            if (!isset($out[$cat])) {
                foreach ($def as $i => $label) Db::exec('INSERT INTO karte_option (category, label, sortOrder) VALUES (?, ?, ?)', [$cat, $label, $i]);
                $out[$cat] = $def;
            }
        }
        // 業者紹介の内訳＝本部が登録した紹介元（業者）の名前（本部の「紹介元の QR」で増やす）
        $out['partner'] = array_column(Db::all("SELECT name FROM referral WHERE kind = 'partner' ORDER BY createdAt ASC, name ASC"), 'name');
        return $out;
    }

    /** ほかのきっかけ（チラシ・SNS など）の内訳の選択肢の種類：「d:きっかけ」。選ばなくてもよい（URL で入れる・店舗は空でもよい） */
    public const DETAIL_PREFIX = 'd:';

    public static function setOptions(string $cat, array $labels): void
    {
        $generic = str_starts_with($cat, self::DETAIL_PREFIX) && mb_strlen($cat) <= 40;
        if ($generic) {
            $t = mb_substr($cat, mb_strlen(self::DETAIL_PREFIX));
            if (!in_array($t, self::options()['trigger'] ?? [], true) || array_key_exists($t, self::DETAIL_FOR)) throw new HttpError(400, 'そのきっかけには内訳を付けられません');
        } elseif ($cat === 'detailRequired') {
            // 内訳を必須にするきっかけ（内訳を作ったきっかけだけ）
            $opt = self::options();
            foreach ($labels as $l) if (!in_array($l, $opt['trigger'] ?? [], true) || array_key_exists($l, self::DETAIL_FOR)) throw new HttpError(400, 'そのきっかけは必須にできません');
        } elseif (!array_key_exists($cat, self::OPTION_DEFAULTS)) throw new HttpError(400, 'bad request');
        $labels = array_values(array_unique(array_filter(array_map(fn($l) => mb_substr(trim((string)$l), 0, 60), $labels), fn($l) => $l !== '')));
        Db::transaction(function () use ($cat, $labels) {
            Db::exec('DELETE FROM karte_option WHERE category = ?', [$cat]);
            foreach ($labels as $i => $l) Db::exec('INSERT INTO karte_option (category, label, sortOrder) VALUES (?, ?, ?)', [$cat, $l, $i]);
        });
    }

    /** セルの文字から区分を決める（対象外なら null） */
    public static function kindOfText(string $text): ?string
    {
        $c = Text::categorize($text);
        if ($c['isThird']) return 'THIRD';
        if ($c['isNew']) return ($c['isJibai'] ? 'ACCIDENT' : 'NEW');
        if ($c['isRevisit']) return 'REVISIT';
        return null;
    }

    /** 「山田 太郎（初診）」「山田 太郎 初診」→「山田 太郎」 */
    /** 新患継続率に入れる氏名：店舗ごとに「姓 名」「姓名」とまちまちなので、空白（全角・半角）を取ってそろえる */
    public static function karteName(string $name): string
    {
        return preg_replace('/[\s\x{3000}]+/u', '', $name) ?? $name;
    }

    /** 「姓 名」と空白があるときの名字の文字数（空白が無い・1 語だけなら null） */
    public static function surnameLenOf(string $name): ?int
    {
        $parts = preg_split('/[\s\x{3000}]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return count($parts) >= 2 ? min(20, mb_strlen($parts[0])) : null;
    }

    /** 3 文字以上の名字（よくあるもの。長いものから）。空白も患者一覧も無いときの見当に使う */
    private const SURNAME3 = ['勅使河原', '長曽我部', '武者小路', '佐々木', '長谷川', '五十嵐', '久保田', '小野寺', '大久保', '宇佐美', '長谷部', '小笠原', '佐久間', '阿久津', '曽我部', '小山田', '大和田', '小松崎', '日比野', '加賀谷', '小田切', '小早川', '二階堂', '伊集院', '東海林', '西園寺', '三田村', '八木橋', '大河内', '小日向', '小野田', '小久保', '小野塚', '大須賀', '十文字', '千代田', '与那嶺', '仲宗根', '我那覇', '喜屋武', '具志堅', '小橋川', '真栄田'];

    /**
     * 空白も患者一覧も無いときの名字の見当（通知で名字だけを出すため）。
     * 漢字のあとにかな → 漢字の部分。漢字だけ → よくある 3 文字の名字ならその長さ、2 文字なら全部（名字だけの可能性が高い）、それ以外は 2 文字。
     * かなだけ・カタカナだけなど見当がつかないときは null
     */
    public static function guessSurnameLen(string $name): ?int
    {
        $flat = self::karteName($name);
        $flat = preg_replace('/[（(][^）)]*[）)]/u', '', $flat) ?? $flat;
        if (preg_match('/^([\x{4E00}-\x{9FFF}々〆ヶ]{1,4})[\x{3041}-\x{3096}\x{30A1}-\x{30FA}ー]/u', $flat, $m)) return mb_strlen($m[1]);
        if (!preg_match('/^[\x{4E00}-\x{9FFF}々〆ヶ]+$/u', $flat)) return null;
        $len = mb_strlen($flat);
        if ($len <= 2) return $len;
        foreach (self::SURNAME3 as $s3) if (mb_strlen($s3) < $len && str_starts_with($flat, $s3)) return mb_strlen($s3);
        return 2;
    }

    /** 名字の文字数を、店舗の患者一覧（「名字」または「名字 頭文字」）から探す。見つからなければ null */
    public static function surnameLenFromCards(string $storeId, string $name): ?int
    {
        $flat = self::karteName($name);
        if ($flat === '') return null;
        // 患者一覧は「名字（＋名前の頭文字）」だけ。当たる名字が 1 つに決まるときだけ使う
        $lens = [];
        foreach (Db::all("SELECT name FROM patient_card WHERE storeId = ? AND name <> ''", [$storeId]) as $r) {
            $short = trim((string)$r['name']);
            $sur = explode(' ', $short)[0];
            if (mb_strlen($sur) < mb_strlen($flat) && PatientList::matches($short, $flat)) $lens[mb_strlen($sur)] = true;
        }
        return count($lens) === 1 ? (int)array_key_first($lens) : null;
    }

    public static function nameOfText(string $text): string
    {
        $t = Text::dropHonorific(Text::dropPhone($text));
        $t = preg_replace('/\s*[（(](初診|初自|初|再|再来|新自|新三)[）)]\s*/u', ' ', $t) ?? $t;
        $t = preg_replace('/(?:^|\s)新三(?=\s|$)/u', ' ', $t) ?? $t;
        $t = preg_replace('/\s*(初診|初自|新自|再来|再診)\s*/u', ' ', $t) ?? $t;
        return trim(preg_replace('/\s+/u', ' ', $t) ?? $t);
    }

    /**
     * 同じ人かを見分けるための氏名のキー。予約表で氏名のあとに付ける「様」「様6」「6」（回数）や、
     * 前に付けるカルテNo（「1600 山田」）を外して、空白・全角半角をそろえる
     */
    public static function personKey(string $text): string
    {
        $t = self::nameOfText($text);
        $t = preg_replace('/^[0-9０-９]+[\s\x{3000}]*/u', '', $t) ?? $t;
        $t = preg_replace('/[\s\x{3000}]*(?:様|さま|さん)?[\s\x{3000}]*[0-9０-９]{1,3}[\s\x{3000}]*(?:回目?)?$/u', '', $t) ?? $t;
        $t = preg_replace('/[\s\x{3000}]*(?:様|さま|さん)$/u', '', $t) ?? $t;
        return Text::normalizeName($t);
    }

    /** セルの先頭に書いたカルテNo（「1600 山田」「1600山田」の 1600）。無ければ '' */
    public static function leadingCardNo(string $text): string
    {
        return preg_match('/^[\s\x{3000}]*([0-9０-９]{2,8})[\s\x{3000}]*[^\s\x{3000}0-9０-９]/u', $text, $m) ? mb_convert_kana($m[1], 'n', 'UTF-8') : '';
    }

    /** 同じ人の書き直しか（「様」や回数を足した・消した、打ち足した・消し足りない、（初診）の付け外し） */
    public static function isSamePerson(string $a, string $b): bool
    {
        $ka = self::personKey($a); $kb = self::personKey($b);
        if ($ka !== '' && $ka === $kb) return true;
        $na = Text::normalizeName(self::nameOfText($a)); $nb = Text::normalizeName(self::nameOfText($b));
        return $na !== '' && $nb !== '' && (str_starts_with($na, $nb) || str_starts_with($nb, $na));
    }

    /**
     * その月の予約表から、来院チェック済みの初診・初・初自・再を取り込む。
     * 手を加えていない自動の行は、来院チェックが外れたり区分の印が消えたりしたら取り除く。
     */
    public static function sync(array $store, string $ym): void
    {
        $dates = Time::datesOfMonth($ym);
        $first = $dates[0];
        $last = $dates[count($dates) - 1];
        [$want, $exists] = self::wantedCells($store, $first, $last);
        $rows = Db::all('SELECT id, date, srcTime, srcBed, edited FROM karte WHERE storeId = ? AND date BETWEEN ? AND ? AND auto = 1', [$store['id'], $first, $last]);
        self::syncSave($store, $want, $exists, $rows);
    }

    /** その月の予約表から、初回カルテにする来院（来院チェック済みの初診・初・初自・再）と、セルがある枠 */
    private static function wantedCells(array $store, string $first, string $last): array
    {
        $cells = Db::all('SELECT c.date, c.time, c.bed, c.text, c.visited, c.staff, r.viaCard, r.campaign AS rCampaign, rf.name AS refName, rf.kind AS refKind, rf.trig AS refTrig FROM cell c LEFT JOIN reservation r ON r.id = c.reservationId LEFT JOIN referral rf ON rf.code = r.refCode WHERE c.storeId = ? AND c.date BETWEEN ? AND ? AND c.bed > 0', [$store['id'], $first, $last]);
        $want = [];
        $exists = [];
        foreach ($cells as $c) {
            $k = $c['date'] . ':' . (int)$c['time'] . ':' . (int)$c['bed'];
            $exists[$k] = true;
            if (!(int)$c['visited']) continue;
            $kind = self::kindOfText((string)$c['text']);
            if ($kind) $want[$k] = ['date' => $c['date'], 'time' => (int)$c['time'], 'bed' => (int)$c['bed'], 'kind' => $kind, 'name' => self::nameOfText((string)$c['text']), 'staff' => (string)($c['staff'] ?? ''), 'card' => (int)($c['viaCard'] ?? 0) === 1, 'ref' => (string)($c['refName'] ?? ''), 'refTrig' => ($c['refKind'] ?? '') === 'media' ? (string)$c['refTrig'] : '業者紹介', 'camp' => Campaign::decode($c['rCampaign'] ?? null)];
        }
        return [$want, $exists];
    }

    private static function syncSave(array $store, array $want, array $exists, array $rows): void
    {
        $have = [];
        foreach ($rows as $r) {
            $k = $r['date'] . ':' . (int)$r['srcTime'] . ':' . (int)$r['srcBed'];
            $have[$k] = true;
            // 元のセルがあって、もう対象でない（チェックを外した等）なら、手を加えていない行だけ取り除く。
            // 元のセルが無い（保持期間を過ぎて自動削除された等）ときは残す
            if (!isset($want[$k]) && isset($exists[$k]) && !(int)$r['edited']) Db::exec('DELETE FROM karte WHERE id = ?', [$r['id']]);
        }
        $today = Time::nowJst()['date'];
        foreach ($want as $k => $w) {
            if (isset($have[$k])) continue;
            $newId = Db::newId();
            // きっかけ：紹介元（業者）の QR から → 業者紹介（内訳＝業者名）、媒体の URL から → 媒体に決めたきっかけ（内訳＝媒体名）、紹介カードの QR から → ギフトカード
            // キャンペーン専用の URL から → キャンペーンに決めたきっかけ（内訳＝キャンペーン名）
            if (($w['camp']['trig'] ?? '') !== '') { $w['ref'] = (string)($w['camp']['detail'] ?? ''); $w['refTrig'] = (string)$w['camp']['trig']; }
            $sur = self::surnameLenOf($w['name']) ?? self::surnameLenFromCards($store['id'], $w['name']);
            $added = Db::exec('INSERT IGNORE INTO karte (id, storeId, date, srcTime, srcBed, auto, kind, name, surnameLen, trig, trigDetail, symptomCat, staff, visits) VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $newId, $store['id'], $w['date'], $w['time'], $w['bed'], $w['kind'], mb_substr(self::karteName($w['name']), 0, 40), $sur,
                $w['ref'] !== '' && $w['refTrig'] !== '' ? $w['refTrig'] : ($w['card'] ? 'ギフトカード' : ''), $w['ref'] !== '' && $w['refTrig'] !== '' ? mb_substr($w['ref'], 0, 60) : '', $w['kind'] === 'ACCIDENT' ? '自賠' : ($w['kind'] === 'THIRD' ? '事故第三者' : ''), mb_substr($w['staff'], 0, 30), self::emptyVisits(),
            ]);
            // 新自が来院（来院チェック）したら、エリアMG・本部が決めた人へメールで知らせる。昔の日のチェックでは送らない
            if ($added > 0 && in_array($w['kind'], self::INJURY_KINDS, true) && $w['date'] >= Time::addDays($today, -1)) self::notifyAccident($store, $newId, $w['name']);
        }
    }

    /**
     * 新患継続率の画面を開いたときと同じ行（sync したあとの行）を、保存もメールもせずに出す（集計API 用）。
     * 返すのは数えるのに使う kind・visits（2〜6回目の来院日）・stopped・transferred だけ
     */
    public static function rowsView(array $store, string $ym): array
    {
        $dates = Time::datesOfMonth($ym);
        $first = $dates[0];
        $last = $dates[count($dates) - 1];
        [$want, $exists] = self::wantedCells($store, $first, $last);
        $out = [];
        $have = [];
        foreach (Db::all('SELECT date, srcTime, srcBed, auto, edited, kind, visits, stopped, transferred FROM karte WHERE storeId = ? AND date BETWEEN ? AND ?', [$store['id'], $first, $last]) as $r) {
            if ((int)$r['auto']) {
                $k = $r['date'] . ':' . (int)$r['srcTime'] . ':' . (int)$r['srcBed'];
                $have[$k] = true;
                if (!isset($want[$k]) && isset($exists[$k]) && !(int)$r['edited']) continue; // sync で取り除かれる行
            }
            $v = json_decode((string)$r['visits'], true);
            $out[] = ['kind' => (string)$r['kind'], 'visits' => is_array($v) ? $v : [], 'stopped' => (int)$r['stopped'] === 1, 'transferred' => (int)$r['transferred'] === 1];
        }
        foreach ($want as $k => $w) if (!isset($have[$k])) $out[] = ['kind' => $w['kind'], 'visits' => [], 'stopped' => false, 'transferred' => false];
        return $out;
    }

    /** 新自（交通事故）の行で、事故日・事故内容のどちらかが空の数（前の月も含めてすべて） */
    public static function accidentMissing(string $storeId): int
    {
        return (int)(Db::one("SELECT COUNT(*) AS n FROM karte WHERE storeId = ? AND kind IN ('ACCIDENT', 'THIRD') AND (accidentDate IS NULL OR accidentNote = '')", [$storeId])['n'] ?? 0);
    }

    /** 新患継続率の行の未入力の欄（画面の黄色の欄と同じ。karteNo・氏名・年齢・性別・症状・担当・施術・きっかけ） */
    public static function missingFieldsOf(array $r): array
    {
        $mf = [];
        foreach (['karteNo', 'sex', 'symptomCat', 'symptom', 'staff', 'treatment'] as $k) if (trim((string)($r[$k] ?? '')) === '') $mf[] = $k;
        if (array_key_exists('name', $r) ? trim((string)$r['name']) === '' : !(int)($r['hasName'] ?? 1)) $mf[] = 'name';
        if (($r['age'] ?? null) === null) $mf[] = 'age';
        if (($r['kind'] ?? '') !== 'REVISIT') {
            if (trim((string)($r['trig'] ?? '')) === '') $mf[] = 'trig';
            elseif (array_key_exists($r['trig'], self::detailFor()) && trim((string)($r['trigDetail'] ?? '')) === '') $mf[] = 'trigDetail';
        }
        return $mf;
    }

    /** 新患継続率（今月・先月）で未入力の欄がある行の数（メニューの「新患継続率」に出す） */
    public static function missingRowCount(string $storeId): int
    {
        $today = Time::nowJst()['date'];
        $from = substr(Time::addMonths(substr($today, 0, 7) . '-01', -1), 0, 7) . '-01';
        $n = 0;
        foreach (Db::all('SELECT kind, karteNo, name, age, sex, symptomCat, symptom, staff, treatment, trig, trigDetail FROM karte WHERE storeId = ? AND date BETWEEN ? AND ?', [$storeId, $from, $today]) as $r) if (self::missingFieldsOf($r)) $n++;
        return $n;
    }

    /**
     * 新自・新三で初診から 2ヶ月たった方（中止・終了を選んだ方は外す）。$storeIds が null なら全店
     * @return array<int, array> karte の行
     */
    public static function twoMonthRows(?array $storeIds): array
    {
        $cut = Time::addMonths(Time::nowJst()['date'], -2); // この日までに初診の方が 2ヶ月経過
        $sql = "SELECT * FROM karte WHERE kind IN ('ACCIDENT', 'THIRD') AND date <= ? AND accidentStatus NOT IN ('STOP', 'END')";
        $p = [$cut];
        if ($storeIds !== null) {
            if (!$storeIds) return [];
            $sql .= ' AND storeId IN (' . Db::inList($storeIds) . ')';
            $p = array_merge($p, $storeIds);
        }
        return Db::all($sql . ' ORDER BY date ASC, srcTime ASC', $p);
    }

    /** 2ヶ月経過で、継続・中止・終了をまだ選んでいない件数 */
    public static function twoMonthPending(?array $storeIds): int
    {
        return count(array_filter(self::twoMonthRows($storeIds), fn($r) => $r['accidentStatus'] === ''));
    }

    /** 店舗の入っているエリアの名前 */
    public static function areasOf(array $store): array
    {
        $areas = [];
        foreach (Db::all('SELECT name, storeCodes FROM area') as $a) if (in_array($store['code'], explode(',', (string)$a['storeCodes']), true)) $areas[] = $a['name'];
        return $areas;
    }

    /** 新自の通知のメールの送り先：全店の分（エリア空）と、その店舗のエリアの分 */
    public static function notifyRecipients(array $store): array
    {
        $areas = self::areasOf($store);
        $out = [];
        foreach (Db::all('SELECT area, email FROM jibai_notify ORDER BY sortOrder ASC') as $r) if ($r['area'] === '' || in_array($r['area'], $areas, true)) $out[] = $r['email'];
        return $out;
    }

    /** 通知に出す患者様：本部の設定（none＝出さない／karte＝カルテNo／surname＝名字＋カルテNo／full＝氏名＋カルテNo）。カルテNo は入っているときだけ */
    /** $surnameLen：名字の文字数（氏名は空白なしで持つので、ここで名字を切り出す。分からなければ null） */
    public static function notifyWho(string $name, string $karteNo, ?int $surnameLen = null, ?string $cellName = null): string
    {
        $mode = (string)(Settings::global()['notifyName'] ?? 'karte');
        if ($mode === 'none') return '';
        $no = trim($karteNo) !== '' ? 'カルテNo ' . trim($karteNo) : '';
        $name = trim($name);
        // 名字：予約表の「姓 名」・患者一覧から分かった文字数。分からなければ氏名の形から見当をつける
        $sur = $surnameLen ?? self::surnameLenOf($name);
        $flat = self::karteName($name);
        $known = $sur !== null && $sur > 0 && $sur < mb_strlen($flat);
        if ($mode === 'surname' && !$known) {
            $g = self::guessSurnameLen($flat);
            if ($g !== null && $g > 0 && $g <= mb_strlen($flat)) return implode('', array_filter([mb_substr($flat, 0, $g) . ' 様', $no !== '' ? "（{$no}）" : '']));
        }
        // 氏名：予約表に書いたとおり（空白のある・なしもそのまま）。予約表の文字が無いときは、名字が分かれば「姓 名」と空白を入れて出す
        $cell = trim((string)$cellName);
        $shown = $mode === 'full' && $cell !== '' ? $cell : ($mode === 'full' ? ($known ? mb_substr($flat, 0, $sur) . ' ' . mb_substr($flat, $sur) : $flat) : ($mode === 'surname' && $known ? mb_substr($flat, 0, $sur) : ''));
        $parts = array_filter([$shown !== '' ? $shown . ' 様' : '', $no !== '' ? ($shown !== '' ? "（{$no}）" : $no) : '']);
        return implode('', $parts);
    }

    /** 新自が来院したことをメール・LINE で知らせる（患者様の氏名は書かない）。一度送った行は送らない */
    /** $cellName：予約表に書いたとおりの氏名（「氏名」の設定で、空白もそのまま出す） */
    public static function notifyAccident(array $store, string $karteId, ?string $cellName = null): void
    {
        try {
            $r = Db::one('SELECT date, srcTime, kind, staff, trig, name, surnameLen, karteNo, notifiedAt FROM karte WHERE id = ?', [$karteId]);
            if (!$r || $r['notifiedAt'] !== null) return;
            $to = self::notifyRecipients($store);
            $lines = Line::targetsFor(self::areasOf($store));
            Db::exec('UPDATE karte SET notifiedAt = NOW() WHERE id = ?', [$karteId]);
            if (!$to && !$lines) return;
            // 来院チェックを外して付け直すと行が作り直されるので、同じ予約（日・時刻・ベッド）は 3 日のあいだ 1 回だけ送る
            $src = Db::one('SELECT srcTime, srcBed FROM karte WHERE id = ?', [$karteId]);
            if (!RateLimit::allow('accnotify:' . $store['id'] . ':' . $r['date'] . ':' . ($src['srcTime'] ?? '') . ':' . ($src['srcBed'] ?? ''), 1, 3 * 86400)) return;
            $wd = ['日', '月', '火', '水', '木', '金', '土'][(int)date('w', strtotime($r['date'] . ' 12:00:00'))];
            $md = (int)substr($r['date'], 5, 2) . '/' . (int)substr($r['date'], 8, 2);
            $time = $r['srcTime'] !== null ? ' ' . Time::minToHm((int)$r['srcTime']) : '';
            $url = rtrim(Config::str('APP_URL'), '/');
            $who = self::notifyWho((string)$r['name'], (string)$r['karteNo'], $r['surnameLen'] === null ? null : (int)$r['surnameLen'], $cellName);
            // 新自＝交通事故、新三＝第三者行為（交通事故以外で、ほかの人によるケガ）
            $third = $r['kind'] === 'THIRD';
            [$tag, $what, $sec] = $third ? ['新三', '第三者行為（新三）', '新自・新三'] : ['新自', '交通事故（新自）', '新自・新三'];
            $first = $third ? '第三者行為の初診' : '交通事故の初診';
            $body = "{$what}の患者様が来院しました。\n\n"
                . "店舗：{$store['name']}\n"
                . ($who !== '' ? "患者様：{$who}\n" : '')
                . "初診日：{$md}（{$wd}）{$time}\n"
                . ($r['staff'] !== '' ? "担当：{$r['staff']}\n" : '')
                . ($r['trig'] !== '' ? "きっかけ：{$r['trig']}\n" : '')
                . "\n事故日・事故内容は、店舗の「新患継続率」の下の「{$sec}」で入れてください。\n"
                . ($url !== '' ? "{$url}/admin/karte?store=" . rawurlencode($store['code']) . "\n" : '')
                . "\n※このメールは送信専用です。";
            if ($to) Mail::send($to, "【{$tag}】{$store['name']} {$md} {$first}がありました", $body);
            if ($lines) {
                $text = "【{$tag}】{$store['name']}\n{$md}（{$wd}）{$time} {$first}がありました。" . ($who !== '' ? "\n患者様：{$who}" : '')
                    . ($r['staff'] !== '' ? "\n担当：{$r['staff']}" : '') . ($r['trig'] !== '' ? "\nきっかけ：{$r['trig']}" : '')
                    . "\n事故日・事故内容は新患継続率の下で入れてください。" . ($url !== '' ? "\n{$url}/admin/karte?store=" . rawurlencode($store['code']) : '');
                foreach ($lines as $t) Line::push($t, $text);
            }
        } catch (Throwable $e) {
            error_log('[notifyAccident] ' . $e->getMessage());
        }
    }

    /** メニューの「2回目」〜「6回目」から回数を返す（初回カルテ集計の到達に数えるのは 2〜6 回目まで） */
    public static function visitNo(array $menus): ?int
    {
        foreach ($menus as $m) {
            if (preg_match('/^(\d+)回目$/u', trim((string)$m), $mm)) {
                $n = (int)$mm[1];
                if ($n >= 2 && $n <= 1 + self::VISITS) return $n;
            }
        }
        return null;
    }

    /** 回数のメニュー（2回目・3回目・12回目 など）が付いているか */
    public static function hasCountMenu(array $menus): bool
    {
        foreach ($menus as $m) if (preg_match('/^\d+回目$/u', trim((string)$m))) return true;
        return false;
    }

    /**
     * その患者様の初回（初診・再来）の行。同じ店舗で名前が同じ、その日より前の初回のうち一番新しいもの。
     * 半年以内に別の担当の同じ名前の初回があるとき（同姓同名の可能性）は ambiguous
     * @return array{row: ?array, ambiguous: bool}
     */
    public static function firstVisitOf(array $store, string $text, string $date): array
    {
        $name = self::karteName(self::nameOfText($text));
        if ($name === '') return ['row' => null, 'ambiguous' => false];
        $rows = Db::all('SELECT id, date, staff, visits, edited FROM karte WHERE storeId = ? AND name = ? AND date < ? ORDER BY date DESC LIMIT 5', [$store['id'], $name, $date]);
        if (!$rows) return ['row' => null, 'ambiguous' => false];
        $amb = false;
        foreach (array_slice($rows, 1) as $r) {
            if ($r['date'] >= Time::addDays($rows[0]['date'], -183) && $r['staff'] !== '' && $rows[0]['staff'] !== '' && $r['staff'] !== $rows[0]['staff']) $amb = true;
        }
        return ['row' => $rows[0], 'ambiguous' => $amb];
    }

    /**
     * 予約表のセルの内容を初回カルテ集計に反映する。
     * - 初診・再来のセル：来院チェック済みなら行を作り、担当を「担当」に入れる（手で直した行は、担当が空のときだけ入れる）
     * - 2〜6回目のセル：来院チェック済みなら、その患者様の初回の行の「n回目」に日付と担当を入れる（空のときだけ。チェックを外したら消す）
     */
    public static function reflectCell(array $store, string $date, int $time, int $bed): void
    {
        $c = Db::one('SELECT text, visited, menus, staff FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$store['id'], $date, $time, $bed]);
        if (!$c) return;
        $text = (string)$c['text'];
        $staff = (string)$c['staff'];
        if (self::kindOfText($text)) {
            self::sync($store, substr($date, 0, 7));
            if ($staff !== '') Db::exec("UPDATE karte SET staff = ? WHERE storeId = ? AND date = ? AND srcTime = ? AND srcBed = ? AND (edited = 0 OR staff = '')", [$staff, $store['id'], $date, $time, $bed]);
            return;
        }
        $n = self::visitNo(DayData::menusOf((string)$c['menus']));
        if ($n === null) return;
        $fv = self::firstVisitOf($store, $text, $date);
        if (!$fv['row'] || $fv['ambiguous']) return;
        $v = json_decode((string)$fv['row']['visits'], true);
        if (!is_array($v)) $v = [];
        for ($i = 0; $i < self::VISITS; $i++) $v[$i] = ['d' => (string)($v[$i]['d'] ?? ''), 's' => (string)($v[$i]['s'] ?? ''), 't' => (string)($v[$i]['t'] ?? '')];
        $i = $n - 2;
        $changed = false;
        if ((int)$c['visited']) {
            if ($v[$i]['d'] === '') { $v[$i]['d'] = $date; $changed = true; }
            if ($v[$i]['d'] === $date && $staff !== '' && $v[$i]['s'] !== $staff) { $v[$i]['s'] = $staff; $changed = true; }
        } elseif ($v[$i]['d'] === $date) {
            $v[$i]['d'] = ''; $changed = true;
        }
        if ($changed) Db::exec('UPDATE karte SET visits = ? WHERE id = ?', [json_encode($v, JSON_UNESCAPED_UNICODE), $fv['row']['id']]);
    }

    public static function emptyVisits(): string
    {
        return json_encode(array_fill(0, self::VISITS, ['d' => '', 's' => '', 't' => '']), JSON_UNESCAPED_UNICODE);
    }

    public static function rowOut(array $r): array
    {
        $v = json_decode((string)$r['visits'], true);
        if (!is_array($v)) $v = [];
        $visits = [];
        for ($i = 0; $i < self::VISITS; $i++) $visits[] = ['d' => (string)($v[$i]['d'] ?? ''), 's' => (string)($v[$i]['s'] ?? ''), 't' => (string)($v[$i]['t'] ?? '')];
        return [
            'id' => $r['id'], 'date' => $r['date'], 'auto' => (bool)$r['auto'], 'karteNo' => $r['karteNo'], 'kind' => $r['kind'],
            // お名前は「カルテNo 姓」（フルネームは出さない。依頼者の決定 2026-12）。フルネームの確かめ（名字だけ・ひらがなだけの注意）は画面では行わない
            'trig' => $r['trig'], 'trigDetail' => $r['trigDetail'], 'name' => isset($r['storeId']) ? Pii::label((string)$r['storeId'], (string)$r['name'], (string)$r['karteNo']) : Text::surname((string)$r['name']), 'surnameLen' => isset($r['surnameLen']) ? (int)$r['surnameLen'] : null, 'nameOk' => true, 'age' => $r['age'] === null ? null : (int)$r['age'], 'sex' => $r['sex'],
            'symptomCat' => $r['symptomCat'], 'symptom' => $r['symptom'], 'staff' => $r['staff'], 'treatment' => $r['treatment'], 'visits' => $visits,
            'stopped' => (bool)($r['stopped'] ?? 0), 'transferred' => (bool)($r['transferred'] ?? 0), 'survey' => (bool)($r['survey'] ?? 0),
            'accidentDate' => $r['accidentDate'] ?? null, 'accidentNote' => (string)($r['accidentNote'] ?? ''),
            'weeklyPlan' => isset($r['weeklyPlan']) ? (int)$r['weeklyPlan'] : null,
        ];
    }

    /** 入力値を検証して、DB に書く値に直す */
    public static function cleanPatch(array $patch): array
    {
        $set = [];
        foreach ($patch as $k => $v) {
            if (!in_array($k, self::EDITABLE, true)) throw new HttpError(400, 'bad request');
            switch ($k) {
                case 'date':
                    if (!Time::isValidDate((string)$v)) throw new HttpError(400, '日付が正しくありません');
                    $set[$k] = (string)$v; break;
                case 'kind':
                    if (!in_array($v, self::KINDS, true)) throw new HttpError(400, 'bad request');
                    $set[$k] = $v; break;
                case 'accidentDate':
                    if ($v === null || $v === '') { $set[$k] = null; break; }
                    if (!Time::isValidDate((string)$v)) throw new HttpError(400, '日付が正しくありません');
                    $set[$k] = (string)$v; break;
                case 'nameOk':
                case 'stopped':
                case 'transferred':
                case 'survey':
                    $set[$k] = $v ? 1 : 0; break;
                case 'age':
                    if ($v === null || $v === '') { $set[$k] = null; break; }
                    if (!preg_match('/^\d{1,3}$/', (string)$v) || (int)$v > 120) throw new HttpError(400, '年齢が正しくありません');
                    $set[$k] = (int)$v; break;
                case 'sex':
                    if (!in_array($v, ['', '♂', '♀'], true)) throw new HttpError(400, 'bad request');
                    $set[$k] = $v; break;
                case 'treatment':
                    if ($v !== '' && !in_array($v, self::TREATMENTS, true)) throw new HttpError(400, 'bad request');
                    $set[$k] = $v; break;
                case 'visits':
                    if (!is_array($v) || count($v) !== self::VISITS) throw new HttpError(400, 'bad request');
                    $out = [];
                    foreach ($v as $x) {
                        $d = (string)($x['d'] ?? '');
                        if ($d !== '' && !Time::isValidDate($d)) throw new HttpError(400, '日付が正しくありません');
                        $t = (string)($x['t'] ?? '');
                        if ($t !== '' && !in_array($t, self::TREATMENTS, true)) throw new HttpError(400, 'bad request');
                        $out[] = ['d' => $d, 's' => mb_substr(trim((string)($x['s'] ?? '')), 0, 30), 't' => $t];
                    }
                    $set[$k] = json_encode($out, JSON_UNESCAPED_UNICODE); break;
                default:
                    $max = ['accidentNote' => 200, 'karteNo' => 20, 'trig' => 30, 'trigDetail' => 60, 'name' => 40, 'symptomCat' => 20, 'symptom' => 100, 'staff' => 30][$k];
                    $set[$k] = mb_substr($k === 'name' ? self::karteName((string)$v) : ($k === 'karteNo' ? Text::halfNo((string)$v) : trim((string)$v)), 0, $max); // カルテNo は全角も半角に
                    if ($k === 'name') $set['surnameLen'] = self::surnameLenOf((string)$v);
            }
        }
        // 氏名を直したら、確認済みの印は外す（直した氏名をもう一度見る）
        if (isset($set['name']) && !array_key_exists('nameOk', $set)) $set['nameOk'] = 0;
        return $set;
    }
}
