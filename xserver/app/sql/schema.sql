-- 接骨院 WEB予約システム（Xserver / MySQL・MariaDB 版）テーブル定義
-- 日付は "YYYY-MM-DD" の文字列、時刻は 0:00 からの分（9:00 = 540）で持つ

CREATE TABLE IF NOT EXISTS `global_setting` (
  `id` INT NOT NULL,
  `slotMinutes` INT NOT NULL DEFAULT 15,
  `newVisitSlots` INT NOT NULL DEFAULT 2,
  `returnVisitSlots` INT NOT NULL DEFAULT 1,
  `webCutoffMinutes` INT NOT NULL DEFAULT 30,
  `phoneCutoffMinutes` INT NOT NULL DEFAULT 0,
  `phoneMarkRemaining` INT NOT NULL DEFAULT 1,
  `closeOnHolidays` TINYINT(1) NOT NULL DEFAULT 1,
  `adminExtraSlots` INT NOT NULL DEFAULT 1,
  `retentionDays` INT NOT NULL DEFAULT 60,
  `hours` LONGTEXT NOT NULL,
  `storesPageOpen` TINYINT(1) NOT NULL DEFAULT 0, -- 店舗えらびページを公開する（それまでは「準備中」）
  `consultLineUrl` VARCHAR(300) NOT NULL DEFAULT '', -- 交通事故の相談 LINE の URL（店舗えらび・予約ページのバナー。空＝出さない）
  `lineToken` VARCHAR(400) NOT NULL DEFAULT '',      -- 新自の通知を送る LINE 公式アカウントのチャネルアクセストークン（画面には出さない）
  `lineSecret` VARCHAR(100) NOT NULL DEFAULT '',     -- 同じくチャネルシークレット（Webhook の署名の確認）
  `insuranceTable` TEXT NULL, -- 保険のご負担の目安（[{label, amount}]。全部のキャンペーンで共通。空＝はじめの目安）
  `webStopOn` TINYINT(1) NOT NULL DEFAULT 0,          -- WEB 予約を止めている（患者様のページに停止のお知らせと店舗の電話番号を出す）
  `webStopScope` VARCHAR(10) NOT NULL DEFAULT 'all',  -- all＝全店／stores＝webStopStores の店舗だけ
  `webStopStores` TEXT NULL,                          -- 止める店舗（店舗コードを , で区切る）
  `webStopReason` VARCHAR(60) NOT NULL DEFAULT '',    -- 「現在、〇〇のため WEB 予約を停止中です」の〇〇
  `webStopMessage` VARCHAR(400) NOT NULL DEFAULT '',  -- お知らせの文（空＝はじめの文）
  `webStopUntil` DATETIME NULL,                       -- 再開の日時（日本時間。過ぎたら自動で再開。空＝手で再開するまで）
  `backupEmail` VARCHAR(200) NOT NULL DEFAULT '',     -- 毎日のバックアップの送り先（本部専用のメール）
  `backupPubKey` TEXT NULL,                           -- バックアップに鍵をかける「閉める鍵」（公開鍵。開ける鍵は本部が保管し、サーバーには置かない）
  `backupKeyAt` DATETIME NULL,                        -- 鍵を作った日時
  `backupLastAt` DATETIME NULL,                       -- 最後にバックアップを作った日時
  `backupLastOk` TINYINT(1) NOT NULL DEFAULT 0,       -- 最後のバックアップが送れたか
  `backupLastInfo` VARCHAR(300) NOT NULL DEFAULT '',  -- 最後の結果（大きさ・送れなかった理由）
  `notifyName` VARCHAR(10) NOT NULL DEFAULT 'karte', -- 新自・新三の通知に出す患者様：none／karte（カルテNo）／surname（名字＋カルテNo）／full（予約表のとおりの氏名＋カルテNo）
  `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `store` (
  `id` VARCHAR(32) NOT NULL,
  `code` VARCHAR(20) NOT NULL,
  `name` VARCHAR(50) NOT NULL,
  `phone` VARCHAR(20) NOT NULL,
  `beds` INT NOT NULL DEFAULT 8,
  `defaultActiveBeds` INT NOT NULL DEFAULT 3,
  `maxTherapists` INT NOT NULL DEFAULT 6,
  `maxReception` INT NOT NULL DEFAULT 4,
  `stdTherapists` INT NULL,   -- 人員基準（施術者の人数）。本部・管轄MG が決める
  `stdReception` INT NULL,    -- 人員基準（受付の人数）
  `publishDaysAhead` INT NOT NULL DEFAULT 30,
  `hoursOverride` LONGTEXT NULL,
  `notifyPhone` VARCHAR(20) NULL,
  `patientsImportedAt` DATETIME NULL,          -- 患者一覧（診察券番号）を取り込んだ日時
  `address` VARCHAR(200) NOT NULL DEFAULT '',   -- 店舗えらびページの住所
  `lat` DECIMAL(9,6) NULL,                      -- 地図の位置（近い順に使う）
  `lng` DECIMAL(9,6) NULL,
  `listed` TINYINT(1) NOT NULL DEFAULT 1,       -- 店舗えらびページに載せる
  `maxNewConcurrent` INT NULL DEFAULT NULL, -- 新規（初診・初自）を同じ時間に WEB で受ける上限。NULL＝制限なし、0＝WEB では受けない（電話のみ）
  `sortOrder` INT NOT NULL DEFAULT 0,  -- 本部の店舗一覧・切り替えでのエリアの中の並び順
  `hqOnly` TINYINT(1) NOT NULL DEFAULT 0,
  `jibaiOnly` TINYINT(1) NOT NULL DEFAULT 0,  -- 1＝自賠請求だけに使う店舗（本部の店舗一覧・集計・店舗えらびページ・WEB 予約には出さない）  -- 1＝本部専用（本部の人だけが見る。店舗のアカウントではログインできない）
  `maxRevisitConcurrent` INT NULL DEFAULT NULL, -- 再来（1ヶ月以上ご来院の無い方）を同じ時間に WEB で受ける上限。NULL＝制限なし
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `maxActiveBookings` INT NULL DEFAULT 4, -- 1 人が WEB で持てる予約の件数（同じ店舗・まだ来ていない予約。空＝制限なし）
  `bookDaysAhead` INT NULL DEFAULT 14,    -- WEB で予約できるのは今日から何日先まで（公開する日数より先は電話。空＝公開する日数まで）
  `pageCity` VARCHAR(30) NULL,   -- 店舗えらびページの見出しの地域（空なら住所の市・町）
  `pageOrder` INT NULL,          -- 店舗えらびページの並び順（空なら本部の店舗一覧の順）
  `newAdjust` INT NOT NULL DEFAULT 0,       -- WEB で同時に受ける新規：シフトの「初回を担当する」人数からの足し引き
  `revisitAdjust` INT NOT NULL DEFAULT 0,   -- 同じく再来：「再来を担当する」人数からの足し引き
  `totalAdjust` INT NOT NULL DEFAULT 0,     -- 同じく新規＋再来の合計：「初回か再来を担当する」人数からの足し引き
  `bedAdjust` INT NOT NULL DEFAULT 0,       -- WEB 解放ベッド数：シフトの〇の施術者の人数からの足し引き（施術者を登録している店舗）
  `storyTheme` VARCHAR(20) NOT NULL DEFAULT '', -- ストーリー画像のテーマ（空＝おまかせ）
  PRIMARY KEY (`id`),
  UNIQUE KEY `store_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `admin_account` (
  `id` VARCHAR(32) NOT NULL,
  `code` VARCHAR(20) NOT NULL,
  `passwordHash` VARCHAR(255) NOT NULL,
  `role` VARCHAR(10) NOT NULL DEFAULT 'store',
  `storeId` VARCHAR(32) NULL,
  `name` VARCHAR(30) NOT NULL DEFAULT '',      -- 本部アカウントの使用者名
  `active` TINYINT(1) NOT NULL DEFAULT 1,      -- 0＝停止（ログインできない）
  `canManage` TINYINT(1) NOT NULL DEFAULT 0,   -- 1＝本部アカウントの発行・停止ができる
  `canStaffing` TINYINT(1) NOT NULL DEFAULT 0, -- 1＝人員配置の人員基準を入れられる（本部・管轄MG。全店）
  `area` VARCHAR(40) NULL,                     -- 管轄MG（role = mg）の管轄エリアの名前
  `lastLoginAt` DATETIME NULL,
  `sessVer` INT NOT NULL DEFAULT 0,
  `mustChange` TINYINT(1) NOT NULL DEFAULT 0,   -- 本部が決めた・初期のパスワード：本人にパスワードの変更をお願いする             -- パスワードの変更・停止で増やし、ログイン中の画面も使えなくする
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `admin_code` (`code`),
  KEY `admin_store` (`storeId`),
  CONSTRAINT `fk_admin_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `day_status` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `published` TINYINT(1) NULL,
  `closed` TINYINT(1) NOT NULL DEFAULT 0,
  `closedPart` VARCHAR(2) NULL,
  `closedNote` VARCHAR(100) NULL,
  `closedBy` VARCHAR(60) NULL,
  `closedAck` TINYINT(1) NOT NULL DEFAULT 1,
  `memo` TEXT NULL,
  `capacityAm` INT NULL,
  `capacityPm` INT NULL,
  `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `day_store_date` (`storeId`, `date`),
  CONSTRAINT `fk_day_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `staff_member` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `name` VARCHAR(30) NOT NULL,
  `role` VARCHAR(10) NOT NULL DEFAULT 'THERAPIST',
  `sortOrder` INT NOT NULL DEFAULT 0,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `startDate` CHAR(10) NULL,  -- 所属開始日（新入社員の入社日・異動してきた日）。空なら制限なし
  `endDate` CHAR(10) NULL,    -- 所属終了日（異動で出ていく前日など）。空なら制限なし
  `joinType` VARCHAR(10) NULL, -- NEW=新入社員 / TRANSFER=異動（開始日から 1 か月シフト表に印を出す）
  `canFirst` TINYINT(1) NOT NULL DEFAULT 0,   -- 初回（初診・新自）を担当する
  `canRevisit` TINYINT(1) NOT NULL DEFAULT 0, -- 再来を担当する
  `color` VARCHAR(10) NOT NULL DEFAULT '',    -- 予約表の色（空＝自動）
  `isHead` TINYINT(1) NOT NULL DEFAULT 0,     -- 院長（1 店舗に 1 人）
  `endReason` VARCHAR(10) NULL,               -- 使っていない（所属が終わる理由。入れないことになった）
  `leaveStart` CHAR(10) NULL,                 -- 休職の開始日
  `leaveEnd` CHAR(10) NULL,                   -- 休職の終わり（復職の予定日の前日まで。空なら未定）
  PRIMARY KEY (`id`),
  KEY `staff_store` (`storeId`),
  CONSTRAINT `fk_staff_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `shift` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `staffId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `status` VARCHAR(10) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `shift_staff_date` (`staffId`, `date`),
  KEY `shift_store_date` (`storeId`, `date`),
  CONSTRAINT `fk_shift_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_shift_staff` FOREIGN KEY (`staffId`) REFERENCES `staff_member` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 予約表のブロック（打合せ・ミーティングなど）。startTime〜endTime（終了は含まない）の間、beds（"1,2" 形式。空＝全ベッド）を使えなくする。count は旧版の名残（未使用）
CREATE TABLE IF NOT EXISTS `slot_block` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `startTime` INT NOT NULL,
  `endTime` INT NOT NULL,
  `count` INT NOT NULL DEFAULT 0,
  `beds` VARCHAR(100) NOT NULL DEFAULT '',
  `label` VARCHAR(30) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `slot_block_store_date` (`storeId`, `date`),
  CONSTRAINT `fk_slot_block_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 日報：本部が決める項目（並び・まとまり・種類・名前・どこから取るか）、店舗の手入力（date は日付か、月の分は YYYY-MM）、月ごとの目標
CREATE TABLE IF NOT EXISTS `report_item` (
  `id` VARCHAR(40) NOT NULL,
  `sortOrder` INT NOT NULL DEFAULT 0,
  `section` VARCHAR(60) NOT NULL DEFAULT '',
  `kind` VARCHAR(10) NOT NULL DEFAULT 'value',
  `label` VARCHAR(30) NOT NULL DEFAULT '',
  `source` VARCHAR(60) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `report_value` (
  `storeId` VARCHAR(32) NOT NULL,
  `date` VARCHAR(10) NOT NULL,
  `itemId` VARCHAR(40) NOT NULL,
  `value` VARCHAR(500) NOT NULL DEFAULT '',
  `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`storeId`, `date`, `itemId`),
  CONSTRAINT `fk_report_value_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `report_target` (
  `storeId` VARCHAR(32) NOT NULL,
  `ym` CHAR(7) NOT NULL,
  `src` VARCHAR(60) NOT NULL,
  `value` DECIMAL(14,1) NOT NULL,
  PRIMARY KEY (`storeId`, `ym`, `src`),
  CONSTRAINT `fk_report_target_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 新規・再来ブロックの提案（時刻ごと。open＝まだ決めていない／dismissed＝止めない）
CREATE TABLE IF NOT EXISTS `block_suggest` (
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `kind` CHAR(1) NOT NULL,
  `time` INT NOT NULL,
  `status` VARCHAR(10) NOT NULL DEFAULT 'open',
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`storeId`, `date`, `kind`, `time`),
  CONSTRAINT `fk_block_suggest_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 新規・再来だけを止める時間帯（通院中・新自は取れる。WEB だけ）
CREATE TABLE IF NOT EXISTS `kind_block` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `startTime` INT NOT NULL,
  `endTime` INT NOT NULL,
  `label` VARCHAR(30) NOT NULL DEFAULT '',
  `kinds` VARCHAR(4) NOT NULL DEFAULT 'NR',   -- 止めるもの：N＝新規（初診）／R＝再来／E＝既存（現在通院中）の組み合わせ（例 NR・NRE）。0〜1440 は1日まるごと
  `auto` TINYINT(1) NOT NULL DEFAULT 0,       -- 1＝提案から承認したもの（当てはまらなくなったら自動で外す）
  `beds` VARCHAR(100) NOT NULL DEFAULT '',          -- 止めるベッド（カンマ区切り。空＝全ベッド）
  PRIMARY KEY (`id`),
  KEY `kind_block_store_date` (`storeId`, `date`),
  CONSTRAINT `fk_kind_block_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 他店からの応援（1 店舗 1 日 1 行。誰が来るか未定なら名前は空）
CREATE TABLE IF NOT EXISTS `help_in` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `status` VARCHAR(12) NOT NULL,  -- HELP_IN=終日 / AM_HELP_IN=午前 / PM_HELP_IN=午後
  `name` VARCHAR(30) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `help_in_store_date` (`storeId`, `date`),
  CONSTRAINT `fk_help_in_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reservation` (
  `id` VARCHAR(32) NOT NULL,
  `resNo` VARCHAR(8) NULL,  -- 予約番号（4 桁。画面では W-1234。予約表では姓と予約番号で見分ける）
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `time` INT NOT NULL,
  `bed` INT NOT NULL,
  `kind` VARCHAR(10) NOT NULL,
  `cardNo` VARCHAR(20) NULL,
  `name` VARCHAR(40) NOT NULL,
  `phone` VARCHAR(20) NOT NULL,
  `status` VARCHAR(10) NOT NULL DEFAULT 'BOOKED',
  `visited` TINYINT(1) NOT NULL DEFAULT 0,  -- 1＝実際に来院した（予約表の来院チェック。URL・QR ごとの来院の数）
  `smsStatus` VARCHAR(10) NULL,
  `viewToken` VARCHAR(40) NULL,
  `viaCard` TINYINT(1) NOT NULL DEFAULT 0,  -- 紹介カード（店舗えらびページ）から来た予約
  `refCode` VARCHAR(16) NULL,  -- 紹介元（業者）の専用 QR から来た予約（referral.code）
  `campaign` TEXT NULL,  -- 予約したときのキャンペーンの内容（JSON。あとで設定を変えてもこの予約はそのまま）
  `groupId` VARCHAR(32) NULL,  -- ご家族（お連れ様）と一緒に WEB 予約したとき、1人目の予約の id（1人目も同じ値）。1 人の予約は NULL
  `cancelledAt` DATETIME NULL,      -- 取消になった日時
  `cancelledBy` VARCHAR(60) NULL,   -- 取消にしたアカウント（店舗コード・本部の ID など）
  `cancelNote` VARCHAR(100) NULL,   -- 何をして取消になったか（予約表でセルを消した・キャンセルの画面 など）
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `res_view_token` (`viewToken`),
  KEY `res_store_date` (`storeId`, `date`),
  KEY `res_created` (`createdAt`),
  KEY `res_group` (`groupId`),
  KEY `res_no` (`storeId`, `resNo`),
  CONSTRAINT `fk_res_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cell` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `time` INT NOT NULL,
  `bed` INT NOT NULL,
  `text` VARCHAR(100) NOT NULL,
  `phone` VARCHAR(20) NULL,  -- 電話で取った予約の電話番号（+81…。氏名の下に出す。セルの文字には入れない）
  `cardNo` VARCHAR(20) NULL, -- 診察券番号から氏名に置き換えたときのカルテNo（離反などを番号で数える。画面には出さない）
  `visited` TINYINT(1) NOT NULL DEFAULT 0,
  `reservationId` VARCHAR(32) NULL,
  `menus` VARCHAR(300) NOT NULL DEFAULT '',
  `staff` VARCHAR(30) NOT NULL DEFAULT '',
  `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cell_pos` (`storeId`, `date`, `time`, `bed`),
  KEY `cell_store_date` (`storeId`, `date`),
  KEY `cell_res` (`reservationId`),
  CONSTRAINT `fk_cell_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cell_res` FOREIGN KEY (`reservationId`) REFERENCES `reservation` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cancel_log` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `time` INT NOT NULL,
  `bed` INT NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `contText` VARCHAR(100) NULL,
  `kind` VARCHAR(10) NOT NULL,
  `source` VARCHAR(10) NOT NULL,
  `reservationId` VARCHAR(32) NULL,
  `byCode` VARCHAR(20) NOT NULL,
  `memo` VARCHAR(200) NULL,
  `nextDate` CHAR(10) NULL,
  `nextTime` INT NULL,
  `listed` TINYINT(1) NOT NULL DEFAULT 1,  -- 0＝名簿に出さない（同じ日の中の予約変更。人数だけ数える）
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `cancel_store_date` (`storeId`, `date`),
  CONSTRAINT `fk_cancel_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cell_log` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `time` INT NOT NULL,
  `bed` INT NOT NULL,
  `before` VARCHAR(100) NOT NULL,
  `after` VARCHAR(100) NOT NULL DEFAULT '',
  `byCode` VARCHAR(20) NOT NULL,
  `snap` TEXT NULL,  -- 消したときの WEB 予約・メニュー・担当・来院チェック・電話番号（JSON。元に戻したら空にする）
  `kind` VARCHAR(10) NOT NULL DEFAULT 'EDIT',  -- INPUT＝入力、EDIT＝書き換え、DELETE＝消した、CANCEL＝キャンセル、MOVE＝予約変更（移動）、RESTORE＝名簿から戻した
  `note` VARCHAR(100) NOT NULL DEFAULT '',     -- 移動先・キャンセルの種類など
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `cell_log_store_date` (`storeId`, `date`),
  KEY `cell_log_store_created` (`storeId`, `createdAt`),
  CONSTRAINT `fk_cell_log_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 患者一覧（レセコンから取り込み）。フルネームは残さず、name / kana は「名字」か、同じ名字が 2 人以上なら「名字 名前の頭文字」だけ（PatientList::reduce）
CREATE TABLE IF NOT EXISTS `patient_card` (
  `storeId` VARCHAR(32) NOT NULL,
  `cardNo` VARCHAR(12) NOT NULL,
  `name` VARCHAR(40) NOT NULL,
  `kana` VARCHAR(60) NOT NULL DEFAULT '',
  PRIMARY KEY (`storeId`, `cardNo`),
  CONSTRAINT `fk_patient_card_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 紹介元（業者）。専用の QR（/stores?ref=code）から来た初診は、初回カルテのきっかけが「業者紹介」、内訳がこの名前になる
CREATE TABLE IF NOT EXISTS `referral` (
  `id` VARCHAR(32) NOT NULL,
  `code` VARCHAR(16) NOT NULL,
  `name` VARCHAR(40) NOT NULL,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `kind` VARCHAR(10) NOT NULL DEFAULT 'partner',
  `trig` VARCHAR(30) NOT NULL DEFAULT '',
  `stores` TEXT NULL, -- 媒体を使う店舗（店舗コードを , で区切る）。その店舗の予約ページへ直接の URL・QR ができる
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `referral_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- WEB 予約の URL・QR（集客経路）とキャンペーン。1 行＝1 つの URL（route = 'c:<code>'。古い形：'card'＝紹介カード、'ref:<referral.code>'＝紹介元の QR）。stores が空＝全店
CREATE TABLE IF NOT EXISTS `campaign` (
  `id` VARCHAR(32) NOT NULL,
  `route` VARCHAR(30) NOT NULL,
  `name` VARCHAR(60) NOT NULL,
  `description` TEXT NULL,
  `showInsurance` TINYINT(1) NOT NULL DEFAULT 1,
  `presetKind` VARCHAR(10) NOT NULL DEFAULT '', -- はじめから選んでおく来院区分（NEW・ACCIDENT・RETURN・REVISIT。空＝選ばない）
  `fromDate` CHAR(10) NOT NULL DEFAULT '',
  `toDate` CHAR(10) NOT NULL DEFAULT '',
  `storeMemo` TEXT NULL, -- 店舗向けメモ（会計の注意など。患者様には出さない）
  `stores` TEXT NULL,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `code` VARCHAR(16) NULL, -- キャンペーン専用の URL の印（route = 'c:<code>'。/stores?c=…・/s/店舗?c=…）
  `trig` VARCHAR(30) NOT NULL DEFAULT '', -- URL から来た初診の新患継続率のきっかけ（内訳＝label）
  `label` VARCHAR(60) NOT NULL DEFAULT '', -- URL の名前（例：Instagram 広告（冬）。新患継続率の内訳に入る）
  `trigDetail` VARCHAR(60) NOT NULL DEFAULT '', -- 内訳つきのきっかけ（紹介他事業・キャンペーン・イベント）の内訳。空＝URL の名前が内訳
  `hasContent` TINYINT(1) NOT NULL DEFAULT 1, -- キャンペーンを付けるか（0＝URL だけ。経路の計測用）
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `campaign_code` (`code`),
  KEY `campaign_route` (`route`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- プライバシーポリシーなど、本部が文章を書く共通のページ（k = 'privacy'）
CREATE TABLE IF NOT EXISTS `site_page` (
  `k` VARCHAR(30) NOT NULL,
  `body` MEDIUMTEXT NOT NULL,
  `published` TINYINT(1) NOT NULL DEFAULT 0,
  `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updatedBy` VARCHAR(60) NOT NULL DEFAULT '',
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 特別な営業日（プレオープン・イベントなど）。その日だけこの時間で営業する（sessions は [["10:00","12:30"],...]。受付の最後の時刻まで）
CREATE TABLE IF NOT EXISTS `special_day` (
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `sessions` VARCHAR(200) NOT NULL,
  `memo` VARCHAR(40) NOT NULL DEFAULT '',
  PRIMARY KEY (`storeId`, `date`),
  CONSTRAINT `fk_special_day_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rate_limit` (
  `k` VARCHAR(191) NOT NULL,
  `cnt` INT NOT NULL DEFAULT 0,
  `resetAt` INT NOT NULL,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 初回カルテ集計（予約の自動削除の対象外。消さずに残す）
CREATE TABLE IF NOT EXISTS `karte` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `srcTime` INT NULL,
  `srcBed` INT NULL,
  `auto` TINYINT(1) NOT NULL DEFAULT 0,
  `edited` TINYINT(1) NOT NULL DEFAULT 0,
  `karteNo` VARCHAR(20) NOT NULL DEFAULT '',
  `kind` VARCHAR(10) NOT NULL DEFAULT 'NEW',
  `trig` VARCHAR(30) NOT NULL DEFAULT '',
  `trigDetail` VARCHAR(60) NOT NULL DEFAULT '',
  `name` VARCHAR(40) NOT NULL DEFAULT '',
  `nameOk` TINYINT(1) NOT NULL DEFAULT 0,
  `surnameLen` TINYINT NULL, -- 名字の文字数（氏名は空白なしで持つ。予約表の「姓 名」や患者一覧から。分からなければ NULL）
  `age` INT NULL,
  `sex` VARCHAR(2) NOT NULL DEFAULT '',
  `symptomCat` VARCHAR(20) NOT NULL DEFAULT '',
  `symptom` VARCHAR(100) NOT NULL DEFAULT '',
  `staff` VARCHAR(30) NOT NULL DEFAULT '',
  `treatment` VARCHAR(10) NOT NULL DEFAULT '',
  `visits` TEXT NOT NULL,
  `stopped` TINYINT(1) NOT NULL DEFAULT 0,
  `transferred` TINYINT(1) NOT NULL DEFAULT 0,
  `survey` TINYINT(1) NOT NULL DEFAULT 0,
  `accidentDate` CHAR(10) NULL,                    -- 新自：事故日
  `accidentNote` VARCHAR(200) NOT NULL DEFAULT '', -- 新自：事故内容
  `weeklyPlan` TINYINT NULL,  -- 新自・新三の週の通院予定（1〜5 回）
  `accidentStatus` VARCHAR(10) NOT NULL DEFAULT '', -- 新自・新三の 2ヶ月経過の状態（''＝未選択・CONT＝継続・STOP＝中止・END＝終了）
  `accidentStatusAt` DATETIME NULL,
  `unclaimedReason` VARCHAR(200) NOT NULL DEFAULT '', -- 自賠の未請求者リストの理由（店舗が入れる）
  `unclaimedExcluded` TINYINT(1) NOT NULL DEFAULT 0,   -- 1＝未請求者リストから除く（請求不要・番号違いなど）
  `notifiedAt` DATETIME NULL,                      -- 新自の通知（メール）を送った日時
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `karte_src` (`storeId`, `date`, `srcTime`, `srcBed`),
  KEY `karte_store_date` (`storeId`, `date`),
  CONSTRAINT `fk_karte_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- カルテ集計の選択肢（きっかけ・他事業紹介・キャンペーン・症状カテゴリー・再来アクション）
CREATE TABLE IF NOT EXISTS `karte_option` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `category` VARCHAR(40) NOT NULL,
  `label` VARCHAR(60) NOT NULL,
  `sortOrder` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `karte_option_cat` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 新自（交通事故）が来院したときのメールの送り先（area が空＝全店、エリア名＝そのエリアの店舗だけ）
CREATE TABLE IF NOT EXISTS `jibai_notify` (
  `id` VARCHAR(32) NOT NULL,
  `area` VARCHAR(30) NOT NULL DEFAULT '',
  `email` VARCHAR(200) NOT NULL,
  `label` VARCHAR(30) NOT NULL DEFAULT '',
  `sortOrder` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 新自の通知を受ける LINE（個人・グループ）。本部が出した 6 桁の番号を公式アカウントに送ると targetId が入る
CREATE TABLE IF NOT EXISTS `line_target` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 本部の集計のエリア（storeCodes は店舗コードをカンマ区切り）
CREATE TABLE IF NOT EXISTS `area` (
  `id` VARCHAR(32) NOT NULL,
  `name` VARCHAR(30) NOT NULL,
  `storeCodes` TEXT NOT NULL,
  `sortOrder` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 操作の記録（誰が・いつ・何をしたか。患者の氏名などは残さない）
CREATE TABLE IF NOT EXISTS `audit_log` (
  `id` BIGINT NOT NULL AUTO_INCREMENT,
  `at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `accountId` VARCHAR(32) NOT NULL DEFAULT '',
  `actor` VARCHAR(60) NOT NULL DEFAULT '',
  `storeCode` VARCHAR(20) NOT NULL DEFAULT '',
  `action` VARCHAR(60) NOT NULL DEFAULT '',
  `detail` VARCHAR(120) NOT NULL DEFAULT '',
  `status` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `audit_at` (`at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 窓口集計（日ごとの入力・月の欄と経理確認・返戻・物販の商品）
CREATE TABLE IF NOT EXISTS `madoguchi_day` (
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `vals` TEXT NOT NULL,
  `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`storeId`, `date`),
  CONSTRAINT `fk_madoguchi_day_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `madoguchi_month` (
  `storeId` VARCHAR(32) NOT NULL,
  `ym` CHAR(7) NOT NULL,
  `target` INT NULL,
  `extra` TEXT NULL,
  `memo` TEXT NULL,
  `goods` TEXT NULL,
  `stockStart` TEXT NULL,
  `editedAt` DATETIME NULL,
  `checkedAt` DATETIME NULL,
  `checkedBy` VARCHAR(60) NOT NULL DEFAULT '',
  PRIMARY KEY (`storeId`, `ym`),
  CONSTRAINT `fk_madoguchi_month_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `madoguchi_henrei` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `ym` CHAR(7) NOT NULL,
  `special` TINYINT(1) NOT NULL DEFAULT 0,
  `treatYm` VARCHAR(20) NOT NULL DEFAULT '',
  `claimMonth` VARCHAR(20) NOT NULL DEFAULT '',
  `patient` VARCHAR(40) NOT NULL DEFAULT '',
  `relation` VARCHAR(10) NOT NULL DEFAULT '',
  `insurer` VARCHAR(60) NOT NULL DEFAULT '',
  `insurerCode` VARCHAR(20) NOT NULL DEFAULT '',
  `amount` INT NULL,
  `reamount` INT NULL,
  `place` VARCHAR(60) NOT NULL DEFAULT '',
  `action` VARCHAR(20) NOT NULL DEFAULT '',
  `reason` VARCHAR(100) NOT NULL DEFAULT '',
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `madoguchi_henrei_store_ym` (`storeId`, `ym`),
  CONSTRAINT `fk_madoguchi_henrei_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `goods_item` (
  `id` VARCHAR(32) NOT NULL,
  `name` VARCHAR(40) NOT NULL,
  `price` INT NOT NULL DEFAULT 0,
  `cost` INT NOT NULL DEFAULT 0,
  `sortOrder` INT NOT NULL DEFAULT 0,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 離反者リスト・2 週間フォロー・予約表を消す前に残す来院の記録
CREATE TABLE IF NOT EXISTS `visit_archive` (
  `id` BIGINT NOT NULL AUTO_INCREMENT,
  `storeId` VARCHAR(32) NOT NULL,
  `date` CHAR(10) NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `staff` VARCHAR(30) NOT NULL DEFAULT '',
  `cardNo` VARCHAR(20) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `visit_archive_store_date` (`storeId`, `date`),
  CONSTRAINT `fk_visit_archive_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `churn` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `churnDate` CHAR(10) NOT NULL,
  `patientKey` VARCHAR(60) NOT NULL DEFAULT '',
  `lastVisit` CHAR(10) NULL,
  `cardNo` VARCHAR(20) NOT NULL DEFAULT '',
  `name` VARCHAR(40) NOT NULL DEFAULT '',
  `sex` VARCHAR(2) NOT NULL DEFAULT '',
  `age` INT NULL,
  `kind` VARCHAR(10) NOT NULL DEFAULT '',
  `visits` VARCHAR(10) NOT NULL DEFAULT '',
  `staff` VARCHAR(30) NOT NULL DEFAULT '',
  `symptom` VARCHAR(100) NOT NULL DEFAULT '',
  `treatment` VARCHAR(10) NOT NULL DEFAULT '',
  `manage` VARCHAR(10) NOT NULL DEFAULT '',
  `reason` VARCHAR(200) NOT NULL DEFAULT '',
  `source` VARCHAR(10) NOT NULL DEFAULT 'auto',
  `edited` TINYINT(1) NOT NULL DEFAULT 0,
  `dismissed` TINYINT(1) NOT NULL DEFAULT 0,  -- 1＝「離反ではない（まだ通院中など）」にした行（数えない）
  `bookedDate` CHAR(10) NULL,  -- 次の予約がある方は離反から外す（その予約日。来院しないまま過ぎたら戻す）
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `churn_store_date` (`storeId`, `churnDate`),
  CONSTRAINT `fk_churn_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `follow` (
  `id` VARCHAR(32) NOT NULL,
  `storeId` VARCHAR(32) NOT NULL,
  `listDate` CHAR(10) NOT NULL,
  `patientKey` VARCHAR(60) NOT NULL,
  `lastVisit` CHAR(10) NOT NULL,
  `cardNo` VARCHAR(20) NOT NULL DEFAULT '',
  `name` VARCHAR(40) NOT NULL DEFAULT '',
  `staff` VARCHAR(30) NOT NULL DEFAULT '',
  `contactedAt` CHAR(10) NULL,
  `nextText` VARCHAR(40) NOT NULL DEFAULT '',
  `noBooking` TINYINT(1) NOT NULL DEFAULT 0,
  `note` VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `follow_store_day_patient` (`storeId`, `listDate`, `patientKey`),
  CONSTRAINT `fk_follow_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 集計API のキー（統合ダッシュボードなど。キーそのものは残さず SHA-256 のハッシュだけ。prefix は見分け用の先頭の数文字）
CREATE TABLE IF NOT EXISTS `api_key` (
  `id` VARCHAR(32) NOT NULL,
  `name` VARCHAR(40) NOT NULL,
  `keyHash` CHAR(64) NOT NULL,
  `prefix` VARCHAR(12) NOT NULL DEFAULT '',
  `allowedIps` VARCHAR(500) NOT NULL DEFAULT '',  -- 許可する接続元 IP（カンマ区切り。空＝制限なし）
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `lastUsedAt` DATETIME NULL,
  `lastIp` VARCHAR(45) NOT NULL DEFAULT '',
  `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `createdBy` VARCHAR(60) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `api_key_hash` (`keyHash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 交通事故の相談 LINE のバナーが押された回数（日・ページ別。page：stores＝店舗えらびページ／store＝各店舗の予約ページ。個人の情報は残さない）
CREATE TABLE IF NOT EXISTS `line_click` (
  `date` CHAR(10) NOT NULL,
  `page` VARCHAR(10) NOT NULL,
  `storeCode` VARCHAR(20) NOT NULL DEFAULT '',
  `n` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`date`, `page`, `storeCode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 交通事故患者様の終了報告（店舗が入れて申請。本部・管轄MG が月・年ごとに見る。months＝1〜12ヶ月目の施術内容の JSON）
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- マーケ：店舗ごと・月ごとの広告費の配分（本部・管轄MG が入れる）
CREATE TABLE IF NOT EXISTS `marke_budget` (
  `storeId` VARCHAR(32) NOT NULL,
  `ym` CHAR(7) NOT NULL,
  `amount` DECIMAL(10,1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`storeId`, `ym`),
  CONSTRAINT `fk_marke_budget_store` FOREIGN KEY (`storeId`) REFERENCES `store` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 個人情報の出力・表示の記録（だれが・いつ・何を・何件）
CREATE TABLE IF NOT EXISTS `access_log` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 出力の確認（パスワードを入れ直した人にだけ、1 回かぎり・5 分の出力の許可と、ファイルのパスワード）
CREATE TABLE IF NOT EXISTS `export_ticket` (
  `token` CHAR(32) NOT NULL,
  `accountId` VARCHAR(32) NOT NULL,
  `path` VARCHAR(120) NOT NULL,
  `filePw` VARCHAR(40) NOT NULL,
  `fullPhone` TINYINT(1) NOT NULL DEFAULT 0,
  `used` TINYINT(1) NOT NULL DEFAULT 0,
  `createdAt` DATETIME NOT NULL,
  PRIMARY KEY (`token`),
  KEY `idx_ticket_created` (`createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
