<?php
declare(strict_types=1);

/**
 * 画面に出す患者様のお名前（フルネームは出さない。依頼者の決定 2026-12）。
 * 形：カルテNo があれば「1600 見本」、なければ WEB の予約番号で「見本 W-4821」、どちらもなければ「見本」。
 * 最終的にはカルテNo だけにする予定（そのときはここだけ直せば全部の画面がそろう）。
 * データベースにはフルネームを残しているため、数え方（新患継続率・回数など）は変わらない。
 */
final class Pii
{
    /** 店舗ごとの「詰めた氏名 → カルテNo」（患者一覧から。同じ氏名が 2 人以上いるときは使わない） */
    private static array $cards = [];

    /** 患者一覧からカルテNo を探す（見つからない・同じ氏名が 2 人以上なら ''） */
    public static function cardOf(string $storeId, string $name): string
    {
        $flat = Text::normalizeName(Karte::karteName($name));
        if ($flat === '') return '';
        if (!isset(self::$cards[$storeId])) {
            $map = [];
            foreach (Db::all('SELECT cardNo, name FROM patient_card WHERE storeId = ?', [$storeId]) as $p) {
                $k = Text::normalizeName(Karte::karteName((string)$p['name']));
                $map[$k] = isset($map[$k]) && $map[$k] !== (string)$p['cardNo'] ? '' : (string)$p['cardNo'];
            }
            self::$cards[$storeId] = $map;
        }
        return self::$cards[$storeId][$flat] ?? '';
    }

    /** カルテNo の見せ方（頭の 0 は外す。数字でなければそのまま） */
    public static function cardText(?string $cardNo): string
    {
        $c = trim(mb_convert_kana((string)$cardNo, 'n', 'UTF-8'));
        if ($c === '') return '';
        return preg_match('/^0*(\d+)([a-z]?)$/i', $c, $m) ? ($m[1] === '' ? '0' : $m[1]) . $m[2] : $c;
    }

    /** 患者様のお名前 → 「カルテNo 姓」「姓 W-予約番号」「姓」 */
    public static function label(string $storeId, ?string $name, ?string $cardNo = null, ?string $resNo = null): string
    {
        $n = trim((string)$name);
        $card = self::cardText($cardNo);
        if ($card === '' && $n !== '') $card = self::cardText(self::cardOf($storeId, $n));
        $sur = $n === '' ? '' : Text::surname(Karte::nameOfText($n));
        if ($card !== '') return trim($card . ' ' . $sur);
        $no = PublicApi::resNoText($resNo);
        return trim($sur . ($no !== '' ? ' ' . $no : ''));
    }

    /**
     * 予約表のセルの文字（「見本 太郎（初診）様6」）→「1600 見本（初診）様6」。
     * 2 枠目（上記初診対応など）・お名前でない文字（休み・ミーティングなど）はそのまま。頭にカルテNo が書いてあればそれを使う
     */
    public static function cellLabel(string $storeId, ?string $text, ?string $cardNo = null, ?string $resNo = null): string
    {
        $t = trim((string)$text);
        if ($t === '' || Text::isContinuationText($t) || !Availability::isPatientText($t)) return $t;
        $lead = Karte::leadingCardNo($t);
        if ($lead !== '') { $cardNo = $cardNo ?: $lead; $t = trim(preg_replace('/^[\s\x{3000}]*[0-9０-９]+[\s\x{3000}]*/u', '', $t) ?? $t); }
        if (!preg_match('/^(.*?)((?:（|\(|様|さん|[0-9０-９]{1,3}$).*)$/u', $t, $m) || trim($m[1]) === '') $m = [$t, $t, ''];
        return self::label($storeId, trim($m[1]), $cardNo, $resNo) . $m[2];
    }
}
