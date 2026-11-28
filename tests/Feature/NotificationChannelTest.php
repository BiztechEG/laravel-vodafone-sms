<?php

namespace BiztechEG\VodafoneSms\Tests\Feature;

use BiztechEG\VodafoneSms\Facades\VodafoneSms;
use BiztechEG\VodafoneSms\Notifications\VodafoneSmsChannel;
use BiztechEG\VodafoneSms\Notifications\VodafoneSmsMessage;
use BiztechEG\VodafoneSms\Testing\SentSms;
use BiztechEG\VodafoneSms\Tests\Fixtures\OtpNotification;
use BiztechEG\VodafoneSms\Tests\Fixtures\PlainNotification;
use BiztechEG\VodafoneSms\Tests\Fixtures\SmsUser;
use BiztechEG\VodafoneSms\Tests\TestCase;
use Illuminate\Support\Facades\Notification;

final class NotificationChannelTest extends TestCase
{
    public function test_notifiable_route_and_message_options(): void
    {
        $sms = VodafoneSms::fake();

        (new SmsUser('01012345678'))->notify(new OtpNotification('4821'));

        $sms->assertSentTo('+20 101 234 5678', function (SentSms $sent) {
            return $sent->text === 'Your code is 4821'
                && $sent->sender === 'TenderEG'
                && $sent->account === 'main'
                && $sent->reference === 'otp-4821';
        });
    }

    public function test_message_can_pick_account_and_sender(): void
    {
        $sms = VodafoneSms::fake();

        (new SmsUser('01012345678'))->notify(new OtpNotification('1', account: 'second', sender: 'OtherBrand'));

        $sms->assertSent(fn (SentSms $s) => $s->account === 'second' && $s->sender === 'OtherBrand');
    }

    public function test_plain_string_and_on_demand_route(): void
    {
        $sms = VodafoneSms::fake();

        Notification::route('vodafone-sms', '01112345678')->notify(new PlainNotification('hello'));
        Notification::route(VodafoneSmsChannel::class, '01212345678')->notify(new PlainNotification('hi', VodafoneSmsChannel::class));

        $sms->assertSentTo('01112345678', fn (SentSms $s) => $s->text === 'hello');
        $sms->assertSentTo('01212345678');
        $sms->assertSentCount(2);
    }

    public function test_no_route_sends_nothing(): void
    {
        $sms = VodafoneSms::fake();

        (new SmsUser(null))->notify(new OtpNotification('1'));

        $sms->assertNothingSent();
    }

    public function test_message_builder(): void
    {
        $message = VodafoneSmsMessage::create('a')->content('b')->account('x')->sender('y')->reference('z')->to('010');

        $this->assertSame(['b', 'x', 'y', 'z', '010'], [$message->content, $message->account, $message->sender, $message->reference, $message->to]);
    }
}
