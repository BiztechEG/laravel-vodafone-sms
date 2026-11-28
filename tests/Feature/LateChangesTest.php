<?php

namespace BiztechEG\VodafoneSms\Tests\Feature;

use BiztechEG\VodafoneSms\Events\SmsSubmitted;
use BiztechEG\VodafoneSms\Exceptions\InvalidMessageException;
use BiztechEG\VodafoneSms\Facades\VodafoneSms;
use BiztechEG\VodafoneSms\Testing\SentSms;
use BiztechEG\VodafoneSms\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/**
 * The manager is a singleton, so an app (or its tests) may resolve it before
 * changing config or faking events. Those later changes must still apply.
 */
final class LateChangesTest extends TestCase
{
    public function test_event_fake_after_the_manager_was_resolved(): void
    {
        VodafoneSms::account();
        VodafoneSms::fake();
        Event::fake([SmsSubmitted::class]);

        VodafoneSms::send('01012345678', 'x');

        Event::assertDispatched(SmsSubmitted::class);
    }

    public function test_event_fake_after_a_gateway_was_taken(): void
    {
        $gateway = VodafoneSms::account('second');
        VodafoneSms::fake();
        Event::fake([SmsSubmitted::class]);

        $gateway->send('01012345678', 'x');

        Event::assertDispatched(SmsSubmitted::class);
    }

    public function test_config_change_after_the_first_send(): void
    {
        $sms = VodafoneSms::fake();
        VodafoneSms::send('01012345678', 'first');

        config()->set('vodafone-sms.accounts.main.default_sender', 'promo');
        config()->set('vodafone-sms.notification.max_messages', 1);
        VodafoneSms::send('01012345678', 'second');

        $sms->assertSent(fn (SentSms $s) => $s->text === 'first' && $s->sender === 'TenderEG');
        $sms->assertSent(fn (SentSms $s) => $s->text === 'second' && $s->sender === 'TenderOffers');
        $this->assertRaises(fn () => VodafoneSms::send(['01012345678', '01112345678'], 'x'), InvalidMessageException::class, 'at most 1');
    }

    public function test_driver_change_after_the_first_send(): void
    {
        $http = $this->fakeVodafoneHttp(self::successXml());
        VodafoneSms::send('01012345678', 'over http');

        config()->set('vodafone-sms.driver', 'log');
        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = $event->message;
        });
        VodafoneSms::send('01012345678', 'to the log');

        $http->assertSentCount(1);
        $this->assertContains('vodafone-sms.log-driver', $logged);
    }

    public function test_resolver_credentials_are_not_kept_between_sends(): void
    {
        $password = 'first-password';
        $calls = 0;
        VodafoneSms::resolveAccountsUsing(function (string $name) use (&$password, &$calls) {
            $calls++;

            return ['account_id' => '9', 'password' => $password, 'secret' => 'S', 'senders' => ['Tenant']];
        });

        $http = $this->fakeVodafoneHttp(self::successXml());
        VodafoneSms::account('tenant-1')->send('01012345678', 'a');
        $password = 'rotated-password';
        VodafoneSms::account('tenant-1')->send('01012345678', 'b');

        $this->assertSame(2, $calls);
        $bodies = array_map(fn (array $pair) => $pair[0]->body(), $http->recorded()->all());
        $this->assertStringContainsString('<Password>first-password</Password>', $bodies[0]);
        $this->assertStringContainsString('<Password>rotated-password</Password>', $bodies[1]);
    }
}
