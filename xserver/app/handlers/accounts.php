<?php
// 本部アカウント（一人ずつ）の発行・停止と、操作の記録（/api/admin/hq/accounts, /api/admin/hq/audit）
declare(strict_types=1);

const OWNER_CODE = 'HQ'; // 最初の管理者アカウント。停止や権限の取り消しはできない

function acc_row(array $a): array
{
    return ['id' => $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'role' => $a['role'], 'area' => (string)($a['area'] ?? ''), 'active' => (bool)$a['active'], 'canManage' => (bool)$a['canManage'], 'canStaffing' => (bool)(int)($a['canStaffing'] ?? 0) || $a['code'] === OWNER_CODE,
        'lastLoginAt' => $a['lastLoginAt'] ? Time::formatDateTimeShort($a['lastLoginAt']) : '', 'owner' => $a['code'] === OWNER_CODE];
}

function hq_accounts_get(): never
{
    Auth::requireHq();
    $me = Auth::account();
    $rows = Db::all("SELECT * FROM admin_account WHERE role IN ('hq', 'mg', 'acct') ORDER BY code = ? DESC, FIELD(role, 'hq', 'mg', 'acct'), active DESC, createdAt ASC", [OWNER_CODE]);
    Http::json(['accounts' => array_map('acc_row', $rows), 'me' => ['id' => $me['id'], 'canManage' => (bool)$me['canManage']],
        'areas' => array_column(Db::all('SELECT name FROM area ORDER BY sortOrder ASC, name ASC'), 'name')]);
}

function hq_accounts_post(): never
{
    Auth::requireManager();
    Http::requireJson();
    $b = Http::body();
    $code = trim((string)($b['code'] ?? ''));
    $name = mb_substr(trim((string)($b['name'] ?? '')), 0, 30);
    $password = (string)($b['password'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{2,20}$/', $code)) Http::error('ID は英数字 2〜20 文字にしてください', 400);
    if ($name === '') Http::error('名前を入力してください', 400);
    if ($p = Auth::passwordProblem($password, $code)) Http::error($p, 400);
    // 種類：本部（hq）・管轄MG（mg：エリアを選ぶ）・経理（acct）
    $role = in_array($b['role'] ?? 'hq', ['hq', 'mg', 'acct'], true) ? (string)($b['role'] ?? 'hq') : 'hq';
    $area = $role === 'mg' ? trim((string)($b['area'] ?? '')) : null;
    if ($role === 'mg' && !Db::one('SELECT id FROM area WHERE name = ?', [$area])) Http::error('管轄エリアを選んでください', 400);
    if (Db::one('SELECT 1 AS x FROM admin_account WHERE code = ?', [$code]) || Db::one('SELECT 1 AS x FROM store WHERE code = ?', [$code])) Http::error('この ID はすでに使われています（店舗コードとも重ならないようにしてください）', 400);
    // 本部が決めたパスワードなので、本人が最初にログインしたら変更をお願いする
    Db::exec('INSERT INTO admin_account (id, code, passwordHash, role, storeId, name, active, canManage, area, canStaffing, mustChange) VALUES (?, ?, ?, ?, NULL, ?, 1, ?, ?, ?, 1)',
        [Db::newId(), $code, password_hash($password, PASSWORD_BCRYPT), $role, $name, $role === 'hq' && Http::bool($b, 'canManage') ? 1 : 0, $area, $role !== 'acct' && Http::bool($b, 'canStaffing', false) ? 1 : 0]);
    Http::json(['ok' => true]);
}

/** 名前・停止／再開・権限・パスワード再設定（{ id, name?, active?, canManage?, password? }） */
function hq_accounts_put(): never
{
    Auth::requireManager();
    Http::requireJson();
    $b = Http::body();
    $me = Auth::account();
    $a = Db::one("SELECT * FROM admin_account WHERE id = ? AND role IN ('hq', 'mg', 'acct')", [(string)($b['id'] ?? '')]);
    if (!$a) Http::error('not found', 404);
    $set = [];
    $params = [];
    if (array_key_exists('name', $b)) {
        $n = mb_substr(trim((string)$b['name']), 0, 30);
        if ($n === '') Http::error('名前を入力してください', 400);
        $set[] = 'name = ?'; $params[] = $n;
    }
    foreach (['active' => '停止', 'canManage' => '発行・停止の権限の取り消し'] as $k => $what) {
        if (!array_key_exists($k, $b)) continue;
        $v = Http::bool($b, $k);
        if (!$v && $a['code'] === OWNER_CODE) Http::error("管理者アカウント（HQ）は{$what}ができません", 400);
        if (!$v && $a['id'] === $me['id']) Http::error("自分のアカウントは{$what}ができません", 400);
        $set[] = "$k = ?"; $params[] = $v ? 1 : 0;
    }
    // 種類の変更（本部・管轄MG・経理）。管理者（HQ）と自分は変えられない。変えた人は次の操作でログインし直しになる
    if (array_key_exists('role', $b) && $b['role'] !== $a['role']) {
        $role = (string)$b['role'];
        if (!in_array($role, ['hq', 'mg', 'acct'], true)) Http::error('bad request', 400);
        if ($a['code'] === OWNER_CODE) Http::error('管理者アカウント（HQ）の種類は変えられません', 400);
        if ($a['id'] === $me['id']) Http::error('自分のアカウントの種類は変えられません', 400);
        if ($role === 'mg' && !array_key_exists('area', $b) && !Db::one('SELECT id FROM area WHERE name = ?', [(string)($a['area'] ?? '')])) Http::error('管轄エリアを選んでください', 400);
        $set[] = 'role = ?'; $params[] = $role;
        if ($role !== 'hq') { $set[] = 'canManage = 0'; }
        if ($role !== 'mg') { $set[] = 'area = NULL'; }
        if ($role === 'acct') { $set[] = 'canStaffing = 0'; }
        $a['role'] = $role;
    }
    if (array_key_exists('area', $b)) {
        if ($a['role'] !== 'mg' || !Db::one('SELECT id FROM area WHERE name = ?', [(string)$b['area']])) Http::error('管轄エリアを選んでください', 400);
        $set[] = 'area = ?'; $params[] = (string)$b['area'];
    }
    if (array_key_exists('canManage', $b) && $a['role'] !== 'hq' && Http::bool($b, 'canManage')) Http::error('発行・停止の権限は本部アカウントだけに付けられます', 400);
    // 人員基準を入れられる権限（本部・管轄MG）。管理者（HQ）は外せない
    if (array_key_exists('canStaffing', $b)) {
        $v = Http::bool($b, 'canStaffing');
        if ($v && $a['role'] === 'acct') Http::error('人員基準の権限は本部・管轄MG のアカウントに付けられます', 400);
        if (!$v && $a['code'] === OWNER_CODE) Http::error('管理者アカウント（HQ）の人員基準の権限は外せません', 400);
        $set[] = 'canStaffing = ?'; $params[] = $v ? 1 : 0;
    }
    if (array_key_exists('password', $b)) {
        // 管理者アカウント（HQ）のパスワードは本人しか変えられない（乗っ取りを防ぐ）
        if ($a['code'] === OWNER_CODE && $me['code'] !== OWNER_CODE) Http::error('管理者アカウント（HQ）のパスワードは、HQ 本人しか変えられません', 403);
        $pw = (string)$b['password'];
        if ($p = Auth::passwordProblem($pw, (string)$a['code'])) Http::error($p, 400);
        $set[] = 'passwordHash = ?'; $params[] = password_hash($pw, PASSWORD_BCRYPT);
        // ほかの人が決めたパスワードなら、本人に変更をお願いする
        $set[] = 'mustChange = ?'; $params[] = $a['id'] === ($me['accountId'] ?? $me['id'] ?? '') ? 0 : 1;
    }
    if ($set) Db::exec('UPDATE admin_account SET ' . implode(', ', $set) . ' WHERE id = ?', array_merge($params, [$a['id']]));
    // パスワードの再設定・停止：そのアカウントで今ログインしている画面も使えなくする
    if (array_key_exists('password', $b) || (array_key_exists('active', $b) && !Http::bool($b, 'active'))) Auth::revoke('id = ?', [$a['id']]);
    Http::json(['ok' => true]);
}

function hq_audit_get(): never
{
    Auth::requireManager();
    // 操作した人で絞り込み（?account=アカウントの id。空なら全員）
    $acc = (string)(Http::query('account') ?? '');
    $rows = $acc !== ''
        ? Db::all('SELECT * FROM audit_log WHERE accountId = ? ORDER BY id DESC LIMIT 300', [$acc])
        : Db::all('SELECT * FROM audit_log ORDER BY id DESC LIMIT 300');
    // 選択肢：記録に出てくる人（本部の人を先、次に店舗。表示名は最新の記録のもの）
    $actors = Db::all('SELECT l.accountId, l.actor, a.role, s.name AS storeName, (SELECT COUNT(*) FROM audit_log c WHERE c.accountId = l.accountId) AS n
        FROM audit_log l JOIN (SELECT accountId, MAX(id) AS mid FROM audit_log GROUP BY accountId) m ON m.mid = l.id
        LEFT JOIN admin_account a ON a.id = l.accountId LEFT JOIN store s ON s.id = a.storeId ORDER BY (a.role = \'hq\') DESC, l.actor ASC');
    $label = fn($x) => $x['role'] === 'store' && $x['storeName'] ? "{$x['storeName']}（{$x['actor']}）" : $x['actor'];
    Http::json(['actors' => array_map(fn($x) => ['id' => $x['accountId'], 'label' => $label($x), 'hq' => $x['role'] !== 'store', 'count' => (int)$x['n']], $actors), 'rows' => array_map(fn($r) => ['at' => Time::formatDateTimeShort($r['at']), 'actor' => $r['actor'], 'store' => $r['storeCode'], 'action' => $r['action'], 'detail' => $r['detail'], 'ok' => (int)$r['status'] < 400], $rows)]);
}

// ---------- 操作の記録 ----------
const AUDIT_LABEL = [
    'hq_campaigns_put' => '経路別キャンペーン', 'hq_campaigns_delete' => '経路別キャンペーンの削除', 'hq_insurance_put' => '保険のご負担の目安',
    'hq_special_bulk_put' => '特別な営業日（まとめて）', 'hq_special_bulk_delete' => '特別な営業日の解除（まとめて）',
    'adm_cells_put' => '予約表の入力', 'adm_visit_put' => '来院チェック', 'adm_cancel_post' => 'キャンセル名簿へ移動', 'adm_cancel_delete' => 'キャンセルを戻す',
    'adm_days_put' => '日の設定（公開・休診・枠数）', 'adm_shifts_put' => 'シフト', 'adm_help_in_put' => 'ヘルプ（他店から）',
    'adm_block_post' => 'ブロックの追加', 'adm_move_post' => '予約の変更（日時の移動）', 'adm_cell_menus_put' => '予約表のメニュー', 'adm_cell_staff_put' => '予約表の担当者', 'adm_patients_post' => '患者一覧（診察券番号）の取り込み', 'adm_block_delete' => 'ブロックの解除', 'adm_staff_post' => 'スタッフ追加', 'adm_staff_put' => 'スタッフ変更', 'adm_staff_delete' => 'スタッフ削除',
    'adm_store_put' => '店舗設定', 'adm_store_patch' => '自分のパスワード変更',
    'karte_post' => 'カルテ集計 行の追加', 'karte_patch' => 'カルテ集計 入力', 'karte_delete' => 'カルテ集計 行の削除', 'karte_import' => '新患継続率 スプレッドシートの取り込み',
    'hq_settings_put' => '全店共通設定', 'hq_stores_post' => '店舗の追加', 'hq_karte_options_put' => '選択肢（カルテ・メニュー）', 'hq_areas_put' => 'エリア',
    'hq_accounts_post' => '本部アカウントの発行', 'hq_accounts_put' => '本部アカウントの変更',
    'hq_stores_put' => '店舗の変更・停止・削除', 'hq_stores_page_put' => '店舗えらびページの公開', 'hq_referrals_put' => '紹介元（業者）・媒体の QR', 'hq_privacy_put' => 'プライバシーポリシー', 'mado_day_put' => '窓口集計 入力', 'mado_import' => '窓口集計 取り込み', 'hq_jibai_submit_empty' => '自賠請求 請求者なし（本部・MG）', 'mado_month_put' => '窓口集計 月の欄', 'mado_henrei_put' => '返戻 入力', 'mado_henrei_delete' => '返戻 削除', 'acct_mado_check' => '窓口集計 経理確認', 'acct_mado_target' => '売上目標', 'hq_goods_put' => '物販の商品', 'staffing_std_put' => '人員基準', 'churn_post' => '離反者リスト 行の追加', 'churn_patch' => '離反者リスト 入力', 'churn_delete' => '離反者リスト 行の削除', 'churn_import' => '離反者リスト 取り込み', 'follow_patch' => '2週間フォロー 入力', 'closure_put' => '臨時休業（まとめて）', 'report_value_put' => '日報 入力', 'hq_report_items_put' => '日報の項目', 'report_target_put' => '日報の目標', 'adm_special_days_put' => '特別な営業日', 'adm_block_cells_post' => '予約表で選んだ枠のブロック・解除', 'adm_kind_block_post' => 'WEBの受付を止める時間（新規・再来・既存）', 'adm_block_suggest_post' => 'ブロックの提案（承認・止めない）', 'adm_kind_block_delete' => 'WEBの受付を止める時間の解除', 'adm_cell_phone_put' => '電話予約の電話番号', 'adm_special_days_delete' => '特別な営業日の削除', 'hq_jibai_settings_put' => '自賠の設定', 'adm_cancel_patch' => 'キャンセル名簿のメモ', 'adm_reservations_delete' => 'WEB予約の削除',
    'hq_api_keys_post' => '集計API キーの発行', 'hq_api_keys_put' => '集計API キーの変更・停止', 'hq_api_keys_delete' => '集計API キーの削除',
    'jibai_submit' => '自賠請求の提出', 'jibai_claims_put' => '自賠請求の変更', 'jibai_claims_delete' => '自賠請求の削除', 'jibai_verify' => '自賠請求の確認',
];

/** 管理画面の書き込み操作を記録する（応答のあとに書く。氏名などの個人情報は残さない） */
function audit_register(string $fn, string $method): void
{
    if ($method === 'GET' || in_array($fn, ['adm_login', 'adm_logout', 'adm_switch'], true) || !str_starts_with($fn, 'adm_') && !str_starts_with($fn, 'hq_') && !str_starts_with($fn, 'karte_') && !str_starts_with($fn, 'jibai_') && !str_starts_with($fn, 'mado_') && !str_starts_with($fn, 'acct_') && !str_starts_with($fn, 'staffing_') && !str_starts_with($fn, 'churn_') && !str_starts_with($fn, 'follow_') && $fn !== 'closure_put' && !str_starts_with($fn, 'report_')) return;
    $s = Auth::session();
    if (!$s) return;
    $b = json_decode((string)file_get_contents('php://input'), true);
    if (($fn === 'karte_import' || $fn === 'churn_import') && is_array($b) && !empty($b['dryRun'])) return; // 取り込み前の確認は記録しない
    $detail = [];
    foreach (['date', 'code', 'month'] as $k) if (is_array($b) && is_scalar($b[$k] ?? null) && $b[$k] !== '') $detail[] = (string)$b[$k];
    $ja = ['karteNo' => 'カルテNo', 'kind' => '新・再', 'trig' => 'きっかけ', 'trigDetail' => '内訳', 'name' => '名前', 'age' => '年齢', 'sex' => '性別', 'symptomCat' => '症状カテゴリー',
        'symptom' => '症状', 'staff' => '担当', 'treatment' => '施術', 'visits' => '2〜6回目', 'stopped' => '中止', 'transferred' => '転院', 'survey' => 'アンケート', 'date' => '日付', 'active' => '利用中／停止', 'canManage' => '発行・停止の権限', 'password' => 'パスワード再設定'];
    $keys = fn(array $x) => implode('・', array_map(fn($k) => $ja[$k] ?? $k, array_keys($x)));
    if (is_array($b) && isset($b['patch']) && is_array($b['patch'])) $detail[] = '項目：' . $keys($b['patch']);
    if ($fn === 'karte_import' && is_array($b) && is_array($b['rows'] ?? null)) $detail[] = count($b['rows']) . ' 行';
    if ($fn === 'hq_accounts_put' && is_array($b)) {
        $t = Db::one('SELECT code, name FROM admin_account WHERE id = ?', [(string)($b['id'] ?? '')]);
        $detail[] = ($t ? "{$t['name']}（{$t['code']}）：" : '') . $keys(array_diff_key($b, ['id' => 1]));
    }
    register_shutdown_function(function () use ($fn, $s, $detail) {
        try {
            $store = Auth::resolveStore($s);
            $actor = $s['role'] !== 'store' ? ((Auth::account()['name'] ?? '') . '（' . $s['code'] . '）') : $s['code'];
            Db::exec('INSERT INTO audit_log (accountId, actor, storeCode, action, detail, status) VALUES (?, ?, ?, ?, ?, ?)', [
                $s['accountId'], mb_substr($actor, 0, 60), str_starts_with($fn, 'hq_') ? '' : (string)($store['code'] ?? ''), mb_substr(AUDIT_LABEL[$fn] ?? $fn, 0, 60), mb_substr(implode(' ', $detail), 0, 120), (int)http_response_code(),
            ]);
        } catch (Throwable $e) {
            error_log('[audit] ' . $e->getMessage());
        }
    });
}
