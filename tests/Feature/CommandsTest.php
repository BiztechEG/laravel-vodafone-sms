<?php

namespace BiztechEG\VodafoneSms\Tests\Feature;

use BiztechEG\VodafoneSms\Accounts\AccountRepository;
use BiztechEG\VodafoneSms\Facades\VodafoneSms;
use BiztechEG\VodafoneSms\Tests\TestCase;

final class CommandsTest extends TestCase
{
    public function test_doctor_passes_a_good_config_without_printing_secrets(): void
    {
        $this->artisan('vodafone-sms:doctor')
            ->expectsOutputToContain('senders: otp => TenderEG, promo => TenderOffers')
            ->expectsOutputToContain('default sender: TenderEG')
            ->doesntExpectOutputToContain('password =')
            ->doesntExpectOutputToContain(self::DOC_SECRET)
            ->doesntExpectOutputToContain('second-password')
            ->assertSuccessful();
    }

    public function test_doctor_fails_missing_secrets_and_default_sender(): void
    {
        config()->set('vodafone-sms.accounts.broken', ['account_id' => '9', 'senders' => ['A', 'B']]);
        $this->app->forgetInstance(AccountRepository::class);
        $this->app->forgetInstance(\BiztechEG\VodafoneSms\VodafoneSms::class);
        VodafoneSms::clearResolvedInstances();

        $this->artisan('vodafone-sms:doctor', ['--account' => ['broken']])
            ->expectsOutputToContain('password is not set')
            ->expectsOutputToContain('secret is not set')
            ->expectsOutputToContain('no default sender')
            ->assertFailed();
    }

    public function test_doctor_checks_the_log_channel(): void
    {
        config()->set('vodafone-sms.log_channel', 'stack');
        $this->artisan('vodafone-sms:doctor')->expectsOutputToContain('log channel: stack')->assertSuccessful();

        config()->set('vodafone-sms.log_channel', 'no-such-channel');
        $this->artisan('vodafone-sms:doctor')
            ->expectsOutputToContain('log_channel [no-such-channel] is not in logging.channels')
            ->assertFailed();
    }

    public function test_doctor_fails_the_log_driver_in_production(): void
    {
        config()->set('vodafone-sms.driver', 'log');
        $this->app['env'] = 'production';

        $this->artisan('vodafone-sms:doctor')
            ->expectsOutputToContain('driver is "log" in production')
            ->assertFailed();
    }

    public function test_send_dry_run_shows_the_request_and_masks_the_password(): void
    {
        $http = $this->fakeVodafoneHttp(self::successXml());

        $this->artisan('vodafone-sms:send', ['to' => '01012345678', 'text' => 'كود 4821', '--sender' => 'promo', '--dry-run' => true])
            ->expectsOutputToContain('UTF-16 (Unicode)')
            ->expectsOutputToContain('Password=********&SenderName=TenderOffers&ReceiverMSISDN=201012345678')
            ->expectsOutputToContain('nothing was sent')
            ->assertSuccessful();

        $http->assertNothingSent();
    }

    public function test_send_for_real_reports_the_result(): void
    {
        $http = $this->fakeVodafoneHttp(self::successXml());

        $this->artisan('vodafone-sms:send', ['to' => '01012345678', 'text' => 'test', '--campaign' => true])
            ->expectsOutputToContain('SMSStatus: SUBMITTED')
            ->assertSuccessful();

        $http->assertSentCount(1);
    }

    public function test_send_reports_a_rejection_with_its_hint(): void
    {
        $this->fakeVodafoneHttp(self::errorXml(9021));

        $this->artisan('vodafone-sms:send', ['to' => '01012345678', 'text' => 'test'])
            ->expectsOutputToContain('key_mode')
            ->assertFailed();
    }

    public function test_send_refuses_an_invalid_number(): void
    {
        $this->artisan('vodafone-sms:send', ['to' => '123', 'text' => 'test'])
            ->expectsOutputToContain('Invalid receiver')
            ->assertFailed();
    }
}
