<?php
// 個人情報の出力・表示の記録（だれが・いつ・何を・何件）。短い時間に多すぎるときは止めて、本部に知らせる（記録に「警告」を残す）
declare(strict_types=1);

final class AccessLog
{
    /** 種類ごとの上限（回数・秒）。超えたら止めて警告を残す */
    private const LIMITS = ['export' => [10, 600], 'view' => [300, 600], 'phone' => [60, 600]];
    public const TARGETS_JA = ['export' => '出力', 'view' => '一覧・検索', 'phone' => '電話番号の表示', 'alert' => '警告'];

    /** 上限を確かめて記録する。上限を超えたら 429（警告を残す） */
    public static function note(string $kind, string $target, int $rows = 0, string $detail = '', ?string $storeId = null): void
    {
        self::guard($kind, $target, $storeId);
        self::write($kind, $target, $rows, $detail, $storeId);
    }

    /** 上限だけ確かめる（重い処理の前に） */
    public static function guard(string $kind, string $target, ?string $storeId = null): void
    {
        $s = Auth::session();
        if (!$s || !isset(self::LIMITS[$kind])) return;
        [$limit, $win] = self::LIMITS[$kind];
        if (RateLimit::allow("pii-$kind:" . $s['accountId'], $limit, $win)) return;
        // 同じ人の警告は 10 分に 1 回だけ残す
        if (RateLimit::allow("pii-alert:$kind:" . $s['accountId'], 1, $win)) {
            self::write('alert', $target, 0, '短い時間に多くの' . (self::TARGETS_JA[$kind] ?? $kind) . 'があったため止めました', $storeId);
        }
        throw new HttpError(429, '短い時間に多くの個人情報の' . (self::TARGETS_JA[$kind] ?? '操作') . 'がありました。安全のため止め、本部に知らせました。しばらくしてからお試しください。');
    }

    public static function write(string $kind, string $target, int $rows = 0, string $detail = '', ?string $storeId = null): void
    {
        $s = Auth::session();
        if (!$s) return;
        try {
            Db::exec('INSERT INTO access_log (id, at, byCode, role, storeId, kind, target, detail, rowsCount, ip) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [Db::newId(), Time::nowJstDateTime(), mb_substr($s['code'], 0, 40), $s['role'], $storeId, $kind, mb_substr($target, 0, 60), mb_substr($detail, 0, 200), $rows, substr(Http::clientIp(), 0, 45)]);
        } catch (Throwable $e) {
            error_log('[access log] ' . $e->getMessage());
        }
    }

    /** 個人情報の一覧・検索を見た記録（画面を開いた・条件を変えたとき）。$withQuery＝条件を残す（検索の言葉＝氏名は残さない） */
    public static function view(string $target, bool $withQuery = true): void
    {
        $s = Auth::session();
        if (!$s) return;
        $storeId = null;
        try { $storeId = Auth::resolveStore($s)['id'] ?? null; } catch (Throwable) {}
        $detail = $withQuery ? http_build_query($_GET) : '';
        self::guard('view', $target, $storeId);
        // 同じ人が同じ画面を同じ条件で開き直したときは、5 分に 1 回だけ記録する（記録が増えすぎないように）
        if (RateLimit::allow('pii-view-seen:' . $s['accountId'] . ':' . md5($target . '|' . $detail . '|' . $storeId), 1, 300)) self::write('view', $target, 0, $detail, $storeId);
    }

    /** 本部に出す警告の件数（直近 7 日） */
    public static function recentAlerts(): int
    {
        try {
            return (int)(Db::one("SELECT COUNT(*) AS n FROM access_log WHERE kind = 'alert' AND at >= ?", [date('Y-m-d H:i:s', strtotime(Time::nowJstDateTime()) - 7 * 86400)])['n'] ?? 0);
        } catch (Throwable) {
            return 0;
        }
    }
}
