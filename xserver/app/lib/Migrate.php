<?php
// 後から追加した列・表を、既存のデータベースに自動で足す（/install をやり直さなくても更新ファイルを置くだけで反映される）
declare(strict_types=1);

final class Migrate
{
    /** この数字を上げたら run() に処理を足す */
    /** 個人情報の出力・表示の記録（だれが・いつ・何を・何件）。kind：export（出力）・view（一覧・検索）・phone（電話番号の表示）・alert（大量の出力・表示で止めた） */
    public const ACCESS_LOG_DDL = "CREATE TABLE IF NOT EXISTS `access_log` (
  `id` VARCHAR(32) NOT NULL,
  `at` DATETIME NOT NULL,
  `byCode` VARCHAR(40) NOT NULL,
  `role` VARCHAR(10) NOT NULL,
  `storeId` VARCHAR(32) NULL,
  `kind` VARCHAR(10) NOT NULL,
  `target` VARCHAR(60) NOT NULL,
  `detail` VARCHAR(200) NOT NULL DEFAULT '',
  `rowsCount` INT NOT NULL DEFAULT 0,
  `ip` VARCHAR(45) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_access_at` (`at`),
  KEY `idx_access_kind` (`kind`, `at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    /** 出力の確認（パスワードを入れ直した人にだけ、1 回かぎり・5 分の出力の許可と、ファイルのパスワード） */
    public const EXPORT_TICKET_DDL = "CREATE TABLE IF NOT EXISTS `export_ticket` (
  `token` CHAR(32) NOT NULL,
  `accountId` VARCHAR(32) NOT NULL,
  `path` VARCHAR(120) NOT NULL,
  `filePw` VARCHAR(40) NOT NULL,
  `fullPhone` TINYINT(1) NOT NULL DEFAULT 0,
  `used` TINYINT(1) NOT NULL DEFAULT 0,
  `createdAt` DATETIME NOT NULL,
  PRIMARY KEY (`token`),
  KEY `idx_ticket_created` (`createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    private const VERSION = 85;
    /** バックアップの設定と、最後の結果（global_setting） */
    public const BACKUP_COLS = [
        'backupEmail' => "VARCHAR(200) NOT NULL DEFAULT ''",
        'backupPubKey' => 'TEXT NULL',
        'backupKeyAt' => 'DATETIME NULL',
        'backupLastAt' => 'DATETIME NULL',
        'backupLastOk' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'backupLastInfo' => "VARCHAR(300) NOT NULL DEFAULT ''",
    ];
    public const API_KEY_DDL = "CREATE TABLE IF NOT EXISTS `api_key` (
  `id` VARCHAR(32) NOT NULL,
  `name` VARCHAR(40) NOT NULL,
  `keyHash` CHAR(64) NOT NULL,
  `prefix` VARCHAR(12) NOT NULL DEFAULT '',
  `allowedIps` VARCHAR(500) NOT NULL DEFAULT '',
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `lastUsedAt` DATETIME NULL,
  `lastIp` VARCHAR(45) NOT NULL DEFAULT '',
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `createdBy` VARCHAR(60) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `api_key_hash` (`keyHash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    private static bool $done = false;

    public static function run(PDO $pdo): void
    {
        if (self::$done) return;
        self::$done = true;
        try {
            $pdo->exec('CREATE TABLE IF NOT EXISTS `app_meta` (`k` VARCHAR(50) NOT NULL, `v` INT NOT NULL, PRIMARY KEY (`k`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            $row = $pdo->query("SELECT v FROM app_meta WHERE k = 'schema'")->fetch();
            $ver = $row ? (int)$row['v'] : 0;
            if ($ver >= self::VERSION) return;
            // 初期設定前（表がまだ無い）なら何もしない。/install が schema.sql で最新の形を作る
            if (!self::hasTable($pdo, 'staff_member')) return;

            if ($ver < 1) {
                // スタッフの所属期間（新入社員・異動）と、他店からの応援
                if (!self::hasColumn($pdo, 'staff_member', 'startDate')) $pdo->exec('ALTER TABLE `staff_member` ADD COLUMN `startDate` CHAR(10) NULL');
                if (!self::hasColumn($pdo, 'staff_member', 'endDate')) $pdo->exec('ALTER TABLE `staff_member` ADD COLUMN `endDate` CHAR(10) NULL');
                if (!self::hasColumn($pdo, 'staff_member', 'joinType')) $pdo->exec('ALTER TABLE `staff_member` ADD COLUMN `joinType` VARCHAR(10) NULL');
                $pdo->exec(self::HELP_IN_DDL);
            }
            if ($ver < 2) {
                // 新規の同時対応数（店舗ごと）と、予約表のブロック
                if (!self::hasColumn($pdo, 'store', 'maxNewConcurrent')) $pdo->exec('ALTER TABLE `store` ADD COLUMN `maxNewConcurrent` INT NOT NULL DEFAULT 0');
                $pdo->exec(self::SLOT_BLOCK_DDL);
            }
            if ($ver < 3) {
                // ブロックをベッド単位に
                if (!self::hasColumn($pdo, 'slot_block', 'beds')) $pdo->exec("ALTER TABLE `slot_block` ADD COLUMN `beds` VARCHAR(100) NOT NULL DEFAULT ''");
            }
            if ($ver < 4) {
                // 初回カルテ集計・選択肢・エリア
                $pdo->exec(self::KARTE_DDL);
                $pdo->exec(self::KARTE_OPTION_DDL);
                $pdo->exec(self::AREA_DDL);
            }
            if ($ver < 5) {
                // 本部アカウントを一人ずつ（使用者名・停止・発行権限・最終ログイン）と操作の記録
                if (!self::hasColumn($pdo, 'admin_account', 'name')) $pdo->exec("ALTER TABLE `admin_account` ADD COLUMN `name` VARCHAR(30) NOT NULL DEFAULT ''");
                if (!self::hasColumn($pdo, 'admin_account', 'active')) $pdo->exec('ALTER TABLE `admin_account` ADD COLUMN `active` TINYINT(1) NOT NULL DEFAULT 1');
                if (!self::hasColumn($pdo, 'admin_account', 'canManage')) $pdo->exec('ALTER TABLE `admin_account` ADD COLUMN `canManage` TINYINT(1) NOT NULL DEFAULT 0');
                if (!self::hasColumn($pdo, 'admin_account', 'lastLoginAt')) $pdo->exec('ALTER TABLE `admin_account` ADD COLUMN `lastLoginAt` DATETIME NULL');
                $pdo->exec("UPDATE `admin_account` SET `canManage` = 1, `active` = 1, `name` = IF(`name` = '', '管理者', `name`) WHERE `code` = 'HQ'");
                $pdo->exec(self::AUDIT_DDL);
            }
            if ($ver < 6) {
                // 予約表のメニュー（矯正・2回目 など。JSON の配列）
                if (!self::hasColumn($pdo, 'cell', 'menus')) $pdo->exec("ALTER TABLE `cell` ADD COLUMN `menus` VARCHAR(300) NOT NULL DEFAULT ''");
            }
            if ($ver < 7) {
                // 新規の同時対応数：空欄（NULL）＝制限なし、0＝WEB では受けない。これまでの 0（制限なし）は空欄に置き換える
                $pdo->exec('ALTER TABLE `store` MODIFY COLUMN `maxNewConcurrent` INT NULL DEFAULT NULL');
                $pdo->exec('UPDATE `store` SET `maxNewConcurrent` = NULL WHERE `maxNewConcurrent` = 0');
            }
            if ($ver < 8) {
                // 患者様の「ご予約の確認ページ」用の合言葉（推測できない長い文字列）
                if (!self::hasColumn($pdo, 'reservation', 'viewToken')) $pdo->exec('ALTER TABLE `reservation` ADD COLUMN `viewToken` VARCHAR(40) NULL, ADD UNIQUE KEY `res_view_token` (`viewToken`)');
            }
            if ($ver < 9) {
                // 予約変更の記録（変更先の時刻）と、消した・書き換えた入力の記録（元に戻す用）
                if (!self::hasColumn($pdo, 'cancel_log', 'nextTime')) $pdo->exec('ALTER TABLE `cancel_log` ADD COLUMN `nextTime` INT NULL');
                $pdo->exec(self::CELL_LOG_DDL);
            }
            if ($ver < 10) {
                // 予約ごとの担当者（施術者の名前）
                if (!self::hasColumn($pdo, 'cell', 'staff')) $pdo->exec("ALTER TABLE `cell` ADD COLUMN `staff` VARCHAR(30) NOT NULL DEFAULT ''");
            }
            if ($ver < 11) {
                // 施術者ごとの「初回を担当する」「再来を担当する」と予約表の色。メニューに「12回目」を足す
                if (!self::hasColumn($pdo, 'staff_member', 'canFirst')) $pdo->exec('ALTER TABLE `staff_member` ADD COLUMN `canFirst` TINYINT(1) NOT NULL DEFAULT 0');
                if (!self::hasColumn($pdo, 'staff_member', 'canRevisit')) $pdo->exec('ALTER TABLE `staff_member` ADD COLUMN `canRevisit` TINYINT(1) NOT NULL DEFAULT 0');
                if (!self::hasColumn($pdo, 'staff_member', 'color')) $pdo->exec("ALTER TABLE `staff_member` ADD COLUMN `color` VARCHAR(10) NOT NULL DEFAULT ''");
                if (self::hasTable($pdo, 'karte_option')) {
                    $has = $pdo->query("SELECT COUNT(*) AS n FROM karte_option WHERE category = 'menu'")->fetch();
                    $dup = $pdo->query("SELECT COUNT(*) AS n FROM karte_option WHERE category = 'menu' AND label = '12回目'")->fetch();
                    if ((int)$has['n'] > 0 && (int)$dup['n'] === 0) {
                        $six = $pdo->query("SELECT sortOrder FROM karte_option WHERE category = 'menu' AND label = '6回目'")->fetch();
                        $at = $six ? (int)$six['sortOrder'] + 1 : (int)$pdo->query("SELECT COALESCE(MAX(sortOrder), 0) + 1 AS n FROM karte_option WHERE category = 'menu'")->fetch()['n'];
                        $pdo->exec("UPDATE karte_option SET sortOrder = sortOrder + 1 WHERE category = 'menu' AND sortOrder >= $at");
                        $pdo->exec("INSERT INTO karte_option (category, label, sortOrder) VALUES ('menu', '12回目', $at)");
                    }
                }
            }
            if ($ver < 12) {
                // 診察券番号 → 氏名（レセコンの患者一覧を店舗ごとに取り込む）。取り込んだ日時は store に
                $pdo->exec(self::PATIENT_CARD_DDL);
                if (!self::hasColumn($pdo, 'store', 'patientsImportedAt')) $pdo->exec('ALTER TABLE `store` ADD COLUMN `patientsImportedAt` DATETIME NULL');
                // 店舗えらびページ：住所・地図の位置・載せるか、ページ全体の公開、紹介カード経由の予約
                if (!self::hasColumn($pdo, 'store', 'address')) $pdo->exec("ALTER TABLE `store` ADD COLUMN `address` VARCHAR(200) NOT NULL DEFAULT ''");
                if (!self::hasColumn($pdo, 'store', 'lat')) $pdo->exec('ALTER TABLE `store` ADD COLUMN `lat` DECIMAL(9,6) NULL');
                if (!self::hasColumn($pdo, 'store', 'lng')) $pdo->exec('ALTER TABLE `store` ADD COLUMN `lng` DECIMAL(9,6) NULL');
                if (!self::hasColumn($pdo, 'store', 'listed')) $pdo->exec('ALTER TABLE `store` ADD COLUMN `listed` TINYINT(1) NOT NULL DEFAULT 1');
                if (!self::hasColumn($pdo, 'global_setting', 'storesPageOpen')) $pdo->exec('ALTER TABLE `global_setting` ADD COLUMN `storesPageOpen` TINYINT(1) NOT NULL DEFAULT 0');
                if (!self::hasColumn($pdo, 'reservation', 'viaCard')) $pdo->exec('ALTER TABLE `reservation` ADD COLUMN `viaCard` TINYINT(1) NOT NULL DEFAULT 0');
            }
            if ($ver < 13) {
                // メニューに「自費・ワクスキ・プロテイン・ODAIJINI」を足す（後ろに。すでにあるものは足さない）
                if (self::hasTable($pdo, 'karte_option')) {
                    $has = $pdo->query("SELECT COUNT(*) AS n FROM karte_option WHERE category = 'menu'")->fetch();
                    if ((int)$has['n'] > 0) {
                        foreach (['自費', 'ワクスキ', 'プロテイン', 'ODAIJINI'] as $label) {
                            $dup = $pdo->prepare("SELECT COUNT(*) AS n FROM karte_option WHERE category = 'menu' AND label = ?");
                            $dup->execute([$label]);
                            if ((int)$dup->fetch()['n'] > 0) continue;
                            $at = (int)$pdo->query("SELECT COALESCE(MAX(sortOrder), 0) + 1 AS n FROM karte_option WHERE category = 'menu'")->fetch()['n'];
                            $ins = $pdo->prepare("INSERT INTO karte_option (category, label, sortOrder) VALUES ('menu', ?, ?)");
                            $ins->execute([$label, $at]);
                        }
                    }
                }
            }
            if ($ver < 14) {
                // メニューを「メニュー」と「物販」に分ける：パイオ・テープ・プロテイン・ODAIJINI は物販へ（＋サポーター）。追加メニューは消す
                if (self::hasTable($pdo, 'karte_option')) {
                    $pdo->exec("DELETE FROM karte_option WHERE category = 'menu' AND label IN ('追加メニュー', 'パイオ', 'テープ', 'プロテイン', 'ODAIJINI')");
                    $has = $pdo->query("SELECT COUNT(*) AS n FROM karte_option WHERE category = 'goods'")->fetch();
                    if ((int)$has['n'] === 0) {
                        $ins = $pdo->prepare("INSERT INTO karte_option (category, label, sortOrder) VALUES ('goods', ?, ?)");
                        foreach (['パイオ', 'テープ', 'プロテイン', 'ODAIJINI', 'サポーター'] as $i => $label) $ins->execute([$label, $i]);
                    }
                }
            }
            if ($ver < 15) {
                // 初回カルテの氏名を「この氏名で正しい」と確認したか（名字だけ・ひらがなだけ・カタカナだけの確認の表示を消す）
                if (self::hasTable($pdo, 'karte') && !self::hasColumn($pdo, 'karte', 'nameOk')) $pdo->exec('ALTER TABLE `karte` ADD COLUMN `nameOk` TINYINT(1) NOT NULL DEFAULT 0 AFTER `name`');
            }
            if ($ver < 16) {
                // 紹介元（業者）ごとの専用 QR。予約に紹介元を残し、きっかけの選択肢に「業者紹介」を足す
                $pdo->exec(self::REFERRAL_DDL);
                if (self::hasTable($pdo, 'reservation') && !self::hasColumn($pdo, 'reservation', 'refCode')) $pdo->exec('ALTER TABLE `reservation` ADD COLUMN `refCode` VARCHAR(16) NULL');
                if (self::hasTable($pdo, 'karte_option')) {
                    $has = $pdo->query("SELECT COUNT(*) AS n FROM karte_option WHERE category = 'trigger'")->fetch();
                    $dup = $pdo->query("SELECT COUNT(*) AS n FROM karte_option WHERE category = 'trigger' AND label = '業者紹介'")->fetch();
                    if ((int)$has['n'] > 0 && (int)$dup['n'] === 0) {
                        $at = (int)$pdo->query("SELECT COALESCE(MAX(sortOrder), 0) + 1 AS n FROM karte_option WHERE category = 'trigger'")->fetch()['n'];
                        $pdo->exec("INSERT INTO karte_option (category, label, sortOrder) VALUES ('trigger', '業者紹介', $at)");
                    }
                }
            }
            if ($ver < 17) {
                // 物販に「湿布・回答書」を足す（後ろに。すでにあるものは足さない）
                if (self::hasTable($pdo, 'karte_option')) {
                    $has = $pdo->query("SELECT COUNT(*) AS n FROM karte_option WHERE category = 'goods'")->fetch();
                    if ((int)$has['n'] > 0) {
                        foreach (['湿布', '回答書'] as $label) {
                            $dup = $pdo->prepare("SELECT COUNT(*) AS n FROM karte_option WHERE category = 'goods' AND label = ?");
                            $dup->execute([$label]);
                            if ((int)$dup->fetch()['n'] > 0) continue;
                            $at = (int)$pdo->query("SELECT COALESCE(MAX(sortOrder), 0) + 1 AS n FROM karte_option WHERE category = 'goods'")->fetch()['n'];
                            $ins = $pdo->prepare("INSERT INTO karte_option (category, label, sortOrder) VALUES ('goods', ?, ?)");
                            $ins->execute([$label, $at]);
                        }
                    }
                }
            }
            if ($ver < 18) {
                // 再来（1ヶ月以上ご来院の無い方）を同じ時間に WEB で受ける上限（NULL＝制限なし）
                if (self::hasTable($pdo, 'store') && !self::hasColumn($pdo, 'store', 'maxRevisitConcurrent')) $pdo->exec('ALTER TABLE `store` ADD COLUMN `maxRevisitConcurrent` INT NULL DEFAULT NULL AFTER `maxNewConcurrent`');
            }
            if ($ver < 19) {
                // 本部の店舗一覧：エリアの中の並び順と、本部専用（本部の人だけが見る）店舗。特別な営業日（プレオープン・イベント）
                if (self::hasTable($pdo, 'store')) {
                    if (!self::hasColumn($pdo, 'store', 'sortOrder')) {
                        $pdo->exec('ALTER TABLE `store` ADD COLUMN `sortOrder` INT NOT NULL DEFAULT 0');
                        $i = 0;
                        foreach ($pdo->query('SELECT id FROM store ORDER BY code ASC')->fetchAll() as $r) {
                            $u = $pdo->prepare('UPDATE store SET sortOrder = ? WHERE id = ?');
                            $u->execute([++$i, $r['id']]);
                        }
                    }
                    if (!self::hasColumn($pdo, 'store', 'hqOnly')) $pdo->exec('ALTER TABLE `store` ADD COLUMN `hqOnly` TINYINT(1) NOT NULL DEFAULT 0');
                    $pdo->exec(self::SPECIAL_DAY_DDL);
                }
            }
            if ($ver < 20 && self::hasTable($pdo, 'karte')) {
                // 新患継続率（初回カルテ）の氏名に入ってしまった電話番号を外す（予約表のセルに氏名と一緒に書かれていたもの）
                $up = $pdo->prepare('UPDATE karte SET name = ? WHERE id = ?');
                foreach ($pdo->query("SELECT id, name FROM karte WHERE name REGEXP '[0-9０-９]'")->fetchAll() as $r) {
                    $clean = Text::dropPhone((string)$r['name']);
                    if ($clean !== $r['name']) $up->execute([mb_substr($clean, 0, 40), $r['id']]);
                }
            }
            if ($ver < 21 && self::hasTable($pdo, 'cell') && !self::hasColumn($pdo, 'cell', 'phone')) {
                // 電話で取った予約の電話番号（WEB 予約と同じように氏名の下に出す）
                $pdo->exec('ALTER TABLE `cell` ADD COLUMN `phone` VARCHAR(20) NULL');
            }
            if ($ver < 22 && self::hasTable($pdo, 'store') && !self::hasColumn($pdo, 'store', 'jibaiOnly')) {
                // 自賠請求だけに使う店舗（予約表・集計・店舗えらびページ・WEB 予約には出さない）
                $pdo->exec('ALTER TABLE `store` ADD COLUMN `jibaiOnly` TINYINT(1) NOT NULL DEFAULT 0');
            }
            if ($ver < 23 && self::hasTable($pdo, 'karte') && !self::hasColumn($pdo, 'karte', 'stopped')) {
                // 新患継続率の「予後（中止・転院）」「アンケート」（店舗のスプレッドシートと同じチェック欄）
                $pdo->exec('ALTER TABLE `karte` ADD COLUMN `stopped` TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN `transferred` TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN `survey` TINYINT(1) NOT NULL DEFAULT 0');
            }
            if ($ver < 24) {
                // 媒体ごとの店舗えらび URL（紹介元と同じ表。kind=media のときは trig のきっかけを入れる）と、プライバシーポリシーなどの共通ページ
                if (self::hasTable($pdo, 'referral') && !self::hasColumn($pdo, 'referral', 'kind')) $pdo->exec("ALTER TABLE `referral` ADD COLUMN `kind` VARCHAR(10) NOT NULL DEFAULT 'partner', ADD COLUMN `trig` VARCHAR(30) NOT NULL DEFAULT ''");
                $pdo->exec(self::SITE_PAGE_DDL);
            }
            if ($ver < 25) {
                // 管轄MG（エリアの店舗）・経理アカウントと、窓口集計（月間窓口表・物販内訳・返戻）
                if (!self::hasColumn($pdo, 'admin_account', 'area')) $pdo->exec('ALTER TABLE `admin_account` ADD COLUMN `area` VARCHAR(40) NULL');
                foreach ([self::MADOGUCHI_DAY_DDL, self::MADOGUCHI_MONTH_DDL, self::MADOGUCHI_HENREI_DDL, self::GOODS_ITEM_DDL] as $ddl) $pdo->exec($ddl);
            }
            if ($ver < 26 && !self::hasColumn($pdo, 'store', 'stdTherapists')) {
                // 人員基準（施術者・受付の人数）。人員の過不足（採用のための一覧）に使う
                $pdo->exec('ALTER TABLE `store` ADD COLUMN `stdTherapists` INT NULL, ADD COLUMN `stdReception` INT NULL');
            }
            if ($ver < 27) {
                // 離反者リスト・2 週間フォロー（予約表を自動削除する前に来院の記録を残す表も）
                foreach ([self::VISIT_ARCHIVE_DDL, self::CHURN_DDL, self::FOLLOW_DDL] as $ddl) $pdo->exec($ddl);
            }
            if ($ver < 28 && self::hasTable($pdo, 'day_status') && !self::hasColumn($pdo, 'day_status', 'closedPart')) {
                // 臨時休業の午前だけ・午後だけ（closedPart = AM / PM）と、予約ページ・店舗えらびに出すお知らせの一言
                $pdo->exec('ALTER TABLE `day_status` ADD COLUMN `closedPart` VARCHAR(2) NULL, ADD COLUMN `closedNote` VARCHAR(100) NULL');
            }
            if ($ver < 29 && self::hasTable($pdo, 'day_status') && !self::hasColumn($pdo, 'day_status', 'closedBy')) {
                // 本部・管轄MG がまとめて入れた臨時休業（closedBy）と、店舗が「確認しました」を押したか（closedAck）
                $pdo->exec('ALTER TABLE `day_status` ADD COLUMN `closedBy` VARCHAR(60) NULL, ADD COLUMN `closedAck` TINYINT(1) NOT NULL DEFAULT 1');
            }
            if ($ver < 30 && self::hasTable($pdo, 'admin_account') && !self::hasColumn($pdo, 'admin_account', 'sessVer')) {
                // パスワードの変更・停止で、ログイン中の画面も使えなくする（ログインの Cookie に入れて毎回くらべる）
                $pdo->exec('ALTER TABLE `admin_account` ADD COLUMN `sessVer` INT NOT NULL DEFAULT 0');
            }
            if ($ver < 31 && self::hasTable($pdo, 'store') && !self::hasColumn($pdo, 'store', 'pageCity')) {
                // 店舗えらびページ：見出しの地域（空なら住所の市・町）と、並び順（空なら本部の店舗一覧の順）
                $pdo->exec('ALTER TABLE `store` ADD COLUMN `pageCity` VARCHAR(30) NULL, ADD COLUMN `pageOrder` INT NULL');
            }
            if ($ver < 32 && self::hasTable($pdo, 'staff_member') && !self::hasColumn($pdo, 'staff_member', 'isHead')) {
                // 院長（1 店舗に 1 人）・所属が終わる理由（退職／異動）・休職の期間（人員の過不足に出す）
                $pdo->exec('ALTER TABLE `staff_member` ADD COLUMN `isHead` TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN `endReason` VARCHAR(10) NULL, ADD COLUMN `leaveStart` CHAR(10) NULL, ADD COLUMN `leaveEnd` CHAR(10) NULL');
            }
            if ($ver < 33) {
                // 新規・再来だけを止める時間帯（通院中は取れる）と、1 人が WEB で持てる予約の件数・予約できる日数（店舗ごと）
                $pdo->exec(self::KIND_BLOCK_DDL);
                if (self::hasTable($pdo, 'store') && !self::hasColumn($pdo, 'store', 'maxActiveBookings')) $pdo->exec('ALTER TABLE `store` ADD COLUMN `maxActiveBookings` INT NULL DEFAULT 4, ADD COLUMN `bookDaysAhead` INT NULL DEFAULT 14');
            }
            if ($ver < 34) {
                // 日報：本部が決める項目・店舗の手入力・月ごとの目標
                foreach ([self::REPORT_ITEM_DDL, self::REPORT_VALUE_DDL, self::REPORT_TARGET_DDL] as $ddl) $pdo->exec($ddl);
            }
            if ($ver < 35) {
                // 新規だけ・再来だけを止める（kinds：N / R / NR）、提案から承認したブロック（auto＝当てはまらなくなったら自動で外す）と、その提案
                if (self::hasTable($pdo, 'kind_block') && !self::hasColumn($pdo, 'kind_block', 'kinds')) $pdo->exec("ALTER TABLE `kind_block` ADD COLUMN `kinds` VARCHAR(4) NOT NULL DEFAULT 'NR', ADD COLUMN `auto` TINYINT(1) NOT NULL DEFAULT 0");
                $pdo->exec(self::BLOCK_SUGGEST_DDL);
            }
            if ($ver < 36) {
                // 新自（交通事故）の事故日・事故内容と通知の済み、相談 LINE の URL（全店共通）、新自の通知の送り先
                if (self::hasTable($pdo, 'karte') && !self::hasColumn($pdo, 'karte', 'accidentDate')) $pdo->exec("ALTER TABLE `karte` ADD COLUMN `accidentDate` CHAR(10) NULL, ADD COLUMN `accidentNote` VARCHAR(200) NOT NULL DEFAULT '', ADD COLUMN `notifiedAt` DATETIME NULL");
                if (self::hasTable($pdo, 'global_setting') && !self::hasColumn($pdo, 'global_setting', 'consultLineUrl')) $pdo->exec("ALTER TABLE `global_setting` ADD COLUMN `consultLineUrl` VARCHAR(300) NOT NULL DEFAULT ''");
                $pdo->exec(self::JIBAI_NOTIFY_DDL);
            }
            if ($ver < 37) {
                // 新自の通知を LINE 公式アカウントで送る：合言葉（本部が入れる）と送り先（6 桁の番号で登録）
                if (self::hasTable($pdo, 'global_setting') && !self::hasColumn($pdo, 'global_setting', 'lineToken')) $pdo->exec("ALTER TABLE `global_setting` ADD COLUMN `lineToken` VARCHAR(400) NOT NULL DEFAULT '', ADD COLUMN `lineSecret` VARCHAR(100) NOT NULL DEFAULT ''");
                $pdo->exec(self::LINE_TARGET_DDL);
            }
            if ($ver < 38) {
                // 新自の通知に出す患者様（none／karte／surname＝名字＋カルテNo／full）
                if (self::hasTable($pdo, 'global_setting') && !self::hasColumn($pdo, 'global_setting', 'notifyName')) $pdo->exec("ALTER TABLE `global_setting` ADD COLUMN `notifyName` VARCHAR(10) NOT NULL DEFAULT 'surname'");
            }
            if ($ver < 39) {
                // WEB で同時に受ける人数の調整（シフトの担当できる人数からの足し引き。新規・再来・合わせて）
                if (self::hasTable($pdo, 'store') && !self::hasColumn($pdo, 'store', 'newAdjust')) $pdo->exec('ALTER TABLE `store` ADD COLUMN `newAdjust` INT NOT NULL DEFAULT 0, ADD COLUMN `revisitAdjust` INT NOT NULL DEFAULT 0, ADD COLUMN `totalAdjust` INT NOT NULL DEFAULT 0');
            }
            if ($ver < 40) {
                // 新患継続率の氏名は空白を取ってそろえる（店舗ごとに「姓 名」「姓名」とまちまちだったため）
                if (self::hasTable($pdo, 'karte')) $pdo->exec("UPDATE `karte` SET `name` = REPLACE(REPLACE(`name`, ' ', ''), '　', '') WHERE `name` LIKE '% %' OR `name` LIKE '%　%'");
            }
            if ($ver < 41) {
                // 名字の文字数（氏名は空白なしで持つので、名字だけの通知・「名字だけ？」の確認に使う）。
                // 今ある行は、元の予約表のセル（「姓 名」と空白があれば）と患者一覧から入れる
                if (self::hasTable($pdo, 'karte') && !self::hasColumn($pdo, 'karte', 'surnameLen')) {
                    $pdo->exec('ALTER TABLE `karte` ADD COLUMN `surnameLen` TINYINT NULL AFTER `nameOk`');
                    $split = function (string $s): ?array {
                        $s = preg_replace('/[（(][^）)]*[）)]/u', ' ', $s) ?? $s;
                        $s = preg_replace('/(初診|初自|新自|再来|再診)|様/u', ' ', $s) ?? $s;
                        $p = preg_split('/[\s\x{3000}]+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                        return count($p) >= 2 ? [implode('', $p), mb_strlen($p[0])] : null;
                    };
                    $upd = $pdo->prepare('UPDATE karte SET surnameLen = ? WHERE id = ?');
                    $rows = $pdo->query("SELECT k.id, k.name, c.text FROM karte k LEFT JOIN cell c ON c.storeId = k.storeId AND c.date = k.date AND c.time = k.srcTime AND c.bed = k.srcBed WHERE k.name <> ''")->fetchAll(PDO::FETCH_ASSOC);
                    $cards = [];
                    if (self::hasTable($pdo, 'patient_card')) foreach ($pdo->query("SELECT name FROM patient_card WHERE name LIKE '% %' OR name LIKE '%　%'")->fetchAll(PDO::FETCH_COLUMN) as $n) { $x = $split((string)$n); if ($x) $cards[$x[0]] = $x[1]; }
                    foreach ($rows as $r) {
                        $x = $r['text'] !== null ? $split((string)$r['text']) : null;
                        $len = ($x && (str_starts_with((string)$r['name'], $x[0]) || str_starts_with($x[0], (string)$r['name']))) ? $x[1] : ($cards[(string)$r['name']] ?? null);
                        if ($len !== null && $len < mb_strlen((string)$r['name'])) $upd->execute([min(20, $len), $r['id']]);
                    }
                }
            }
            if ($ver < 42) {
                // 予約表のメニューに「第三者」「自賠」を足す（新三＝新・第三者行為の区分と合わせて）。本部が選択肢を作ってあるときだけ後ろに足す
                if (self::hasTable($pdo, 'karte_option') && (int)$pdo->query("SELECT COUNT(*) AS n FROM karte_option WHERE category = 'menu'")->fetch()['n'] > 0) {
                    foreach (['第三者', '自賠'] as $label) {
                        $q = $pdo->prepare("SELECT COUNT(*) AS n FROM karte_option WHERE category = 'menu' AND label = ?");
                        $q->execute([$label]);
                        if ((int)$q->fetch()['n'] > 0) continue;
                        $at = (int)$pdo->query("SELECT COALESCE(MAX(sortOrder), 0) + 1 AS n FROM karte_option WHERE category = 'menu'")->fetch()['n'];
                        $pdo->prepare("INSERT INTO karte_option (category, label, sortOrder) VALUES ('menu', ?, ?)")->execute([$label, $at]);
                    }
                }
            }
            if ($ver < 43) {
                // 新自・新三の通知の患者様は「予約表のとおりの氏名＋カルテNo」に（依頼者の決定 2026-10-28）。本部の画面でほかの出し方に戻せる
                if (self::hasTable($pdo, 'global_setting') && self::hasColumn($pdo, 'global_setting', 'notifyName')) $pdo->exec("UPDATE `global_setting` SET `notifyName` = 'full' WHERE `notifyName` = 'surname'");
            }
            if ($ver < 44) {
                // 媒体を使う店舗（店舗ごとの予約ページへ直接の URL・QR）
                if (self::hasTable($pdo, 'referral') && !self::hasColumn($pdo, 'referral', 'stores')) $pdo->exec('ALTER TABLE `referral` ADD COLUMN `stores` TEXT NULL AFTER `trig`');
            }
            if ($ver < 45) {
                // ストーリー画像のテーマ（空＝おまかせ：店舗コードから決める）
                if (self::hasTable($pdo, 'store') && !self::hasColumn($pdo, 'store', 'storyTheme')) $pdo->exec("ALTER TABLE `store` ADD COLUMN `storyTheme` VARCHAR(20) NOT NULL DEFAULT ''");
            }
            if ($ver < 46) {
                // 経路（ギフトカード・媒体・紹介元の QR）ごとのキャンペーンと、保険のご負担の目安（全経路で共通の表）。予約にはその時の内容を残す
                $pdo->exec(self::CAMPAIGN_DDL);
                if (self::hasTable($pdo, 'global_setting') && !self::hasColumn($pdo, 'global_setting', 'insuranceTable')) $pdo->exec('ALTER TABLE `global_setting` ADD COLUMN `insuranceTable` TEXT NULL');
                if (self::hasTable($pdo, 'reservation') && !self::hasColumn($pdo, 'reservation', 'campaign')) $pdo->exec('ALTER TABLE `reservation` ADD COLUMN `campaign` TEXT NULL');
            }
            if ($ver < 47) {
                // キャンペーン専用の URL（/stores?c=コード・/s/店舗?c=コード）と、そこから来た初診の新患継続率のきっかけ（内訳＝キャンペーン名）
                if (self::hasTable($pdo, 'campaign') && !self::hasColumn($pdo, 'campaign', 'code')) $pdo->exec("ALTER TABLE `campaign` ADD COLUMN `code` VARCHAR(16) NULL, ADD COLUMN `trig` VARCHAR(30) NOT NULL DEFAULT '', ADD UNIQUE KEY `campaign_code` (`code`)");
            }
            if ($ver < 48) {
                // WEB 予約の URL・QR（集客経路）とキャンペーンを 1 つの一覧に：URL の名前（label）と、キャンペーンを付けるか（hasContent）
                if (self::hasTable($pdo, 'campaign') && !self::hasColumn($pdo, 'campaign', 'label')) {
                    $pdo->exec("ALTER TABLE `campaign` ADD COLUMN `label` VARCHAR(60) NOT NULL DEFAULT '', ADD COLUMN `hasContent` TINYINT(1) NOT NULL DEFAULT 1");
                    $pdo->exec("UPDATE `campaign` SET `label` = `name` WHERE `label` = ''");
                    self::moveRoutesToUrls($pdo);
                }
            }
            if ($ver < 49) {
                // きっかけ「ママニケアHP」は「ママこケアHP」が正式（選択肢・新患継続率・URL・紹介元の媒体をそろえる）
                foreach ([['karte_option', 'label'], ['karte', 'trig'], ['campaign', 'trig'], ['referral', 'trig']] as [$t, $c]) {
                    if (self::hasTable($pdo, $t) && self::hasColumn($pdo, $t, $c)) $pdo->prepare("UPDATE `$t` SET `$c` = ? WHERE `$c` = ?")->execute(['ママこケアHP', 'ママニケアHP']);
                }
            }
            if ($ver < 50) {
                // 集計API のキー（統合ダッシュボード用。キーはハッシュだけを残す）
                $pdo->exec(self::API_KEY_DDL);
            }
            if ($ver < 51) {
                // WEB の受付を止める：ベッドを選べるように（空＝全ベッド）
                if (self::hasTable($pdo, 'kind_block') && !self::hasColumn($pdo, 'kind_block', 'beds')) $pdo->exec("ALTER TABLE `kind_block` ADD COLUMN `beds` VARCHAR(100) NOT NULL DEFAULT ''");
            }
            if ($ver < 52) {
                // WEB 予約でご家族（お連れ様）を一緒に予約：同じグループの予約は groupId（1人目の予約の id）でまとめる
                if (self::hasTable($pdo, 'reservation') && !self::hasColumn($pdo, 'reservation', 'groupId')) $pdo->exec("ALTER TABLE `reservation` ADD COLUMN `groupId` VARCHAR(32) NULL, ADD KEY `res_group` (`groupId`)");
            }
            if ($ver < 53) {
                // 予約表で消したセルの WEB 予約・メニュー・担当・来院チェック（「元に戻す」で一緒に戻すため）
                if (self::hasTable($pdo, 'cell_log') && !self::hasColumn($pdo, 'cell_log', 'snap')) $pdo->exec('ALTER TABLE `cell_log` ADD COLUMN `snap` TEXT NULL');
            }
            if ($ver < 54) {
                // キャンペーンなしの URL でも「はじめから選ぶ区分」を使うようにしたため、今まで使われていなかった値（初期値の NEW）は空にする
                if (self::hasTable($pdo, 'campaign')) $pdo->exec("UPDATE `campaign` SET presetKind = '' WHERE hasContent = 0");
            }
            if ($ver < 55) {
                // 交通事故の相談 LINE のバナーが押された回数
                $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `line_click` (
  `date` CHAR(10) NOT NULL,
  `page` VARCHAR(10) NOT NULL,
  `storeCode` VARCHAR(20) NOT NULL DEFAULT '',
  `n` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`date`, `page`, `storeCode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
            }
            if ($ver < 56) {
                // 同じ日の中の予約変更（時間・ベッドの変更）は名簿に残さないことにしたため、今までの記録も外す
                if (self::hasTable($pdo, 'cancel_log')) $pdo->exec("DELETE FROM `cancel_log` WHERE kind = 'CHANGE' AND nextDate = date");
            }
            if ($ver < 57) {
                // 同じ日の中の予約変更：名簿には出さず、人数だけ数える
                if (self::hasTable($pdo, 'cancel_log') && !self::hasColumn($pdo, 'cancel_log', 'listed')) $pdo->exec('ALTER TABLE `cancel_log` ADD COLUMN `listed` TINYINT(1) NOT NULL DEFAULT 1');
            }
            if ($ver < 58) {
                // 人員基準を入れられるアカウント（チェックで付ける）。今までどおり本部は付けておく
                if (self::hasTable($pdo, 'admin_account') && !self::hasColumn($pdo, 'admin_account', 'canStaffing')) {
                    $pdo->exec('ALTER TABLE `admin_account` ADD COLUMN `canStaffing` TINYINT(1) NOT NULL DEFAULT 0');
                    $pdo->exec("UPDATE `admin_account` SET canStaffing = 1 WHERE role = 'hq'");
                }
            }
            if ($ver < 59) {
                // WEB 解放ベッド数：シフトの〇の人数からの足し引き
                if (self::hasTable($pdo, 'store') && !self::hasColumn($pdo, 'store', 'bedAdjust')) $pdo->exec('ALTER TABLE `store` ADD COLUMN `bedAdjust` INT NOT NULL DEFAULT 0');
            }
            if ($ver < 60) {
                // 新自・新三の 2ヶ月経過のリスト：継続・中止・終了
                if (self::hasTable($pdo, 'karte') && !self::hasColumn($pdo, 'karte', 'accidentStatus')) {
                    $pdo->exec("ALTER TABLE `karte` ADD COLUMN `accidentStatus` VARCHAR(10) NOT NULL DEFAULT ''");
                    $pdo->exec('ALTER TABLE `karte` ADD COLUMN `accidentStatusAt` DATETIME NULL');
                }
            }
            if ($ver < 61) {
                // 交通事故患者様の終了報告
                $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `accident_end` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `karteId` VARCHAR(32) NULL,
  `patientName` VARCHAR(40) NOT NULL,
  `sex` VARCHAR(4) NOT NULL DEFAULT '',
  `age` VARCHAR(20) NOT NULL DEFAULT '',
  `job` VARCHAR(60) NOT NULL DEFAULT '',
  `accidentDate` CHAR(10) NULL,
  `place` VARCHAR(200) NOT NULL DEFAULT '',
  `mechanism` TEXT NULL,
  `fault` VARCHAR(60) NOT NULL DEFAULT '',
  `parts` VARCHAR(200) NOT NULL DEFAULT '',
  `period` VARCHAR(30) NOT NULL DEFAULT '',
  `months` TEXT NULL,
  `photo` VARCHAR(30) NOT NULL DEFAULT '',
  `survey` VARCHAR(100) NOT NULL DEFAULT '',
  `note` TEXT NULL,
  `byCode` VARCHAR(40) NOT NULL DEFAULT '',
  `submittedAt` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `accident_end_store` (`storeId`, `submittedAt`),
  KEY `accident_end_at` (`submittedAt`),
  CONSTRAINT `fk_accident_end_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
            }
            if ($ver < 62) {
                // 自賠の未請求者リスト：理由・除く
                if (self::hasTable($pdo, 'karte') && !self::hasColumn($pdo, 'karte', 'unclaimedReason')) {
                    $pdo->exec("ALTER TABLE `karte` ADD COLUMN `unclaimedReason` VARCHAR(200) NOT NULL DEFAULT ''");
                    $pdo->exec('ALTER TABLE `karte` ADD COLUMN `unclaimedExcluded` TINYINT(1) NOT NULL DEFAULT 0');
                }
            }
            if ($ver < 63) {
                // URL の内訳つきのきっかけ（紹介他事業・キャンペーン・イベント）
                if (self::hasTable($pdo, 'campaign') && !self::hasColumn($pdo, 'campaign', 'trigDetail')) $pdo->exec("ALTER TABLE `campaign` ADD COLUMN `trigDetail` VARCHAR(60) NOT NULL DEFAULT ''");
            }
            if ($ver < 64) {
                // WEB 予約の取消の記録（いつ・どのアカウントで・何をして）
                if (self::hasTable($pdo, 'reservation') && !self::hasColumn($pdo, 'reservation', 'cancelledAt')) {
                    $pdo->exec('ALTER TABLE `reservation` ADD COLUMN `cancelledAt` DATETIME NULL, ADD COLUMN `cancelledBy` VARCHAR(60) NULL, ADD COLUMN `cancelNote` VARCHAR(100) NULL');
                }
                self::repairDetachedWeb($pdo);
            }
            if ($ver < 65) {
                // 予約表の変更の履歴：操作の種類（入力・書き換え・消した・キャンセル・移動・名簿から戻した）とメモ
                if (self::hasTable($pdo, 'cell_log') && !self::hasColumn($pdo, 'cell_log', 'kind')) {
                    $pdo->exec("ALTER TABLE `cell_log` ADD COLUMN `kind` VARCHAR(10) NOT NULL DEFAULT 'EDIT', ADD COLUMN `note` VARCHAR(100) NOT NULL DEFAULT ''");
                    $pdo->exec("UPDATE `cell_log` SET `kind` = 'DELETE' WHERE `after` = ''");
                    if (self::hasTable($pdo, 'cancel_log')) self::backfillCancelHistory($pdo);
                }
                if (self::hasTable($pdo, 'cell_log') && !self::hasIndex($pdo, 'cell_log', 'cell_log_store_created')) $pdo->exec('ALTER TABLE `cell_log` ADD KEY `cell_log_store_created` (`storeId`, `createdAt`)');
            }
            if ($ver < 66) {
                // 不具合で取消になった WEB 予約のつなぎ直しを、11 月より前に受けた予約（先の日の予約）にも広げる
                self::repairDetachedWeb($pdo);
            }
            if ($ver < 67) {
                // 離反者リスト：「離反ではない（まだ通院中など）」にした行（数えずに下へ別に出す）
                if (self::hasTable($pdo, 'churn') && !self::hasColumn($pdo, 'churn', 'dismissed')) $pdo->exec('ALTER TABLE `churn` ADD COLUMN `dismissed` TINYINT(1) NOT NULL DEFAULT 0');
            }
            if ($ver < 68) {
                // 予約表のセルのカルテNo（診察券番号から氏名に置き換えたときの番号。離反などを番号で数える）
                if (self::hasTable($pdo, 'cell') && !self::hasColumn($pdo, 'cell', 'cardNo')) $pdo->exec('ALTER TABLE `cell` ADD COLUMN `cardNo` VARCHAR(20) NULL');
            }
            if ($ver < 69) {
                // 新自・新三の週の通院予定（1〜5 回。店舗・本部・管轄MG が入れる）
                if (self::hasTable($pdo, 'karte') && !self::hasColumn($pdo, 'karte', 'weeklyPlan')) $pdo->exec('ALTER TABLE `karte` ADD COLUMN `weeklyPlan` TINYINT NULL');
            }
            if ($ver < 70) {
                // WEB 予約が実際に来院したか（URL・QR ごとの来院の数。予約表のセルが保持期間で消えても残す）
                if (self::hasTable($pdo, 'reservation') && !self::hasColumn($pdo, 'reservation', 'visited')) {
                    $pdo->exec('ALTER TABLE `reservation` ADD COLUMN `visited` TINYINT(1) NOT NULL DEFAULT 0');
                    $pdo->exec('UPDATE reservation r SET visited = 1 WHERE EXISTS (SELECT 1 FROM cell c WHERE c.reservationId = r.id AND c.visited = 1)');
                    self::backfillResVisited($pdo);
                }
            }
            if ($ver < 71) {
                // 離反者リスト：次の予約がある方は外す（その予約日。来院しないまま過ぎたら戻す）
                if (self::hasTable($pdo, 'churn') && !self::hasColumn($pdo, 'churn', 'bookedDate')) $pdo->exec('ALTER TABLE `churn` ADD COLUMN `bookedDate` CHAR(10) NULL');
            }
            if ($ver < 72) {
                // どのきっかけにも内訳を付けられるように（選択肢の種類「d:きっかけ」が入る長さに）。ワンコインはチラシの内訳に
                if (self::hasTable($pdo, 'karte_option')) {
                    $pdo->exec('ALTER TABLE `karte_option` MODIFY `category` VARCHAR(40) NOT NULL');
                    $hasFlyer = (int)$pdo->query("SELECT COUNT(*) FROM karte_option WHERE category = 'trigger' AND label = 'チラシ'")->fetchColumn() > 0;
                    if ($hasFlyer && (int)$pdo->query("SELECT COUNT(*) FROM karte_option WHERE category = 'd:チラシ'")->fetchColumn() === 0) {
                        $pdo->exec("INSERT INTO karte_option (category, label, sortOrder) VALUES ('d:チラシ', 'ワンコイン', 0)");
                        $pdo->exec("DELETE FROM karte_option WHERE category = 'campaign' AND label = 'ワンコイン'");
                        // ワンコインの URL・QR は「チラシ／ワンコイン」に（今までの新患継続率の記録はそのまま）
                        if (self::hasTable($pdo, 'campaign') && self::hasColumn($pdo, 'campaign', 'trigDetail')) $pdo->exec("UPDATE campaign SET trig = 'チラシ' WHERE trig = 'キャンペーン' AND trigDetail = 'ワンコイン'");
                    }
                }
            }
            if ($ver < 73) {
                // きっかけ「キャンペーン」をやめて「イベント」の内訳（選ぶ）にまとめる。イベントの内訳は選ばなくてもよい（必須は紹介他事業だけ。ほかは本部が選ぶ）
                if (self::hasTable($pdo, 'karte_option')) self::mergeCampaignIntoEvent($pdo);
            }
            if ($ver < 74) {
                // 今までの新患継続率の「キャンペーン／○○」も「イベント／○○」に（内訳はそのまま）
                if (self::hasTable($pdo, 'karte')) $pdo->exec("UPDATE karte SET trig = 'イベント' WHERE trig = 'キャンペーン'");
            }
            if ($ver < 75) {
                // ワンコインはチラシでまとめる（今までの「イベント／ワンコイン」も「チラシ／ワンコイン」に。イベントの内訳の選択肢からは外す）
                if (self::hasTable($pdo, 'karte')) $pdo->exec("UPDATE karte SET trig = 'チラシ' WHERE trig IN ('イベント', 'キャンペーン') AND trigDetail = 'ワンコイン'");
                if (self::hasTable($pdo, 'campaign') && self::hasColumn($pdo, 'campaign', 'trigDetail')) $pdo->exec("UPDATE campaign SET trig = 'チラシ' WHERE trig IN ('イベント', 'キャンペーン') AND trigDetail = 'ワンコイン'");
                if (self::hasTable($pdo, 'karte_option') && (int)$pdo->query("SELECT COUNT(*) FROM karte_option WHERE category = 'trigger'")->fetchColumn() > 0) {
                    $pdo->exec("DELETE FROM karte_option WHERE category = 'd:イベント' AND label = 'ワンコイン'");
                    if ((int)$pdo->query("SELECT COUNT(*) FROM karte_option WHERE category = 'd:チラシ' AND label = 'ワンコイン'")->fetchColumn() === 0) {
                        $pdo->exec("INSERT INTO karte_option (category, label, sortOrder) SELECT 'd:チラシ', 'ワンコイン', COALESCE(MAX(sortOrder), -1) + 1 FROM karte_option WHERE category = 'd:チラシ'");
                    }
                }
            }
            if ($ver < 76) {
                // マーケ：店舗ごと・月ごとの広告費の配分
                $pdo->exec(self::MARKE_BUDGET_DDL);
            }
            if ($ver < 77) {
                // WEB 予約の一時停止（全店・店舗を選んで。再開の日時で自動で再開）
                foreach ([
                    'webStopOn' => 'TINYINT(1) NOT NULL DEFAULT 0',
                    'webStopScope' => "VARCHAR(10) NOT NULL DEFAULT 'all'",
                    'webStopStores' => 'TEXT NULL',
                    'webStopReason' => "VARCHAR(60) NOT NULL DEFAULT ''",
                    'webStopMessage' => "VARCHAR(400) NOT NULL DEFAULT ''",
                    'webStopUntil' => 'DATETIME NULL',
                ] as $col => $def) {
                    if (!self::hasColumn($pdo, 'global_setting', $col)) $pdo->exec("ALTER TABLE `global_setting` ADD COLUMN `$col` $def");
                }
            }
            if ($ver < 78) {
                // 個人情報の出力・表示の記録、出力の確認（パスワードの再入力）、パスワードの変更のお願い
                $pdo->exec(self::ACCESS_LOG_DDL);
                $pdo->exec(self::EXPORT_TICKET_DDL);
                if (!self::hasColumn($pdo, 'admin_account', 'mustChange')) $pdo->exec('ALTER TABLE `admin_account` ADD COLUMN `mustChange` TINYINT(1) NOT NULL DEFAULT 0');
            }
            if ($ver < 79) {
                // 予約番号（W-1234。予約表では姓と予約番号で見分ける）。今ある予約（これからの分）にも付ける
                if (!self::hasColumn($pdo, 'reservation', 'resNo')) {
                    $pdo->exec('ALTER TABLE `reservation` ADD COLUMN `resNo` VARCHAR(8) NULL AFTER `id`, ADD KEY `res_no` (`storeId`, `resNo`)');
                }
                $rows = $pdo->query("SELECT id, storeId FROM reservation WHERE resNo IS NULL AND date >= DATE_FORMAT(DATE_SUB(NOW(), INTERVAL 7 DAY), '%Y-%m-%d') ORDER BY date ASC")->fetchAll(PDO::FETCH_ASSOC);
                $up = $pdo->prepare('UPDATE reservation SET resNo = ? WHERE id = ?');
                foreach ($rows as $r) $up->execute([PublicApi::newResNo((string)$r['storeId']), $r['id']]);
            }
            if ($ver < 80) {
                // 毎日のバックアップ（鍵をかけて、サーバーの外のメールへ送る）
                foreach (self::BACKUP_COLS as $col => $def) {
                    if (!self::hasColumn($pdo, 'global_setting', $col)) $pdo->exec("ALTER TABLE `global_setting` ADD COLUMN `$col` $def");
                }
            }
            if ($ver < 81) {
                // 新自・新三の通知（LINE・メール）に出す患者様は「カルテNo だけ」（依頼者の決定 2026-12-11。フルネームは出さない）
                if (self::hasColumn($pdo, 'global_setting', 'notifyName')) $pdo->exec("UPDATE `global_setting` SET `notifyName` = 'karte'");
            }
            if ($ver < 84) {
                // 今までに全角で入れたカルテNo（v82。11-12 の更新では手順の並びの誤りで動かなかったため、v84 でもう一度。何度動いても同じ）・診察券番号を半角に（「１２３４」→「1234」）
                foreach ([['karte', 'karteNo'], ['churn', 'cardNo'], ['reservation', 'cardNo'], ['jibai_claim', 'patientNo'], ['cell', 'cardNo'], ['follow', 'cardNo'], ['visit_archive', 'cardNo']] as [$t, $c]) {
                    if (!self::hasTable($pdo, $t) || !self::hasColumn($pdo, $t, $c)) continue;
                    $rows = $pdo->query("SELECT DISTINCT `$c` AS v FROM `$t` WHERE `$c` IS NOT NULL AND `$c` <> '' AND `$c` REGEXP '[^ -~]'")->fetchAll(PDO::FETCH_COLUMN);
                    $up = $pdo->prepare("UPDATE `$t` SET `$c` = ? WHERE `$c` = ?");
                    foreach ($rows as $v) { $h = Text::halfNo((string)$v); if ($h !== $v) $up->execute([$h, $v]); }
                }
            }
            if ($ver < 84) {
                // 同じ時間のままベッドだけを動かした記録は、予約変更に数えない（今までに数えてしまった分を外す）
                if (self::hasTable($pdo, 'cancel_log')) $pdo->exec("DELETE FROM `cancel_log` WHERE kind = 'CHANGE' AND listed = 0 AND nextDate = date AND nextTime = time");
            }
            if ($ver < 85 && self::hasTable($pdo, 'patient_card')) {
                // 患者一覧のフルネームを消す：カルテNo＋名字（同じ名字が 2 人以上なら名前の頭文字も）だけにする（依頼者の決定 2026-12-12）
                $up = $pdo->prepare('UPDATE patient_card SET name = ?, kana = ? WHERE storeId = ? AND cardNo = ?');
                foreach ($pdo->query('SELECT DISTINCT storeId FROM patient_card')->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                    $st = $pdo->prepare('SELECT cardNo, name, kana FROM patient_card WHERE storeId = ?');
                    $st->execute([$sid]);
                    $rows = array_map(fn($r) => [(string)$r['cardNo'], (string)$r['name'], (string)$r['kana']], $st->fetchAll(PDO::FETCH_ASSOC));
                    foreach (PatientList::reduce($rows) as [$no, $name, $kana]) $up->execute([$name, $kana, $sid, $no]);
                }
            }
            $st = $pdo->prepare("REPLACE INTO app_meta (k, v) VALUES ('schema', ?)");
            $st->execute([self::VERSION]);
        } catch (Throwable $e) {
            error_log('[migrate] ' . $e->getMessage());
        }
    }

    /** 古い形（紹介カード・媒体の QR に付けたキャンペーンと、媒体の URL）を、URL・QR の一覧の行に移す（媒体はまだどこにも載せていない） */
    private static function moveRoutesToUrls(PDO $pdo): void
    {
        $code = function () use ($pdo): string {
            $chars = 'abcdefghjkmnpqrstuvwxyz23456789';
            do {
                $c = '';
                for ($i = 0; $i < 6; $i++) $c .= $chars[random_int(0, strlen($chars) - 1)];
                $q = $pdo->prepare('SELECT (SELECT COUNT(*) FROM campaign WHERE code = ?) + (SELECT COUNT(*) FROM referral WHERE code = ?)');
                $q->execute([$c, $c]);
            } while ((int)$q->fetchColumn() > 0);
            return $c;
        };
        // 紹介カード（ギフトカード）のキャンペーン
        foreach ($pdo->query("SELECT id FROM campaign WHERE route = 'card'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $c = $code();
            $pdo->prepare("UPDATE campaign SET route = ?, code = ?, trig = 'ギフトカード', label = 'ギフトカード' WHERE id = ?")->execute(['c:' . $c, $c, $id]);
        }
        // 媒体：その媒体に付けたキャンペーンがあれば合わせて 1 行に（印は媒体と同じ文字）
        if (!self::hasTable($pdo, 'referral')) return;
        foreach ($pdo->query("SELECT * FROM referral WHERE kind = 'media'")->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $q = $pdo->prepare('SELECT id FROM campaign WHERE route = ? ORDER BY createdAt ASC LIMIT 1');
            $q->execute(['ref:' . $m['code']]);
            $cid = $q->fetchColumn();
            if ($cid) {
                $pdo->prepare('UPDATE campaign SET route = ?, code = ?, trig = ?, label = ?, stores = COALESCE(NULLIF(stores, \'\'), ?) WHERE id = ?')->execute(['c:' . $m['code'], $m['code'], $m['trig'], $m['name'], $m['stores'], $cid]);
            } else {
                $pdo->prepare("INSERT INTO campaign (id, route, code, trig, label, name, hasContent, showInsurance, stores, active, createdAt) VALUES (?, ?, ?, ?, ?, '', 0, 1, ?, ?, ?)")
                    ->execute([bin2hex(random_bytes(12)), 'c:' . $m['code'], $m['code'], $m['trig'], $m['name'], $m['stores'], (int)$m['active'], $m['createdAt']]);
            }
            // 媒体の一覧からは外す（前の予約の新患継続率のつながりのために行は残す）
            $pdo->prepare('UPDATE referral SET active = 0 WHERE id = ?')->execute([$m['id']]);
        }
    }

    public const CAMPAIGN_DDL = "CREATE TABLE IF NOT EXISTS `campaign` (
  `id` VARCHAR(32) NOT NULL,
  `route` VARCHAR(30) NOT NULL,
  `name` VARCHAR(60) NOT NULL,
  `description` TEXT NULL,
  `showInsurance` TINYINT(1) NOT NULL DEFAULT 1,
  `presetKind` VARCHAR(10) NOT NULL DEFAULT '',
  `fromDate` CHAR(10) NOT NULL DEFAULT '',
  `toDate` CHAR(10) NOT NULL DEFAULT '',
  `storeMemo` TEXT NULL,
  `stores` TEXT NULL,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `code` VARCHAR(16) NULL,
  `trig` VARCHAR(30) NOT NULL DEFAULT '',
  `label` VARCHAR(60) NOT NULL DEFAULT '',
  `hasContent` TINYINT(1) NOT NULL DEFAULT 1,
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `campaign_code` (`code`),
  KEY `campaign_route` (`route`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public const LINE_TARGET_DDL = "CREATE TABLE IF NOT EXISTS `line_target` (
  `id` VARCHAR(32) NOT NULL,
  `area` VARCHAR(30) NOT NULL DEFAULT '',
  `label` VARCHAR(30) NOT NULL DEFAULT '',
  `kind` VARCHAR(10) NOT NULL DEFAULT '',
  `targetId` VARCHAR(64) NULL,
  `code` CHAR(6) NULL,
  `codeExpires` DATETIME NULL,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `sortOrder` INT NOT NULL DEFAULT 0,
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `line_target_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public const JIBAI_NOTIFY_DDL = "CREATE TABLE IF NOT EXISTS `jibai_notify` (
  `id` VARCHAR(32) NOT NULL,
  `area` VARCHAR(30) NOT NULL DEFAULT '',
  `email` VARCHAR(200) NOT NULL,
  `label` VARCHAR(30) NOT NULL DEFAULT '',
  `sortOrder` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public const REPORT_ITEM_DDL = "CREATE TABLE IF NOT EXISTS `report_item` (
  `id` VARCHAR(40) NOT NULL,
  `sortOrder` INT NOT NULL DEFAULT 0,
  `section` VARCHAR(60) NOT NULL DEFAULT '',
  `kind` VARCHAR(10) NOT NULL DEFAULT 'value',
  `label` VARCHAR(30) NOT NULL DEFAULT '',
  `source` VARCHAR(60) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public const REPORT_VALUE_DDL = "CREATE TABLE IF NOT EXISTS `report_value` (
  `storeId` VARCHAR(32) NOT NULL,
  `date` VARCHAR(10) NOT NULL,
  `itemId` VARCHAR(40) NOT NULL,
  `value` VARCHAR(500) NOT NULL DEFAULT '',
  `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`storeId`, `date`, `itemId`),
  CONSTRAINT `fk_report_value_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public const REPORT_TARGET_DDL = "CREATE TABLE IF NOT EXISTS `report_target` (
  `storeId` VARCHAR(32) NOT NULL,
  `ym` CHAR(7) NOT NULL,
  `src` VARCHAR(60) NOT NULL,
  `value` DECIMAL(14,1) NOT NULL,
  PRIMARY KEY (`storeId`, `ym`, `src`),
  CONSTRAINT `fk_report_target_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public const BLOCK_SUGGEST_DDL = "CREATE TABLE IF NOT EXISTS `block_suggest` (
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `kind` CHAR(1) NOT NULL,
  `time` INT NOT NULL,
  `status` VARCHAR(10) NOT NULL DEFAULT 'open',
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`storeId`, `date`, `kind`, `time`),
  CONSTRAINT `fk_block_suggest_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public const KIND_BLOCK_DDL = "CREATE TABLE IF NOT EXISTS `kind_block` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `startTime` INT NOT NULL,
  `endTime` INT NOT NULL,
  `label` VARCHAR(30) NOT NULL DEFAULT '',
  `kinds` VARCHAR(4) NOT NULL DEFAULT 'NR',
  `auto` TINYINT(1) NOT NULL DEFAULT 0,
  `beds` VARCHAR(100) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `kind_block_store_date` (`storeId`, `date`),
  CONSTRAINT `fk_kind_block_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public const SPECIAL_DAY_DDL = 'CREATE TABLE IF NOT EXISTS `special_day` (
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `sessions` VARCHAR(200) NOT NULL,
  `memo` VARCHAR(40) NOT NULL DEFAULT \'\',
  PRIMARY KEY (`storeId`, `date`),
  CONSTRAINT `fk_special_day_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const REFERRAL_DDL = 'CREATE TABLE IF NOT EXISTS `referral` (
  `id` VARCHAR(32) NOT NULL,
  `code` VARCHAR(16) NOT NULL,
  `name` VARCHAR(40) NOT NULL,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `referral_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const MADOGUCHI_DAY_DDL = 'CREATE TABLE IF NOT EXISTS `madoguchi_day` (
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `vals` TEXT NOT NULL,
  `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`storeId`, `date`),
  CONSTRAINT `fk_madoguchi_day_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const MADOGUCHI_MONTH_DDL = 'CREATE TABLE IF NOT EXISTS `madoguchi_month` (
  `storeId` VARCHAR(32) NOT NULL,
  `ym` CHAR(7) NOT NULL,
  `target` INT NULL,
  `extra` TEXT NULL,
  `memo` TEXT NULL,
  `goods` TEXT NULL,
  `stockStart` TEXT NULL,
  `editedAt` DATETIME NULL,
  `checkedAt` DATETIME NULL,
  `checkedBy` VARCHAR(60) NOT NULL DEFAULT \'\',
  PRIMARY KEY (`storeId`, `ym`),
  CONSTRAINT `fk_madoguchi_month_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const MADOGUCHI_HENREI_DDL = 'CREATE TABLE IF NOT EXISTS `madoguchi_henrei` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `ym` CHAR(7) NOT NULL,
  `special` TINYINT(1) NOT NULL DEFAULT 0,
  `treatYm` VARCHAR(20) NOT NULL DEFAULT \'\',
  `claimMonth` VARCHAR(20) NOT NULL DEFAULT \'\',
  `patient` VARCHAR(40) NOT NULL DEFAULT \'\',
  `relation` VARCHAR(10) NOT NULL DEFAULT \'\',
  `insurer` VARCHAR(60) NOT NULL DEFAULT \'\',
  `insurerCode` VARCHAR(20) NOT NULL DEFAULT \'\',
  `amount` INT NULL,
  `reamount` INT NULL,
  `place` VARCHAR(60) NOT NULL DEFAULT \'\',
  `action` VARCHAR(20) NOT NULL DEFAULT \'\',
  `reason` VARCHAR(100) NOT NULL DEFAULT \'\',
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `madoguchi_henrei_store_ym` (`storeId`, `ym`),
  CONSTRAINT `fk_madoguchi_henrei_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const GOODS_ITEM_DDL = 'CREATE TABLE IF NOT EXISTS `goods_item` (
  `id` VARCHAR(32) NOT NULL,
  `name` VARCHAR(40) NOT NULL,
  `price` INT NOT NULL DEFAULT 0,
  `cost` INT NOT NULL DEFAULT 0,
  `sortOrder` INT NOT NULL DEFAULT 0,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const VISIT_ARCHIVE_DDL = 'CREATE TABLE IF NOT EXISTS `visit_archive` (
  `id` BIGINT NOT NULL AUTO_INCREMENT,
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `staff` VARCHAR(30) NOT NULL DEFAULT \'\',
  `cardNo` VARCHAR(20) NOT NULL DEFAULT \'\',
  PRIMARY KEY (`id`),
  KEY `visit_archive_store_date` (`storeId`, `date`),
  CONSTRAINT `fk_visit_archive_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const CHURN_DDL = 'CREATE TABLE IF NOT EXISTS `churn` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `churnDate` CHAR(10) NOT NULL,
  `patientKey` VARCHAR(60) NOT NULL DEFAULT \'\',
  `lastVisit` CHAR(10) NULL,
  `cardNo` VARCHAR(20) NOT NULL DEFAULT \'\',
  `name` VARCHAR(40) NOT NULL DEFAULT \'\',
  `sex` VARCHAR(2) NOT NULL DEFAULT \'\',
  `age` INT NULL,
  `kind` VARCHAR(10) NOT NULL DEFAULT \'\',
  `visits` VARCHAR(10) NOT NULL DEFAULT \'\',
  `staff` VARCHAR(30) NOT NULL DEFAULT \'\',
  `symptom` VARCHAR(100) NOT NULL DEFAULT \'\',
  `treatment` VARCHAR(10) NOT NULL DEFAULT \'\',
  `manage` VARCHAR(10) NOT NULL DEFAULT \'\',
  `reason` VARCHAR(200) NOT NULL DEFAULT \'\',
  `source` VARCHAR(10) NOT NULL DEFAULT \'auto\',
  `edited` TINYINT(1) NOT NULL DEFAULT 0,
  `dismissed` TINYINT(1) NOT NULL DEFAULT 0,
  `bookedDate` CHAR(10) NULL,
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `churn_store_date` (`storeId`, `churnDate`),
  CONSTRAINT `fk_churn_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const FOLLOW_DDL = 'CREATE TABLE IF NOT EXISTS `follow` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `listDate` CHAR(10) NOT NULL,
  `patientKey` VARCHAR(60) NOT NULL,
  `lastVisit` CHAR(10) NOT NULL,
  `cardNo` VARCHAR(20) NOT NULL DEFAULT \'\',
  `name` VARCHAR(40) NOT NULL DEFAULT \'\',
  `staff` VARCHAR(30) NOT NULL DEFAULT \'\',
  `contactedAt` CHAR(10) NULL,
  `nextText` VARCHAR(40) NOT NULL DEFAULT \'\',
  `noBooking` TINYINT(1) NOT NULL DEFAULT 0,
  `note` VARCHAR(200) NOT NULL DEFAULT \'\',
  PRIMARY KEY (`id`),
  UNIQUE KEY `follow_store_day_patient` (`storeId`, `listDate`, `patientKey`),
  CONSTRAINT `fk_follow_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const SITE_PAGE_DDL = 'CREATE TABLE IF NOT EXISTS `site_page` (
  `k` VARCHAR(30) NOT NULL,
  `body` MEDIUMTEXT NOT NULL,
  `published` TINYINT(1) NOT NULL DEFAULT 0,
  `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updatedBy` VARCHAR(60) NOT NULL DEFAULT \'\',
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const PATIENT_CARD_DDL = 'CREATE TABLE IF NOT EXISTS `patient_card` (
  `storeId` VARCHAR(32) NOT NULL,
  `cardNo` VARCHAR(12) NOT NULL,
  `name` VARCHAR(40) NOT NULL,
  `kana` VARCHAR(60) NOT NULL DEFAULT \'\',
  PRIMARY KEY (`storeId`, `cardNo`),
  CONSTRAINT `fk_patient_card_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    /**
     * 2026-11-13〜の不具合の直し：予約表で WEB 予約の氏名に「様」や回数（様6 など）を足しただけで、別の人と見なして予約を取消にしていた。
     * セルには同じ人の名前が残っているのに予約が取消（キャンセルの名簿にも無い）ものを、予約に戻してつなぎ直す
     */
    private static function repairDetachedWeb(PDO $pdo): void
    {
        if (!self::hasTable($pdo, 'cell') || !self::hasTable($pdo, 'cancel_log')) return;
        $rs = $pdo->query("SELECT r.id, r.storeId, r.date, r.time, r.bed, r.name FROM reservation r WHERE r.status = 'CANCELLED'
            AND NOT EXISTS (SELECT 1 FROM cancel_log l WHERE l.reservationId = r.id)")->fetchAll(PDO::FETCH_ASSOC);
        $cell = $pdo->prepare('SELECT id, text, reservationId FROM cell WHERE storeId = ? AND date = ? AND time = ? AND bed = ?');
        $link = $pdo->prepare('UPDATE cell SET reservationId = ? WHERE id = ?');
        $book = $pdo->prepare("UPDATE reservation SET status = 'BOOKED', cancelledAt = NULL, cancelledBy = NULL, cancelNote = NULL WHERE id = ?");
        $step = 15;
        try { $g = $pdo->query('SELECT slotMinutes FROM global_setting WHERE id = 1')->fetch(PDO::FETCH_ASSOC); if ($g && (int)$g['slotMinutes'] > 0) $step = (int)$g['slotMinutes']; } catch (Throwable) {}
        foreach ($rs as $r) {
            $cell->execute([$r['storeId'], $r['date'], (int)$r['time'], (int)$r['bed']]);
            $c = $cell->fetch(PDO::FETCH_ASSOC);
            if (!$c || $c['reservationId'] || Karte::personKey((string)$c['text']) === '' || Karte::personKey((string)$c['text']) !== Karte::personKey((string)$r['name'])) continue;
            $link->execute([$r['id'], $c['id']]);
            $book->execute([$r['id']]);
            // 2 枠目（上記初診対応など）もつなぎ直す
            $cell->execute([$r['storeId'], $r['date'], (int)$r['time'] + $step, (int)$r['bed']]);
            $n = $cell->fetch(PDO::FETCH_ASSOC);
            if ($n && !$n['reservationId'] && Text::isContinuationText((string)$n['text'])) $link->execute([$r['id'], $n['id']]);
            error_log('[migrate] WEB 予約をつなぎ直しました: ' . $r['id']);
        }
    }

    /** キャンペーンの内訳と、キャンペーン・イベントの URL の内訳を、イベントの内訳（選択肢）に入れ、キャンペーンの URL はイベントに。きっかけの選択肢からキャンペーンを外す（今までの記録はそのまま） */
    private static function mergeCampaignIntoEvent(PDO $pdo): void
    {
        // 選択肢がまだ入っていない（入れたばかり）なら何もしない（はじめに見たときに、キャンペーンのない初期値が入る）
        if ((int)$pdo->query("SELECT COUNT(*) FROM karte_option WHERE category = 'trigger'")->fetchColumn() === 0) return;
        $labels = $pdo->query("SELECT label FROM karte_option WHERE category = 'campaign' ORDER BY sortOrder ASC, id ASC")->fetchAll(PDO::FETCH_COLUMN);
        if (self::hasTable($pdo, 'campaign') && self::hasColumn($pdo, 'campaign', 'trigDetail')) {
            foreach ($pdo->query("SELECT DISTINCT trigDetail FROM campaign WHERE trig IN ('キャンペーン', 'イベント') AND trigDetail <> '' AND code IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $d) $labels[] = $d;
            $pdo->exec("UPDATE campaign SET trig = 'イベント' WHERE trig = 'キャンペーン'");
        }
        $labels = array_values(array_unique(array_filter(array_map('trim', $labels), fn($l) => $l !== '')));
        if ((int)$pdo->query("SELECT COUNT(*) FROM karte_option WHERE category = 'trigger' AND label = 'イベント'")->fetchColumn() === 0) {
            $pdo->exec("INSERT INTO karte_option (category, label, sortOrder) SELECT 'trigger', 'イベント', COALESCE(MAX(sortOrder), 0) + 1 FROM karte_option WHERE category = 'trigger'");
        }
        $have = $pdo->query("SELECT label FROM karte_option WHERE category = 'd:イベント'")->fetchAll(PDO::FETCH_COLUMN);
        $n = count($have);
        $ins = $pdo->prepare("INSERT INTO karte_option (category, label, sortOrder) VALUES ('d:イベント', ?, ?)");
        foreach ($labels as $l) if (!in_array($l, $have, true)) $ins->execute([mb_substr($l, 0, 60), $n++]);
        $pdo->exec("DELETE FROM karte_option WHERE category = 'campaign'");
        $pdo->exec("DELETE FROM karte_option WHERE category = 'trigger' AND label = 'キャンペーン'");
    }

    /** 予約表のセルがもう消えた WEB 予約は、消す前に残した来院の記録（同じ店舗・同じ日・同じ人）で来院したかを入れる */
    private static function backfillResVisited(PDO $pdo): void
    {
        if (!self::hasTable($pdo, 'visit_archive')) return;
        $arch = [];
        foreach ($pdo->query('SELECT storeId, date, name, cardNo FROM visit_archive')->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $arch[$v['storeId'] . '|' . $v['date']][] = [Karte::personKey((string)$v['name']), (string)$v['cardNo']];
        }
        if (!$arch) return;
        $up = $pdo->prepare('UPDATE reservation SET visited = 1 WHERE id = ?');
        foreach ($pdo->query("SELECT r.id, r.storeId, r.date, r.name, r.cardNo FROM reservation r WHERE r.visited = 0 AND r.status = 'BOOKED' AND NOT EXISTS (SELECT 1 FROM cell c WHERE c.reservationId = r.id)")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $nk = Karte::personKey((string)$r['name']);
            foreach ($arch[$r['storeId'] . '|' . $r['date']] ?? [] as [$k, $card]) {
                if (($nk !== '' && $k === $nk) || ($r['cardNo'] && $card !== '' && ltrim((string)$card, '0') === ltrim((string)$r['cardNo'], '0'))) { $up->execute([$r['id']]); break; }
            }
        }
    }

    /** これまでのキャンセル・予約変更（キャンセル名簿）を、変更の履歴にも入れる（v65 より前の分） */
    private static function backfillCancelHistory(PDO $pdo): void
    {
        $ins = $pdo->prepare('INSERT INTO cell_log (id, storeId, date, time, bed, `before`, `after`, byCode, createdAt, kind, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($pdo->query('SELECT * FROM cancel_log')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $web = $c['source'] === 'WEB' ? '・WEB予約' : '';
            $note = $c['kind'] === 'CHANGE'
                ? '→ ' . ($c['nextDate'] && $c['nextDate'] !== $c['date'] ? Time::formatDateJa((string)$c['nextDate'], false) . ' ' : '') . ($c['nextTime'] !== null ? Time::minToHm((int)$c['nextTime']) : '') . $web
                : ($c['kind'] === 'NOSHOW' ? '無断キャンセル' : 'キャンセル（事前連絡）') . $web;
            $ins->execute([bin2hex(random_bytes(16)), $c['storeId'], $c['date'], (int)$c['time'], (int)$c['bed'], mb_substr((string)$c['name'], 0, 100), '', mb_substr((string)$c['byCode'], 0, 20), $c['createdAt'], $c['kind'] === 'CHANGE' ? 'MOVE' : 'CANCEL', mb_substr($note, 0, 100)]);
        }
    }

    public const MARKE_BUDGET_DDL = 'CREATE TABLE IF NOT EXISTS `marke_budget` (
  `storeId` VARCHAR(32) NOT NULL,
  `ym` CHAR(7) NOT NULL,
  `amount` DECIMAL(10,1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`storeId`, `ym`),
  CONSTRAINT `fk_marke_budget_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const CELL_LOG_DDL = 'CREATE TABLE IF NOT EXISTS `cell_log` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `time` INT NOT NULL,
  `bed` INT NOT NULL,
  `before` VARCHAR(100) NOT NULL,
  `after` VARCHAR(100) NOT NULL DEFAULT \'\',
  `byCode` VARCHAR(20) NOT NULL,
  `snap` TEXT NULL,
  `kind` VARCHAR(10) NOT NULL DEFAULT \'EDIT\',
  `note` VARCHAR(100) NOT NULL DEFAULT \'\',
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `cell_log_store_date` (`storeId`, `date`),
  KEY `cell_log_store_created` (`storeId`, `createdAt`),
  CONSTRAINT `fk_cell_log_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const AUDIT_DDL = 'CREATE TABLE IF NOT EXISTS `audit_log` (
  `id` BIGINT NOT NULL AUTO_INCREMENT,
  `at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `accountId` VARCHAR(32) NOT NULL DEFAULT \'\',
  `actor` VARCHAR(60) NOT NULL DEFAULT \'\',
  `storeCode` VARCHAR(20) NOT NULL DEFAULT \'\',
  `action` VARCHAR(60) NOT NULL DEFAULT \'\',
  `detail` VARCHAR(120) NOT NULL DEFAULT \'\',
  `status` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `audit_at` (`at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const KARTE_DDL = 'CREATE TABLE IF NOT EXISTS `karte` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `srcTime` INT NULL,
  `srcBed` INT NULL,
  `auto` TINYINT(1) NOT NULL DEFAULT 0,
  `edited` TINYINT(1) NOT NULL DEFAULT 0,
  `karteNo` VARCHAR(20) NOT NULL DEFAULT \'\',
  `kind` VARCHAR(10) NOT NULL DEFAULT \'NEW\',
  `trig` VARCHAR(30) NOT NULL DEFAULT \'\',
  `trigDetail` VARCHAR(60) NOT NULL DEFAULT \'\',
  `name` VARCHAR(40) NOT NULL DEFAULT \'\',
  `age` INT NULL,
  `sex` VARCHAR(2) NOT NULL DEFAULT \'\',
  `symptomCat` VARCHAR(20) NOT NULL DEFAULT \'\',
  `symptom` VARCHAR(100) NOT NULL DEFAULT \'\',
  `staff` VARCHAR(30) NOT NULL DEFAULT \'\',
  `treatment` VARCHAR(10) NOT NULL DEFAULT \'\',
  `visits` TEXT NOT NULL,
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `karte_src` (`storeId`, `date`, `srcTime`, `srcBed`),
  KEY `karte_store_date` (`storeId`, `date`),
  CONSTRAINT `fk_karte_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const KARTE_OPTION_DDL = 'CREATE TABLE IF NOT EXISTS `karte_option` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `category` VARCHAR(20) NOT NULL,
  `label` VARCHAR(60) NOT NULL,
  `sortOrder` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `karte_option_cat` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const AREA_DDL = 'CREATE TABLE IF NOT EXISTS `area` (
  `id` VARCHAR(32) NOT NULL,
  `name` VARCHAR(30) NOT NULL,
  `storeCodes` TEXT NOT NULL,
  `sortOrder` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const SLOT_BLOCK_DDL = 'CREATE TABLE IF NOT EXISTS `slot_block` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `startTime` INT NOT NULL,
  `endTime` INT NOT NULL,
  `count` INT NOT NULL DEFAULT 0,
  `beds` VARCHAR(100) NOT NULL DEFAULT \'\',
  `label` VARCHAR(30) NOT NULL DEFAULT \'\',
  PRIMARY KEY (`id`),
  KEY `slot_block_store_date` (`storeId`, `date`),
  CONSTRAINT `fk_slot_block_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const HELP_IN_DDL = 'CREATE TABLE IF NOT EXISTS `help_in` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `status` VARCHAR(12) NOT NULL,
  `name` VARCHAR(30) NOT NULL DEFAULT \'\',
  PRIMARY KEY (`id`),
  UNIQUE KEY `help_in_store_date` (`storeId`, `date`),
  CONSTRAINT `fk_help_in_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    private static function hasTable(PDO $pdo, string $t): bool
    {
        $st = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $st->execute([$t]);
        return (bool)$st->fetch();
    }

    private static function hasColumn(PDO $pdo, string $t, string $c): bool
    {
        $st = $pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $st->execute([$t, $c]);
        return (bool)$st->fetch();
    }

    private static function hasIndex(PDO $pdo, string $t, string $i): bool
    {
        $st = $pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?');
        $st->execute([$t, $i]);
        return (bool)$st->fetch();
    }
}
