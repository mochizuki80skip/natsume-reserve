<?php
declare(strict_types=1);

/**
 * 患者一覧（レセコンから取り込んだ診察券番号とお名前）は、フルネームを残さない（依頼者の決定 2026-12-12）。
 * 残すのは「カルテNo＋名字」。同じ店舗に同じ名字の方が 2 人以上いるときだけ、名前の頭文字も残す（「見本 花」）。
 * フリガナも同じ形（「ミホン」「ミホン ハ」）。
 */
final class PatientList
{
    /**
     * @param array<int, array{0:string,1:string,2:string}> $rows [カルテNo, 氏名, フリガナ]
     * @return array<int, array{0:string,1:string,2:string}> [カルテNo, 名字（＋頭文字）, フリガナの名字（＋頭文字）]
     */
    public static function reduce(array $rows): array
    {
        $parts = [];
        $count = [];
        foreach ($rows as $i => [$no, $name, $kana]) {
            [$sur, $given] = self::split((string)$name);
            [$ksur, $kgiven] = self::split(mb_convert_kana((string)$kana, 'KVC', 'UTF-8'));
            $parts[$i] = [$sur, $given, $ksur, $kgiven];
            if ($sur !== '') $count[$sur] = ($count[$sur] ?? 0) + 1;
        }
        $out = [];
        foreach ($rows as $i => [$no]) {
            [$sur, $given, $ksur, $kgiven] = $parts[$i];
            $dup = ($count[$sur] ?? 0) >= 2;
            $name = $sur === '' ? '' : ($dup && $given !== '' ? $sur . ' ' . mb_substr($given, 0, 1) : $sur);
            $kana = $ksur === '' ? '' : ($dup && $kgiven !== '' ? $ksur . ' ' . mb_substr($kgiven, 0, 1) : $ksur);
            $out[] = [(string)$no, $name, $kana];
        }
        return $out;
    }

    /** 「姓 名」→ [姓, 名]。空白がなければ名字の見当で分ける（分からなければ全部を名字とせず、Text::surname の形） */
    public static function split(string $name): array
    {
        $n = trim(preg_replace('/[\s\x{3000}]+/u', ' ', $name) ?? '');
        if ($n === '') return ['', ''];
        if (str_contains($n, ' ')) { $p = explode(' ', $n, 2); return [$p[0], str_replace(' ', '', $p[1])]; }
        $len = Karte::guessSurnameLen($n);
        if ($len !== null && $len < mb_strlen($n)) return [mb_substr($n, 0, $len), mb_substr($n, $len)];
        $sur = Text::surname($n);
        $sur = str_replace('●', '', $sur);
        return [$sur, mb_substr($n, mb_strlen($sur))];
    }

    /** 患者一覧の短い形（「見本」「見本 花」）が、予約表などのお名前（「見本 花子」「見本花子」）に当たるか */
    public static function matches(string $short, string $name): bool
    {
        $s = trim($short);
        if ($s === '') return false;
        [$sur, $ini] = str_contains($s, ' ') ? explode(' ', $s, 2) : [$s, ''];
        $flat = str_replace([' ', '　'], '', trim($name));
        if (!str_starts_with($flat, $sur) || mb_strlen($flat) <= mb_strlen($sur) && $ini !== '') return false;
        return $ini === '' || mb_substr($flat, mb_strlen($sur), 1) === $ini;
    }
}
