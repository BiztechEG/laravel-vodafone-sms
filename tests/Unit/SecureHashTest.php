<?php

namespace BiztechEG\VodafoneSms\Tests\Unit;

use BiztechEG\VodafoneSms\Accounts\Account;
use BiztechEG\VodafoneSms\Data\SmsMessage;
use BiztechEG\VodafoneSms\Data\Submission;
use BiztechEG\VodafoneSms\Exceptions\ConfigurationException;
use BiztechEG\VodafoneSms\Http\SecureHash;
use BiztechEG\VodafoneSms\Http\XmlPayload;
use BiztechEG\VodafoneSms\Tests\TestCase;
use PHPUnit\Framework\TestCase as PlainTestCase;

/**
 * The vectors are Vodafone's own worked examples (interface document V5.0,
 * section 5). They only reproduce with the raw secret as the HMAC key.
 */
final class SecureHashTest extends PlainTestCase
{
    private static function threeMessages(?string $reference): Submission
    {
        return new Submission([
            new SmsMessage('201000000000', 'text1', 'sender1'),
            new SmsMessage('201100000000', 'text2', 'sender2'),
            new SmsMessage('201500000000', 'text3', 'sender3'),
        ], $reference);
    }

    public function test_one_message_document_example(): void
    {
        $submission = new Submission([new SmsMessage('201000000000', 'text1', 'sender1')], '2025-01-18 15:44:00');
        $string = SecureHash::stringToSign('1', 'password', $submission);

        $this->assertSame(
            'AccountId=1&Password=password&SenderName=sender1&ReceiverMSISDN=201000000000&SMSText=text1&ExternalTrxId=2025-01-18 15:44:00',
            $string,
        );
        $this->assertSame(
            '70A7BE2DBCAF15C1544E4CD9EC520FC91426C06C1EF0B87D68EFF8BB0A56268D',
            SecureHash::compute($string, TestCase::DOC_SECRET),
        );
    }

    public function test_three_message_document_example(): void
    {
        $this->assertSame(
            '60A7042DE62B10D268C516A575301959011EBEF8C6DB4AC67AFB314BE86C7BCD',
            SecureHash::compute(SecureHash::stringToSign('1', 'password', self::threeMessages('2025-01-18 15:44:00')), TestCase::DOC_SECRET),
        );
    }

    public function test_without_reference_the_pair_is_left_out(): void
    {
        $string = SecureHash::stringToSign('1', 'password', self::threeMessages(null));

        $this->assertStringEndsWith('&SMSText=text3', $string);
        $this->assertSame(
            '2B26B16FB32F2F2EC78BB95525B9A122C5DD45DB73F21DFACC010159C5E2D736',
            SecureHash::compute($string, TestCase::DOC_SECRET),
        );
    }

    public function test_account_key_modes(): void
    {
        $submission = new Submission([new SmsMessage('201000000000', 'text1', 'sender1')], '2025-01-18 15:44:00');

        $raw = new Account('a', '1', 'password', TestCase::DOC_SECRET);
        $this->assertSame('70A7BE2DBCAF15C1544E4CD9EC520FC91426C06C1EF0B87D68EFF8BB0A56268D', SecureHash::forAccount($raw, $submission));

        $hex = new Account('a', '1', 'password', TestCase::DOC_SECRET, keyMode: 'hex');
        $this->assertSame(
            strtoupper(hash_hmac('sha256', SecureHash::stringToSign('1', 'password', $submission), (string) hex2bin(TestCase::DOC_SECRET))),
            SecureHash::forAccount($hex, $submission),
        );

        $this->expectException(ConfigurationException::class);
        (new Account('a', '1', 'password', 'not-hex', keyMode: 'hex'))->hmacKey();
    }

    public function test_arabic_and_special_characters_are_hashed_raw_and_escaped_in_xml(): void
    {
        $submission = new Submission([new SmsMessage('201012345678', 'كود التفعيل 1234 & <شكراً>', 'TenderEG')]);
        $string = SecureHash::stringToSign('1', 'password', $submission);

        $this->assertStringContainsString('SMSText=كود التفعيل 1234 & <شكراً>', $string);

        $xml = XmlPayload::build('1', 'password', 'HASH', $submission);
        $this->assertStringContainsString('<SMSText>كود التفعيل 1234 &amp; &lt;شكراً&gt;</SMSText>', $xml);

        $document = new \DOMDocument;
        $this->assertTrue($document->loadXML($xml));
        $this->assertSame('كود التفعيل 1234 & <شكراً>', $document->getElementsByTagName('SMSText')->item(0)?->textContent);
    }

    public function test_xml_matches_the_documented_layout(): void
    {
        $xml = XmlPayload::build('1', 'password', 'ABC', self::threeMessages('2025-01-18 15:44:00'));
        $document = new \DOMDocument;
        $document->loadXML($xml);
        $root = $document->documentElement;

        $this->assertNotNull($root);
        $this->assertSame('SubmitSMSRequest', $root->localName);
        $this->assertSame(XmlPayload::NAMESPACE, $root->namespaceURI);

        $order = [];
        foreach ($root->childNodes as $node) {
            if ($node instanceof \DOMElement) {
                $order[] = $node->localName;
            }
        }

        $this->assertSame(['AccountId', 'Password', 'SecureHash', 'SMSList', 'SMSList', 'SMSList', 'ExternalTrxId'], $order);
    }
}
