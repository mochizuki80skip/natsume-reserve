<?php
// 予約表 1 日分のデータ読込（管理画面・印刷・全店状況で共用）
declare(strict_types=1);

final class DayData
{
    public static function load(array $store, array $setting, string $date): array
    {
        $sid = $store['id'];
        $day = Settings::dayRow(Db::one('SELECT * FROM day_status WHERE storeId = ? AND date = ?', [$sid, $date]));
        $allMembers = Db::all('SELECT id, name, role, startDate, endDate, canFirst, canRevisit, color FROM staff_member WHERE storeId = ? AND active = 1 ORDER BY sortOrder ASC', [$sid]);
        $members = array_values(array_filter($allMembers, fn($m) => Settings::inPeriod($m, $date))); // 入社前・異動後の人は出さない
        $helpIn = Db::one('SELECT status, name FROM help_in WHERE storeId = ? AND date = ?', [$sid, $date]);
        $shifts = Db::all('SELECT staffId, status FROM shift WHERE storeId = ? AND date = ?', [$sid, $date]);
        $cells = Db::all('SELECT c.time, c.bed, c.text, c.visited, c.menus, c.staff, c.phone, c.cardNo, r.id AS rId, r.resNo AS rNo, r.name AS rName, r.kind AS rKind, r.phone AS rPhone, r.cardNo AS rCardNo, r.campaign AS rCampaign, r.groupId AS rGroup
            FROM cell c LEFT JOIN reservation r ON r.id = c.reservationId WHERE c.storeId = ? AND c.date = ? AND c.bed > 0', [$sid, $date]);
        // ご家族（お連れ様）と一緒の WEB 予約：同じグループのほかの方（キャンセルしていない予約）
        $groupIds = array_values(array_unique(array_filter(array_column($cells, 'rGroup'))));
        $groupMembers = [];
        if ($groupIds) {
            foreach (Db::all('SELECT id, groupId, name, date, time, status FROM reservation WHERE groupId IN (' . Db::inList($groupIds) . ") ORDER BY (id = groupId) DESC, createdAt ASC", $groupIds) as $g) $groupMembers[$g['groupId']][] = $g;
        }
        $groupOf = function (?string $gid, string $rid) use (&$groupMembers): ?array {
            if (!$gid) return null;
            $all = $groupMembers[$gid] ?? [];
            $leader = null;
            foreach ($all as $m) if ($m['id'] === $gid) $leader = Text::surname($m['name']); // 予約表では姓だけ
            return [
                'leader' => $rid !== $gid ? ($leader ?? '') : null, // お連れ様のときは 1人目の氏名（「お連れ様：氏名」に出す）
                'others' => array_values(array_map(fn($m) => ['id' => $m['id'], 'name' => Text::surname($m['name']), 'date' => $m['date'], 'time' => (int)$m['time'], 'leader' => $m['id'] === $gid], array_filter($all, fn($m) => $m['id'] !== $rid && $m['status'] === 'BOOKED'))), // キャンセルした方は出さない
            ];
        };
        $blocks = Db::all('SELECT id, startTime, endTime, beds, label FROM slot_block WHERE storeId = ? AND date = ? ORDER BY startTime ASC', [$sid, $date]);
        $kindBlocks = Db::all('SELECT id, startTime, endTime, label, kinds, auto, beds FROM kind_block WHERE storeId = ? AND date = ? ORDER BY startTime ASC', [$sid, $date]);
        $cancels = Db::all('SELECT * FROM cancel_log WHERE storeId = ? AND date = ? AND listed = 1 ORDER BY time ASC, createdAt ASC', [$sid, $date]);
        // 同じ日の中の予約変更（名簿には出さない）の人数。同じ予約を何度動かしても 1 人
        $sameDayChanges = (int)(Db::one("SELECT COUNT(DISTINCT COALESCE(reservationId, name)) AS n FROM cancel_log WHERE storeId = ? AND date = ? AND listed = 0 AND kind = 'CHANGE'", [$sid, $date])['n'] ?? 0);

        $closed = Settings::closedOf($day);
        // 臨時休業でも予約表は出す（入っている予約に連絡するため）。患者様に出す枠（customerTimes）だけ休みの分を外す
        $sessions = Settings::storeSessions($store, $setting, $date);
        $customerSessions = $closed ? Settings::storeSessions($store, $setting, $date, $closed) : $sessions;
        $statusByStaff = [];
        foreach ($shifts as $s) $statusByStaff[$s['staffId']] = $s['status'];
        $reception = array_values(array_filter($members, fn($m) => $m['role'] === 'RECEPTION'));
        $allTherapists = array_values(array_filter($allMembers, fn($m) => $m['role'] === 'THERAPIST'));
        $cap = Settings::capacityFromShifts($store, $allTherapists, $statusByStaff, $day ? ['capacityAm' => $day['capacityAm'], 'capacityPm' => $day['capacityPm']] : null, $date, $helpIn);
        // 担当に選べる施術者：その日に出勤している人を先に、ほかの在籍の施術者を後ろに
        $working = array_values(array_unique(array_merge($cap['namesAm'], $cap['namesPm'])));
        $others = array_values(array_filter(array_map(fn($m) => $m['name'], array_filter($members, fn($m) => $m['role'] === 'THERAPIST')), fn($n) => !in_array($n, $working, true)));
        // 回数（2回目など）のセルで担当が空のもの：初回の担当が同姓同名で決められないときは「担当を確認」を出す
        $staffCheck = [];
        foreach ($cells as $c) {
            if ((string)($c['staff'] ?? '') !== '' || !Karte::hasCountMenu(self::menusOf((string)($c['menus'] ?? '')))) continue;
            if (Karte::firstVisitOf($store, (string)$c['text'], $date)['ambiguous']) $staffCheck[(int)$c['time'] . ':' . (int)$c['bed']] = true;
        }

        // WEB予約の方と同じお名前（フルネーム）の予約が、この日のほかのセルにあるか（予約表は姓だけなので、画面では比べられない）。
        // 画面にはお名前は渡さず、同じお名前のセルの場所（time:bed）だけを渡す
        $keyOf = [];
        foreach ($cells as $c) {
            $t = (string)$c['text'];
            if ($t === '' || Text::isContinuationText($t) || !Availability::isPatientText($t)) continue;
            $pk = Karte::personKey($t);
            if (mb_strlen($pk) >= 2) $keyOf[(int)$c['time'] . ':' . (int)$c['bed']] = $pk;
        }
        $sameOf = function (array $c) use ($keyOf): array {
            $k = (int)$c['time'] . ':' . (int)$c['bed'];
            if (!isset($keyOf[$k])) return [];
            return array_values(array_filter(array_keys($keyOf), fn($o) => $o !== $k && $keyOf[$o] === $keyOf[$k]));
        };
        return [
            'date' => $date,
            // 特別な営業日（プレオープン・イベントなど）なら { sessions, memo }
            'special' => Settings::specialDay((string)$store['id'], $date),
            'day' => ['published' => $day['published'] ?? null, 'closed' => $closed === true, 'closedPart' => is_string($closed) ? $closed : null, 'closedNote' => $day['closedNote'] ?? '', 'memo' => $day['memo'] ?? '', 'capacityAm' => $day['capacityAm'] ?? null, 'capacityPm' => $day['capacityPm'] ?? null],
            'sessions' => $sessions,
            'times' => Hours::slotTimes($sessions, $setting['slotMinutes'], true),
            'customerTimes' => Hours::slotTimes($customerSessions, $setting['slotMinutes']),
            'slotMinutes' => $setting['slotMinutes'],
            'beds' => Settings::allBeds($store),
            'capacity' => $cap,
            'hasStaff' => count($allTherapists) > 0,
            'receptionNames' => array_map(fn($m) => $m['name'], $reception),
            'shiftLabels' => array_map(fn($m) => ['name' => $m['name'], 'role' => $m['role'], 'status' => $statusByStaff[$m['id']] ?? 'WORK'], $members),
            'staffOptions' => array_merge($working, $others),
            // 予約表の色を持つ施術者（初回・再来を担当する人。並び順のとおり。color が空なら画面で自動の色）
            'colorStaff' => array_values(array_map(fn($m) => ['name' => $m['name'], 'color' => (string)$m['color']], array_filter($allTherapists, fn($m) => (int)$m['canFirst'] || (int)$m['canRevisit']))),
            'cells' => array_map(fn($c) => [
                // WEB予約のセルは姓だけ（フルネームは予約表に出さない。予約番号で見分ける）
                'time' => (int)$c['time'], 'bed' => (int)$c['bed'], 'text' => Pii::cellLabel((string)$store['id'], (string)$c['text'], (string)($c['cardNo'] ?? '') !== '' ? (string)$c['cardNo'] : ($c['rCardNo'] ?? null)), 'visited' => (bool)$c['visited'], 'menus' => self::menusOf((string)($c['menus'] ?? '')),
                'staff' => (string)($c['staff'] ?? ''), 'staffCheck' => isset($staffCheck[(int)$c['time'] . ':' . (int)$c['bed']]),
                'phone' => ($c['phone'] ?? null) !== null ? Text::maskPhone($c['phone']) : null, // 電話で取った予約の電話番号（下 4 桁だけ。全部は「表示」で）
                'same' => $sameOf($c), // 同じお名前（フルネーム）の予約が入っているほかのセル（time:bed。お名前は渡さない）
                'web' => $c['rId'] ? ['id' => $c['rId'], 'no' => PublicApi::resNoText($c['rNo'] ?? null), 'kind' => $c['rKind'], // 電話番号は予約表に出さない（全部は「予約・来院ログ」の「表示」で）
                    'cardNo' => $c['rCardNo'], 'campaign' => Campaign::forStore($c['rCampaign'] ?? null), 'group' => $groupOf($c['rGroup'] ?? null, (string)$c['rId'])] : null,
            ], $cells),
            // メニューと物販はセルには同じように付く（色・印・人数はまとめて扱う）。予約表の帯では物販を別の段に出す
            'menuOptions' => array_values(array_unique(array_merge(Karte::options()['menu'] ?? [], Karte::options()['goods'] ?? []))),
            'goodsOptions' => Karte::options()['goods'] ?? [],
            'kindBlocks' => array_map(fn($b) => ['id' => $b['id'], 'start' => (int)$b['startTime'], 'end' => (int)$b['endTime'], 'label' => $b['label'], 'kinds' => (string)$b['kinds'], 'auto' => (bool)(int)$b['auto'], 'beds' => PublicApi::blockBeds((string)($b['beds'] ?? ''), Settings::allBeds($store))], $kindBlocks),
            'blocks' => array_map(fn($b) => ['id' => $b['id'], 'start' => (int)$b['startTime'], 'end' => (int)$b['endTime'], 'beds' => PublicApi::blockBeds((string)$b['beds'], Settings::allBeds($store)), 'label' => $b['label']], $blocks),
            'cancels' => array_map(fn($c) => [
                'id' => $c['id'], 'time' => (int)$c['time'], 'bed' => (int)$c['bed'], 'name' => Pii::cellLabel((string)$store['id'], (string)$c['name']) /* 「カルテNo 姓」 */, 'contText' => $c['contText'], 'kind' => $c['kind'],
                'source' => $c['source'], 'byCode' => $c['byCode'], 'memo' => $c['memo'], 'nextDate' => $c['nextDate'], 'nextTime' => isset($c['nextTime']) ? (int)$c['nextTime'] : null, 'createdAt' => Time::formatDateTimeShort($c['createdAt']),
            ], $cancels),
            'sameDayChanges' => $sameDayChanges,
        ];
    }

    /**
     * 保存したセルの、画面に出す文字（「カルテNo 姓」）と、同じお名前のほかのセル（time:bed）。
     * $keys：['time:bed', …]。保存した直後に画面の文字をそろえる・重複のお知らせに使う
     */
    public static function labelsFor(string $sid, string $date, array $keys): array
    {
        if (!$keys) return [];
        $rows = Db::all('SELECT c.time, c.bed, c.text, c.cardNo, r.cardNo AS rCardNo FROM cell c LEFT JOIN reservation r ON r.id = c.reservationId WHERE c.storeId = ? AND c.date = ? AND c.bed > 0', [$sid, $date]);
        $keyOf = []; $byKey = [];
        foreach ($rows as $c) {
            $k = (int)$c['time'] . ':' . (int)$c['bed'];
            $byKey[$k] = $c;
            $t = (string)$c['text'];
            if ($t === '' || Text::isContinuationText($t) || !Availability::isPatientText($t)) continue;
            $pk = Karte::personKey($t);
            if (mb_strlen($pk) >= 2) $keyOf[$k] = $pk;
        }
        $out = [];
        foreach ($keys as $k) {
            if (!isset($byKey[$k])) continue;
            $c = $byKey[$k];
            $out[] = ['time' => (int)$c['time'], 'bed' => (int)$c['bed'],
                'text' => Pii::cellLabel($sid, (string)$c['text'], (string)($c['cardNo'] ?? '') !== '' ? (string)$c['cardNo'] : ($c['rCardNo'] ?? null)),
                'same' => isset($keyOf[$k]) ? array_values(array_filter(array_keys($keyOf), fn($o) => $o !== $k && $keyOf[$o] === $keyOf[$k])) : []];
        }
        return $out;
    }

    /** セルのメニュー（JSON の配列）→ 文字の配列 */
    public static function menusOf(string $json): array
    {
        $a = $json === '' ? [] : json_decode($json, true);
        return is_array($a) ? array_values(array_filter($a, 'is_string')) : [];
    }
}
