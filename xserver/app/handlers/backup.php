<?php
// 本部：毎日のバックアップ（鍵をかけて、サーバーの外のメールへ送る）の設定・今すぐ送る・今すぐ保存
declare(strict_types=1);

/** ログインのパスワードの確かめ（送り先・鍵を変える・保存するとき。乗っ取られた画面から送り先を変えられないように） */
function bk_check_password(array $s, array $b): void
{
    $key = 'backup-pw:' . $s['accountId'];
    if (RateLimit::blocked($key, 5)) Http::error('パスワードを何度も間違えたため、しばらく（10 分ほど）使えません', 429);
    $acc = Db::one('SELECT passwordHash FROM admin_account WHERE id = ?', [$s['accountId']]);
    if (!$acc || !password_verify((string)($b['password'] ?? ''), (string)$acc['passwordHash'])) {
        RateLimit::hit($key, 10 * 60);
        Http::error('パスワードが違います', 400);
    }
}

/** 今の状態 */
function bk_get(): never
{
    Auth::requireHq();
    Http::json(Backup::status());
}

/** 送り先・閉める鍵を変える（{ password, email?, publicKey? }）。前の送り先には「変わりました」と知らせる */
function bk_put(): never
{
    $s = Auth::requireHq();
    Http::requireJson();
    $b = Http::body();
    bk_check_password($s, $b);
    $old = Db::one('SELECT backupEmail FROM global_setting LIMIT 1');
    $oldEmail = trim((string)($old['backupEmail'] ?? ''));
    $set = []; $params = [];
    if (array_key_exists('email', $b)) {
        $email = trim((string)$b['email']);
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 200)) Http::error('メールアドレスの形が正しくありません', 400);
        $set[] = 'backupEmail = ?'; $params[] = $email;
    }
    if (array_key_exists('publicKey', $b)) {
        $pem = trim((string)$b['publicKey']);
        if (!Backup::validPublicKey($pem)) Http::error('鍵の形が正しくありません', 400);
        $set[] = 'backupPubKey = ?'; $params[] = $pem;
        $set[] = 'backupKeyAt = ?'; $params[] = Time::nowJstDateTime();
    }
    if (!$set) Http::error('bad request', 400);
    Db::exec('UPDATE global_setting SET ' . implode(', ', $set), $params);
    $who = adm_who((string)$s['code']);
    $what = implode('・', array_filter([array_key_exists('email', $b) ? '送り先' : '', array_key_exists('publicKey', $b) ? '鍵' : '']));
    AccessLog::write('backup', "バックアップの{$what}を変えた", 0, '', null);
    // 前の送り先に知らせる（知らないうちに送り先を変えられたら気づけるように）
    if ($oldEmail !== '') Mail::send([$oldEmail], '【お知らせ】WEB予約のバックアップの設定が変わりました', "WEB予約のバックアップの{$what}が変わりました（" . Time::nowJstDateTime() . " 日本時間・{$who}）。\n心当たりがない場合は、すぐに本部の担当者に確認してください。");
    Http::json(Backup::status());
}

/** 今すぐ作って送る */
function bk_run(): never
{
    Auth::requireHq();
    Http::requireSameOrigin(); // ほかのサイトから送らせないように
    if (!RateLimit::allow('backup-run', 10, 60 * 60)) Http::error('短い時間に何度も送ろうとしています。しばらくしてからお試しください', 429);
    $r = Backup::run();
    Http::json(['result' => $r, 'status' => Backup::status()]);
}

/** 今すぐ保存（鍵のかかったファイルを、この端末に保存する。{ password }） */
function bk_download(): never
{
    $s = Auth::requireHq();
    Http::requireJson();
    bk_check_password($s, Http::body());
    try { [$name, $bytes] = Backup::make(); } catch (Throwable $e) { Http::error($e->getMessage(), 400); }
    AccessLog::write('backup', 'バックアップを保存した', 1, '', null);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    echo $bytes;
    exit;
}
