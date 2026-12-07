<?php
// Excel（.xlsx）にパスワードをかける（「ファイルを開くパスワード」。ECMA-376 Agile 暗号化：AES-256・SHA-512・10 万回）。
// Excel でそのまま開け、パスワードを入れないと中身は読めない。外部のライブラリは使わない
declare(strict_types=1);

final class OfficeCrypto
{
    private const SPIN = 100000;
    private const SEGMENT = 4096;
    private const BLK_VERIFIER_INPUT = "\xfe\xa7\xd2\x76\x3b\x4b\x9e\x79";
    private const BLK_VERIFIER_VALUE = "\xd7\xaa\x0f\x6d\x30\x61\x34\x4e";
    private const BLK_KEY_VALUE = "\x14\x6e\x0b\xe7\xab\xac\xd0\xd6";
    private const BLK_INTEGRITY_KEY = "\x5f\xb2\xad\x01\x0c\xb9\xe1\xf6";
    private const BLK_INTEGRITY_VALUE = "\xa0\x67\x7f\x02\xb2\x2c\x84\x33";

    /** .xlsx のバイト列にパスワードをかけたファイル（OLE 複合ファイル）を返す */
    public static function encryptXlsx(string $xlsx, string $password): string
    {
        $pwSalt = random_bytes(16);
        $keySalt = random_bytes(16);
        $secret = random_bytes(32);

        // パスワードから鍵を作る（SHA-512 を 10 万回）
        $h = hash('sha512', $pwSalt . mb_convert_encoding($password, 'UTF-16LE', 'UTF-8'), true);
        for ($i = 0; $i < self::SPIN; $i++) $h = hash('sha512', pack('V', $i) . $h, true);
        $key = fn(string $blk) => substr(hash('sha512', $h . $blk, true), 0, 32);

        $verifier = random_bytes(16);
        $encVerifierInput = self::aes($verifier, $key(self::BLK_VERIFIER_INPUT), $pwSalt);
        $encVerifierValue = self::aes(hash('sha512', $verifier, true), $key(self::BLK_VERIFIER_VALUE), $pwSalt);
        $encKeyValue = self::aes($secret, $key(self::BLK_KEY_VALUE), $pwSalt);

        // 中身：先頭に元の大きさ（8 バイト）、4096 バイトずつ AES-256-CBC
        $pkg = pack('P', strlen($xlsx));
        $n = 0;
        for ($off = 0; $off < strlen($xlsx); $off += self::SEGMENT) {
            $seg = substr($xlsx, $off, self::SEGMENT);
            if (strlen($seg) % 16) $seg .= str_repeat("\0", 16 - strlen($seg) % 16);
            $iv = substr(hash('sha512', $keySalt . pack('V', $n++), true), 0, 16);
            $pkg .= self::aes($seg, $secret, $iv);
        }

        // 改ざんの確かめ（HMAC）
        $hmacKey = random_bytes(64);
        $hmacValue = hash_hmac('sha512', $pkg, $hmacKey, true);
        $encHmacKey = self::aes($hmacKey, $secret, substr(hash('sha512', $keySalt . self::BLK_INTEGRITY_KEY, true), 0, 16));
        $encHmacValue = self::aes($hmacValue, $secret, substr(hash('sha512', $keySalt . self::BLK_INTEGRITY_VALUE, true), 0, 16));

        $b = 'base64_encode';
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\r\n"
            . '<encryption xmlns="http://schemas.microsoft.com/office/2006/encryption" xmlns:p="http://schemas.microsoft.com/office/2006/keyEncryptor/password" xmlns:c="http://schemas.microsoft.com/office/2006/keyEncryptor/certificate">'
            . '<keyData saltSize="16" blockSize="16" keyBits="256" hashSize="64" cipherAlgorithm="AES" cipherChaining="ChainingModeCBC" hashAlgorithm="SHA512" saltValue="' . $b($keySalt) . '"/>'
            . '<dataIntegrity encryptedHmacKey="' . $b($encHmacKey) . '" encryptedHmacValue="' . $b($encHmacValue) . '"/>'
            . '<keyEncryptors><keyEncryptor uri="http://schemas.microsoft.com/office/2006/keyEncryptor/password">'
            . '<p:encryptedKey spinCount="' . self::SPIN . '" saltSize="16" blockSize="16" keyBits="256" hashSize="64" cipherAlgorithm="AES" cipherChaining="ChainingModeCBC" hashAlgorithm="SHA512" saltValue="' . $b($pwSalt) . '"'
            . ' encryptedVerifierHashInput="' . $b($encVerifierInput) . '" encryptedVerifierHashValue="' . $b($encVerifierValue) . '" encryptedKeyValue="' . $b($encKeyValue) . '"/>'
            . '</keyEncryptor></keyEncryptors></encryption>';
        $info = "\x04\x00\x04\x00\x40\x00\x00\x00" . $xml;

        return self::compoundFile($info, $pkg);
    }

    private static function aes(string $data, string $key, string $iv): string
    {
        $out = openssl_encrypt($data, 'aes-256-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
        if ($out === false) throw new RuntimeException('暗号化に失敗しました');
        return $out;
    }

    // ---------- OLE 複合ファイル（暗号化した Excel の入れ物） ----------

    /** Excel が暗号化したファイルと同じ入れ物（DataSpaces＋EncryptionInfo＋EncryptedPackage）を作る */
    private static function compoundFile(string $info, string $pkg): string
    {
        $u = fn(string $s) => mb_convert_encoding($s, 'UTF-16LE', 'UTF-8');
        $version = hex2bin('3c000000') . $u('Microsoft.Container.DataSpaces') . hex2bin('010000000100000001000000');
        $map = hex2bin('080000000100000068000000010000000000000020000000') . $u('EncryptedPackage') . hex2bin('32000000') . $u('StrongEncryptionDataSpace') . "\0\0";
        $space = hex2bin('080000000100000032000000') . $u('StrongEncryptionTransform') . "\0\0";
        $primary = hex2bin('58000000010000004c000000') . $u('{FF9A3F03-56EF-4613-BDD5-5A41C1D07246}') . hex2bin('4e000000') . $u('Microsoft.Container.EncryptionTransform') . "\0\0" . hex2bin('01000000010000000100000000000000000000000000000004000000');
        // 名前・種類（1＝フォルダ、2＝データ、5＝ルート）・色・左・右・子・中身。並びと木の形は Excel の出力に合わせる
        $N = 0xFFFFFFFF;
        $e = [
            ['Root Entry', 5, 0, $N, $N, 10, null],
            ['EncryptedPackage', 2, 0, $N, $N, $N, $pkg],
            ["\x06DataSpaces", 1, 0, $N, $N, 4, null],
            ['Version', 2, 1, $N, $N, $N, $version],
            ['DataSpaceMap', 2, 1, 3, 5, $N, $map],
            ['DataSpaceInfo', 1, 1, $N, 7, 6, null],
            ['StrongEncryptionDataSpace', 2, 1, $N, $N, $N, $space],
            ['TransformInfo', 1, 0, $N, $N, 8, null],
            ['StrongEncryptionTransform', 1, 1, $N, $N, 9, null],
            ["\x06Primary", 2, 1, $N, $N, $N, $primary],
            ['EncryptionInfo', 2, 1, 2, 1, $N, $info],
        ];
        $FREE = 0xFFFFFFFF; $END = 0xFFFFFFFE; $FATSECT = 0xFFFFFFFD;

        // 4096 バイト未満はミニストリーム（64 バイト単位）に入れる
        $mini = ''; $miniFat = []; $start = []; $big = [];
        foreach ($e as $i => $x) {
            if ($x[6] === null) continue;
            $len = strlen($x[6]);
            if ($len >= 4096) { $big[] = $i; continue; }
            if ($len === 0) { $start[$i] = $END; continue; }
            $first = count($miniFat);
            $cnt = intdiv($len + 63, 64);
            for ($k = 0; $k < $cnt; $k++) $miniFat[] = $k === $cnt - 1 ? $END : $first + $k + 1;
            $start[$i] = $first;
            $mini .= str_pad($x[6], $cnt * 64, "\0");
        }

        // 512 バイトのセクターを割り当てる：大きいデータ → ミニストリーム → ミニ FAT → ディレクトリ → FAT
        $sectors = []; $fat = [];
        $alloc = function (string $data) use (&$sectors, &$fat, $END): int {
            $cnt = max(1, intdiv(strlen($data) + 511, 512));
            $first = count($sectors);
            for ($k = 0; $k < $cnt; $k++) { $sectors[] = str_pad(substr($data, $k * 512, 512), 512, "\0"); $fat[] = $k === $cnt - 1 ? $END : $first + $k + 1; }
            return $first;
        };
        foreach ($big as $i) $start[$i] = $alloc($e[$i][6]);
        $rootStart = $mini !== '' ? $alloc($mini) : $END;
        $miniFatBytes = '';
        foreach ($miniFat as $v) $miniFatBytes .= pack('V', $v);
        $miniFatStart = $miniFat ? $alloc(str_pad($miniFatBytes, intdiv(strlen($miniFatBytes) + 511, 512) * 512, "\xff")) : $END;
        $miniFatCount = $miniFat ? intdiv(strlen($miniFatBytes) + 511, 512) : 0;

        $dir = '';
        foreach ($e as $i => [$name, $type, $color, $left, $right, $child, $data]) {
            $nm = $u($name) . "\0\0";
            $st = $i === 0 ? $rootStart : ($data === null ? 0 : $start[$i]);
            $size = $i === 0 ? strlen($mini) : ($data === null ? 0 : strlen($data));
            $dir .= str_pad($nm, 64, "\0") . pack('v', strlen($nm)) . chr($type) . chr($color) . pack('VVV', $left, $right, $child)
                . str_repeat("\0", 16) . pack('V', 0) . str_repeat("\0", 16) . pack('V', $st) . pack('VV', $size, 0);
        }
        $empty = str_repeat("\0", 64) . pack('v', 0) . "\0\0" . pack('VVV', $N, $N, $N) . str_repeat("\0", 36) . pack('VVV', 0, 0, 0);
        while (strlen($dir) % 512) $dir .= $empty;
        $dirStart = $alloc($dir);

        // FAT 自身のセクター（FAT の大きさが増えると必要な数も増えるので、足りるまで繰り返す）
        $fatCount = 0;
        while (true) {
            $need = intdiv(count($fat) + $fatCount + 127, 128);
            if ($need <= $fatCount) break;
            $fatCount = $need;
        }
        if ($fatCount > 109) throw new RuntimeException('出力するデータが大きすぎます');
        $fatStart = count($sectors);
        for ($k = 0; $k < $fatCount; $k++) { $fat[] = $FATSECT; $sectors[] = ''; }
        $fatBytes = '';
        foreach ($fat as $v) $fatBytes .= pack('V', $v);
        $fatBytes = str_pad($fatBytes, $fatCount * 512, "\xff");
        for ($k = 0; $k < $fatCount; $k++) $sectors[$fatStart + $k] = substr($fatBytes, $k * 512, 512);

        $difat = '';
        for ($k = 0; $k < 109; $k++) $difat .= pack('V', $k < $fatCount ? $fatStart + $k : $FREE);
        $header = hex2bin('d0cf11e0a1b11ae1') . str_repeat("\0", 16) . pack('vvvvv', 0x003E, 3, 0xFFFE, 9, 6) . str_repeat("\0", 6)
            . pack('V', 0) . pack('V', $fatCount) . pack('V', $dirStart) . pack('V', 0) . pack('V', 4096)
            . pack('V', $miniFatStart) . pack('V', $miniFatCount) . pack('V', $END) . pack('V', 0) . $difat;
        return $header . implode('', $sectors);
    }
}
