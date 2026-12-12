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

    /** 店舗ごとの「詰めたフリガナ（ひらがな） → 名字の読みの文字数」（患者一覧から） */
    private static array $kanaSur = [];

    /** ひらがな・カタカナだけのお名前（空白なし）の名字：患者一覧のフリガナ（「モチヅキ タロウ」）と合えば、その名字の分。合わなければ null */
    public static function kanaSurname(string $storeId, string $name): ?string
    {
        $n = trim($name);
        if (!preg_match('/^[ぁ-んァ-ヶー]+$/u', $n)) return null;
        if (!isset(self::$kanaSur[$storeId])) {
            // 患者一覧のフリガナは「名字（＋名前の頭文字）」だけ（「モチヅキ」「モチヅキ タ」）
            self::$kanaSur[$storeId] = array_values(array_filter(array_map(fn($p) => trim(mb_convert_kana((string)$p['kana'], 'KVC', 'UTF-8')), Db::all("SELECT kana FROM patient_card WHERE storeId = ? AND kana <> ''", [$storeId]))));
        }
        $kk = mb_convert_kana($n, 'KVC', 'UTF-8'); // カタカナにそろえて比べる
        $best = null;
        foreach (self::$kanaSur[$storeId] as $short) {
            if (!PatientList::matches($short, $kk)) continue;
            $sl = mb_strlen(explode(' ', $short)[0]);
            if ($sl < mb_strlen($n) && ($best === null || $sl > $best)) $best = $sl;
        }
        return $best !== null ? mb_substr($n, 0, $best) : null;
    }

    /** カルテNo の見せ方（頭の 0 は外す。数字でなければそのまま） */
    public static function cardText(?string $cardNo): string
    {
        $c = trim(mb_convert_kana((string)$cardNo, 'n', 'UTF-8'));
        if ($c === '') return '';
        return preg_match('/^0*(\d+)([a-z]?)$/i', $c, $m) ? ($m[1] === '' ? '0' : $m[1]) . $m[2] : $c;
    }

    /** 新自・新三・自賠請求の患者様：カルテNo だけ（依頼者の決定 2026-12-12）。無ければ「カルテNo未入力」 */
    public static function karteOnly(?string $karteNo): string
    {
        $c = self::cardText($karteNo);
        return $c !== '' ? 'カルテNo ' . $c : '（カルテNo未入力）';
    }

    /** 患者様のお名前 → 「カルテNo 姓」「姓 W-予約番号」「姓」 */
    public static function label(string $storeId, ?string $name, ?string $cardNo = null, ?string $resNo = null): string
    {
        $n = trim((string)$name);
        $card = self::cardText($cardNo);
        // 患者一覧は名字だけなので、お名前からカルテNo は推測しない（別の方に付けてしまうため）。カルテNo は入力されたものだけ
        // お名前の中の文字（「再来」など）は印として外さない（印は splitCell で分けてある）。様だけ外す
        $plain = trim(Text::dropHonorific($n));
        $sur = $n === '' ? '' : (self::kanaSurname($storeId, $plain) ?? Text::surname($plain));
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
        if (!self::isNameCell($t)) return $t;
        [$lead, $name, $rest] = self::splitCell($t);
        if ($name === '' || preg_match('/^[0-9０-９\s\x{3000}]*$/u', $name)) return $t;
        if ($lead !== '') $cardNo = $cardNo ?: Karte::leadingCardNo($t);
        // セルに書いた電話番号は出さない（予約表に電話番号は出さない決まり）
        $rest = preg_replace('/[\s\x{3000}]*\+?[0-9０-９][0-9０-９\-－‐ー]{8,}[0-9０-９]/u', '', $rest) ?? $rest;
        return self::label($storeId, $name, $cardNo, $resNo) . $rest;
    }

    /** お名前の入ったセルか（空・2 枠目・休みなどの印・カルテNo の数字だけ（打っている途中）は違う） */
    public static function isNameCell(string $t): bool
    {
        return $t !== '' && !Text::isContinuationText($t) && Availability::isPatientText($t) && !preg_match('/^[0-9０-９\s\x{3000}]+$/u', $t);
    }

    /** セルの文字を [頭のカルテNo（空白込み）, お名前, そのあと（（初診）・様・回数・メモ）] に分ける */
    public static function splitCell(string $text): array
    {
        $t = trim($text);
        $lead = '';
        if (preg_match('/^[0-9０-９]{2,8}[\s\x{3000}]*(?=[^\s\x{3000}0-9０-９])/u', $t, $m)) { $lead = $m[0]; $t = mb_substr($t, mb_strlen($m[0])); }
        // お名前のあと：（初診）などの印・様・回数、空白のあとの「初診」「初自」「再来」「新三」などの印（括弧なし）・電話番号
        if (!preg_match('/^(.*?)((?:（|\(|様|さん|[\s\x{3000}]+(?:初診|初自|初|再来|再診|再|新自|新三|自賠|矯正)(?=[\s\x{3000}（(]|$)|[\s\x{3000}]*[0-9０-９\-－]{6,}|[0-9０-９]{1,3}$).*)$/u', $t, $mm) || trim($mm[1]) === '') return [$lead, $t, ''];
        $name = rtrim($mm[1]);
        return [$lead, $name, mb_substr($t, mb_strlen($name))];
    }

    /**
     * 画面（「カルテNo 姓」）で書き足した文字を、フルネームに戻して保存するための文字にする。
     * 例：今のセル「見本 太郎（再来）」・画面「1600 見本（再来）」に「様6」を足した「1600 見本（再来）様6」→「見本 太郎（再来）様6」。
     * 画面の形で始まっていない（別の人の名前に書き換えた）・「見本 次郎」のように別の方の「姓 名」になったときはそのまま
     */
    public static function unmaskCell(string $storeId, string $text, ?string $current, ?string $cardNo = null): string
    {
        $cur = trim((string)$current);
        if ($text === '' || !self::isNameCell($cur)) return $text;
        [$lead, $name, ] = self::splitCell($cur);
        if ($name === '' || preg_match('/^[0-9０-９\s\x{3000}]*$/u', $name)) return $text;
        if ($lead !== '') $cardNo = $cardNo ?: Karte::leadingCardNo($cur);
        foreach (array_unique([self::label($storeId, $name, $cardNo), Text::surname(Karte::nameOfText($name))]) as $p) {
            if ($p === '' || !str_starts_with($text, $p) || str_starts_with($text, $lead . $name)) continue;
            $rest = mb_substr($text, mb_strlen($p));
            // 書き足し：何もなし・（初診）などの印・様・回数・※ など。空白のあとのメモ（「 自賠」など）も書き足し
            // 書き足しでない：姓のすぐあとに文字（「見本一郎」＝打ち直し）・空白のあとが「姓 名」の名前だけ（「見本 次郎」＝別の方）
            if ($rest === '' || preg_match('/^(?:[（(様※＊*・]|さん|さま|[0-9０-９])/u', $rest)) return $lead . $name . $rest;
            if (preg_match('/^[\s\x{3000}]+(.+)$/u', $rest, $g)) {
                if (preg_match('/^[\x{4E00}-\x{9FFF}々ぁ-んァ-ヶー]{1,4}$/u', $g[1]) && !in_array($g[1], ['様', 'さま', 'さん', '初診', '初自', '再来', '再診', '新自', '新三', '自賠', '矯正'], true)) return $text; // 別の方の「姓 名」
                return $lead . $name . $rest;
            }
            return $text;
        }
        return $text;
    }

    /**
     * カルテNo を入れて「1600 見本」の形になった文字を、患者一覧などのフルネームに戻して保存するための文字にする。
     * $fullName：そのカルテNo のフルネーム（分からなければ null でそのまま）
     */
    public static function fromCard(string $storeId, string $text, string $cardNo, ?string $fullName): string
    {
        if ($text === '' || $cardNo === '' || !$fullName) return $text;
        $p = self::label($storeId, $fullName, $cardNo);
        if (!str_starts_with($text, $p)) return $text;
        return $fullName . mb_substr($text, mb_strlen($p));
    }
}
