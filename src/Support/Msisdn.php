<?php

namespace BiztechEG\VodafoneSms\Support;

use BiztechEG\VodafoneSms\Exceptions\InvalidMessageException;

/**
 * Normalizes phone numbers to the form Vodafone documents (Appendix A).
 *
 * Egyptian mobiles (10/11/12/15 + 8 digits) in any of 0020…, +20…, 20…, 0…
 * or bare form become 20XXXXXXXXXX. International numbers (00… or +…)
 * become 00…, and are only accepted when allowed.
 *
 * Spaces, dashes, dots and brackets are ignored, and Arabic-Indic digits
 * (٠-٩, ۰-۹) are read as 0-9, so numbers typed on an Arabic keyboard work.
 */
final class Msisdn
{
    private const EGYPT_MOBILE = '1[0125]\d{8}';

    public static function normalize(string $number, bool $allowInternational = false): string
    {
        $result = self::tryNormalize($number, $allowInternational);

        if ($result === null) {
            throw new InvalidMessageException(sprintf(
                'Invalid receiver number [%s]: expected an Egyptian mobile number%s.',
                self::mask($number),
                $allowInternational ? ' or an international number starting with 00 or +' : '',
            ));
        }

        return $result;
    }

    public static function tryNormalize(string $number, bool $allowInternational = false): ?string
    {
        $digits = self::clean($number);

        if (preg_match('/^(?:\+|00)?20('.self::EGYPT_MOBILE.')$/', $digits, $m)) {
            return '20'.$m[1];
        }

        if (preg_match('/^0?('.self::EGYPT_MOBILE.')$/', $digits, $m)) {
            return '20'.$m[1];
        }

        // An Egyptian country code that is not a mobile number (a landline, a
        // typo) is not an international number either.
        if (preg_match('/^(?:\+|00)20/', $digits)) {
            return null;
        }

        if ($allowInternational && preg_match('/^(?:\+|00)([1-9]\d{5,14})$/', $digits, $m)) {
            return '00'.$m[1];
        }

        return null;
    }

    public static function isEgyptian(string $normalized): bool
    {
        return str_starts_with($normalized, '20');
    }

    /**
     * Keeps the first four and last two digits, for messages and logs.
     */
    public static function mask(string $number): string
    {
        $number = self::clean($number);
        $length = strlen($number);

        if ($length <= 6) {
            return str_repeat('*', $length);
        }

        return substr($number, 0, 4).str_repeat('*', $length - 6).substr($number, -2);
    }

    private static function clean(string $number): string
    {
        $number = strtr($number, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        return (string) preg_replace('/[\s\-\.\(\)\x{200E}\x{200F}\x{202A}-\x{202E}]/u', '', trim($number));
    }
}
