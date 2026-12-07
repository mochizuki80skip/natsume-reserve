<?php
// 個人情報の守り：出力の確認（パスワードの入れ直し）・電話番号の表示（記録つき）・本部の「出力・表示の記録」
declare(strict_types=1);

/** 出力の前のパスワードの確認（{ password, path, fullPhone? } → { ticket, filePassword }） */
function sec_export_ticket(): never
{
    $s = Auth::requireSession();
    Http::requireJson();
    $b = Http::body();
    $path = (string)($b['path'] ?? '');
    if (!in_array($path, ExportGuard::PATHS, true)) Http::error('bad request', 400);
    $key = 'export-pw:' . $s['accountId'];
    if (RateLimit::blocked($key, 5)) Http::error('パスワードを何度も間違えたため、しばらく（10 分ほど）出力できません', 429);
    $acc = Db::one('SELECT passwordHash FROM admin_account WHERE id = ?', [$s['accountId']]);
    if (!$acc || !password_verify((string)($b['password'] ?? ''), (string)$acc['passwordHash'])) {
        RateLimit::hit($key, 10 * 60);
        Http::error('パスワードが違います', 400);
    }
    $full = ($b['fullPhone'] ?? false) === true && $s['role'] === 'hq';
    Http::json(ExportGuard::issue($s, $path, $full));
}

/** 電話番号を全部表示する（記録する）。?res=予約ID または ?date&time&bed（電話で取った予約のメモ） */
function sec_phone_reveal(): never
{
    $ctx = Auth::context();
    $sid = $ctx['store']['id'];
    $res = (string)Http::query('res', '');
    if ($res !== '') {
        $r = Db::one('SELECT phone, date, time FROM reservation WHERE id = ? AND storeId = ?', [$res, $sid]);
        if (!$r) Http::error('not found', 404);
        $phone = (string)$r['phone']; $where = $r['date'] . ' ' . Time::minToHm((int)$r['time']) . '（WEB予約）';
    } else {
        $date = (string)Http::query('date', '');
        if (!Time::isValidDate($date)) Http::error('bad request', 400);
        $time = (int)Http::query('time', '0'); $bed = (int)Http::query('bed', '0');
        $c = Db::one('SELECT c.phone, r.phone AS rPhone FROM cell c LEFT JOIN reservation r ON r.id = c.reservationId WHERE c.storeId = ? AND c.date = ? AND c.time = ? AND c.bed = ?', [$sid, $date, $time, $bed]);
        if (!$c || ((string)($c['rPhone'] ?? $c['phone'] ?? '')) === '') Http::error('not found', 404);
        $phone = (string)($c['rPhone'] ?? $c['phone']); $where = $date . ' ' . Time::minToHm($time) . ' ベッド' . $bed;
    }
    AccessLog::note('phone', '電話番号の表示', 1, $where, $sid);
    Http::json(['phone' => Text::formatJpPhone($phone)]);
}

/** 本部：個人情報の出力・表示の記録（?kind=&from=&to=&store=&who=） */
function sec_access_log(): never
{
    Auth::requireHq();
    $from = (string)Http::query('from', date('Y-m-d', strtotime(Time::nowJst()['date']) - 30 * 86400));
    $to = (string)Http::query('to', Time::nowJst()['date']);
    if (!Time::isValidDate($from) || !Time::isValidDate($to)) Http::error('期間が正しくありません', 400);
    $where = ['l.at BETWEEN ? AND ?']; $params = [$from . ' 00:00:00', $to . ' 23:59:59'];
    $kind = (string)Http::query('kind', '');
    if (isset(AccessLog::TARGETS_JA[$kind])) { $where[] = 'l.kind = ?'; $params[] = $kind; }
    $who = trim((string)Http::query('who', ''));
    if ($who !== '') { $where[] = 'l.byCode = ?'; $params[] = $who; }
    $rows = Db::all('SELECT l.*, s.name AS storeName FROM access_log l LEFT JOIN store s ON s.id = l.storeId WHERE ' . implode(' AND ', $where) . ' ORDER BY l.at DESC LIMIT 1000', $params);
    $sum = [];
    foreach (Db::all('SELECT byCode, kind, COUNT(*) AS n, SUM(rowsCount) AS r FROM access_log l WHERE ' . implode(' AND ', $where) . ' GROUP BY byCode, kind', $params) as $x) {
        $sum[$x['byCode']] ??= ['who' => adm_who($x['byCode']), 'code' => $x['byCode'], 'export' => 0, 'exportRows' => 0, 'view' => 0, 'phone' => 0, 'alert' => 0];
        $sum[$x['byCode']][$x['kind']] = (int)$x['n'];
        if ($x['kind'] === 'export') $sum[$x['byCode']]['exportRows'] = (int)$x['r'];
    }
    Http::json(['from' => $from, 'to' => $to, 'alerts7' => AccessLog::recentAlerts(),
        'rows' => array_map(fn($r) => ['at' => $r['at'], 'who' => adm_who($r['byCode']), 'code' => $r['byCode'], 'store' => (string)($r['storeName'] ?? ''), 'kind' => $r['kind'], 'kindText' => AccessLog::TARGETS_JA[$r['kind']] ?? $r['kind'], 'target' => $r['target'], 'detail' => $r['detail'], 'rows' => (int)$r['rowsCount'], 'ip' => $r['ip']], $rows),
        'summary' => array_values($sum)]);
}
