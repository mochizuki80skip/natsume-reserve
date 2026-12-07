<?php
// 本部 API（/api/admin/hq/...）
declare(strict_types=1);

function hq_get(): never
{
    Auth::requireHq();
    $setting = Settings::global();
    $stores = array_map(fn($r) => ['code' => $r['code'], 'name' => $r['name'], 'phone' => $r['phone'], 'beds' => (int)$r['beds'], 'active' => (bool)$r['active'],
        'address' => (string)$r['address'], 'lat' => $r['lat'] !== null ? (float)$r['lat'] : null, 'lng' => $r['lng'] !== null ? (float)$r['lng'] : null, 'listed' => (bool)$r['listed'],
        'pageCity' => (string)($r['pageCity'] ?? ''), 'pageOrder' => $r['pageOrder'] === null ? null : (int)$r['pageOrder'],
        'area' => $r['area'], 'hqOnly' => (bool)$r['hqOnly'], 'jibaiOnly' => (bool)$r['jibaiOnly'],
        // 店舗だけの営業時間を使っているか（全店共通の営業時間は使われない）と、その最後の期間の終わり
        'ownHours' => is_string($r['hoursOverride'] ?? null) && trim((string)$r['hoursOverride']) !== '' && trim((string)$r['hoursOverride']) !== 'null'],
        Settings::storesInOrder());
    Http::json([
        'stores' => $stores,
        'areas' => array_column(Db::all('SELECT name FROM area ORDER BY sortOrder ASC, name ASC'), 'name'),
        'setting' => [
            'slotMinutes' => $setting['slotMinutes'], 'newVisitSlots' => $setting['newVisitSlots'], 'returnVisitSlots' => $setting['returnVisitSlots'],
            'webCutoffMinutes' => $setting['webCutoffMinutes'], 'phoneCutoffMinutes' => $setting['phoneCutoffMinutes'], 'phoneMarkRemaining' => $setting['phoneMarkRemaining'],
            'closeOnHolidays' => $setting['closeOnHolidays'], 'adminExtraSlots' => $setting['adminExtraSlots'], 'retentionDays' => $setting['retentionDays'],
            'hours' => json_encode($setting['hours'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ],
        'storesPageOpen' => $setting['storesPageOpen'],
    ]);
}

/** 店舗えらびページの公開・非公開（{ open: true|false }） */
function hq_stores_page_put(): never
{
    Auth::requireHq();
    Http::requireJson();
    Settings::global();
    Db::exec('UPDATE global_setting SET storesPageOpen = ? WHERE id = 1', [Http::bool(Http::body(), 'open') ? 1 : 0]);
    Http::json(['ok' => true]);
}

/**
 * WEB 予約の一時停止の設定と、システム全体を止めるときの案内ページを作るための材料
 * （店舗の名前・電話番号・受付時間・エリア、今の .htaccess の中身）
 */
function hq_web_stop_get(): never
{
    Auth::requireHq();
    $setting = Settings::global();
    $today = Time::nowJst()['date'];
    $areaOf = [];
    foreach (Db::all('SELECT name, storeCodes FROM area ORDER BY sortOrder ASC, name ASC') as $a) foreach (array_filter(explode(',', (string)$a['storeCodes'])) as $c) $areaOf[$c] ??= $a['name'];
    $stores = [];
    foreach (Settings::pageSort(Settings::storesInOrder('active = 1 AND jibaiOnly = 0 AND hqOnly = 0', [], false)) as $row) {
        $st = Settings::storeRow($row);
        $stores[] = ['code' => $st['code'], 'name' => $st['name'], 'phone' => $st['phone'], 'area' => $areaOf[$st['code']] ?? '', 'hours' => pub_store_hours($st, $setting, $today)];
    }
    // 今の .htaccess（システム全体を止めるときは、この先頭に止める指定を足したものを使う）
    $htaccess = '';
    foreach ([dirname((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) . '/.htaccess', dirname(__DIR__, 2) . '/.htaccess', dirname(__DIR__, 2) . '/public/.htaccess'] as $f) {
        if (is_file($f) && is_readable($f)) { $htaccess = (string)file_get_contents($f); break; }
    }
    Http::json(['state' => WebStop::state(), 'defaultMessage' => WebStop::DEFAULT_MESSAGE, 'stores' => $stores, 'htaccess' => $htaccess, 'now' => substr(Time::nowJstDateTime(), 0, 16)]);
}

/** WEB 予約の一時停止を変える（{ on, all, stores: [店舗コード], reason, message, until: 'YYYY-MM-DD HH:MM'|null }） */
function hq_web_stop_put(): never
{
    Auth::requireHq();
    Http::requireJson();
    $b = Http::body();
    $on = Http::bool($b, 'on');
    $all = ($b['all'] ?? true) !== false;
    $codes = array_column(Settings::storesInOrder('active = 1 AND jibaiOnly = 0 AND hqOnly = 0', [], false), 'code');
    $stores = array_values(array_unique(array_filter(array_map('strval', is_array($b['stores'] ?? null) ? $b['stores'] : []), fn($c) => in_array($c, $codes, true))));
    if ($on && !$all && !$stores) Http::error('止める店舗を選んでください', 400);
    $reason = trim((string)($b['reason'] ?? ''));
    $message = trim((string)($b['message'] ?? ''));
    if (mb_strlen($reason) > 40) Http::error('理由は 40 文字までにしてください', 400);
    if (mb_strlen($message) > 300) Http::error('お知らせの文は 300 文字までにしてください', 400);
    $until = trim(str_replace('T', ' ', (string)($b['until'] ?? '')));
    if ($until === '') $until = null;
    elseif (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $until) || !Time::isValidDate(substr($until, 0, 10)) || (int)substr($until, 11, 2) > 23 || (int)substr($until, 14, 2) > 59) Http::error('再開の日時が正しくありません', 400);
    elseif ($on && $until <= substr(Time::nowJstDateTime(), 0, 16)) Http::error('再開の日時は、今より先にしてください', 400);
    Settings::global();
    Db::exec('UPDATE global_setting SET webStopOn = ?, webStopScope = ?, webStopStores = ?, webStopReason = ?, webStopMessage = ?, webStopUntil = ? WHERE id = 1',
        [$on ? 1 : 0, $all ? 'all' : 'stores', implode(',', $stores), $reason, $message, $until === null ? null : $until . ':00']);
    Http::json(['ok' => true]);
}

/** 紹介元（業者）の一覧：専用 QR の code・名前・止めているか・この QR から入った WEB 予約の数と初回カルテの数 */
function hq_referrals_get(): never
{
    Auth::requireHq();
    // 新患継続率の数：紹介元は「業者紹介」、媒体は決めたきっかけで、内訳が名前の行
    $rows = Db::all("SELECT f.id, f.code, f.name, f.active, f.kind, f.trig, f.stores, f.createdAt, (SELECT COUNT(*) FROM reservation r WHERE r.refCode = f.code) AS reservations, (SELECT COUNT(*) FROM karte k WHERE k.trig = IF(f.kind = 'media', f.trig, ?) AND k.trigDetail = f.name) AS kartes FROM referral f ORDER BY f.createdAt ASC, f.name ASC", ['業者紹介']);
    // 媒体の店舗ごとの WEB 予約の数（店舗の予約ページへ直接の URL・QR と、店舗えらびページから選んだ分の両方）
    $byStore = [];
    foreach (Db::all('SELECT r.refCode, s.code, COUNT(*) AS n FROM reservation r JOIN store s ON s.id = r.storeId WHERE r.refCode IS NOT NULL GROUP BY r.refCode, s.code') as $x) $byStore[$x['refCode']][$x['code']] = (int)$x['n'];
    Http::json(['rows' => array_map(fn($r) => ['id' => $r['id'], 'code' => $r['code'], 'name' => $r['name'], 'active' => (bool)$r['active'], 'kind' => $r['kind'], 'trig' => $r['trig'], 'createdAt' => $r['createdAt'], 'reservations' => (int)$r['reservations'], 'kartes' => (int)$r['kartes'],
        'stores' => referral_stores($r['stores'] ?? null), 'byStore' => (object)($byStore[$r['code']] ?? [])], $rows),
        'stores' => array_map(fn($s) => ['code' => $s['code'], 'name' => $s['name'], 'area' => $s['area']], Settings::storesInOrder('active = 1 AND hqOnly = 0', [], false))]);
}

/** 媒体の「使う店舗」（店舗コードの一覧。NULL・空＝店舗ごとの URL・QR はまだ作っていない） */
function referral_stores(?string $csv): array
{
    return array_values(array_filter(explode(',', (string)$csv), fn($c) => $c !== ''));
}

/** 媒体の店舗ごとの WEB 予約の URL（店舗の予約ページ＋媒体の印） */
function referral_store_url(string $storeCode, string $refCode): string
{
    $base = rtrim(Config::str('APP_URL'), '/');
    if ($base === '') $base = (Http::isHttps() ? 'https://' : 'http://') . (string)($_SERVER['HTTP_HOST'] ?? '');
    return $base . '/s/' . rawurlencode($storeCode) . '?ref=' . rawurlencode($refCode);
}

/** 媒体ごと・店舗ごとの WEB 予約の URL の一覧（Excel） */
function hq_referrals_export(): never
{
    Auth::requireHq();
    $names = array_column(Db::all('SELECT code, name FROM store'), 'name', 'code');
    $rows = [];
    foreach (Db::all("SELECT * FROM referral WHERE kind = 'media' AND active = 1 ORDER BY createdAt ASC, name ASC") as $r) {
        foreach (referral_stores($r['stores'] ?? null) as $c) if (isset($names[$c])) $rows[] = [$r['name'], $r['trig'], $c, $names[$c], referral_store_url($c, $r['code'])];
    }
    $bytes = Xlsx::build('媒体別URL', '媒体別・店舗別 WEB予約 URL　（出力 ' . Time::nowJst()['date'] . '）', ['媒体', '入るきっかけ', '店舗コード', '店舗', 'URL'], $rows);
    header('Cache-Control: no-store');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header("Content-Disposition: attachment; filename=\"media_urls.xlsx\"; filename*=UTF-8''" . rawurlencode('媒体別URL_' . Time::nowJst()['date']) . '.xlsx');
    echo $bytes;
    exit;
}

/** 紹介元・媒体の追加（{ name, kind?, trig? }）・名前やきっかけの変更・止める／再開（{ id, name?, trig?, active? }） */
function hq_referrals_put(): never
{
    Auth::requireHq();
    Http::requireJson();
    $b = Http::body();
    $name = isset($b['name']) ? mb_substr(trim((string)$b['name']), 0, 40) : null;
    if ($name !== null && $name === '') Http::error('紹介元の名前を入れてください', 400);
    $id = (string)($b['id'] ?? '');
    // 媒体のきっかけは、新患継続率のきっかけの選択肢から（業者紹介・紹介他事業などの内訳つきのものとギフトカードは使わない）
    $trig = isset($b['trig']) ? (string)$b['trig'] : null;
    if ($trig !== null && (!in_array($trig, Karte::options()['trigger'], true) || array_key_exists($trig, Karte::DETAIL_FOR) || $trig === 'ギフトカード')) Http::error('きっかけを選んでください', 400);
    if ($id === '') {
        if ($name === null) Http::error('紹介元の名前を入れてください', 400);
        $kind = ($b['kind'] ?? 'partner') === 'media' ? 'media' : 'partner';
        if ($kind === 'media' && $trig === null) Http::error('きっかけを選んでください', 400);
        if (Db::one('SELECT id FROM referral WHERE name = ?', [$name])) Http::error('同じ名前の紹介元があります', 409);
        // QR の URL に使う短い文字（読み間違えやすい 0・o・1・l・i は使わない）
        $chars = 'abcdefghjkmnpqrstuvwxyz23456789';
        do {
            $code = '';
            for ($i = 0; $i < 6; $i++) $code .= $chars[random_int(0, strlen($chars) - 1)];
        } while (Db::one('SELECT id FROM referral WHERE code = ?', [$code]));
        Db::exec('INSERT INTO referral (id, code, name, active, kind, trig, createdAt) VALUES (?, ?, ?, 1, ?, ?, ?)', [Db::newId(), $code, $name, $kind, $kind === 'media' ? $trig : '', Time::nowJstDateTime()]);
        Http::json(['ok' => true]);
    }
    $row = Db::one('SELECT * FROM referral WHERE id = ?', [$id]);
    if (!$row) Http::error('not found', 404);
    if ($name !== null && $name !== $row['name']) {
        if (Db::one('SELECT id FROM referral WHERE name = ? AND id <> ?', [$name, $id])) Http::error('同じ名前の紹介元があります', 409);
        // 名前を変えたら、初回カルテの内訳もそろえる
        Db::transaction(function () use ($id, $name, $row) {
            Db::exec('UPDATE referral SET name = ? WHERE id = ?', [$name, $id]);
            Db::exec('UPDATE karte SET trigDetail = ? WHERE trig = ? AND trigDetail = ?', [$name, $row['kind'] === 'media' ? $row['trig'] : '業者紹介', $row['name']]);
        });
        $row['name'] = $name;
    }
    if ($trig !== null && $row['kind'] === 'media' && $trig !== $row['trig']) {
        // 媒体のきっかけを変えたら、その媒体から入った新患継続率の行もそろえる
        Db::transaction(function () use ($id, $trig, $row) {
            Db::exec('UPDATE referral SET trig = ? WHERE id = ?', [$trig, $id]);
            Db::exec('UPDATE karte SET trig = ? WHERE trig = ? AND trigDetail = ?', [$trig, $row['trig'], $row['name']]);
        });
    }
    if (array_key_exists('active', $b)) Db::exec('UPDATE referral SET active = ? WHERE id = ?', [Http::bool($b, 'active') ? 1 : 0, $id]);
    // 媒体を使う店舗（その店舗の予約ページへ直接の URL・QR ができる）。ある店舗のコードだけ残す
    if (array_key_exists('stores', $b)) {
        if ($row['kind'] !== 'media' || !is_array($b['stores']) || count($b['stores']) > 500) Http::error('bad request', 400);
        $valid = array_column(Db::all('SELECT code FROM store'), 'code');
        $pick = array_values(array_unique(array_filter(array_map('strval', $b['stores']), fn($c) => in_array($c, $valid, true))));
        Db::exec('UPDATE referral SET stores = ? WHERE id = ?', [$pick ? implode(',', $pick) : null, $id]);
    }
    Http::json(['ok' => true]);
}

function hq_settings_put(): never
{
    Auth::requireHq();
    Http::requireJson();
    $b = Http::body();
    try {
        $v = [
            'slotMinutes' => Http::int($b, 'slotMinutes', 5, 60),
            'newVisitSlots' => Http::int($b, 'newVisitSlots', 1, 8),
            'returnVisitSlots' => Http::int($b, 'returnVisitSlots', 1, 8),
            'webCutoffMinutes' => Http::int($b, 'webCutoffMinutes', 0, 1440),
            'phoneCutoffMinutes' => Http::int($b, 'phoneCutoffMinutes', 0, 1440),
            'phoneMarkRemaining' => Http::int($b, 'phoneMarkRemaining', 0, 20),
            'closeOnHolidays' => Http::bool($b, 'closeOnHolidays'),
            'adminExtraSlots' => Http::int($b, 'adminExtraSlots', 0, 8),
            'retentionDays' => Http::int($b, 'retentionDays', 7, 3650),
        ];
    } catch (HttpError) {
        Http::error('入力内容を確認してください', 400);
    }
    $cfg = Hours::parseHoursConfig($b['hours'] ?? null);
    if (!$cfg) Http::error('営業時間の形式が正しくありません', 400);
    if ($v['phoneCutoffMinutes'] > $v['webCutoffMinutes']) Http::error('電話受付の締切はWEB予約の締切以下にしてください', 400);
    Settings::global();
    Db::exec('UPDATE global_setting SET slotMinutes = ?, newVisitSlots = ?, returnVisitSlots = ?, webCutoffMinutes = ?, phoneCutoffMinutes = ?, phoneMarkRemaining = ?, closeOnHolidays = ?, adminExtraSlots = ?, retentionDays = ?, hours = ? WHERE id = 1',
        [$v['slotMinutes'], $v['newVisitSlots'], $v['returnVisitSlots'], $v['webCutoffMinutes'], $v['phoneCutoffMinutes'], $v['phoneMarkRemaining'], $v['closeOnHolidays'] ? 1 : 0, $v['adminExtraSlots'], $v['retentionDays'], json_encode($cfg, JSON_UNESCAPED_UNICODE)]);
    Http::json(['ok' => true]);
}

function hq_stores_post(): never
{
    Auth::requireHq();
    Http::requireJson();
    $b = Http::body();
    $code = trim((string)($b['code'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9_-]{2,20}$/', $code)) Http::error('店舗コードは英数字 2〜20 文字', 400);
    $name = trim((string)($b['name'] ?? ''));
    $phone = trim((string)($b['phone'] ?? ''));
    $password = (string)($b['password'] ?? '');
    if ($name === '' || mb_strlen($name) > 50 || $phone === '' || mb_strlen($phone) > 20) Http::error('入力内容を確認してください', 400);
    if ($p = Auth::passwordProblem($password, $code)) Http::error($p, 400);
    if (Db::one('SELECT id FROM admin_account WHERE code = ?', [$code])) Http::error('この店舗コードは既に使われています', 409);
    Db::transaction(function () use ($code, $name, $phone, $password) {
        $id = Db::newId();
        $next = (int)(Db::one('SELECT COALESCE(MAX(sortOrder), 0) + 1 AS n FROM store')['n'] ?? 1);
        Db::exec('INSERT INTO store (id, code, name, phone, sortOrder) VALUES (?, ?, ?, ?, ?)', [$id, $code, $name, $phone, $next]);
        Db::exec('INSERT INTO admin_account (id, code, passwordHash, role, storeId) VALUES (?, ?, ?, ?, ?)', [Db::newId(), $code, password_hash($password, PASSWORD_BCRYPT), 'store', $id]);
    });
    Http::json(['ok' => true]);
}

function hq_stores_put(): never
{
    Auth::requireHq();
    Http::requireJson();
    $b = Http::body();
    $code = (string)($b['code'] ?? '');
    $action = (string)($b['action'] ?? '');
    $store = Settings::findStoreByCode($code);
    if (!$store) Http::error('not found', 404);
    if ($action === 'toggle') {
        Db::exec('UPDATE store SET active = ? WHERE id = ?', [$store['active'] ? 0 : 1, $store['id']]);
    } elseif ($action === 'delete') {
        Db::exec('DELETE FROM store WHERE id = ?', [$store['id']]); // 予約表・予約・アカウントも外部キーで一緒に消える
    } elseif ($action === 'update') {
        $newCode = isset($b['newCode']) ? trim((string)$b['newCode']) : null;
        $name = isset($b['name']) ? trim((string)$b['name']) : null;
        $phone = isset($b['phone']) ? trim((string)$b['phone']) : null;
        if ($newCode !== null && !preg_match('/^[A-Za-z0-9_-]{2,20}$/', $newCode)) Http::error('bad request', 400);
        if (($name !== null && ($name === '' || mb_strlen($name) > 50)) || ($phone !== null && ($phone === '' || mb_strlen($phone) > 20))) Http::error('bad request', 400);
        if ($newCode !== null && $newCode !== $store['code']) {
            if (strtoupper($newCode) === 'HQ' || Db::one('SELECT id FROM admin_account WHERE code = ?', [$newCode])) Http::error('この店舗コードは既に使われています', 409);
        }
        $hqOnly = array_key_exists('hqOnly', $b) ? (Http::bool($b, 'hqOnly') ? 1 : 0) : (int)($store['hqOnly'] ?? 0);
        $jibaiOnly = array_key_exists('jibaiOnly', $b) ? (Http::bool($b, 'jibaiOnly') ? 1 : 0) : (int)($store['jibaiOnly'] ?? 0);
        Db::transaction(function () use ($store, $newCode, $name, $phone, $hqOnly, $jibaiOnly) {
            Db::exec('UPDATE store SET code = ?, name = ?, phone = ?, hqOnly = ?, jibaiOnly = ? WHERE id = ?', [$newCode ?? $store['code'], $name ?? $store['name'], $phone ?? $store['phone'], $hqOnly, $jibaiOnly, $store['id']]);
            if ($newCode !== null && $newCode !== $store['code']) {
                Db::exec('UPDATE admin_account SET code = ? WHERE storeId = ? AND role = ?', [$newCode, $store['id'], 'store']);
                // エリアの設定に入っている店舗コードもそろえる
                foreach (Db::all('SELECT id, storeCodes FROM area') as $a) {
                    $codes = array_filter(explode(',', (string)$a['storeCodes']));
                    if (!in_array($store['code'], $codes, true)) continue;
                    Db::exec('UPDATE area SET storeCodes = ? WHERE id = ?', [implode(',', array_map(fn($c) => $c === $store['code'] ? $newCode : $c, $codes)), $a['id']]);
                }
                // WEB 予約の URL・QR（集客経路）・キャンペーン、紹介元・媒体の「使う店舗」もそろえる
                foreach (['campaign', 'referral'] as $t) {
                    foreach (Db::all("SELECT id, stores FROM `$t` WHERE stores IS NOT NULL AND stores <> ''") as $r) {
                        $codes = array_filter(explode(',', (string)$r['stores']));
                        if (!in_array($store['code'], $codes, true)) continue;
                        Db::exec("UPDATE `$t` SET stores = ? WHERE id = ?", [implode(',', array_map(fn($c) => $c === $store['code'] ? $newCode : $c, $codes)), $r['id']]);
                    }
                }
            }
        });
    } elseif ($action === 'move') {
        // 同じまとまり（本部専用／同じエリア）の中で 1 つ上（dir=-1）か下（dir=1）と入れ替える
        $dir = (int)($b['dir'] ?? 0) < 0 ? -1 : 1;
        $all = Settings::storesInOrder();
        foreach ($all as $i => $r) Db::exec('UPDATE store SET sortOrder = ? WHERE id = ?', [$i + 1, $r['id']]);
        $group = fn($r) => (int)$r['jibaiOnly'] ? '#jibai' : ((int)$r['hqOnly'] ? '#hq' : $r['area']);
        $idx = array_search($store['id'], array_column($all, 'id'), true);
        $j = $idx === false ? false : $idx + $dir;
        if ($j !== false && isset($all[$j]) && $group($all[$j]) === $group($all[$idx])) {
            Db::exec('UPDATE store SET sortOrder = ? WHERE id = ?', [$j + 1, $all[$idx]['id']]);
            Db::exec('UPDATE store SET sortOrder = ? WHERE id = ?', [$idx + 1, $all[$j]['id']]);
        }
    } elseif ($action === 'area') {
        // エリアを付け替える（エリアの設定の店舗一覧から外して、選んだエリアの最後に足す。'' はエリア未設定）
        $areaName = trim((string)($b['area'] ?? ''));
        $target = $areaName === '' ? null : Db::one('SELECT id, storeCodes FROM area WHERE name = ?', [$areaName]);
        if ($areaName !== '' && !$target) Http::error('そのエリアはありません', 404);
        Db::transaction(function () use ($store, $target) {
            foreach (Db::all('SELECT id, storeCodes FROM area') as $a) {
                $codes = array_values(array_filter(explode(',', (string)$a['storeCodes']), fn($c) => $c !== '' && $c !== $store['code']));
                if ($target && $a['id'] === $target['id']) $codes[] = $store['code'];
                Db::exec('UPDATE area SET storeCodes = ? WHERE id = ?', [implode(',', $codes), $a['id']]);
            }
            $next = (int)(Db::one('SELECT COALESCE(MAX(sortOrder), 0) + 1 AS n FROM store')['n'] ?? 1);
            Db::exec('UPDATE store SET sortOrder = ? WHERE id = ?', [$next, $store['id']]);
        });
    } elseif ($action === 'listing') {
        // 店舗えらびページの情報（住所・地図の位置・載せるか）
        $address = mb_substr(trim((string)($b['address'] ?? '')), 0, 200);
        $lat = ($b['lat'] ?? '') === '' || ($b['lat'] ?? null) === null ? null : (float)$b['lat'];
        $lng = ($b['lng'] ?? '') === '' || ($b['lng'] ?? null) === null ? null : (float)$b['lng'];
        if (($lat !== null && ($lat < 20 || $lat > 46)) || ($lng !== null && ($lng < 122 || $lng > 154)) || (($lat === null) !== ($lng === null))) Http::error('地図の位置（緯度・経度）が正しくありません', 400);
        $pageCity = mb_substr(trim((string)($b['pageCity'] ?? '')), 0, 30);
        Db::exec('UPDATE store SET address = ?, lat = ?, lng = ?, listed = ?, pageCity = ? WHERE id = ?', [$address, $lat, $lng, !empty($b['listed']) ? 1 : 0, $pageCity !== '' ? $pageCity : null, $store['id']]);
    } elseif ($action === 'pageMove') {
        // 店舗えらびページの並びで 1 つ上・下へ（全店に 1 から番号を振り直す）
        $dir = (int)($b['dir'] ?? 0) < 0 ? -1 : 1;
        $list = array_values(Settings::pageSort(Settings::storesInOrder('1 = 1', [], false)));
        $idx = array_search($store['id'], array_column($list, 'id'), true);
        if ($idx !== false && isset($list[$idx + $dir])) [$list[$idx], $list[$idx + $dir]] = [$list[$idx + $dir], $list[$idx]];
        foreach ($list as $n => $r) Db::exec('UPDATE store SET pageOrder = ? WHERE id = ?', [$n + 1, $r['id']]);
    } elseif ($action === 'clearHours') {
        // 店舗だけの営業時間をやめて、全店共通の営業時間に戻す
        Db::exec('UPDATE store SET hoursOverride = NULL WHERE id = ?', [$store['id']]);
    } elseif ($action === 'reset') {
        $password = (string)($b['password'] ?? '');
        if ($p = Auth::passwordProblem($password, (string)$store['code'])) Http::error($p, 400);
        Db::exec('UPDATE admin_account SET passwordHash = ?, mustChange = 1 WHERE storeId = ? AND role = ?', [password_hash($password, PASSWORD_BCRYPT), $store['id'], 'store']);
        Auth::revoke('storeId = ? AND role = ?', [$store['id'], 'store']); // 今ログインしている画面も使えなくする
    } else {
        Http::error('bad request', 400);
    }
    Http::json(['ok' => true]);
}

/** 全店状況：指定日の全店舗の予約・来院・WEB・内訳・キャンセル */
function hq_overview(): never
{
    $s = Auth::requireViewAll();
    if ($s['role'] === 'acct') throw new HttpError(403, 'forbidden'); // 管轄MG は見るだけ。経理は使わない
    $today = Time::nowJst()['date'];
    $date = Http::query('date');
    if (!$date || !Time::isValidDate($date)) $date = $today;
    $setting = Settings::global();
    $stores = array_map([Settings::class, 'storeRow'], Settings::storesInOrder('active = 1', [], false));
    $rows = [];
    $sum = ['rAm' => 0, 'rPm' => 0, 'vAm' => 0, 'vPm' => 0, 'web' => 0, 'nw' => 0, 're' => 0, 'jb' => 0, 'th' => 0, 'cancel' => 0, 'noshow' => 0];
    foreach ($stores as $store) {
        $d = DayData::load($store, $setting, $date);
        $r = ['code' => $store['code'], 'name' => $store['name'], 'closed' => $d['day']['closed'], 'published' => $d['day']['published'],
            'rAm' => 0, 'rPm' => 0, 'vAm' => 0, 'vPm' => 0, 'web' => 0, 'nw' => 0, 're' => 0, 'jb' => 0, 'th' => 0,
            'cancel' => count(array_filter($d['cancels'], fn($c) => $c['kind'] !== 'CHANGE')), 'noshow' => count(array_filter($d['cancels'], fn($c) => $c['kind'] === 'NOSHOW'))];
        foreach ($d['cells'] as $c) {
            if (!Availability::isPatientText($c['text'])) continue;
            $a = Hours::isAm($d['sessions'], $c['time']);
            if ($a) $r['rAm']++; else $r['rPm']++;
            if ($c['visited']) { if ($a) $r['vAm']++; else $r['vPm']++; }
            if ($c['web'] && !Text::isContinuationText($c['text'])) $r['web']++;
            $cat = Text::categorize($c['text'], $c['menus'] ?? []); // メニューの「自賠」「第三者」も数える（予約表と同じ）
            if ($cat['isNew']) $r['nw']++;
            if ($cat['isRevisit']) $r['re']++;
            if ($cat['isJibai']) $r['jb']++;
            if ($cat['isThird']) $r['th']++;
        }
        foreach (array_keys($sum) as $k) $sum[$k] += $r[$k];
        $rows[] = $r;
    }
    Http::json(['date' => $date, 'today' => $today, 'rows' => $rows, 'sum' => $sum, 'storeCount' => count($stores)]);
}

/** プライバシーポリシーの文章（まだなければ body は空。画面が下書きを出す） */
function hq_privacy_get(): never
{
    Auth::requireHq();
    $r = Db::one("SELECT body, published, updatedAt, updatedBy FROM site_page WHERE k = 'privacy'");
    Http::json(['body' => $r['body'] ?? '', 'published' => (bool)(int)($r['published'] ?? 0), 'updatedAt' => $r['updatedAt'] ?? null, 'updatedBy' => $r['updatedBy'] ?? '']);
}

/** 保存・公開（{ body, published }）。【 】（まだ埋めていない所）が残っているうちは公開しない */
function hq_privacy_put(): never
{
    Auth::requireHq();
    Http::requireJson();
    $b = Http::body();
    $body = str_replace("\r\n", "\n", (string)($b['body'] ?? ''));
    if (mb_strlen($body) > 30000) Http::error('文章が長すぎます', 400);
    $published = Http::bool($b, 'published');
    if ($published && trim($body) === '') Http::error('文章を入れてください', 400);
    if ($published && str_contains($body, '【')) Http::error('【 】の所（まだ決まっていない所）が残っています。埋めてから公開してください', 400);
    $s = Auth::requireSession();
    $by = $s['role'] === 'hq' ? (string)((Auth::account()['name'] ?? '') ?: $s['code']) : $s['code'];
    Db::exec('INSERT INTO site_page (k, body, published, updatedAt, updatedBy) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE body = VALUES(body), published = VALUES(published), updatedAt = VALUES(updatedAt), updatedBy = VALUES(updatedBy)',
        ['privacy', $body, $published ? 1 : 0, Time::nowJstDateTime(), mb_substr($by, 0, 60)]);
    Http::json(['ok' => true]);
}

/** 新自の通知（メール）の送り先と、交通事故の相談 LINE の URL */
function hq_jibai_notify_get(): never
{
    Auth::requireHq();
    Http::json([
        'rows' => array_map(fn($r) => ['id' => $r['id'], 'area' => $r['area'], 'email' => $r['email'], 'label' => $r['label']], Db::all('SELECT * FROM jibai_notify ORDER BY sortOrder ASC')),
        'areas' => array_column(Db::all('SELECT name FROM area ORDER BY sortOrder ASC, name ASC'), 'name'),
        'consultLineUrl' => Settings::global()['consultLineUrl'],
        'notifyName' => Settings::global()['notifyName'],
        'mailFrom' => Mail::from(),
    ]);
}

/** 送り先をまとめて保存（{ rows: [{ area, email, label }] }） */
function hq_jibai_notify_put(): never
{
    Auth::requireHq();
    Http::requireJson();
    $rows = Http::body()['rows'] ?? null;
    if (!is_array($rows) || count($rows) > 50) Http::error('bad request', 400);
    $areas = array_column(Db::all('SELECT name FROM area'), 'name');
    $clean = [];
    foreach ($rows as $r) {
        $email = trim((string)($r['email'] ?? ''));
        if ($email === '') continue;
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 200) Http::error("メールアドレスが正しくありません：{$email}", 400);
        $area = (string)($r['area'] ?? '');
        if ($area !== '' && !in_array($area, $areas, true)) Http::error('エリアを選び直してください', 400);
        $clean[] = [$area, $email, mb_substr(trim((string)($r['label'] ?? '')), 0, 30)];
    }
    Db::transaction(function () use ($clean) {
        Db::exec('DELETE FROM jibai_notify');
        foreach ($clean as $i => [$area, $email, $label]) Db::exec('INSERT INTO jibai_notify (id, area, email, label, sortOrder) VALUES (?, ?, ?, ?, ?)', [Db::newId(), $area, $email, $label, $i]);
    });
    Http::json(['ok' => true]);
}

/** 送り先全員に試しのメールを送る */
function hq_jibai_notify_test(): never
{
    Auth::requireHq();
    Http::requireSameOrigin();
    $to = array_column(Db::all('SELECT email FROM jibai_notify'), 'email');
    if (!$to) Http::error('送り先がありません', 400);
    $n = Mail::send($to, '【試し】新自の通知メール', "新自（交通事故）の通知メールの試しです。\nこのメールが届いていれば、新自が来院したときにお知らせが届きます。\n\n※このメールは送信専用です。");
    Http::json(['ok' => true, 'sent' => $n, 'total' => count(array_unique($to))]);
}

/** 交通事故の相談 LINE の URL（{ url }。空＝バナーを出さない） */
function hq_consult_line_put(): never
{
    Auth::requireHq();
    Http::requireJson();
    $url = trim((string)(Http::body()['url'] ?? ''));
    if ($url !== '' && (!preg_match('#^https://[^\s<>"]+$#', $url) || strlen($url) > 300)) Http::error('URL は https:// から始まる形で入れてください', 400);
    Settings::global();
    Db::exec('UPDATE global_setting SET consultLineUrl = ? WHERE id = 1', [$url]);
    Http::json(['ok' => true]);
}

/** LINE 公式アカウント（新自の通知）：合言葉が入っているか・送り先・今月の通数（合言葉そのものは返さない） */
function hq_line_get(): never
{
    Auth::requireHq();
    $base = rtrim(Config::str('APP_URL'), '/');
    if ($base === '') $base = (Http::isHttps() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '');
    Http::json([
        'hasToken' => Line::token() !== '', 'hasSecret' => Line::secret() !== '',
        'webhookUrl' => $base . '/api/line/webhook',
        'targets' => array_map(fn($r) => [
            'id' => $r['id'], 'area' => $r['area'], 'label' => $r['label'], 'kind' => $r['kind'], 'linked' => $r['targetId'] !== null, 'active' => (bool)$r['active'],
            'code' => $r['targetId'] === null ? $r['code'] : null, 'codeExpires' => $r['targetId'] === null ? $r['codeExpires'] : null,
        ], Db::all('SELECT * FROM line_target ORDER BY sortOrder ASC, createdAt ASC')),
        'areas' => array_column(Db::all('SELECT name FROM area ORDER BY sortOrder ASC, name ASC'), 'name'),
        'quota' => Line::quota(),
    ]);
}

/** 合言葉を入れる（{ token?, secret? }。空の文字は「消す」） */
function hq_line_put(): never
{
    Auth::requireHq();
    Http::requireJson();
    $b = Http::body();
    Settings::global();
    foreach (['token' => ['lineToken', 400], 'secret' => ['lineSecret', 100]] as $k => [$col, $max]) {
        if (!array_key_exists($k, $b)) continue;
        $v = trim((string)$b[$k]);
        if (strlen($v) > $max || ($v !== '' && !preg_match('#^[A-Za-z0-9+/=._-]+$#', $v))) Http::error($k === 'token' ? 'チャネルアクセストークンが正しくありません' : 'チャネルシークレットが正しくありません', 400);
        Db::exec("UPDATE global_setting SET `$col` = ? WHERE id = 1", [$v]);
    }
    Http::json(['ok' => true]);
}

/** 送り先を足す（{ area, label }）：6 桁の番号を出す。24 時間のうちに公式アカウントへ送ってもらうと登録される */
function hq_line_target_post(): never
{
    Auth::requireHq();
    Http::requireJson();
    $b = Http::body();
    $area = (string)($b['area'] ?? '');
    if ($area !== '' && !in_array($area, array_column(Db::all('SELECT name FROM area'), 'name'), true)) Http::error('エリアを選び直してください', 400);
    $label = mb_substr(trim((string)($b['label'] ?? '')), 0, 30);
    if ($label === '') Http::error('名前を入れてください（例：静岡エリアMG）', 400);
    if ((int)Db::one('SELECT COUNT(*) AS n FROM line_target')['n'] >= 50) Http::error('送り先は 50 までです', 400);
    do { $code = sprintf('%06d', random_int(0, 999999)); } while (Db::one('SELECT id FROM line_target WHERE code = ?', [$code]));
    $id = Db::newId();
    Db::exec('INSERT INTO line_target (id, area, label, code, codeExpires, sortOrder) VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR), (SELECT n FROM (SELECT COUNT(*) AS n FROM line_target) t))', [$id, $area, $label, $code]);
    Http::json(['ok' => true, 'id' => $id, 'code' => $code]);
}

/** 送り先を消す（{ id }）・止める／再開（{ id, active }）・番号を出し直す（{ id, newCode: true }） */
function hq_line_target_put(): never
{
    Auth::requireHq();
    Http::requireJson();
    $b = Http::body();
    $r = Db::one('SELECT * FROM line_target WHERE id = ?', [(string)($b['id'] ?? '')]);
    if (!$r) Http::error('not found', 404);
    if (!empty($b['delete'])) { Db::exec('DELETE FROM line_target WHERE id = ?', [$r['id']]); Http::json(['ok' => true]); }
    if (array_key_exists('active', $b)) Db::exec('UPDATE line_target SET active = ? WHERE id = ?', [Http::bool($b, 'active') ? 1 : 0, $r['id']]);
    if (!empty($b['newCode'])) {
        do { $code = sprintf('%06d', random_int(0, 999999)); } while (Db::one('SELECT id FROM line_target WHERE code = ?', [$code]));
        Db::exec('UPDATE line_target SET code = ?, codeExpires = DATE_ADD(NOW(), INTERVAL 24 HOUR), targetId = NULL, kind = \'\' WHERE id = ?', [$code, $r['id']]);
        Http::json(['ok' => true, 'code' => $code]);
    }
    Http::json(['ok' => true]);
}

/** 登録済みの LINE 全部に試しの通知を送る */
function hq_line_test(): never
{
    Auth::requireHq();
    Http::requireSameOrigin();
    if (Line::token() === '') Http::error('チャネルアクセストークンを先に入れてください', 400);
    $to = array_column(Db::all('SELECT targetId FROM line_target WHERE active = 1 AND targetId IS NOT NULL'), 'targetId');
    if (!$to) Http::error('登録の済んだ送り先がありません', 400);
    $n = 0;
    foreach (array_unique($to) as $t) if (Line::push($t, "【試し】新自の通知の試しです。\nこれが届いていれば、新自が来院したときにここへお知らせが届きます。")) $n++;
    Http::json(['ok' => true, 'sent' => $n, 'total' => count(array_unique($to))]);
}

/** 新自の通知に出す患者様（{ mode: none | karte | surname | full }） */
function hq_notify_name_put(): never
{
    Auth::requireHq();
    Http::requireJson();
    $mode = (string)(Http::body()['mode'] ?? '');
    if (!in_array($mode, ['none', 'karte', 'surname', 'full'], true)) Http::error('bad request', 400);
    Settings::global();
    Db::exec('UPDATE global_setting SET notifyName = ? WHERE id = 1', [$mode]);
    Http::json(['ok' => true]);
}

// ---------- 経路別キャンペーン ----------

/** WEB 予約の URL・QR（集客経路）の一覧（キャンペーンつき・なし）・保険のご負担の目安・きっかけの選択肢・店舗 */
function hq_campaigns_get(): never
{
    Auth::requireHq();
    $storeCode = array_column(Db::all('SELECT id, code FROM store'), 'code', 'id');
    $rows = array_map(function ($c) use ($storeCode) {
        // WEB 予約の件数（新規＝はじめて・交通事故／既存＝通院中・1ヶ月以上ぶり）
        $byKind = [];
        foreach (Db::all('SELECT kind, COUNT(*) AS n FROM reservation WHERE campaign LIKE ? GROUP BY kind', ['%"id":"' . $c['id'] . '"%']) as $r) $byKind[$r['kind']] = (int)$r['n'];
        $res = array_sum($byKind);
        $resNew = ($byKind['NEW'] ?? 0) + ($byKind['ACCIDENT'] ?? 0);
        // 実際に来院したか（予約表の来院チェック）：来院・これからの予約・来院チェックなし（過ぎた日）・取消
        $today = Time::nowJst()['date'];
        $came = ['visited' => 0, 'visitedNew' => 0, 'upcoming' => 0, 'unchecked' => 0, 'cancelled' => 0];
        // 店舗別：WEB 予約（取消を除く）・そのうち新規・来院・来院した新規
        $byStore = [];
        foreach (Db::all('SELECT storeId, kind, status, visited, date FROM reservation WHERE campaign LIKE ?', ['%"id":"' . $c['id'] . '"%']) as $r) {
            $isNew = $r['kind'] === 'NEW' || $r['kind'] === 'ACCIDENT';
            $sc = $storeCode[$r['storeId']] ?? '';
            if ($sc !== '') {
                $b = &$byStore[$sc];
                $b ??= ['res' => 0, 'resNew' => 0, 'came' => 0, 'cameNew' => 0];
                if ($r['status'] !== 'CANCELLED') { $b['res']++; if ($isNew) $b['resNew']++; }
                if ((int)$r['visited']) { $b['came']++; if ($isNew) $b['cameNew']++; }
                unset($b);
            }
            if ((int)$r['visited']) { $came['visited']++; if ($isNew) $came['visitedNew']++; }
            elseif ($r['status'] === 'CANCELLED') $came['cancelled']++;
            elseif ($r['date'] >= $today) $came['upcoming']++;
            else $came['unchecked']++;
        }
        // 新患の人数と、そのうち 2 回目以降も来た（継続した）人数
        $kar = 0; $cont = 0;
        if ($c['trig'] !== '' && Campaign::detailOf($c) !== '') {
            foreach (Db::all("SELECT visits FROM karte WHERE trig = ? AND trigDetail = ? AND kind <> 'REVISIT'", [$c['trig'], Campaign::detailOf($c)]) as $k) {
                $kar++;
                $v = json_decode((string)$k['visits'], true) ?: [];
                if (!empty($v[0]['d'])) $cont++;
            }
        }
        return [
            'id' => $c['id'], 'code' => $c['code'], 'label' => $c['label'], 'trig' => (string)$c['trig'], 'trigDetail' => (string)($c['trigDetail'] ?? ''), 'story' => $c['route'] === 'story', 'stores' => Campaign::stores($c['stores'] ?? null),
            'hasContent' => (bool)(int)$c['hasContent'], 'active' => (bool)(int)$c['active'],
            'name' => $c['name'], 'description' => (string)($c['description'] ?? ''), 'showInsurance' => (bool)(int)$c['showInsurance'],
            'presetKind' => $c['presetKind'], 'from' => $c['fromDate'], 'to' => $c['toDate'], 'memo' => (string)($c['storeMemo'] ?? ''),
            'reservations' => $res, 'resNew' => $resNew, 'resExisting' => $res - $resNew, 'kartes' => $kar, 'continued' => $cont, 'came' => $came, 'byStore' => (object)$byStore,
        ];
    }, Db::all('SELECT * FROM campaign WHERE code IS NOT NULL ORDER BY createdAt ASC, id ASC'));
    // きっかけ：新患継続率のきっかけの選択肢から（内訳つきのもの＝紹介他事業・キャンペーン・イベント・業者紹介は使わない）
    // 内訳つきのきっかけ（紹介他事業・キャンペーン・イベント）も選べる（内訳を選ぶ）。業者紹介は紹介元の QR で使う
    $details = Campaign::detailChoices();
    $triggers = array_values(array_filter(Karte::options()['trigger'], fn($t) => !array_key_exists($t, Karte::DETAIL_FOR) || array_key_exists($t, $details)));
    Http::json(['rows' => $rows, 'insurance' => Campaign::insurance(), 'triggers' => $triggers, 'details' => (object)$details, 'detailRequired' => array_values(array_filter(array_keys(Karte::detailFor()), fn($t) => $t !== '業者紹介')),
        'stores' => array_map(fn($s) => ['code' => $s['code'], 'name' => $s['name'], 'area' => $s['area']], Settings::storesInOrder('active = 1 AND hqOnly = 0 AND jibaiOnly = 0', [], false))]);
}

/** URL・QR の追加・変更（id があれば変更。印は変えない）。キャンペーンを止める／再開は { id, active } だけでもよい */
function hq_campaigns_put(): never
{
    Auth::requireHq();
    Http::requireJson();
    $b = Http::body();
    $id = (string)($b['id'] ?? '');
    $row = $id !== '' ? Db::one('SELECT * FROM campaign WHERE id = ?', [$id]) : null;
    if ($id !== '' && !$row) Http::error('not found', 404);
    if ($row && count($b) === 2 && array_key_exists('active', $b)) {
        Db::exec('UPDATE campaign SET active = ? WHERE id = ?', [Http::bool($b, 'active') ? 1 : 0, $id]);
        Http::json(['ok' => true]);
    }
    $label = mb_substr(trim((string)($b['label'] ?? '')), 0, 60);
    if ($label === '') Http::error('URL の名前を入れてください（例：Instagram 広告、ギフトカード）', 400);
    if (Db::one('SELECT id FROM campaign WHERE code IS NOT NULL AND label = ? AND id <> ?', [$label, $id])) Http::error('同じ名前の URL があります', 409);
    $trig = (string)($b['trig'] ?? '');
    // 空白＝きっかけを決めない（その URL から来た初診の方のきっかけは、店舗が新患継続率で選ぶ）
    if (!array_key_exists('trig', $b)) Http::error('新患継続率のきっかけ（媒体）を選んでください', 400);
    $details = Campaign::detailChoices();
    if ($trig !== '' && (!in_array($trig, Karte::options()['trigger'], true) || (array_key_exists($trig, Karte::DETAIL_FOR) && !array_key_exists($trig, $details)))) Http::error('新患継続率のきっかけ（媒体）を選んでください', 400);
    // 内訳つきのきっかけは内訳を選ぶ（イベントは自由に書く）。ほかのきっかけの内訳は URL の名前
    $tDetail = '';
    if (array_key_exists($trig, $details)) {
        $tDetail = mb_substr(trim((string)($b['trigDetail'] ?? '')), 0, 60);
        // 紹介他事業・キャンペーン・イベントは内訳が必ず要る。チラシなどの内訳は選ばなくてもよい（なしなら URL の名前が内訳）
        $need = array_key_exists($trig, Karte::detailFor()) && $trig !== '業者紹介';
        if (($need && $tDetail === '') || ($tDetail !== '' && $details[$trig] !== null && !in_array($tDetail, $details[$trig], true))) Http::error("「{$trig}」の内訳を選んでください", 400);
    }
    $valid = array_column(Db::all('SELECT code FROM store'), 'code');
    $stores = is_array($b['stores'] ?? null) ? array_values(array_unique(array_filter(array_map('strval', $b['stores']), fn($c) => in_array($c, $valid, true)))) : [];
    $has = !empty($b['hasContent']);
    $name = mb_substr(trim((string)($b['name'] ?? '')), 0, 60);
    if ($has && $name === '') Http::error('キャンペーン名を入れてください', 400);
    $desc = mb_substr(trim((string)($b['description'] ?? '')), 0, 600);
    $memo = mb_substr(trim((string)($b['memo'] ?? '')), 0, 600);
    $kind = (string)($b['presetKind'] ?? '');
    if ($kind !== '' && !in_array($kind, Campaign::KINDS, true)) Http::error('はじめから選ぶ区分が正しくありません', 400);
    $from = (string)($b['from'] ?? ''); $to = (string)($b['to'] ?? '');
    if (($from !== '' && !Time::isValidDate($from)) || ($to !== '' && !Time::isValidDate($to))) Http::error('期間の日付が正しくありません', 400);
    if ($from !== '' && $to !== '' && $to < $from) Http::error('期間の終わりは始めより後にしてください', 400);
    // 前のキャンペーン名で予約された分の新患継続率の内訳もそろえる（URL の名前を変えたとき）
    // （内訳を URL の名前にしている URL だけ。内訳を選んだ URL は、ほかの入り方の方と見分けられないので直さない）
    if ($row && trim((string)($row['trigDetail'] ?? '')) === '' && $tDetail === '' && $row['label'] !== $label && $row['trig'] !== '') Db::exec('UPDATE karte SET trigDetail = ? WHERE trig = ? AND trigDetail = ?', [$label, $row['trig'], $row['label']]);
    if ($row && trim((string)($row['trigDetail'] ?? '')) === '' && $tDetail === '' && $row['trig'] !== $trig && $row['trig'] !== '' && $trig !== '') Db::exec('UPDATE karte SET trig = ? WHERE trig = ? AND trigDetail = ?', [$trig, $row['trig'], $label]);
    $vals = [$label, $trig, $tDetail, $stores ? implode(',', $stores) : null, $has ? 1 : 0, $name, $desc, !empty($b['showInsurance']) ? 1 : 0, $kind, $from, $to, $memo];
    $cols = 'label = ?, trig = ?, trigDetail = ?, stores = ?, hasContent = ?, name = ?, description = ?, showInsurance = ?, presetKind = ?, fromDate = ?, toDate = ?, storeMemo = ?';
    if ($row) {
        Db::exec("UPDATE campaign SET $cols WHERE id = ?", array_merge($vals, [$id]));
    } else {
        $id = Db::newId();
        $code = Campaign::newCode();
        Db::exec("INSERT INTO campaign SET id = ?, route = ?, code = ?, active = 1, createdAt = ?, $cols", array_merge([$id, 'c:' . $code, $code, Time::nowJstDateTime()], $vals));
    }
    Http::json(['ok' => true, 'id' => $id]);
}

/** URL・QR を消す（その URL は印のない予約ページになる。入っている予約には、予約したときの内容が残る） */
function hq_campaigns_delete(): never
{
    Auth::requireHq();
    Http::requireJson();
    // ストーリーズ用の URL は消さない（店舗のストーリー画像の画面で使っている）
    if (Db::one("SELECT id FROM campaign WHERE id = ? AND route = 'story'", [(string)(Http::body()['id'] ?? '')])) Http::error('ストーリーズ用の URL は消せません（名前・きっかけは「直す」で変えられます）', 400);
    Db::exec('DELETE FROM campaign WHERE id = ?', [(string)(Http::body()['id'] ?? '')]);
    Http::json(['ok' => true]);
}

/** 保険のご負担の目安（全部のキャンペーンで共通。保険の改定のときに直す） */
function hq_insurance_put(): never
{
    Auth::requireHq();
    Http::requireJson();
    $rows = Campaign::cleanInsurance(Http::body()['rows'] ?? null);
    Settings::global();
    Db::exec('UPDATE global_setting SET insuranceTable = ? WHERE id = 1', [json_encode($rows, JSON_UNESCAPED_UNICODE)]);
    Http::json(['ok' => true, 'rows' => $rows]);
}

/** キャンペーン専用の URL の一覧（Excel）：店舗えらび用と店舗別 */
function hq_campaigns_export(): never
{
    Auth::requireHq();
    $names = array_column(Db::all('SELECT code, name FROM store WHERE active = 1 AND hqOnly = 0 AND jibaiOnly = 0'), 'name', 'code');
    $rows = [];
    foreach (Db::all("SELECT * FROM campaign WHERE code IS NOT NULL ORDER BY createdAt ASC, id ASC") as $c) {
        $camp = (int)$c['hasContent'] ? $c['name'] : '';
        $rows[] = [$c['label'], $c['trig'], $camp, '（店舗えらび）', '', Campaign::url((string)$c['code'])];
        $codes = Campaign::stores($c['stores'] ?? null) ?: array_keys($names);
        foreach ($codes as $sc) if (isset($names[$sc])) $rows[] = [$c['label'], $c['trig'], $camp, $sc, $names[$sc], Campaign::url((string)$c['code'], $sc)];
    }
    $bytes = Xlsx::build('WEB予約URL', 'WEB予約の URL・QR（集客経路）　（出力 ' . Time::nowJst()['date'] . '）', ['URL の名前', '新患継続率のきっかけ', 'キャンペーン', '店舗コード', '店舗', 'URL'], $rows);
    header('Cache-Control: no-store');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header("Content-Disposition: attachment; filename=\"campaign_urls.xlsx\"; filename*=UTF-8''" . rawurlencode('WEB予約URL_' . Time::nowJst()['date']) . '.xlsx');
    echo $bytes;
    exit;
}

/**
 * 本部：WEB 予約の設定チェック（店舗ごとに、済んでいない設定を一覧にする。読み取りだけ）
 * 電話番号・住所・地図の位置・店舗えらびへの掲載・施術者・初回／再来の担当・この先 2 週間のシフト・患者一覧・初期パスワード・見本の店舗
 */
function hq_setup_check(): never
{
    Auth::requireHq();
    $setting = Settings::global();
    $today = Time::nowJst()['date'];
    $out = [];
    foreach (Db::all('SELECT * FROM store WHERE active = 1 AND hqOnly = 0 AND jibaiOnly = 0 ORDER BY sortOrder, code') as $st) {
        $sid = $st['id'];
        $ng = [];
        $add = function (string $key, string $label, string $fix) use (&$ng): void { $ng[] = ['key' => $key, 'label' => $label, 'fix' => $fix]; };
        $digits = preg_replace('/\D/', '', (string)$st['phone']);
        $sample = preg_match('/サンプル|見本/u', (string)$st['name']) === 1;
        if ($sample) $add('sample', '見本の店舗が残っています', '本部の店舗一覧で停止・削除するか、店舗名・電話番号などを実際の店舗に直してください。');
        if ($digits === '' || str_contains($digits, '000000')) $add('phone', '電話番号が空か、見本のままです', '本部の店舗一覧で電話番号を直してください（予約ページの電話の帯・確認メッセージに出ます）。');
        if (trim((string)$st['address']) === '') $add('address', '住所が入っていません', '本部の「店舗えらびページ」で住所を入れてください。');
        if ($st['lat'] === null || $st['lng'] === null) $add('map', '地図の位置が入っていません', '本部の「店舗えらびページ」で地図の位置を入れてください（近い順に並べるのに使います）。');
        if (!(int)$st['listed']) $add('listed', '店舗えらびページに載せていません', '本部の「店舗えらびページ」で「載せる」にしてください。');
        $members = Db::all("SELECT id, startDate, endDate, canFirst, canRevisit FROM staff_member WHERE storeId = ? AND role = 'THERAPIST' AND active = 1", [$sid]);
        if (!$members) {
            $add('staff', '施術者が登録されていません', '店舗の画面の「店舗設定」→「スタッフ・シフト」で施術者を登録してください（シフト・担当・WEB の枠数に使います）。');
        } else {
            if (!array_filter($members, fn($m) => (int)$m['canFirst'])) $add('first', '「初回を担当する」人がいません', '店舗の画面の「店舗設定」→「スタッフ・シフト」でチェックを付けてください（付けないと、新規の WEB 予約を同じ時間にいくつでも受けます）。');
            if (!array_filter($members, fn($m) => (int)$m['canRevisit'])) $add('revisit', '「再来を担当する」人がいません', '店舗の画面の「店舗設定」→「スタッフ・シフト」でチェックを付けてください（付けないと、再来の WEB 予約を同じ時間にいくつでも受けます）。');
            // この先 2 週間の営業日で、シフトが 1 人も入っていない日
            $have = [];
            foreach (Db::all('SELECT DISTINCT date FROM shift WHERE storeId = ? AND date BETWEEN ? AND ?', [$sid, $today, Time::addDays($today, 13)]) as $r) $have[$r['date']] = true;
            $miss = [];
            for ($i = 0; $i < 14; $i++) {
                $d = Time::addDays($today, $i);
                if (isset($have[$d])) continue;
                $day = Settings::dayRow(Db::one('SELECT * FROM day_status WHERE storeId = ? AND date = ?', [$sid, $d]));
                if (Settings::storeSessions($st, $setting, $d, Settings::closedOf($day))) $miss[] = $d;
            }
            if ($miss) $add('shift', 'この先 2 週間でシフトが入っていない日が ' . count($miss) . ' 日あります（' . implode('・', array_map(fn($d) => (int)substr($d, 5, 2) . '/' . (int)substr($d, 8, 2), array_slice($miss, 0, 5))) . (count($miss) > 5 ? ' ほか' : '') . '）', 'シフト表で入れてください（入っていない日は全員出勤として WEB の枠を数えるため、休みの人の分まで予約が入ります）。');
        }
        if (!$st['patientsImportedAt']) $add('patients', '患者一覧（診察券番号）を取り込んでいません', '店舗の画面の「店舗設定」→「患者一覧（診察券番号 → 氏名）」で取り込んでください（診察券番号から氏名が出ます）。');
        $acc = Db::one("SELECT passwordHash FROM admin_account WHERE storeId = ? AND role = 'store' AND active = 1 LIMIT 1", [$sid]);
        if ($acc && password_verify('password', (string)$acc['passwordHash'])) $add('password', '店舗のパスワードが初期のままです', '本部の店舗一覧の「PW再設定」で変えてください（初期のままだと、ほかの人がログインできてしまいます）。');
        $out[] = ['code' => $st['code'], 'name' => $st['name'], 'issues' => $ng];
    }
    // サーバー：設定ファイル（データベースの合言葉が入っている）は本人だけが読める権限（600 か 400）に
    $server = [];
    $cfg = dirname(__DIR__) . '/config.php';
    if (is_file($cfg)) {
        $perm = fileperms($cfg) & 0777;
        if ($perm & 0077) $server[] = ['key' => 'configPerm', 'label' => '設定ファイル（app/config.php）の権限が ' . sprintf('%o', $perm) . ' です', 'fix' => 'サーバーパネルの「ファイルマネージャ」で app/config.php の権限（パーミッション）を「600」にしてください（本人だけが読める）。'];
    }
    Http::json(['stores' => $out, 'server' => $server, 'checkedAt' => Time::nowJstDateTime()]);
}

/** 本部：相談 LINE のバナーが押された回数（直近 6 か月。月ごと・店舗えらびページ／各店舗の予約ページ） */
function hq_line_clicks(): never
{
    Auth::requireHq();
    $today = Time::nowJst()['date'];
    $from = date('Y-m-01', strtotime(substr($today, 0, 7) . '-01 -5 months'));
    $names = array_column(Db::all('SELECT code, name FROM store'), 'name', 'code');
    $months = [];
    foreach (Db::all('SELECT SUBSTRING(date, 1, 7) AS m, page, storeCode, SUM(n) AS n FROM line_click WHERE date >= ? GROUP BY m, page, storeCode', [$from]) as $r) {
        $m = $r['m'];
        $months[$m] ??= ['month' => $m, 'stores' => 0, 'storePages' => 0, 'byStore' => []];
        if ($r['page'] === 'stores') $months[$m]['stores'] += (int)$r['n'];
        else {
            $months[$m]['storePages'] += (int)$r['n'];
            $months[$m]['byStore'][] = ['name' => $names[$r['storeCode']] ?? $r['storeCode'], 'n' => (int)$r['n']];
        }
    }
    foreach ($months as &$x) usort($x['byStore'], fn($a, $b) => $b['n'] <=> $a['n']);
    unset($x);
    krsort($months);
    Http::json(['months' => array_values($months)]);
}
