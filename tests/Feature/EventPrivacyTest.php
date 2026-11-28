<?php

namespace BiztechEG\VodafoneSms\Tests\Feature;

use BiztechEG\VodafoneSms\Enums\ErrorCode;
use BiztechEG\VodafoneSms\Events\AccountSuspended;
use BiztechEG\VodafoneSms\Events\SmsRequestRejected;
use BiztechEG\VodafoneSms\Events\SmsSubmitted;
use BiztechEG\VodafoneSms\Exceptions\RequestRejectedException;
use BiztechEG\VodafoneSms\Facades\VodafoneSms;
use BiztechEG\VodafoneSms\Results\SubmitResult;
use BiztechEG\VodafoneSms\Tests\TestCase;
use Illuminate\Support\Facades\Event;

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

    private function sendAndCatch(): SubmitResult
    {
        VodafoneSms::fake();

        return VodafoneSms::send('01012345678', 'Your code is 4821', 'ref-7');
    }
}
