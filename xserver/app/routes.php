<?php
// URL → 処理の対応表と振り分け
declare(strict_types=1);

require_once __DIR__ . '/handlers/public.php';
require_once __DIR__ . '/handlers/admin.php';
require_once __DIR__ . '/handlers/hq.php';
require_once __DIR__ . '/handlers/misc.php';
require_once __DIR__ . '/handlers/jibai.php';
require_once __DIR__ . '/handlers/karte.php';
require_once __DIR__ . '/handlers/accounts.php';
require_once __DIR__ . '/handlers/madoguchi.php';
require_once __DIR__ . '/handlers/churn.php';
require_once __DIR__ . '/handlers/closure.php';
require_once __DIR__ . '/handlers/report.php';
require_once __DIR__ . '/handlers/stats.php';
require_once __DIR__ . '/handlers/accidentend.php';
require_once __DIR__ . '/handlers/marke.php';
require_once __DIR__ . '/handlers/security.php';
require_once __DIR__ . '/handlers/backup.php';

/** @return array<int, array{0:string,1:string,2:callable}> [メソッド, 正規表現, 関数] */
function route_table(): array
{
    return [
        // 顧客向け
        ['GET', '#^/api/public/([^/]+)/store$#', 'pub_store'],
        ['GET', '#^/api/public/([^/]+)/week$#', 'pub_week'],
        ['GET', '#^/api/public/([^/]+)/slots$#', 'pub_slots'],
        ['GET', '#^/api/public/([^/]+)/calendar$#', 'pub_calendar'],
        ['POST', '#^/api/public/([^/]+)/reserve$#', 'pub_reserve'],
        ['POST', '#^/api/public/([^/]+)/reserve-group$#', 'pub_reserve_group'],
        ['GET', '#^/api/public-reservation/([0-9a-f]{32})$#', 'pub_reservation_view'],
        ['GET', '#^/api/public-stores$#', 'pub_stores'],
        ['POST', '#^/api/public/line-click$#', 'pub_line_click'],
        ['GET', '#^/api/public-privacy$#', 'pub_privacy'],
        // ログイン
        ['POST', '#^/api/admin/login$#', 'adm_login'],
        ['POST', '#^/api/admin/logout$#', 'adm_logout'],
        ['POST', '#^/api/admin/switch$#', 'adm_switch'],
        ['GET', '#^/api/admin/me$#', 'adm_me'],
        // 予約表
        ['GET', '#^/api/admin/day$#', 'adm_day'],
        ['PUT', '#^/api/admin/cells$#', 'adm_cells_put'],
        ['GET', '#^/api/admin/web-new$#', 'adm_web_new_get'],
        ['PUT', '#^/api/admin/cell-menus$#', 'adm_cell_menus_put'],
        ['GET', '#^/api/admin/move-slots$#', 'adm_move_slots'],
        ['PUT', '#^/api/admin/cell-staff$#', 'adm_cell_staff_put'],
        ['GET', '#^/api/admin/staff-counts$#', 'adm_staff_counts'],
        ['GET', '#^/api/admin/patients$#', 'adm_patients_get'],
        ['POST', '#^/api/admin/patients$#', 'adm_patients_post'],
        ['GET', '#^/api/admin/patients/lookup$#', 'adm_patients_lookup'],
        ['GET', '#^/api/admin/cell-log$#', 'adm_cell_log_get'],
        ['PUT', '#^/api/admin/days$#', 'adm_days_put'],
        ['PUT', '#^/api/admin/visit$#', 'adm_visit_put'],
        ['POST', '#^/api/admin/cancel$#', 'adm_cancel_post'],
        ['DELETE', '#^/api/admin/cancel$#', 'adm_cancel_delete'],
        ['GET', '#^/api/admin/hq/history$#', 'hq_history_get'],
        ['GET', '#^/api/admin/hq/history/export$#', 'hq_history_export'],
        ['PATCH', '#^/api/admin/cancel$#', 'adm_cancel_patch'],
        // ログ
        ['GET', '#^/api/admin/reservations$#', 'adm_reservations_get'],
        ['DELETE', '#^/api/admin/reservations$#', 'adm_reservations_delete'],
        ['GET', '#^/api/admin/reservations/export$#', 'adm_reservations_export'],
        // カレンダー・シフト・スタッフ
        ['GET', '#^/api/admin/calendar$#', 'adm_calendar_get'],
        ['GET', '#^/api/admin/shifts$#', 'adm_shifts_get'],
        ['PUT', '#^/api/admin/shifts$#', 'adm_shifts_put'],
        ['PUT', '#^/api/admin/help-in$#', 'adm_help_in_put'],
        ['POST', '#^/api/admin/move$#', 'adm_move_post'],
        ['POST', '#^/api/admin/blocks$#', 'adm_block_post'],
        ['POST', '#^/api/admin/blocks/cells$#', 'adm_block_cells_post'],
        ['GET', '#^/api/admin/karte$#', 'karte_get'],
        ['GET', '#^/api/admin/karte/export$#', 'karte_export'],
        ['POST', '#^/api/admin/karte$#', 'karte_post'],
        ['PATCH', '#^/api/admin/karte$#', 'karte_patch'],
        ['DELETE', '#^/api/admin/karte$#', 'karte_delete'],
        ['POST', '#^/api/admin/karte/import$#', 'karte_import'],
        ['GET', '#^/api/admin/hq/karte$#', 'hq_karte_get'],
        ['GET', '#^/api/admin/hq/karte/options$#', 'hq_karte_options_get'],
        ['PUT', '#^/api/admin/hq/karte/options$#', 'hq_karte_options_put'],
        ['PUT', '#^/api/admin/hq/areas$#', 'hq_areas_put'],
        ['GET', '#^/api/admin/hq/accounts$#', 'hq_accounts_get'],
        ['POST', '#^/api/admin/hq/accounts$#', 'hq_accounts_post'],
        ['PUT', '#^/api/admin/hq/accounts$#', 'hq_accounts_put'],
        ['GET', '#^/api/admin/hq/audit$#', 'hq_audit_get'],
        ['DELETE', '#^/api/admin/blocks$#', 'adm_block_delete'],
        ['POST', '#^/api/admin/staff-members$#', 'adm_staff_post'],
        ['PUT', '#^/api/admin/staff-members$#', 'adm_staff_put'],
        ['DELETE', '#^/api/admin/staff-members$#', 'adm_staff_delete'],
        // 店舗設定
        ['GET', '#^/api/admin/settings$#', 'adm_settings_get'],
        ['PUT', '#^/api/admin/store$#', 'adm_store_put'],
        ['PATCH', '#^/api/admin/store$#', 'adm_store_patch'],
        // 本部
        ['GET', '#^/api/admin/hq$#', 'hq_get'],
        ['PUT', '#^/api/admin/hq/settings$#', 'hq_settings_put'],
        ['POST', '#^/api/admin/hq/stores$#', 'hq_stores_post'],
        ['PUT', '#^/api/admin/hq/stores$#', 'hq_stores_put'],
        ['PUT', '#^/api/admin/hq/stores-page$#', 'hq_stores_page_put'],
        ['GET', '#^/api/admin/hq/web-stop$#', 'hq_web_stop_get'],
        ['PUT', '#^/api/admin/hq/web-stop$#', 'hq_web_stop_put'],
        ['GET', '#^/api/admin/hq/jibai-notify$#', 'hq_jibai_notify_get'],
        ['PUT', '#^/api/admin/hq/jibai-notify$#', 'hq_jibai_notify_put'],
        ['POST', '#^/api/admin/hq/jibai-notify/test$#', 'hq_jibai_notify_test'],
        ['PUT', '#^/api/admin/hq/consult-line$#', 'hq_consult_line_put'],
        ['PUT', '#^/api/admin/hq/notify-name$#', 'hq_notify_name_put'],
        ['GET', '#^/api/admin/hq/line$#', 'hq_line_get'],
        ['PUT', '#^/api/admin/hq/line$#', 'hq_line_put'],
        ['POST', '#^/api/admin/hq/line/targets$#', 'hq_line_target_post'],
        ['PUT', '#^/api/admin/hq/line/targets$#', 'hq_line_target_put'],
        ['POST', '#^/api/admin/hq/line/test$#', 'hq_line_test'],
        ['POST', '#^/api/line/webhook$#', 'line_webhook'],
        ['GET', '#^/api/admin/special-days$#', 'adm_special_days_get'],
        ['PUT', '#^/api/admin/cell-phone$#', 'adm_cell_phone_put'],
        ['POST', '#^/api/admin/export-ticket$#', 'sec_export_ticket'],
        ['GET', '#^/api/admin/hq/backup$#', 'bk_get'],
        ['PUT', '#^/api/admin/hq/backup$#', 'bk_put'],
        ['POST', '#^/api/admin/hq/backup/run$#', 'bk_run'],
        ['POST', '#^/api/admin/hq/backup/download$#', 'bk_download'],
        ['GET', '#^/api/admin/phone-reveal$#', 'sec_phone_reveal'],
        ['GET', '#^/api/admin/hq/access-log$#', 'sec_access_log'],
        ['GET', '#^/api/admin/find$#', 'adm_find_get'],
        ['PUT', '#^/api/admin/special-days$#', 'adm_special_days_put'],
        ['DELETE', '#^/api/admin/special-days$#', 'adm_special_days_delete'],
        ['GET', '#^/api/admin/hq/referrals$#', 'hq_referrals_get'],
        ['PUT', '#^/api/admin/hq/referrals$#', 'hq_referrals_put'],
        ['GET', '#^/api/admin/hq/referrals/export$#', 'hq_referrals_export'],
        ['GET', '#^/api/admin/hq/campaigns$#', 'hq_campaigns_get'],
        ['GET', '#^/api/admin/hq/accidents$#', 'hq_accidents'],
        ['GET', '#^/api/admin/marke/daily$#', 'marke_daily'],
        ['PUT', '#^/api/admin/marke/budget$#', 'marke_budget_put'],
        ['GET', '#^/api/admin/marke/trig$#', 'marke_trig'],
        ['GET', '#^/api/admin/marke/urls$#', 'marke_urls'],
        ['PUT', '#^/api/admin/accidents/plan$#', 'accidents_plan_put'],
        ['GET', '#^/api/admin/accidents/two-months$#', 'accidents_two_months'],
        ['GET', '#^/api/admin/accident-ends$#', 'ae_get'],
        ['POST', '#^/api/admin/accident-ends$#', 'ae_post'],
        ['DELETE', '#^/api/admin/accident-ends$#', 'ae_delete'],
        ['GET', '#^/api/admin/accident-ends/export$#', 'ae_export'],
        ['PUT', '#^/api/admin/accidents/status$#', 'accidents_status_put'],
        // 集計API のキー（本部・アカウント管理の権限がある人）
        ['GET', '#^/api/admin/hq/setup-check$#', 'hq_setup_check'],
        ['GET', '#^/api/admin/hq/line-clicks$#', 'hq_line_clicks'],
        ['GET', '#^/api/admin/hq/api-keys$#', 'hq_api_keys_get'],
        ['POST', '#^/api/admin/hq/api-keys$#', 'hq_api_keys_post'],
        ['PUT', '#^/api/admin/hq/api-keys$#', 'hq_api_keys_put'],
        ['DELETE', '#^/api/admin/hq/api-keys$#', 'hq_api_keys_delete'],
        // 集計API（統合ダッシュボード用・読み取り専用。API キーで認証）
        ['GET', '#^/api/stats/meta$#', 'stats_meta'],
        ['GET', '#^/api/stats/daily$#', 'stats_daily'],
        ['GET', '#^/api/stats/monthly$#', 'stats_monthly'],
        ['GET', '#^/api/stats/retention$#', 'stats_retention'],
        ['GET', '#^/api/stats/churn$#', 'stats_churn'],
        ['GET', '#^/api/stats/staff$#', 'stats_staff'],
        ['GET', '#^/api/admin/hq/accidents/export$#', 'hq_accidents_export'],
        ['GET', '#^/api/admin/hq/campaigns/export$#', 'hq_campaigns_export'],
        ['PUT', '#^/api/admin/hq/campaigns$#', 'hq_campaigns_put'],
        ['DELETE', '#^/api/admin/hq/campaigns$#', 'hq_campaigns_delete'],
        ['PUT', '#^/api/admin/hq/insurance$#', 'hq_insurance_put'],
        ['GET', '#^/api/admin/story-theme$#', 'adm_story_theme_get'],
        ['GET', '#^/api/admin/story-url$#', 'adm_story_url'],
        ['PUT', '#^/api/admin/story-theme$#', 'adm_story_theme_put'],
        ['GET', '#^/api/admin/special-bulk$#', 'hq_special_bulk_get'],
        ['PUT', '#^/api/admin/special-bulk$#', 'hq_special_bulk_put'],
        ['DELETE', '#^/api/admin/special-bulk$#', 'hq_special_bulk_delete'],
        ['GET', '#^/api/admin/media-urls$#', 'adm_media_urls'],
        ['GET', '#^/api/admin/madoguchi$#', 'mado_get'],
        ['PUT', '#^/api/admin/madoguchi/day$#', 'mado_day_put'],
        ['PUT', '#^/api/admin/madoguchi/month$#', 'mado_month_put'],
        ['PUT', '#^/api/admin/madoguchi/henrei$#', 'mado_henrei_put'],
        ['POST', '#^/api/admin/madoguchi/import$#', 'mado_import'],
        ['DELETE', '#^/api/admin/madoguchi/henrei$#', 'mado_henrei_delete'],
        ['GET', '#^/api/admin/madoguchi/export$#', 'mado_export'],
        ['GET', '#^/api/admin/acct/madoguchi$#', 'acct_mado_get'],
        ['PUT', '#^/api/admin/acct/madoguchi/check$#', 'acct_mado_check'],
        ['PUT', '#^/api/admin/acct/madoguchi/target$#', 'acct_mado_target'],
        ['GET', '#^/api/admin/acct/madoguchi/export$#', 'acct_mado_export'],
        ['GET', '#^/api/admin/churn$#', 'churn_get'],
        ['POST', '#^/api/admin/churn$#', 'churn_post'],
        ['PATCH', '#^/api/admin/churn$#', 'churn_patch'],
        ['DELETE', '#^/api/admin/churn$#', 'churn_delete'],
        ['POST', '#^/api/admin/churn/import$#', 'churn_import'],
        ['GET', '#^/api/admin/churn/export$#', 'churn_export'],
        ['GET', '#^/api/admin/churn/lookup$#', 'churn_lookup'],
        ['GET', '#^/api/admin/hq/card-rate$#', 'churn_card_rate'],
        ['GET', '#^/api/admin/follow$#', 'follow_get'],
        ['PATCH', '#^/api/admin/follow$#', 'follow_patch'],
        ['GET', '#^/api/admin/staffing$#', 'staffing_get'],
        ['PUT', '#^/api/admin/staffing/std$#', 'staffing_std_put'],
        ['GET', '#^/api/admin/hq/goods$#', 'hq_goods_get'],
        ['PUT', '#^/api/admin/hq/goods$#', 'hq_goods_put'],
        ['GET', '#^/api/admin/hq/privacy$#', 'hq_privacy_get'],
        ['PUT', '#^/api/admin/hq/privacy$#', 'hq_privacy_put'],
        ['GET', '#^/api/admin/hq/overview$#', 'hq_overview'],
        // 臨時休業をまとめて入れる（本部・管轄MG）と、店舗への通知
        ['POST', '#^/api/admin/kind-blocks$#', 'adm_kind_block_post'],
        ['GET', '#^/api/admin/block-suggestions$#', 'adm_block_suggest_get'],
        ['POST', '#^/api/admin/block-suggestions$#', 'adm_block_suggest_post'],
        ['DELETE', '#^/api/admin/kind-blocks$#', 'adm_kind_block_delete'],
        // 日報
        ['GET', '#^/api/admin/report$#', 'report_get'],
        ['PUT', '#^/api/admin/report/value$#', 'report_value_put'],
        ['GET', '#^/api/admin/hq/report-items$#', 'hq_report_items_get'],
        ['PUT', '#^/api/admin/hq/report-items$#', 'hq_report_items_put'],
        ['GET', '#^/api/admin/report/targets$#', 'report_targets_get'],
        ['PUT', '#^/api/admin/report/targets$#', 'report_target_put'],
        ['GET', '#^/api/admin/closures$#', 'closure_get'],
        ['PUT', '#^/api/admin/closures$#', 'closure_put'],
        ['GET', '#^/api/admin/closures/notices$#', 'closure_notices'],
        ['PUT', '#^/api/admin/closures/ack$#', 'closure_ack'],
        // 自賠責請求の速報集計
        ['GET', '#^/api/admin/jibai$#', 'jibai_get'],
        ['GET', '#^/api/admin/jibai/unclaimed$#', 'jibai_unclaimed_get'],
        ['PUT', '#^/api/admin/jibai/unclaimed$#', 'jibai_unclaimed_put'],
        ['PUT', '#^/api/admin/jibai/claims$#', 'jibai_claims_put'],
        ['DELETE', '#^/api/admin/jibai/claims$#', 'jibai_claims_delete'],
        ['POST', '#^/api/admin/jibai/submit$#', 'jibai_submit'],
        ['PUT', '#^/api/admin/jibai/verify$#', 'jibai_verify'],
        ['GET', '#^/api/admin/hq/jibai$#', 'hq_jibai'],
        ['POST', '#^/api/admin/hq/jibai/submit-empty$#', 'hq_jibai_submit_empty'],
        ['PUT', '#^/api/admin/hq/jibai/settings$#', 'hq_jibai_settings_put'],
        // 自動削除・初期設定
        ['GET', '#^/api/cron/cleanup$#', 'cron_cleanup'],
        ['GET', '#^/install$#', 'install_page'],
    ];
}

/** API を振り分ける。該当なしなら false */
function dispatch(string $method, string $path): bool
{
    foreach (route_table() as [$m, $re, $fn]) {
        if ($m !== $method || !preg_match($re, $path, $mm)) continue;
        try {
            audit_register($fn, $method);
            $fn($mm);
        } catch (HttpError $e) {
            Http::error($e->getMessage(), $e->status);
        } catch (Throwable $e) {
            error_log('[api] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            Http::error(Config::str('APP_ENV') === 'development' ? $e->getMessage() : 'サーバーでエラーが発生しました', 500);
        }
        return true;
    }
    return false;
}
