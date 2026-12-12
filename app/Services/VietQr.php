<?php

namespace App\Services;

/**
 * Sinh chuỗi VietQR (chuẩn EMVCo của NAPAS) để Mini App tự vẽ mã QR chuyển khoản.
 * Chuỗi do backend sinh vì backend nắm số tài khoản / VA và nội dung chuyển khoản.
 */
class VietQr
{
    public static function payload(string $bankBin, string $accountNumber, int $amount, ?string $content = null): string
    {
        $beneficiary = self::field('00', $bankBin).self::field('01', $accountNumber);
        $merchant = self::field('00', 'A000000727').self::field('01', $beneficiary).self::field('02', 'QRIBFTTA');

        $data = self::field('00', '01')
            .self::field('01', '12') // QR động: dùng cho một giao dịch, có số tiền
            .self::field('38', $merchant)
            .self::field('53', '704')
            .self::field('54', (string) $amount)
            .self::field('58', 'VN');
        $content = self::ascii((string) $content);
        if ($content !== '') {
            $data .= self::field('62', self::field('08', $content));
        }
        $data .= '6304';

        return $data.self::crc16($data);
    }

    private static function field(string $id, string $value): string
    {
        return $id.str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT).$value;
    }

    /** Nội dung chuyển khoản trong QR chỉ nên là chữ không dấu, số và khoảng trắng. */
    private static function ascii(string $value): string
    {
        $value = \Illuminate\Support\Str::ascii($value);

        return trim(substr(preg_replace('/[^A-Za-z0-9 ]/', '', $value) ?? '', 0, 99));
    }

    /** CRC16-CCITT (poly 0x1021, init 0xFFFF), 4 ký tự hex in hoa. */
    private static function crc16(string $data): string
    {
        $crc = 0xFFFF;
        for ($i = 0, $length = strlen($data); $i < $length; $i++) {
            $crc ^= ord($data[$i]) << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1);
                $crc &= 0xFFFF;
            }
        }

        return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
    }
}
