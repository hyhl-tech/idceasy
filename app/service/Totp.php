<?php
/**
 * TOTP 两步验证（RFC 6238），零依赖。
 */
namespace app\service;

class Totp
{
    protected const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function secret(int $length = 20): string
    {
        $out = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < $length; $i++) $out .= self::ALPHABET[random_int(0, $max)];
        return $out;
    }

    public static function code(string $secret, int $timeSlice = 0): string
    {
        $counter = (int)floor(($timeSlice ?: time()) / 30);
        return self::hotp($secret, $counter);
    }

    public static function verify(string $secret, string $code, int $window = 1): bool
    {
        $code = preg_replace('/\D/', '', $code);
        if (strlen($code) !== 6) return false;
        $now = (int)floor(time() / 30);
        for ($i = -$window; $i <= $window; $i++) {
            if (hash_equals(self::hotp($secret, $now + $i), $code)) return true;
        }
        return false;
    }

    protected static function hotp(string $secret, int $counter): string
    {
        $key = self::base32Decode($secret);
        if ($key === '') return '';
        $binary = pack('N2', ($counter >> 32) & 0xFFFFFFFF, $counter & 0xFFFFFFFF);
        $hash = hash_hmac('sha1', $binary, $key, true);
        $offset = ord(substr($hash, -1)) & 0x0F;
        $part = substr($hash, $offset, 4);
        $value = unpack('N', $part)[1] & 0x7FFFFFFF;
        return str_pad((string)($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public static function uri(string $secret, string $account, string $issuer = 'idceasy'): string
    {
        $label = rawurlencode($issuer) . ':' . rawurlencode($account);
        return 'otpauth://totp/' . $label . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
    }

    protected static function base32Decode(string $input): string
    {
        $input = strtoupper(preg_replace('/[^A-Z2-7]/', '', $input));
        if ($input === '') return '';
        $bits = 0;
        $value = 0;
        $out = '';
        $map = array_flip(str_split(self::ALPHABET));
        foreach (str_split($input) as $char) {
            if (!isset($map[$char])) continue;
            $value = ($value << 5) | $map[$char];
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($value >> $bits) & 0xFF);
            }
        }
        return $out;
    }
}
