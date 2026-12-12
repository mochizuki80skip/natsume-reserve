<?php
// 管理画面 API（店舗・本部共通）。/api/admin/...
declare(strict_types=1);

// ---------- ログイン ----------
function adm_login(): never
{
    if (!RateLimit::allow('login:' . Http::clientIp(), 20, 10 * 60)) Http::error('しばらくしてからお試しください', 429);
    Http::requireJson();
    $b = Http::body();
    $code = trim((string)($b['code'] ?? ''));
    $password = (string)($b['password'] ?? '');
    // アカウントごとにも、間違えた回数を制限する（接続元を変えながらの総当たりを防ぐ。正しくログインした回数は数えない）
    $acctKey = 'login-fail:' . mb_strtolower(mb_substr($code, 0, 40));
    if (RateLimit::blocked($acctKey, 10)) Http::error('パスワードを何度も間違えたため、しばらく（10 分ほど）ログインできません', 429);
    $acc = Db::one('SELECT a.*, s.active AS storeActive, s.hqOnly AS storeHqOnly FROM admin_account a LEFT JOIN store s ON s.id = a.storeId WHERE a.code = ?', [$code]);
    // 無いコードでも同じだけ時間をかける（コードがあるかどうかを時間で見分けられないように）
    $ok = password_verify($password, $acc['passwordHash'] ?? '$2y$10$dEC3I38/6tr2s7SJZDa8Ou36BOv.fG9AphRnKh9Rz8pQaYXR7ZH9G') && $acc;
    if (!$ok) RateLimit::hit($acctKey, 10 * 60);
    if (!$ok || ($acc['role'] === 'store' && !(int)$acc['storeActive']) || !(int)($acc['active'] ?? 1)) Http::error('店舗コード（ID）またはパスワードが違います', 401);
    // 本部専用の店舗は、店舗のアカウントではログインできない（本部のアカウントで切り替えて使う）
    if ($acc['role'] === 'store' && (int)($acc['storeHqOnly'] ?? 0)) Http::error('この店舗は本部専用です。本部のアカウントでログインしてください', 403);
    // 決まりに合わないパスワード（短い・簡単・初期のまま）なら、変更をお願いする
    $weak = Auth::passwordProblem($password, (string)$acc['code']) !== null;
    Db::exec('UPDATE admin_account SET lastLoginAt = ?' . ($weak ? ', mustChange = 1' : '') . ' WHERE id = ?', [Time::nowJstDateTime(), $acc['id']]);
    Auth::setSessionCookie(['accountId' => $acc['id'], 'role' => in_array($acc['role'], ['hq', 'mg', 'acct'], true) ? $acc['role'] : 'store', 'storeId' => $acc['storeId'], 'code' => $acc['code']]);
    Http::json(['ok' => true]);
}

function adm_logout(): never
{
    Http::requireSameOrigin();
    $s = Auth::session();
    Auth::clearSessionCookie();
    $to = ($s && $s['role'] === 'store') ? '/admin/login/' . rawurlencode($s['code']) : '/admin/login';
    Http::redirect($to);
}

/** 本部の店舗切替（フォーム POST） */
function adm_switch(): never
{
    Http::requireSameOrigin();
    $s = Auth::requireSession();
    if ($s['role'] !== 'hq' && $s['role'] !== 'mg') Http::error('forbidden', 403);
    $code = (string)($_POST['store'] ?? '');
    $st = Settings::findStoreByCode($code);
    if (!$st || !Auth::canOpenStore($s, $st)) Http::error('not found', 404);
    Auth::setStoreCookie($code);
    $back = (string)($_POST['back'] ?? '/admin');
    Http::redirect(str_starts_with($back, '/admin') ? $back : '/admin');
}

/** 画面の共通情報（ログイン状態・表示中の店舗・本部なら店舗一覧） */
/** 自賠請求の提出のアラート（画面に出すだけ） */
function adm_jibai_alert(array $s, ?array $store): ?array
{
    try {
        Jibai::ensureTables();
        $setting = Settings::global();
        $now = Time::nowJst();
        $today = $now['date'];
        if ($s['role'] === 'store') return $store ? Jibai::alertFor($store, $setting, $today, (int)$now['minutes']) : null;
        if ($s['role'] !== 'hq' && $s['role'] !== 'mg') return null;
        $list = $s['role'] === 'mg' ? Auth::mgStores() : Settings::storesInOrder('active = 1 AND hqOnly = 0', [], false);
        $out = [];
        foreach ($list as $st) {
            $a = Jibai::alertFor($st, $setting, $today, (int)$now['minutes']);
            if ($a) $out[] = ['code' => $st['code'], 'name' => $st['name']] + $a;
        }
        return $out ? ['stores' => $out] : null;
    } catch (Throwable $e) {
        error_log('[jibai alert] ' . $e->getMessage());
        return null;
    }
}

function adm_me(): never
{
    $s = Auth::requireSession();
    $store = Auth::resolveStore($s);
    // 店舗切り替えに出す店舗：本部＝全店、管轄MG＝管轄エリアの店舗
    // 店舗切り替えに出す店舗：本部＝全店、管轄MG＝全店（管轄の店舗に印。管轄外は見るだけ）。本部専用の店舗は本部だけ
    $list = $s['role'] === 'hq' ? Settings::storesInOrder() : ($s['role'] === 'mg' ? Settings::storesInOrder('hqOnly = 0') : []);
    $mine = $s['role'] === 'mg' ? array_column(Auth::mgStores(), 'code') : [];
    $stores = array_map(fn($r) => ['code' => $r['code'], 'name' => $r['name'], 'active' => (bool)$r['active'], 'area' => $r['area'] ?? '', 'hqOnly' => (bool)($r['hqOnly'] ?? 0), 'jibaiOnly' => (bool)($r['jibaiOnly'] ?? 0), 'mine' => $s['role'] !== 'mg' || in_array($r['code'], $mine, true)], $list);
    Http::json([
        // 本部にだけ出す注意（config.php の SESSION_SECRET が見本のままだと、ログインを偽造されるおそれがある）
        'warnings' => $s['role'] === 'hq' && stripos(Config::str('SESSION_SECRET'), 'change-me') !== false ? ['config.php の SESSION_SECRET が見本の値のままです。長いランダムな文字に変えてください（変えると全員ログインし直しになります）。'] : [],
        'session' => ['code' => $s['code'], 'role' => $s['role'], 'name' => $s['role'] !== 'store' ? (Auth::account()['name'] ?? '') : '', 'canManage' => $s['role'] === 'hq' && (int)(Auth::account()['canManage'] ?? 0) === 1, 'area' => $s['role'] === 'mg' ? (string)(Auth::account()['area'] ?? '') : ''],
        'store' => $store ? ['id' => $store['id'], 'code' => $store['code'], 'name' => $store['name'], 'active' => (bool)$store['active'], 'jibaiOnly' => (bool)($store['jibaiOnly'] ?? 0), 'readOnly' => !Auth::canEditStore($s, $store)] : null,
        'stores' => $stores,
        'today' => Time::nowJst()['date'],
        // パスワードの変更のお願い（本部・管轄MG・経理は変えるまで使えない。店舗は案内だけ）と、操作がないときのログアウトの時間
        'passwordChange' => Auth::FORCE_PASSWORD_CHANGE && (bool)(int)(Db::one('SELECT mustChange FROM admin_account WHERE id = ?', [$s['accountId']])['mustChange'] ?? 0),
        'idleMinutes' => intdiv(Auth::IDLE[$s['role']] ?? 1800, 60),
        // 個人情報の大量の出力・表示で止めた警告（本部だけ。直近 7 日）
        'accessAlerts' => $s['role'] === 'hq' ? AccessLog::recentAlerts() : 0,
        // 本部：バックアップを設定しているのに、2 日以上送れていない
        'backupStale' => $s['role'] === 'hq' && (fn($b) => ($b['email'] !== '' || $b['hasKey']) && $b['stale'])(Backup::status()),
        // 本部：今日、お客様への SMS が 1 日の上限に達して送らなかった店舗
        'smsLimitStores' => $s['role'] === 'hq' ? PublicApi::smsLimitStores() : [],
        'smsEnabled' => Sms::enabled(),
        // 新自（交通事故）の事故日・事故内容の未入力（メニューの「新患継続率」に赤い数字で出す）
        'accidentMissing' => $store && !(int)($store['jibaiOnly'] ?? 0) ? Karte::accidentMissing($store['id']) : 0,
        // 新患継続率（今月・先月）の未入力の行の数（メニューの「新患継続率」に黄色の数字）
        'karteMissing' => $store && !(int)($store['jibaiOnly'] ?? 0) ? Karte::missingRowCount($store['id']) : 0,
        // 自賠請求の提出のアラート（店舗：今の店舗の分。本部・管轄MG：未提出の店舗の一覧。管轄MG は管轄の店舗だけ）
        'jibaiAlert' => adm_jibai_alert($s, $store),
        // 新自・新三の 2ヶ月経過で、継続・中止・終了をまだ選んでいない件数（店舗＝自店舗、管轄MG＝管轄の店舗、本部＝全店）
        'accidentTwoMonths' => adm_two_month_count($s, $store),
        // 離反者リストの管理・理由の未入力（今月と先月。店舗の画面の「離反」に赤い数字）
        'churnMissing' => $store && !(int)($store['jibaiOnly'] ?? 0) ? adm_churn_missing($store) : 0,
    ]);
}

function adm_two_month_count(array $s, ?array $store): int
{
    if ($s['role'] === 'store') return $store ? Karte::twoMonthPending([$store['id']]) : 0;
    if ($s['role'] === 'mg') return Karte::twoMonthPending(array_column(Auth::mgStores(), 'id'));
    if ($s['role'] === 'hq') return Karte::twoMonthPending(null);
    return 0;
}

/** 離反者リストの今月・先月で、管理も理由も入っていない件数。リストは 1 時間に 1 回まで予約表から作り直す */
function adm_churn_missing(array $store): int
{
    $today = Time::nowJst()['date'];
    $months = [substr(Time::addMonths(substr($today, 0, 7) . '-01', -1), 0, 7), substr($today, 0, 7)];
    $key = 'churnSync:' . $store['id'];
    $at = Db::one('SELECT v FROM app_meta WHERE k = ?', [$key])['v'] ?? '';
    if ($at === '' || (int)$at < time() - 3600) {
        try { foreach ($months as $ym) Churn::sync($store, $ym); } catch (Throwable $e) { error_log('[churn] ' . $e->getMessage()); }
        Db::exec('REPLACE INTO app_meta (k, v) VALUES (?, ?)', [$key, (string)time()]);
    }
    return (int)(Db::one("SELECT COUNT(*) AS n FROM churn WHERE storeId = ? AND churnDate BETWEEN ? AND ? AND manage = '' AND reason = '' AND dismissed = 0 AND bookedDate IS NULL", [$store['id'], $months[0] . '-01', $today])['n'] ?? 0);
}

// ---------- 予約表 ----------
function adm_day(): never
{
    $ctx = Auth::context();
    $date = Http::query('date', '');
    if (!Time::isValidDate($date)) Http::error('bad date', 400);
    $setting = Settings::global();
    $d = DayData::load($ctx['store'], $setting, $date);
    $today = Time::nowJst()['date'];
    Http::json(['data' => $d, 'storeName' => $ctx['store']['name'], 'storeCode' => $ctx['store']['code'], 'published' => PublicApi::isPublished($ctx['store'], $date, $today, $d['day']['published']), 'today' => $today]);
}

/** セルの一括保存。text が空なら削除 */
function adm_cells_put(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $date = Http::date($b, 'date');
    $cells = $b['cells'] ?? null;
    if (!is_array($cells) || count($cells) > 500) Http::error('bad request', 400);
    $sid = $ctx['store']['id'];
    $beds = (int)$ctx['store']['beds'];
    $conflicts = [];
    $back = [];
    $by = (string)($ctx['session']['code'] ?? '');
    Db::transaction(function () use ($cells, $sid, $beds, $date, &$conflicts, &$back, $by) {
        $touched = [];
        $restored = [];
        foreach ($cells as $c) {
            if (!is_array($c)) throw new HttpError(400, 'bad request');
            $time = Http::int($c, 'time', 0, 1440);
            $bed = Http::int($c, 'bed', 0, 20);
            $text = mb_substr(trim((string)($c['text'] ?? '')), 0, 100);
            if ($bed > $beds) continue;
            // 予約表の画面のお名前は「カルテNo 姓」（フルネームは出さない）。画面の文字のまま送られてきたら変更なし（フルネームを短い形で上書きしない）
            $cur = Db::one('SELECT c.text, c.reservationId, c.cardNo, r.cardNo AS rCardNo FROM cell c LEFT JOIN reservation r ON r.id = c.reservationId WHERE c.storeId = ? AND c.date = ? AND c.time = ? AND c.bed = ?', [$sid, $date, $time, $bed]);
            $curCard = $cur ? ((string)($cur['cardNo'] ?? '') !== '' ? (string)$cur['cardNo'] : ($cur['rCardNo'] ?? null)) : null;
            $curLabel = $cur ? Pii::cellLabel($sid, (string)$cur['text'], $curCard) : '';
            if ($cur && $text !== '' && $text === $curLabel) continue;
            // 画面の文字に書き足したとき（「様」「（初診）」・メモなど）は、フルネームに戻して保存する（同じ人のまま。WEB予約を取り消さない）
            if ($cur) $text = Pii::unmaskCell($sid, $text, (string)$cur['text'], $curCard);
            // カルテNo を入れて「1600 見本」になった入力は、患者一覧などのフルネームで保存する（数え方は今までどおり氏名でも）
            $inCard = Text::halfNo((string)($c['cardNo'] ?? ''));
            if ($inCard !== '') $text = Pii::fromCard($sid, $text, $inCard, adm_card_name($sid, patient_no($inCard)));
            // 「元に戻す」「このセルに戻す」などで画面の文字（「カルテNo 姓」）が送られてきたら、このセルの記録にあるフルネームで戻す
            if (Pii::isNameCell($text) && $text === mb_substr(trim((string)($c['text'] ?? '')), 0, 100)) {
                foreach (Db::all('SELECT `before`, `after` FROM cell_log WHERE storeId = ? AND date = ? AND time = ? AND bed = ? ORDER BY createdAt DESC LIMIT 20', [$sid, $date, $time, $bed]) as $lgv) {
                    foreach ([(string)$lgv['before'], (string)$lgv['after']] as $v) {
                        if ($v !== '' && $v !== $text && Pii::cellLabel($sid, $v) === $text) { $text = $v; break 2; }
                    }
                }
            }
            // 画面が古いまま WEB予約のセル・ほかの端末が先に入れたセルを上書きしないようにする（prev＝画面が最後に知っていた内容）
            if (array_key_exists('prev', $c)) {
                $ct = trim((string)($cur['text'] ?? '')); $pv = trim((string)$c['prev']);
                $known = $pv === $ct || ($cur && $pv === $curLabel); // 画面が知っているのは「カルテNo 姓」の文字
                // 画面では空きだったセルに、ほかの端末が先に別の内容を入れていたら、上書きしない（同じ人の打ち足し・打ち直しは OK）
                $other = $pv === '' && $ct !== '' && ($text === '' || (!str_starts_with($text, $ct) && !str_starts_with($ct, $text)));
                if ($cur && !$known && $ct !== $text && ($cur['reservationId'] || $other)) {
                    $conflicts[] = ['time' => $time, 'bed' => $bed, 'text' => $curLabel];
                    continue;
                }
            }
            // 入力・書き換え・消したことをすべて記録する（変更の履歴と「元に戻す」用。どのアカウントで操作したかも残す）
            $was = Db::one('SELECT text, reservationId, menus, staff, visited, phone, cardNo FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$sid, $date, $time, $bed]);
            $wasText = trim((string)($was['text'] ?? ''));
            adm_log_cell_change($sid, $date, $time, $bed, $wasText, $text, $by, $was);
            if ($text === '') {
                $old = Db::one('SELECT reservationId FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$sid, $date, $time, $bed]);
                if ($old && $old['reservationId']) $touched[$old['reservationId']] = true;
                Db::exec('DELETE FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$sid, $date, $time, $bed]);
            } else {
                $old = Db::one('SELECT reservationId FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$sid, $date, $time, $bed]);
                Db::exec('INSERT INTO cell (id, storeId, date, time, bed, text) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE text = VALUES(text)', [Db::newId(), $sid, $date, $time, $bed, $text]);
                // 診察券番号から氏名に置き換えた入力は、その番号（カルテNo）もセルに残す（離反などを番号で数えるため。画面には出さない）
                $cardNo = preg_replace('/\D/', '', mb_convert_kana((string)($c['cardNo'] ?? ''), 'n'));
                // 消した予約を、同じ場所に同じ氏名で入れ直した（元に戻す）ときは、WEB 予約・メニュー・担当・来院チェックも戻す（1 時間以内）
                if ($wasText === '') {
                    $lg = Db::one("SELECT id, snap FROM cell_log WHERE storeId = ? AND date = ? AND time = ? AND bed = ? AND `after` = '' AND `before` = ? AND snap IS NOT NULL AND createdAt >= ? ORDER BY createdAt DESC LIMIT 1",
                        [$sid, $date, $time, $bed, $text, date('Y-m-d H:i:s', strtotime(Time::nowJstDateTime()) - 3600)]);
                    // 画面は「カルテNo 姓」なので、その形で戻されたら、消す前のフルネームで戻す
                    if (!$lg) {
                        foreach (Db::all("SELECT l.id, l.snap, l.`before`, r.cardNo AS rCardNo FROM cell_log l LEFT JOIN reservation r ON r.id = JSON_UNQUOTE(JSON_EXTRACT(l.snap, '$.rid')) WHERE l.storeId = ? AND l.date = ? AND l.time = ? AND l.bed = ? AND l.`after` = '' AND l.createdAt >= ? ORDER BY l.createdAt DESC LIMIT 5",
                            [$sid, $date, $time, $bed, date('Y-m-d H:i:s', strtotime(Time::nowJstDateTime()) - 3600)]) as $cand) {
                            $snapCard = (string)((json_decode((string)($cand['snap'] ?? ''), true) ?: [])['cardNo'] ?? '');
                            if (Pii::cellLabel($sid, (string)$cand['before'], $snapCard !== '' ? $snapCard : $cand['rCardNo']) === $text) {
                                $text = (string)$cand['before'];
                                if ($cand['snap'] !== null) $lg = $cand; // メニュー・担当・WEB予約なども戻す（記録があるときだけ）
                                Db::exec('UPDATE cell SET text = ? WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$text, $sid, $date, $time, $bed]);
                                Db::exec("UPDATE cell_log SET `after` = ? WHERE storeId = ? AND date = ? AND time = ? AND bed = ? AND `before` = '' AND byCode = ? ORDER BY createdAt DESC LIMIT 1", [$text, $sid, $date, $time, $bed, $by]);
                                break;
                            }
                        }
                    }
                    $sn = $lg ? json_decode((string)$lg['snap'], true) : null;
                    if (is_array($sn)) {
                        $rid = $sn['rid'] ?? null;
                        // WEB 予約は、その予約がまだこの日時・ベッドのままのときだけつなぎ直す
                        if ($rid && !Db::one('SELECT id FROM reservation WHERE id = ? AND storeId = ? AND date = ? AND time = ? AND bed = ?', [$rid, $sid, $date, $time, $bed])) $rid = null;
                        Db::exec('UPDATE cell SET reservationId = ?, menus = ?, staff = ?, visited = ?, phone = ?, cardNo = ? WHERE storeId = ? AND date = ? AND time = ? AND bed = ?',
                            [$rid, (string)($sn['menus'] ?? ''), (string)($sn['staff'] ?? ''), (int)($sn['visited'] ?? 0), $sn['phone'] ?? null, $sn['cardNo'] ?? null, $sid, $date, $time, $bed]);
                        if ($rid) { Db::exec("UPDATE reservation SET status = 'BOOKED', cancelledAt = NULL, cancelledBy = NULL, cancelNote = NULL WHERE id = ?", [$rid]); $restored[$rid] = [$time, $bed]; adm_res_visited_sync($rid); }
                        Db::exec('UPDATE cell_log SET snap = NULL WHERE id = ?', [$lg['id']]);
                        $back[] = ['time' => $time, 'bed' => $bed, 'menus' => DayData::menusOf((string)($sn['menus'] ?? '')), 'staff' => (string)($sn['staff'] ?? ''), 'visited' => (bool)($sn['visited'] ?? 0), 'web' => (bool)$rid];
                    }
                }
                // 別の人の名前に書き換えたら、前の人の情報（電話番号・WEB予約・メニュー・担当・来院チェック）は外す
                //（（初診）を付けた・外しただけ、「様」や回数（様6 など）を足した・打ち足しただけなら同じ人なので残す。2 枠目の文字どうしの書き換えも残す）
                if ($wasText !== '' && !Text::isContinuationText($wasText) && !Karte::isSamePerson($wasText, $text)) {
                    Db::exec("UPDATE cell SET phone = NULL, cardNo = NULL, reservationId = NULL, menus = '', staff = '', visited = 0 WHERE storeId = ? AND date = ? AND time = ? AND bed = ?", [$sid, $date, $time, $bed]);
                    if ($old && $old['reservationId']) { $touched[$old['reservationId']] = true; adm_res_visited_sync($old['reservationId']); }
                }
                if ($cardNo !== '' && strlen($cardNo) <= 20) Db::exec('UPDATE cell SET cardNo = ? WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$cardNo, $sid, $date, $time, $bed]);
            }
        }
        // 元に戻した WEB 予約の 2 枠目（上記初診対応など）も、その予約につなぎ直す
        $step = (int)Settings::global()['slotMinutes'];
        foreach ($restored as $rid => [$rt, $rb]) {
            $nx = Db::one('SELECT id, text FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$sid, $date, $rt + $step, $rb]);
            if ($nx && Text::isContinuationText((string)$nx['text'])) Db::exec('UPDATE cell SET reservationId = ? WHERE id = ?', [$rid, $nx['id']]);
            unset($touched[$rid]);
        }
        // WEB予約の氏名のセルが無くなったら（消した・別の人に書き換えた）、その予約は取消扱いにする。
        // 残った 2 枠目（上記初診対応など）は、その予約から外す（WEB の印や予約の確認に出ないように）
        foreach (array_keys($touched) as $rid) {
            $n = 0;
            foreach (Db::all('SELECT text FROM cell WHERE reservationId = ?', [$rid]) as $rc) if (!Text::isContinuationText((string)$rc['text'])) $n++;
            if ($n === 0) {
                adm_res_cancelled($rid, $by, '予約表でセルを消した・別の人の名前に書き換えた');
                Db::exec('UPDATE cell SET reservationId = NULL WHERE reservationId = ?', [$rid]);
            }
        }
    });
    // 戻したセルのメニュー・来院チェックを新患継続率の行にも反映する
    foreach ($back as $x) Karte::reflectCell(Auth::context()['store'], $date, $x['time'], $x['bed']);
    // 保存したセルの画面の文字（「カルテNo 姓」）と、同じお名前のセル（重複のお知らせ用）
    $savedKeys = [];
    foreach ($cells as $c) if (is_array($c) && trim((string)($c['text'] ?? '')) !== '') $savedKeys[] = (int)($c['time'] ?? 0) . ':' . (int)($c['bed'] ?? 0);
    Http::json(['ok' => true, 'conflicts' => $conflicts, 'restored' => $back, 'saved' => DayData::labelsFor((string)$sid, $date, array_values(array_unique($savedKeys)))]);
}

/** 予約表のセルのメニュー（{ date, time, bed, menus: ["矯正", ...] }）。氏名の入ったセルだけ */
function adm_cell_menus_put(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $date = Http::date($b, 'date');
    $time = Http::int($b, 'time', 0, 1440);
    $bed = Http::int($b, 'bed', 1, 20);
    $list = $b['menus'] ?? null;
    if (!is_array($list) || count($list) > 10) Http::error('bad request', 400);
    $menus = [];
    foreach ($list as $m) {
        $m = mb_substr(trim((string)$m), 0, 20);
        if ($m !== '' && !in_array($m, $menus, true)) $menus[] = $m;
    }
    $cell = Db::one('SELECT id, text, staff FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$ctx['store']['id'], $date, $time, $bed]);
    if (!$cell || trim((string)$cell['text']) === '') Http::error('先に氏名を入力してください', 404);
    Db::exec('UPDATE cell SET menus = ? WHERE id = ?', [$menus ? json_encode($menus, JSON_UNESCAPED_UNICODE) : '', $cell['id']]);
    // 2回目・3回目などを付けたら、担当が空なら初回を担当したスタッフを入れる（同姓同名で決められないときは「担当を確認」）
    $staff = (string)$cell['staff'];
    $check = false;
    if ($staff === '' && Karte::hasCountMenu($menus)) {
        $fv = Karte::firstVisitOf($ctx['store'], (string)$cell['text'], $date);
        if ($fv['ambiguous']) $check = true;
        elseif ($fv['row'] && $fv['row']['staff'] !== '') { $staff = $fv['row']['staff']; Db::exec('UPDATE cell SET staff = ? WHERE id = ?', [$staff, $cell['id']]); }
    }
    Karte::reflectCell($ctx['store'], $date, $time, $bed);
    Http::json(['ok' => true, 'menus' => $menus, 'staff' => $staff, 'staffCheck' => $check]);
}

/** 担当者をまとめて付ける・外す（{ date, cells: [{time, bed}], staff: "名前" | "" }）。氏名の入ったセルだけ */
function adm_cell_staff_put(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $date = Http::date($b, 'date');
    $list = $b['cells'] ?? null;
    if (!is_array($list) || count($list) === 0 || count($list) > 200) Http::error('bad request', 400);
    $staff = mb_substr(trim((string)($b['staff'] ?? '')), 0, 30);
    $n = 0;
    foreach ($list as $c) {
        if (!is_array($c)) Http::error('bad request', 400);
        $time = Http::int($c, 'time', 0, 1440);
        $bed = Http::int($c, 'bed', 1, 20);
        $cell = Db::one('SELECT id, text FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$ctx['store']['id'], $date, $time, $bed]);
        if (!$cell || trim((string)$cell['text']) === '' || Text::isContinuationText((string)$cell['text']) || Availability::isBlockMark((string)$cell['text'])) continue;
        Db::exec('UPDATE cell SET staff = ? WHERE id = ?', [$staff, $cell['id']]);
        Karte::reflectCell($ctx['store'], $date, $time, $bed);
        $n++;
    }
    Http::json(['ok' => true, 'updated' => $n]);
}

/** 担当者ごとの数（{ month: YYYY-MM }）。来院チェック済みの予約だけ数える */
function adm_staff_counts(): never
{
    $ctx = Auth::context();
    $store = $ctx['store'];
    $ym = Http::query('month', '');
    if (!Time::isValidMonth($ym)) Http::error('月が正しくありません', 400);
    $dates = Time::datesOfMonth($ym);
    $cells = Db::all('SELECT date, text, menus, staff FROM cell WHERE storeId = ? AND date BETWEEN ? AND ? AND bed > 0 AND visited = 1', [$store['id'], $dates[0], $dates[count($dates) - 1]]);
    $out = [];
    $row = fn() => ['total' => 0, 'new' => 0, 'revisit' => 0, 'jibai' => 0, 'third' => 0, 'counts' => [], 'firsts' => 0, 'reached2' => 0, 'days' => []];
    foreach ($cells as $c) {
        $text = (string)$c['text'];
        if (!Availability::isPatientText($text)) continue;
        $s = (string)$c['staff'];
        $out[$s] ??= $row();
        $out[$s]['total']++;
        $out[$s]['days'][$c['date']] = ($out[$s]['days'][$c['date']] ?? 0) + 1; // 日ごとの人数
        $cat = Text::categorize($text, DayData::menusOf((string)$c['menus'])); // メニューの「自賠」「第三者」も数える（予約表と同じ）
        if ($cat['isThird']) $out[$s]['third']++;
        elseif ($cat['isNew'] && !$cat['isJibai']) $out[$s]['new']++;
        if ($cat['isNew'] && $cat['isJibai']) $out[$s]['jibai']++;
        if ($cat['isRevisit']) $out[$s]['revisit']++;
        foreach (DayData::menusOf((string)$c['menus']) as $m) if (preg_match('/^\d+回目$/u', $m)) $out[$s]['counts'][$m] = ($out[$s]['counts'][$m] ?? 0) + 1;
    }
    // 2回目到達率：その月に初回（初診・再来）を担当した患者様のうち、2回目に来た割合（初回カルテ集計から）
    Karte::sync($store, $ym);
    foreach (Db::all('SELECT staff, visits FROM karte WHERE storeId = ? AND date BETWEEN ? AND ?', [$store['id'], $dates[0], $dates[count($dates) - 1]]) as $k) {
        $s = (string)$k['staff'];
        $out[$s] ??= $row();
        $out[$s]['firsts']++;
        $v = json_decode((string)$k['visits'], true);
        if (is_array($v) && !empty($v[0]['d'])) $out[$s]['reached2']++;
    }
    $rows = [];
    foreach ($out as $name => $r) $rows[] = ['staff' => $name] + $r;
    // 店舗設定のスタッフの並び順（登録されていない名前・担当なしは後ろ、その中は多い順）
    $order = array_flip(array_column(Db::all('SELECT name FROM staff_member WHERE storeId = ? ORDER BY sortOrder ASC, id ASC', [$store['id']]), 'name'));
    $pos = fn($r) => $r['staff'] === '' ? PHP_INT_MAX : ($order[$r['staff']] ?? PHP_INT_MAX - 1);
    usort($rows, fn($a, $b) => $pos($a) <=> $pos($b) ?: $b['total'] <=> $a['total']);
    $oldest = Time::addDays(Time::nowJst()['date'], -Settings::global()['retentionDays']);
    Http::json(['month' => $ym, 'dates' => $dates, 'rows' => array_map(fn($r) => ['days' => (object)$r['days']] + $r, $rows), 'partial' => $dates[0] < $oldest]);
}

/** 新しく入った WEB予約（管理画面のお知らせ用）。since より後に受け付けた分を返す。since が無ければ今の時刻だけ返す */
function adm_web_new_get(): never
{
    $ctx = Auth::context();
    $sid = $ctx['store']['id'];
    $now = Time::nowJstDateTime();
    $since = (string)($_GET['since'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $since)) Http::json(['now' => $now, 'items' => []]);
    $rows = Db::all('SELECT id, resNo, date, time, bed, kind, name FROM reservation WHERE storeId = ? AND status = ? AND createdAt >= ? ORDER BY createdAt ASC LIMIT 20', [$sid, 'BOOKED', $since]);
    // お知らせも予約表と同じく、姓と予約番号だけ（フルネームは出さない）
    $items = array_map(fn($r) => ['id' => $r['id'], 'date' => $r['date'], 'time' => (int)$r['time'], 'bed' => (int)$r['bed'], 'kind' => $r['kind'], 'name' => Text::surname((string)$r['name']), 'no' => PublicApi::resNoText($r['resNo'] ?? null)], $rows);
    Http::json(['now' => $now, 'items' => $items]);
}

/** 日付の公開/非公開・臨時休業（終日・午前・午後）・メモ・枠数の上書き */
function adm_days_put(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $date = Http::date($b, 'date');
    $sid = $ctx['store']['id'];
    $row = Db::one('SELECT * FROM day_status WHERE storeId = ? AND date = ?', [$sid, $date]);
    $set = [];
    $params = [];
    if (array_key_exists('published', $b)) { if ($b['published'] !== null && !is_bool($b['published'])) Http::error('bad request', 400); $set[] = 'published = ?'; $params[] = $b['published'] === null ? null : ($b['published'] ? 1 : 0); }
    if (array_key_exists('closed', $b)) { $set[] = 'closed = ?'; $params[] = Http::bool($b, 'closed') ? 1 : 0; }
    // 臨時休業の午前だけ・午後だけ（null で取り消し）と、予約ページに出すお知らせの一言
    if (array_key_exists('closedPart', $b)) { if (!in_array($b['closedPart'], [null, 'AM', 'PM'], true)) Http::error('bad request', 400); $set[] = 'closedPart = ?'; $params[] = $b['closedPart']; }
    if ((array_key_exists('closed', $b) || array_key_exists('closedPart', $b)) && $ctx['session']['role'] === 'store') { $set[] = 'closedBy = NULL'; $set[] = 'closedAck = 1'; }
    if (array_key_exists('closedNote', $b)) { $set[] = 'closedNote = ?'; $params[] = mb_substr(trim((string)$b['closedNote']), 0, 100); }
    if (array_key_exists('memo', $b)) { $set[] = 'memo = ?'; $params[] = mb_substr((string)$b['memo'], 0, 500); }
    foreach (['capacityAm', 'capacityPm'] as $k) {
        if (array_key_exists($k, $b)) { $set[] = "$k = ?"; $params[] = $b[$k] === null ? null : Http::int($b, $k, 0, 20); }
    }
    if (!$row) {
        Db::exec('INSERT INTO day_status (id, storeId, date) VALUES (?, ?, ?)', [Db::newId(), $sid, $date]);
    }
    if ($set) Db::exec('UPDATE day_status SET ' . implode(', ', $set) . ' WHERE storeId = ? AND date = ?', array_merge($params, [$sid, $date]));
    $day = Settings::dayRow(Db::one('SELECT * FROM day_status WHERE storeId = ? AND date = ?', [$sid, $date]));
    Http::json(['ok' => true, 'day' => $day]);
}

/** 来院チェックの ON/OFF */
function adm_visit_put(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $date = Http::date($b, 'date');
    $time = Http::int($b, 'time', 0, 1440);
    $bed = Http::int($b, 'bed', 1, 20);
    $visited = Http::bool($b, 'visited');
    $n = Db::exec('UPDATE cell SET visited = ? WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$visited ? 1 : 0, $ctx['store']['id'], $date, $time, $bed]);
    $exists = Db::one('SELECT id FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$ctx['store']['id'], $date, $time, $bed]);
    if (!$exists) Http::error('セルが空です', 404);
    Karte::reflectCell($ctx['store'], $date, $time, $bed);
    adm_res_visited_sync(Db::one('SELECT reservationId FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$ctx['store']['id'], $date, $time, $bed])['reservationId'] ?? null);
    Http::json(['ok' => true, 'updated' => $n]);
}

// ---------- キャンセル名簿 ----------
function adm_cancel_post(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $date = Http::date($b, 'date');
    $time = Http::int($b, 'time', 0, 1440);
    $bed = Http::int($b, 'bed', 1, 20);
    $kind = $b['kind'] ?? '';
    if (!in_array($kind, ['ADVANCE', 'NOSHOW'], true)) Http::error('bad request', 400);
    $memo = mb_substr(trim((string)($b['memo'] ?? '')), 0, 200);
    $nextDate = trim((string)($b['nextDate'] ?? ''));
    if ($nextDate !== '' && !Time::isValidDate($nextDate)) Http::error('日付の形式が正しくありません', 400);
    $sid = $ctx['store']['id'];
    $step = Settings::global()['slotMinutes'];
    $cell = Db::one('SELECT * FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$sid, $date, $time, $bed]);
    if (!$cell || trim($cell['text']) === '') Http::error('セルが空です', 404);
    // ご家族（お連れ様）と一緒の WEB 予約は、同じグループのほかの方もまとめてキャンセルできる（withGroup）
    $others = [];
    if (!empty($b['withGroup']) && $cell['reservationId']) {
        $g = Db::one('SELECT groupId FROM reservation WHERE id = ?', [$cell['reservationId']]);
        if ($g && $g['groupId']) {
            foreach (Db::all("SELECT id FROM reservation WHERE groupId = ? AND id <> ? AND status = 'BOOKED'", [$g['groupId'], $cell['reservationId']]) as $r) {
                // その方の 1 枠目のセル（2 枠目の「上記初診対応」などは一緒に消える）
                foreach (Db::all('SELECT * FROM cell WHERE storeId = ? AND reservationId = ? ORDER BY date ASC, time ASC', [$sid, $r['id']]) as $oc) {
                    if (!Text::isContinuationText($oc['text'])) { $others[] = $oc; break; }
                }
            }
        }
    }
    $logIds = [];
    Db::transaction(function () use (&$logIds, $sid, $step, $cell, $others, $kind, $ctx, $memo, $nextDate) {
        foreach (array_merge([$cell], $others) as $i => $c) {
            $next = Db::one('SELECT * FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$sid, $c['date'], (int)$c['time'] + $step, (int)$c['bed']]); // 下が 2 枠目の文字なら一緒に（画面と同じ決め方）
            $cont = ($next && Text::isContinuationText($next['text'])) ? $next : null;
            $logId = Db::newId();
            $logIds[] = $logId;
            Db::exec('INSERT INTO cancel_log (id, storeId, date, time, bed, name, contText, kind, source, reservationId, byCode, memo, nextDate, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $logId, $sid, $c['date'], (int)$c['time'], (int)$c['bed'], $c['text'], $cont['text'] ?? null, $kind, $c['reservationId'] ? 'WEB' : 'MANUAL', $c['reservationId'], $ctx['session']['code'],
                $i === 0 ? ($memo !== '' ? $memo : null) : 'お連れ様とまとめてキャンセル', $i === 0 && $nextDate !== '' ? $nextDate : null, Time::nowJstDateTime(),
            ]);
            // 2 回押した・ほかの端末で先にキャンセルしたときは、名簿に 2 回残さない
            if (Db::exec('DELETE FROM cell WHERE id = ?', [$c['id']]) === 0) throw new HttpError(409, 'この予約は、ほかの端末で先にキャンセルか移動されています。予約表を確かめてください');
            if ($cont) Db::exec('DELETE FROM cell WHERE id = ?', [$cont['id']]);
            adm_log_event($sid, $c['date'], (int)$c['time'], (int)$c['bed'], 'CANCEL', trim((string)$c['text']), '', (string)$ctx['session']['code'],
                ($kind === 'NOSHOW' ? '無断キャンセル' : 'キャンセル（事前連絡）') . ($c['reservationId'] ? '・WEB予約' : '') . ($i > 0 ? '・お連れ様とまとめて' : ''));
            if ($c['reservationId']) adm_res_cancelled($c['reservationId'], (string)$ctx['session']['code'], $kind === 'NOSHOW' ? '無断キャンセル（予約表）' : 'キャンセル（予約表の「キャンセル・予約変更」）');
        }
    });
    Http::json(['ok' => true, 'log' => Db::one('SELECT * FROM cancel_log WHERE id = ?', [$logIds[0]]), 'count' => count($logIds)]);
}

/**
 * 予約を別の日・時間に移動（{ date, time, bed, toDate, toTime }）。ベッドは空いているところを自動で選ぶ。
 * 予約表でセルをマウスで動かしたときは toBed（置いたベッド）が付く。そのベッドが空いていなければ動かさない。
 * 「元に戻す」のときは revertLogId（動かしたときの予約変更の記録）が付き、記録を消して元の場所へ戻す。
 * 氏名・2 枠目（上記初診対応など）・WEB 予約の情報（電話番号など）・予約ログの日時をまとめて移す
 */
function adm_move_post(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $date = Http::date($b, 'date');
    $toDate = Http::date($b, 'toDate');
    try {
        $time = Http::int($b, 'time', 0, 1440);
        $bed = Http::int($b, 'bed', 1, 20);
        $toTime = Http::int($b, 'toTime', 0, 1440);
        $wantBed = isset($b['toBed']) ? Http::int($b, 'toBed', 1, 20) : null;
    } catch (HttpError) {
        Http::error('入力内容を確認してください', 400);
    }
    $allowOver = !empty($b['allowOver']); // 予約サイトの枠がいっぱいでも、空いているベッド（管理側だけのベッド）に入れる
    $memo = mb_substr(trim((string)($b['memo'] ?? '')), 0, 200);
    $revertLogId = (string)($b['revertLogId'] ?? '');
    $store = $ctx['store'];
    $sid = $store['id'];
    $setting = Settings::global();
    $step = $setting['slotMinutes'];
    $cell = Db::one('SELECT * FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$sid, $date, $time, $bed]);
    if (!$cell || trim($cell['text']) === '') Http::error('セルが空です', 404);
    // 2 枠目：下のセルが「上記初診対応」などなら一緒に動かす（画面と同じ決め方。氏名に（初診）が無くても、下に 2 枠目があれば 2 枠）
    $next = Db::one('SELECT * FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$sid, $date, $time + $step, $bed]);
    $cont = ($next && Text::isContinuationText($next['text'])) ? $next : null;
    $need = $cont ? 2 : 1;
    // 元に戻すとき：動かした方と違う予約が入っていたら戻さない（ほかの端末で入れ替わったとき）
    $expect = trim((string)($b['expectText'] ?? ''));
    // WEB予約のセルは画面に姓だけを出しているので、姓だけの文字とも比べる
    $expOk = $expect === '' || trim((string)$cell['text']) === $expect
        || Pii::cellLabel($sid, (string)$cell['text'], (string)($cell['cardNo'] ?? '') !== '' ? (string)$cell['cardNo'] : (!empty($cell['reservationId']) ? (Db::one('SELECT cardNo FROM reservation WHERE id = ?', [$cell['reservationId']])['cardNo'] ?? null) : null)) === $expect;
    if (!$expOk) Http::error('動かした先の予約が、ほかの端末で別の内容に変わっているため元に戻せません。予約表を確かめてください', 409);

    // 移動先の時間が、その日の予約表にあるか（管理側だけの枠も可）
    $day = Settings::dayRow(Db::one('SELECT * FROM day_status WHERE storeId = ? AND date = ?', [$sid, $toDate]));
    $times = Hours::slotTimes(Settings::storeSessions($store, $setting, $toDate, Settings::closedOf($day)), $step, true);
    for ($k = 0; $k < $need; $k++) {
        if (!in_array($toTime + $k * $step, $times, true)) Http::error($k === 0 ? 'その日のその時間は予約表にありません（休診日・営業時間外）' : '2 枠目の時間が営業時間外になるため移動できません', 409);
    }

    $locks = array_values(array_unique(["reserve:$sid:$date", "reserve:$sid:$toDate"]));
    sort($locks);
    foreach ($locks as $l) {
        $g = Db::one('SELECT GET_LOCK(?, 10) AS ok', [$l]);
        if (!$g || (int)$g['ok'] !== 1) Http::error('混み合っています。もう一度お試しください', 503);
    }
    try {
        $moved = Db::transaction(function () use ($sid, $store, $setting, $date, $toDate, $toTime, $need, $step, $cell, $cont, $allowOver, $memo, $ctx, $wantBed, $revertLogId) {
            // 予約サイトに出している枠（施術者の人数）がいっぱいなら、確認なしでは入れない
            if (!$allowOver) {
                $left = adm_slot_left($store, $setting, $toDate, $toTime, $need, [$cell['id'], $cont['id'] ?? '']);
                if ($left !== null && $left <= 0) throw new HttpError(409, 'この時間は予約サイトの枠（施術者の人数）がいっぱいです。枠を超えて入れる場合は「枠を超えて入れる」にチェックしてください。');
            }
            // 空いているベッド：移動先の枠がすべて空で、ブロックもかかっていないベッド（番号の小さい順）
            $targetTimes = [];
            for ($k = 0; $k < $need; $k++) $targetTimes[] = $toTime + $k * $step;
            $busy = [];
            foreach (Db::all('SELECT time, bed, text, id FROM cell WHERE storeId = ? AND date = ? AND time IN (' . Db::inList($targetTimes) . ')', array_merge([$sid, $toDate], $targetTimes)) as $c) {
                // 移動元そのもの（同じ日に少しずらす場合）は空きとして扱う
                if ($c['id'] === $cell['id'] || ($cont && $c['id'] === $cont['id'])) continue;
                if (trim($c['text']) !== '') $busy[(int)$c['bed']] = true;
            }
            foreach (Db::all('SELECT startTime, endTime, beds FROM slot_block WHERE storeId = ? AND date = ?', [$sid, $toDate]) as $bk) {
                foreach ($targetTimes as $t) {
                    if ($t < (int)$bk['startTime'] || $t >= (int)$bk['endTime']) continue;
                    foreach (PublicApi::blockBeds((string)$bk['beds'], Settings::allBeds($store)) as $bb) $busy[$bb] = true;
                }
            }
            $free = array_values(array_filter(Settings::allBeds($store), fn($x) => !isset($busy[$x])));
            if ($wantBed !== null) {
                if (!in_array($wantBed, Settings::allBeds($store), true)) throw new HttpError(409, 'そのベッドは予約表にありません');
                if (!in_array($wantBed, $free, true)) throw new HttpError(409, $need === 2 ? '置いた場所（2 枠ぶん）に別の予約・ブロックがあるため動かせません' : '置いた場所に別の予約・ブロックがあるため動かせません');
                $toBed = $wantBed;
            } else {
                if (!$free) throw new HttpError(409, '移動先の時間は空いていません。別の時間を選んでください。');
                $toBed = $free[0];
            }
            // 同じ日の中で動かしたときは来院チェックもそのまま移す
            $visited = $toDate === $date ? (int)($cell['visited'] ?? 0) : 0;
            // 同じ予約をほかの端末で同時に動かした・キャンセルしたときは、2 か所にできないよう止める
            if (Db::exec('DELETE FROM cell WHERE id = ?', [$cell['id']]) === 0) throw new HttpError(409, 'この予約は、ほかの端末で先に動かされたかキャンセルされています。予約表を確かめてください');
            if ($cont) Db::exec('DELETE FROM cell WHERE id = ?', [$cont['id']]);
            // 移動先に空文字のセルが残っていれば消してから入れる
            Db::exec('DELETE FROM cell WHERE storeId = ? AND date = ? AND bed = ? AND time IN (' . Db::inList($targetTimes) . ')', array_merge([$sid, $toDate, $toBed], $targetTimes));
            Db::exec('INSERT INTO cell (id, storeId, date, time, bed, text, reservationId, menus, staff, visited, phone, cardNo) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [Db::newId(), $sid, $toDate, $toTime, $toBed, $cell['text'], $cell['reservationId'], (string)($cell['menus'] ?? ''), (string)($cell['staff'] ?? ''), $visited, $cell['phone'] ?? null, $cell['cardNo'] ?? null]);
            if ($cont) Db::exec('INSERT INTO cell (id, storeId, date, time, bed, text, reservationId) VALUES (?, ?, ?, ?, ?, ?, ?)', [Db::newId(), $sid, $toDate, $toTime + $step, $toBed, $cont['text'], $cont['reservationId']]);
            if ($cell['reservationId']) { Db::exec('UPDATE reservation SET date = ?, time = ?, bed = ? WHERE id = ?', [$toDate, $toTime, $toBed, $cell['reservationId']]); adm_res_visited_sync($cell['reservationId']); }
            // 新患継続率（初回カルテ）の自動の行も、予約と一緒に動かす（元の場所に残ると二重に数え、新自の知らせもまた出るため）。
            // 別の日へ動かしたときは来院チェックが外れるので、手を加えていない行は消す（その日に来院したら、また自動で入る）
            if ($toDate === $date) {
                Db::exec('UPDATE IGNORE karte SET srcTime = ?, srcBed = ? WHERE storeId = ? AND date = ? AND srcTime = ? AND srcBed = ? AND auto = 1', [$toTime, $toBed, $sid, $date, (int)$cell['time'], (int)$cell['bed']]);
            } else {
                Db::exec('DELETE FROM karte WHERE storeId = ? AND date = ? AND srcTime = ? AND srcBed = ? AND auto = 1 AND edited = 0', [$sid, $date, (int)$cell['time'], (int)$cell['bed']]);
            }
            // 元に戻す：動かしたときの「予約変更」の記録を消すだけ（新しい記録は作らない）
            $mvNote = '→ ' . ($toDate === $date ? '' : Time::formatDateJa($toDate, false) . ' ') . Time::minToHm($toTime) . ' ベッド' . $toBed . ($cell['reservationId'] ? '・WEB予約' : '');
            adm_log_event($sid, $date, (int)$cell['time'], (int)$cell['bed'], 'MOVE', trim((string)$cell['text']), '', (string)$ctx['session']['code'], ($revertLogId !== '' ? '予約変更を元に戻す ' : '') . $mvNote);
            if ($revertLogId !== '') {
                Db::exec("DELETE FROM cancel_log WHERE id = ? AND storeId = ? AND kind = 'CHANGE'", [$revertLogId, $sid]);
                return ['date' => $toDate, 'time' => $toTime, 'bed' => $toBed, 'slots' => $need, 'logId' => null];
            }
            // 同じ時間のままベッドだけを動かしたとき（解放ベッドの外へ移して枠を空けるなど、店舗の都合）は、予約変更に数えない
            //（依頼者の決定 2026-12-12。予約表の変更の履歴には「予約変更（移動）」で残る）
            if ($toDate === $date && $toTime === (int)$cell['time']) return ['date' => $toDate, 'time' => $toTime, 'bed' => $toBed, 'slots' => $need, 'logId' => null];
            // キャンセル・変更名簿に「予約変更」として残す（元の日の名簿に出る。予約表には戻せない）。
            // 同じ日の中で時間を変えたときは名簿には出さず（listed = 0）、予約変更の人数にだけ数える
            $logId = Db::newId();
            Db::exec('INSERT INTO cancel_log (id, storeId, date, time, bed, name, contText, kind, source, reservationId, byCode, memo, nextDate, nextTime, createdAt, listed) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $logId, $sid, $date, (int)$cell['time'], (int)$cell['bed'], $cell['text'], $cont['text'] ?? null, 'CHANGE', $cell['reservationId'] ? 'WEB' : 'MANUAL', $cell['reservationId'], $ctx['session']['code'], $memo !== '' ? $memo : null, $toDate, $toTime, Time::nowJstDateTime(), $toDate === $date ? 0 : 1,
            ]);
            return ['date' => $toDate, 'time' => $toTime, 'bed' => $toBed, 'slots' => $need, 'logId' => $logId];
        });
    } finally {
        foreach ($locks as $l) Db::one('SELECT RELEASE_LOCK(?) AS r', [$l]);
    }
    Http::json(['ok' => true, 'moved' => $moved]);
}

/**
 * その時間に予約サイトの枠（施術者の人数）があと何人分残っているか。$exclude のセル（動かす予約そのもの）は数えない。
 * 営業時間外は null
 */
function adm_slot_left(array $store, array $setting, string $date, int $time, int $need, array $exclude): ?int
{
    $day = Settings::dayRow(Db::one('SELECT * FROM day_status WHERE storeId = ? AND date = ?', [$store['id'], $date]));
    $cells = array_values(array_filter(Db::all('SELECT id, time, bed, text FROM cell WHERE storeId = ? AND date = ? AND bed > 0', [$store['id'], $date]), fn($c) => !in_array($c['id'], $exclude, true)));
    $in = PublicApi::buildInput($store, $setting, $date, $need >= 2 ? 'NEW' : 'RETURN', Settings::closedOf($day), $cells, null);
    $left = PHP_INT_MAX;
    for ($k = 0; $k < $need; $k++) {
        $t = $time + $k * $setting['slotMinutes'];
        $left = min($left, Availability::capacityAt($in, $t) - Availability::occupiedCountAt($in, $t));
    }
    return $left === PHP_INT_MAX ? null : $left;
}

/** 予約変更ダイアログ用：その日の時間ごとの「枠の残り」と「空いているベッド」（{ date, slots: 1|2, from: {date,time,bed} }） */
function adm_move_slots(): never
{
    $ctx = Auth::context();
    $store = $ctx['store'];
    $setting = Settings::global();
    $date = Http::query('date', '');
    if (!Time::isValidDate($date)) Http::error('日付が正しくありません', 400);
    $need = Http::query('slots') === '2' ? 2 : 1;
    $exclude = [];
    $fd = Http::query('fromDate', '');
    if ($fd === $date) {
        $ft = (int)Http::query('fromTime', '0');
        $fb = (int)Http::query('fromBed', '0');
        foreach (Db::all('SELECT id FROM cell WHERE storeId = ? AND date = ? AND bed = ? AND time IN (?, ?)', [$store['id'], $date, $fb, $ft, $ft + $setting['slotMinutes']]) as $c) $exclude[] = $c['id'];
    }
    $day = Settings::dayRow(Db::one('SELECT * FROM day_status WHERE storeId = ? AND date = ?', [$store['id'], $date]));
    $times = Hours::slotTimes(Settings::storeSessions($store, $setting, $date, Settings::closedOf($day)), $setting['slotMinutes'], true);
    $cells = array_values(array_filter(Db::all('SELECT id, time, bed, text FROM cell WHERE storeId = ? AND date = ? AND bed > 0', [$store['id'], $date]), fn($c) => !in_array($c['id'], $exclude, true)));
    $in = PublicApi::buildInput($store, $setting, $date, $need >= 2 ? 'NEW' : 'RETURN', Settings::closedOf($day), $cells, null);
    $out = [];
    foreach ($times as $t) {
        $ok = true;
        for ($k = 0; $k < $need; $k++) if (!in_array($t + $k * $setting['slotMinutes'], $times, true)) $ok = false;
        if (!$ok) continue;
        $left = PHP_INT_MAX;
        $beds = 0;
        foreach (Settings::allBeds($store) as $bb) {
            $free = true;
            for ($k = 0; $k < $need; $k++) if (isset($in['occupied'][Availability::key($t + $k * $setting['slotMinutes'], $bb)])) $free = false;
            if ($free) $beds++;
        }
        for ($k = 0; $k < $need; $k++) $left = min($left, Availability::capacityAt($in, $t) - Availability::occupiedCountAt($in, $t + $k * $setting['slotMinutes']));
        $out[] = ['time' => $t, 'left' => max(0, $left), 'beds' => $beds];
    }
    Http::json(['date' => $date, 'slots' => $out]);
}

/** その日の予約表の変更の履歴（新しい順。入力・書き換え・消した・キャンセル・移動。元に戻す用） */
function adm_cell_log_get(): never
{
    $ctx = Auth::context();
    $date = Http::query('date', '');
    if (!Time::isValidDate($date)) Http::error('日付が正しくありません', 400);
    $rows = Db::all('SELECT id, time, bed, `before`, `after`, byCode, createdAt, kind, note FROM cell_log WHERE storeId = ? AND date = ? ORDER BY createdAt DESC LIMIT 200', [$ctx['store']['id'], $date]);
    $sid = (string)$ctx['store']['id'];
    // お名前は「カルテNo 姓」（フルネームは出さない。「このセルに戻す」はサーバーの記録のフルネームで戻す）
    Http::json(['rows' => array_map(fn($r) => ['id' => $r['id'], 'time' => (int)$r['time'], 'bed' => (int)$r['bed'], 'before' => Pii::cellLabel($sid, (string)$r['before']), 'after' => Pii::cellLabel($sid, (string)$r['after']), 'byCode' => $r['byCode'], 'who' => adm_who((string)$r['byCode']), 'kind' => $r['kind'], 'note' => $r['note'], 'createdAt' => $r['createdAt']], $rows)]);
}

/** 名簿から予約表に戻す */
function adm_cancel_delete(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $id = (string)(Http::body()['id'] ?? '');
    $sid = $ctx['store']['id'];
    $log = Db::one('SELECT * FROM cancel_log WHERE id = ? AND storeId = ?', [$id, $sid]);
    if (!$log) Http::error('not found', 404);
    if ($log['kind'] === 'CHANGE') Http::error('予約変更の記録は予約表に戻せません（変更先の日に予約があります）', 409);
    $step = Settings::global()['slotMinutes'];
    $times = $log['contText'] ? [(int)$log['time'], (int)$log['time'] + $step] : [(int)$log['time']];
    // WEB 予約と同じ鍵をかけてから、元の枠が空いているかを確かめる（確かめたあとに WEB 予約が入って消してしまわないように）
    $lock = 'reserve:' . $sid . ':' . $log['date'];
    $g = Db::one('SELECT GET_LOCK(?, 10) AS ok', [$lock]);
    if (!$g || (int)$g['ok'] !== 1) Http::error('混み合っています。もう一度お試しください', 503);
    try {
    $busy = Db::all('SELECT text FROM cell WHERE storeId = ? AND date = ? AND bed = ? AND time IN (' . Db::inList($times) . ')', array_merge([$sid, $log['date'], $log['bed']], $times));
    foreach ($busy as $c) if (trim($c['text']) !== '') Http::error('元の枠に別の予約が入っているため戻せません。空けてから戻してください。', 409);
    if (!Db::one('SELECT id FROM cancel_log WHERE id = ?', [$log['id']])) Http::error('もう予約表に戻してあります', 409); // 2 回押したとき
    $by = (string)($ctx['session']['code'] ?? '');
    Db::transaction(function () use ($sid, $log, $times, $step, $by) {
        Db::exec("DELETE FROM cell WHERE storeId = ? AND date = ? AND bed = ? AND TRIM(text) = '' AND time IN (" . Db::inList($times) . ')', array_merge([$sid, $log['date'], $log['bed']], $times));
        $rid = $log['reservationId'] && Db::one('SELECT id FROM reservation WHERE id = ?', [$log['reservationId']]) ? $log['reservationId'] : null;
        Db::exec('INSERT INTO cell (id, storeId, date, time, bed, text, reservationId) VALUES (?, ?, ?, ?, ?, ?, ?)', [Db::newId(), $sid, $log['date'], $log['time'], $log['bed'], $log['name'], $rid]);
        if ($log['contText']) Db::exec('INSERT INTO cell (id, storeId, date, time, bed, text, reservationId) VALUES (?, ?, ?, ?, ?, ?, ?)', [Db::newId(), $sid, $log['date'], (int)$log['time'] + $step, $log['bed'], $log['contText'], $rid]);
        if ($rid) Db::exec('UPDATE reservation SET status = ?, cancelledAt = NULL, cancelledBy = NULL, cancelNote = NULL WHERE id = ?', ['BOOKED', $rid]);
        Db::exec('DELETE FROM cancel_log WHERE id = ?', [$log['id']]);
        adm_log_event($sid, $log['date'], (int)$log['time'], (int)$log['bed'], 'RESTORE', '', (string)$log['name'], $by, 'キャンセル名簿から予約表に戻した');
    });
    } finally {
        Db::one('SELECT RELEASE_LOCK(?) AS r', [$lock]);
    }
    Http::json(['ok' => true]);
}

/** 名簿のメモ・次回予約日の更新 */
function adm_cancel_patch(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $log = Db::one('SELECT * FROM cancel_log WHERE id = ? AND storeId = ?', [(string)($b['id'] ?? ''), $ctx['store']['id']]);
    if (!$log) Http::error('not found', 404);
    if (array_key_exists('memo', $b)) {
        $memo = mb_substr(trim((string)($b['memo'] ?? '')), 0, 200);
        Db::exec('UPDATE cancel_log SET memo = ? WHERE id = ?', [$memo !== '' ? $memo : null, $log['id']]);
    }
    if (array_key_exists('nextDate', $b)) {
        $v = trim((string)($b['nextDate'] ?? ''));
        if ($v !== '' && !Time::isValidDate($v)) Http::error('日付の形式が正しくありません', 400);
        Db::exec('UPDATE cancel_log SET nextDate = ? WHERE id = ?', [$v !== '' ? $v : null, $log['id']]);
    }
    Http::json(['ok' => true]);
}

// ---------- 予約・来院ログ ----------
function adm_log_filter(): array
{
    $today = Time::nowJst()['date'];
    $from = Http::query('from');
    $to = Http::query('to');
    $status = Http::query('status', '');
    $tab = Http::query('tab');
    return [
        'tab' => in_array($tab, ['cancel', 'history'], true) ? $tab : 'web',
        // 変更履歴：日付を「操作した日」で見るか「予約日」で見るか
        'basis' => Http::query('basis') === 'date' ? 'date' : 'op',
        'from' => ($from && Time::isValidDate($from)) ? $from : Time::addDays($today, -7),
        'to' => ($to && Time::isValidDate($to)) ? $to : Time::addDays($today, 60),
        'status' => in_array($status, ['BOOKED', 'CANCELLED'], true) ? $status : '',
        'q' => trim((string)Http::query('q', '')),
    ];
}

function adm_log_rows(array $store, array $f, int $take): array
{
    $sid = $store['id'];
    if ($f['tab'] === 'history') return adm_history_rows($sid, $f, $take);
    if ($f['tab'] === 'cancel') {
        $sql = 'SELECT * FROM cancel_log WHERE storeId = ? AND listed = 1 AND date BETWEEN ? AND ?';
        $params = [$sid, $f['from'], $f['to']];
        if ($f['q'] !== '') { $sql .= ' AND name LIKE ?'; $params[] = '%' . $f['q'] . '%'; }
        $sql .= " ORDER BY date DESC, time ASC LIMIT $take";
        return Db::all($sql, $params);
    }
    $sql = 'SELECT * FROM reservation WHERE storeId = ? AND date BETWEEN ? AND ?';
    $params = [$sid, $f['from'], $f['to']];
    if ($f['status'] !== '') { $sql .= ' AND status = ?'; $params[] = $f['status']; }
    if ($f['q'] !== '') {
        $digits = preg_replace('/[^\d+]/', '', $f['q']);
        // 電話番号は下 4 桁がぴったり合うものだけ（数字を 1 桁ずつ変えて探し、全部の番号を割り出せないように）
        $sql .= ' AND (name LIKE ? OR RIGHT(phone, 4) = ? OR cardNo LIKE ? OR resNo = ?)';
        $params[] = '%' . $f['q'] . '%';
        $params[] = strlen($digits) === 4 ? $digits : '-';
        $params[] = '%' . $f['q'] . '%';
        $params[] = preg_match('/^w-?(\d{4,5})$/i', $f['q'], $wm) ? $wm[1] : '-'; // 予約番号（W-4821）
    }
    $sql .= " ORDER BY createdAt DESC LIMIT $take";
    return Db::all($sql, $params);
}

const ADM_HIST_JA = ['INPUT' => '入力', 'EDIT' => '書き換え', 'DELETE' => '消した', 'CANCEL' => 'キャンセル', 'MOVE' => '予約変更（移動）', 'RESTORE' => '名簿から戻した', 'WEB' => 'WEB予約の受付'];

/**
 * 予約表の変更の履歴：セルの入力・書き換え・消した・キャンセル・予約変更（移動）・名簿から戻した（cell_log）と、
 * WEB 予約の受付（reservation）。どのアカウント（店舗・本部・管轄MG）で操作したかを付ける。新しい順
 */
function adm_history_rows(string $sid, array $f, int $take): array
{
    $op = $f['basis'] === 'op';
    $sql = 'SELECT createdAt, byCode, kind, date, time, bed, `before`, `after`, note FROM cell_log WHERE storeId = ? AND ' . ($op ? 'createdAt >= ? AND createdAt < ?' : 'date BETWEEN ? AND ?');
    $params = $op ? [$sid, $f['from'] . ' 00:00:00', Time::addDays($f['to'], 1) . ' 00:00:00'] : [$sid, $f['from'], $f['to']];
    if ($f['q'] !== '') { $sql .= ' AND (`before` LIKE ? OR `after` LIKE ?)'; $params[] = '%' . $f['q'] . '%'; $params[] = '%' . $f['q'] . '%'; }
    $rows = Db::all($sql . " ORDER BY createdAt DESC LIMIT $take", $params);
    $sql = 'SELECT createdAt, kind, date, time, bed, name, cardNo, resNo, status FROM reservation WHERE storeId = ? AND ' . ($op ? 'createdAt >= ? AND createdAt < ?' : 'date BETWEEN ? AND ?');
    $params = $op ? [$sid, $f['from'] . ' 00:00:00', Time::addDays($f['to'], 1) . ' 00:00:00'] : [$sid, $f['from'], $f['to']];
    if ($f['q'] !== '') { $sql .= ' AND name LIKE ?'; $params[] = '%' . $f['q'] . '%'; }
    foreach (Db::all(str_replace('SELECT createdAt, kind,', 'SELECT id, storeId, cancelledAt, cancelledBy, cancelNote, createdAt, kind,', $sql) . " ORDER BY createdAt DESC LIMIT $take", $params) as $r) {
        $rows[] = ['createdAt' => $r['createdAt'], 'byCode' => 'WEB', 'kind' => 'WEB', 'date' => $r['date'], 'time' => $r['time'], 'bed' => $r['bed'], 'before' => '', 'after' => Pii::label($sid, (string)$r['name'], $r['cardNo'], $r['resNo']),
            'note' => (ADM_KIND_JA[$r['kind']] ?? $r['kind']) . ($r['status'] === 'CANCELLED' ? '・今は取消（' . adm_cancel_reason($r) . '）' : '')];
    }
    usort($rows, fn($a, $b) => strcmp((string)$b['createdAt'], (string)$a['createdAt']));
    return array_map(fn($r) => [
        'createdAt' => $r['createdAt'], 'createdAtText' => Time::formatDateTimeShort($r['createdAt']), 'who' => adm_who((string)$r['byCode']),
        'kind' => $r['kind'], 'kindText' => ADM_HIST_JA[$r['kind']] ?? $r['kind'], 'date' => $r['date'], 'time' => (int)$r['time'], 'bed' => (int)$r['bed'],
        // お名前は「カルテNo 姓」（フルネームは出さない）
        'before' => $r['byCode'] === 'WEB' ? $r['before'] : Pii::cellLabel($sid, (string)$r['before']), 'after' => $r['byCode'] === 'WEB' ? $r['after'] : Pii::cellLabel($sid, (string)$r['after']), 'note' => $r['note'],
    ], array_slice($rows, 0, $take));
}

/**
 * WEB 予約が取消になった理由。記録（取消の操作・キャンセル名簿・予約表の変更の履歴）があればそれを、
 * 記録を始める前の取消は、今の予約表のその枠の様子から考えられる理由を返す
 */
function adm_cancel_reason(array $r): string
{
    if (!empty($r['cancelledAt'])) return Time::formatDateTimeShort($r['cancelledAt']) . '　' . adm_who((string)$r['cancelledBy']) . '　' . (string)$r['cancelNote'];
    $cl = Db::one('SELECT kind, byCode, createdAt FROM cancel_log WHERE reservationId = ? ORDER BY createdAt DESC LIMIT 1', [$r['id']]);
    if ($cl) return Time::formatDateTimeShort($cl['createdAt']) . '　' . adm_who((string)$cl['byCode']) . '　' . ($cl['kind'] === 'NOSHOW' ? '無断キャンセル' : ($cl['kind'] === 'CHANGE' ? '予約変更' : 'キャンセル（事前連絡）')) . '（キャンセル名簿）';
    $key = Karte::personKey((string)$r['name']);
    foreach (Db::all("SELECT `before`, `after`, byCode, createdAt FROM cell_log WHERE storeId = ? AND date = ? AND time = ? AND bed = ? AND `before` <> '' ORDER BY createdAt DESC", [$r['storeId'], $r['date'], (int)$r['time'], (int)$r['bed']]) as $l) {
        if ($key === '' || Karte::personKey((string)$l['before']) !== $key) continue;
        $what = $l['after'] === '' ? '予約表でセルを消した' : (Karte::isSamePerson((string)$l['before'], (string)$l['after']) ? '予約表で氏名に書き足し（「' . Pii::cellLabel((string)$r['storeId'], (string)$l['after']) . '」）。様・回数・カルテNoの書き足しで取消になる不具合（11/24 の更新で直しました）' : '予約表で別の名前に書き換えた');
        return Time::formatDateTimeShort($l['createdAt']) . '　' . adm_who((string)$l['byCode']) . '　' . $what;
    }
    $cutoff = Time::addDays(Time::nowJst()['date'], -Settings::global()['retentionDays']);
    if ($r['date'] < $cutoff) return '予約表の保存期間を過ぎているため、理由を調べられません';
    $c = Db::one('SELECT text, reservationId FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$r['storeId'], $r['date'], (int)$r['time'], (int)$r['bed']]);
    $t = trim((string)($c['text'] ?? ''));
    if ($t !== '' && Karte::personKey($t) === $key) return '予約表には同じ方の名前（「' . Pii::cellLabel((string)$r['storeId'], $t) . '」）が残っています。様・回数・カルテNoを書き足したときの不具合で取消になったものと考えられます（記録を始める前のため、操作したアカウントは分かりません）';
    if ($t !== '') return '予約表のこの枠は、今は別の名前になっています（書き換え・入れ替え。記録を始める前のため、操作したアカウントは分かりません）';
    return '予約表から消されています（予約・来院ログの「取消」か、記録を始める前の操作のため、操作したアカウントは分かりません）';
}

function adm_reservations_get(): never
{
    AccessLog::view('予約・来院ログ');
    $ctx = Auth::context();
    $f = adm_log_filter();
    $rows = adm_log_rows($ctx['store'], $f, 500);
    if ($f['tab'] === 'history') Http::json(['filter' => $f, 'rows' => $rows]);
    $sid = (string)$ctx['store']['id'];
    $out = array_map(function ($r) use ($f, $sid) {
        $r['time'] = (int)$r['time'];
        $r['bed'] = (int)$r['bed'];
        $r['createdAtText'] = Time::formatDateTimeShort($r['createdAt']);
        if ($f['tab'] === 'cancel') { $r['who'] = adm_who((string)$r['byCode']); $r['name'] = Pii::cellLabel($sid, (string)$r['name']); }
        if ($f['tab'] === 'web') {
            // 電話番号は下 4 桁だけ（全部は「表示」を押したときに。表示したことは記録する）
            $r['phoneText'] = Text::maskPhone($r['phone']);
            $r['hasPhone'] = trim((string)$r['phone']) !== '';
            unset($r['phone']);
            $c = Campaign::forStore($r['campaign'] ?? null);
            $r['campaign'] = $c ? ['route' => $c['route'] ?? '', 'name' => $c['name'] ?? '', 'memo' => $c['memo'] ?? ''] : null;
            // 取消になったとき：いつ・どのアカウントで・何をして（記録を始める前の取消は空）
            $r['cancelText'] = $r['status'] === 'CANCELLED' ? (empty($r['cancelledAt']) ? '（推定）' : '') . adm_cancel_reason($r) : '';
            $r['name'] = Pii::label($sid, (string)$r['name'], $r['cardNo'], $r['resNo'] ?? null); // お名前は「カルテNo 姓」（取消の理由を出したあとで）
        }
        return $r;
    }, $rows);
    Http::json(['filter' => $f, 'rows' => $out]);
}

/** WEB予約を取り消す（セルを消して CANCELLED に） */
function adm_reservations_delete(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $id = (string)(Http::body()['id'] ?? '');
    $r = Db::one('SELECT * FROM reservation WHERE id = ? AND storeId = ?', [$id, $ctx['store']['id']]);
    if (!$r) Http::error('not found', 404);
    Db::transaction(function () use ($r, $ctx) {
        $c1 = Db::one('SELECT time, bed, text FROM cell WHERE reservationId = ? ORDER BY time ASC LIMIT 1', [$r['id']]);
        Db::exec('DELETE FROM cell WHERE reservationId = ?', [$r['id']]);
        if ($c1) adm_log_event($r['storeId'], $r['date'], (int)$c1['time'], (int)$c1['bed'], 'DELETE', trim((string)$c1['text']), '', (string)$ctx['session']['code'], 'WEB予約を取り消し（予約・来院ログ）');
        adm_res_cancelled($r['id'], (string)$ctx['session']['code'], '取り消し（予約・来院ログ）');
    });
    Http::json(['ok' => true]);
}

const ADM_KIND_JA = PublicApi::KIND_JA;
const ADM_STATUS_JA = ['BOOKED' => '予約中', 'CANCELLED' => '取消'];

/** CSV / Excel 書き出し */
function adm_reservations_export(): never
{
    $ctx = Auth::context();
    ExportGuard::begin('予約・来院ログ');
    $store = $ctx['store'];
    $f = adm_log_filter();
    $format = Http::query('format') === 'xlsx' ? 'xlsx' : 'csv';
    $list = adm_log_rows($store, $f, 5000);
    if ($f['tab'] === 'history') {
        $header = ['操作日時', 'アカウント', '操作', '予約日', '時刻', 'ベッド', '変更前', '変更後', '詳細'];
        $rows = array_map(fn($h) => [$h['createdAt'], $h['who'], $h['kindText'], $h['date'], Time::minToHm($h['time']), $h['bed'], $h['before'], $h['after'], $h['note']], $list);
        $label = '変更履歴';
    } elseif ($f['tab'] === 'cancel') {
        $header = ['予約日', '時刻', 'ベッド', '氏名', '区分', '種別', '登録日時', '登録者', '次回予約', 'メモ'];
        $rows = array_map(fn($c) => [$c['date'], Time::minToHm((int)$c['time']), (int)$c['bed'], $c['name'], ($c['kind'] === 'ADVANCE' ? '事前連絡' : ($c['kind'] === 'CHANGE' ? '予約変更' : '無断')), $c['source'] === 'WEB' ? 'WEB予約' : '電話・窓口', $c['createdAt'], $c['byCode'], trim(($c['nextDate'] ?? '') . ($c['nextTime'] !== null ? ' ' . Time::minToHm((int)$c['nextTime']) : '')), $c['memo'] ?? ''], $list);
        $label = 'キャンセル・変更名簿';
    } else {
        $header = ['受付日時', '予約日', '時刻', 'ベッド', '区分', '氏名', '診察券番号', '電話番号', '状態', '取消の日時', '取消したアカウント', '取消の操作', '特典（キャンペーン）'];
        $camp = function (?string $j): string { $c = Campaign::forStore($j); return $c ? trim(($c['route'] ?? '') . '：' . ($c['name'] ?? ''), '：') : ''; };
        $rows = array_map(fn($r) => [$r['createdAt'], $r['date'], Time::minToHm((int)$r['time']), (int)$r['bed'], ADM_KIND_JA[$r['kind']] ?? $r['kind'], $r['name'], $r['cardNo'] ?? '', ExportGuard::phone($r['phone']), ADM_STATUS_JA[$r['status']] ?? $r['status'], (string)($r['cancelledAt'] ?? ''), (string)($r['cancelledBy'] ?? ''), (string)($r['cancelNote'] ?? ''), $camp($r['campaign'] ?? null)], $list);
        $label = 'WEB予約一覧';
    }
    adm_send_table($format, $label, $store['name'], "{$store['code']}_{$f['tab']}_{$f['from']}_{$f['to']}", $f, $header, $rows, $store['id']);
}

/** 本部メニュー・MG メニューの変更履歴で見られる店舗と、選んだ店舗（store＝店舗コード。空なら本部は全店、管轄MG は管轄の店舗） */
function hq_history_scope(): array
{
    $s = Auth::requireSession();
    if ($s['role'] !== 'hq' && $s['role'] !== 'mg') Http::error('forbidden', 403);
    $all = Settings::storesInOrder($s['role'] === 'hq' ? '1 = 1' : 'hqOnly = 0', [], false);
    $code = (string)Http::query('store', '');
    if ($code !== '') $pick = array_values(array_filter($all, fn($x) => $x['code'] === $code));
    else $pick = $s['role'] === 'mg' ? array_values(array_filter($all, fn($x) => in_array($x['id'], array_column(Auth::mgStores(), 'id'), true))) : array_values(array_filter($all, fn($x) => (int)$x['active'] === 1));
    return [$s, $all, $pick];
}

/** 全店（または選んだ店舗）の変更履歴。新しい順に最大 500 件 */
function hq_history_rows(array $pick, array $f, int $take): array
{
    $rows = [];
    foreach ($pick as $st) foreach (adm_history_rows($st['id'], $f, $take) as $r) { $r['store'] = $st['name']; $rows[] = $r; }
    usort($rows, fn($a, $b) => strcmp((string)$b['createdAt'], (string)$a['createdAt']));
    return array_slice($rows, 0, $take);
}

function hq_history_get(): never
{
    AccessLog::view('変更履歴（本部）');
    [$s, $all, $pick] = hq_history_scope();
    $f = adm_log_filter();
    $f['tab'] = 'history';
    $f['store'] = (string)Http::query('store', '');
    Http::json(['filter' => $f, 'stores' => array_map(fn($x) => ['code' => $x['code'], 'name' => $x['name']], $all), 'rows' => hq_history_rows($pick, $f, 500)]);
}

function hq_history_export(): never
{
    [$s, $all, $pick] = hq_history_scope();
    ExportGuard::begin('変更履歴（本部）');
    $f = adm_log_filter();
    $f['tab'] = 'history';
    $rows = array_map(fn($h) => [$h['createdAt'], $h['store'], $h['who'], $h['kindText'], $h['date'], Time::minToHm($h['time']), $h['bed'], $h['before'], $h['after'], $h['note']], hq_history_rows($pick, $f, 5000));
    $who = count($pick) === 1 ? $pick[0]['name'] : ($s['role'] === 'mg' && Http::query('store', '') === '' ? '管轄の店舗' : '全店');
    adm_send_table(Http::query('format') === 'xlsx' ? 'xlsx' : 'csv', '変更履歴', $who, 'history_' . $f['from'] . '_' . $f['to'], $f, ['操作日時', '店舗', 'アカウント', '操作', '予約日', '時刻', 'ベッド', '変更前', '変更後', '詳細'], $rows);
}

/** 表を Excel で送る（予約・来院ログ・本部の変更履歴の保存）。個人情報を含むので、パスワードをかけ、出力を記録する */
function adm_send_table(string $format, string $label, string $who, string $base, array $f, array $header, array $rows, ?string $storeId = null): never
{
    $jaName = rawurlencode("{$who}_{$label}_{$f['from']}_{$f['to']}");
    $bytes = Xlsx::build($label, "{$who}　{$label}　{$f['from']} 〜 {$f['to']}　（出力 " . Time::nowJst()['date'] . '）', $header, $rows);
    $out = ExportGuard::finish($bytes, $label, count($rows), $storeId);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header("Content-Disposition: attachment; filename=\"$base.xlsx\"; filename*=UTF-8''$jaName.xlsx");
    echo $out;
    exit;
}

// ---------- カレンダー・シフト ----------
function adm_calendar_get(): never
{
    $ctx = Auth::context();
    $store = $ctx['store'];
    $today = Time::nowJst()['date'];
    $ym = Http::query('month');
    if (!Time::isValidMonth($ym)) $ym = substr($today, 0, 7);
    $setting = Settings::global();
    $dates = Time::datesOfMonth($ym);
    $rows = Db::all('SELECT * FROM day_status WHERE storeId = ? AND date IN (' . Db::inList($dates) . ')', array_merge([$store['id']], $dates));
    $map = [];
    foreach ($rows as $r) $map[$r['date']] = Settings::dayRow($r);
    $days = [];
    foreach ($dates as $date) {
        $r = $map[$date] ?? null;
        $open = count(Settings::storeSessions($store, $setting, $date, Settings::closedOf($r))) > 0;
        $days[] = [
            'date' => $date, 'published' => $r['published'] ?? null, 'closed' => $r['closed'] ?? false, 'closedPart' => $r['closedPart'] ?? null,
            'businessDay' => $open || ($r['closed'] ?? false),
            'effectivePublished' => PublicApi::isPublished($store, $date, $today, $r['published'] ?? null),
        ];
    }
    Http::json(['month' => $ym, 'today' => $today, 'days' => $days, 'publishDaysAhead' => (int)$store['publishDaysAhead']]);
}

function adm_shifts_get(): never
{
    $ctx = Auth::context();
    $store = $ctx['store'];
    $today = Time::nowJst()['date'];
    $ym = Http::query('month');
    if (!Time::isValidMonth($ym)) $ym = substr($today, 0, 7);
    $setting = Settings::global();
    $dates = Time::datesOfMonth($ym);
    $in = Db::inList($dates);
    // その月に 1 日でも所属している人だけ出す（入社前・異動後の月には出さない）
    $first = $dates[0];
    $last = $dates[count($dates) - 1];
    $members = Db::all('SELECT id, name, role, startDate, endDate, joinType FROM staff_member WHERE storeId = ? AND active = 1
        AND (startDate IS NULL OR startDate <= ?) AND (endDate IS NULL OR endDate >= ?) ORDER BY sortOrder ASC', [$store['id'], $last, $first]);
    $shifts = Db::all("SELECT staffId, date, status FROM shift WHERE storeId = ? AND date IN ($in)", array_merge([$store['id']], $dates));
    $helpIn = Db::all("SELECT date, status, name FROM help_in WHERE storeId = ? AND date IN ($in)", array_merge([$store['id']], $dates));
    $days = Db::all("SELECT date, closed FROM day_status WHERE storeId = ? AND date IN ($in)", array_merge([$store['id']], $dates));
    $closedMap = [];
    foreach ($days as $d) $closedMap[$d['date']] = (bool)$d['closed'];
    $closedDates = array_values(array_filter($dates, fn($d) => count(Settings::storeSessions($store, $setting, $d, $closedMap[$d] ?? false)) === 0));
    Http::json(['month' => $ym, 'dates' => $dates, 'closedDates' => $closedDates, 'members' => $members, 'shifts' => $shifts, 'helpIn' => $helpIn,
        'hasTherapists' => (bool)Db::one('SELECT 1 AS x FROM staff_member WHERE storeId = ? AND role = ? AND active = 1 LIMIT 1', [$store['id'], 'THERAPIST']),
        'defaultActiveBeds' => min((int)$store['defaultActiveBeds'], (int)$store['beds']), 'bedAdjust' => (int)($store['bedAdjust'] ?? 0), 'beds' => (int)$store['beds']]);
}

/** 予約表のブロック（打合せ・ミーティングなど）を追加。start〜end（end は含まない）の間、指定したベッドを使えなくする */
function adm_block_post(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $date = Http::date($b, 'date');
    try {
        $start = Http::int($b, 'start', 0, 24 * 60);
        $end = Http::int($b, 'end', 0, 24 * 60);
    } catch (HttpError) {
        Http::error('入力内容を確認してください', 400);
    }
    if ($end <= $start) Http::error('終了時刻は開始時刻より後にしてください', 400);
    $label = mb_substr(trim((string)($b['label'] ?? '')), 0, 30);
    $all = Settings::allBeds($ctx['store']);
    $beds = is_array($b['beds'] ?? null) ? array_values(array_unique(array_map('intval', $b['beds']))) : [];
    sort($beds);
    if (!$beds || array_diff($beds, $all)) Http::error('ベッドを選んでください', 400);
    Db::exec('INSERT INTO slot_block (id, storeId, date, startTime, endTime, count, beds, label) VALUES (?, ?, ?, ?, ?, 0, ?, ?)', [Db::newId(), $ctx['store']['id'], $date, $start, $end, implode(',', $beds), $label]);
    Http::json(['ok' => true]);
}

/**
 * 予約表で選んだ枠（{ date, cells: [{time, bed}], action: 'block'|'unblock', label? }）をブロックする・外す。
 * ブロック：予約の入っている枠・もうブロックしてある枠は飛ばす。ベッドごとに続いた時間をまとめ、同じ時間のベッドは 1 つのブロックにする。
 * 外す：選んだ枠だけを外す（ほかの枠のブロックは理由ごと残す）
 */
function adm_block_cells_post(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $date = Http::date($b, 'date');
    $action = ($b['action'] ?? '') === 'unblock' ? 'unblock' : 'block';
    $label = mb_substr(trim((string)($b['label'] ?? '')), 0, 30);
    $list = $b['cells'] ?? null;
    if (!is_array($list) || !$list || count($list) > 2000) Http::error('枠を選んでください', 400);
    $sid = $ctx['store']['id'];
    $slot = (int)Settings::global()['slotMinutes'];
    $all = Settings::allBeds($ctx['store']);
    $want = [];
    foreach ($list as $c) {
        $t = (int)($c['time'] ?? -1); $bd = (int)($c['bed'] ?? 0);
        if ($t < 0 || $t >= 24 * 60 || !in_array($bd, $all, true)) Http::error('枠が正しくありません', 400);
        $want["$t:$bd"] = [$t, $bd];
    }
    $blocks = Db::all('SELECT * FROM slot_block WHERE storeId = ? AND date = ?', [$sid, $date]);
    $cellsOf = function (array $blk) use ($slot, $all): array {
        $out = [];
        foreach (PublicApi::blockBeds((string)$blk['beds'], $all) as $bd) for ($t = (int)$blk['startTime']; $t < (int)$blk['endTime']; $t += $slot) $out["$t:$bd"] = [$t, $bd];
        return $out;
    };
    /** 枠の集まりを、ベッドごとの続いた時間 → 同じ時間のベッドをまとめたブロックにする */
    $toBlocks = function (array $cells) use ($slot): array {
        $byBed = [];
        foreach ($cells as [$t, $bd]) $byBed[$bd][] = $t;
        $runs = [];
        foreach ($byBed as $bd => $ts) {
            sort($ts);
            $st = $ts[0]; $prev = $ts[0];
            foreach (array_slice($ts, 1) as $t) {
                if ($t === $prev + $slot) { $prev = $t; continue; }
                $runs["$st-" . ($prev + $slot)][] = $bd; $st = $t; $prev = $t;
            }
            $runs["$st-" . ($prev + $slot)][] = $bd;
        }
        $out = [];
        foreach ($runs as $k => $beds) { [$a, $z] = array_map('intval', explode('-', $k)); sort($beds); $out[] = [$a, $z, $beds]; }
        return $out;
    };
    $n = 0; $skipped = 0;
    Db::transaction(function () use ($action, $want, $blocks, $cellsOf, $toBlocks, $sid, $date, $label, &$n, &$skipped) {
        if ($action === 'block') {
            $blocked = [];
            foreach ($blocks as $blk) $blocked += $cellsOf($blk);
            $taken = [];
            foreach (Db::all("SELECT time, bed FROM cell WHERE storeId = ? AND date = ? AND bed > 0 AND TRIM(text) <> ''", [$sid, $date]) as $c) $taken[(int)$c['time'] . ':' . (int)$c['bed']] = true;
            $add = [];
            foreach ($want as $k => $c) { if (isset($taken[$k]) || isset($blocked[$k])) { $skipped++; continue; } $add[$k] = $c; }
            foreach ($toBlocks($add) as [$a, $z, $beds]) Db::exec('INSERT INTO slot_block (id, storeId, date, startTime, endTime, count, beds, label) VALUES (?, ?, ?, ?, ?, 0, ?, ?)', [Db::newId(), $sid, $date, $a, $z, implode(',', $beds), $label]);
            $n = count($add);
        } else {
            foreach ($blocks as $blk) {
                $have = $cellsOf($blk);
                $left = array_diff_key($have, $want);
                if (count($left) === count($have)) continue;
                $n += count($have) - count($left);
                Db::exec('DELETE FROM slot_block WHERE id = ?', [$blk['id']]);
                foreach ($toBlocks($left) as [$a, $z, $beds]) Db::exec('INSERT INTO slot_block (id, storeId, date, startTime, endTime, count, beds, label) VALUES (?, ?, ?, ?, ?, 0, ?, ?)', [Db::newId(), $sid, $date, $a, $z, implode(',', $beds), (string)$blk['label']]);
            }
        }
    });
    Http::json(['ok' => true, 'count' => $n, 'skipped' => $skipped]);
}

/** ブロックの提案（今日から 14 日先まで。?date= ならその日だけ）。予約表が変わるたびに画面が呼び、新しい提案はお知らせする */
function adm_block_suggest_get(): never
{
    $ctx = Auth::context();
    $date = Http::query('date');
    $setting = Settings::global();
    // 今日の営業時間（閉院後に一覧を出すため）
    $today = Time::nowJst();
    $day = Settings::dayRow(Db::one('SELECT * FROM day_status WHERE storeId = ? AND date = ?', [$ctx['store']['id'], $today['date']]));
    $sessions = Settings::storeSessions($ctx['store'], $setting, $today['date'], Settings::closedOf($day));
    Http::json([
        'suggestions' => BlockSuggest::open($ctx['store'], $setting, $date && Time::isValidDate($date) ? $date : null),
        'today' => $today['date'], 'now' => $today['minutes'],
        'closeAt' => $sessions ? max(array_map(fn($s) => (int)$s['lastAdmin'], $sessions)) + (int)$setting['slotMinutes'] : null,
        'openAt' => $sessions ? min(array_map(fn($s) => (int)$s['start'], $sessions)) : null,
    ]);
}

/** 提案を承認（ブロックにする）・止めない（{ date, kind: N|R, start, end, action: approve|dismiss }） */
function adm_block_suggest_post(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $date = Http::date($b, 'date');
    $kind = (string)($b['kind'] ?? '');
    $start = Http::int($b, 'start', 0, 1440);
    $end = Http::int($b, 'end', 0, 1440);
    $action = (string)($b['action'] ?? '');
    if (!in_array($kind, ['N', 'R'], true) || $end <= $start || !in_array($action, ['approve', 'dismiss'], true)) Http::error('bad request', 400);
    $sid = $ctx['store']['id'];
    if ($action === 'approve') {
        Db::exec('INSERT INTO kind_block (id, storeId, date, startTime, endTime, label, kinds, auto) VALUES (?, ?, ?, ?, ?, ?, ?, 1)', [Db::newId(), $sid, $date, $start, $end, '提案から', $kind]);
        Db::exec('DELETE FROM block_suggest WHERE storeId = ? AND date = ? AND kind = ? AND time >= ? AND time < ?', [$sid, $date, $kind, $start, $end]);
    } else {
        Db::exec("UPDATE block_suggest SET status = 'dismissed' WHERE storeId = ? AND date = ? AND kind = ? AND time >= ? AND time < ?", [$sid, $date, $kind, $start, $end]);
    }
    Http::json(['ok' => true]);
}

/** 新規・再来を止める時間帯（start〜end。end は含まない）。WEB の初診・再来だけ止め、新自・通院中は取れる */
function adm_kind_block_post(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $date = Http::date($b, 'date');
    if (!empty($b['allDay'])) {
        // 1日まるごと：0:00〜24:00 で持つ（営業時間が変わっても全部止まる）
        [$start, $end] = [0, 24 * 60];
    } else {
        try {
            $start = Http::int($b, 'start', 0, 24 * 60);
            $end = Http::int($b, 'end', 0, 24 * 60);
        } catch (HttpError) {
            Http::error('入力内容を確認してください', 400);
        }
        if ($end <= $start) Http::error('終了時刻は開始時刻より後にしてください', 400);
    }
    // 止めるもの：N＝新規（初診）・R＝再来・E＝既存（現在通院中）の組み合わせ（この順にそろえる）
    $raw = (string)($b['kinds'] ?? 'NR');
    $kinds = implode('', array_filter(['N', 'R', 'E'], fn($k) => str_contains($raw, $k)));
    if ($kinds === '' || preg_match('/[^NRE]/', $raw)) Http::error('止めるもの（新規・再来・既存）を選んでください', 400);
    // 止めるベッド（従来のブロックと同じ選び方）。送られてこない・全部選んだときは全ベッド（空で持つ）
    $all = Settings::allBeds($ctx['store']);
    $beds = '';
    if (array_key_exists('beds', $b)) {
        $list = is_array($b['beds']) ? array_values(array_unique(array_map('intval', $b['beds']))) : [];
        sort($list);
        if (!$list || array_diff($list, $all)) Http::error('ベッドを選んでください', 400);
        if (count($list) < count($all)) $beds = implode(',', $list);
    }
    Db::exec('INSERT INTO kind_block (id, storeId, date, startTime, endTime, label, kinds, beds) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [Db::newId(), $ctx['store']['id'], $date, $start, $end, mb_substr(trim((string)($b['label'] ?? '')), 0, 30), $kinds, $beds]);
    BlockSuggest::sync($ctx['store'], Settings::global(), $date);
    Http::json(['ok' => true]);
}

function adm_kind_block_delete(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $kb = Db::one('SELECT date FROM kind_block WHERE id = ? AND storeId = ?', [(string)(Http::body()['id'] ?? ''), $ctx['store']['id']]);
    if (!$kb) Http::error('not found', 404);
    Db::exec('DELETE FROM kind_block WHERE id = ? AND storeId = ?', [(string)(Http::body()['id'] ?? ''), $ctx['store']['id']]);
    // 外したブロックが提案の条件に当てはまっていれば、もう一度提案にする（止めないを押したことにはしない）
    Http::json(['ok' => true]);
}

function adm_block_delete(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $n = Db::exec('DELETE FROM slot_block WHERE id = ? AND storeId = ?', [(string)(Http::body()['id'] ?? ''), $ctx['store']['id']]);
    if ($n === 0) Http::error('not found', 404);
    Http::json(['ok' => true]);
}

/** 他店からの応援（1 日 1 行）の保存。status が空なら削除 */
function adm_help_in_put(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $date = Http::date($b, 'date');
    $status = (string)($b['status'] ?? '');
    $name = mb_substr(trim((string)($b['name'] ?? '')), 0, 30);
    if ($status !== '' && !in_array($status, Settings::HELP_IN_STATUSES, true)) Http::error('bad request', 400);
    $sid = $ctx['store']['id'];
    if ($status === '') {
        Db::exec('DELETE FROM help_in WHERE storeId = ? AND date = ?', [$sid, $date]);
    } else {
        Db::exec('INSERT INTO help_in (id, storeId, date, status, name) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status), name = VALUES(name)', [Db::newId(), $sid, $date, $status, $name]);
    }
    Http::json(['ok' => true]);
}

/** シフト 1 セルの保存。空または WORK なら行を削除 */
function adm_shifts_put(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $staffId = (string)($b['staffId'] ?? '');
    $date = Http::date($b, 'date');
    $status = (string)($b['status'] ?? '');
    if ($status !== '' && !in_array($status, Settings::SHIFT_STATUSES, true)) Http::error('bad request', 400);
    $m = Db::one('SELECT id FROM staff_member WHERE id = ? AND storeId = ?', [$staffId, $ctx['store']['id']]);
    if (!$m) Http::error('not found', 404);
    if ($status === '' || $status === 'WORK') {
        Db::exec('DELETE FROM shift WHERE staffId = ? AND date = ?', [$staffId, $date]);
    } else {
        Db::exec('INSERT INTO shift (id, storeId, staffId, date, status) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status)', [Db::newId(), $ctx['store']['id'], $staffId, $date, $status]);
    }
    Http::json(['ok' => true]);
}

// ---------- スタッフ ----------
function adm_staff_post(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $name = trim((string)($b['name'] ?? ''));
    $role = (string)($b['role'] ?? '');
    if ($name === '' || mb_strlen($name) > 30 || !in_array($role, ['THERAPIST', 'RECEPTION'], true)) Http::error('氏名を入力してください', 400);
    $store = $ctx['store'];
    $max = $role === 'THERAPIST' ? (int)$store['maxTherapists'] : (int)$store['maxReception'];
    // 異動などで所属が終わった人は数えない
    $count = (int)Db::one('SELECT COUNT(*) AS n FROM staff_member WHERE storeId = ? AND role = ? AND active = 1 AND (endDate IS NULL OR endDate >= ?)', [$store['id'], $role, Time::nowJst()['date']])['n'];
    if ($count >= $max) Http::error(($role === 'THERAPIST' ? '施術者' : '受付') . "は最大 {$max} 名です（店舗設定で変更できます）", 400);
    $last = Db::one('SELECT MAX(sortOrder) AS m FROM staff_member WHERE storeId = ?', [$store['id']]);
    $id = Db::newId();
    [$startDate, $endDate, $joinType] = staff_period_from($b, null);
    Db::exec('INSERT INTO staff_member (id, storeId, name, role, sortOrder, startDate, endDate, joinType) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [$id, $store['id'], $name, $role, (int)($last['m'] ?? 0) + 1, $startDate, $endDate, $joinType]);
    Http::json(['ok' => true, 'member' => Db::one('SELECT * FROM staff_member WHERE id = ?', [$id])]);
}

function adm_staff_put(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $sid = $ctx['store']['id'];
    $m = Db::one('SELECT * FROM staff_member WHERE id = ? AND storeId = ?', [(string)($b['id'] ?? ''), $sid]);
    if (!$m) Http::error('not found', 404);
    $move = $b['move'] ?? null;
    if ($move === 'up' || $move === 'down') {
        $all = Db::all('SELECT id, sortOrder FROM staff_member WHERE storeId = ? ORDER BY sortOrder ASC', [$sid]);
        $i = array_search($m['id'], array_column($all, 'id'), true);
        $j = $move === 'up' ? $i - 1 : $i + 1;
        if ($i !== false && $j >= 0 && $j < count($all)) {
            Db::transaction(function () use ($all, $i, $j) {
                Db::exec('UPDATE staff_member SET sortOrder = ? WHERE id = ?', [$all[$j]['sortOrder'], $all[$i]['id']]);
                Db::exec('UPDATE staff_member SET sortOrder = ? WHERE id = ?', [$all[$i]['sortOrder'], $all[$j]['id']]);
            });
        }
    }
    $set = [];
    $params = [];
    if (isset($b['name'])) { $n = trim((string)$b['name']); if ($n === '' || mb_strlen($n) > 30) Http::error('bad request', 400); $set[] = 'name = ?'; $params[] = $n; }
    if (isset($b['role'])) {
        if (!in_array($b['role'], ['THERAPIST', 'RECEPTION'], true)) Http::error('bad request', 400);
        if ($b['role'] !== $m['role']) {
            // 登録後に施術者 ⇄ 受付を変える。変えた先の人数の上限を確かめ、受付にしたら施術者だけのチェック（院長・初回・再来・色）は外す
            $store = $ctx['store'];
            $max = $b['role'] === 'THERAPIST' ? (int)$store['maxTherapists'] : (int)$store['maxReception'];
            $count = (int)Db::one('SELECT COUNT(*) AS n FROM staff_member WHERE storeId = ? AND role = ? AND active = 1 AND (endDate IS NULL OR endDate >= ?)', [$sid, $b['role'], Time::nowJst()['date']])['n'];
            if ((int)$m['active'] === 1 && $count >= $max) Http::error(($b['role'] === 'THERAPIST' ? '施術者' : '受付') . "は最大 {$max} 名です（店舗設定で変更できます）", 400);
            $set[] = 'role = ?'; $params[] = $b['role'];
            if ($b['role'] === 'RECEPTION') array_push($set, 'canFirst = 0', 'canRevisit = 0', 'isHead = 0', "color = ''");
        }
    }
    if (array_key_exists('active', $b)) { $set[] = 'active = ?'; $params[] = Http::bool($b, 'active') ? 1 : 0; }
    if (array_key_exists('canFirst', $b)) { $set[] = 'canFirst = ?'; $params[] = Http::bool($b, 'canFirst') ? 1 : 0; }
    if (array_key_exists('canRevisit', $b)) { $set[] = 'canRevisit = ?'; $params[] = Http::bool($b, 'canRevisit') ? 1 : 0; }
    if (array_key_exists('isHead', $b)) {
        $on = Http::bool($b, 'isHead');
        if ($on) Db::exec('UPDATE staff_member SET isHead = 0 WHERE storeId = ?', [$sid]); // 院長は 1 店舗に 1 人
        $set[] = 'isHead = ?'; $params[] = $on ? 1 : 0;
    }
    if (array_key_exists('leaveStart', $b) || array_key_exists('leaveEnd', $b)) {
        $d = function (string $k) use ($b, $m): ?string {
            if (!array_key_exists($k, $b)) return $m[$k] ?? null;
            $v = trim((string)($b[$k] ?? ''));
            if ($v !== '' && !Time::isValidDate($v)) Http::error('日付が正しくありません', 400);
            return $v === '' ? null : $v;
        };
        $ls = $d('leaveStart'); $le = $d('leaveEnd');
        if ($ls && $le && $le < $ls) Http::error('休職の終わりは開始日より後にしてください', 400);
        array_push($set, 'leaveStart = ?', 'leaveEnd = ?'); array_push($params, $ls, $le);
    }
    if (array_key_exists('color', $b)) {
        $c = (string)$b['color'];
        if ($c !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $c)) Http::error('bad request', 400);
        $set[] = 'color = ?'; $params[] = strtolower($c);
    }
    if (array_key_exists('startDate', $b) || array_key_exists('endDate', $b) || array_key_exists('joinType', $b)) {
        [$sd, $ed, $jt] = staff_period_from($b, $m);
        array_push($set, 'startDate = ?', 'endDate = ?', 'joinType = ?');
        array_push($params, $sd, $ed, $jt);
    }
    if ($set) Db::exec('UPDATE staff_member SET ' . implode(', ', $set) . ' WHERE id = ?', array_merge($params, [$m['id']]));
    Http::json(['ok' => true]);
}

/**
 * 所属開始日・終了日・区分（新入社員／異動）を入力から取り出す。送られなかった項目は今の値のまま。
 * @return array{0:?string,1:?string,2:?string}
 */
function staff_period_from(array $b, ?array $cur): array
{
    $date = function (string $k) use ($b, $cur): ?string {
        if (!array_key_exists($k, $b)) return $cur[$k] ?? null;
        $v = trim((string)($b[$k] ?? ''));
        if ($v === '') return null;
        if (!Time::isValidDate($v)) Http::error('日付が正しくありません', 400);
        return $v;
    };
    $start = $date('startDate');
    $end = $date('endDate');
    if ($start && $end && $end < $start) Http::error('終了日は開始日より後にしてください', 400);
    $jt = array_key_exists('joinType', $b) ? (string)($b['joinType'] ?? '') : (string)($cur['joinType'] ?? '');
    if (!in_array($jt, ['', 'NEW', 'TRANSFER'], true)) Http::error('bad request', 400);
    return [$start, $end, $jt === '' ? null : $jt];
}

function adm_staff_delete(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $m = Db::one('SELECT id FROM staff_member WHERE id = ? AND storeId = ?', [(string)(Http::body()['id'] ?? ''), $ctx['store']['id']]);
    if (!$m) Http::error('not found', 404);
    Db::exec('DELETE FROM staff_member WHERE id = ?', [$m['id']]); // シフトは外部キーで一緒に消える
    Http::json(['ok' => true]);
}

// ---------- 店舗設定 ----------
function adm_settings_get(): never
{
    $ctx = Auth::context();
    $store = $ctx['store'];
    $setting = Settings::global();
    $members = Db::all('SELECT id, name, role, active, startDate, endDate, joinType, canFirst, canRevisit, color, isHead, leaveStart, leaveEnd FROM staff_member WHERE storeId = ? ORDER BY sortOrder ASC', [$store['id']]);
    // WEB で同時に受ける人数の目安：今日のシフト（足し引きする前）と、全員出勤なら（今日在籍していて休職中でない施術者）
    $today = Time::nowJst()['date'];
    $ct = Settings::capacityFor($store, $today);
    $capToday = $ct['raw'] + ['slotsAm' => $ct['am'], 'slotsPm' => $ct['pm']]; // 枠数（WEB で同じ時間に取れる合計の上限）
    $all = array_filter($members, fn($m) => $m['role'] === 'THERAPIST' && (int)$m['active'] && Settings::inPeriod($m, $today) && !($m['leaveStart'] && $today >= $m['leaveStart'] && (!$m['leaveEnd'] || $today <= $m['leaveEnd'])));
    $useF = (bool)array_filter($members, fn($m) => $m['role'] === 'THERAPIST' && (int)$m['active'] && (int)$m['canFirst']);
    $useR = (bool)array_filter($members, fn($m) => $m['role'] === 'THERAPIST' && (int)$m['active'] && (int)$m['canRevisit']);
    $capAll = [
        'first' => $useF ? count(array_filter($all, fn($m) => (int)$m['canFirst'])) : null,
        'revisit' => $useR ? count(array_filter($all, fn($m) => (int)$m['canRevisit'])) : null,
        'either' => $useF && $useR ? count(array_filter($all, fn($m) => (int)$m['canFirst'] || (int)$m['canRevisit'])) : null,
        'slots' => $all ? min(max(0, count($all) + (int)($store['bedAdjust'] ?? 0)), (int)$store['beds']) : min((int)$store['defaultActiveBeds'], (int)$store['beds']),
    ];
    Http::json([
        'capToday' => ['date' => $today] + $capToday, 'capAll' => $capAll,
        'store' => [
            'code' => $store['code'], 'name' => $store['name'], 'phone' => $store['phone'], 'beds' => $store['beds'], 'defaultActiveBeds' => $store['defaultActiveBeds'],
            'maxTherapists' => $store['maxTherapists'], 'maxReception' => $store['maxReception'], 'publishDaysAhead' => $store['publishDaysAhead'],
            'notifyPhone' => $store['notifyPhone'] ?? '', 'maxNewConcurrent' => ($store['maxNewConcurrent'] ?? null) === null ? null : (int)$store['maxNewConcurrent'], 'maxRevisitConcurrent' => ($store['maxRevisitConcurrent'] ?? null) === null ? null : (int)$store['maxRevisitConcurrent'],
            'newAdjust' => (int)($store['newAdjust'] ?? 0), 'revisitAdjust' => (int)($store['revisitAdjust'] ?? 0), 'totalAdjust' => (int)($store['totalAdjust'] ?? 0), 'bedAdjust' => (int)($store['bedAdjust'] ?? 0),
            'maxActiveBookings' => ($store['maxActiveBookings'] ?? null) === null ? null : (int)$store['maxActiveBookings'], 'bookDaysAhead' => ($store['bookDaysAhead'] ?? null) === null ? null : (int)$store['bookDaysAhead'], 'hoursOverride' => ($ho = is_string($store['hoursOverride'] ?? null) ? json_decode($store['hoursOverride'], true) : ($store['hoursOverride'] ?? null)) ? json_encode($ho, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '',
        ],
        'globalHours' => json_encode($setting['hours'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'slotMinutes' => $setting['slotMinutes'],
        'canChangePassword' => true,
        'smsEnabled' => Sms::enabled(),
        'members' => array_map(fn($m) => ['id' => $m['id'], 'name' => $m['name'], 'role' => $m['role'], 'active' => (bool)$m['active'], 'startDate' => $m['startDate'], 'endDate' => $m['endDate'], 'joinType' => $m['joinType'],
            'canFirst' => (bool)$m['canFirst'], 'canRevisit' => (bool)$m['canRevisit'], 'color' => (string)$m['color'],
            'isHead' => (bool)$m['isHead'], 'leaveStart' => $m['leaveStart'], 'leaveEnd' => $m['leaveEnd']], $members),
    ]);
}

function adm_store_put(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    try {
        $name = Http::str($b, 'name', 50);
        $phone = Http::str($b, 'phone', 20);
        $beds = Http::int($b, 'beds', 1, 20);
        $dab = Http::int($b, 'defaultActiveBeds', 0, 20);
        $maxT = Http::int($b, 'maxTherapists', 1, 20);
        $maxR = Http::int($b, 'maxReception', 0, 20);
        $pub = Http::int($b, 'publishDaysAhead', 0, 365);
        $notify = Http::str($b, 'notifyPhone', 20, false);
        // 空欄（null）＝制限なし、0＝WEB では受けない
        $maxNew = !array_key_exists('maxNewConcurrent', $b) ? ($ctx['store']['maxNewConcurrent'] ?? null)
            : (($b['maxNewConcurrent'] === null || $b['maxNewConcurrent'] === '') ? null : Http::int($b, 'maxNewConcurrent', 0, 20));
        $maxRe = !array_key_exists('maxRevisitConcurrent', $b) ? ($ctx['store']['maxRevisitConcurrent'] ?? null)
            : (($b['maxRevisitConcurrent'] === null || $b['maxRevisitConcurrent'] === '') ? null : Http::int($b, 'maxRevisitConcurrent', 0, 20));
        // 1 人が WEB で持てる予約の件数・WEB で予約できる日数（空欄＝制限なし）
        $opt = fn(string $k, int $min, int $max) => !array_key_exists($k, $b) ? ($ctx['store'][$k] ?? null) : (($b[$k] === null || $b[$k] === '') ? null : Http::int($b, $k, $min, $max));
        $maxBook = $opt('maxActiveBookings', 1, 50);
        // WEB で同時に受ける人数の足し引き（-20〜+20）
        $adjOf = fn(string $k) => !array_key_exists($k, $b) ? (int)($ctx['store'][$k] ?? 0) : Http::int($b, $k, -20, 20);
        [$adjNew, $adjRe, $adjTotal] = [$adjOf('newAdjust'), $adjOf('revisitAdjust'), $adjOf('totalAdjust')];
        $adjBed = $adjOf('bedAdjust');
        $bookDays = $opt('bookDaysAhead', 0, 365);
    } catch (HttpError) {
        Http::error('入力内容を確認してください', 400);
    }
    $hoursOverride = null;
    if (isset($b['hoursOverride']) && $b['hoursOverride'] !== null) {
        $cfg = Hours::parseHoursConfig($b['hoursOverride']);
        if (!$cfg) Http::error('営業時間の個別設定の形式が正しくありません（docs/SPEC.md 参照）', 400);
        $hoursOverride = json_encode($cfg, JSON_UNESCAPED_UNICODE);
    }
    Db::exec('UPDATE store SET name = ?, phone = ?, beds = ?, defaultActiveBeds = ?, maxTherapists = ?, maxReception = ?, publishDaysAhead = ?, notifyPhone = ?, maxNewConcurrent = ?, maxRevisitConcurrent = ?, maxActiveBookings = ?, bookDaysAhead = ?, newAdjust = ?, revisitAdjust = ?, totalAdjust = ?, bedAdjust = ?, hoursOverride = ? WHERE id = ?',
        [$name, $phone, $beds, min($dab, $beds), $maxT, $maxR, $pub, $notify !== '' ? $notify : null, $maxNew, $maxRe, $maxBook, $bookDays, $adjNew, $adjRe, $adjTotal, $adjBed, $hoursOverride, $ctx['store']['id']]);
    Http::json(['ok' => true]);
}

/** 自分のパスワード変更 */
function adm_store_patch(): never
{
    $s = Auth::requireSession(); // 経理・管轄外の店舗を見ている管轄MG も自分のパスワードは変えられる
    Http::requireJson();
    $b = Http::body();
    $current = (string)($b['current'] ?? '');
    $next = (string)($b['next'] ?? '');
    $acc = Db::one('SELECT * FROM admin_account WHERE id = ?', [$s['accountId']]);
    if (!$acc || !password_verify($current, $acc['passwordHash'])) Http::error('現在のパスワードが違います', 400);
    if ($p = Auth::passwordProblem($next, (string)$acc['code'])) Http::error($p, 400);
    if ($next === $current) Http::error('今のパスワードと違うものにしてください', 400);
    Db::exec('UPDATE admin_account SET passwordHash = ?, mustChange = 0 WHERE id = ?', [password_hash($next, PASSWORD_BCRYPT), $acc['id']]);
    // ほかのパソコン・スマホのログインは無効にして、この画面だけ新しいログインにする
    Auth::revoke('id = ?', [$acc['id']]);
    Auth::setSessionCookie(['accountId' => $s['accountId'], 'role' => $s['role'], 'storeId' => $s['storeId'], 'code' => $s['code']]);
    Http::json(['ok' => true]);
}

// ---------- 患者一覧（診察券番号 → 氏名） ----------
/** 診察券番号をそろえる（数字だけ・頭の 0 を取る。末尾の x（自費）・a（自賠）・r（労災）などの印は無視） */
function patient_no(string $v): string
{
    $d = preg_replace('/\D/', '', Text::halfNo($v)) ?? ''; // 全角の数字も半角にしてから
    if ($d === '') return '';
    $d = ltrim($d, '0');
    return $d === '' ? '0' : substr($d, 0, 12);
}

/** 取り込み済みの件数と日時 */
function adm_patients_get(): never
{
    AccessLog::view('患者一覧');
    $ctx = Auth::context();
    $n = (int)Db::one('SELECT COUNT(*) AS n FROM patient_card WHERE storeId = ?', [$ctx['store']['id']])['n'];
    $at = Db::one('SELECT patientsImportedAt FROM store WHERE id = ?', [$ctx['store']['id']])['patientsImportedAt'] ?? null;
    Http::json(['count' => $n, 'importedAt' => $at]);
}

/**
 * 患者一覧の取り込み（{ rows: [{ no, name, kana }] }）。この店舗の一覧を置き換える。
 * CSV は画面（ブラウザ）で読み、診察券番号・氏名・フリガナだけを送る（住所・電話・生年月日はサーバーに来ない）
 */
function adm_patients_post(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $rows = Http::body()['rows'] ?? null;
    if (!is_array($rows) || count($rows) > 100000) Http::error('一覧が大きすぎるか、形式が正しくありません', 400);
    $sid = $ctx['store']['id'];
    $seen = [];
    $list = [];
    foreach ($rows as $r) {
        if (!is_array($r)) continue;
        $no = patient_no((string)($r['no'] ?? ''));
        $name = trim(preg_replace('/[\s\x{3000}]+/u', ' ', (string)($r['name'] ?? '')) ?? '');
        if ($no === '' || $name === '' || isset($seen[$no])) continue; // 同じ番号（自費・自賠などの別の行）は最初の行だけ
        $seen[$no] = true;
        $list[] = [$no, mb_substr($name, 0, 40), mb_substr(trim((string)($r['kana'] ?? '')), 0, 60)];
    }
    if (!$list) Http::error('診察券番号と氏名が読み取れませんでした。レセコンから出した CSV を選んでください。', 400);
    // フルネームは残さない：カルテNo＋名字（同じ名字が 2 人以上なら名前の頭文字も）だけ（依頼者の決定）
    $list = PatientList::reduce($list);
    Db::transaction(function () use ($sid, $list) {
        Db::exec('DELETE FROM patient_card WHERE storeId = ?', [$sid]);
        foreach (array_chunk($list, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?)'));
            $params = [];
            foreach ($chunk as [$no, $name, $kana]) array_push($params, $sid, $no, $name, $kana);
            Db::exec("INSERT INTO patient_card (storeId, cardNo, name, kana) VALUES $ph", $params);
        }
        Db::exec('UPDATE store SET patientsImportedAt = ? WHERE id = ?', [Time::nowJstDateTime(), $sid]);
    });
    Http::json(['ok' => true, 'count' => count($list), 'skipped' => count($rows) - count($list)]);
}

/** 診察券番号から氏名（{ no } → { name: "…" | null }） */
function adm_patients_lookup(): never
{
    $ctx = Auth::context();
    $no = patient_no(Http::query('no', ''));
    if ($no === '') Http::json(['name' => null]);
    $sid = (string)$ctx['store']['id'];
    // 予約表に入れるお名前は「カルテNo 姓」（フルネームは画面に出さない。保存するときにサーバーでフルネームに戻す）
    $full = adm_card_name($sid, $no);
    Http::json(['no' => $no, 'name' => $full !== null ? Pii::label($sid, $full, $no) : null]);
}

/** カルテNo → フルネーム（患者一覧。無ければ新患継続率に入れたカルテNo から）。見つからなければ null */
function adm_card_name(string $sid, string $no): ?string
{
    if ($no === '') return null;
    $r = Db::one('SELECT name FROM patient_card WHERE storeId = ? AND cardNo = ?', [$sid, $no]);
    if ($r) return (string)$r['name'];
    // 患者一覧に無ければ、新患継続率に入れたカルテNo から（いちばん新しい行。名字の長さが分かれば「名字 名前」にする）
    foreach (Db::all("SELECT karteNo, name, surnameLen FROM karte WHERE storeId = ? AND karteNo <> '' AND name <> '' ORDER BY date DESC, srcTime DESC LIMIT 5000", [$sid]) as $k) {
        if (patient_no((string)$k['karteNo']) !== $no) continue;
        $name = (string)$k['name'];
        $len = (int)($k['surnameLen'] ?? 0);
        if ($len > 0 && $len < mb_strlen($name) && !preg_match('/[\s　]/u', $name)) $name = mb_substr($name, 0, $len) . ' ' . mb_substr($name, $len);
        return $name;
    }
    return null;
}

// ---------- 特別な営業日（プレオープン・イベントなど） ----------
/** この店舗の特別な営業日の一覧（日付順） */
function adm_special_days_get(): never
{
    $ctx = Auth::context();
    $rows = Db::all('SELECT date, sessions, memo FROM special_day WHERE storeId = ? ORDER BY date ASC', [$ctx['store']['id']]);
    Http::json(['rows' => array_map(fn($r) => ['date' => $r['date'], 'sessions' => json_decode((string)$r['sessions'], true) ?: [], 'memo' => (string)$r['memo']], $rows)]);
}

/** 特別な営業日の追加・変更（{ date, sessions: [["10:00","12:30"], ...], memo }） */
function adm_special_days_put(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $date = Http::date($b, 'date');
    $sessions = Settings::parseSpecialSessions($b['sessions'] ?? null);
    if ($sessions === null) Http::error('時間を確認してください（「始め〜受付の最後」を 1〜3 つ。時間が重ならないように）', 400);
    $memo = mb_substr(trim((string)($b['memo'] ?? '')), 0, 40);
    Db::exec('INSERT INTO special_day (storeId, date, sessions, memo) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE sessions = VALUES(sessions), memo = VALUES(memo)',
        [$ctx['store']['id'], $date, json_encode($sessions), $memo]);
    Settings::clearSpecialCache();
    Http::json(['ok' => true]);
}

/** 特別な営業日を消す（{ date }）。その日は通常の営業時間に戻る */
function adm_special_days_delete(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $date = Http::date(Http::body(), 'date');
    Db::exec('DELETE FROM special_day WHERE storeId = ? AND date = ?', [$ctx['store']['id'], $date]);
    Settings::clearSpecialCache();
    Http::json(['ok' => true]);
}

// ---------- 電話で取った予約の電話番号 ----------
/** セルに電話番号を付ける・直す・外す（{ date, time, bed, phone }。phone が空なら外す）。氏名の入ったセルだけ */
function adm_cell_phone_put(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $b = Http::body();
    $date = Http::date($b, 'date');
    $time = Http::int($b, 'time', 0, 1440);
    $bed = Http::int($b, 'bed', 1, 20);
    $raw = trim(mb_convert_kana((string)($b['phone'] ?? ''), 'n', 'UTF-8'));
    $phone = null;
    if ($raw !== '') {
        $phone = Text::normalizeJpPhone($raw);
        if (!$phone) Http::error('電話番号の形式が正しくありません（例：090-1234-5678）', 400);
    }
    $cell = Db::one('SELECT id, text FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?', [$ctx['store']['id'], $date, $time, $bed]);
    if (!$cell || !Availability::isPatientText($cell['text']) || Text::isContinuationText((string)$cell['text'])) Http::error('氏名の入ったセルにだけ付けられます', 404);
    Db::exec('UPDATE cell SET phone = ? WHERE id = ?', [$phone, $cell['id']]);
    Http::json(['ok' => true, 'phone' => $phone]);
}

// ---------- 予約を探す（氏名・診察券番号） ----------
/**
 * 氏名または診察券番号で、この店舗の予約（予約表のセル・WEB 予約）を探す（{ q }）。
 * 診察券番号は、店舗設定で取り込んだ患者一覧で氏名に直し、WEB 予約に書かれた診察券番号とも合わせる。
 * 期間は 30 日前から 1 年先まで（予約表は保存期間を過ぎると消えるため、それより前は出ない）
 */
function adm_find_get(): never
{
    AccessLog::view('予約を探す', false);
    $ctx = Auth::context();
    $sid = $ctx['store']['id'];
    $q = trim(mb_convert_kana((string)Http::query('q', ''), 'asn', 'UTF-8'));
    if (mb_strlen($q) < 1) Http::json(['rows' => [], 'names' => []]);
    $today = Time::nowJst()['date'];
    $from = Time::addDays($today, -30);
    $to = Time::addDays($today, 366);
    $names = [];
    $cardNos = [];
    $resNos = [];
    if (preg_match('/^w-?(\d{4,5})$/i', $q, $wm)) {
        // 予約番号（W-4821）。その予約のお名前で予約表も探す（画面には「カルテNo 姓」で返す）
        $resNos = [$wm[1]];
        foreach (Db::all('SELECT name FROM reservation WHERE storeId = ? AND resNo = ?', [$sid, $wm[1]]) as $r) $names[] = (string)$r['name'];
        $names = array_values(array_unique($names));
    } elseif (preg_match('/^\d{1,12}[a-z]?$/i', $q)) {
        // 診察券番号 → 氏名（頭の 0 は付けても付けなくても同じ）
        $no = (string)(int)preg_replace('/[a-z]$/i', '', $q);
        foreach (Db::all('SELECT cardNo, name FROM patient_card WHERE storeId = ?', [$sid]) as $p) {
            if ((string)(int)preg_replace('/[a-z]$/i', '', (string)$p['cardNo']) === $no) $names[] = (string)$p['name'];
        }
        $names = array_values(array_unique($names));
        $cardNos = [$q, $no];
    } else {
        $names = [$q];
    }
    $flat = fn(string $s) => str_replace([' ', '　'], '', $s);
    $rows = [];
    $seenRes = [];
    // 予約表のセル（電話・窓口・WEB）
    if ($names) {
        $conds = implode(' OR ', array_fill(0, count($names), "REPLACE(REPLACE(c.text, ' ', ''), '　', '') LIKE ?"));
        $params = array_merge([$sid, $from, $to], array_map(fn($n) => '%' . $flat($n) . '%', $names));
        foreach (Db::all("SELECT c.date, c.time, c.bed, c.text, c.phone, c.visited, c.cardNo, r.id AS rId, r.phone AS rPhone, r.cardNo AS rCardNo, r.resNo AS rNo FROM cell c LEFT JOIN reservation r ON r.id = c.reservationId
            WHERE c.storeId = ? AND c.date BETWEEN ? AND ? AND c.bed > 0 AND ($conds) ORDER BY c.date ASC, c.time ASC LIMIT 200", $params) as $c) {
            if (Text::isContinuationText((string)$c['text']) || !Availability::isPatientText($c['text'])) continue;
            if ($c['rId']) $seenRes[$c['rId']] = true;
            $rows[] = ['date' => $c['date'], 'time' => (int)$c['time'], 'bed' => (int)$c['bed'], 'text' => Pii::cellLabel($sid, (string)$c['text'], $c['cardNo'] ?: $c['rCardNo'], $c['rNo']), 'source' => $c['rId'] ? 'WEB' : ($c['phone'] ? 'PHONE' : 'GRID'),
                'phone' => Text::maskPhone($c['rPhone'] ?? $c['phone'] ?? ''), 'resId' => $c['rId'] ?: null, 'status' => 'BOOKED', 'visited' => (bool)$c['visited']];
        }
    }
    // WEB 予約（取り消し済みも。診察券番号で入れた WEB 予約も）
    $wc = [];
    $wp = [$sid, $from, $to];
    foreach ($names as $n) { $wc[] = "REPLACE(REPLACE(name, ' ', ''), '　', '') LIKE ?"; $wp[] = '%' . $flat($n) . '%'; }
    foreach ($cardNos as $cn) { $wc[] = 'cardNo = ?'; $wp[] = $cn; }
    foreach ($resNos as $rn) { $wc[] = 'resNo = ?'; $wp[] = $rn; }
    if ($wc) {
        foreach (Db::all('SELECT id, date, time, bed, name, kind, phone, status, cardNo, resNo FROM reservation WHERE storeId = ? AND date BETWEEN ? AND ? AND (' . implode(' OR ', $wc) . ') ORDER BY date ASC, time ASC LIMIT 200', $wp) as $r) {
            if (isset($seenRes[$r['id']])) continue;
            $rows[] = ['date' => $r['date'], 'time' => (int)$r['time'], 'bed' => (int)$r['bed'], 'text' => PublicApi::cellName($r['kind'], Pii::label($sid, (string)$r['name'], $r['cardNo'], $r['resNo'])), 'source' => 'WEB',
                'phone' => Text::maskPhone($r['phone']), 'resId' => $r['id'], 'status' => $r['status'] === 'CANCELLED' ? 'CANCELLED' : 'MISSING', 'visited' => false];
        }
    }
    usort($rows, fn($a, $b) => [$a['date'], $a['time']] <=> [$b['date'], $b['time']]);
    // 診察券番号から分かったお名前も「カルテNo 姓」で返す
    Http::json(['rows' => $rows, 'names' => array_map(fn($n) => Pii::label($sid, $n, $cardNos[1] ?? null), $names), 'today' => $today]);
}


/** 店舗設定：本部が作った、この店舗の媒体別の WEB 予約の URL（見る・保存するだけ。追加・変更は本部） */
function adm_media_urls(): never
{
    // この店舗で使う WEB 予約の URL・QR（本部が作った集客経路。店舗をしぼっていない URL と、この店舗を選んだ URL）
    $ctx = Auth::context();
    $code = $ctx['store']['code'];
    $today = Time::nowJst()['date'];
    $out = [];
    foreach (Db::all('SELECT * FROM campaign WHERE code IS NOT NULL ORDER BY createdAt ASC, id ASC') as $r) {
        $st = Campaign::stores($r['stores'] ?? null);
        if ($st && !in_array($code, $st, true)) continue;
        $out[] = ['code' => $r['code'], 'name' => $r['label'], 'trig' => $r['trig'], 'campaign' => Campaign::showing($r, $code, $today) ? $r['name'] : ''];
    }
    Http::json(['rows' => $out]);
}

/** ストーリー画像のテーマ（色と見出しの形）。空＝おまかせ（店舗コードから決める）。店舗ごとに覚える */
const STORY_THEMES = ['sky', 'sakura', 'mint', 'orange', 'lavender', 'lemon', 'navy', 'momiji'];
function adm_story_theme_get(): never
{
    $ctx = Auth::context();
    Http::json(['theme' => (string)(Db::one('SELECT storyTheme FROM store WHERE id = ?', [$ctx['store']['id']])['storyTheme'] ?? '')]);
}
function adm_story_theme_put(): never
{
    $ctx = Auth::context();
    Http::requireJson();
    $t = (string)(Http::body()['theme'] ?? '');
    if ($t !== '' && !in_array($t, STORY_THEMES, true)) Http::error('bad request', 400);
    Db::exec('UPDATE store SET storyTheme = ? WHERE id = ?', [$t, $ctx['store']['id']]);
    Http::json(['ok' => true]);
}

/** ストーリー画像に貼る予約ページの URL（Instagram ストーリーズ用の URL。全店共通の印・この店舗の予約ページ） */
function adm_story_url(): never
{
    $ctx = Auth::context();
    $e = Campaign::storyEntry();
    Http::json(['code' => $e['code'], 'label' => $e['label'], 'trig' => $e['trig'], 'url' => Campaign::url((string)$e['code'], (string)$ctx['store']['code'])]);
}

/** WEB 予約を取消にして、いつ・どのアカウントで・何をして取消になったかを残す（予約・来院ログに出す） */
/**
 * 予約表のセルの変更を履歴（cell_log）に残す。kind：INPUT＝入力、EDIT＝書き換え、DELETE＝消した。
 * 2 枠目の文字（上記初診対応など）だけの変化は残さない。同じアカウントが 3 分以内に同じセルを打ち足し・打ち直した
 * （同じ人の名前のまま）ときは、直前の記録の「変更後」を直して 1 行にまとめる（1 文字ずつの記録で埋まらないように）
 */
function adm_log_cell_change(string $sid, string $date, int $time, int $bed, string $wasText, string $text, string $by, ?array $was): void
{
    $b = Text::isContinuationText($wasText) ? '' : $wasText;
    $a = Text::isContinuationText($text) ? '' : $text;
    if ($b === $a) return;
    $now = Time::nowJstDateTime();
    if ($b !== '' && $a !== '' && (str_starts_with($a, $b) || str_starts_with($b, $a) || Karte::isSamePerson($b, $a))) {
        $prev = Db::one("SELECT id, `before` FROM cell_log WHERE storeId = ? AND date = ? AND time = ? AND bed = ? AND byCode = ? AND `after` = ? AND kind IN ('INPUT', 'EDIT') AND snap IS NULL AND createdAt >= ? ORDER BY createdAt DESC LIMIT 1",
            [$sid, $date, $time, $bed, $by, $b, date('Y-m-d H:i:s', strtotime($now) - 180)]);
        if ($prev) {
            if ($prev['before'] === $a) Db::exec('DELETE FROM cell_log WHERE id = ?', [$prev['id']]);
            else Db::exec('UPDATE cell_log SET `after` = ?, createdAt = ? WHERE id = ?', [$a, $now, $prev['id']]);
            return;
        }
    }
    $kind = $b === '' ? 'INPUT' : ($a === '' ? 'DELETE' : 'EDIT');
    // 消したときは、WEB 予約・メニュー・担当・来院チェック・電話番号も残す（「元に戻す」で同じ場所に入れ直したら一緒に戻す）
    $snap = $kind === 'DELETE' && $was && ($was['reservationId'] || (string)$was['menus'] !== '' || (string)$was['staff'] !== '' || (int)$was['visited'] || $was['phone'] || !empty($was['cardNo']))
        ? json_encode(['rid' => $was['reservationId'], 'menus' => (string)$was['menus'], 'staff' => (string)$was['staff'], 'visited' => (int)$was['visited'], 'phone' => $was['phone'], 'cardNo' => $was['cardNo'] ?? null], JSON_UNESCAPED_UNICODE) : null;
    $note = $was && $was['reservationId'] && $kind !== 'INPUT' ? 'WEB予約のセル' : '';
    adm_log_event($sid, $date, $time, $bed, $kind, $b, $a, $by, $note, $snap);
}

/** 履歴（cell_log）に 1 行足す。kind：INPUT・EDIT・DELETE・CANCEL・MOVE・RESTORE */
function adm_log_event(string $sid, string $date, int $time, int $bed, string $kind, string $before, string $after, string $by, string $note = '', ?string $snap = null): void
{
    Db::exec('INSERT INTO cell_log (id, storeId, date, time, bed, `before`, `after`, byCode, createdAt, snap, kind, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [Db::newId(), $sid, $date, $time, $bed, mb_substr($before, 0, 100), mb_substr($after, 0, 100), mb_substr($by, 0, 20), Time::nowJstDateTime(), $snap, $kind, mb_substr($note, 0, 100)]);
}

/** 操作したアカウントのコード → 「店舗：〇〇店」「本部：〇〇」「管轄MG：〇〇」などの表示 */
function adm_who(string $code): string
{
    static $map = null;
    if ($map === null) {
        $map = ['WEB' => 'WEB予約（患者様）'];
        foreach (Db::all('SELECT code, name FROM store') as $s) $map[$s['code']] = '店舗：' . $s['name'];
        foreach (Db::all("SELECT a.code, a.role, a.name, a.area, s.name AS storeName FROM admin_account a LEFT JOIN store s ON s.id = a.storeId") as $a) {
            $role = ['hq' => '本部', 'mg' => '管轄MG', 'store' => '店舗', 'acct' => '経理'][$a['role']] ?? $a['role'];
            $nm = $a['role'] === 'store' ? (string)$a['storeName'] : trim((string)$a['name']);
            $map[$a['code']] = $role . '：' . ($nm !== '' ? $nm : $a['code']) . ($a['role'] === 'mg' && $a['area'] ? '（' . $a['area'] . '）' : '');
        }
    }
    if ($code === '') return '（記録なし）';
    return isset($map[$code]) ? $map[$code] . '（' . $code . '）' : $code;
}

/** WEB 予約が実際に来院したか（予約表の来院チェック）を予約にも残す（予約表のセルが保持期間で消えても、URL・QR ごとの来院の数に使えるように） */
function adm_res_visited_sync(?string $rid): void
{
    if (!$rid) return;
    Db::exec('UPDATE reservation SET visited = (SELECT COUNT(*) > 0 FROM cell WHERE reservationId = ? AND visited = 1) WHERE id = ?', [$rid, $rid]);
}

function adm_res_cancelled(string $rid, string $by, string $note): void
{
    Db::exec("UPDATE reservation SET status = 'CANCELLED', cancelledAt = ?, cancelledBy = ?, cancelNote = ? WHERE id = ? AND status <> 'CANCELLED'", [Time::nowJstDateTime(), mb_substr($by, 0, 60), mb_substr($note, 0, 100), $rid]);
}
