<?php
// 自賠責請求の速報集計：テーブルの自動作成・行の整形・操作記録・氏名の自動削除
declare(strict_types=1);

final class Jibai
{
    public const DEFAULT_NAME_RETENTION_DAYS = 180;
    public const MAX_AMOUNT = 99999999;
    private static bool $ensured = false;

    /** テーブルが無ければ作る（初期設定を再実行しなくても使えるようにする） */
    public static function ensureTables(bool $force = false): void
    {
        if (self::$ensured && !$force) return;
        self::$ensured = true;
        if (!$force) {
            $exists = Db::one("SELECT 1 AS x FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'jibai_log'");
            if ($exists) { self::ensureColumns(); return; }
        }
        $sql = file_get_contents(dirname(__DIR__) . '/sql/jibai.sql');
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        $pdo = Db::pdo();
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            if ($stmt !== '') $pdo->exec($stmt);
        }
        self::ensureColumns();
    }

    /** 後から追加した列が無ければ足す（MySQL 8 は ADD COLUMN IF NOT EXISTS が使えないため自前で確認） */
    private static function ensureColumns(): void
    {
        $added = [['jibai_claim', 'invoiceYm', 'ALTER TABLE `jibai_claim` ADD COLUMN `invoiceYm` CHAR(7) NULL AFTER `seq`'],
            // 提出のときに入れる未請求者数（自賠の患者様のうち、請求ができていない人の人数）
            ['jibai_month', 'unclaimed', 'ALTER TABLE `jibai_month` ADD COLUMN `unclaimed` INT NULL AFTER `submittedBy`']];
        foreach ($added as [$table, $col, $ddl]) {
            $r = Db::one('SELECT 1 AS x FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$table, $col]);
            if (!$r) Db::pdo()->exec($ddl);
        }
    }

    /** 全社設定（氏名の保持日数）。無ければ既定値で作成 */
    public static function setting(): array
    {
        self::ensureTables();
        $r = Db::one('SELECT * FROM jibai_setting WHERE id = 1');
        if (!$r) {
            Db::exec('INSERT INTO jibai_setting (id, nameRetentionDays) VALUES (1, ?)', [self::DEFAULT_NAME_RETENTION_DAYS]);
            $r = Db::one('SELECT * FROM jibai_setting WHERE id = 1');
        }
        return ['nameRetentionDays' => (int)$r['nameRetentionDays']];
    }

    /** "YYYY-MM" の妥当性（2020-01 〜 2099-12） */
    public static function isValidYm(?string $ym): bool
    {
        return Time::isValidMonth($ym) && $ym >= '2020-01' && $ym <= '2099-12';
    }

    /** 今月の "YYYY-MM" */
    public static function currentYm(): string
    {
        return substr(Time::nowJst()['date'], 0, 7);
    }

    public static function claimRow(array $r): array
    {
        return [
            'id' => $r['id'],
            'ym' => $r['ym'],
            'patientNo' => (string)$r['patientNo'],
            // お名前は「カルテNo 姓」（フルネームは出さない。依頼者の決定：自賠請求はカルテNo で対応）
            'patientName' => $r['patientName'] === null ? null : (isset($r['storeId']) ? Pii::label((string)$r['storeId'], (string)$r['patientName'], (string)$r['patientNo']) : Text::surname((string)$r['patientName'])),
            'days' => $r['days'] === null ? null : (int)$r['days'],
            'amount' => (int)$r['amount'],
            'source' => (string)$r['source'],
            'invoiceYm' => $r['invoiceYm'] === null ? null : (string)$r['invoiceYm'],
            'verifiedAmount' => $r['verifiedAmount'] === null ? null : (int)$r['verifiedAmount'],
            'verifiedAt' => $r['verifiedAt'],
            'verifiedBy' => $r['verifiedBy'],
            'note' => $r['note'] === null ? '' : (string)$r['note'],
            'createdBy' => (string)$r['createdBy'],
            'createdAt' => $r['createdAt'],
            'updatedAt' => $r['updatedAt'],
        ];
    }

    public static function monthRow(?array $r): ?array
    {
        if (!$r) return null;
        return ['status' => (string)$r['status'], 'submittedAt' => $r['submittedAt'], 'submittedBy' => $r['submittedBy'], 'unclaimed' => isset($r['unclaimed']) ? (int)$r['unclaimed'] : null];
    }

    public static function claims(string $storeId, string $ym): array
    {
        return array_map([self::class, 'claimRow'], Db::all('SELECT * FROM jibai_claim WHERE storeId = ? AND ym = ? ORDER BY seq ASC, createdAt ASC, id ASC', [$storeId, $ym]));
    }

    public static function month(string $storeId, string $ym): ?array
    {
        return self::monthRow(Db::one('SELECT * FROM jibai_month WHERE storeId = ? AND ym = ?', [$storeId, $ym]));
    }

    public const DEADLINE_DAY = 5; // 提出の締め切り：翌月 5 日

    /** その月の最終営業日（定休日・祝日・終日の臨時休業を除く） */
    public static function lastBusinessDay(array $store, array $setting, string $ym): string
    {
        $d = date('Y-m-t', strtotime($ym . '-01 00:00:00 UTC'));
        for ($i = 0; $i < 15; $i++) {
            $day = Settings::dayRow(Db::one('SELECT * FROM day_status WHERE storeId = ? AND date = ?', [$store['id'], $d]));
            $closed = Settings::closedOf($day);
            if ($closed !== true && Settings::storeSessions($store, $setting, $d, $closed)) return $d;
            $d = Time::addDays($d, -1);
        }
        return date('Y-m-t', strtotime($ym . '-01 00:00:00 UTC'));
    }

    /** その日の営業終了の時刻（0:00 からの分。最後の枠の終わり） */
    public static function closingMinutes(array $store, array $setting, string $date): int
    {
        $day = Settings::dayRow(Db::one('SELECT * FROM day_status WHERE storeId = ? AND date = ?', [$store['id'], $date]));
        $sessions = Settings::storeSessions($store, $setting, $date, Settings::closedOf($day));
        return $sessions ? max(array_map(fn($x) => (int)$x['lastAdmin'], $sessions)) + (int)$setting['slotMinutes'] : 0;
    }

    /**
     * 提出のアラート：その月の最終営業日の営業終了の時刻から、提出するまで（締め切りの翌月 5 日を過ぎたら「過ぎています」）。
     * 前の月が未提出ならそちら、済んでいれば今月の最終営業日から今月。提出済み（請求者なしを含む）なら null
     */
    public static function alertFor(array $store, array $setting, string $today, int $nowMin = 24 * 60): ?array
    {
        if ((int)($store['hqOnly'] ?? 0) || !(int)($store['active'] ?? 1)) return null;
        $cur = substr($today, 0, 7);
        [$y, $m] = array_map('intval', explode('-', $cur));
        $prev = sprintf('%04d-%02d', $m === 1 ? $y - 1 : $y, $m === 1 ? 12 : $m - 1);
        $sent = fn(string $ym) => (($mo = self::month((string)$store['id'], $ym)) && $mo['status'] === 'SUBMITTED');
        // 前の月が未提出なら、まずそちら（締め切りを過ぎても、提出するまで出す）。前の月が済んでいれば、今月の最終営業日の営業終了の時刻から今月
        $last = self::lastBusinessDay($store, $setting, $cur);
        $started = $today > $last || ($today === $last && $nowMin >= self::closingMinutes($store, $setting, $last));
        if (!$sent($prev)) $ym = $prev;
        elseif ($started && !$sent($cur)) $ym = $cur;
        else return null;
        [$yy, $mm] = array_map('intval', explode('-', $ym));
        $deadline = sprintf('%04d-%02d-%02d', $mm === 12 ? $yy + 1 : $yy, $mm === 12 ? 1 : $mm + 1, self::DEADLINE_DAY);
        $left = (int)((strtotime($deadline . ' 00:00:00 UTC') - strtotime($today . ' 00:00:00 UTC')) / 86400);
        return ['ym' => $ym, 'deadline' => $deadline, 'daysLeft' => $left, 'overdue' => $left < 0];
    }

    /** 操作記録（氏名は残さない） */
    public static function log(string $storeId, string $ym, ?string $claimId, string $action, ?string $detail, string $byCode): void
    {
        Db::exec('INSERT INTO jibai_log (id, storeId, ym, claimId, action, detail, byCode) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [Db::newId(), $storeId, $ym, $claimId, $action, $detail === null ? null : mb_substr($detail, 0, 300), $byCode]);
    }

    public static function logs(string $storeId, string $ym, int $limit = 50): array
    {
        return array_map(fn($r) => ['id' => $r['id'], 'claimId' => $r['claimId'], 'action' => $r['action'], 'detail' => $r['detail'], 'byCode' => $r['byCode'], 'createdAt' => $r['createdAt']],
            Db::all('SELECT * FROM jibai_log WHERE storeId = ? AND ym = ? ORDER BY createdAt DESC, id DESC LIMIT ' . $limit, [$storeId, $ym]));
    }

    /** データがある月の一覧（新しい順） */
    public static function monthsWithData(?string $storeId = null, int $limit = 24): array
    {
        $where = $storeId === null ? '' : 'WHERE storeId = ?';
        $params = $storeId === null ? [] : [$storeId, $storeId];
        $rows = Db::all("SELECT ym FROM jibai_claim $where UNION SELECT ym FROM jibai_month $where UNION SELECT invoiceYm AS ym FROM jibai_claim " . ($storeId === null ? 'WHERE invoiceYm IS NOT NULL' : 'WHERE storeId = ? AND invoiceYm IS NOT NULL') . " ORDER BY ym DESC LIMIT $limit", $storeId === null ? [] : [$storeId, $storeId, $storeId]);
        return array_values(array_unique(array_map(fn($r) => $r['ym'], $rows)));
    }

    /**
     * 保持期間を過ぎた月の氏名を消す（金額などの集計値は残す）。
     * 対象月の翌月 1 日から nameRetentionDays 日を過ぎた月が対象
     */
    public static function cleanupNames(): array
    {
        self::ensureTables();
        $days = self::setting()['nameRetentionDays'];
        $limitYm = substr(Time::addDays(Time::nowJst()['date'], -$days), 0, 7);
        $n = Db::exec('UPDATE jibai_claim SET patientName = NULL WHERE ym < ? AND patientName IS NOT NULL', [$limitYm]);
        return ['beforeMonth' => $limitYm, 'namesCleared' => $n];
    }
}
