<?php

namespace BiztechEG\VodafoneSms\Tests\Unit;

use BiztechEG\VodafoneSms\Support\TextInfo;
use PHPUnit\Framework\TestCase;

final class TextInfoTest extends TestCase
{
    public function test_plain_english_is_gsm7(): void
    {
        $info = TextInfo::analyze('Your code is 4821');

        $this->assertSame(TextInfo::ENCODING_GSM7, $info->encoding);
        $this->assertSame(17, $info->length);
        $this->assertSame(1, $info->segments);
        $this->assertSame(143, $info->remaining());
    }

    public function test_gsm7_boundaries(): void
    {
        $this->assertSame(1, TextInfo::analyze(str_repeat('a', 160))->segments);
        $this->assertSame(2, TextInfo::analyze(str_repeat('a', 161))->segments);
        $this->assertSame(2, TextInfo::analyze(str_repeat('a', 306))->segments);
        $this->assertSame(3, TextInfo::analyze(str_repeat('a', 307))->segments);
    }

    public function test_extension_characters_count_twice(): void
    {
        $info = TextInfo::analyze('{}€');

        $this->assertSame(TextInfo::ENCODING_GSM7, $info->encoding);
        $this->assertSame(6, $info->length);
        $this->assertSame(2, TextInfo::analyze(str_repeat('€', 81))->segments);
    }

    public function test_arabic_is_ucs2(): void
    {
        $info = TextInfo::analyze('كود التفعيل الخاص بك هو 4821');

        $this->assertTrue($info->isUnicode());
        $this->assertSame(28, $info->length);
        $this->assertSame(1, $info->segments);
        $this->assertSame(1, TextInfo::analyze(str_repeat('ب', 70))->segments);
        $this->assertSame(2, TextInfo::analyze(str_repeat('ب', 71))->segments);
        $this->assertSame(3, TextInfo::analyze(str_repeat('ب', 135))->segments);
    }

    public function test_one_non_gsm_character_switches_the_whole_text(): void
    {
        $info = TextInfo::analyze(str_repeat('a', 100).'ü'.'ç');

        $this->assertTrue($info->isUnicode());
        $this->assertSame(2, $info->segments);
    }

    public function test_emoji_takes_two_utf16_units(): void
    {
        $this->assertSame(2, TextInfo::analyze('😀')->length);
    }

    public function test_empty(): void
    {
        $this->assertSame(0, TextInfo::analyze('')->segments);
    }

    public function test_an_extension_character_is_not_split_across_segments(): void
    {
        // 152 + 2 septets do not fit the 153 of the first segment, so '{' opens the second.
        $info = TextInfo::analyze(str_repeat('a', 152).'{'.str_repeat('b', 152));

        $this->assertSame(306, $info->length);
        $this->assertSame(3, $info->segments);
        $this->assertSame(152, $info->remaining());
    }

    public function test_an_emoji_is_not_split_across_segments(): void
    {
        $info = TextInfo::analyze(str_repeat('ب', 66).'😀'.str_repeat('ب', 66));

        $this->assertSame(134, $info->length);
        $this->assertSame(3, $info->segments);
    }

    public function test_remaining_counts_the_last_segment(): void
    {
        $this->assertSame(145, TextInfo::analyze(str_repeat('a', 161))->remaining());
        $this->assertSame(0, TextInfo::analyze(str_repeat('a', 306))->remaining());
        $this->assertSame(160, TextInfo::analyze('')->remaining());
        $this->assertSame(67, TextInfo::analyze('كود')->remaining());
    }
}
