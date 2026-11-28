<?php

namespace BiztechEG\VodafoneSms\Tests\Unit;

use BiztechEG\VodafoneSms\Exceptions\InvalidMessageException;
use BiztechEG\VodafoneSms\Support\Msisdn;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MsisdnTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function egyptian(): array
    {
        return [
            '0020' => ['00201012345678', '201012345678'],
            '+20' => ['+201112345678', '201112345678'],
            '20' => ['201212345678', '201212345678'],
            'local 0' => ['01512345678', '201512345678'],
            'bare' => ['1012345678', '201012345678'],
            'spaces and dashes' => ['010 1234-5678', '201012345678'],
            'brackets' => ['(+20) 100 123 4567', '201001234567'],
            'arabic-indic digits' => ['٠١٠١٢٣٤٥٦٧٨', '201012345678'],
            'persian digits' => ['۰۱۱۱۲۳۴۵۶۷۸', '201112345678'],
            'rtl marks' => ["\u{200F}01012345678", '201012345678'],
        ];
    }

    #[DataProvider('egyptian')]
    public function test_egyptian_mobiles_normalize(string $input, string $expected): void
    {
        $this->assertSame($expected, Msisdn::normalize($input));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalid(): array
    {
        return [
            'unknown prefix 13' => ['01312345678'],
            'too short' => ['0101234567'],
            'too long' => ['010123456789'],
            'landline' => ['0223456789'],
            'egypt landline intl' => ['+20223456789'],
            'letters' => ['0101234567a'],
            'empty' => [''],
        ];
    }

    #[DataProvider('invalid')]
    public function test_invalid_numbers_are_refused(string $input): void
    {
        $this->assertNull(Msisdn::tryNormalize($input, true));
    }

    public function test_international_only_when_allowed(): void
    {
        $this->assertNull(Msisdn::tryNormalize('+971501234567'));
        $this->assertSame('00971501234567', Msisdn::normalize('+971501234567', true));
        $this->assertSame('00966501234567', Msisdn::normalize('00966501234567', true));

        $this->expectException(InvalidMessageException::class);
        Msisdn::normalize('+971501234567');
    }

    public function test_error_message_masks_the_number(): void
    {
        try {
            Msisdn::normalize('01312345678');
            $this->fail('No exception.');
        } catch (InvalidMessageException $e) {
            $this->assertStringNotContainsString('01312345678', $e->getMessage());
            $this->assertStringContainsString('0131*****78', $e->getMessage());
        }
    }
}
