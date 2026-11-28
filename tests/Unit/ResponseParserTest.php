<?php

namespace BiztechEG\VodafoneSms\Tests\Unit;

use BiztechEG\VodafoneSms\Data\SmsMessage;
use BiztechEG\VodafoneSms\Data\Submission;
use BiztechEG\VodafoneSms\Enums\Endpoint;
use BiztechEG\VodafoneSms\Enums\ErrorCategory;
use BiztechEG\VodafoneSms\Enums\ErrorCode;
use BiztechEG\VodafoneSms\Enums\ResultStatus;
use BiztechEG\VodafoneSms\Enums\SmsStatus;
use BiztechEG\VodafoneSms\Exceptions\RequestRejectedException;
use BiztechEG\VodafoneSms\Exceptions\TransportException;
use BiztechEG\VodafoneSms\Http\ResponseParser;
use PHPUnit\Framework\TestCase;

final class ResponseParserTest extends TestCase
{
    private static function submission(int $count = 3): Submission
    {
        $messages = [];
        for ($i = 0; $i < $count; $i++) {
            $messages[] = new SmsMessage('20101234567'.$i, "text{$i}", 'S');
        }

        return new Submission($messages);
    }

    public function test_document_success_response(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<SubmitSMSResponse xmlns="http://www.edafa.com/web2sms/sms/model/">
<SMSStatus>SUBMITTED</SMSStatus>
<SMSStatus>FAILED_TO_SUBMITTED</SMSStatus>
<SMSStatus>INVALID</SMSStatus>
<ResultStatus>SUCCESS</ResultStatus>
</SubmitSMSResponse>
XML;

        $result = ResponseParser::parse($xml, 'main', Endpoint::Notification, self::submission());

        $this->assertTrue($result->accepted());
        $this->assertFalse($result->successful());
        $this->assertSame(
            [SmsStatus::Submitted, SmsStatus::FailedToSubmit, SmsStatus::Invalid],
            array_map(fn ($r) => $r->status, $result->messages),
        );
        $this->assertSame('text1', $result->failed()[0]->message->text);
        $this->assertTrue($result->failed()[0]->status->isRetryable());
    }

    public function test_document_error_sample_with_its_namespace_typo(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<SubmitSMSResponse xmls="http://ww.edafa.com/web2sms/sms/model/">
<ResultStatus>INVALID_REQUEST</ResultStatus>
<Description>9014</Description>
</SubmitSMSResponse>
XML;

        $result = ResponseParser::parse($xml, 'main', Endpoint::Campaign, self::submission(1));

        $this->assertFalse($result->accepted());
        $this->assertSame(ResultStatus::InvalidRequest, $result->status);
        $this->assertSame(9014, $result->rawCode);
        $this->assertSame(ErrorCode::WrongPassword, $result->errorCode);
        $this->assertSame(ErrorCategory::Authentication, $result->errorCode->category());
    }

    public function test_prefixed_namespace_and_unknown_values(): void
    {
        $xml = '<ns2:SubmitSMSResponse xmlns:ns2="http://www.edafa.com/web2sms/sms/model/">'
            .'<ns2:SMSStatus>SOMETHING_NEW</ns2:SMSStatus><ns2:ResultStatus>NEW_STATUS</ns2:ResultStatus>'
            .'<ns2:Description>9999</ns2:Description></ns2:SubmitSMSResponse>';

        $result = ResponseParser::parse($xml, 'main', Endpoint::Notification, self::submission(2));

        $this->assertSame(ResultStatus::Unknown, $result->status);
        $this->assertSame(9999, $result->rawCode);
        $this->assertNull($result->errorCode);
        $this->assertSame(SmsStatus::Unknown, $result->messages[0]->status);
        $this->assertSame(SmsStatus::Unknown, $result->messages[1]->status, 'a missing status is Unknown');
    }

    public function test_garbage_is_a_transport_error(): void
    {
        foreach (['', 'Service Unavailable', '<html><body>502</body>', '<?xml version="1.0"?><Other/>'] as $body) {
            try {
                ResponseParser::parse($body, 'main', Endpoint::Notification, self::submission(1), 502);
                $this->fail("Accepted: {$body}");
            } catch (TransportException $e) {
                $this->assertSame(502, $e->httpStatus);
            }
        }
    }

    public function test_doctype_is_refused(): void
    {
        $xml = '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x "y">]><SubmitSMSResponse><ResultStatus>&x;</ResultStatus></SubmitSMSResponse>';

        $this->expectException(TransportException::class);
        ResponseParser::parse($xml, 'main', Endpoint::Notification, self::submission(1));
    }

    public function test_an_unknown_result_status_keeps_its_raw_value(): void
    {
        $result = ResponseParser::parse(
            '<SubmitSMSResponse><ResultStatus>NEW_THING</ResultStatus><Description>9999</Description></SubmitSMSResponse>',
            'main', Endpoint::Notification, self::submission(),
        );

        $this->assertSame(ResultStatus::Unknown, $result->status);
        $this->assertSame('NEW_THING', $result->rawStatus);
        $this->assertFalse($result->accepted());
        $this->assertFalse($result->outcomeUnknown(), 'an error code says it was refused');
        $e = RequestRejectedException::for($result);
        $this->assertStringContainsString('(UNKNOWN unknown)', $e->getMessage());
        $this->assertStringNotContainsString('NEW_THING', $e->getMessage());
        $this->assertStringNotContainsString('9999', $e->getMessage());
        $this->assertSame(0, $e->getCode());
        $this->assertSame('unknown', $result->jsonSerialize()['code']);
    }

    public function test_an_unknown_result_status_with_message_statuses_is_accepted(): void
    {
        $result = ResponseParser::parse(
            '<SubmitSMSResponse><SMSStatus>SUBMITTED</SMSStatus><ResultStatus>PARTIAL_SUCCESS</ResultStatus></SubmitSMSResponse>',
            'main', Endpoint::Notification, self::submission(1),
        );

        $this->assertTrue($result->accepted());
        $this->assertTrue($result->successful());
        $this->assertFalse($result->outcomeUnknown());
        $this->assertSame('PARTIAL_SUCCESS', $result->rawStatus);
        $this->assertTrue($result->withoutTexts()->accepted());
    }
}
