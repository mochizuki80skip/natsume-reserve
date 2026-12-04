<?php
// WEB 予約の一時停止。本部が全店・店舗を選んで止める。再開の日時を決めておくと、その日時を過ぎたら自動で再開する。
// 止めている間、患者様のページ（店舗の予約ページ・URL／QR・店舗えらび）には停止のお知らせと店舗の電話番号を出し、WEB からの予約は受けない。
// 「ご予約の確認」はそのまま使える。店舗の管理画面・予約表はいつもどおり使える
declare(strict_types=1);

final class WebStop
{
    public const DEFAULT_MESSAGE = '大変ご迷惑をおかけしますが、ご予約は店舗へ直接お電話をお願いいたします。';

    /** 本部の設定。再開の日時を過ぎていたら、ここで止めるのをやめる（自動で再開） */
    public static function state(): array
    {
        $s = Settings::global();
        $on = (bool)(int)($s['webStopOn'] ?? 0);
        $until = ($s['webStopUntil'] ?? null) ? substr((string)$s['webStopUntil'], 0, 16) : null;
        if ($on && $until !== null && substr(Time::nowJstDateTime(), 0, 16) >= $until) {
            // 再開したら、過ぎた再開の日時は消す（次に止めるときに、古い日時が残らないように）
            Db::exec('UPDATE global_setting SET webStopOn = 0, webStopUntil = NULL WHERE id = 1');
            $on = false;
            $until = null;
        }
        return [
            'on' => $on,
            'all' => ($s['webStopScope'] ?? 'all') !== 'stores',
            'stores' => array_values(array_filter(explode(',', (string)($s['webStopStores'] ?? '')), fn($c) => $c !== '')),
            'reason' => (string)($s['webStopReason'] ?? ''),
            'message' => (string)($s['webStopMessage'] ?? ''),
            'until' => $until,
        ];
    }

    /** この店舗の WEB 予約を止めているか */
    public static function stopped(string $code): bool
    {
        $st = self::state();
        return $st['on'] && ($st['all'] || in_array($code, $st['stores'], true));
    }

    /** 全店を止めているか */
    public static function allStopped(): bool
    {
        $st = self::state();
        return $st['on'] && $st['all'];
    }

    /** 患者様に見せる文（理由・お知らせの文・再開の予定） */
    public static function forCustomer(): array
    {
        $st = self::state();
        $reason = trim($st['reason']);
        return [
            'headline' => $reason !== '' ? "現在、{$reason}のためWEB予約を停止中です。" : '現在、WEB予約を停止中です。',
            'message' => trim($st['message']) !== '' ? $st['message'] : self::DEFAULT_MESSAGE,
            'until' => $st['until'],
            'all' => $st['all'],
        ];
    }
}
