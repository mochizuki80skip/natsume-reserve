<?php
// 顧客向けの空き状況計算（氏名などの個人情報は一切返さない）
declare(strict_types=1);

final class PublicApi
{
    /** 来院区分：NEW=はじめて（ケガ・痛み・不調）/ ACCIDENT=はじめて（交通事故）/ RETURN=現在通院中 / REVISIT=1ヶ月以上ご来院の無い方 */
    public const KINDS = ['NEW', 'ACCIDENT', 'RETURN', 'REVISIT'];

    /** 予約表の 1 枠目に書く文字 */
    /**
     * 患者様の画面に出すお名前（一部を伏せる）：名字（最初のまとまり）はそのまま、名前は 1 文字目だけ。
     * 例：「見本 太郎」→「見本 太●」、「見本太郎」→「見本●●」、「みほん」→「み●●」
     */
    public static function maskName(string $name): string
    {
        $n = trim(preg_replace('/[\s\x{3000}]+/u', ' ', $name) ?? '');
        if ($n === '') return '';
        $parts = explode(' ', $n);
        if (count($parts) >= 2) {
            $first = array_shift($parts);
            return $first . ' ' . implode(' ', array_map(fn($p) => mb_substr($p, 0, 1) . str_repeat('●', max(0, mb_strlen($p) - 1)), $parts));
        }
        $len = mb_strlen($n);
        $keep = $len >= 4 ? 2 : 1;
        return mb_substr($n, 0, $keep) . str_repeat('●', max(1, $len - $keep));
    }

    /** 新しい予約番号（4 桁の数字。同じ店舗のこれからの予約と重ならない） */
    public static function newResNo(string $storeId): string
    {
        $from = Time::addDays(Time::nowJst()['date'], -60);
        for ($i = 0; $i < 50; $i++) {
            $no = (string)random_int(1000, 9999);
            if (!Db::one('SELECT 1 AS x FROM reservation WHERE storeId = ? AND resNo = ? AND date >= ?', [$storeId, $no, $from])) return $no;
        }
        return (string)random_int(10000, 99999);
    }

    /** 予約番号の見せ方（W-1234）。番号がなければ空 */
    /** 同じ電話番号から 1 日に取れる WEB 予約の件数（全店舗・予約した日で数える。ご家族一緒の予約は 1 件）。いたずら・大量の予約を防ぐ（依頼者の決定 2026-12-12） */
    public const PHONE_DAILY_MAX = 5;
    /** 1 店舗が 1 日にお客様へ送る SMS の上限（いたずらで SMS の料金がかさまないように） */
    public const SMS_DAILY_MAX = 50;

    /** この電話番号で、今日すでに WEB 予約を上限まで取っているか */
    public static function phoneDailyFull(string $phone): bool
    {
        if ($phone === '') return false;
        $today = Time::nowJst()['date'];
        $n = (int)(Db::one("SELECT COUNT(*) AS n FROM reservation WHERE phone = ? AND createdAt >= ? AND createdAt < ? AND (groupId IS NULL OR groupId = id)", [$phone, $today . ' 00:00:00', Time::addDays($today, 1) . ' 00:00:00'])['n'] ?? 0);
        return $n >= self::PHONE_DAILY_MAX;
    }

    /** この店舗が今日、お客様への SMS を上限まで送ったか */
    public static function smsDailyFull(string $storeId): bool
    {
        $today = Time::nowJst()['date'];
        $n = (int)(Db::one("SELECT COUNT(*) AS n FROM reservation WHERE storeId = ? AND createdAt >= ? AND createdAt < ? AND smsStatus IN ('SENT', 'FAILED')", [$storeId, $today . ' 00:00:00', Time::addDays($today, 1) . ' 00:00:00'])['n'] ?? 0);
        return $n >= self::SMS_DAILY_MAX;
    }

    /** 本部向け：今日、SMS の上限に達した店舗の名前 */
    public static function smsLimitStores(): array
    {
        $today = Time::nowJst()['date'];
        return array_map(fn($r) => (string)$r['name'], Db::all("SELECT DISTINCT s.name FROM reservation r JOIN store s ON s.id = r.storeId WHERE r.createdAt >= ? AND r.smsStatus = 'LIMIT' ORDER BY s.name", [$today . ' 00:00:00']));
    }

    public static function phoneDailyMessage(array $store): string
    {
        return '同じ電話番号からの WEB でのご予約は、1 日 ' . self::PHONE_DAILY_MAX . ' 件までです。続けてのご予約は、お電話（' . $store['phone'] . '）で承ります。';
    }

    public static function resNoText(?string $no): string
    {
        return $no ? 'W-' . $no : '';
    }

    /**
     * 画面（姓だけ）で WEB予約のセルに書き足した文字を、フルネームに戻す（「見本（初診）様」→「見本 太郎（初診）様」）。
     * 姓のあとが（…）・様・記号でないとき（「見本 次郎」など別の人）はそのまま
     */
    public static function unmaskCell(string $text, string $current, ?string $name = null): string
    {
        $cur = trim($current);
        if ($text === '' || Text::isContinuationText($cur)) return $text;
        $full = self::splitCellName($cur, $name)[0]; $sur = Text::surname($full);
        if ($sur === $full || !str_starts_with($text, $sur) || str_starts_with($text, $full)) return $text;
        $rest = mb_substr($text, mb_strlen($sur));
        return preg_match('/^(?:$|（|様|[*＊※・\s]*$)/u', $rest) ? $full . $rest : $text;
    }

    /** 予約表のセルの文字を、姓だけにする（「見本 太郎（初診）」→「見本（初診）」） */
    public static function surnameCell(string $text, ?string $name = null): string
    {
        if ($text === '' || Text::isContinuationText($text)) return $text; // 2 枠目（上記初診対応など）はそのまま
        [$full, $rest] = self::splitCellName(trim($text), $name);
        return Text::surname($full) . $rest;
    }

    /**
     * セルの文字を「お名前」と「そのあと（（初診）・様・書き足したメモ）」に分ける。
     * 予約のお名前（$name）が分かれば、それで切る（「見本 太郎（初診） 自賠」→「見本 太郎」「（初診） 自賠」）。
     * 分からなければ、最初の（ ・様 の前までをお名前とする
     */
    private static function splitCellName(string $text, ?string $name): array
    {
        $n = trim(preg_replace('/[\s\x{3000}]+/u', ' ', (string)$name) ?? '');
        $t = preg_replace('/[\s\x{3000}]+/u', ' ', $text) ?? $text;
        if ($n !== '' && str_starts_with($t, $n)) return [$n, mb_substr($t, mb_strlen($n))];
        if (preg_match('/^(.*?)((?:（|様).*)$/u', $t, $m) && trim($m[1]) !== '') return [trim($m[1]), $m[2]];
        return [$t, ''];
    }

    public static function cellName(string $kind, string $name): string
    {
        return match ($kind) {
            'NEW' => "{$name}（初診）",
            'ACCIDENT' => "{$name}（初自）",
            'REVISIT' => "{$name}（再）",
            default => $name,
        };
    }

    /** 予約表の 2 枠目に書く文字 */
    public static function contText(string $kind): string
    {
        return $kind === 'REVISIT' ? '上記再来対応' : '上記初診対応';
    }

    public const KIND_JA = ['NEW' => '初診', 'ACCIDENT' => '初診（交通事故）', 'REVISIT' => '再来', 'RETURN' => '通院中'];

    public static function parseKind(?string $v): string
    {
        return in_array($v, self::KINDS, true) ? $v : 'RETURN';
    }

    public static function neededSlots(array $setting, string $kind): int
    {
        return $kind === 'RETURN' ? $setting['returnVisitSlots'] : $setting['newVisitSlots'];
    }

    /** 日付を顧客に公開するか */
    /**
     * 予約ページ・店舗えらびに出す臨時休業のお知らせ（今日から、予約を受け付けている期間の分）
     * @return array<int, array{date:string, part:?string, note:string}>
     */
    public static function closures(array $store, string $today): array
    {
        $rows = Db::all('SELECT * FROM day_status WHERE storeId = ? AND date >= ? AND (closed = 1 OR closedPart IS NOT NULL) ORDER BY date ASC', [$store['id'], $today]);
        $out = [];
        foreach ($rows as $r) {
            $d = Settings::dayRow($r);
            if (!self::isPublished($store, $d['date'], $today, $d['published'] ?: null)) continue;
            $part = $d['closed'] ? null : $d['closedPart'];
            if (!$d['closed'] && !$part) continue;
            $out[] = ['date' => $d['date'], 'part' => $part, 'note' => $d['closedNote']];
        }
        return $out;
    }

    /** WEB で予約できる日数（店舗設定）より先の日か */
    /** 「WEB で予約できる日数」は現在通院中の方だけに使う。初診・新自・1ヶ月以上ぶりは公開する日数まで（広告で予約が入るように。依頼者の決定 2026-10-28・10-30） */
    public const BOOK_DAYS_KINDS = ['RETURN'];

    public static function beyondBookDays(array $store, string $date, string $today, ?string $kind = null): bool
    {
        if ($kind !== null && !in_array($kind, self::BOOK_DAYS_KINDS, true)) return false;
        $n = $store['bookDaysAhead'] ?? null;
        return $n !== null && $date > Time::addDays($today, (int)$n);
    }

    public static function isPublished(array $store, string $date, string $today, ?bool $published): bool
    {
        if ($published === true) return true;
        if ($published === false) return false;
        return $date >= $today && $date <= Time::addDays($today, (int)$store['publishDaysAhead']);
    }

    private static function nowMinutesFor(string $date, string $today, int $minutes): int|float|null
    {
        if ($date < $today) return INF;
        if ($date === $today) return $minutes;
        return null;
    }

    /** @param array<int, array{time:int,bed:int,text:string}>|null $cells */
    /** @param array<int, array{startTime:int,endTime:int,beds:string}>|null $blocks */
    public static function buildInput(array $store, array $setting, string $date, string $kind, bool|string $closed = false, ?array $cells = null, ?array $capacity = null, ?array $blocks = null): array
    {
        $now = Time::nowJst();
        $sessions = Settings::storeSessions($store, $setting, $date, $closed);
        $cells ??= Db::all('SELECT time, bed, text FROM cell WHERE storeId = ? AND date = ? AND bed > 0', [$store['id'], $date]);
        $occupied = [];
        $blocked = [];
        $newCount = [];
        $revisitCount = [];
        foreach ($cells as $c) {
            if ((int)$c['bed'] > 0 && Availability::isOccupiedText($c['text'])) {
                $k = Availability::key((int)$c['time'], (int)$c['bed']);
                $occupied[$k] = true;
                if (Availability::isBlockMark($c['text'])) $blocked[$k] = true;
                // 新規（初診・初・初自）の人と、その 2 枠目（上記初診対応）を時間ごとに数える
                $t = trim((string)$c['text']);
                $cat = Text::categorize($t);
                if ($cat['isNew'] || $t === '上記初診対応') $newCount[(int)$c['time']] = ($newCount[(int)$c['time']] ?? 0) + 1;
                // 再来（（再）・再来・再診）の人と、その 2 枠目（上記再来対応）
                elseif ($cat['isRevisit'] || $t === '上記再来対応') $revisitCount[(int)$c['time']] = ($revisitCount[(int)$c['time']] ?? 0) + 1;
            }
        }
        $capacity ??= Settings::capacityFor($store, $date);
        // 予約表のブロック（打合せなど）：指定ベッドをその時間使えなくする。
        // 顧客に見せる枠の中のベッドなら枠も 1 つ減らし、枠の外のベッドならベッドが埋まるだけ（✖ と同じ扱い）
        $blocks ??= Db::all('SELECT startTime, endTime, beds FROM slot_block WHERE storeId = ? AND date = ?', [$store['id'], $date]);
        $allBeds = Settings::allBeds($store);
        // その日の枠の時刻（管理側の枠も）。ブロックは「開始 ≦ 枠 ＜ 終了」の枠に効かせる（特別な営業日などで枠が 15 分の倍数から始まらなくても効くように）
        $grid = Hours::slotTimes($sessions, (int)$setting['slotMinutes'], true);
        $inRange = fn(array $r) => array_values(array_filter($grid, fn($t) => $t >= (int)$r['startTime'] && $t < (int)$r['endTime']));
        foreach ($blocks as $bk) {
            $beds = self::blockBeds((string)($bk['beds'] ?? ''), $allBeds);
            foreach ($inRange($bk) as $t) {
                $cap = Hours::isAm($sessions, $t) ? $capacity['am'] : $capacity['pm'];
                foreach ($beds as $b) {
                    $k = Availability::key($t, $b);
                    if (isset($occupied[$k]) && !isset($blocked[$k])) continue; // すでに患者が入っている
                    $occupied[$k] = true;
                    if ($b > $cap) $blocked[$k] = true; else unset($blocked[$k]);
                }
            }
        }
        // 受付を止める時間帯（新規＝初診・再来・既存＝現在通院中のうち、選んだものだけ。新自は止めない）
        $kindStop = [];
        $kindBedStop = [];
        $stopKey = ['NEW' => 'N', 'REVISIT' => 'R', 'RETURN' => 'E'][$kind] ?? null;
        if ($stopKey !== null) {
            foreach (Db::all('SELECT startTime, endTime, kinds, beds FROM kind_block WHERE storeId = ? AND date = ?', [$store['id'], $date]) as $kb) {
                if (!str_contains((string)$kb['kinds'], $stopKey)) continue; // 止めるものに入っていない区分
                $kbBeds = self::blockBeds((string)($kb['beds'] ?? ''), $allBeds);
                foreach ($inRange($kb) as $t) {
                    if (count($kbBeds) >= count($allBeds)) $kindStop[$t] = true; // 全ベッド：その時間はこの区分を受けない
                    else foreach ($kbBeds as $bb) $kindBedStop[Availability::key($t, $bb)] = true; // 選んだベッドだけ、この区分には使わせない
                }
            }
        }
        return [
            'sessions' => $sessions,
            'slotMinutes' => $setting['slotMinutes'],
            'kindStop' => $kindStop,
            'kindBedStop' => $kindBedStop,
            // WEB で予約できる日数より先の日：空いていても電話マーク（電話で受ける）
            'webFar' => self::beyondBookDays($store, $date, $now['date'], $kind),
            'beds' => Settings::allBeds($store),
            'capacityAm' => $capacity['am'],
            'capacityPm' => $capacity['pm'],
            'occupied' => $occupied,
            'blocked' => $blocked,
            'neededSlots' => self::neededSlots($setting, $kind),
            'phoneMarkRemaining' => $setting['phoneMarkRemaining'],
            'nowMinutes' => self::nowMinutesFor($date, $now['date'], $now['minutes']),
            'webCutoffMinutes' => $setting['webCutoffMinutes'],
            'phoneCutoffMinutes' => $setting['phoneCutoffMinutes'],
            // 同時上限はシフトの担当できる人数（と店舗設定の足し引き）で決める。newCap・revisitCap・eitherCap
            'newLimit' => null,
            'newCount' => $newCount,
            'countsAsNew' => $kind === 'NEW' || $kind === 'ACCIDENT',
            // シフトの「初回を担当する」「再来を担当する」にチェックのある人数（午前・午後）。null＝上限なし
            'newCap' => ['am' => $capacity['firstAm'] ?? null, 'pm' => $capacity['firstPm'] ?? null],
            'revisitLimit' => null,
            'eitherCap' => ['am' => $capacity['eitherAm'] ?? null, 'pm' => $capacity['eitherPm'] ?? null],
            'revisitCap' => ['am' => $capacity['revisitAm'] ?? null, 'pm' => $capacity['revisitPm'] ?? null],
            'revisitCount' => $revisitCount,
            'countsAsRevisit' => $kind === 'REVISIT',
        ];
    }

    /** ブロックのベッド指定（"1,2"。空なら全ベッド） @return int[] */
    public static function blockBeds(string $beds, array $allBeds): array
    {
        if (trim($beds) === '') return $allBeds;
        return array_values(array_intersect($allBeds, array_map('intval', explode(',', $beds))));
    }

    /** 1 日分の枠ごとの状態 */
    public static function slotsForCustomer(array $store, array $setting, string $date, string $kind): array
    {
        $today = Time::nowJst()['date'];
        $day = Settings::dayRow(Db::one('SELECT * FROM day_status WHERE storeId = ? AND date = ?', [$store['id'], $date]));
        if (!self::isPublished($store, $date, $today, $day['published'] ?? null)) return ['published' => false, 'slots' => []];
        $in = self::buildInput($store, $setting, $date, $kind, Settings::closedOf($day));
        $slots = [];
        foreach (Availability::compute($in) as $s) {
            $slots[] = ['time' => $s['time'], 'status' => $s['status'], 'period' => Hours::isAm($in['sessions'], $s['time']) ? 'AM' : 'PM'];
        }
        return ['published' => true, 'slots' => $slots];
    }

    /** @return array{days:array, cellsByDate:array, caps:array} */
    private static function loadRange(array $store, array $dates): array
    {
        $in = Db::inList($dates);
        $params = array_merge([$store['id']], $dates);
        $dayRows = Db::all("SELECT * FROM day_status WHERE storeId = ? AND date IN ($in)", $params);
        $days = [];
        $ov = [];
        foreach ($dayRows as $r) {
            $r = Settings::dayRow($r);
            $days[$r['date']] = $r;
            $ov[$r['date']] = ['capacityAm' => $r['capacityAm'], 'capacityPm' => $r['capacityPm']];
        }
        $cellsByDate = [];
        foreach (Db::all("SELECT date, time, bed, text FROM cell WHERE storeId = ? AND date IN ($in) AND bed > 0", $params) as $c) $cellsByDate[$c['date']][] = $c;
        $blocksByDate = [];
        foreach (Db::all("SELECT date, startTime, endTime, beds FROM slot_block WHERE storeId = ? AND date IN ($in)", $params) as $b) $blocksByDate[$b['date']][] = $b;
        return ['days' => $days, 'cellsByDate' => $cellsByDate, 'blocksByDate' => $blocksByDate, 'caps' => Settings::capacitiesFor($store, $dates, $ov)];
    }

    /** 月ごとの日単位マーク（open / full / closed / unpublished） */
    public static function calendarForCustomer(array $store, array $setting, string $ym, string $kind): array
    {
        $today = Time::nowJst()['date'];
        $dates = Time::datesOfMonth($ym);
        $r = self::loadRange($store, $dates);
        $out = [];
        foreach ($dates as $date) {
            $day = $r['days'][$date] ?? null;
            if (!self::isPublished($store, $date, $today, $day['published'] ?? null)) { $out[] = ['date' => $date, 'mark' => 'unpublished']; continue; }
            $in = self::buildInput($store, $setting, $date, $kind, Settings::closedOf($day), $r['cellsByDate'][$date] ?? [], $r['caps'][$date], $r['blocksByDate'][$date] ?? []);
            if (count($in['sessions']) === 0) { $out[] = ['date' => $date, 'mark' => 'closed']; continue; }
            $any = false;
            foreach (Availability::compute($in) as $s) if ($s['status'] !== 'closed') { $any = true; break; }
            $out[] = ['date' => $date, 'mark' => $any ? 'open' : 'full'];
        }
        return $out;
    }

    /** 1 週間分（weekStart から 7 日）の枠状態。氏名は含まない */
    /** @param string[] $companions お連れ様の区分（同じ日時でまとめて取るとき。全員入れる時間だけ〇・△にする） */
    public static function weekForCustomer(array $store, array $setting, string $weekStart, string $kind, array $companions = []): array
    {
        $today = Time::nowJst()['date'];
        $dates = [];
        for ($i = 0; $i < 7; $i++) $dates[] = Time::addDays($weekStart, $i);
        $r = self::loadRange($store, $dates);
        $out = [];
        foreach ($dates as $date) {
            $day = $r['days'][$date] ?? null;
            $sessions = Settings::storeSessions($store, $setting, $date, Settings::closedOf($day));
            $label = null;
            if (count($sessions) === 0) $label = ($day['closed'] ?? false) ? '臨時休業' : (($setting['closeOnHolidays'] && Holidays::isHoliday($date)) ? '祝日' : '定休日');
            elseif ($date < $today) $label = '受付終了';
            elseif (!self::isPublished($store, $date, $today, $day['published'] ?? null)) $label = '受付期間外';
            if ($label) { $out[] = ['date' => $date, 'label' => $label, 'slots' => []]; continue; }
            $in = self::buildInput($store, $setting, $date, $kind, Settings::closedOf($day), $r['cellsByDate'][$date] ?? [], $r['caps'][$date], $r['blocksByDate'][$date] ?? []);
            $slots = [];
            $inputs = [$kind => $in];
            foreach ($companions as $ck) $inputs[$ck] ??= self::buildInput($store, $setting, $date, $ck, Settings::closedOf($day), $r['cellsByDate'][$date] ?? [], $r['caps'][$date], $r['blocksByDate'][$date] ?? []);
            foreach (Availability::compute($in) as $s) {
                $st = $s['status'];
                if ($companions && ($st === 'open' || $st === 'few')) $st = Availability::groupStatusAt($inputs, array_merge([$kind], $companions), $s['time']);
                $slots[] = ['time' => $s['time'], 'status' => $st];
            }
            $out[] = ['date' => $date, 'label' => null, 'slots' => $slots];
        }
        return ['today' => $today, 'weekStart' => $weekStart, 'publishDaysAhead' => (int)$store['publishDaysAhead'], 'days' => $out];
    }
}
