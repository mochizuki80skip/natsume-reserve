<?php
// 個人情報の出力（Excel）の守り：
// ① 出力の前にパスワードを入れ直す（/api/admin/export-ticket で 1 回かぎり・5 分の許可を受け取る）
// ② ファイルにパスワードをかける（パスワードは出力の画面に 1 回だけ出す）
// ③ ファイルに「出したアカウント・日時」を入れる ④ 電話番号は下 4 桁（本部が選んだときだけ全部）⑤ 出力を記録する
declare(strict_types=1);

final class ExportGuard
{
    /** 個人情報を含む出力（このアドレスは許可がないと出せない） */
    public const PATHS = [
        '/api/admin/reservations/export', '/api/admin/hq/history/export', '/api/admin/karte/export', '/api/admin/hq/accidents/export',
        '/api/admin/accident-ends/export', '/api/admin/churn/export', '/api/admin/madoguchi/export', '/api/admin/acct/madoguchi/export',
    ];
    private const TICKET_SEC = 300;

    private static string $password = '';
    private static bool $fullPhone = false;

    /** 出力の許可を作る（パスワードを確かめたあと）。ファイルのパスワードも作る */
    public static function issue(array $s, string $path, bool $fullPhone): array
    {
        $token = bin2hex(random_bytes(16));
        $pw = self::filePassword();
        try { Db::exec('DELETE FROM export_ticket WHERE createdAt < ?', [date('Y-m-d H:i:s', strtotime(Time::nowJstDateTime()) - 86400)]); } catch (Throwable) {}
        Db::exec('INSERT INTO export_ticket (token, accountId, path, filePw, fullPhone, used, createdAt) VALUES (?, ?, ?, ?, ?, 0, ?)',
            [$token, $s['accountId'], $path, $pw, $fullPhone ? 1 : 0, Time::nowJstDateTime()]);
        return ['ticket' => $token, 'filePassword' => $pw];
    }

    /** 読みやすい 12 文字（まぎらわしい 0/O・1/l/I は使わない）。例：K7Q2-9MPX-4T8D */
    private static function filePassword(): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < 12; $i++) $out .= $chars[random_int(0, strlen($chars) - 1)];
        return substr($out, 0, 4) . '-' . substr($out, 4, 4) . '-' . substr($out, 8, 4);
    }

    /** 出力の前：許可を確かめて使い切る。出力の回数の上限も確かめる */
    public static function begin(string $target): void
    {
        $s = Auth::requireSession();
        $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $t = (string)Http::query('ticket', '');
        $row = preg_match('/^[0-9a-f]{32}$/', $t) ? Db::one('SELECT * FROM export_ticket WHERE token = ?', [$t]) : null;
        if (!$row || (int)$row['used'] || $row['accountId'] !== $s['accountId'] || $row['path'] !== $path
            || strtotime((string)$row['createdAt']) < strtotime(Time::nowJstDateTime()) - self::TICKET_SEC) {
            Http::error('出力の前に、もう一度パスワードを入れてください（画面の「Excel に保存」からやり直してください）', 403);
        }
        Db::exec('UPDATE export_ticket SET used = 1 WHERE token = ?', [$t]);
        AccessLog::guard('export', $target);
        self::$password = (string)$row['filePw'];
        self::$fullPhone = (bool)(int)$row['fullPhone'] && $s['role'] === 'hq';
        $acc = $s['role'] === 'store' ? '店舗：' . $s['code'] : (Auth::account()['name'] ?? $s['code']) . '（' . $s['code'] . '）';
        Xlsx::$stamp = '出力：' . $acc . '　' . substr(Time::nowJstDateTime(), 0, 16) . '　社外秘';
    }

    /** 電話番号：全部（本部が選んだとき）か下 4 桁 */
    public static function phone(?string $p): string
    {
        return self::$fullPhone ? Text::formatJpPhone($p) : Text::maskPhone($p);
    }

    /** 出力の最後：記録してパスワードをかけたファイルを返す */
    public static function finish(string $bytes, string $target, int $rows, ?string $storeId = null): string
    {
        $q = $_GET;
        unset($q['ticket']);
        AccessLog::write('export', $target, $rows, http_build_query($q) . (self::$fullPhone ? '（電話番号を全部）' : ''), $storeId);
        header('Cache-Control: no-store');
        return OfficeCrypto::encryptXlsx($bytes, self::$password);
    }
}
