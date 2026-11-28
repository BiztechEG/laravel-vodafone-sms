<?php

namespace BiztechEG\VodafoneSms\Tests\Feature;

use BiztechEG\VodafoneSms\Enums\Endpoint;
use BiztechEG\VodafoneSms\Enums\ErrorCode;
use BiztechEG\VodafoneSms\Enums\ResultStatus;
use BiztechEG\VodafoneSms\Enums\SmsStatus;
use BiztechEG\VodafoneSms\Events\AccountSuspended;
use BiztechEG\VodafoneSms\Events\SmsRequestRejected;
use BiztechEG\VodafoneSms\Events\SmsSubmitted;
use BiztechEG\VodafoneSms\Exceptions\MessageNotSubmittedException;
use BiztechEG\VodafoneSms\Exceptions\RequestRejectedException;
use BiztechEG\VodafoneSms\Exceptions\TransportException;
use BiztechEG\VodafoneSms\Exceptions\UnknownOutcomeException;
use BiztechEG\VodafoneSms\Exceptions\VodafoneSmsException;
use BiztechEG\VodafoneSms\Facades\VodafoneSms;
use BiztechEG\VodafoneSms\Http\ResponseParser;
use BiztechEG\VodafoneSms\Results\SubmitResult;
use BiztechEG\VodafoneSms\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

final class EventPrivacyTest extends TestCase
{
    public function test_a_listener_in_process_gets_the_text(): void
    {
        $seen = null;
        Event::listen(SmsSubmitted::class, function (SmsSubmitted $event) use (&$seen) {
            $seen = $event->result->first()?->message->text;
        });
        VodafoneSms::fake();

        VodafoneSms::send('01012345678', 'Your code is 4821');

        $this->assertSame('Your code is 4821', $seen);
    }

    public function test_a_queued_event_carries_no_text(): void
    {
        $result = $this->sendAndCatch();

        foreach ([new SmsSubmitted($result), new AccountSuspended($result), new SmsRequestRejected($result)] as $event) {
            $payload = serialize($event);
            $this->assertStringNotContainsString('4821', $payload, $event::class);

            $copy = unserialize($payload);
            $this->assertInstanceOf($event::class, $copy);
            $this->assertSame('', $copy->result->first()?->message->text);
            $this->assertSame('201012345678', $copy->result->first()?->message->to);
            $this->assertSame('TenderEG', $copy->result->first()?->message->sender);
            $this->assertSame('ref-7', $copy->result->submission->reference);
            $this->assertSame($result->status, $copy->result->status);
        }
    }

    public function test_json_gives_metadata_only(): void
    {
        $json = (string) json_encode(new SmsSubmitted($this->sendAndCatch()));
        $data = json_decode($json, true);

        $this->assertStringNotContainsString('4821', $json);
        $this->assertStringNotContainsString('201012345678', $json);
        $this->assertSame('2010******78', $data['result']['messages'][0]['to']);
        $this->assertSame('SUBMITTED', $data['result']['messages'][0]['status']);
        $this->assertSame('ref-7', $data['result']['reference']);
    }

    public function test_a_rejected_request_event_carries_no_text_either(): void
    {
        VodafoneSms::fake()->rejectNext(ErrorCode::InvalidMsisdn);

        try {
            VodafoneSms::send('01012345678', 'Your code is 4821', 'ref-7');
            $this->fail('No rejection.');
        } catch (RequestRejectedException $e) {
            $this->assertStringNotContainsString('4821', serialize(new SmsRequestRejected($e->result)));
        }
    }

    public function test_a_result_never_serializes_a_text(): void
    {
        $result = $this->sendAndCatch();
        $copy = unserialize(serialize($result));

        $this->assertStringNotContainsString('4821', serialize($result));
        $this->assertSame('', $copy->first()?->message->text);
        $this->assertSame('201012345678', $copy->first()?->message->to);
        $this->assertSame($result->status, $copy->status);
        $this->assertTrue($copy->successful());
        $this->assertSame('Your code is 4821', $result->first()?->message->text, 'the original keeps its text');

        VodafoneSms::fake()->nextStatuses(SmsStatus::FailedToSubmit);
        $e = new MessageNotSubmittedException(VodafoneSms::send('01012345678', 'Your code is 4821'));
        $this->assertStringNotContainsString('4821', serialize($e->result));
        $this->assertTrue(unserialize(serialize($e->result))->accepted());
    }

    public function test_a_campaign_result_json_has_no_text_and_a_queued_one_can_still_be_resent(): void
    {
        config()->set('vodafone-sms.campaign.chunk_size', 2);
        VodafoneSms::fake()->nextStatuses(SmsStatus::Submitted, SmsStatus::FailedToSubmit);

        $result = VodafoneSms::campaign(['01000000001', '01000000002', '01000000003', 'not a number'], 'Sale 4821');
        $json = (string) json_encode($result);
        $data = json_decode($json, true);

        $this->assertStringNotContainsString('4821', $json);
        $this->assertStringNotContainsString('201000000001', $json);
        $this->assertSame(3, $data['total']);
        $this->assertSame(2, $data['submitted']);
        $this->assertCount(1, $data['invalid']);
        $this->assertSame('2010******01', $data['chunks'][0]['result']['messages'][0]['to']);

        $unsent = unserialize(serialize($result))->unsent();
        $this->assertCount(1, $unsent);
        $this->assertSame('201000000002', $unsent[0]->to);
        $this->assertSame('Sale 4821', $unsent[0]->text);
    }

    public function test_what_the_docs_say_to_queue_instead_of_an_exception_carries_no_text(): void
    {
        $fake = VodafoneSms::fake();
        $fake->rejectNext(ErrorCode::InvalidMsisdn)
            ->respondUsing(fn ($a, $e, $s) => new SubmitResult($a->name, $e, $s, ResultStatus::Unknown, rawStatus: 'PENDING'))
            ->nextStatuses(SmsStatus::FailedToSubmit);

        $caught = [];

        foreach ([1, 2] as $ignored) {
            try {
                VodafoneSms::send('01012345678', 'Your code is 4821');
            } catch (VodafoneSmsException $e) {
                $caught[] = $e;
            }
        }

        $caught[] = new MessageNotSubmittedException(VodafoneSms::send('01012345678', 'Your code is 4821'));
        $this->assertCount(3, $caught);

        foreach ($caught as $e) {
            $this->assertStringNotContainsString('4821', $e->getMessage(), $e::class);
            $this->assertStringNotContainsString('201012345678', $e->getMessage(), $e::class);
            $this->assertStringNotContainsString('4821', serialize($e->result), $e::class);
        }
    }

    public function test_no_raw_status_or_unknown_code_is_quoted(): void
    {
        config()->set('vodafone-sms.log_channel', 'stack');
        $answers = [
            '<SubmitSMSResponse><ResultStatus>QWERTY</ResultStatus></SubmitSMSResponse>' => UnknownOutcomeException::class,
            '<SubmitSMSResponse><ResultStatus>OTP_MARKER 201012345678</ResultStatus></SubmitSMSResponse>' => UnknownOutcomeException::class,
            '<SubmitSMSResponse><ResultStatus>QWERTY</ResultStatus><Description>9023</Description></SubmitSMSResponse>' => RequestRejectedException::class,
            '<SubmitSMSResponse><ResultStatus>INVALID_REQUEST</ResultStatus><Description>201012345678</Description></SubmitSMSResponse>' => RequestRejectedException::class,
        ];

        foreach ($answers as $xml => $class) {
            $this->app->forgetInstance('vodafone-sms.http');
            $this->fakeVodafoneHttp($xml);
            $logged = [];
            Log::listen(function ($event) use (&$logged) {
                $logged[] = $event->message.' '.json_encode($event->context);
            });

            $e = $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'x'), $class);
            $this->assertNotEmpty($logged, 'the answer was logged');
            $quoted = $e->getMessage().' '.$e->getCode().' '.json_encode($e->result).' '.implode('
', $logged);

            foreach (['QWERTY', 'OTP_MARKER', '201012345678'] as $raw) {
                $this->assertStringNotContainsString($raw, $quoted, $xml);
            }
        }

        $this->assertSame(9023, (new RequestRejectedException(ResponseParser::parse(
            '<SubmitSMSResponse><ResultStatus>INVALID_REQUEST</ResultStatus><Description>9023</Description></SubmitSMSResponse>',
            'main', Endpoint::Notification, $e->result->submission,
        )))->getCode(), 'a known code is still quoted');
    }

    public function test_a_campaign_json_gives_a_chunk_error_as_class_and_codes_only(): void
    {
        config()->set('vodafone-sms.campaign.chunk_size', 1);
        VodafoneSms::fake()
            ->rejectNext(ErrorCode::InvalidMsisdn)
            ->throwNext(new TransportException('custom transport says OTP_MARKER 201012345678', 504));

        $data = json_decode((string) json_encode(VodafoneSms::campaign(['01000000001', '01000000002'], 'x')), true);

        $this->assertSame(['type' => RequestRejectedException::class, 'code' => 9023, 'http_status' => null], $data['chunks'][0]['error']);
        $this->assertSame(['type' => TransportException::class, 'code' => null, 'http_status' => 504], $data['chunks'][1]['error']);
        $this->assertStringNotContainsString('OTP_MARKER', (string) json_encode($data));
    }

    private function sendAndCatch(): SubmitResult
    {
        VodafoneSms::fake();

        return VodafoneSms::send('01012345678', 'Your code is 4821', 'ref-7');
    }
}
