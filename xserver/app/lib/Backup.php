<?php
declare(strict_types=1);

/**
 * 毎日のバックアップ（データを消された・壊された・入れなくなったときに戻すため）。
 * データベース全体を SQL にして固め（gzip）、「閉める鍵」（公開鍵）で鍵をかけて、サーバーの外のメール（本部専用）へ送る。
 * 「開ける鍵」（秘密鍵）はサーバーに置かないので、サーバーが乗っ取られてもバックアップの中身は読めない。
 * 送ったメールはサーバー側からは消せないので、サーバーごと消されても過去の分が残る。
 *
 * ファイルの形（.ntsbk）：1 行目「NTSBK1」、2 行目 JSON（alg・ek＝鍵をかけた AES の鍵・iv・tag・作った日時・元の大きさ）、3 行目から暗号文。
 * 鍵：RSA-OAEP（SHA-1。PHP の openssl と、ブラウザの WebCrypto で同じ形）で AES-256-GCM の鍵を包む。
 */
final class Backup
{
    /** メールに付けられる大きさの上限（Gmail は 25MB。base64 で 4/3 倍になるため） */
    public const MAX_MAIL_BYTES = 17 * 1024 * 1024;

    /** データベース全体の SQL（DROP → CREATE → INSERT）を gzip で固めたもの */
    public static function dumpGz(): string
    {
        $pdo = Db::pdo();
        $z = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
        $out = deflate_add($z, "-- なつめ接骨院グループ WEB予約 バックアップ " . Time::nowJstDateTime() . "（日本時間）\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n", ZLIB_NO_FLUSH);
        $tables = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
        foreach ($tables as [$t, $type]) {
            if ($type !== 'BASE TABLE') continue;
            $create = $pdo->query('SHOW CREATE TABLE `' . str_replace('`', '``', $t) . '`')->fetch(PDO::FETCH_NUM)[1];
            $out .= deflate_add($z, "\nDROP TABLE IF EXISTS `$t`;\n$create;\n", ZLIB_NO_FLUSH);
            $st = $pdo->query('SELECT * FROM `' . str_replace('`', '``', $t) . '`', PDO::FETCH_NUM);
            $buf = [];
            while ($row = $st->fetch()) {
                $buf[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $row)) . ')';
                if (count($buf) >= 200) { $out .= deflate_add($z, "INSERT INTO `$t` VALUES\n" . implode(",\n", $buf) . ";\n", ZLIB_NO_FLUSH); $buf = []; }
            }
            if ($buf) $out .= deflate_add($z, "INSERT INTO `$t` VALUES\n" . implode(",\n", $buf) . ";\n", ZLIB_NO_FLUSH);
        }
        return $out . deflate_add($z, "\nSET FOREIGN_KEY_CHECKS = 1;\n", ZLIB_FINISH);
    }

    /** 公開鍵（PEM）として使えるか（RSA 2048 ビット以上） */
    public static function validPublicKey(string $pem): bool
    {
        $k = @openssl_pkey_get_public($pem);
        if (!$k) return false;
        $d = openssl_pkey_get_details($k);
        return ($d['type'] ?? -1) === OPENSSL_KEYTYPE_RSA && ($d['bits'] ?? 0) >= 2048;
    }

    /** 鍵をかける（ファイルの中身を返す） */
    public static function seal(string $plain, string $publicPem): string
    {
        $key = random_bytes(32);
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false || !openssl_public_encrypt($key, $ek, $publicPem, OPENSSL_PKCS1_OAEP_PADDING)) throw new RuntimeException('鍵をかけられませんでした（閉める鍵を確かめてください）');
        $head = ['v' => 1, 'alg' => 'RSA-OAEP-SHA1+AES-256-GCM', 'ek' => base64_encode($ek), 'iv' => base64_encode($iv), 'tag' => base64_encode($tag),
            'created' => Time::nowJstDateTime(), 'size' => strlen($plain), 'gzip' => true];
        return "NTSBK1\n" . json_encode($head) . "\n" . $ct;
    }

    /** 今の状態（本部の画面用） */
    public static function status(): array
    {
        $g = Db::one('SELECT backupEmail, backupPubKey, backupKeyAt, backupLastAt, backupLastOk, backupLastInfo FROM global_setting LIMIT 1') ?? [];
        $last = $g['backupLastAt'] ?? null;
        $hoursAgo = $last ? (int)floor((strtotime(Time::nowJstDateTime()) - strtotime((string)$last)) / 3600) : null;
        return [
            'email' => (string)($g['backupEmail'] ?? ''), 'hasKey' => trim((string)($g['backupPubKey'] ?? '')) !== '', 'keyAt' => $g['backupKeyAt'] ?? null,
            'lastAt' => $last, 'lastOk' => (bool)(int)($g['backupLastOk'] ?? 0), 'lastInfo' => (string)($g['backupLastInfo'] ?? ''),
            // 2 日（48 時間）以上、送れたバックアップがないときは警告
            'stale' => !$last || !(int)($g['backupLastOk'] ?? 0) || $hoursAgo >= 48,
        ];
    }

    /** バックアップのファイル名（日本時間の日時） */
    public static function fileName(): string
    {
        return 'natsume-backup-' . str_replace([' ', ':', '-'], ['_', '', ''], substr(Time::nowJstDateTime(), 0, 16)) . '.ntsbk';
    }

    /** 鍵をかけたバックアップを作る（[ファイル名, 中身]）。鍵がなければ例外 */
    public static function make(): array
    {
        $g = Db::one('SELECT backupPubKey FROM global_setting LIMIT 1');
        $pem = trim((string)($g['backupPubKey'] ?? ''));
        if ($pem === '') throw new RuntimeException('鍵がまだありません（本部の設定の「バックアップ」で鍵を作ってください）');
        return [self::fileName(), self::seal(self::dumpGz(), $pem)];
    }

    /** バックアップを作って送る（毎日の自動・「今すぐ」）。結果を記録して返す */
    public static function run(): array
    {
        $g = Db::one('SELECT backupEmail FROM global_setting LIMIT 1');
        $to = trim((string)($g['backupEmail'] ?? ''));
        $now = Time::nowJstDateTime();
        try {
            if ($to === '') throw new RuntimeException('送り先のメールがまだありません');
            [$name, $bytes] = self::make();
            $size = round(strlen($bytes) / 1024 / 1024, 2) . ' MB';
            if (strlen($bytes) > self::MAX_MAIL_BYTES) throw new RuntimeException("大きすぎてメールに付けられません（{$size}）。本部の画面の「今すぐ保存」で保存してください");
            $body = "なつめ接骨院グループ WEB予約の毎日のバックアップです（{$now} 日本時間・{$size}）。\n\n"
                . "・このメールは消さずに残してください（データを消された・壊されたときに、この日の状態に戻せます）。\n"
                . "・付いているファイルには鍵がかかっています。開けるには、本部で保管している「開ける鍵」と「開ける道具」が必要です。\n"
                . "・戻し方は、本部の設定の「バックアップ」の手順書をご覧ください。";
            if (!Mail::sendFile($to, "【バックアップ】WEB予約 {$now}", $body, $name, $bytes)) throw new RuntimeException('メールを送れませんでした');
            Db::exec('UPDATE global_setting SET backupLastAt = ?, backupLastOk = 1, backupLastInfo = ?', [$now, "送りました（{$size}）"]);
            return ['ok' => true, 'size' => $size];
        } catch (Throwable $e) {
            Db::exec('UPDATE global_setting SET backupLastAt = ?, backupLastOk = 0, backupLastInfo = ?', [$now, mb_substr($e->getMessage(), 0, 280)]);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** 毎日の自動（cron）：今日まだ送れていなければ送る */
    public static function runIfDue(): ?array
    {
        $g = Db::one('SELECT backupEmail, backupPubKey, backupLastAt, backupLastOk FROM global_setting LIMIT 1') ?? [];
        if (trim((string)($g['backupEmail'] ?? '')) === '' || trim((string)($g['backupPubKey'] ?? '')) === '') return null; // まだ設定していない
        if ((int)($g['backupLastOk'] ?? 0) && substr((string)($g['backupLastAt'] ?? ''), 0, 10) === Time::nowJst()['date']) return null; // 今日は済み
        return self::run();
    }
}
