<?php
// 毎日のバックアップだけを動かす（cleanup.php でも一緒に動くので、cleanup.php を登録していれば不要）。
// Xserver の Cron 設定：/usr/bin/php8.3 /home/<サーバーID>/<ドメイン>/public_html/app/cron/backup.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

require dirname(__DIR__) . '/bootstrap.php';
require dirname(__DIR__) . '/handlers/misc.php';

echo json_encode(Backup::runIfDue() ?? ['skipped' => true], JSON_UNESCAPED_UNICODE), "\n";
