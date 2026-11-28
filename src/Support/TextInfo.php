<?php

namespace BiztechEG\VodafoneSms\Support;

/**
 * How Vodafone will encode and split a message, and so how many SMS it bills.
 *
 * A text whose every character is in the GSM 03.38 7-bit alphabet (with its
 * extension) is sent as 7-bit: 160 characters in one SMS, 153 per segment
 * once split, and each extension character (| ^ € { } [ ] ~ \) counts twice.
 * Anything else, including any Arabic letter, is sent as UTF-16: 70
 * characters in one SMS, 67 per segment once split (an emoji counts twice).
 *
 * A two-unit character (an extension character, an emoji) is never split
 * across two segments, so segments are counted by filling them character by
 * character, not by dividing the length.
 */
final class TextInfo
{
    public const ENCODING_GSM7 = 'gsm7';

    public const ENCODING_UCS2 = 'ucs2';

    private const GSM7_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?"
        .'¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';

    private const GSM7_EXTENSION = "^{}\\[~]|€\f";

    private function __construct(
        public readonly string $encoding,
        /** Length in the units Vodafone counts: septets for 7-bit, UTF-16 code units otherwise. */
        public readonly int $length,
        public readonly int $segments,
        /** Characters one segment holds at this length (160/153 or 70/67). */
        public readonly int $perSegment,
        private readonly int $left,
    ) {}

    public static function analyze(string $text): self
    {
        $gsm = self::gsm7Costs($text);

        if ($gsm !== null) {
            return self::make(self::ENCODING_GSM7, $gsm, 160, 153);
        }

        // UTF-16 code units: 2 for a character outside the BMP (most emoji).
        $units = array_map(fn (string $char) => mb_ord($char, 'UTF-8') > 0xFFFF ? 2 : 1, mb_str_split($text));

        return self::make(self::ENCODING_UCS2, $units, 70, 67);
    }

    public function isUnicode(): bool
    {
        return $this->encoding === self::ENCODING_UCS2;
    }

    /**
     * Characters left before the message needs another segment.
     */
    public function remaining(): int
    {
        return $this->left;
    }

    /**
     * @return array{encoding: string, length: int, segments: int, per_segment: int, remaining: int}
     */
    public function toArray(): array
    {
        return [
            'encoding' => $this->encoding,
            'length' => $this->length,
            'segments' => $this->segments,
            'per_segment' => $this->perSegment,
            'remaining' => $this->remaining(),
        ];
    }

    /**
     * @param  list<int>  $costs  units per character
     */
    private static function make(string $encoding, array $costs, int $single, int $multi): self
    {
        $length = array_sum($costs);

        if ($length <= $single) {
            return new self($encoding, $length, $length === 0 ? 0 : 1, $single, $single - $length);
        }

        $segments = 1;
        $used = 0;

        foreach ($costs as $cost) {
            if ($used + $cost > $multi) {
                $segments++;
                $used = 0;
            }

            $used += $cost;
        }

        return new self($encoding, $length, $segments, $multi, $multi - $used);
    }

    /**
     * Septets per character, or null when a character is not in GSM 03.38.
     *
     * @return list<int>|null
     */
    private static function gsm7Costs(string $text): ?array
    {
        $costs = [];

        foreach (mb_str_split($text) as $char) {
            if (str_contains(self::GSM7_BASIC, $char)) {
                $costs[] = 1;
            } elseif (str_contains(self::GSM7_EXTENSION, $char)) {
                $costs[] = 2;
            } else {
                return null;
            }
        }

        return $costs;
    }
}
