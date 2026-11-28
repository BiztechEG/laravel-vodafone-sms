<?php

namespace BiztechEG\VodafoneSms\Tests\Feature;

use BiztechEG\VodafoneSms\Accounts\AccountRepository;
use BiztechEG\VodafoneSms\Enums\Endpoint;
use BiztechEG\VodafoneSms\Enums\ErrorCode;
use BiztechEG\VodafoneSms\Enums\SmsStatus;
use BiztechEG\VodafoneSms\Events\SmsSubmitted;
use BiztechEG\VodafoneSms\Exceptions\AuthenticationException;
use BiztechEG\VodafoneSms\Exceptions\ConfigurationException;
use BiztechEG\VodafoneSms\Exceptions\InvalidMessageException;
use BiztechEG\VodafoneSms\Exceptions\TransportException;
use BiztechEG\VodafoneSms\Facades\VodafoneSms;
use BiztechEG\VodafoneSms\Support\SafeLog;
use BiztechEG\VodafoneSms\Testing\SentSms;
use BiztechEG\VodafoneSms\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\AssertionFailedError;

final class FakeAndDriversTest extends TestCase
{
    public function test_fake_records_and_asserts(): void
    {
        Event::fake([SmsSubmitted::class]);
        $sms = VodafoneSms::fake();

        VodafoneSms::send('01012345678', 'code 1');
        VodafoneSms::campaign(['01112345678', '01212345678'], 'promo');

        $sms->assertSentCount(3)
            ->assertSentTo('01012345678', fn (SentSms $s) => $s->text === 'code 1')
            ->assertSentVia(Endpoint::Notification, 1)
            ->assertSentVia(Endpoint::Campaign, 2)
            ->assertNotSentTo('01512345678')
            ->assertNotSent(fn (SentSms $s) => $s->text === 'never');

        $this->assertCount(2, $sms->submissions());
        Event::assertDispatched(SmsSubmitted::class, 2);
    }

    public function test_fake_still_validates(): void
    {
        $sms = VodafoneSms::fake();

        $this->assertRaises(fn () => VodafoneSms::send('123', 'x'), InvalidMessageException::class);
        $sms->assertNothingSent();
    }

    public function test_fake_needs_no_credentials(): void
    {
        config()->set('vodafone-sms.accounts.main.password', null);
        config()->set('vodafone-sms.accounts.main.secret', null);
        $this->app->forgetInstance(AccountRepository::class);
        $this->app->forgetInstance(\BiztechEG\VodafoneSms\VodafoneSms::class);
        VodafoneSms::clearResolvedInstances();

        $sms = VodafoneSms::fake();
        VodafoneSms::send('01012345678', 'x');

        $sms->assertSentCount(1);
    }

    public function test_fake_scripted_answers(): void
    {
        $sms = VodafoneSms::fake();

        $sms->rejectNext(ErrorCode::WrongSecureHash)
            ->nextStatuses(SmsStatus::FailedToSubmit)
            ->throwNext(new TransportException('down'));

        $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'a'), AuthenticationException::class, '9021');
        $this->assertSame(SmsStatus::FailedToSubmit, VodafoneSms::send('01012345678', 'b')->first()?->status);
        $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'c'), TransportException::class);
        $this->assertTrue(VodafoneSms::send('01012345678', 'd')->successful());

        // a was refused, b was accepted but FAILED_TO_SUBMITTED, c failed in transit: only d was sent.
        $sms->assertSentCount(1);
        $sms->assertNotSent(fn (SentSms $s) => $s->text === 'b');

        $attempted = $sms->attempted();
        $this->assertSame(['a', 'b', 'c', 'd'], array_map(fn (SentSms $s) => $s->text, $attempted));
        $this->assertSame([false, true, false, true], array_map(fn (SentSms $s) => $s->accepted, $attempted));
        $this->assertSame(
            [SmsStatus::Unknown, SmsStatus::FailedToSubmit, SmsStatus::Unknown, SmsStatus::Submitted],
            array_map(fn (SentSms $s) => $s->status, $attempted),
        );
        $this->assertCount(2, $sms->submissions(), 'submissions() stays accepted requests only');
    }

    public function test_fake_assertion_failures_are_reported(): void
    {
        $sms = VodafoneSms::fake();

        $this->expectException(AssertionFailedError::class);
        $sms->assertSentTo('01012345678');
    }

    public function test_log_driver_writes_the_message_and_needs_no_secrets(): void
    {
        config()->set('vodafone-sms.driver', 'log');
        config()->set('vodafone-sms.accounts.main.secret', null);
        $this->app->forgetInstance(AccountRepository::class);
        $this->app->forgetInstance(\BiztechEG\VodafoneSms\VodafoneSms::class);
        VodafoneSms::clearResolvedInstances();

        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = [$event->message, $event->context];
        });

        $result = VodafoneSms::send('01012345678', 'Your code is 4821');

        $this->assertTrue($result->successful());
        $this->assertSame('vodafone-sms.log-driver', $logged[0][0]);
        $this->assertSame('201012345678', $logged[0][1]['to']);
        $this->assertSame('Your code is 4821', $logged[0][1]['text']);
    }

    public function test_unknown_driver(): void
    {
        config()->set('vodafone-sms.driver', 'carrier-pigeon');
        $this->app->forgetInstance(\BiztechEG\VodafoneSms\VodafoneSms::class);
        VodafoneSms::clearResolvedInstances();

        $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'x'), ConfigurationException::class, 'carrier-pigeon');
    }

    public function test_safe_log_never_contains_numbers_texts_or_secrets(): void
    {
        config()->set('vodafone-sms.log_channel', 'stack');
        $this->app->forgetInstance(SafeLog::class);
        $this->app->forgetInstance(\BiztechEG\VodafoneSms\VodafoneSms::class);
        VodafoneSms::clearResolvedInstances();
        $this->fakeVodafoneHttp(self::successXml());

        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = $event->message.' '.json_encode($event->context);
        });

        VodafoneSms::send('01012345678', 'secret code 4821', 'ref-1');

        $all = implode("\n", $logged);
        $this->assertStringContainsString('vodafone-sms.submitted', $all);
        $this->assertStringContainsString('ref-1', $all);
        foreach (['201012345678', '01012345678', '4821', 'password', self::DOC_SECRET] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $all);
        }
    }

    public function test_analyze_and_normalize_helpers(): void
    {
        $this->assertSame(1, VodafoneSms::analyze('مرحبا')->segments);
        $this->assertSame('201012345678', VodafoneSms::normalize('01012345678'));
    }

    public function test_the_fake_can_check_credentials(): void
    {
        config()->set('vodafone-sms.accounts.main.secret', null);

        VodafoneSms::fake();
        VodafoneSms::send('01012345678', 'x');

        $sms = VodafoneSms::fake(checkCredentials: true);
        $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'x'), ConfigurationException::class, 'secret is not set');
        $sms->assertNothingSent();
        $this->assertSame([], $sms->attempted(), 'a request that fails the check would never have left');
    }

    public function test_a_checking_fake_catches_a_bad_hex_secret(): void
    {
        config()->set('vodafone-sms.accounts.main.key_mode', 'hex');
        config()->set('vodafone-sms.accounts.main.secret', 'not-hex');

        VodafoneSms::fake(checkCredentials: true);

        $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'x'), ConfigurationException::class, 'not a hex string');
    }
}
